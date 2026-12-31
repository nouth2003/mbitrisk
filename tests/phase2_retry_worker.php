<?php
/**
 * Phase 2 worker for two-process concurrency tests.
 *
 * Runs ONLY against mbrisk_test123. It never resets the database.
 *
 * Usage:
 *   php tests/phase2_retry_worker.php audit <riskId> <operationId>
 *   php tests/phase2_retry_worker.php retry <jobId>
 */

declare(strict_types=1);

ini_set('display_errors', 'stderr');
error_reporting(E_ALL);

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/risk_delete_integrity.php');

test_db_guard();

$mode = (string) ($argv[1] ?? '');

try {
    if ($mode === 'audit') {
        $riskId = (int) ($argv[2] ?? 0);
        $operationId = (string) ($argv[3] ?? '');
        $ok = risk_delete_audit_event($riskId, 9, $operationId, 'PHASE2 CONCURRENT AUDIT');
        echo json_encode(['ok' => $ok], JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    }

    if ($mode === 'retry') {
        $jobId = (int) ($argv[2] ?? 0);
        $result = risk_delete_job_retry($jobId);
        echo json_encode($result, JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    }

    fwrite(STDERR, "Unknown worker mode\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
