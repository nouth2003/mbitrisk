<?php

declare(strict_types=1);

/**
 * Phase 2–4 — Migrate Target Risk from L/I → planned CE (Phase 4 unified pipeline).
 *
 * Usage:
 *   php scripts/migrate_target_li_to_ce.php [--dry-run] [--limit=N] [--risk-id=5292]
 *
 * Logs: storage/logs/target_ce_migration.log
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__));
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_target_li_migration.php');

    $options = [
        'dry_run' => in_array('--dry-run', $argv, true),
        'limit' => 0,
        'risk_id' => 0,
        'log_path' => dirname(__DIR__) . '/storage/logs/' . CE_TARGET_LI_MIGRATION_LOG,
        'force' => in_array('--force-recompute', $argv, true) || in_array('--force', $argv, true),
    ];

foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $options['limit'] = (int) $m[1];
    }
    if (preg_match('/^--risk-id=(\d+)$/', $arg, $m)) {
        $options['risk_id'] = (int) $m[1];
    }
    if (preg_match('/^--log=(.+)$/', $arg, $m)) {
        $options['log_path'] = $m[1];
    }
}

echo "=== Target L/I → planned CE migration (Phase 4) ===\n";
echo 'Mode: ' . ($options['dry_run'] ? 'DRY-RUN' : 'WRITE') . "\n";

$result = ce_target_li_migration_run($options);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

if (!empty($result['drift_report'])) {
    echo "\n--- Drift report (risk_id | before | after | delta) ---\n";
    foreach ($result['drift_report'] as $row) {
        echo sprintf(
            "%d | %.2f | %.2f | %.4f\n",
            (int) $row['risk_id'],
            (float) $row['before_score'],
            (float) $row['after_score'],
            (float) $row['delta']
        );
    }
}

$drift_count = count($result['stats']['drift'] ?? []);
if (!$options['dry_run'] && $drift_count > 0) {
    fwrite(STDERR, "WARNING: {$drift_count} risk(s) with score drift > 0.01\n");
}

exit(!empty($result['ok']) ? 0 : 1);
