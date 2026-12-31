<?php
declare(strict_types=1);

namespace Cm;

use PDO;

require_once __DIR__ . '/CmAuditService.php';

/**
 * LEG-P2-02: Backend Read-Only & cm_bridge Protection Guard for Legacy Controls.
 *
 * Defense-in-depth:
 *  1. Unconditionally blocks any legacy mutation targeting control_origin = 'cm_bridge'
 *     regardless of feature flag state (LEG-DEC-03).
 *  2. Blocks legacy UI/API/Import mutations on framework_controls when
 *     settings.gov_legacy_readonly_enabled = '1'.
 *  3. Records immutable denial events into cm_audit_log.
 */
final class CmLegacyControlReadOnlyGuard
{
    /**
     * REM-05 (AUD-F-005): Fail-closed Read-Only feature flag evaluation.
     * Returns false ONLY when explicitly disabled ('0','false','no','off').
     * Missing, NULL, invalid values, or DB errors fail CLOSED (return true).
     */
    public static function isReadOnlyEnabled(PDO $db): bool
    {
        $env = getenv('GOV_LEGACY_READONLY_ENABLED');
        if ($env !== false && trim((string) $env) !== '') {
            $norm = strtolower(trim((string) $env));
            if (in_array($norm, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
            return true;
        }
        try {
            $stmt = $db->prepare('SELECT value FROM settings WHERE name = "gov_legacy_readonly_enabled" LIMIT 1');
            $stmt->execute();
            $val = $stmt->fetchColumn();
            if ($val === false || $val === null) {
                return true;
            }
            $norm = strtolower(trim((string) $val));
            if (in_array($norm, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            return true;
        }
    }

    public static function isCmBridge(PDO $db, int $frameworkControlId): bool
    {
        if ($frameworkControlId <= 0) {
            return false;
        }
        try {
            $stmt = $db->prepare("SELECT COALESCE(control_origin, '') FROM framework_controls WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $frameworkControlId]);
            return strtolower(trim((string) $stmt->fetchColumn())) === 'cm_bridge';
        } catch (\Throwable $e) {
            // Fail closed on lookup error for bridge protection
            return true;
        }
    }

    public static function assertNotCmBridge(
        PDO $db,
        int $frameworkControlId,
        int $actorUserId,
        string $endpoint
    ): void {
        if ($frameworkControlId > 0 && self::isCmBridge($db, $frameworkControlId)) {
            self::logDenial($db, $frameworkControlId, 'DENY_CM_BRIDGE_MUTATION', $actorUserId, [
                'endpoint' => $endpoint,
                'reason' => 'control_origin=cm_bridge is protected from legacy mutations',
            ]);
            throw new CmAuthorizationException(
                "Legacy mutation blocked: Control #{$frameworkControlId} is an Enterprise CM compatibility bridge (cm_bridge)."
            );
        }
    }

    /**
     * Enforce Read-Only & cm_bridge protection at API and service boundaries.
     *
     * @param string $context One of LEGACY_UI, LEGACY_IMPORT, CM_INTERNAL_BRIDGE, RISK_IMPORT_PIPELINE
     */
    public static function assertLegacyMutable(
        PDO $db,
        ?int $frameworkControlId,
        int $actorUserId,
        string $endpoint,
        string $context = 'LEGACY_UI'
    ): void {
        // Authorized internal CM bridge & risk import pipeline bypass UI read-only lock,
        // but NEVER allow non-CM callers to mutate cm_bridge rows.
        if ($context === 'CM_INTERNAL_BRIDGE' || $context === 'RISK_IMPORT_PIPELINE') {
            return;
        }

        if ($frameworkControlId !== null && $frameworkControlId > 0) {
            self::assertNotCmBridge($db, $frameworkControlId, $actorUserId, $endpoint);
        }

        if (self::isReadOnlyEnabled($db)) {
            $action = ($context === 'LEGACY_IMPORT') ? 'DENY_LEGACY_IMPORT' : 'DENY_LEGACY_MUTATION';
            self::logDenial($db, (int) ($frameworkControlId ?? 0), $action, $actorUserId, [
                'endpoint' => $endpoint,
                'context' => $context,
                'gov_legacy_readonly_enabled' => '1',
            ]);
            throw new CmAuthorizationException(
                $context === 'LEGACY_IMPORT'
                    ? 'Legacy Excel control import is disabled (Read-Only Mode). Use Enterprise Control Management.'
                    : 'Legacy / Imported Controls are Read-Only (gov_legacy_readonly_enabled = 1). Use Enterprise Control Management for new or updated controls.'
            );
        }
    }

    private static function logDenial(
        PDO $db,
        int $objectId,
        string $action,
        int $actorUserId,
        array $payload
    ): void {
        try {
            if (\function_exists('table_exists') && !\table_exists('cm_audit_log')) {
                return;
            }
            CmAuditService::record(
                $db,
                'LEGACY_READONLY_GUARD',
                max(0, $objectId),
                $action,
                max(0, $actorUserId),
                null,
                $payload
            );
        } catch (\Throwable $e) {
            error_log('[LEG-P2-02] Failed to record denial audit: ' . $e->getMessage());
        }
    }
}
