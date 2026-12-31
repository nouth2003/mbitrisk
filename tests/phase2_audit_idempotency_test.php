<?php
/**
 * Phase 2 isolated audit-idempotency and atomic-claim test.
 *
 * Runs ONLY against mbrisk_test123. Uses synthetic job/audit records and
 * resets the isolated DB at the end.
 *
 * Verifies:
 *  - migration 137 preconditions;
 *  - unique (operation_id, risk_id) audit key under two processes;
 *  - atomic PROCESSING claim blocks a second worker;
 *  - stale claim recovery;
 *  - concurrent retry produces exactly one audit event;
 *  - terminal failed jobs are not reprocessed;
 *  - oversized operation IDs still fail without a partial audit row.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/risk_delete_integrity.php');

test_db_guard();
test_db_reset();

$failures = 0;
$checks = 0;

function p2_check(string $name, bool $ok, string $detail = ''): void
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

function p2_job(int $jobId): array
{
    $db = db_open();
    try {
        $stmt = $db->prepare('SELECT * FROM risk_deletion_jobs WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $jobId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    } finally {
        db_close($db);
    }
}

function p2_audit_count(string $operationId, int $riskId = 0): int
{
    $db = db_open();
    try {
        if ($riskId > 0) {
            $stmt = $db->prepare('SELECT COUNT(*) FROM audit_log WHERE operation_id = :op AND risk_id = :rid');
            $stmt->execute([':op' => $operationId, ':rid' => $riskId]);
        } else {
            $stmt = $db->prepare('SELECT COUNT(*) FROM audit_log WHERE operation_id = :op');
            $stmt->execute([':op' => $operationId]);
        }
        return (int) $stmt->fetchColumn();
    } finally {
        db_close($db);
    }
}

function p2_seed_job(
    string $operationId,
    array $riskIds,
    string $status,
    string $auditStatus,
    string $cleanupStatus,
    int $attempts = 0,
    ?string $claimedBy = null,
    ?int $claimedAgoMinutes = null
): int {
    $db = db_open();
    try {
        $stmt = $db->prepare("
            INSERT INTO risk_deletion_jobs
                (operation_id, risk_ids, actor_user_id, status, audit_status,
                 cleanup_status, attempts, claimed_by, claimed_at)
            VALUES
                (:operation_id, :risk_ids, 9, :status, :audit_status,
                 :cleanup_status, :attempts, :claimed_by, NULL)
        ");
        $stmt->execute([
            ':operation_id' => $operationId,
            ':risk_ids' => json_encode(array_values(array_map('intval', $riskIds))),
            ':status' => $status,
            ':audit_status' => $auditStatus,
            ':cleanup_status' => $cleanupStatus,
            ':attempts' => $attempts,
            ':claimed_by' => $claimedBy,
        ]);
        $jobId = (int) $db->lastInsertId();

        if ($claimedAgoMinutes !== null) {
            $stmt = $db->prepare('
                UPDATE risk_deletion_jobs
                SET claimed_at = DATE_SUB(NOW(), INTERVAL :minutes MINUTE)
                WHERE id = :id
            ');
            $stmt->execute([':minutes' => max(0, $claimedAgoMinutes), ':id' => $jobId]);
        }

        return $jobId;
    } finally {
        db_close($db);
    }
}

function p2_worker_command(array $args): string
{
    $command = 'DB_DATABASE=' . escapeshellarg(DB_DATABASE)
        . ' ' . escapeshellarg(PHP_BINARY)
        . ' ' . escapeshellarg(__DIR__ . '/phase2_retry_worker.php');
    foreach ($args as $arg) {
        $command .= ' ' . escapeshellarg((string) $arg);
    }
    return $command;
}

/**
 * Start all workers first, then collect their output. This gives the
 * processes a real chance to overlap.
 *
 * @param array<string, array<int, mixed>> $workerArgs
 * @return array<string, array{stdout:string,stderr:string,exit:int}>
 */
function p2_run_workers(array $workerArgs): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $running = [];
    foreach ($workerArgs as $key => $args) {
        $pipes = [];
        $process = proc_open(p2_worker_command($args), $descriptors, $pipes, dirname(__DIR__));
        if (!is_resource($process)) {
            throw new RuntimeException('Failed to start worker ' . $key);
        }
        $running[$key] = ['process' => $process, 'pipes' => $pipes];
    }

    $results = [];
    foreach ($running as $key => $item) {
        $stdout = stream_get_contents($item['pipes'][1]);
        $stderr = stream_get_contents($item['pipes'][2]);
        fclose($item['pipes'][0]);
        fclose($item['pipes'][1]);
        fclose($item['pipes'][2]);
        $exit = proc_close($item['process']);
        $results[$key] = [
            'stdout' => (string) $stdout,
            'stderr' => (string) $stderr,
            'exit' => (int) $exit,
        ];
    }

    return $results;
}

function p2_decode_worker(array $result): array
{
    $lines = array_values(array_filter(array_map('trim', explode("\n", (string) ($result['stdout'] ?? '')))));
    $last = $lines ? (string) end($lines) : '';
    $decoded = json_decode($last, true);
    return is_array($decoded) ? $decoded : [];
}

// ── Migration 137 preconditions ────────────────────────────────────────────
$db = db_open();
try {
    $uniqueKey = $db->query("SHOW INDEX FROM audit_log WHERE Key_name = 'uk_audit_operation_risk'")->fetchAll(PDO::FETCH_ASSOC);
    $statusColumn = $db->query("SHOW COLUMNS FROM risk_deletion_jobs LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
    $claimedAt = $db->query("SHOW COLUMNS FROM risk_deletion_jobs LIKE 'claimed_at'")->fetch(PDO::FETCH_ASSOC);
    $claimedBy = $db->query("SHOW COLUMNS FROM risk_deletion_jobs LIKE 'claimed_by'")->fetch(PDO::FETCH_ASSOC);
    $claimIndex = $db->query("SHOW INDEX FROM risk_deletion_jobs WHERE Key_name = 'idx_risk_deletion_claim'")->fetchAll(PDO::FETCH_ASSOC);
} finally {
    db_close($db);
}

p2_check('Migration 137: unique audit key exists', count($uniqueKey) === 2);
p2_check('Migration 137: PROCESSING status exists', strpos((string) ($statusColumn['Type'] ?? ''), "'PROCESSING'") !== false);
p2_check('Migration 137: claimed_at exists', !empty($claimedAt));
p2_check('Migration 137: claimed_by exists', !empty($claimedBy));
p2_check('Migration 137: claim index exists', !empty($claimIndex));

if ($failures > 0) {
    test_db_reset();
    echo "\n{$checks} checks, {$failures} failure(s)\n";
    exit(1);
}

// ── Sequential audit idempotency ───────────────────────────────────────────
$seqOp = 'PHASE2-SEQ-' . bin2hex(random_bytes(8));
$seqRisk = 900001;
$seqFirst = risk_delete_audit_event($seqRisk, 9, $seqOp, 'first');
$seqSecond = risk_delete_audit_event($seqRisk, 9, $seqOp, 'second');
p2_check('Sequential audit first insert returns true', $seqFirst === true);
p2_check('Sequential audit duplicate insert returns true', $seqSecond === true);
p2_check('Sequential audit has exactly one row', p2_audit_count($seqOp, $seqRisk) === 1, 'rows=' . p2_audit_count($seqOp, $seqRisk));

// ── Concurrent audit insert race ───────────────────────────────────────────
$raceOp = 'PHASE2-RACE-' . bin2hex(random_bytes(8));
$raceRisk = 900002;
$raceWorkers = p2_run_workers([
    'a' => ['audit', $raceRisk, $raceOp],
    'b' => ['audit', $raceRisk, $raceOp],
]);
$raceA = p2_decode_worker($raceWorkers['a']);
$raceB = p2_decode_worker($raceWorkers['b']);
p2_check('Concurrent audit worker A succeeds', ($raceA['ok'] ?? false) === true, (string) $raceWorkers['a']['stderr']);
p2_check('Concurrent audit worker B succeeds', ($raceB['ok'] ?? false) === true, (string) $raceWorkers['b']['stderr']);
p2_check('Concurrent audit has exactly one row', p2_audit_count($raceOp, $raceRisk) === 1, 'rows=' . p2_audit_count($raceOp, $raceRisk));

// ── Active claim blocks a second worker ────────────────────────────────────
$busyOp = 'PHASE2-BUSY-' . bin2hex(random_bytes(8));
$busyJobId = p2_seed_job($busyOp, [900003], 'PROCESSING', 'PENDING', 'PENDING', 0, 'holder-token', 0);
$busy = risk_delete_job_retry($busyJobId);
p2_check('Active claim returns IN_PROGRESS', ($busy['status'] ?? '') === 'IN_PROGRESS', (string) ($busy['status'] ?? ''));
p2_check('Active claim wrote no audit event', p2_audit_count($busyOp) === 0);
$busyJob = p2_job($busyJobId);
p2_check(
    'Active claim is not overwritten',
    ($busyJob['status'] ?? '') === 'PROCESSING' && (int) ($busyJob['attempts'] ?? -1) === 0,
    'status=' . (string) ($busyJob['status'] ?? '') . ' attempts=' . (string) ($busyJob['attempts'] ?? '')
);

// ── Stale claim recovery ───────────────────────────────────────────────────
$db = db_open();
try {
    $stmt = $db->prepare('UPDATE risk_deletion_jobs SET claimed_at = DATE_SUB(NOW(), INTERVAL 31 MINUTE) WHERE id = :id');
    $stmt->execute([':id' => $busyJobId]);
} finally {
    db_close($db);
}

$reclaimed = risk_delete_job_retry($busyJobId);
p2_check('Stale claim is reclaimed and completes', ($reclaimed['status'] ?? '') === 'COMPLETED', (string) ($reclaimed['status'] ?? ''));
p2_check('Stale claim wrote one audit event', p2_audit_count($busyOp) === 1);
$busyJob = p2_job($busyJobId);
p2_check(
    'Stale claim finalized job',
    ($busyJob['status'] ?? '') === 'COMPLETED'
        && ($busyJob['audit_status'] ?? '') === 'DONE'
        && ($busyJob['cleanup_status'] ?? '') === 'DONE'
);
p2_check('Stale claim increments attempts once', (int) ($busyJob['attempts'] ?? -1) === 1, 'attempts=' . (string) ($busyJob['attempts'] ?? ''));
p2_check('Stale claim clears claim columns', ($busyJob['claimed_at'] ?? null) === null && ($busyJob['claimed_by'] ?? null) === null);

// ── Concurrent retry race ──────────────────────────────────────────────────
$jobOp = 'PHASE2-JOB-' . bin2hex(random_bytes(8));
$jobRisk = 900004;
$jobId = p2_seed_job($jobOp, [$jobRisk], 'DELETED_AUDIT_PENDING', 'FAILED', 'DONE', 0);
$jobWorkers = p2_run_workers([
    'a' => ['retry', $jobId],
    'b' => ['retry', $jobId],
]);
$jobA = p2_decode_worker($jobWorkers['a']);
$jobB = p2_decode_worker($jobWorkers['b']);
$jobAStatus = (string) ($jobA['status'] ?? '');
$jobBStatus = (string) ($jobB['status'] ?? '');
p2_check('Concurrent retry worker A completes or reports in-progress', in_array($jobAStatus, ['COMPLETED', 'IN_PROGRESS'], true), $jobAStatus . ' ' . (string) $jobWorkers['a']['stderr']);
p2_check('Concurrent retry worker B completes or reports in-progress', in_array($jobBStatus, ['COMPLETED', 'IN_PROGRESS'], true), $jobBStatus . ' ' . (string) $jobWorkers['b']['stderr']);
p2_check('At least one concurrent retry completed', $jobAStatus === 'COMPLETED' || $jobBStatus === 'COMPLETED', $jobAStatus . '/' . $jobBStatus);
p2_check('Concurrent retry wrote exactly one audit event', p2_audit_count($jobOp, $jobRisk) === 1, 'rows=' . p2_audit_count($jobOp, $jobRisk));
$job = p2_job($jobId);
p2_check(
    'Concurrent retry finalized job once',
    ($job['status'] ?? '') === 'COMPLETED' && (int) ($job['attempts'] ?? -1) === 1,
    'status=' . (string) ($job['status'] ?? '') . ' attempts=' . (string) ($job['attempts'] ?? '')
);

// ── Retry after completion is idempotent ───────────────────────────────────
$again = risk_delete_job_retry($jobId);
p2_check('Retry after completion returns COMPLETED', ($again['status'] ?? '') === 'COMPLETED', (string) ($again['status'] ?? ''));
p2_check('Retry after completion does not duplicate audit', p2_audit_count($jobOp, $jobRisk) === 1);
$job = p2_job($jobId);
p2_check('Retry after completion does not increment attempts', (int) ($job['attempts'] ?? -1) === 1, 'attempts=' . (string) ($job['attempts'] ?? ''));

// ── Terminal failed job is not reprocessed ─────────────────────────────────
$termOp = 'PHASE2-TERM-' . bin2hex(random_bytes(8));
$termJobId = p2_seed_job($termOp, [900005], 'FAILED_ROLLED_BACK', 'PENDING', 'PENDING', 0);
$term = risk_delete_job_retry($termJobId);
p2_check('Terminal failed job is not reprocessed', ($term['status'] ?? '') === 'FAILED_ROLLED_BACK', (string) ($term['status'] ?? ''));
p2_check('Terminal failed job wrote no audit event', p2_audit_count($termOp) === 0);

// ── Oversized operation ID still fails closed ──────────────────────────────
$longOp = str_repeat('x', 65);
$longResult = risk_delete_audit_event(900006, 9, $longOp, 'PHASE2 FAILURE');
p2_check('Oversized operation ID still fails', $longResult === false);
p2_check('Oversized operation ID wrote no row', p2_audit_count($longOp) === 0);

// ── Final duplicate check ──────────────────────────────────────────────────
$db = db_open();
try {
    $duplicates = (int) $db->query("
        SELECT COUNT(*) FROM (
            SELECT operation_id, risk_id
            FROM audit_log
            WHERE operation_id IS NOT NULL
            GROUP BY operation_id, risk_id
            HAVING COUNT(*) > 1
        ) duplicate_groups
    ")->fetchColumn();
} finally {
    db_close($db);
}
p2_check('No duplicate (operation_id, risk_id) rows exist', $duplicates === 0, 'duplicates=' . $duplicates);

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
