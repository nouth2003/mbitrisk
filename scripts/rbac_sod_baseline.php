#!/usr/bin/env php
<?php
/* Capture current SoD conflicts into rbac_sod_baseline (run before GRADUAL rollout). */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_sod.php';

$truncate = in_array('--truncate', $argv, true);
$dry_run = in_array('--dry-run', $argv, true);

if (!rbac_sod_table_exists('rbac_sod_baseline')) {
    fwrite(STDERR, "Table rbac_sod_baseline missing. Run migration 011_rbac_sod_baseline.sql first.\n");
    exit(1);
}

$violations = rbac_detect_sod_violations(null);
echo 'Found ' . count($violations) . " conflict(s) to snapshot.\n";

if ($dry_run) {
    foreach ($violations as $v) {
        printf(
            "  user_id=%d  %s + %s\n",
            $v['user_id'],
            $v['role_1'],
            $v['role_2']
        );
    }
    exit(0);
}

$result = rbac_sod_baseline_capture($truncate);
echo "Inserted: {$result['inserted']}, skipped: {$result['skipped']}\n";
if ($truncate) {
    echo "Baseline table was truncated before capture.\n";
}
echo "Snapshot time: " . ($result['snapshot_time'] ?? 'n/a') . "\n";
exit($result['inserted'] >= 0 ? 0 : 1);
