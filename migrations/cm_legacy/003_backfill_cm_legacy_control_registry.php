<?php
declare(strict_types=1);

/**
 * LEG-P2-01: Idempotent backfill of framework_controls (excluding control_origin='cm_bridge')
 * into cm_legacy_control_registry.
 *
 * Usage:
 *   php migrations/cm_legacy/003_backfill_cm_legacy_control_registry.php --dry-run
 *   php migrations/cm_legacy/003_backfill_cm_legacy_control_registry.php --execute [--actor=9]
 *
 * ZERO writes to framework_controls, risk_control_effectiveness, or risk_scoring.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$execute = in_array('--execute', $argv, true);
$dryRun = !$execute || in_array('--dry-run', $argv, true);
$actorUid = 9;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--actor=')) {
        $actorUid = max(1, (int) substr($arg, 8));
    }
}

define('IN_SIMPLERISK', true);
require_once realpath(__DIR__ . '/../../includes/functions.php');
require_once realpath(__DIR__ . '/../../includes/cm/CmAuditService.php');

$db = db_open();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
echo "[LEG-P2-01] Backfill cm_legacy_control_registry on DB={$dbName} mode=" . ($dryRun ? 'DRY_RUN' : 'EXECUTE') . "\n";

// Preload live risk links (verified live risks only)
$liveRiskScopeByControl = [];
$sqlLinks = "
    SELECT DISTINCT src.control_id, r.id AS risk_id, r.center_id
    FROM (
        SELECT rce.control_id, rce.risk_id FROM risk_control_effectiveness rce
        UNION
        SELECT mtc.control_id, m.risk_id
        FROM mitigation_to_controls mtc
        INNER JOIN mitigations m ON m.id = mtc.mitigation_id
    ) src
    INNER JOIN risks r ON r.id = src.risk_id
";
foreach ($db->query($sqlLinks)->fetchAll(PDO::FETCH_ASSOC) as $lnk) {
    $cid = (int) $lnk['control_id'];
    $liveRiskScopeByControl[$cid]['risk_ids'][] = (int) $lnk['risk_id'];
    if (!empty($lnk['center_id'])) {
        $liveRiskScopeByControl[$cid]['center_ids'][(int) $lnk['center_id']] = (int) $lnk['center_id'];
    }
}

$existingIds = [];
foreach ($db->query('SELECT framework_control_id FROM cm_legacy_control_registry')->fetchAll(PDO::FETCH_COLUMN) as $eid) {
    $existingIds[(int) $eid] = true;
}

$rows = $db->query(
    "SELECT id, short_name, deleted, is_implicit, definition_source, control_origin, migration_source,
            control_owner, lifecycle_status, governance_ready, completeness_score, submission_date
     FROM framework_controls
     WHERE COALESCE(control_origin, '') <> 'cm_bridge'
     ORDER BY id ASC"
)->fetchAll(PDO::FETCH_ASSOC);

$stats = [
    'scanned' => count($rows),
    'already_registered' => 0,
    'to_insert' => 0,
    'active_placeholder_live_ce' => 0,
    'archived_placeholder' => 0,
    'business_review_required' => 0,
    'retired_deleted' => 0,
    'scoped_center' => 0,
    'scoped_global' => 0,
    'scoped_unassigned' => 0,
];

$insSql = "
    INSERT IGNORE INTO cm_legacy_control_registry (
        framework_control_id, source_type, source_reference, source_created_by, source_created_at,
        classification, lifecycle_status, governance_status, mapping_eligible,
        scope_type, scope_id, scope_resolution_method, duplicate_group_key,
        is_cm_bridge, provenance_json, created_by, updated_by
    ) VALUES (
        :fcid, :stype, :sref, :scby, :scat,
        :cls, :lstat, :gstat, :melig,
        :sctype, :scid, :scmeth, :dupkey,
        0, :prov, :actor, :actor
    )
";
$insStmt = $db->prepare($insSql);

if (!$dryRun) {
    $db->beginTransaction();
}

try {
    foreach ($rows as $r) {
        $fcId = (int) $r['id'];
        if (isset($existingIds[$fcId])) {
            $stats['already_registered']++;
            continue;
        }

        $deleted = (int) $r['deleted'];
        $isImplicit = (int) $r['is_implicit'];
        $defSrc = (string) ($r['definition_source'] ?? 'manual');
        $origin = $r['control_origin'] !== null ? (string) $r['control_origin'] : null;
        $migSrc = $r['migration_source'] !== null ? (string) $r['migration_source'] : null;
        $shortName = trim((string) ($r['short_name'] ?? ''));
        $normName = mb_strtolower($shortName, 'UTF-8');
        $dupKey = $normName !== '' ? hash('sha256', $normName) : null;

        // Parse source reference (informational only; NEVER used to guess RBAC scope)
        $sourceRef = null;
        if (preg_match('/#(\d+)/', $shortName, $m)) {
            $sourceRef = 'REF_RISK_TOKEN:#' . $m[1];
        }

        $hasLiveRisk = isset($liveRiskScopeByControl[$fcId]);

        if ($deleted === 1) {
            $sourceType = ($origin === 'synthetic_target' || $isImplicit === 1)
                ? 'SYNTHETIC'
                : ($defSrc === 'imported' ? 'IMPORTED' : 'OTHER');
            $classification = ($origin === 'synthetic_target' || $isImplicit === 1) ? 'TECHNICAL' : 'UNKNOWN';
            $lifecycle = 'RETIRED';
            $mappingEligible = 0;
            $stats['retired_deleted']++;
        } elseif ($isImplicit === 1) {
            $sourceType = 'SYNTHETIC';
            $classification = 'PLACEHOLDER';
            $lifecycle = $hasLiveRisk ? 'ACTIVE' : 'ARCHIVED';
            $mappingEligible = 0;
            if ($hasLiveRisk) {
                $stats['active_placeholder_live_ce']++;
            } else {
                $stats['archived_placeholder']++;
            }
        } else {
            $sourceType = ($defSrc === 'imported') ? 'IMPORTED' : 'MANUAL';
            $classification = 'BUSINESS';
            $lifecycle = 'REVIEW_REQUIRED';
            $mappingEligible = 1;
            $stats['business_review_required']++;
        }

        // Fail-closed scope resolution: ONLY from verified live Risk relationships (LEG-DEC-08)
        $scopeType = 'UNASSIGNED';
        $scopeId = null;
        $scopeMethod = 'UNRESOLVED';
        if ($deleted === 0 && $hasLiveRisk) {
            $centers = array_values($liveRiskScopeByControl[$fcId]['center_ids'] ?? []);
            if (count($centers) === 1 && $centers[0] > 0) {
                $scopeType = 'CENTER';
                $scopeId = $centers[0];
                $scopeMethod = 'VERIFIED_RISK';
                $stats['scoped_center']++;
            } elseif (count($centers) > 1) {
                $scopeType = 'GLOBAL';
                $scopeId = null;
                $scopeMethod = 'VERIFIED_RISK';
                $stats['scoped_global']++;
            } else {
                $stats['scoped_unassigned']++;
            }
        } else {
            $stats['scoped_unassigned']++;
        }

        $provJson = json_encode([
            'deleted' => $deleted,
            'is_implicit' => $isImplicit,
            'definition_source' => $defSrc,
            'control_origin' => $origin,
            'migration_source' => $migSrc,
            'legacy_lifecycle_status' => $r['lifecycle_status'],
            'legacy_governance_ready' => (int) $r['governance_ready'],
            'legacy_completeness_score' => (int) $r['completeness_score'],
            'verified_live_risk_ids' => $liveRiskScopeByControl[$fcId]['risk_ids'] ?? [],
        ], JSON_UNESCAPED_UNICODE);

        $stats['to_insert']++;
        if (!$dryRun) {
            $insStmt->execute([
                ':fcid' => $fcId,
                ':stype' => $sourceType,
                ':sref' => $sourceRef,
                ':scby' => !empty($r['control_owner']) ? (int) $r['control_owner'] : null,
                ':scat' => $r['submission_date'] ?: null,
                ':cls' => $classification,
                ':lstat' => $lifecycle,
                ':gstat' => 'NOT_READY',
                ':melig' => $mappingEligible,
                ':sctype' => $scopeType,
                ':scid' => $scopeId,
                ':scmeth' => $scopeMethod,
                ':dupkey' => $dupKey,
                ':prov' => $provJson,
                ':actor' => $actorUid,
            ]);
        }
    }

    if (!$dryRun && $stats['to_insert'] > 0) {
        \Cm\CmAuditService::record(
            $db,
            'LEGACY_REGISTRY',
            0,
            'BACKFILL_INITIAL',
            $actorUid,
            null,
            $stats
        );
    }

    if (!$dryRun) {
        $db->commit();
    }
} catch (\Throwable $e) {
    if (!$dryRun && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "[LEG-P2-01] FAILED: " . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

$finalCount = (int) $db->query('SELECT COUNT(*) FROM cm_legacy_control_registry')->fetchColumn();
db_close($db);

echo json_encode(['ok' => true, 'mode' => $dryRun ? 'DRY_RUN' : 'EXECUTE', 'stats' => $stats, 'registry_total' => $finalCount], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
