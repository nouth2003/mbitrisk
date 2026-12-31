<?php
declare(strict_types=1);

namespace Cm;

use PDO;
use RuntimeException;

require_once __DIR__ . '/CmAuditService.php';
require_once __DIR__ . '/CmImportV2SchemaSpec.php';
require_once __DIR__ . '/CmImportV2FeatureGate.php';

/**
 * Authoritative Migration 152 Marker Recorder (AUD-R1-03 — Option B Controlled Migration Runner).
 *
 * Governance & Safety Contract:
 * - Single authoritative writer for `settings.cm_migration_152_version = '152'`.
 * - Does NOT alter historical `152_cm_import_v2_and_option_c_snapshots.sql`.
 * - Requires explicit target database confirmation (`SELECT DATABASE() === $expectedDatabase`).
 * - Requires authorized System Admin / Governance Admin actor (rejects unauthorized callers fail-closed).
 * - Executes full read-only `CmImportV2FeatureGate::validateSchema()` BEFORE recording the marker;
 *   any missing/partial/mismatched table, column, type, index, FK, or generated expression aborts fail-closed.
 * - Idempotent on repeat execution; records `MIGRATION_152_MARKER_RECORDED` in `cm_audit_log`.
 */
final class CmImportV2MigrationMarkerService
{
    /**
     * Verify complete Migration 152 schema on `$expectedDatabase` and record marker `'152'` atomically.
     *
     * @param array<string,mixed>|null $specOverride Optional spec override for fault-injection testing only.
     * @return array{ok:bool,database:string,marker_setting:string,marker_value:string,idempotent:bool}
     */
    public static function recordVerifiedMarker(
        PDO $db,
        string $expectedDatabase,
        int $actorUserId,
        ?array $specOverride = null
    ): array {
        if ($actorUserId <= 0) {
            throw new CmAuthorizationException('Unauthorized: valid positive actor user ID is required to record migration marker.');
        }
        // Require System Admin (user.admin = 1) to write migration version marker
        $uStmt = $db->prepare('SELECT admin FROM user WHERE value = :uid LIMIT 1');
        $uStmt->execute([':uid' => $actorUserId]);
        $isAdmin = (int) $uStmt->fetchColumn();
        if ($isAdmin !== 1) {
            throw new CmAuthorizationException('Unauthorized: System Admin authority required to record Migration 152 marker.');
        }

        $activeDb = (string) $db->query('SELECT DATABASE()')->fetchColumn();
        if ($activeDb === '' || $activeDb !== $expectedDatabase) {
            throw new RuntimeException("DATABASE_MISMATCH: Active database '{$activeDb}' does not match confirmed target '{$expectedDatabase}'.");
        }

        $spec = $specOverride ?? CmImportV2SchemaSpec::getSpecification();
        $issues = CmImportV2FeatureGate::validateSchema($db, $spec, ['skip_migration_version_check' => true]);
        if ($issues !== []) {
            throw new RuntimeException('SCHEMA_VERIFICATION_FAILED: Refusing to record Migration 152 marker (' . implode(', ', array_slice($issues, 0, 5)) . ').');
        }

        $settingName = (string) ($spec['migration_setting'] ?? CmImportV2SchemaSpec::MIGRATION_SETTING_NAME);
        $approvedVer = (string) ($spec['approved_migration_version'] ?? CmImportV2SchemaSpec::APPROVED_MIGRATION_VERSION);

        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $curStmt = $db->prepare('SELECT value FROM settings WHERE name = :n LIMIT 1 FOR UPDATE');
            $curStmt->execute([':n' => $settingName]);
            $prevVal = $curStmt->fetchColumn();
            $alreadySet = ($prevVal !== false && trim((string) $prevVal) === $approvedVer);

            $db->prepare('INSERT INTO settings (name, value) VALUES (:n, :v) ON DUPLICATE KEY UPDATE value = VALUES(value)')
                ->execute([':n' => $settingName, ':v' => $approvedVer]);

            CmAuditService::record($db, 'MIGRATION', 152, 'MIGRATION_152_MARKER_RECORDED', $actorUserId, [
                'database' => $activeDb,
                'previous_value' => $prevVal === false ? null : (string) $prevVal,
            ], [
                'database' => $activeDb,
                'setting' => $settingName,
                'version' => $approvedVer,
                'spec_version' => (string) ($spec['spec_version'] ?? CmImportV2SchemaSpec::SPEC_VERSION),
                'idempotent' => $alreadySet,
            ], CmAuditService::uuidV4());

            if ($ownTx) {
                $db->commit();
            }

            return [
                'ok' => true,
                'database' => $activeDb,
                'marker_setting' => $settingName,
                'marker_value' => $approvedVer,
                'idempotent' => $alreadySet,
            ];
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
