<?php
/**
 * Phase 1 independent-connection concurrency tests.
 *
 * Runs ONLY against mbrisk_test123. Uses synthetic Block/Center/Team fixtures.
 * No real Risk/Team/Center is touched.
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

function new_test_connection(): PDO
{
    test_db_guard();
    $pdo = new PDO(
        'mysql:charset=UTF8;dbname=' . DB_DATABASE . ';host=' . DB_HOSTNAME . ';port=' . DB_PORT,
        DB_USERNAME,
        DB_PASSWORD,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
        ]
    );
    // Keep lock-wait failures fast and deterministic in tests.
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    return $pdo;
}

function setup_fixtures(int $baseId, string $tag): array
{
    $blockId = test_db_insert_block($baseId, 'PHASE1 BLOCK ' . $tag, 'P1B' . $tag);
    $centerA = test_db_insert_center($baseId + 1, $blockId, 'PHASE1 CENTER A ' . $tag, 'P1CA' . $tag);
    $centerB = test_db_insert_center($baseId + 2, $blockId, 'PHASE1 CENTER B ' . $tag, 'P1CB' . $tag);
    $teamA = test_db_insert_team($baseId + 3, $centerA, 'PHASE1 TEAM A ' . $tag);
    $teamFree = test_db_insert_team($baseId + 4, $centerA, 'PHASE1 TEAM FREE ' . $tag);
    return [$blockId, $centerA, $centerB, $teamA, $teamFree];
}

function submit_test_risk(int $teamId, string $subject): int|false
{
    $_SESSION['uid'] = 9;
    $_SESSION['user'] = 'phase0_test_admin';
    return submit_risk('New', $subject, '', 0, '', [], 1, 1, $teamId, [], 9, 'phase1', 'phase1');
}

function risk_center_for_team(int $teamId): int
{
    $db = db_open();
    try {
        $stmt = $db->prepare('SELECT center_id FROM risks WHERE team_id = :team ORDER BY id DESC LIMIT 1');
        $stmt->execute([':team' => $teamId]);
        return (int)($stmt->fetchColumn() ?: 0);
    } finally {
        db_close($db);
    }
}

function set_global_lock_timeout(): void
{
    $db = db_open();
    $db->exec('SET SESSION innodb_lock_wait_timeout = 1');
    db_close($db);
}

// Scenario A/B — Team move vs Risk creation.
[$blockId, $centerA, $centerB, $teamA, $teamFree] = setup_fixtures(900000, 'AB');
$connA = new_test_connection();
set_global_lock_timeout();

$connA->beginTransaction();
$lockedTeam = team_integrity_lock_team($connA, $teamA);
check_case('A: parent connection locks Team A', $lockedTeam !== null);

$blockedMove = team_integrity_update_team($teamA, 'PHASE1 TEAM A MOVED', $centerB);
check_case('A: concurrent Team move waits and fails safely', !$blockedMove['success']);
$connA->rollBack();

$allowedMove = team_integrity_update_team($teamA, 'PHASE1 TEAM A MOVED', $centerB);
check_case('A: Team move succeeds after lock release', $allowedMove['success']);

$newRisk = submit_test_risk($teamA, 'PHASE1 RISK AFTER TEAM MOVE');
check_case('B: Risk creation after Team move succeeds', $newRisk !== false);
check_case('B: Risk center_id follows moved Team center', $newRisk !== false && risk_center_for_team($teamA) === $centerB);

// Scenario C/D — Team delete vs Risk creation.
[$blockId, $centerA, $centerB, $teamA, $teamFree] = setup_fixtures(910000, 'CD');
$connA = new_test_connection();
set_global_lock_timeout();
$connA->beginTransaction();
team_integrity_lock_team($connA, $teamFree);
$blockedDelete = team_integrity_delete_team($teamFree);
check_case('C: concurrent Team delete waits and fails safely', !$blockedDelete['success']);
$connA->rollBack();

$deleteFree = team_integrity_delete_team($teamFree);
check_case('D: Risk-free Team delete succeeds after lock release', $deleteFree['success']);
$riskAfterDelete = submit_test_risk($teamFree, 'PHASE1 RISK AFTER TEAM DELETE');
check_case('D: Risk creation against deleted Team fails', $riskAfterDelete === false);

// Scenario E — Center Team change vs Risk creation.
[$blockId, $centerA, $centerB, $teamA, $teamFree] = setup_fixtures(920000, 'E');
$connA = new_test_connection();
set_global_lock_timeout();
$connA->beginTransaction();
team_integrity_lock_team($connA, $teamFree);

$dbB = new_test_connection();
$dbB->beginTransaction();
$blockedCenter = null;
try {
    $blockedCenter = team_integrity_apply_center_team_changes($dbB, $centerA, [$teamA, $teamFree]);
} catch (PDOException $e) {
    $blockedCenter = ['valid' => false, 'error' => $e->getMessage()];
}
if ($dbB->inTransaction()) {
    $dbB->rollBack();
}
check_case('E: Center Team change waits and fails safely while Team is locked', !($blockedCenter['valid'] ?? true));
$connA->rollBack();

$dbB = new_test_connection();
$dbB->beginTransaction();
$centerChange = team_integrity_apply_center_team_changes($dbB, $centerA, [$teamA, $teamFree]);
if ($dbB->inTransaction()) {
    $dbB->rollBack();
}
check_case('E: Center Team change succeeds after lock release', $centerChange['valid'] === true);

$dbB = new_test_connection();
$invalidCenterChange = team_integrity_apply_center_team_changes($dbB, 999999999, [$teamA]);
check_case('E: Center Team change rejects a nonexistent Center', !($invalidCenterChange['valid'] ?? true));

// Scenario F — Multiple Team locks use deterministic order and do not deadlock.
[$blockId, $centerA, $centerB, $teamA, $teamFree] = setup_fixtures(930000, 'F');
$connA = new_test_connection();
set_global_lock_timeout();
$connA->beginTransaction();
team_integrity_lock_team($connA, $teamA);
team_integrity_lock_team($connA, $teamFree);

$dbB = new_test_connection();
$dbB->beginTransaction();
$multiBlocked = null;
try {
    $multiBlocked = team_integrity_apply_center_team_changes($dbB, $centerA, [$teamA, $teamFree]);
} catch (PDOException $e) {
    $multiBlocked = ['valid' => false, 'error' => $e->getMessage()];
}
if ($dbB->inTransaction()) {
    $dbB->rollBack();
}
check_case('F: multi-Team operation waits without deadlock', !($multiBlocked['valid'] ?? true));
$connA->rollBack();

$dbB = new_test_connection();
$dbB->beginTransaction();
$multiOk = team_integrity_apply_center_team_changes($dbB, $centerA, [$teamA, $teamFree]);
if ($dbB->inTransaction()) {
    $dbB->rollBack();
}
check_case('F: multi-Team operation succeeds after release', $multiOk['valid'] === true);

// Scenario G — submit_risk() participates in a caller-owned transaction.
[$blockId, $centerA, $centerB, $teamA, $teamFree] = setup_fixtures(940000, 'G');
$db = db_open();
$db->beginTransaction();
$outerRisk = submit_test_risk($teamA, 'PHASE1 RISK IN CALLER TRANSACTION');
check_case('G: Risk creation inside caller transaction succeeds', $outerRisk !== false);
$db->rollBack();
$db = db_open();
$outerCount = (int)$db->query('SELECT COUNT(*) FROM risks WHERE team_id = ' . (int)$teamA)->fetchColumn();
db_close($db);
check_case('G: caller rollback removes the Risk (no internal commit)', $outerCount === 0);

// Scenario H — Teamless Risk creation still works (no Team lock path).
[$blockId, $centerA, $centerB, $teamA, $teamFree] = setup_fixtures(950000, 'H');
$teamlessRisk = submit_test_risk(0, 'PHASE1 TEAMLESS RISK');
check_case('H: Risk creation without a Team succeeds', $teamlessRisk !== false);
$db = db_open();
$teamlessRow = [];
if ($teamlessRisk !== false) {
    $stmt = $db->prepare('SELECT team_id, center_id FROM risks WHERE id = ?');
    $stmt->execute([(int)$teamlessRisk]);
    $teamlessRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}
db_close($db);
check_case(
    'H: Teamless Risk keeps team_id=0 and center_id=0',
    $teamlessRisk !== false && (int)($teamlessRow['team_id'] ?? -1) === 0 && (int)($teamlessRow['center_id'] ?? -1) === 0
);

// Scenario I — Risk creation itself takes the Team lock.
[$blockId, $centerA, $centerB, $teamA, $teamFree] = setup_fixtures(960000, 'I');
$connA = new_test_connection();
$connA->beginTransaction();
team_integrity_lock_team($connA, $teamA);
set_global_lock_timeout();

$lockBlockedRisk = null;
try {
    $lockBlockedRisk = submit_test_risk($teamA, 'PHASE1 RISK WHILE TEAM LOCKED');
} catch (PDOException $e) {
    $lockBlockedRisk = false;
}
check_case('I: Risk creation waits on a held Team lock', $lockBlockedRisk === false);
$connA->rollBack();

$riskAfterLockRelease = submit_test_risk($teamA, 'PHASE1 RISK AFTER TEAM LOCK RELEASE');
check_case('I: Risk creation succeeds after Team lock release', $riskAfterLockRelease !== false);

// Final integrity.
$db = db_open();
$mismatch = (int)$db->query("SELECT COUNT(*) FROM risks r JOIN team t ON t.value=r.team_id WHERE r.center_id<>t.center_id")->fetchColumn();
$orphan = (int)$db->query("SELECT COUNT(*) FROM risks r LEFT JOIN team t ON t.value=r.team_id WHERE r.team_id > 0 AND t.value IS NULL")->fetchColumn();
db_close($db);
check_case('No Risk/Team Center mismatch in isolated DB', $mismatch === 0);
check_case('No orphan Risk Team in isolated DB', $orphan === 0);

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
