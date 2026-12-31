<?php
/**
 * Phase 6 isolated Risk deletion job monitor test.
 *
 * Runs ONLY against mbrisk_test123. Seeds synthetic recovery jobs and checks
 * the read-only health helper and CLI exit codes.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/risk_delete_monitor.php');

test_db_guard();
test_db_reset();

$failures = 0;
$checks = 0;

function p6m_check(string $name, bool $ok, string $detail = ''): void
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

function p6m_seed(string $operationId, string $status, int $attempts, string $createdAtSql = 'NOW()', ?string $claimedAtSql = null): int
{
    $db = db_open();
    try {
        $claimedBySql = $claimedAtSql !== null ? "'stale-holder'" : 'NULL';
        $claimedAtValue = $claimedAtSql ?? 'NULL';
        $stmt = $db->prepare("
            INSERT INTO risk_deletion_jobs
                (operation_id, risk_ids, actor_user_id, status, audit_status, cleanup_status,
                 attempts, claimed_at, claimed_by, created_at, updated_at)
            VALUES
                (:operation_id, '[999999999]', 9, :status, 'PENDING', 'PENDING',
                 :attempts, {$claimedAtValue}, {$claimedBySql}, {$createdAtSql}, NOW())
        ");
        $stmt->execute([
            ':operation_id' => $operationId,
            ':status' => $status,
            ':attempts' => $attempts,
        ]);
        return (int) $db->lastInsertId();
    } finally {
        db_close($db);
    }
}

p6m_seed('PHASE6-OLD-PENDING', 'PENDING', 0, 'DATE_SUB(NOW(), INTERVAL 2 DAY)');
p6m_seed('PHASE6-STALE-PROCESSING', 'PROCESSING', 1, 'NOW()', 'DATE_SUB(NOW(), INTERVAL 31 MINUTE)');
p6m_seed('PHASE6-HIGH-ATTEMPTS', 'DELETED_AUDIT_PENDING', 4);
p6m_seed('PHASE6-COMPLETED', 'COMPLETED', 1);
p6m_seed('PHASE6-FAILED', 'FAILED_ROLLED_BACK', 1);

$health = risk_delete_job_health();
p6m_check('Job table exists', ($health['table_exists'] ?? false) === true);
p6m_check('Pending total counts retryable jobs', (int) ($health['pending_total'] ?? 0) === 3, 'pending=' . (int) ($health['pending_total'] ?? 0));
p6m_check('Stale PROCESSING claim is detected', (int) ($health['stale_processing'] ?? 0) === 1, 'stale=' . (int) ($health['stale_processing'] ?? 0));
p6m_check('Old pending job is detected', (int) ($health['old_pending'] ?? 0) === 1, 'old=' . (int) ($health['old_pending'] ?? 0));
p6m_check('High-attempt job is detected', (int) ($health['high_attempts'] ?? 0) === 1, 'high=' . (int) ($health['high_attempts'] ?? 0));
p6m_check('Health severity is critical', ($health['severity'] ?? '') === 'critical');
p6m_check('Health is not healthy', ($health['healthy'] ?? true) === false);
p6m_check('Status counts include COMPLETED', (int) ($health['status_counts']['COMPLETED'] ?? 0) === 1);

$script = dirname(__DIR__) . '/scripts/monitor_deletion_jobs.php';
$cmd = 'DB_DATABASE=' . escapeshellarg(DB_DATABASE)
    . ' ' . escapeshellarg(PHP_BINARY)
    . ' ' . escapeshellarg($script)
    . ' --json';
$lines = [];
$code = 0;
exec($cmd, $lines, $code);
$cliHealth = json_decode(implode("\n", $lines), true);
p6m_check('CLI monitor exits 2 for critical health', $code === 2, 'exit=' . $code);
p6m_check('CLI JSON reports critical severity', is_array($cliHealth) && ($cliHealth['severity'] ?? '') === 'critical');

test_db_reset();

$lines = [];
$code = 0;
exec($cmd, $lines, $code);
$healthy = json_decode(implode("\n", $lines), true);
p6m_check('CLI monitor exits 0 when no jobs remain', $code === 0, 'exit=' . $code);
p6m_check('CLI JSON reports ok severity after reset', is_array($healthy) && ($healthy['severity'] ?? '') === 'ok');

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
