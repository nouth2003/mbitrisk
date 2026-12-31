<?php

declare(strict_types=1);

/**
 * Apply docs/migrations/043_reports_precomputed_risk_scores.sql idempotently.
 *
 * Usage: php scripts/apply_migration_043_reports_precomputed.php
 *
 * Docs: docs/risk-management/REPORTS_PERFORMANCE_PRECOMPUTED_SCORES.md
 */

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/upgrade.php';

$db = db_open();

$cols = [
    'risk_score_current' => 'DOUBLE NULL DEFAULT NULL',
    'risk_score_residual' => 'DOUBLE NULL DEFAULT NULL',
    'risk_score_target' => 'DOUBLE NULL DEFAULT NULL',
    'ce_total_l' => 'DOUBLE NULL DEFAULT NULL',
    'ce_total_i' => 'DOUBLE NULL DEFAULT NULL',
    'last_calculated_at' => 'DATETIME NULL DEFAULT NULL',
];

foreach ($cols as $col => $def) {
    if (!field_exists_in_table($col, 'risks')) {
        $db->exec("ALTER TABLE risks ADD COLUMN `{$col}` {$def}");
        echo "Added risks.{$col}\n";
    } else {
        echo "Skip risks.{$col} (exists)\n";
    }
}

if (field_exists_in_table('current_risk_cached', 'risks')) {
    $db->exec("
        UPDATE risks SET
            risk_score_current = COALESCE(risk_score_current, current_risk_cached),
            risk_score_residual = COALESCE(risk_score_residual, current_risk_cached),
            risk_score_target = COALESCE(risk_score_target, target_risk_cached),
            last_calculated_at = COALESCE(last_calculated_at, score_last_calculated_at)
        WHERE current_risk_cached IS NOT NULL
           OR target_risk_cached IS NOT NULL
           OR score_last_calculated_at IS NOT NULL
    ");
    echo "Backfilled from Phase-1 cache columns\n";
}

$db->exec("
    CREATE TABLE IF NOT EXISTS risk_report_cache (
        cache_key VARCHAR(50) NOT NULL,
        data_json MEDIUMTEXT NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (cache_key),
        KEY idx_risk_report_cache_updated_at (updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");
echo "Ensured risk_report_cache\n";

$indexes = [
    'idx_risk_score_current' => 'risk_score_current',
    'idx_risk_status' => 'status',
    'idx_risk_category' => 'category',
    'idx_risk_last_calculated_at' => 'last_calculated_at',
];
foreach ($indexes as $name => $col) {
    $stmt = $db->prepare("SHOW INDEX FROM risks WHERE Key_name = :n");
    $stmt->execute([':n' => $name]);
    if (!$stmt->fetch()) {
        try {
            $db->exec("CREATE INDEX `{$name}` ON risks (`{$col}`)");
            echo "Created index {$name}\n";
        } catch (Throwable $e) {
            echo "WARN index {$name}: " . $e->getMessage() . "\n";
        }
    } else {
        echo "Skip index {$name}\n";
    }
}

db_close($db);
echo "Done.\n";
