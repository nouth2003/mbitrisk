<?php
/**
 * Phase 0 isolated deletion dependency/lock/rollback tests.
 *
 * Runs ONLY against mbrisk_test123. Uses synthetic Center/Team/Risk/Cycle
 * fixtures. No real Risk is deleted.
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

$policy = risk_delete_dependency_policy();
check_case('Policy deletes Review Cycle membership', in_array('review_cycle_risks', $policy['delete'], true));
check_case('Policy deletes live control relationships', in_array('risk_controls', $policy['delete'], true));
check_case('Policy retains Audit Trail', in_array('audit_log', $policy['retain'], true));
check_case('Policy retains approval history', in_array('risk_approvals', $policy['retain'], true));
check_case('Policy retains version history', in_array('risk_versions', $policy['retain'], true));

$noRows = risk_delete_validate_dependencies([999999999]);
check_case('Dependency validator allows nonexistent synthetic ID', $noRows['valid'] && $noRows['blocking_tables'] === []);

// Synthetic unknown-operational-table fixture: deletion must block.
$fixtureDb = db_open();
try {
    $fixtureDb->exec('DROP TABLE IF EXISTS phase0_unknown_risk_ref');
    $fixtureDb->exec('CREATE TABLE phase0_unknown_risk_ref (risk_id INT NOT NULL) ENGINE=InnoDB');
    $fixtureDb->exec('INSERT INTO phase0_unknown_risk_ref (risk_id) VALUES (999999999)');
    $blockedUnknown = risk_delete_validate_dependencies([999999999]);
    check_case(
        'Unknown operational table blocks deletion',
        !$blockedUnknown['valid'] && isset($blockedUnknown['blocking_tables']['phase0_unknown_risk_ref'])
    );
} finally {
    try {
        $fixtureDb->exec('DROP TABLE IF EXISTS phase0_unknown_risk_ref');
    } catch (Throwable $e) {
        // Best-effort cleanup of test-only fixture.
    }
    db_close($fixtureDb);
}

$blockId = test_db_insert_block(900001);
$centerA = test_db_insert_center(900002, $blockId, 'PHASE0 DEPT CENTER A', 'P0DEA');
$centerB = test_db_insert_center(900003, $blockId, 'PHASE0 DEPT CENTER B', 'P0DEB');
$teamA = test_db_insert_team(900004, $centerA, 'PHASE0 DEPT TEAM A');
$teamB = test_db_insert_team(900005, $centerB, 'PHASE0 DEPT TEAM B');
$riskId = test_db_insert_risk($teamA, $centerA, 'PHASE0 DEPENDENCY RISK');
$cycleId = test_db_insert_cycle(900100, $centerA, 'PHASE0 DEPT CENTER A');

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

$db = db_open();
try {
    $db->beginTransaction();

    $locked = risk_delete_lock_authorized_ids($db, [$riskId], $filters);
    check_case('In-transaction lock accepts Risk under synthetic Center A', $locked === [$riskId]);

    $crossFilters = $filters;
    $crossFilters['org_units'] = ['center:' . $centerB];
    $crossFilters['org_center_ids'] = [$centerB];
    $crossFilters['resolved_team_id'] = org_scope_resolve_team_ids(['center:' . $centerB], $blockId, false);
    $crossFilters['org_validation'] = org_scope_validate_selection(['center:' . $centerB], $blockId, false);
    $lockedCross = risk_delete_lock_authorized_ids($db, [$riskId], $crossFilters);
    check_case('In-transaction lock rejects Risk outside selected Center', $lockedCross === []);

    $invalidFilters = $filters;
    $invalidFilters['org_validation'] = ['valid' => false, 'errors' => ['bogus'], 'team_ids' => []];
    $lockedInvalid = risk_delete_lock_authorized_ids($db, [$riskId], $invalidFilters);
    check_case('In-transaction lock fails closed for invalid filter', $lockedInvalid === []);

    $db->prepare("INSERT INTO risk_controls (risk_id, control_id, phase) VALUES (?, 'PHASE0-TEST', 'current')")
        ->execute([$riskId]);
    $db->prepare("INSERT INTO review_cycle_risks (review_cycle_id, risk_id, added_by, team_id, center_id) VALUES (?, ?, 9, ?, ?)")
        ->execute([$cycleId, $riskId, $teamA, $centerA]);

    $beforeControls = (int) $db->query("SELECT COUNT(*) FROM risk_controls WHERE risk_id={$riskId}")->fetchColumn();
    $beforeCycle = (int) $db->query("SELECT COUNT(*) FROM review_cycle_risks WHERE risk_id={$riskId}")->fetchColumn();
    risk_delete_operational_relationships($db, [$riskId]);
    $afterControls = (int) $db->query("SELECT COUNT(*) FROM risk_controls WHERE risk_id={$riskId}")->fetchColumn();
    $afterCycle = (int) $db->query("SELECT COUNT(*) FROM review_cycle_risks WHERE risk_id={$riskId}")->fetchColumn();

    check_case('Operational control relationship is removed', $beforeControls === 1 && $afterControls === 0);
    check_case('Review Cycle membership is removed', $beforeCycle === 1 && $afterCycle === 0);

    $db->rollBack();
    $persisted = (int) $db->query("SELECT COUNT(*) FROM risks WHERE id={$riskId}")->fetchColumn();
    check_case('Synthetic Risk remains after relationship rollback', $persisted === 1);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    check_case('Synthetic dependency test completed without exception', false, $e->getMessage());
} finally {
    db_close($db);
}

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
