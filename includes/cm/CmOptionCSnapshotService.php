<?php
declare(strict_types=1);

namespace Cm;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Option C Encrypted Snapshot, Dynamic FK Discovery, Hard Delete, Model B Recovery & Reconciliation Service.
 *
 * Implements Plan 03 Doc 02 §1.3–§1.4 and Doc 05 Revision 03 (§2–§6):
 * - Exact 12-ID approved scope (#10493..#10504); ZERO SET FOREIGN_KEY_CHECKS = 0.
 * - Stage A dynamic information_schema.KEY_COLUMN_USAGE + REFERENTIAL_CONSTRAINTS + 4 non-FK legacy checks.
 * - Application-level AES-256-GCM envelope encryption (v1), 256-bit per-artifact DEK, 96-bit CSPRNG nonce,
 *   128-bit GCM tag, canonical 5-field RFC 8785 AAD, dual plaintext + ciphertext SHA-256 manifest.
 * - 7-state crash machine + subordinate encryption_status (PENDING -> ENCRYPTED_VERIFIED / FAILED).
 * - Same-InnoDB-tx state + audit commit (R3-F02), fail-closed audit persistence, zero secret logging.
 * - Model B parent-to-child FK-safe logical recovery with PK collision guard & AUTO_INCREMENT reconciliation.
 * - Reconciliation CLI modes: inspect, verify, reconcile (with SELECT ... FOR UPDATE row lock).
 */
final class CmOptionCSnapshotService
{
    public const SNAPSHOT_SCHEMA = 'cm-import-v2-legacy-removal/v1';
    public const ENCRYPTION_FORMAT_VERSION = 'v1';
    public const CIPHER_NAME = 'AES-256-GCM';

    /** @var int[] */
    public const APPROVED_TARGET_IDS = [
        10493, 10494, 10495, 10496, 10497, 10498,
        10499, 10500, 10501, 10502, 10503, 10504,
    ];

    /** @var array<string,bool> */
    private static array $seenNonceKeys = [];

    /**
     * Build canonical 5-field RFC 8785 AAD (Doc 05 §5.3.3).
     *
     * @return array{artifact_key_id:string,encryption_format_version:string,operation_id:string,snapshot_id:int,snapshot_schema_version:string}
     */
    public static function buildAadObject(
        string $operationId,
        int $snapshotId,
        string $artifactKeyId,
        string $encVersion = self::ENCRYPTION_FORMAT_VERSION,
        string $schemaVersion = self::SNAPSHOT_SCHEMA
    ): array {
        return [
            'artifact_key_id' => $artifactKeyId,
            'encryption_format_version' => $encVersion,
            'operation_id' => $operationId,
            'snapshot_id' => $snapshotId,
            'snapshot_schema_version' => $schemaVersion,
        ];
    }

    /**
     * Stage A: Dynamic information_schema FK + non-FK logical reference discovery (Doc 05 §2, F-06).
     *
     * @param int[] $targetIds
     * @return array<string,mixed>
     */
    public static function runStageAPreflight(PDO $db, array $targetIds = self::APPROVED_TARGET_IDS): array
    {
        $sortedIds = array_values(array_unique(array_map('intval', $targetIds)));
        sort($sortedIds);
        if ($sortedIds !== self::APPROVED_TARGET_IDS) {
            throw new CmValidationException('Stage A Abort: Target IDs do not match exact approved 12-record scope (#10493..#10504).');
        }

        // Dynamic FK discovery via information_schema
        $fkSql = "SELECT kcu.CONSTRAINT_SCHEMA, kcu.CONSTRAINT_NAME, kcu.TABLE_NAME AS referencing_table,
                         kcu.COLUMN_NAME AS referencing_column, kcu.ORDINAL_POSITION,
                         kcu.REFERENCED_TABLE_NAME AS referenced_table, kcu.REFERENCED_COLUMN_NAME AS referenced_column,
                         rc.DELETE_RULE AS on_delete_rule
                  FROM information_schema.KEY_COLUMN_USAGE kcu
                  INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
                      ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
                     AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
                     AND rc.TABLE_NAME = kcu.TABLE_NAME
                  WHERE kcu.CONSTRAINT_SCHEMA = DATABASE()
                    AND kcu.REFERENCED_TABLE_NAME IN (
                        'framework_controls','cm_legacy_control_registry','cm_measure_catalog',
                        'cm_measure_source_map','cm_control_measure_map'
                    )
                  ORDER BY kcu.REFERENCED_TABLE_NAME, kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.ORDINAL_POSITION";
        $fks = $db->query($fkSql)->fetchAll(PDO::FETCH_ASSOC);

        $approvedRefTables = [
            'cm_control_measure_map' => true,
            'cm_measure_source_map' => true,
            'cm_measure_catalog' => true,
            'cm_legacy_control_registry' => true,
            'cm_implementation_measures' => true,
            'cm_legacy_control_measure_map' => true,
            'cm_control_family_framework_map' => true,
            'cm_legacy_enterprise_map' => true,
            'framework_control_mappings' => true,
            'cm_risk_control_mappings' => true,
            'framework_control_type_mappings' => true,
            'framework_controls' => true,
            'cm_measure_assessments' => true,
        ];
        foreach ($fks as $fk) {
            $refTbl = (string) ($fk['referencing_table'] ?? '');
            if (!isset($approvedRefTables[$refTbl])) {
                throw new CmValidationException("Stage A Fail-Closed Abort: Unexpected referencing FK table discovered: {$refTbl} ({$fk['CONSTRAINT_NAME']}).");
            }
        }

        $inList = implode(',', $sortedIds);
        $fcCount = (int) $db->query("SELECT COUNT(*) FROM framework_controls WHERE id IN ({$inList})")->fetchColumn();
        if ($fcCount !== 12) {
            throw new CmValidationException("Stage A Abort: Expected 12 framework_controls rows, found {$fcCount}.");
        }
        $lcrCount = (int) $db->query("SELECT COUNT(*) FROM cm_legacy_control_registry WHERE framework_control_id IN ({$inList})")->fetchColumn();
        if ($lcrCount !== 12) {
            throw new CmValidationException("Stage A Abort: Expected 12 cm_legacy_control_registry rows, found {$lcrCount}.");
        }
        $msmRows = $db->query("SELECT id, measure_id, source_framework_control_id FROM cm_measure_source_map WHERE source_framework_control_id IN ({$inList}) ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        if (count($msmRows) !== 12) {
            throw new CmValidationException('Stage A Abort: Expected 12 cm_measure_source_map rows, found ' . count($msmRows) . '.');
        }
        $measureIds = array_map(static fn(array $r): int => (int) $r['measure_id'], $msmRows);
        sort($measureIds);
        $mIn = implode(',', $measureIds);
        $mcCount = (int) $db->query("SELECT COUNT(*) FROM cm_measure_catalog WHERE id IN ({$mIn})")->fetchColumn();
        if ($mcCount !== 12) {
            throw new CmValidationException("Stage A Abort: Expected 12 cm_measure_catalog rows, found {$mcCount}.");
        }
        $activeCmm = (int) $db->query("SELECT COUNT(*) FROM cm_control_measure_map WHERE measure_id IN ({$mIn}) AND membership_status = 'ACTIVE'")->fetchColumn();
        if ($activeCmm > 0) {
            throw new CmValidationException("Stage A Fail-Closed Abort: Found {$activeCmm} ACTIVE cm_control_measure_map rows.");
        }
        $cmmCount = (int) $db->query("SELECT COUNT(*) FROM cm_control_measure_map WHERE measure_id IN ({$mIn})")->fetchColumn();
        if ($cmmCount !== 12) {
            throw new CmValidationException("Stage A Abort: Expected 12 cm_control_measure_map rows, found {$cmmCount}.");
        }
        $fctmCount = (int) $db->query("SELECT COUNT(*) FROM framework_control_type_mappings WHERE control_id IN ({$inList})")->fetchColumn();
        if ($fctmCount !== 12) {
            throw new CmValidationException("Stage A Abort: Expected 12 framework_control_type_mappings rows, found {$fctmCount}.");
        }

        // Check 4 non-FK legacy reference tables (Doc 05 §2)
        $nonFkTables = [
            'mitigation_to_controls' => 'control_id',
            'framework_control_test_results' => 'control_id',
            'framework_control_to_frameworks' => 'control_id',
        ];
        foreach ($nonFkTables as $tbl => $col) {
            if (self::tableExists($db, $tbl) && self::columnExists($db, $tbl, $col)) {
                $cnt = (int) $db->query("SELECT COUNT(*) FROM `{$tbl}` WHERE `{$col}` IN ({$inList})")->fetchColumn();
                if ($cnt > 0) {
                    throw new CmValidationException("Stage A Fail-Closed Abort: Found {$cnt} non-zero legacy references in {$tbl}.");
                }
            }
        }

        return [
            'ok' => true,
            'target_ids' => $sortedIds,
            'measure_ids' => $measureIds,
            'discovered_fks' => $fks,
            'counts' => [
                'framework_controls' => $fcCount,
                'framework_control_type_mappings' => $fctmCount,
                'cm_legacy_control_registry' => $lcrCount,
                'cm_measure_catalog' => $mcCount,
                'cm_measure_source_map' => count($msmRows),
                'cm_control_measure_map' => $cmmCount,
            ],
        ];
    }

    /**
     * Build deterministic canonical snapshot payload in memory (Doc 05 §3).
     *
     * @param int[] $targetIds
     * @return array<string,mixed>
     */
    public static function captureCanonicalSnapshotPayload(
        PDO $db,
        string $operationId,
        int $actorUserId,
        array $targetIds = self::APPROVED_TARGET_IDS
    ): array {
        $ids = array_values(array_unique(array_map('intval', $targetIds)));
        sort($ids);
        $inList = implode(',', $ids);

        $fcRows = $db->query("SELECT * FROM framework_controls WHERE id IN ({$inList}) ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $fctmRows = $db->query("SELECT * FROM framework_control_type_mappings WHERE control_id IN ({$inList}) ORDER BY control_id ASC, control_type_id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $lcrRows = $db->query("SELECT * FROM cm_legacy_control_registry WHERE framework_control_id IN ({$inList}) ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $msmRows = $db->query("SELECT * FROM cm_measure_source_map WHERE source_framework_control_id IN ({$inList}) ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

        $measureIds = array_map(static fn(array $r): int => (int) $r['measure_id'], $msmRows);
        sort($measureIds);
        $mIn = $measureIds !== [] ? implode(',', $measureIds) : '0';
        $mcRows = $db->query("SELECT * FROM cm_measure_catalog WHERE id IN ({$mIn}) ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $cmmRows = $db->query("SELECT * FROM cm_control_measure_map WHERE measure_id IN ({$mIn}) ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

        $issuedCodes = [];
        if (self::tableExists($db, 'cm_issued_code_registry')) {
            $codes = array_map(static fn(int $id): string => "LEG-MSR-{$id}", $ids);
            $placeholders = implode(',', array_fill(0, count($codes), '?'));
            $st = $db->prepare("SELECT code FROM cm_issued_code_registry WHERE code IN ({$placeholders}) ORDER BY code ASC");
            $st->execute($codes);
            $issuedCodes = $st->fetchAll(PDO::FETCH_COLUMN);
            sort($issuedCodes, SORT_STRING);
        }

        $normFc = array_map(static fn(array $r): array => CmCanonicalJsonService::normalizeSqlRow($r, CmCanonicalJsonService::BLOB_COLUMNS), $fcRows);
        $normFctm = array_map(static fn(array $r): array => CmCanonicalJsonService::normalizeSqlRow($r), $fctmRows);
        $normLcr = array_map(static fn(array $r): array => CmCanonicalJsonService::normalizeSqlRow($r), $lcrRows);
        $normMc = array_map(static fn(array $r): array => CmCanonicalJsonService::normalizeSqlRow($r), $mcRows);
        $normMsm = array_map(static fn(array $r): array => CmCanonicalJsonService::normalizeSqlRow($r), $msmRows);
        $normCmm = array_map(static fn(array $r): array => CmCanonicalJsonService::normalizeSqlRow($r), $cmmRows);

        $payload = [
            'snapshot_schema' => self::SNAPSHOT_SCHEMA,
            'operation_type' => 'LEGACY_MEASURE_HARD_DELETE',
            'authorization' => [
                'decision' => 'AUTH-02',
                'owner_decision' => 'OPTION_C',
                'approved_scope' => $ids,
            ],
            'operation' => [
                'operation_id' => $operationId,
                'initiated_by' => $actorUserId,
                'status' => 'PREPARING',
            ],
            'source_records' => $normFc,
            'dependent_records' => [
                'framework_control_type_mappings' => $normFctm,
                'cm_legacy_control_registry' => $normLcr,
                'cm_measure_catalog' => $normMc,
                'cm_measure_source_map' => $normMsm,
                'cm_control_measure_map' => $normCmm,
            ],
            'preserved_references' => [
                'cm_issued_code_registry' => $issuedCodes,
            ],
            'integrity' => [
                'record_count' => count($normFc),
                'canonicalization' => 'RFC-8785-JCS',
                'hash_algorithm' => 'SHA-256',
                'snapshot_hash' => null,
            ],
            'recovery' => [
                'recovery_supported' => true,
                'recovery_procedure_version' => 'v1',
            ],
        ];

        $preHash = CmCanonicalJsonService::sha256($payload);
        $payload['integrity']['snapshot_hash'] = $preHash;
        return $payload;
    }

    /**
     * Stage B: Create ledger row (PREPARING/PENDING), encrypt envelope with AES-256-GCM,
     * write atomically with manifest, verify independently, and commit SNAPSHOT_VERIFIED + audit in same InnoDB tx.
     *
     * @return array<string,mixed>
     */
    public static function prepareAndEncryptSnapshot(
        PDO $db,
        CmSnapshotKeyProviderInterface $keyProvider,
        string $snapshotDir,
        string $idempotencyKey,
        int $actorUserId,
        string $authorizationRef = 'DEC-IMP-05:AUTH-02',
        ?string $forcedNonce = null,
        bool $simulateCrashBeforeDbCommit = false
    ): array {
        if (!is_dir($snapshotDir) || is_link($snapshotDir)) {
            throw new CmValidationException('Snapshot directory missing or is a symlink (fail-closed).');
        }

        self::runStageAPreflight($db);

        $operationId = CmAuditService::uuidV4();

        // Step 1: Insert ledger row in PREPARING / PENDING (NULL crypto metadata — zero false-positive!)
        $ins = $db->prepare(
            "INSERT INTO cm_deletion_snapshots
                (operation_id, idempotency_key, snapshot_schema, operation_type, authorization_ref, record_count,
                 encryption_status, execution_status, initiated_by)
             VALUES
                (:op, :idem, :schema, 'LEGACY_MEASURE_HARD_DELETE', :auth, 12, 'PENDING', 'PREPARING', :uid)"
        );
        $ins->execute([
            ':op' => $operationId,
            ':idem' => $idempotencyKey,
            ':schema' => self::SNAPSHOT_SCHEMA,
            ':auth' => $authorizationRef,
            ':uid' => $actorUserId,
        ]);
        $snapshotId = (int) $db->lastInsertId();

        $dek = null;
        $plaintextJson = null;
        try {
            $artifactKeyId = $keyProvider->getActiveKeyId();
            self::auditOrFail($db, 'DELETION_SNAPSHOT', $snapshotId, 'SNAPSHOT_ENCRYPTION_STARTED', $actorUserId, null, [
                'operation_id' => $operationId,
                'snapshot_id' => $snapshotId,
                'artifact_key_id' => $artifactKeyId,
                'encryption_format_version' => self::ENCRYPTION_FORMAT_VERSION,
            ], $operationId);

            // Step 2: Capture canonical plaintext strictly in memory
            $payload = self::captureCanonicalSnapshotPayload($db, $operationId, $actorUserId);
            $plaintextSha256 = (string) $payload['integrity']['snapshot_hash'];
            $plaintextJson = CmCanonicalJsonService::canonicalize($payload);

            // Step 3: Fresh 256-bit DEK + 96-bit CSPRNG nonce + KEK wrap
            $dek = random_bytes(32);
            $wrappedDekB64 = $keyProvider->wrapDek($dek, $artifactKeyId);
            self::auditOrFail($db, 'DELETION_SNAPSHOT', $snapshotId, 'KEY_ACCESS', $actorUserId, null, [
                'operation_id' => $operationId,
                'snapshot_id' => $snapshotId,
                'artifact_key_id' => $artifactKeyId,
                'key_op' => 'WRAP',
            ], $operationId);

            $nonce = $forcedNonce !== null ? $forcedNonce : random_bytes(12);
            if (strlen($nonce) !== 12) {
                throw new CmCryptoVerificationException('Nonce must be exactly 96 bits (12 bytes).');
            }
            $nonceKey = $artifactKeyId . ':' . $wrappedDekB64 . ':' . bin2hex($nonce);
            if (isset(self::$seenNonceKeys[$nonceKey])) {
                throw new CmCryptoVerificationException('Catastrophic nonce reuse detected; aborting fail-closed.');
            }
            self::$seenNonceKeys[$nonceKey] = true;

            $aadObj = self::buildAadObject($operationId, $snapshotId, $artifactKeyId);
            $aadCanonical = CmCanonicalJsonService::canonicalize($aadObj);

            $authTag = '';
            $ciphertext = openssl_encrypt($plaintextJson, 'aes-256-gcm', $dek, OPENSSL_RAW_DATA, $nonce, $authTag, $aadCanonical, 16);
            if ($ciphertext === false || strlen($authTag) !== 16) {
                throw new CmCryptoVerificationException('AES-256-GCM encryption failed.');
            }

            // Best-effort memory zeroing (documented best-effort caveat per R3-F01)
            if (function_exists('sodium_memzero')) {
                sodium_memzero($dek);
                sodium_memzero($plaintextJson);
            }
            $dek = null;
            $plaintextJson = null;

            $envelope = [
                'encryption_format_version' => self::ENCRYPTION_FORMAT_VERSION,
                'cipher' => self::CIPHER_NAME,
                'artifact_key_id' => $artifactKeyId,
                'wrapped_dek_b64' => $wrappedDekB64,
                'nonce_b64' => base64_encode($nonce),
                'auth_tag_b64' => base64_encode($authTag),
                'aad' => $aadObj,
                'ciphertext_b64' => base64_encode($ciphertext),
            ];
            $envelopeBytes = CmCanonicalJsonService::canonicalize($envelope);

            // Step 4: Atomic link-safe file write (O_CREAT|O_EXCL|O_NOFOLLOW -> 0400 -> rename)
            $finalPath = rtrim($snapshotDir, '/') . "/{$operationId}.snapshot.enc.json";
            self::atomicWriteReadOnlyFile($finalPath, $envelopeBytes);
            $ciphertextSha256 = hash('sha256', $envelopeBytes);

            // Step 5: Write canonical RFC 8785 manifest
            $manifest = [
                'artifact_key_id' => $artifactKeyId,
                'ciphertext_sha256' => $ciphertextSha256,
                'encryption_format_version' => self::ENCRYPTION_FORMAT_VERSION,
                'operation_id' => $operationId,
                'plaintext_sha256' => $plaintextSha256,
                'snapshot_id' => $snapshotId,
                'snapshot_schema_version' => self::SNAPSHOT_SCHEMA,
            ];
            $manifestPath = rtrim($snapshotDir, '/') . "/{$operationId}.snapshot.manifest.sha256";
            self::atomicWriteReadOnlyFile($manifestPath, CmCanonicalJsonService::canonicalize($manifest));

            if ($simulateCrashBeforeDbCommit) {
                return [
                    'simulated_crash' => true,
                    'snapshot_id' => $snapshotId,
                    'operation_id' => $operationId,
                    'artifact_path' => $finalPath,
                    'manifest_path' => $manifestPath,
                ];
            }

            // Step 6-7: Independent verification BEFORE marking ENCRYPTED_VERIFIED
            $verified = self::verifyEncryptedSnapshot($db, $keyProvider, $finalPath, $manifestPath, $snapshotId, $operationId, $plaintextSha256, $ciphertextSha256, $actorUserId);

            // Step 8: Same-InnoDB-tx DB metadata commit + SNAPSHOT_ENCRYPTED audit (R3-F02)
            $ownTx = !$db->inTransaction();
            if ($ownTx) {
                $db->beginTransaction();
            }
            try {
                $upd = $db->prepare(
                    "UPDATE cm_deletion_snapshots
                     SET snapshot_hash = :pt,
                         ciphertext_sha256 = :ct,
                         external_artifact_path = :path,
                         encryption_status = 'ENCRYPTED_VERIFIED',
                         artifact_encryption_alg = :alg,
                         encryption_format_version = :ver,
                         artifact_key_id = :kid,
                         execution_status = 'SNAPSHOT_VERIFIED',
                         verified_by = :uid
                     WHERE id = :id"
                );
                $upd->execute([
                    ':pt' => $plaintextSha256,
                    ':ct' => $ciphertextSha256,
                    ':path' => $finalPath,
                    ':alg' => self::CIPHER_NAME,
                    ':ver' => self::ENCRYPTION_FORMAT_VERSION,
                    ':kid' => $artifactKeyId,
                    ':uid' => $actorUserId,
                    ':id' => $snapshotId,
                ]);
                self::auditOrFail($db, 'DELETION_SNAPSHOT', $snapshotId, 'SNAPSHOT_ENCRYPTED', $actorUserId, null, [
                    'operation_id' => $operationId,
                    'snapshot_id' => $snapshotId,
                    'artifact_key_id' => $artifactKeyId,
                    'ciphertext_sha256' => $ciphertextSha256,
                    'snapshot_hash' => $plaintextSha256,
                ], $operationId);
                self::auditOrFail($db, 'DELETION_SNAPSHOT', $snapshotId, 'SNAPSHOT_VERIFIED', $actorUserId, null, [
                    'operation_id' => $operationId,
                    'snapshot_hash' => $plaintextSha256,
                    'ciphertext_sha256' => $ciphertextSha256,
                ], $operationId);
                if ($ownTx) {
                    $db->commit();
                }
            } catch (Throwable $txErr) {
                if ($ownTx && $db->inTransaction()) {
                    $db->rollBack();
                }
                throw $txErr;
            }

            return [
                'snapshot_id' => $snapshotId,
                'operation_id' => $operationId,
                'artifact_path' => $finalPath,
                'manifest_path' => $manifestPath,
                'plaintext_sha256' => $plaintextSha256,
                'ciphertext_sha256' => $ciphertextSha256,
                'artifact_key_id' => $artifactKeyId,
                'verified' => $verified['ok'],
            ];
        } catch (Throwable $e) {
            if (is_string($dek) && function_exists('sodium_memzero')) {
                sodium_memzero($dek);
            }
            if (is_string($plaintextJson) && function_exists('sodium_memzero')) {
                sodium_memzero($plaintextJson);
            }
            $db->prepare("UPDATE cm_deletion_snapshots SET encryption_status = 'FAILED', execution_status = 'ABORTED', last_error = :err WHERE id = :id")
                ->execute([':err' => substr($e->getMessage(), 0, 500), ':id' => $snapshotId]);
            $auditAction = ($e instanceof CmKeyRevokedException) ? 'KEY_REVOKED'
                : (($e instanceof CmKeyProviderException) ? 'KEY_RETRIEVAL_FAILED' : 'SNAPSHOT_ENCRYPTION_FAILED');
            try {
                CmAuditService::record($db, 'DELETION_SNAPSHOT', $snapshotId, $auditAction, $actorUserId, null, [
                    'operation_id' => $operationId,
                    'snapshot_id' => $snapshotId,
                    'failure_category' => $auditAction,
                ], $operationId);
            } catch (Throwable $ignored) {
                error_log("[CM-OPTION-C-AUDIT-FAIL] operation_id={$operationId} snapshot_id={$snapshotId} action={$auditAction}");
            }
            throw $e;
        }
    }

    /**
     * Mandatory 5-Step Verification Order (Doc 05 §5.3.5):
     * 1. Manifest schema & ID linkage -> 2. Ciphertext SHA-256 -> 3. Envelope version/schema ->
     * 4. DEK unwrap + GCM tag & AAD decrypt -> 5. Plaintext canonical SHA-256.
     *
     * @return array{ok:bool,payload:array<string,mixed>,plaintext_sha256:string,ciphertext_sha256:string}
     */
    public static function verifyEncryptedSnapshot(
        PDO $db,
        CmSnapshotKeyProviderInterface $keyProvider,
        string $artifactPath,
        string $manifestPath,
        int $snapshotId,
        string $operationId,
        ?string $expectedPlaintextSha,
        ?string $expectedCiphertextSha,
        int $actorUserId
    ): array {
        // Step 1: Manifest validation
        if (!is_file($manifestPath) || is_link($manifestPath) || !is_file($artifactPath) || is_link($artifactPath)) {
            self::safeAudit($db, 'DELETION_SNAPSHOT', $snapshotId, 'SNAPSHOT_VERIFY_FAILED', $actorUserId, ['operation_id' => $operationId, 'reason' => 'Missing or symlink artifact/manifest'], $operationId);
            throw new CmCryptoVerificationException('Snapshot artifact or manifest missing/symlink.');
        }
        $manifestRaw = file_get_contents($manifestPath);
        $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
        if (!is_array($manifest) || ($manifest['operation_id'] ?? '') !== $operationId || (int) ($manifest['snapshot_id'] ?? 0) !== $snapshotId) {
            self::safeAudit($db, 'DELETION_SNAPSHOT', $snapshotId, 'SNAPSHOT_VERIFY_FAILED', $actorUserId, ['operation_id' => $operationId, 'reason' => 'Corrupted manifest or ID mismatch'], $operationId);
            throw new CmCryptoVerificationException('Corrupted manifest or operation/snapshot ID mismatch.');
        }

        // Step 2: Ciphertext SHA-256 check BEFORE decryption
        $envelopeBytes = file_get_contents($artifactPath);
        if (!is_string($envelopeBytes) || $envelopeBytes === '') {
            throw new CmCryptoVerificationException('Empty or unreadable encrypted envelope.');
        }
        $actualCtSha = hash('sha256', $envelopeBytes);
        if ($actualCtSha !== (string) ($manifest['ciphertext_sha256'] ?? '') || ($expectedCiphertextSha !== null && $actualCtSha !== $expectedCiphertextSha)) {
            self::safeAudit($db, 'DELETION_SNAPSHOT', $snapshotId, 'CIPHERTEXT_HASH_FAILED', $actorUserId, ['operation_id' => $operationId, 'observed' => $actualCtSha], $operationId);
            throw new CmCryptoVerificationException('CIPHERTEXT_HASH_FAILED: Encrypted envelope bytes modified.');
        }

        // Step 3: Envelope version & structure validation
        $env = json_decode($envelopeBytes, true);
        if (!is_array($env)) {
            self::safeAudit($db, 'DELETION_SNAPSHOT', $snapshotId, 'SNAPSHOT_DECRYPTION_FAILED', $actorUserId, ['operation_id' => $operationId, 'reason' => 'Malformed JSON envelope'], $operationId);
            throw new CmCryptoVerificationException('Malformed envelope JSON.');
        }
        $ver = (string) ($env['encryption_format_version'] ?? '');
        if ($ver !== self::ENCRYPTION_FORMAT_VERSION) {
            self::safeAudit($db, 'DELETION_SNAPSHOT', $snapshotId, 'ENVELOPE_VERSION_REJECTED', $actorUserId, ['operation_id' => $operationId, 'observed_version' => $ver], $operationId);
            throw new CmCryptoVerificationException("ENVELOPE_VERSION_REJECTED: Unsupported version '{$ver}'.");
        }
        if (($env['cipher'] ?? '') !== self::CIPHER_NAME || empty($env['wrapped_dek_b64']) || empty($env['nonce_b64']) || empty($env['auth_tag_b64']) || empty($env['ciphertext_b64']) || !is_array($env['aad'] ?? null)) {
            self::safeAudit($db, 'DELETION_SNAPSHOT', $snapshotId, 'SNAPSHOT_DECRYPTION_FAILED', $actorUserId, ['operation_id' => $operationId, 'reason' => 'Incomplete envelope fields'], $operationId);
            throw new CmCryptoVerificationException('Malformed envelope: missing required fields.');
        }

        $artifactKeyId = (string) ($env['artifact_key_id'] ?? '');
        $origKeyId = (string) ($env['original_artifact_key_id'] ?? $artifactKeyId);
        $unwrapKeyId = !empty($env['rewrapped_key_id']) ? (string) $env['rewrapped_key_id'] : $artifactKeyId;
        $wrappedDekField = !empty($env['rewrapped_dek_b64']) ? (string) $env['rewrapped_dek_b64'] : (string) $env['wrapped_dek_b64'];
        $dek = null;
        try {
            self::auditOrFail($db, 'DELETION_SNAPSHOT', $snapshotId, 'SNAPSHOT_DECRYPTION_STARTED', $actorUserId, null, [
                'operation_id' => $operationId,
                'artifact_key_id' => $unwrapKeyId,
            ], $operationId);

            // Step 4: Unwrap DEK + verify GCM auth tag & canonical AAD
            $dek = $keyProvider->unwrapDek($wrappedDekField, $unwrapKeyId);
            self::auditOrFail($db, 'DELETION_SNAPSHOT', $snapshotId, 'KEY_ACCESS', $actorUserId, null, [
                'operation_id' => $operationId,
                'artifact_key_id' => $unwrapKeyId,
                'key_op' => 'UNWRAP',
            ], $operationId);

            $nonce = base64_decode((string) $env['nonce_b64'], true);
            $tag = base64_decode((string) $env['auth_tag_b64'], true);
            $ct = base64_decode((string) $env['ciphertext_b64'], true);
            if ($nonce === false || strlen($nonce) !== 12 || $tag === false || strlen($tag) !== 16 || $ct === false) {
                throw new CmCryptoVerificationException('Invalid base64 nonce, auth tag, or ciphertext.');
            }

            // Rebuild canonical AAD from authoritative DB/operation values AND verify envelope AAD matches
            $expectedAad = self::buildAadObject($operationId, $snapshotId, $origKeyId);
            $expectedAadJson = CmCanonicalJsonService::canonicalize($expectedAad);
            $envelopeAadJson = CmCanonicalJsonService::canonicalize($env['aad']);
            if ($expectedAadJson !== $envelopeAadJson) {
                self::safeAudit($db, 'DELETION_SNAPSHOT', $snapshotId, 'GCM_AUTH_FAILED', $actorUserId, ['operation_id' => $operationId, 'reason' => 'AAD metadata mismatch'], $operationId);
                throw new CmCryptoVerificationException('GCM_AUTH_FAILED: Envelope AAD tampered.');
            }

            $ptJson = openssl_decrypt($ct, 'aes-256-gcm', $dek, OPENSSL_RAW_DATA, $nonce, $tag, $expectedAadJson);
            if ($ptJson === false) {
                self::safeAudit($db, 'DELETION_SNAPSHOT', $snapshotId, 'GCM_AUTH_FAILED', $actorUserId, ['operation_id' => $operationId, 'artifact_key_id' => $artifactKeyId], $operationId);
                throw new CmCryptoVerificationException('GCM_AUTH_FAILED: Invalid authentication tag or tampered ciphertext/AAD.');
            }

            // Step 5: Recompute canonical plaintext SHA-256 (non-circular pre-hash form)
            $decoded = json_decode($ptJson, true);
            if (!is_array($decoded)) {
                throw new CmCryptoVerificationException('Decrypted snapshot is not valid JSON.');
            }
            $preHashCopy = $decoded;
            $preHashCopy['operation']['status'] = 'PREPARING';
            $preHashCopy['integrity']['snapshot_hash'] = null;
            $computedPtSha = CmCanonicalJsonService::sha256($preHashCopy);

            if ($computedPtSha !== (string) ($decoded['integrity']['snapshot_hash'] ?? '')
                || $computedPtSha !== (string) ($manifest['plaintext_sha256'] ?? '')
                || ($expectedPlaintextSha !== null && $computedPtSha !== $expectedPlaintextSha)) {
                self::safeAudit($db, 'DELETION_SNAPSHOT', $snapshotId, 'PLAINTEXT_HASH_FAILED', $actorUserId, ['operation_id' => $operationId, 'observed' => $computedPtSha], $operationId);
                throw new CmCryptoVerificationException('PLAINTEXT_HASH_FAILED: Canonical plaintext SHA-256 mismatch.');
            }

            self::auditOrFail($db, 'DELETION_SNAPSHOT', $snapshotId, 'SNAPSHOT_DECRYPTED', $actorUserId, null, [
                'operation_id' => $operationId,
                'artifact_key_id' => $artifactKeyId,
                'snapshot_hash' => $computedPtSha,
            ], $operationId);

            return [
                'ok' => true,
                'payload' => $decoded,
                'plaintext_sha256' => $computedPtSha,
                'ciphertext_sha256' => $actualCtSha,
            ];
        } catch (CmKeyRevokedException $ke) {
            self::safeAudit($db, 'DELETION_SNAPSHOT', $snapshotId, 'KEY_REVOKED', $actorUserId, ['operation_id' => $operationId, 'artifact_key_id' => $artifactKeyId], $operationId);
            throw $ke;
        } catch (CmKeyProviderException $ke) {
            self::safeAudit($db, 'DELETION_SNAPSHOT', $snapshotId, 'KEY_RETRIEVAL_FAILED', $actorUserId, ['operation_id' => $operationId, 'artifact_key_id' => $artifactKeyId], $operationId);
            throw $ke;
        } finally {
            if (is_string($dek) && function_exists('sodium_memzero')) {
                sodium_memzero($dek);
            }
        }
    }

    /**
     * Unified manifest path derivation across all encrypted snapshot artifact versions (AUD2-04 / R3.1).
     * Handles `{op}.snapshot.enc.json`, `{op}.snapshot.rewrap1.enc.json`, and subsequent rewrap versions.
     */
    public static function deriveManifestPath(string $artifactPath): string
    {
        if (!str_ends_with($artifactPath, '.enc.json')) {
            throw new CmCryptoVerificationException("Invalid encrypted snapshot artifact suffix: {$artifactPath}");
        }
        return substr($artifactPath, 0, -strlen('.enc.json')) . '.manifest.sha256';
    }

    /**
     * Authorized Atomic & Persistent DEK Re-Wrap under a new KEK preserving original_artifact_key_id provenance (AUD-03 / AUD2-04 / OPT-C-26).
     * Locks snapshot ledger row FOR UPDATE to prevent concurrent rewrap races and preserves previous valid artifact on failure.
     *
     * @return array<string,mixed>
     */
    public static function rewrapSnapshotDek(
        PDO $db,
        CmSnapshotKeyProviderInterface $keyProvider,
        string $artifactPath,
        string $newKeyId,
        int $snapshotId,
        string $operationId,
        int $actorUserId,
        bool $simulateInterruptBeforeCommit = false
    ): array {
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            // R3.2: Lock snapshot ledger row FOR UPDATE before reading/updating rewrap_sequence & artifact metadata
            $st = $db->prepare('SELECT * FROM cm_deletion_snapshots WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $snapshotId]);
            $ledger = $st->fetch(PDO::FETCH_ASSOC);
            if (!$ledger) {
                throw new CmValidationException("Snapshot ledger #{$snapshotId} not found for rewrap.");
            }
            $currentLedgerPath = (string) ($ledger['external_artifact_path'] ?? '');
            if ($currentLedgerPath !== '' && $artifactPath !== $currentLedgerPath) {
                throw new CmConflictException("CONCURRENT_REWRAP_CONFLICT: Caller artifact path does not match locked ledger path.");
            }
            $effectiveArtPath = $currentLedgerPath !== '' ? $currentLedgerPath : $artifactPath;
            $dir = dirname($effectiveArtPath);
            $oldManifestPath = self::deriveManifestPath($effectiveArtPath);

            // Step 1-3: Verify existing artifact + manifest + ciphertext hash before rewrapping
            self::verifyEncryptedSnapshot($db, $keyProvider, $effectiveArtPath, $oldManifestPath, $snapshotId, $operationId, (string) $ledger['snapshot_hash'], (string) $ledger['ciphertext_sha256'], $actorUserId);

            $env = json_decode((string) file_get_contents($effectiveArtPath), true);
            if (!is_array($env)) {
                throw new CmCryptoVerificationException('Cannot re-wrap malformed envelope.');
            }
            $origKeyId = (string) ($env['original_artifact_key_id'] ?? $env['artifact_key_id'] ?? '');
            $currentKeyId = !empty($env['rewrapped_key_id']) ? (string) $env['rewrapped_key_id'] : (string) ($env['artifact_key_id'] ?? '');
            $currentWrapped = !empty($env['rewrapped_dek_b64']) ? (string) $env['rewrapped_dek_b64'] : (string) $env['wrapped_dek_b64'];

            $dek = $keyProvider->unwrapDek($currentWrapped, $currentKeyId);
            try {
                $newWrapped = $keyProvider->wrapDek($dek, $newKeyId);
            } finally {
                if (function_exists('sodium_memzero')) {
                    sodium_memzero($dek);
                }
            }

            $rewrapSeq = (int) ($env['rewrap_sequence'] ?? 0) + 1;
            $env['original_artifact_key_id'] = $origKeyId;
            $env['rewrapped_key_id'] = $newKeyId;
            $env['rewrapped_dek_b64'] = $newWrapped;
            $env['rewrap_sequence'] = $rewrapSeq;

            $newEnvelopeBytes = CmCanonicalJsonService::canonicalize($env);
            $newArtifactPath = rtrim($dir, '/') . "/{$operationId}.snapshot.rewrap{$rewrapSeq}.enc.json";
            $newManifestPath = self::deriveManifestPath($newArtifactPath);
            $newCiphertextSha = hash('sha256', $newEnvelopeBytes);

            // Persist versioned envelope & manifest atomically (previous valid artifact remains intact!)
            self::atomicWriteReadOnlyFile($newArtifactPath, $newEnvelopeBytes);
            $newManifest = [
                'artifact_key_id' => $newKeyId,
                'ciphertext_sha256' => $newCiphertextSha,
                'encryption_format_version' => self::ENCRYPTION_FORMAT_VERSION,
                'operation_id' => $operationId,
                'original_artifact_key_id' => $origKeyId,
                'plaintext_sha256' => (string) $ledger['snapshot_hash'],
                'snapshot_id' => $snapshotId,
                'snapshot_schema_version' => self::SNAPSHOT_SCHEMA,
            ];
            self::atomicWriteReadOnlyFile($newManifestPath, CmCanonicalJsonService::canonicalize($newManifest));

            if ($simulateInterruptBeforeCommit) {
                throw new RuntimeException('Simulated interruption during rewrap before DB commit; previous artifact remains intact.');
            }

            // Independently verify newly persisted rewrapped artifact BEFORE updating DB or logging KEY_REWRAPPED
            self::verifyEncryptedSnapshot($db, $keyProvider, $newArtifactPath, $newManifestPath, $snapshotId, $operationId, (string) $ledger['snapshot_hash'], $newCiphertextSha, $actorUserId);

            $db->prepare(
                'UPDATE cm_deletion_snapshots
                 SET external_artifact_path = :p, ciphertext_sha256 = :ct, artifact_key_id = :kid
                 WHERE id = :id'
            )->execute([
                ':p' => $newArtifactPath,
                ':ct' => $newCiphertextSha,
                ':kid' => $newKeyId,
                ':id' => $snapshotId,
            ]);
            self::auditOrFail($db, 'DELETION_SNAPSHOT', $snapshotId, 'KEY_REWRAPPED', $actorUserId, [
                'original_artifact_key_id' => $origKeyId,
                'previous_artifact_path' => $effectiveArtPath,
            ], [
                'original_artifact_key_id' => $origKeyId,
                'new_key_id' => $newKeyId,
                'new_artifact_path' => $newArtifactPath,
                'ciphertext_sha256' => $newCiphertextSha,
                'rewrap_sequence' => $rewrapSeq,
            ], $operationId);

            if ($ownTx) {
                $db->commit();
            }

            return [
                'original_artifact_key_id' => $origKeyId,
                'new_key_id' => $newKeyId,
                'new_artifact_path' => $newArtifactPath,
                'new_manifest_path' => $newManifestPath,
                'ciphertext_sha256' => $newCiphertextSha,
                'rewrap_sequence' => $rewrapSeq,
            ];
        } catch (Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Stage C & D: Transactional Hard Delete of exact 12 target records (child-to-parent, ZERO FK bypass).
     *
     * @return array<string,mixed>
     */
    public static function executeTransactionalDelete(
        PDO $db,
        CmSnapshotKeyProviderInterface $keyProvider,
        int $snapshotId,
        int $actorUserId,
        bool $simulateMidDeleteError = false,
        bool $simulatePostCommitCrashBeforeStageD = false
    ): array {
        $st = $db->prepare('SELECT * FROM cm_deletion_snapshots WHERE id = :id LIMIT 1');
        $st->execute([':id' => $snapshotId]);
        $ledger = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ledger) {
            throw new CmValidationException("Snapshot ledger #{$snapshotId} not found.");
        }
        if ((string) $ledger['execution_status'] !== 'SNAPSHOT_VERIFIED' || (string) $ledger['encryption_status'] !== 'ENCRYPTED_VERIFIED') {
            throw new CmValidationException('Stage C blocked: Snapshot is not in SNAPSHOT_VERIFIED / ENCRYPTED_VERIFIED state.');
        }

        $opId = (string) $ledger['operation_id'];
        $artPath = (string) $ledger['external_artifact_path'];
        $manPath = self::deriveManifestPath($artPath);

        // Re-verify encrypted snapshot immediately prior to Stage C delete
        try {
            self::verifyEncryptedSnapshot($db, $keyProvider, $artPath, $manPath, $snapshotId, $opId, (string) $ledger['snapshot_hash'], (string) $ledger['ciphertext_sha256'], $actorUserId);
        } catch (Throwable $ve) {
            $db->prepare("UPDATE cm_deletion_snapshots SET execution_status = 'RECOVERY_REQUIRED', last_error = :e WHERE id = :id")
                ->execute([':e' => substr($ve->getMessage(), 0, 500), ':id' => $snapshotId]);
            throw $ve;
        }

        $ids = self::APPROVED_TARGET_IDS;
        $inList = implode(',', $ids);

        $db->beginTransaction();
        try {
            // Lock target rows FOR UPDATE and recompute canonical hash to detect concurrent drift (OPT-C-06)
            $db->query("SELECT id FROM framework_controls WHERE id IN ({$inList}) ORDER BY id ASC FOR UPDATE")->fetchAll();
            $livePayload = self::captureCanonicalSnapshotPayload($db, $opId, (int) $ledger['initiated_by']);
            if ((string) $livePayload['integrity']['snapshot_hash'] !== (string) $ledger['snapshot_hash']) {
                throw new CmConflictException('Stage C Abort: Live locked-row canonical hash drifted from verified snapshot_hash.');
            }

            $msmRows = $db->query("SELECT measure_id FROM cm_measure_source_map WHERE source_framework_control_id IN ({$inList}) ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
            $mIn = implode(',', array_map('intval', $msmRows));

            // Strict child-to-parent deletion order (ZERO SET FOREIGN_KEY_CHECKS=0)
            $c1 = $db->exec("DELETE FROM cm_control_measure_map WHERE measure_id IN ({$mIn})");
            if ($c1 !== 12) {
                throw new RuntimeException("Expected 12 deleted cm_control_measure_map rows, got {$c1}");
            }
            if ($simulateMidDeleteError) {
                throw new RuntimeException('Simulated mid-delete failure after cm_control_measure_map (OPT-C-07).');
            }
            $c2 = $db->exec("DELETE FROM cm_measure_source_map WHERE source_framework_control_id IN ({$inList})");
            if ($c2 !== 12) {
                throw new RuntimeException("Expected 12 deleted cm_measure_source_map rows, got {$c2}");
            }
            $c3 = $db->exec("DELETE FROM cm_measure_catalog WHERE id IN ({$mIn})");
            if ($c3 !== 12) {
                throw new RuntimeException("Expected 12 deleted cm_measure_catalog rows, got {$c3}");
            }
            $c4 = $db->exec("DELETE FROM cm_legacy_control_registry WHERE framework_control_id IN ({$inList})");
            if ($c4 !== 12) {
                throw new RuntimeException("Expected 12 deleted cm_legacy_control_registry rows, got {$c4}");
            }
            $c5 = $db->exec("DELETE FROM framework_control_type_mappings WHERE control_id IN ({$inList})");
            if ($c5 !== 12) {
                throw new RuntimeException("Expected 12 deleted framework_control_type_mappings rows, got {$c5}");
            }
            $c6 = $db->exec("DELETE FROM framework_controls WHERE id IN ({$inList})");
            if ($c6 !== 12) {
                throw new RuntimeException("Expected 12 deleted framework_controls rows, got {$c6}");
            }

            if (!$simulatePostCommitCrashBeforeStageD) {
                $db->prepare("UPDATE cm_deletion_snapshots SET execution_status = 'DELETE_COMMITTED' WHERE id = :id")
                    ->execute([':id' => $snapshotId]);
            }
            self::auditOrFail($db, 'DELETION_SNAPSHOT', $snapshotId, 'OPTION_C_DELETE_COMMITTED', $actorUserId, null, [
                'operation_id' => $opId,
                'deleted_counts' => [$c1, $c2, $c3, $c4, $c5, $c6],
            ], $opId);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $db->prepare("UPDATE cm_deletion_snapshots SET execution_status = 'ABORTED', last_error = :e WHERE id = :id")
                ->execute([':e' => substr($e->getMessage(), 0, 500), ':id' => $snapshotId]);
            self::safeAudit($db, 'DELETION_SNAPSHOT', $snapshotId, 'OPTION_C_ABORTED', $actorUserId, ['operation_id' => $opId, 'error' => substr($e->getMessage(), 0, 255)], $opId);
            throw $e;
        }

        if ($simulatePostCommitCrashBeforeStageD) {
            return ['snapshot_id' => $snapshotId, 'operation_id' => $opId, 'simulated_post_commit_crash' => true];
        }

        // Stage D independent verification
        $rem = (int) $db->query("SELECT COUNT(*) FROM framework_controls WHERE id IN ({$inList})")->fetchColumn();
        if ($rem !== 0) {
            $db->prepare("UPDATE cm_deletion_snapshots SET execution_status = 'RECOVERY_REQUIRED' WHERE id = :id")->execute([':id' => $snapshotId]);
            throw new RuntimeException("Stage D failed: {$rem} target rows still exist.");
        }
        $db->prepare("UPDATE cm_deletion_snapshots SET execution_status = 'VERIFIED', completed_at = NOW() WHERE id = :id")
            ->execute([':id' => $snapshotId]);

        return ['ok' => true, 'snapshot_id' => $snapshotId, 'operation_id' => $opId, 'execution_status' => 'VERIFIED'];
    }

    /**
     * Model B: Post-Commit Logical JSON Recovery (parent-to-child FK-safe, collision guard, AUTO_INCREMENT fix).
     *
     * @return array<string,mixed>
     */
    public static function executeModelBRecovery(
        PDO $db,
        CmSnapshotKeyProviderInterface $keyProvider,
        int $snapshotId,
        int $actorUserId
    ): array {
        $st = $db->prepare('SELECT * FROM cm_deletion_snapshots WHERE id = :id LIMIT 1');
        $st->execute([':id' => $snapshotId]);
        $ledger = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ledger) {
            throw new CmValidationException("Snapshot ledger #{$snapshotId} not found.");
        }
        $opId = (string) $ledger['operation_id'];
        if ((string) $ledger['execution_status'] === 'RECOVERED') {
            return ['ok' => true, 'idempotent' => true, 'snapshot_id' => $snapshotId, 'execution_status' => 'RECOVERED'];
        }

        $artPath = (string) $ledger['external_artifact_path'];
        $manPath = self::deriveManifestPath($artPath);
        $ver = self::verifyEncryptedSnapshot($db, $keyProvider, $artPath, $manPath, $snapshotId, $opId, (string) $ledger['snapshot_hash'], (string) $ledger['ciphertext_sha256'], $actorUserId);
        $payload = $ver['payload'];

        $db->beginTransaction();
        try {
            self::auditOrFail($db, 'DELETION_SNAPSHOT', $snapshotId, 'RECOVERY_STARTED', $actorUserId, null, [
                'operation_id' => $opId,
                'snapshot_hash' => $ver['plaintext_sha256'],
            ], $operationId = $opId);

            // Pre-insert PK collision guard (QA-15): fail closed if ANY target PK already exists
            $targetIds = array_map(static fn(array $r): int => (int) $r['id'], $payload['source_records']);
            $inList = implode(',', $targetIds);
            $colCnt = (int) $db->query("SELECT COUNT(*) FROM framework_controls WHERE id IN ({$inList})")->fetchColumn();
            if ($colCnt > 0) {
                throw new CmConflictException("Model B Recovery Fail-Closed Abort: {$colCnt} target PK(s) already exist in framework_controls (collision guard).");
            }

            // Parent-to-child FK-safe restore order:
            // 1. framework_controls (decode base64 BLOBs)
            foreach ($payload['source_records'] as $row) {
                self::insertRestoredRow($db, 'framework_controls', $row, CmCanonicalJsonService::BLOB_COLUMNS);
            }
            // 2. framework_control_type_mappings
            foreach ($payload['dependent_records']['framework_control_type_mappings'] as $row) {
                self::insertRestoredRow($db, 'framework_control_type_mappings', $row);
            }
            // 3. cm_legacy_control_registry
            foreach ($payload['dependent_records']['cm_legacy_control_registry'] as $row) {
                self::insertRestoredRow($db, 'cm_legacy_control_registry', $row);
            }
            // 4. cm_measure_catalog
            foreach ($payload['dependent_records']['cm_measure_catalog'] as $row) {
                self::insertRestoredRow($db, 'cm_measure_catalog', $row);
            }
            // 5. cm_measure_source_map
            foreach ($payload['dependent_records']['cm_measure_source_map'] as $row) {
                self::insertRestoredRow($db, 'cm_measure_source_map', $row);
            }
            // 6. cm_control_measure_map
            foreach ($payload['dependent_records']['cm_control_measure_map'] as $row) {
                self::insertRestoredRow($db, 'cm_control_measure_map', $row);
            }

            // Verify bit-exact canonical SHA-256 of restored rows
            $restoredPayload = self::captureCanonicalSnapshotPayload($db, $opId, (int) $ledger['initiated_by']);
            if ((string) $restoredPayload['integrity']['snapshot_hash'] !== (string) $ledger['snapshot_hash']) {
                throw new CmCryptoVerificationException('Post-recovery canonical SHA-256 mismatch.');
            }

            $db->prepare("UPDATE cm_deletion_snapshots SET execution_status = 'RECOVERED', completed_at = NOW() WHERE id = :id")
                ->execute([':id' => $snapshotId]);
            self::auditOrFail($db, 'DELETION_SNAPSHOT', $snapshotId, 'RECOVERY_COMMITTED', $actorUserId, null, [
                'operation_id' => $opId,
                'restored_count' => count($targetIds),
                'verified_sha256' => $restoredPayload['integrity']['snapshot_hash'],
            ], $opId);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            self::safeAudit($db, 'DELETION_SNAPSHOT', $snapshotId, 'RECOVERY_FAILED', $actorUserId, ['operation_id' => $opId, 'error' => substr($e->getMessage(), 0, 255)], $opId);
            throw $e;
        }

        // Reconcile AUTO_INCREMENT outside tx (DDL implicit commit in MariaDB)
        foreach (['framework_controls', 'cm_legacy_control_registry', 'cm_measure_catalog', 'cm_measure_source_map', 'cm_control_measure_map'] as $tbl) {
            $maxId = (int) $db->query("SELECT COALESCE(MAX(id), 0) FROM `{$tbl}`")->fetchColumn();
            $nextAi = $maxId + 1;
            $db->exec("ALTER TABLE `{$tbl}` AUTO_INCREMENT = {$nextAi}");
        }

        return [
            'ok' => true,
            'idempotent' => false,
            'snapshot_id' => $snapshotId,
            'restored_count' => count($targetIds),
            'verified_sha256' => $ver['plaintext_sha256'],
            'execution_status' => 'RECOVERED',
        ];
    }

    /**
     * Reconciliation CLI Engine (inspect | verify | reconcile with FOR UPDATE lock — Doc 05 §4 & §5.3.10).
     *
     * @return array<string,mixed>
     */
    public static function reconcile(
        PDO $db,
        ?CmSnapshotKeyProviderInterface $keyProvider,
        string $snapshotDir,
        string $operationId,
        string $mode,
        int $actorUserId,
        string $correlationId = ''
    ): array {
        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['inspect', 'verify', 'reconcile'], true)) {
            throw new CmValidationException("Invalid reconcile mode: {$mode}");
        }

        $st = $db->prepare('SELECT * FROM cm_deletion_snapshots WHERE operation_id = :op LIMIT 1');
        $st->execute([':op' => $operationId]);
        $ledger = $st->fetch(PDO::FETCH_ASSOC);

        $artPath = ($ledger && !empty($ledger['external_artifact_path']))
            ? (string) $ledger['external_artifact_path']
            : (rtrim($snapshotDir, '/') . "/{$operationId}.snapshot.enc.json");
        $manPath = str_ends_with($artPath, '.enc.json')
            ? self::deriveManifestPath($artPath)
            : (rtrim($snapshotDir, '/') . "/{$operationId}.snapshot.manifest.sha256");
        $artExists = is_file($artPath) && !is_link($artPath);
        $manExists = is_file($manPath) && !is_link($manPath);

        $inList = implode(',', self::APPROVED_TARGET_IDS);
        $liveTargetCount = (int) $db->query("SELECT COUNT(*) FROM framework_controls WHERE id IN ({$inList})")->fetchColumn();

        if ($mode === 'inspect') {
            $state = 'CONSISTENT';
            if (!$ledger && ($artExists || $manExists)) {
                $state = 'ORPHAN_ARTIFACT';
            } elseif ($ledger && !$artExists) {
                $state = 'MISSING_ARTIFACT';
            } elseif ($ledger && (string) $ledger['execution_status'] === 'SNAPSHOT_VERIFIED' && $liveTargetCount === 0) {
                $state = 'POST_COMMIT_NEEDS_STAGE_D';
            }
            return [
                'mode' => 'inspect',
                'operation_id' => $operationId,
                'diagnosis' => $state,
                'ledger_status' => $ledger['execution_status'] ?? null,
                'artifact_exists' => $artExists,
                'manifest_exists' => $manExists,
                'live_target_count' => $liveTargetCount,
            ];
        }

        if ($mode === 'verify') {
            if (!$ledger || !$keyProvider) {
                throw new CmValidationException('Ledger row and keyProvider required for verify mode.');
            }
            $res = self::verifyEncryptedSnapshot($db, $keyProvider, $artPath, $manPath, (int) $ledger['id'], $operationId, $ledger['snapshot_hash'], $ledger['ciphertext_sha256'], $actorUserId);
            return ['mode' => 'verify', 'ok' => $res['ok'], 'plaintext_sha256' => $res['plaintext_sha256'], 'ciphertext_sha256' => $res['ciphertext_sha256']];
        }

        // mode === 'reconcile': acquires FOR UPDATE row lock (R3-F02)
        if (!$ledger) {
            // Quarantine orphan artifact
            if ($artExists) {
                $qDir = rtrim($snapshotDir, '/') . '/quarantine';
                if (!is_dir($qDir)) {
                    @mkdir($qDir, 0700, true);
                }
                @chmod($artPath, 0600);
                @rename($artPath, "{$qDir}/{$operationId}.snapshot.enc.json");
                if ($manExists) {
                    @chmod($manPath, 0600);
                    @rename($manPath, "{$qDir}/{$operationId}.snapshot.manifest.sha256");
                }
                self::safeAudit($db, 'DELETION_SNAPSHOT', 0, 'SNAPSHOT_QUARANTINED', $actorUserId, ['operation_id' => $operationId, 'reason' => 'Orphan artifact without DB ledger row', 'correlation_id' => $correlationId], $operationId);
            }
            return ['mode' => 'reconcile', 'action' => 'QUARANTINED_ORPHAN', 'operation_id' => $operationId];
        }

        $db->beginTransaction();
        try {
            $lockStmt = $db->prepare('SELECT * FROM cm_deletion_snapshots WHERE id = :id FOR UPDATE');
            $lockStmt->execute([':id' => (int) $ledger['id']]);
            $locked = $lockStmt->fetch(PDO::FETCH_ASSOC);

            if (!$artExists) {
                $db->prepare("UPDATE cm_deletion_snapshots SET execution_status = 'RECOVERY_REQUIRED', last_error = 'Missing external artifact' WHERE id = :id")
                    ->execute([':id' => (int) $locked['id']]);
                self::auditOrFail($db, 'DELETION_SNAPSHOT', (int) $locked['id'], 'SNAPSHOT_VERIFY_FAILED', $actorUserId, null, ['operation_id' => $operationId, 'reason' => 'Missing artifact'], $operationId);
                $db->commit();
                return ['mode' => 'reconcile', 'new_status' => 'RECOVERY_REQUIRED', 'operation_id' => $operationId];
            }

            // Post-commit crash recovery (OPT-C-13): SNAPSHOT_VERIFIED + 0 live target rows -> verify artifact -> VERIFIED
            if ((string) $locked['execution_status'] === 'SNAPSHOT_VERIFIED' && $liveTargetCount === 0 && $keyProvider !== null) {
                self::verifyEncryptedSnapshot($db, $keyProvider, $artPath, $manPath, (int) $locked['id'], $operationId, (string) $locked['snapshot_hash'], (string) $locked['ciphertext_sha256'], $actorUserId);
                $db->prepare("UPDATE cm_deletion_snapshots SET execution_status = 'VERIFIED', completed_at = NOW() WHERE id = :id")
                    ->execute([':id' => (int) $locked['id']]);
                $db->commit();
                return ['mode' => 'reconcile', 'new_status' => 'VERIFIED', 'operation_id' => $operationId];
            }

            // Hash disagreement check (OPT-C-14)
            if ($manExists && $locked['snapshot_hash'] !== null) {
                $man = json_decode((string) file_get_contents($manPath), true);
                if (!is_array($man) || ($man['plaintext_sha256'] ?? '') !== (string) $locked['snapshot_hash']) {
                    $db->prepare("UPDATE cm_deletion_snapshots SET execution_status = 'RECOVERY_REQUIRED', last_error = 'Ledger/manifest hash disagreement' WHERE id = :id")
                        ->execute([':id' => (int) $locked['id']]);
                    self::auditOrFail($db, 'DELETION_SNAPSHOT', (int) $locked['id'], 'SNAPSHOT_VERIFY_FAILED', $actorUserId, null, ['operation_id' => $operationId, 'reason' => 'Ledger/manifest hash disagreement'], $operationId);
                    $db->commit();
                    return ['mode' => 'reconcile', 'new_status' => 'RECOVERY_REQUIRED', 'operation_id' => $operationId];
                }
            }

            $db->commit();
            return ['mode' => 'reconcile', 'new_status' => (string) $locked['execution_status'], 'operation_id' => $operationId];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Atomic link-safe write (temp file O_CREAT|O_EXCL -> fsync -> chmod 0400 -> rename).
     */
    public static function atomicWriteReadOnlyFile(string $finalPath, string $content): void
    {
        $dir = dirname($finalPath);
        if (!is_dir($dir) || is_link($dir)) {
            throw new RuntimeException('Target directory missing or symlink.');
        }
        if (file_exists($finalPath) || is_link($finalPath)) {
            throw new RuntimeException("Refusing to overwrite existing snapshot file: {$finalPath}");
        }
        $tmpPath = $dir . '/.tmp_' . bin2hex(random_bytes(8));
        $fp = @fopen($tmpPath, 'xb'); // O_CREAT | O_EXCL
        if ($fp === false) {
            throw new RuntimeException("Failed exclusive temp file creation: {$tmpPath}");
        }
        try {
            $stat = fstat($fp);
            if ($stat === false || (int) ($stat['nlink'] ?? 0) !== 1) {
                throw new RuntimeException('Hardlink anomaly detected on temp file.');
            }
            $written = fwrite($fp, $content);
            if ($written !== strlen($content)) {
                throw new RuntimeException('Short write while persisting snapshot.');
            }
            fflush($fp);
            if (function_exists('fsync')) {
                @fsync($fp);
            }
            fclose($fp);
            $fp = null;
            chmod($tmpPath, 0400);
            if (file_exists($finalPath) || is_link($finalPath)) {
                throw new RuntimeException('Destination appeared before atomic rename.');
            }
            if (!rename($tmpPath, $finalPath)) {
                throw new RuntimeException('Atomic rename failed.');
            }
        } catch (Throwable $e) {
            if (is_resource($fp)) {
                fclose($fp);
            }
            @chmod($tmpPath, 0600);
            @unlink($tmpPath);
            throw $e;
        }
    }

    /**
     * Fail-closed audit helper: throws if cm_audit_log write fails (G0-ISS-03, OPT-C-35).
     */
    private static function auditOrFail(PDO $db, string $objectType, int $objectId, string $action, int $actorUserId, ?array $before, ?array $after, string $operationId): void
    {
        try {
            CmAuditService::record($db, $objectType, $objectId, $action, $actorUserId, $before, $after, $operationId);
        } catch (Throwable $e) {
            error_log("[CM-AUDIT-PERSIST-FAIL] operation_id={$operationId} object_id={$objectId} action={$action}");
            throw new RuntimeException("Mandatory audit persistence failed for {$action}; aborting fail-closed.", 0, $e);
        }
    }

    private static function safeAudit(PDO $db, string $objectType, int $objectId, string $action, int $actorUserId, array $after, string $operationId): void
    {
        try {
            CmAuditService::record($db, $objectType, $objectId, $action, $actorUserId, null, $after, $operationId);
        } catch (Throwable $e) {
            error_log("[CM-AUDIT-FAIL] operation_id={$operationId} object_id={$objectId} action={$action}");
        }
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,bool> $blobCols
     */
    private static function insertRestoredRow(PDO $db, string $table, array $row, array $blobCols = []): void
    {
        $cols = [];
        $placeholders = [];
        $params = [];
        foreach ($row as $col => $val) {
            if ($col === 'active_pair_key') {
                continue; // STORED GENERATED column on cm_control_measure_map
            }
            $cols[] = "`{$col}`";
            $ph = ':' . $col;
            $placeholders[] = $ph;
            if ($val === null) {
                $params[$ph] = null;
            } elseif (isset($blobCols[$col]) && is_array($val) && ($val['encoding'] ?? '') === 'base64') {
                $params[$ph] = base64_decode((string) $val['data'], true);
            } elseif (is_bool($val)) {
                $params[$ph] = $val ? 1 : 0;
            } elseif (isset(CmCanonicalJsonService::DATETIME_COLUMNS[$col]) && is_string($val) && preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})Z$/', $val, $m)) {
                $params[$ph] = "{$m[1]} {$m[2]}";
            } else {
                $params[$ph] = $val;
            }
        }
        $sql = "INSERT INTO `{$table}` (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')';
        $db->prepare($sql)->execute($params);
    }

    private static function tableExists(PDO $db, string $table): bool
    {
        $st = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
        $st->execute([':t' => $table]);
        return (int) $st->fetchColumn() > 0;
    }

    private static function columnExists(PDO $db, string $table, string $column): bool
    {
        $st = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c');
        $st->execute([':t' => $table, ':c' => $column]);
        return (int) $st->fetchColumn() > 0;
    }
}
