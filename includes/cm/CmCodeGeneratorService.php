<?php
declare(strict_types=1);

namespace Cm;

use PDO;
use PDOException;

/**
 * Control Code V2 Generator (DEC-CODE-01 .. DEC-CODE-08).
 *
 * Formats:
 * - Control Family:           CF-001           (3-digit global sequence, CONTROL_FAMILY_V2)
 * - Security Control:         CLOUD-SC-001     (3-digit per-Team sequence, SC_TEAM:{TEAM_PREFIX})
 * - Control Measure (New):    CM-0001          (4-digit global sequence, MEASURE_V2, cross-table collision-skip)
 *
 * Guarantees:
 * - InnoDB row-level locking (`SELECT ... FOR UPDATE`) on `cm_code_sequences`.
 * - Permanent code reservation in `cm_issued_code_registry` (zero reuse after soft-delete/archive).
 * - Deadlock / lock-wait retry (up to 3 attempts) when caller does not own an outer transaction.
 * - Cross-table collision skip for CM-0001 against Legacy Controls (`framework_controls.control_number`,
 *   `cm_measure_source_map.source_control_number`) and existing Measures (`cm_measure_catalog.measure_code`).
 * - Fail-closed on missing/invalid `team.prefix` or `team.status = 'INACTIVE'` for Security Controls.
 * - Strictly isolated from Risk Management and Center Prefix.
 */
final class CmCodeGeneratorService
{
    private const MAX_COLLISION_SKIP = 1000;
    private const MAX_DEADLOCK_RETRIES = 3;

    public static function hasSchema(PDO $db): bool
    {
        $stmt = $db->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cm_code_sequences'"
        );
        return $stmt && (int) $stmt->fetchColumn() > 0;
    }

    public static function hasRegistrySchema(PDO $db): bool
    {
        $stmt = $db->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cm_issued_code_registry'"
        );
        return $stmt && (int) $stmt->fetchColumn() > 0;
    }

    public static function nextControlFamilyCode(PDO $db, int $actorUserId = 0): string
    {
        return self::allocateWithRetry(
            $db,
            'CONTROL_FAMILY',
            'CONTROL_FAMILY_V2',
            'CF',
            3,
            null,
            $actorUserId
        );
    }

    public static function nextSecurityControlCode(PDO $db, int $primaryTeamId = 0, int $actorUserId = 0): string
    {
        if ($primaryTeamId <= 0) {
            throw new CmValidationException('primary_team_id is required to generate a Team-prefixed Security Control code (DEC-CODE-02).');
        }

        $teamPrefix = self::resolveAndValidateActiveTeamPrefix($db, $primaryTeamId);
        $seqKey = 'SC_TEAM:' . $teamPrefix;
        $codePrefix = $teamPrefix . '-SC';

        return self::allocateWithRetry(
            $db,
            'SECURITY_CONTROL',
            $seqKey,
            $codePrefix,
            3,
            $primaryTeamId,
            $actorUserId
        );
    }

    /**
     * Generate a 4-digit Team-prefixed Security Control code (e.g. SECOPS-0001, SECOPS-0002).
     */
    public static function nextTeamPrefixedSecurityControlCode(PDO $db, int $primaryTeamId = 0, int $actorUserId = 0): string
    {
        if ($primaryTeamId <= 0) {
            throw new CmValidationException('primary_team_id is required to generate a Team-prefixed Security Control code.');
        }

        $teamPrefix = self::resolveAndValidateActiveTeamPrefix($db, $primaryTeamId);
        $seqKey = 'SC_PREFIX:' . $teamPrefix;

        return self::allocateWithRetry(
            $db,
            'SECURITY_CONTROL',
            $seqKey,
            $teamPrefix,
            4,
            $primaryTeamId,
            $actorUserId
        );
    }

    public static function nextMeasureCode(PDO $db, int $actorUserId = 0): string
    {
        return self::allocateWithRetry(
            $db,
            'MEASURE',
            'MEASURE_V2',
            'CM',
            4,
            null,
            $actorUserId
        );
    }

    /**
     * Link a generated (or explicitly imported) code to its persisted entity_id in cm_issued_code_registry.
     */
    public static function bindIssuedCodeEntity(
        PDO $db,
        string $code,
        string $entityType,
        int $entityId,
        ?int $teamId = null,
        int $actorUserId = 0
    ): void {
        $code = trim($code);
        if ($code === '' || $entityId <= 0 || !self::hasRegistrySchema($db)) {
            return;
        }
        $stmt = $db->prepare(
            'INSERT INTO cm_issued_code_registry (code, entity_type, entity_id, team_id, issued_by)
             VALUES (:code, :etype, :eid, :tid, :uid)
             ON DUPLICATE KEY UPDATE entity_id = COALESCE(entity_id, VALUES(entity_id))'
        );
        $stmt->execute([
            ':code' => substr($code, 0, 64),
            ':etype' => $entityType,
            ':eid' => $entityId,
            ':tid' => ($teamId !== null && $teamId > 0) ? $teamId : null,
            ':uid' => max(0, $actorUserId),
        ]);
    }

    /**
     * Fail-closed lookup of Team Prefix & active status for Security Control code generation.
     */
    private static function resolveAndValidateActiveTeamPrefix(PDO $db, int $teamId): string
    {
        $hasStatus = self::columnExists($db, 'team', 'status');
        $hasPrefix = self::columnExists($db, 'team', 'prefix');
        if (!$hasPrefix) {
            throw new CmValidationException('Team Prefix schema (team.prefix) is not installed (Migration 149 required).');
        }

        $sql = $hasStatus
            ? 'SELECT value, name, prefix, status FROM team WHERE value = :id LIMIT 1'
            : "SELECT value, name, prefix, 'ACTIVE' AS status FROM team WHERE value = :id LIMIT 1";
        $stmt = $db->prepare($sql);
        $stmt->execute([':id' => $teamId]);
        $team = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$team) {
            throw new CmValidationException("Primary Team #{$teamId} not found.");
        }
        if (strtoupper((string) ($team['status'] ?? 'ACTIVE')) !== 'ACTIVE') {
            throw new CmValidationException("Team '{$team['name']}' is INACTIVE and cannot create new Security Controls (DEC-CODE-07).");
        }

        $prefix = strtoupper(trim((string) ($team['prefix'] ?? '')));
        if ($prefix === '') {
            throw new CmValidationException("Team '{$team['name']}' does not have a Team Prefix assigned. Assign an immutable Team Prefix before creating Security Controls.");
        }
        if (!preg_match('/^[A-Z0-9]{1,10}$/', $prefix)) {
            throw new CmValidationException("Team '{$team['name']}' has an invalid Team Prefix '{$prefix}'.");
        }

        return $prefix;
    }

    private static function allocateWithRetry(
        PDO $db,
        string $entityType,
        string $sequenceKey,
        string $codePrefix,
        int $padLength,
        ?int $teamId,
        int $actorUserId
    ): string {
        if (!self::hasSchema($db)) {
            throw new CmValidationException('Code sequence schema (cm_code_sequences) is not installed.');
        }

        $inOuterTx = $db->inTransaction();
        $maxAttempts = $inOuterTx ? 1 : self::MAX_DEADLOCK_RETRIES;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return self::allocateOnce($db, $entityType, $sequenceKey, $codePrefix, $padLength, $teamId, $actorUserId);
            } catch (PDOException $e) {
                $errNo = (int) ($e->errorInfo[1] ?? 0);
                $isRetryable = in_array($errNo, [1205, 1213, 1062], true);
                if (!$isRetryable || $attempt >= $maxAttempts) {
                    throw $e;
                }
                usleep($attempt * 50000);
            }
        }

        throw new CmConflictException('Unable to allocate code after retry exhaustion for: ' . $sequenceKey);
    }

    private static function allocateOnce(
        PDO $db,
        string $entityType,
        string $sequenceKey,
        string $codePrefix,
        int $padLength,
        ?int $teamId,
        int $actorUserId
    ): string {
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            // Lazily ensure sequence row exists (race-safe via INSERT IGNORE before FOR UPDATE)
            $insSeq = $db->prepare(
                'INSERT IGNORE INTO cm_code_sequences
                    (sequence_key, entity_type, prefix, pad_length, last_value, is_active)
                 VALUES (:k, :etype, :p, :pad, 0, 1)'
            );
            $insSeq->execute([
                ':k' => $sequenceKey,
                ':etype' => $entityType,
                ':p' => $codePrefix,
                ':pad' => $padLength,
            ]);

            $stmt = $db->prepare(
                'SELECT sequence_key, prefix, pad_length, last_value, is_active
                 FROM cm_code_sequences
                 WHERE sequence_key = :k
                 FOR UPDATE'
            );
            $stmt->execute([':k' => $sequenceKey]);
            $seq = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$seq || (int) ($seq['is_active'] ?? 0) !== 1) {
                throw new CmValidationException('Code sequence is missing or inactive: ' . $sequenceKey);
            }

            $prefix = trim((string) ($seq['prefix'] ?? $codePrefix));
            $pad = (int) ($seq['pad_length'] ?? $padLength);
            if ($prefix === '' || $pad < 1 || $pad > 12) {
                throw new CmValidationException('Invalid sequence configuration for: ' . $sequenceKey);
            }

            $nextVal = (int) $seq['last_value'];
            $candidate = null;

            for ($skip = 0; $skip < self::MAX_COLLISION_SKIP; $skip++) {
                $nextVal++;
                $tryCode = $prefix . '-' . str_pad((string) $nextVal, $pad, '0', STR_PAD_LEFT);
                if (!self::codeExistsAnywhere($db, $entityType, $tryCode)) {
                    $candidate = $tryCode;
                    break;
                }
            }

            if ($candidate === null) {
                throw new CmConflictException('Unable to allocate unique code within collision skip limit for: ' . $sequenceKey);
            }

            $upd = $db->prepare('UPDATE cm_code_sequences SET last_value = :v WHERE sequence_key = :k');
            $upd->execute([':v' => $nextVal, ':k' => $sequenceKey]);

            if (self::hasRegistrySchema($db)) {
                $reg = $db->prepare(
                    'INSERT INTO cm_issued_code_registry (code, entity_type, entity_id, team_id, issued_by)
                     VALUES (:c, :etype, NULL, :tid, :uid)'
                );
                $reg->execute([
                    ':c' => $candidate,
                    ':etype' => $entityType,
                    ':tid' => ($teamId !== null && $teamId > 0) ? $teamId : null,
                    ':uid' => max(0, $actorUserId),
                ]);
            }

            if ($ownTx) {
                $db->commit();
            }
            return $candidate;
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    private static function codeExistsAnywhere(PDO $db, string $entityType, string $candidate): bool
    {
        if (self::hasRegistrySchema($db)) {
            $chk = $db->prepare('SELECT 1 FROM cm_issued_code_registry WHERE code = :c LIMIT 1');
            $chk->execute([':c' => $candidate]);
            if ($chk->fetchColumn()) {
                return true;
            }
        }

        if ($entityType === 'CONTROL_FAMILY') {
            $chk = $db->prepare('SELECT 1 FROM cm_control_families WHERE family_code = :c LIMIT 1');
            $chk->execute([':c' => $candidate]);
            return (bool) $chk->fetchColumn();
        }

        if ($entityType === 'SECURITY_CONTROL') {
            $chk = $db->prepare('SELECT 1 FROM ce_control_library WHERE control_id = :c LIMIT 1');
            $chk->execute([':c' => $candidate]);
            return (bool) $chk->fetchColumn();
        }

        if ($entityType === 'MEASURE') {
            // Check existing Measure Catalog + ALL Legacy Controls + bound source numbers (DEC-CODE-04)
            $chk = $db->prepare('SELECT 1 FROM cm_measure_catalog WHERE measure_code = :c LIMIT 1');
            $chk->execute([':c' => $candidate]);
            if ($chk->fetchColumn()) {
                return true;
            }

            $chkFc = $db->prepare('SELECT 1 FROM framework_controls WHERE control_number = :c LIMIT 1');
            $chkFc->execute([':c' => $candidate]);
            if ($chkFc->fetchColumn()) {
                return true;
            }

            if (self::tableExists($db, 'cm_measure_source_map')) {
                $chkMsm = $db->prepare('SELECT 1 FROM cm_measure_source_map WHERE source_control_number = :c LIMIT 1');
                $chkMsm->execute([':c' => $candidate]);
                if ($chkMsm->fetchColumn()) {
                    return true;
                }
            }
            return false;
        }

        return false;
    }

    private static function tableExists(PDO $db, string $table): bool
    {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t'
        );
        $stmt->execute([':t' => $table]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private static function columnExists(PDO $db, string $table, string $column): bool
    {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
        );
        $stmt->execute([':t' => $table, ':c' => $column]);
        return (int) $stmt->fetchColumn() > 0;
    }
}
