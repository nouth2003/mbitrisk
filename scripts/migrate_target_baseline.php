<?php

declare(strict_types=1);

/**
 * Phase 5 orchestrator — split dual controls, baseline migration, validate zero drift.
 *
 * Usage: php scripts/migrate_target_baseline.php [--dry-run] [--skip-split]
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__));
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_phase5_cleanup.php');

$dry = in_array('--dry-run', $argv, true);
$skip_split = in_array('--skip-split', $argv, true);
$log_path = dirname(__DIR__) . '/storage/logs/' . CE_PHASE5_LOG;
$report_path = dirname(__DIR__) . '/storage/report/phase5_validation.md';

echo "=== Phase 5: CE Model Finalization ===\n";
echo 'Mode: ' . ($dry ? 'DRY-RUN' : 'WRITE') . "\n";

ce_target_baseline_ensure_schema();

$orphans = ce_phase5_cleanup_orphan_rce_rows($dry);
ce_phase5_log('ORPHAN_RCE removed=' . $orphans, $log_path);

$db = db_open();
$synthetic_in = '';
$synthetic_ids = ce_target_baseline_get_synthetic_control_ids();
if ($synthetic_ids !== []) {
    $synthetic_in = implode(',', array_map('intval', $synthetic_ids));
}
$risk_ids = $synthetic_in !== ''
    ? ($db->query("SELECT DISTINCT risk_id FROM risk_control_effectiveness WHERE control_id IN ({$synthetic_in})")->fetchAll(PDO::FETCH_COLUMN) ?: [])
    : ($db->query('SELECT id FROM risks ORDER BY id ASC')->fetchAll(PDO::FETCH_COLUMN) ?: []);
db_close($db);

$before_scores = ce_phase5_snapshot_target_scores(array_map('intval', $risk_ids));
ce_phase5_log('SNAPSHOT risks=' . count($before_scores), $log_path);

$split_result = ['ok' => true, 'skipped' => true];
if (!$skip_split) {
    $split_result = ce_phase5_split_dual_status_controls(['dry_run' => $dry, 'log_path' => $log_path]);
    $split_result['skipped'] = false;
}

$baseline_result = ce_phase5_migrate_synthetic_to_baseline(['dry_run' => $dry, 'log_path' => $log_path]);

if (!$dry && function_exists('ce_recompute_all_dirty')) {
    require_once realpath(__DIR__ . '/../includes/ce_engine.php');
    ce_recompute_all_dirty();
    ce_phase5_log('RECOMPUTE ce_recompute_all_dirty()', $log_path);
}

$validation = ce_phase5_validate([
    'before_scores' => $before_scores,
    'tolerance' => 0.01,
]);
ce_phase5_write_report($validation, ['tolerance' => 0.01], $report_path);

echo json_encode([
    'ok' => !empty($split_result['ok']) && !empty($baseline_result['ok']) && !empty($validation['ok']),
    'dry_run' => $dry,
    'split' => $split_result,
    'baseline' => $baseline_result,
    'validation' => $validation,
    'report_path' => $report_path,
    'log_path' => $log_path,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

if (!empty($validation['drift'])) {
    echo "\n--- Drift ---\n";
    foreach ($validation['drift'] as $row) {
        echo sprintf(
            "%d | %.2f | %.2f | %.4f\n",
            (int) $row['risk_id'],
            (float) $row['before_score'],
            (float) $row['after_score'],
            (float) $row['delta']
        );
    }
}

exit(!empty($validation['ok']) && !empty($baseline_result['ok']) ? 0 : 1);
