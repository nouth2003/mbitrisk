<?php
/**
 * Phase 0 isolated two-connection lock / TOCTOU test.
 *
 * Runs ONLY against mbrisk_test123. Uses synthetic Block/Center/Team/Risk.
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

function new_test_connection(): PDO
{
    test_db_guard();
    return new PDO(
        'mysql:charset=UTF8;dbname=' . DB_DATABASE . ';host=' . DB_HOSTNAME . ';port=' . DB_PORT,
        DB_USERNAME,
        DB_PASSWORD,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
        ]
    );
}

$blockId = test_db_insert_block(900001);
$centerA = test_db_insert_center(900002, $blockId, 'PHASE0 TOCTOU CENTER A', 'P0TOA');
$centerB = test_db_insert_center(900003, $blockId, 'PHASE0 TOCTOU CENTER B', 'P0TOB');
$teamA = test_db_insert_team(900004, $centerA, 'PHASE0 TOCTOU TEAM A');
$teamB = test_db_insert_team(900005, $centerB, 'PHASE0 TOCTOU TEAM B');
$riskId = test_db_insert_risk($teamA, $centerA, 'PHASE0 TOCTOU RISK');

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

$connA = new_test_connection();
$connB = new_test_connection();
$locked = false;
$lockBlockedUpdate = false;
$rejected = null;

try {
    $connA->beginTransaction();
    $lockedIds = risk_delete_lock_authorized_ids($connA, [$riskId], $filters);
    $locked = $lockedIds === [$riskId];

    $connB->exec('SET SESSION innodb_lock_wait_timeout = 1');
    try {
        $stmt = $connB->prepare('UPDATE risks SET team_id = ?, center_id = ? WHERE id = ?');
        $stmt->execute([$teamB, $centerB, $riskId]);
        $connB->commit();
    } catch (PDOException $e) {
        $lockBlockedUpdate = true;
        if ($connB->inTransaction()) {
            $connB->rollBack();
        }
    }

    $connA->rollBack();

    $connB->exec('UPDATE risks SET team_id = ' . (int)$teamB . ', center_id = ' . (int)$centerB . ' WHERE id = ' . (int)$riskId);
    $rejected = delete_risks_transactional_result([$riskId], $filters, 9);
} finally {
    if ($connA->inTransaction()) {
        $connA->rollBack();
    }
    $connB = null;
    $connA = null;
}

check_case('In-transaction lock found the synthetic candidate Risk', $locked);
check_case('Concurrent reassignment was blocked by row lock', $lockBlockedUpdate);
check_case('After reassignment, deletion is rejected as out of scope', ($rejected['status'] ?? '') === 'REJECTED_SCOPE', (string) ($rejected['status'] ?? ''));
check_case('Rejected TOCTOU did not create a deletion job', ($rejected['job_id'] ?? -1) === 0);

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
