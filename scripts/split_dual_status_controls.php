<?php

declare(strict_types=1);

/**
 * Phase 5.1 — Split dual-status controls into [CUR] original + [TGT] clone.
 *
 * Usage: php scripts/split_dual_status_controls.php [--dry-run]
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

echo "=== Phase 5.1: Split dual-status controls ===\n";
$result = ce_phase5_split_dual_status_controls($options);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

if (!empty($result['stats']['rows'])) {
    echo "\n--- old_id | new_id | affected_risks ---\n";
    foreach ($result['stats']['rows'] as $row) {
        echo sprintf(
            "%d | %s | %d\n",
            (int) $row['old_id'],
            $row['new_id'] !== null ? (string) $row['new_id'] : '(dry)',
            (int) $row['affected_risks']
        );
    }
}

exit(!empty($result['ok']) ? 0 : 1);
