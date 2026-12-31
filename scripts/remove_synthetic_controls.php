<?php

declare(strict_types=1);

/**
 * Phase 5.2 — Remove synthetic migration controls; store CE baseline on risk_scoring.
 *
 * Usage: php scripts/remove_synthetic_controls.php [--dry-run]
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__));
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_phase5_cleanup.php');

$options = [
    'dry_run' => in_array('--dry-run', $argv, true),
    'log_path' => dirname(__DIR__) . '/storage/logs/' . CE_PHASE5_LOG,
];

echo "=== Phase 5.2: Remove synthetic controls → CE baseline ===\n";
$result = ce_phase5_migrate_synthetic_to_baseline($options);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

exit(!empty($result['ok']) ? 0 : 1);
