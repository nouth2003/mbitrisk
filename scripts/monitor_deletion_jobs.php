#!/usr/bin/env php
<?php

/**
 * Risk deletion recovery job monitor (P2).
 *
 * Read-only. Exit codes:
 *   0 = healthy (no pending recovery jobs)
 *   1 = warning (pending/old pending jobs)
 *   2 = critical (stale PROCESSING claim or >= 3 attempts)
 *   3 = unknown (job table unavailable)
 *
 * Usage:
 *   php scripts/monitor_deletion_jobs.php
 *   php scripts/monitor_deletion_jobs.php --json
 *   php scripts/monitor_deletion_jobs.php --alert
 *
 * Inside Docker:
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/monitor_deletion_jobs.php --json
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(3);
}
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/risk_delete_monitor.php';

$args = $argv ?? [];
$json = in_array('--json', $args, true);
$alert = in_array('--alert', $args, true);

try {
    $health = risk_delete_job_health();
} catch (Throwable $e) {
    $health = [
        'table_exists' => false,
        'healthy' => false,
        'severity' => 'unknown',
        'message' => $e->getMessage(),
    ];
}

$exit = match ($health['severity'] ?? 'unknown') {
    'ok' => 0,
    'warning' => 1,
    'critical' => 2,
    default => 3,
};

if ($json) {
    echo json_encode($health, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
} else {
    echo "Risk deletion recovery job health: " . strtoupper((string) ($health['severity'] ?? 'unknown')) . "\n";
    if (!($health['table_exists'] ?? false)) {
        echo "  " . (string) ($health['message'] ?? 'Job table unavailable') . "\n";
    } else {
        echo "  pending_total:     " . (int) ($health['pending_total'] ?? 0) . "\n";
        echo "  stale_processing:  " . (int) ($health['stale_processing'] ?? 0) . "\n";
        echo "  old_pending:       " . (int) ($health['old_pending'] ?? 0) . "\n";
        echo "  high_attempts:     " . (int) ($health['high_attempts'] ?? 0) . "\n";
        echo "  last_created_at:   " . (string) ($health['last_created_at'] ?? '—') . "\n";
        echo "  last_completed_at: " . (string) ($health['last_completed_at'] ?? '—') . "\n";
        foreach (($health['status_counts'] ?? []) as $status => $count) {
            echo "  {$status}: {$count}\n";
        }
    }
}

if ($alert && $exit > 0) {
    error_log('[risk_deletion_monitor] severity=' . ($health['severity'] ?? 'unknown')
        . ' pending=' . (int) ($health['pending_total'] ?? 0)
        . ' stale=' . (int) ($health['stale_processing'] ?? 0)
        . ' high_attempts=' . (int) ($health['high_attempts'] ?? 0));
}

exit($exit);
