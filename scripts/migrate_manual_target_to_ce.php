<?php

declare(strict_types=1);

/**
 * Migrate manual Target Likelihood/Impact → Target CE (Phase 4 SSOT).
 *
 * Usage:
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/migrate_manual_target_to_ce.php [--dry-run] [--force-recompute] [--limit=N]
 *
 * Log: logs/ce_migration.log
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__));
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_manual_target_to_ce.php');

$options = [
    'dry_run' => in_array('--dry-run', $argv, true),
    'force' => in_array('--force-recompute', $argv, true) || in_array('--force', $argv, true),
    'limit' => 0,
    'log_path' => dirname(__DIR__) . '/logs/ce_migration.log',
];

foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $options['limit'] = (int) $m[1];
    }
    if (preg_match('/^--log=(.+)$/', $arg, $m)) {
        $options['log_path'] = $m[1];
    }
}

echo "=== Manual Target L/I → Target CE migration ===\n";
echo 'Mode: ' . ($options['dry_run'] ? 'DRY-RUN' : 'WRITE') . "\n";
echo 'Force: ' . ($options['force'] ? 'yes' : 'no') . "\n";

$result = ce_manual_target_to_ce_run($options);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

exit(!empty($result['ok']) ? 0 : 1);
