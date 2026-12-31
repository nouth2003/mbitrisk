<?php
/**
 * Phase 0 isolated Team/Center integrity policy tests.
 *
 * Runs ONLY against mbrisk_test123. Uses synthetic fixtures, never real Teams.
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
$centerA = test_db_insert_center(900002, $blockId, 'PHASE0 CENTER A', 'P0CTA');
$centerB = test_db_insert_center(900003, $blockId, 'PHASE0 CENTER B', 'P0CTB');
$teamRisk = test_db_insert_team(900004, $centerA, 'PHASE0 RISK TEAM');
$teamFree = test_db_insert_team(900005, $centerA, 'PHASE0 FREE TEAM');
$teamOther = test_db_insert_team(900006, $centerB, 'PHASE0 OTHER TEAM');
$riskId = test_db_insert_risk($teamRisk, $centerA, 'PHASE0 RISK OWNED BY TEAM');
$otherRiskId = test_db_insert_risk($teamOther, $centerB, 'PHASE0 RISK OWNED BY OTHER TEAM');

check_case('Synthetic Risk-owning Team owns one Risk', team_integrity_risk_count($teamRisk) === 1);
check_case('Synthetic Risk-free Team owns no Risks', team_integrity_risk_count($teamFree) === 0);

$blockedMove = team_integrity_validate_move($teamRisk, $centerB);
check_case('Move Risk-owning Team to another Center is rejected', !$blockedMove['valid'] && $blockedMove['risk_count'] === 1);

$allowedMove = team_integrity_validate_move($teamFree, $centerB);
check_case('Move Risk-free Team to another Center is allowed', $allowedMove['valid']);

$sameCenter = team_integrity_validate_move($teamRisk, $centerA);
check_case('Keeping Risk-owning Team in same Center is allowed', $sameCenter['valid']);

$validSet = team_integrity_validate_center_team_changes($centerA, [$teamRisk, $teamFree]);
check_case('Center A with all its Teams is valid', $validSet['valid']);

$unassignRisks = team_integrity_validate_center_team_changes($centerA, [$teamFree]);
check_case('Unassigning Risk-owning Team from Center A is rejected', !$unassignRisks['valid']);
check_case('Rejected unassign lists the Risk-owning Team', in_array($teamRisk, $unassignRisks['blocked_team_ids'], true));

$moveOther = team_integrity_validate_center_team_changes($centerA, [$teamRisk, $teamFree, $teamOther]);
check_case('Moving Risk-owning Team into Center A is rejected', !$moveOther['valid'] && in_array($teamOther, $moveOther['blocked_team_ids'], true));

$updateMove = team_integrity_update_team($teamRisk, 'PHASE0 RISK TEAM RENAMED', $centerB);
check_case('Update service rejects moving a Risk-owning Team', !$updateMove['success']);
check_case('Rejected move did not change synthetic Team Center', (team_integrity_team_context($teamRisk)['center_id'] ?? 0) === $centerA);

$deleteRiskTeam = team_integrity_delete_team(0);
check_case('Invalid Team delete rejected', !$deleteRiskTeam['success']);
check_case('Synthetic Risk-owning Team still exists', team_integrity_team_context($teamRisk) !== null);
check_case('Synthetic Risk-free Team still exists', team_integrity_team_context($teamFree) !== null);

$db = db_open();
$mismatch = (int) $db->query("SELECT COUNT(*) FROM risks r JOIN team t ON t.value=r.team_id WHERE r.center_id<>t.center_id")->fetchColumn();
$orphan = (int) $db->query("SELECT COUNT(*) FROM risks r LEFT JOIN team t ON t.value=r.team_id WHERE t.value IS NULL")->fetchColumn();
db_close($db);
check_case('Risk/Team Center invariant holds in isolated DB', $mismatch === 0);
check_case('No orphan Risk Team in isolated DB', $orphan === 0);

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
