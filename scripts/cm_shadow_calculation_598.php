<?php
declare(strict_types=1);

/**
 * Control Management — 598-Risk Shadow Calculation & Reconciliation (Read-Only)
 * Executes strictly against isolated DB copies (mbrisk_restore_drill, mbrisk_uat, mbrisk_test123).
 * Refuses to run against live mbriskdata. Performs ZERO database writes.
 */

$targetDb = getenv('DB_DATABASE') ?: '';
$allowedDbs = ['mbrisk_restore_drill', 'mbrisk_uat', 'mbrisk_test123'];
if (!in_array($targetDb, $allowedDbs, true)) {
    fwrite(STDERR, "SAFETY GUARD: Refusing to run Shadow Calculation on DB_DATABASE='{$targetDb}'. Allowed: " . implode(', ', $allowedDbs) . "\n");
    exit(2);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ce_pipeline.php';

$db = db_open();
$connectedDb = (string) $db->query('SELECT DATABASE()')->fetchColumn();
if ($connectedDb !== $targetDb) {
    fwrite(STDERR, "SAFETY GUARD: Connected DB '{$connectedDb}' != expected '{$targetDb}'\n");
    exit(2);
}

$risks = $db->query(
    'SELECT r.id, r.risk_code, rs.current_risk, rs.target_risk
     FROM risks r
     INNER JOIN risk_scoring rs ON rs.id = r.id
     ORDER BY r.id ASC'
)->fetchAll(PDO::FETCH_ASSOC);

$orphanRceCount = (int) $db->query(
    'SELECT COUNT(*) FROM risk_control_effectiveness rce LEFT JOIN risks r ON r.id = rce.risk_id WHERE r.id IS NULL'
)->fetchColumn();

$liveRceStmt = $db->prepare(
    'SELECT id, risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, lifecycle_status
     FROM risk_control_effectiveness
     WHERE risk_id = :rid AND control_id IS NOT NULL AND control_id > 0
     ORDER BY control_id ASC'
);

$hasCmRca = function_exists('table_exists') && table_exists('cm_risk_control_assessments');
$cmRcaStmt = null;
if ($hasCmRca) {
    $cmRcaStmt = $db->prepare(
        'SELECT ci.framework_control_id AS control_id, rca.applied_oce_l AS effectiveness_likelihood,
                rca.applied_oce_i AS effectiveness_impact,
                CASE WHEN rcm.stage = "target" THEN "planned" ELSE "current" END AS status
         FROM cm_risk_control_assessments rca
         INNER JOIN cm_risk_control_mappings rcm ON rcm.id = rca.risk_control_mapping_id
         INNER JOIN cm_control_implementations ci ON ci.id = rcm.implementation_id
         WHERE rcm.risk_id = :rid AND rcm.applicability = "applicable" AND rca.workflow_status = "approved"
         ORDER BY ci.framework_control_id ASC'
    );
}

$totalRisks = count($risks);
$grandfatheredRisks = [];
$grandfatheredRows = 0;
$deltaCount = 0;
$deltas = [];
$phase4LockedCount = 0;
$usesDeFalseCount = 0;

foreach ($risks as $risk) {
    $rid = (int) $risk['id'];
    $liveRceStmt->execute([':rid' => $rid]);
    $rceRows = $liveRceStmt->fetchAll(PDO::FETCH_ASSOC);

    $baseCurrent = [];
    $basePlanned = [];
    foreach ($rceRows as $row) {
        if ($row['lifecycle_status'] === 'draft') {
            $grandfatheredRows++;
            $grandfatheredRisks[$rid] = true;
        }
        if ($row['status'] === 'planned') {
            $basePlanned[] = $row;
        } else {
            $baseCurrent[] = $row;
        }
    }

    // Baseline calculation via existing phase4_unified pipeline
    $baseStages = compute_ce_pipeline_stages($baseCurrent, $basePlanned);

    // Shadow CM calculation: CC-02 Option A preserves grandfathered live rows until replaced by approved CM assessments
    $shadowCurrent = $baseCurrent;
    $shadowPlanned = $basePlanned;
    if ($cmRcaStmt !== null) {
        $cmRcaStmt->execute([':rid' => $rid]);
        foreach ($cmRcaStmt->fetchAll(PDO::FETCH_ASSOC) as $cmRow) {
            if ($cmRow['status'] === 'planned') {
                $shadowPlanned[] = $cmRow;
            } else {
                $shadowCurrent[] = $cmRow;
            }
        }
    }
    $shadowStages = compute_ce_pipeline_stages($shadowCurrent, $shadowPlanned);

    $meta = $shadowStages['meta'] ?? [];
    if (($meta['ce_pipeline_mode'] ?? '') === 'phase4_unified') {
        $phase4LockedCount++;
    }
    if (($meta['uses_de'] ?? true) === false) {
        $usesDeFalseCount++;
    }

    $dCL = abs((float) ($baseStages['CE_L_current'] ?? 0) - (float) ($shadowStages['CE_L_current'] ?? 0));
    $dCI = abs((float) ($baseStages['CE_I_current'] ?? 0) - (float) ($shadowStages['CE_I_current'] ?? 0));
    $dTL = abs((float) ($baseStages['CE_L_target'] ?? 0) - (float) ($shadowStages['CE_L_target'] ?? 0));
    $dTI = abs((float) ($baseStages['CE_I_target'] ?? 0) - (float) ($shadowStages['CE_I_target'] ?? 0));

    if (max($dCL, $dCI, $dTL, $dTI) > 0.0001) {
        $deltaCount++;
        $deltas[] = [
            'risk_id' => $rid,
            'risk_code' => $risk['risk_code'],
            'd_current_l' => $dCL,
            'd_current_i' => $dCI,
            'd_target_l' => $dTL,
            'd_target_i' => $dTI,
        ];
    }
}

db_close($db);

$report = [
    'timestamp_utc' => gmdate('Y-m-d H:i:s'),
    'database' => $connectedDb,
    'read_only_mode' => true,
    'total_live_risks_evaluated' => $totalRisks,
    'orphan_rce_excluded' => $orphanRceCount,
    'grandfathered_live_rce_rows' => $grandfatheredRows,
    'grandfathered_risk_ids' => array_keys($grandfatheredRisks),
    'phase4_unified_verified' => "{$phase4LockedCount}/{$totalRisks}",
    'uses_de_false_verified' => "{$usesDeFalseCount}/{$totalRisks}",
    'unexpected_delta_count' => $deltaCount,
    'deltas' => $deltas,
    'status' => ($totalRisks === 598 && $deltaCount === 0 && $phase4LockedCount === $totalRisks && $usesDeFalseCount === $totalRisks) ? 'PASS' : 'REVIEW_REQUIRED',
];

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
exit($report['status'] === 'PASS' ? 0 : 1);
