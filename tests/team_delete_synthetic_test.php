<?php
/**
 * Phase 0 isolated synthetic Team delete test.
 *
 * Runs ONLY against mbrisk_test123. No real Team ID is used.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/team_integrity.php');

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
$centerId = test_db_insert_center(900002, $blockId, 'PHASE0 DELETE CENTER', 'P0DEL');
$riskTeamId = test_db_insert_team(900004, $centerId, 'PHASE0 RISK-OWNING TEAM');
$freeTeamId = test_db_insert_team(900005, $centerId, 'PHASE0 RISK-FREE TEAM');
$riskId = test_db_insert_risk($riskTeamId, $centerId, 'PHASE0 TEAM DELETE RISK');

$db = db_open();
try {
    $db->prepare("INSERT INTO user_to_team (user_id, team_id) VALUES (9, ?)")->execute([$freeTeamId]);
    $roleId = (int) $db->query("SELECT id FROM roles WHERE slug='RISK_TEAM' LIMIT 1")->fetchColumn();
    $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (9, ?, 'TEAM', ?, ?)")
        ->execute([$roleId, $centerId, $freeTeamId]);
} finally {
    db_close($db);
}

$blocked = team_integrity_delete_team($riskTeamId);
check_case('Deleting a synthetic Risk-owning Team is rejected', !$blocked['success']);

$result = team_integrity_delete_team($freeTeamId);
check_case('Risk-free synthetic Team deleted', $result['success'], $result['message']);

$db = db_open();
$teamCount = (int) $db->query('SELECT COUNT(*) FROM team WHERE value = ' . (int) $freeTeamId)->fetchColumn();
$membershipCount = (int) $db->query('SELECT COUNT(*) FROM user_to_team WHERE team_id = ' . (int) $freeTeamId)->fetchColumn();
$scopeCount = (int) $db->query('SELECT COUNT(*) FROM role_scopes WHERE team_id = ' . (int) $freeTeamId)->fetchColumn();
$riskTeamStillExists = (int) $db->query('SELECT COUNT(*) FROM team WHERE value = ' . (int) $riskTeamId)->fetchColumn();
$riskStillExists = (int) $db->query('SELECT COUNT(*) FROM risks WHERE id = ' . (int) $riskId)->fetchColumn();
db_close($db);

check_case('Synthetic Team row removed', $teamCount === 0);
check_case('Synthetic Team memberships removed', $membershipCount === 0);
check_case('Synthetic Team role scopes removed', $scopeCount === 0);
check_case('Risk-owning Team preserved', $riskTeamStillExists === 1);
check_case('Synthetic Risk preserved', $riskStillExists === 1);

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
