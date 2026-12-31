<?php
/**
 * G4-R Package 1 (F-G4-01) review-cycle retention tests.
 *
 * Runs ONLY against mbrisk_test123. Uses synthetic records; never touches
 * mbriskdata or existing business snapshots.
 */
declare(strict_types=1);

require_once __DIR__ . '/test_db_bootstrap.php';
require_once realpath(__DIR__ . '/../includes/review_cycles.php');

// Prepare CSRF helper test before any output (session_start needs no prior output).
if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}
require_once realpath(__DIR__ . '/../includes/csrf.php');
require_once realpath(__DIR__ . '/../includes/review_cycles_display.php');
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$_SESSION['csrf_token'] = 'p1-test-token';
$_POST = [];
$p1CsrfMissingRejected = !review_cycle_csrf_valid();
$_POST['csrf_token'] = 'p1-test-token';
$p1CsrfValidAccepted = review_cycle_csrf_valid();

$failures = 0;
function p1_check(string $label, bool $cond): void
{
    global $failures;
    echo ($cond ? 'PASS' : 'FAIL') . '  ' . $label . "\n";
    if (!$cond) {
        $failures++;
    }
}

function p1_insert_evidence(PDO $db, int $cycleId, int $riskId): void
{
    $db->prepare("
        INSERT INTO risk_review_snapshots
            (review_cycle_id, risk_id, risk_code, prefix_code, risk_name, risk_category, created_by_user_id)
        VALUES (:c, :r, 'P1-SNAP', 'P1', 'P1 synthetic snapshot', 'Synthetic', 9)
    ")->execute([':c' => $cycleId, ':r' => $riskId]);

    $db->prepare("
        INSERT INTO risk_review_cycle_logs
            (review_cycle_id, action, description, user_id, username, role, previous_status, new_status)
        VALUES (:c, 'seed', 'P1 synthetic log', 9, 'phase0_test_admin', 'admin', 'Draft', 'Draft')
    ")->execute([':c' => $cycleId]);

    $db->prepare("
        INSERT INTO review_cycle_risk_approvals
            (review_cycle_id, risk_id, approval_level, reviewer_id, status, created_at, created_by)
        VALUES (:c, :r, 1, 9, 'Pending', NOW(), 9)
    ")->execute([':c' => $cycleId, ':r' => $riskId]);

    $db->prepare("
        INSERT INTO review_cycle_risks (review_cycle_id, risk_id, added_by, team_id, center_id)
        VALUES (:c, :r, 9, 900003, 900002)
    ")->execute([':c' => $cycleId, ':r' => $riskId]);
}

function p1_create_cycle(PDO $db, int $cycleId, string $status, int $riskId): void
{
    $db->prepare("
        INSERT INTO risk_review_cycles
            (id, cycle_name, year, center_id, center_name, status, created_by_user_id, created_by_username)
        VALUES (:id, :name, 2026, 900002, 'P1 Synthetic Center', :status, 9, 'phase0_test_admin')
    ")->execute([':id' => $cycleId, ':name' => 'P1 Synthetic Cycle ' . $cycleId, ':status' => $status]);
    p1_insert_evidence($db, $cycleId, $riskId);
}

test_db_guard();
if (DB_DATABASE !== 'mbrisk_test123') {
    fwrite(STDERR, "Refusing: DB_DATABASE=" . DB_DATABASE . "\n");
    exit(1);
}

$_SESSION['uid'] = 9;
$_SESSION['user'] = 'phase0_test_admin';
$_SESSION['role'] = 'admin';

test_db_reset();
$db = db_open();
try {
    test_db_insert_block(900001, 'P1 SYNTHETIC BLOCK', 'P1BLK');
    test_db_insert_center(900002, 900001, 'P1 SYNTHETIC CENTER', 'P1CTR');
    test_db_insert_team(900003, 900002, 'P1 SYNTHETIC TEAM');
    $riskId = test_db_insert_risk(900003, 900002, 'P1 SYNTHETIC RISK', 9);
    $db = db_open();

    // P1-T01: Draft delete archives snapshots/logs/approvals.
    p1_create_cycle($db, 900010, 'Draft', $riskId);
    $before = rc_retention_source_state($db, 900010);
    $res = delete_review_cycle(900010);
    $db = db_open();
    p1_check('P1-T01 Draft delete succeeds', !empty($res['success']));
    p1_check('P1-T01 live cycle removed', (int) $db->query('SELECT COUNT(*) FROM risk_review_cycles WHERE id=900010')->fetchColumn() === 0);
    p1_check('P1-T01 live snapshots removed', (int) $db->query('SELECT COUNT(*) FROM risk_review_snapshots WHERE review_cycle_id=900010')->fetchColumn() === 0);
    $archSnap = rc_retention_snapshot_state($db, 900010, true);
    $archLog = rc_retention_log_state($db, 900010, true);
    $archAppr = rc_retention_approval_state($db, 900010, true);
    p1_check('P1-T01 snapshot archive matches', $archSnap['count'] === $before['snapshots']['count'] && $archSnap['hash'] === $before['snapshots']['hash']);
    p1_check('P1-T01 log archive matches', $archLog['count'] === $before['logs']['count'] && $archLog['hash'] === $before['logs']['hash']);
    p1_check('P1-T01 approval archive matches', $archAppr['count'] === $before['approvals']['count'] && $archAppr['hash'] === $before['approvals']['hash']);
    p1_check('P1-T01 deletion audit event exists', (int) $db->query("SELECT COUNT(*) FROM audit_log WHERE operation_id = " . $db->quote((string) ($res['operation_id'] ?? '')) . " AND log_type='review_cycle'")->fetchColumn() === 1);

    // P1-T02: Approved cycle delete via retention service (bulk path).
    p1_create_cycle($db, 900011, 'Approved', $riskId);
    $beforeApproved = rc_retention_source_state($db, 900011);
    $resApproved = rc_retention_delete_cycle($db, 900011, 9, 'bulk_delete', null, null, true);
    p1_check('P1-T02 Approved delete succeeds', !empty($resApproved['success']));
    p1_check('P1-T02 snapshots archived', rc_retention_snapshot_state($db, 900011, true)['count'] === $beforeApproved['snapshots']['count']);
    p1_check('P1-T02 live cycle removed', (int) $db->query('SELECT COUNT(*) FROM risk_review_cycles WHERE id=900011')->fetchColumn() === 0);

    // P1-T03/T03a-c: D2 Approved -> Draft preserves snapshots and writes atomic audit.
    p1_create_cycle($db, 900012, 'Approved', $riskId);
    $beforeD2 = rc_retention_snapshot_state($db, 900012, false);
    $resD2 = transition_review_cycle(900012, 'Draft', 'P1 D2 override test', true);
    $db = db_open();
    p1_check('P1-T03 D2 transition succeeds', !empty($resD2['success']));
    p1_check('P1-T03 D2 status Draft', (string) $db->query('SELECT status FROM risk_review_cycles WHERE id=900012')->fetchColumn() === 'Draft');
    $afterD2 = rc_retention_snapshot_state($db, 900012, false);
    p1_check('P1-T03 D2 snapshots unchanged', $afterD2['count'] === $beforeD2['count'] && $afterD2['hash'] === $beforeD2['hash']);
    $audit = $db->query("SELECT COUNT(*) FROM risk_review_cycle_logs WHERE review_cycle_id=900012 AND action='admin_override' AND previous_status='Approved' AND new_status='Draft' AND operation_id IS NOT NULL")->fetchColumn();
    p1_check('P1-T03 D2 audit event has required fields', (int) $audit === 1);
    $op = $db->query("SELECT COUNT(*) FROM review_cycle_archive_operation WHERE cycle_id=900012 AND action='approved_to_draft' AND status='completed'")->fetchColumn();
    p1_check('P1-T03 D2 operation recorded', (int) $op === 1);
    $logCountBefore = (int) $db->query("SELECT COUNT(*) FROM risk_review_cycle_logs WHERE review_cycle_id=900012")->fetchColumn();
    $resD2Again = rc_retention_revert_to_draft($db, 900012, 9, 'admin_override', null, true);
    $logCountAfter = (int) $db->query("SELECT COUNT(*) FROM risk_review_cycle_logs WHERE review_cycle_id=900012")->fetchColumn();
    p1_check('P1-T03b repeated D2 request no duplicate event', !empty($resD2Again['success']) && $logCountAfter === $logCountBefore);

    // P1-T04: bulk-style multi-cycle delete in caller transaction.
    p1_create_cycle($db, 900013, 'Draft', $riskId);
    p1_create_cycle($db, 900014, 'Draft', $riskId);
    $db->beginTransaction();
    rc_retention_delete_cycle($db, 900013, 9, 'bulk_delete', null, null, false);
    rc_retention_delete_cycle($db, 900014, 9, 'bulk_delete', null, null, false);
    $db->commit();
    p1_check('P1-T04 both cycles archived/deleted', (int) $db->query('SELECT COUNT(*) FROM risk_review_cycles WHERE id IN (900013,900014)')->fetchColumn() === 0
        && (int) $db->query('SELECT COUNT(*) FROM risk_review_snapshot_archive WHERE review_cycle_id IN (900013,900014)')->fetchColumn() >= 2);

    // P1-T05: repeated archive request is idempotent.
    p1_create_cycle($db, 900016, 'Draft', $riskId);
    $first = rc_retention_archive_cycle($db, 900016, 9, 'test_archive');
    $second = rc_retention_archive_cycle($db, 900016, 9, 'test_archive_retry');
    $archCount = (int) $db->query('SELECT COUNT(*) FROM risk_review_snapshot_archive WHERE review_cycle_id=900016')->fetchColumn();
    p1_check('P1-T05 archive retry has no duplicates', !empty($first['success']) && !empty($second['success']) && $archCount === 1);

    // P1-T06/T15: failure in a multi-cycle transaction rolls back earlier deletes.
    p1_create_cycle($db, 900015, 'Draft', $riskId);
    $rolledBack = false;
    $db->beginTransaction();
    try {
        rc_retention_delete_cycle($db, 900015, 9, 'bulk_delete', null, null, false);
        rc_retention_delete_cycle($db, 999999, 9, 'bulk_delete', null, null, false);
    } catch (Throwable $e) {
        $db->rollBack();
        $rolledBack = true;
    }
    p1_check('P1-T06 transaction failure rolls back', $rolledBack
        && (int) $db->query('SELECT COUNT(*) FROM risk_review_cycles WHERE id=900015')->fetchColumn() === 1
        && (int) $db->query('SELECT COUNT(*) FROM risk_review_snapshots WHERE review_cycle_id=900015')->fetchColumn() === 1);

    // P1-T21: archive table unavailable -> fail closed.
    p1_create_cycle($db, 900017, 'Draft', $riskId);
    $db->exec('RENAME TABLE risk_review_snapshot_archive TO risk_review_snapshot_archive_p1bak');
    $blocked = false;
    try {
        $r = delete_review_cycle(900017);
        $blocked = empty($r['success']);
    } catch (Throwable $e) {
        $blocked = true;
    }
    $db = db_open();
    $db->exec('RENAME TABLE risk_review_snapshot_archive_p1bak TO risk_review_snapshot_archive');
    p1_check('P1-T21 archive unavailable fails closed', $blocked
        && (int) $db->query('SELECT COUNT(*) FROM risk_review_cycles WHERE id=900017')->fetchColumn() === 1);

    // P1-T03a/P1-T08: audit table unavailable -> D2 status rolls back.
    p1_create_cycle($db, 900018, 'Approved', $riskId);
    $beforeFailD2 = rc_retention_snapshot_state($db, 900018, false);
    $db->exec('RENAME TABLE risk_review_cycle_logs TO risk_review_cycle_logs_p1bak');
    $d2Blocked = false;
    try {
        $r = rc_retention_revert_to_draft($db, 900018, 9, 'admin_override', null, true);
        $d2Blocked = empty($r['success']);
    } catch (Throwable $e) {
        $d2Blocked = true;
    }
    $db = db_open();
    $db->exec('RENAME TABLE risk_review_cycle_logs_p1bak TO risk_review_cycle_logs');
    $afterFailD2 = rc_retention_snapshot_state($db, 900018, false);
    p1_check('P1-T03a audit failure rolls back D2', $d2Blocked
        && (string) $db->query('SELECT status FROM risk_review_cycles WHERE id=900018')->fetchColumn() === 'Approved'
        && $afterFailD2['count'] === $beforeFailD2['count'] && $afterFailD2['hash'] === $beforeFailD2['hash']);

    // P1-T12: CSRF helper rejects missing token (prepared before output).
    p1_check('P1-T12 CSRF missing token rejected', $p1CsrfMissingRejected);
    p1_check('P1-T12 CSRF valid token accepted', $p1CsrfValidAccepted);

    // P1-T16: shared baseline is not touched by this test (assert test DB only).
    p1_check('P1-T16 test DB isolation', DB_DATABASE === 'mbrisk_test123');
} finally {
    db_close($db);
    test_db_reset();
}

echo "\nResult: " . ($failures === 0 ? 'PASS' : 'FAIL') . " ({$failures} failure(s))\n";
exit($failures === 0 ? 0 : 1);
