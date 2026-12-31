<?php

declare(strict_types=1);

/**
 * Phase 3 — Apply [CUR]/[TGT] prefixes to framework_controls linked via risk_control_effectiveness.
 *
 * Usage: php scripts/standardize_control_prefixes.php [--dry-run]
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__));
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_target_li_migration.php');

$dry = in_array('--dry-run', $argv, true);
if ($dry) {
    echo "DRY-RUN: prefix updates are not written.\n";
    exit(0);
}

$stats = ce_target_li_standardize_all_prefixes();
echo json_encode($stats, JSON_PRETTY_PRINT) . "\n";
exit(0);
