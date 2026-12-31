<?php

declare(strict_types=1);

/**
 * L/I BASE → CE BASE migration (Option A: pseudo control).
 *
 * Usage:
 *   php scripts/run_li_to_ce_migration.php [--dry-run] [--validate-only] [--force] [--limit=N] [--batch-size=200]
 *
 * P0: Take a DB backup before running in production.
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__));
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_li_to_ce_migration.php');

$options = [
    'dry_run' => in_array('--dry-run', $argv, true),
    'validate_only' => in_array('--validate-only', $argv, true),
    'force' => in_array('--force', $argv, true),
    'include_already_controlled' => in_array('--include-controlled', $argv, true),
    'batch_size' => 200,
    'limit' => 0,
    'offset' => 0,
    'user_id' => 0,
];

foreach ($argv as $arg) {
    if (preg_match('/^--batch-size=(\d+)$/', $arg, $m)) {
        $options['batch_size'] = (int) $m[1];
    }
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $options['limit'] = (int) $m[1];
    }
    if (preg_match('/^--offset=(\d+)$/', $arg, $m)) {
        $options['offset'] = (int) $m[1];
    }
}

if (in_array('--audit', $argv, true)) {
    $failed = ce_li_migration_audit_drift($options['limit']);
    if ($failed === []) {
        fwrite(STDOUT, "Audit OK: no drift on migrated risks.\n");
        exit(0);
    }
    fwrite(STDERR, 'Drift on risk ids: ' . implode(', ', $failed) . "\n");
    exit(1);
}

echo "=== L/I → CE migration (Option A: pseudo control) ===\n";
if ($options['dry_run']) {
    echo "Mode: DRY RUN\n";
}
if ($options['validate_only']) {
    echo "Mode: VALIDATE ONLY (no writes)\n";
}

$result = ce_li_migration_run($options);
$stats = $result['stats'] ?? [];

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

if (empty($result['ok'])) {
    exit(1);
}

exit(0);
