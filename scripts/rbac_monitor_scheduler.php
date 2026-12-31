#!/usr/bin/env php
<?php

/**
 * RBAC monitor scheduler — run continuous audit and persist history.
 *
 * Cron example (daily 06:00):
 *   0 6 * * * cd /var/www/simplerisk && php scripts/rbac_monitor_scheduler.php
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    exit(1);
}

chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_continuous_governance.php';

$db = db_open();

if (!rbac_governance_table_exists($db, 'rbac_audit_runs')) {
    $sqlPath = $root . '/database/migrations/115_rbac_continuous_governance.sql';
    if (is_file($sqlPath)) {
        $sql = file_get_contents($sqlPath);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            if ($stmt === '' || str_starts_with($stmt, '--')) {
                continue;
            }
            if (stripos($stmt, 'SELECT ') === 0) {
                continue;
            }
            try {
                $db->exec($stmt);
            } catch (Throwable $e) {
                // idempotent create
            }
        }
    }
}

$report = rbac_governance_run_continuous_audit($db);
$outputPath = $root . '/scripts/output/rbac_continuous_audit.json';
$outDir = dirname($outputPath);
if (!is_dir($outDir)) {
    mkdir($outDir, 0755, true);
}
file_put_contents($outputPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

$runId = rbac_governance_store_audit_run($db, $report, $outputPath, 'scheduler');

db_close($db);

echo 'RBAC monitor run #' . $runId . ' — ' . ($report['status'] ?? 'UNKNOWN') . "\n";
echo 'Critical: ' . ($report['critical'] ?? 0) . ' Warnings: ' . ($report['warnings'] ?? 0) . "\n";

exit(($report['status'] ?? 'FAIL') === 'PASS' ? 0 : 1);
