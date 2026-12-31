<?php
/**
 * Phase 0 isolated retry/idempotency test.
 *
 * Runs ONLY against mbrisk_test123. Uses a synthetic operation/job and resets
 * the isolated DB at the end.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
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

$operationId = 'PHASE0-RETRY-' . bin2hex(random_bytes(8));
$syntheticRiskId = 999999999;

$db = db_open();
$stmt = $db->prepare("
    INSERT INTO risk_deletion_jobs
        (operation_id, risk_ids, actor_user_id, status, audit_status, cleanup_status)
    VALUES
        (:operation_id, :risk_ids, 9, 'DELETED_AUDIT_PENDING', 'FAILED', 'DONE')
");
$stmt->execute([
    ':operation_id' => $operationId,
    ':risk_ids' => json_encode([$syntheticRiskId]),
]);
$jobId = (int) $db->lastInsertId();
db_close($db);

$first = risk_delete_job_retry($jobId);
check_case('Retry completes pending job', $first['status'] === 'COMPLETED', $first['status'] . ' ' . implode(';', $first['errors']));

$db = db_open();
$stmt = $db->prepare('SELECT COUNT(*) FROM audit_log WHERE operation_id = :operation_id');
$stmt->execute([':operation_id' => $operationId]);
$auditAfterFirst = (int) $stmt->fetchColumn();
db_close($db);
check_case('Retry writes one idempotent audit event', $auditAfterFirst === 1, 'audit=' . $auditAfterFirst);

$second = risk_delete_job_retry($jobId);
check_case('Second retry returns COMPLETED', $second['status'] === 'COMPLETED');

$db = db_open();
$stmt = $db->prepare('SELECT COUNT(*) FROM audit_log WHERE operation_id = :operation_id');
$stmt->execute([':operation_id' => $operationId]);
$auditAfterSecond = (int) $stmt->fetchColumn();
$stmt = $db->prepare('SELECT status, audit_status, cleanup_status FROM risk_deletion_jobs WHERE id = :id');
$stmt->execute([':id' => $jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
db_close($db);
check_case('Second retry does not duplicate audit event', $auditAfterSecond === 1, 'audit=' . $auditAfterSecond);
check_case('Job status is COMPLETED/DONE/DONE', ($job['status'] ?? '') === 'COMPLETED' && ($job['audit_status'] ?? '') === 'DONE' && ($job['cleanup_status'] ?? '') === 'DONE');

$longOperation = str_repeat('x', 65);
$auditFailure = risk_delete_audit_event(999999999, 9, $longOperation, 'PHASE0 FAILURE PATH');
check_case('Audit failure is contained and reported false', $auditFailure === false);

$db = db_open();
$stmt = $db->prepare('SELECT COUNT(*) FROM audit_log WHERE operation_id = :operation_id');
$stmt->execute([':operation_id' => $longOperation]);
$failedAuditRows = (int) $stmt->fetchColumn();
db_close($db);
check_case('Failed audit wrote no partial event', $failedAuditRows === 0);

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
