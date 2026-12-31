<?php
/**
 * Phase 0 isolated full synthetic deletion-result test.
 *
 * Runs ONLY against mbrisk_test123. Uses synthetic Block/Center/Team/Risk/Cycle.
 * No real Risk is deleted.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/org_scope.php');
require_once realpath(__DIR__ . '/../includes/risk_delete_integrity.php');

test_db_guard();
test_db_reset();

$failures = 0;
$checks = 0;

function check_case(string $name, bool $ok, string $detail = ''): void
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

$blockId = test_db_insert_block(900001);
$centerA = test_db_insert_center(900002, $blockId, 'PHASE0 RESULT CENTER A', 'P0RSA');
$centerB = test_db_insert_center(900003, $blockId, 'PHASE0 RESULT CENTER B', 'P0RSB');
$teamA = test_db_insert_team(900004, $centerA, 'PHASE0 RESULT TEAM A');
$teamB = test_db_insert_team(900005, $centerB, 'PHASE0 RESULT TEAM B');
$successRiskId = test_db_insert_risk($teamA, $centerA, 'PHASE0 TRANSACTIONAL RESULT SUCCESS');
$rejectRiskId = test_db_insert_risk($teamB, $centerB, 'PHASE0 TRANSACTIONAL RESULT SCOPE REJECTION');
$cycleId = test_db_insert_cycle(900100, $centerA, 'PHASE0 RESULT CENTER A');

$db = db_open();
try {
    $db->prepare("INSERT INTO risk_controls (risk_id, control_id, phase) VALUES (?, 'PHASE0-TEST', 'current')")
        ->execute([$successRiskId]);
    $db->prepare("INSERT INTO review_cycle_risks (review_cycle_id, risk_id, added_by, team_id, center_id) VALUES (?, ?, 9, ?, ?)")
        ->execute([$cycleId, $successRiskId, $teamA, $centerA]);
} finally {
    db_close($db);
}

$selection = org_scope_selection_from_request(['org_block_id' => (string)$blockId, 'org_units' => ['center:' . $centerA]]);
$validation = org_scope_validate_selection($selection['tokens'], $blockId, false);
$filters = [
    'team_id' => [],
    'org_filter_active' => true,
    'resolved_team_id' => $validation['team_ids'],
    'org_validation' => $validation,
    'org_block_id' => $blockId,
    'org_all_division' => false,
    'org_unresolved' => false,
    'org_units' => ['center:' . $centerA],
    'org_center_ids' => [$centerA],
    'org_direct_team_ids' => [],
    'org_department_ids' => [],
    'regulation' => 0,
    'risk_id' => '',
    'page' => 1,
];

$result = delete_risks_transactional_result([$successRiskId], $filters, 9);
check_case('Synthetic deletion completes or reports pending audit/cleanup', in_array($result['status'], ['COMPLETED', 'DELETED_AUDIT_PENDING', 'DELETED_CLEANUP_PENDING'], true), $result['status'] . ' ' . implode(';', $result['errors']));
check_case('Synthetic deletion job created', $result['job_id'] > 0);
check_case('Synthetic operation ID present', $result['operation_id'] !== '');

$db = db_open();
$riskGone = (int) $db->query('SELECT COUNT(*) FROM risks WHERE id = ' . (int) $successRiskId)->fetchColumn();
$job = $db->query('SELECT * FROM risk_deletion_jobs WHERE id = ' . (int) $result['job_id'])->fetch(PDO::FETCH_ASSOC) ?: [];
$stmtAudit = $db->prepare('SELECT COUNT(*) FROM audit_log WHERE operation_id = :operation_id');
$stmtAudit->execute([':operation_id' => $result['operation_id']]);
$auditCount = (int) $stmtAudit->fetchColumn();
$controlCount = (int) $db->query('SELECT COUNT(*) FROM risk_controls WHERE risk_id = ' . (int) $successRiskId)->fetchColumn();
$cycleCount = (int) $db->query('SELECT COUNT(*) FROM review_cycle_risks WHERE risk_id = ' . (int) $successRiskId)->fetchColumn();
db_close($db);

check_case('Synthetic Risk was deleted', $riskGone === 0);
check_case('Live control relationship removed', $controlCount === 0);
check_case('Review Cycle membership removed', $cycleCount === 0);
check_case('Deletion job persisted', !empty($job));
check_case('Audit event persisted with operation ID', $auditCount >= 1, 'audit=' . $auditCount);
check_case('Deletion job status is terminal/success', in_array($job['status'] ?? '', ['COMPLETED', 'DELETED_AUDIT_PENDING', 'DELETED_CLEANUP_PENDING'], true), (string) ($job['status'] ?? ''));

$rejected = delete_risks_transactional_result([$rejectRiskId], $filters, 9);
check_case('Changed-scope Risk is rejected before deletion', $rejected['status'] === 'REJECTED_SCOPE', $rejected['status']);
check_case('Rejected batch created no deletion job', $rejected['job_id'] === 0);

$db = db_open();
$rejectStillThere = (int) $db->query('SELECT COUNT(*) FROM risks WHERE id = ' . (int) $rejectRiskId)->fetchColumn();
db_close($db);
check_case('Out-of-scope synthetic Risk was not deleted by the transaction', $rejectStillThere === 1);

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
