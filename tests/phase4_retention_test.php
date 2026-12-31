<?php
/**
 * Phase 4 isolated retention/orphan policy test.
 *
 * Runs ONLY against mbrisk_test123. Uses synthetic Block/Center/Team/Risk/
 * Review Cycle fixtures and resets the isolated DB at the end.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/risk_delete_integrity.php');
require_once realpath(__DIR__ . '/../includes/risk_review_archive.php');

test_db_guard();
test_db_reset();

$_SESSION['uid'] = 9;
$_SESSION['user'] = 'phase0_test_admin';
$_SESSION['admin'] = 1;

$failures = 0;
$checks = 0;

function p4_check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "PASS: {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL: {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

$db = db_open();
try {
    $archiveReady = risk_review_archive_is_ready($db);
    $archiveHasRiskId = false;
    if (risk_review_archive_table_exists($db)) {
        $stmt = $db->query("SHOW COLUMNS FROM risk_review_snapshot_archive LIKE 'risk_id'");
        $archiveHasRiskId = (bool) $stmt->fetch(PDO::FETCH_ASSOC);
    }
} finally {
    db_close($db);
}

p4_check('Review snapshot archive table and trigger are ready', $archiveReady === true);
p4_check('Archive table uses original_risk_id, not risk_id', $archiveHasRiskId === false);

// ── Policy completeness ────────────────────────────────────────────────────
$policy = risk_delete_dependency_policy();
$known = array_fill_keys(array_merge($policy['delete'], $policy['retain'], $policy['cascade']), true);

$db = db_open();
try {
    $riskTables = risk_delete_all_risk_id_base_tables($db);
} finally {
    db_close($db);
}
$missing = array_values(array_diff($riskTables, array_keys($known)));
p4_check('Every risk_id table is classified by the retention policy', $missing === [], 'missing=' . implode(',', $missing));

$newDeleteTables = ['ai_classification_risk_links', 'jira_issues'];
$newRetainTables = [
    'ce_change_requests',
    'ce_control_evidence',
    'ce_decision_log',
    'ce_snapshot',
    'finding_risk_reconciliations',
    'project_findings',
];
foreach ($newDeleteTables as $table) {
    p4_check("New live mapping {$table} is classified delete", in_array($table, $policy['delete'], true));
}
foreach ($newRetainTables as $table) {
    p4_check("New historical table {$table} is classified retain", in_array($table, $policy['retain'], true));
}

foreach (['risk_scoring_history', 'residual_risk_scoring_history'] as $table) {
    p4_check("Active scoring history {$table} is classified retain", in_array($table, $policy['retain'], true));
    p4_check("Active scoring history {$table} is not deleted", !in_array($table, $policy['delete'], true));
}

// ── Fixtures ───────────────────────────────────────────────────────────────
$block = test_db_insert_block(900001, 'PHASE4 BLOCK', 'P4BLK');
$center = test_db_insert_center(900002, $block, 'PHASE4 CENTER', 'P4CTR');
$team = test_db_insert_team(900003, $center, 'PHASE4 TEAM');
$riskId = test_db_insert_risk($team, $center, 'PHASE4 RETENTION RISK');
$cycleId = test_db_insert_cycle(900100, $center, 'PHASE4 CENTER');

$db = db_open();
try {
    $stmt = $db->prepare("
        INSERT INTO risk_review_snapshots
            (review_cycle_id, risk_id, risk_name, snapshot_timestamp, created_at, created_by_user_id)
        VALUES
            (:cycle_id, :risk_id, 'PHASE4 SNAPSHOT', NOW(), NOW(), 9)
    ");
    $stmt->execute([':cycle_id' => $cycleId, ':risk_id' => $riskId]);
    $snapshotId = (int) $db->lastInsertId();

    // Live relationship: must be deleted with the Risk.
    $db->prepare("INSERT INTO risk_controls (risk_id, control_id, phase) VALUES (?, 'PHASE4-CONTROL', 'current')")
        ->execute([$riskId]);

    // Historical relationship: must be retained even when the Risk is deleted.
    $db->prepare("INSERT INTO ce_snapshot (risk_id, control_id, snapshot_at) VALUES (?, 1, NOW())")
        ->execute([$riskId]);
    $db->prepare("INSERT INTO audit_log (timestamp, risk_id, user_id, message, log_type) VALUES (NOW(), ?, 9, 'PHASE4 RETAINED AUDIT', 'risk')")
        ->execute([$riskId]);
    $db->prepare("INSERT INTO risk_scoring_history (risk_id, last_update, calculated_risk) VALUES (?, NOW(), 12.5)")
        ->execute([$riskId]);
    $db->prepare("INSERT INTO residual_risk_scoring_history (risk_id, last_update, residual_risk) VALUES (?, NOW(), 4.5)")
        ->execute([$riskId]);
} finally {
    db_close($db);
}

// The newly classified historical tables must not block deletion.
$db = db_open();
try {
    $dependency = risk_delete_validate_dependencies([$riskId], $db);
} finally {
    db_close($db);
}
p4_check(
    'Retained historical rows do not block deletion',
    !empty($dependency['valid']),
    'blocking=' . implode(',', array_keys($dependency['blocking_tables'] ?? []))
);

// ── Delete through the production path ─────────────────────────────────────
$result = delete_risks_transactional_result([$riskId], [], 9);
p4_check(
    'Transactional deletion completes',
    in_array(($result['status'] ?? ''), ['COMPLETED', 'DELETED_AUDIT_PENDING', 'DELETED_CLEANUP_PENDING'], true),
    (string) ($result['status'] ?? '') . ' ' . implode(';', $result['errors'] ?? [])
);

$db = db_open();
try {
    $riskGone = (int) $db->query('SELECT COUNT(*) FROM risks WHERE id = ' . (int) $riskId)->fetchColumn();
    $snapshotGone = (int) $db->query('SELECT COUNT(*) FROM risk_review_snapshots WHERE risk_id = ' . (int) $riskId)->fetchColumn();
    $archiveRows = $db->query('SELECT * FROM risk_review_snapshot_archive WHERE original_risk_id = ' . (int) $riskId . ' ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $liveControlGone = (int) $db->query("SELECT COUNT(*) FROM risk_controls WHERE risk_id = " . (int) $riskId)->fetchColumn();
    $retainedCe = (int) $db->query('SELECT COUNT(*) FROM ce_snapshot WHERE risk_id = ' . (int) $riskId)->fetchColumn();
    $retainedAudit = (int) $db->query("SELECT COUNT(*) FROM audit_log WHERE risk_id = " . (int) $riskId . " AND message = 'PHASE4 RETAINED AUDIT'")->fetchColumn();
    $retainedScoring = (int) $db->query('SELECT COUNT(*) FROM risk_scoring_history WHERE risk_id = ' . (int) $riskId)->fetchColumn();
    $retainedResidual = (int) $db->query('SELECT COUNT(*) FROM residual_risk_scoring_history WHERE risk_id = ' . (int) $riskId)->fetchColumn();
} finally {
    db_close($db);
}

p4_check('Risk row is deleted', $riskGone === 0);
p4_check('Live risk_controls relationship is deleted', $liveControlGone === 0);
p4_check('Retained ce_snapshot row survives', $retainedCe === 1);
p4_check('Retained audit row survives', $retainedAudit === 1);
p4_check('Retained risk_scoring_history row survives', $retainedScoring === 1);
p4_check('Retained residual_risk_scoring_history row survives', $retainedResidual === 1);
p4_check('Original review snapshot is cascade-deleted', $snapshotGone === 0);
p4_check('Review snapshot is preserved in the archive', count($archiveRows) === 1, 'archive_rows=' . count($archiveRows));

$archive = $archiveRows[0] ?? [];
p4_check('Archive original_snapshot_id matches', (int) ($archive['original_snapshot_id'] ?? 0) === $snapshotId);
p4_check('Archive original_risk_id matches', (int) ($archive['original_risk_id'] ?? 0) === $riskId);
p4_check('Archive preserves review cycle', (int) ($archive['review_cycle_id'] ?? 0) === $cycleId);
p4_check('Archive preserves snapshot name', ($archive['risk_name'] ?? '') === 'PHASE4 SNAPSHOT');
p4_check('Archive identifies the trigger as the archive source', ($archive['operation_id'] ?? '') === 'trigger');

// Archive history must not block a future deletion of another Risk.
$futureRiskId = test_db_insert_risk($team, $center, 'PHASE4 FUTURE RISK');
$db = db_open();
try {
    $futureDependency = risk_delete_validate_dependencies([$futureRiskId], $db);
} finally {
    db_close($db);
}
p4_check('Archived history does not block future deletions', !empty($futureDependency['valid']));

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
