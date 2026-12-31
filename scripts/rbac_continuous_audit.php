#!/usr/bin/env php
<?php

/**
 * RBAC Continuous Audit Engine — scheduled health checks.
 *
 * Usage:
 *   php scripts/rbac_continuous_audit.php
 *   php scripts/rbac_continuous_audit.php --json-only
 *   php scripts/rbac_continuous_audit.php --store-history
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(1);
}

chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_continuous_governance.php';

$argv = $argv ?? [];
$jsonOnly = in_array('--json-only', $argv, true);
$storeHistory = in_array('--store-history', $argv, true);
$outputPath = $root . '/scripts/output/rbac_continuous_audit.json';

$db = db_open();
$report = rbac_governance_run_continuous_audit($db);

$outDir = dirname($outputPath);
if (!is_dir($outDir)) {
    mkdir($outDir, 0755, true);
}
file_put_contents($outputPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

if ($storeHistory) {
    rbac_governance_store_audit_run($db, $report, $outputPath, php_sapi_name() === 'cli' ? 'cli' : 'web');
}

db_close($db);

if ($jsonOnly) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(($report['status'] ?? 'FAIL') === 'PASS' ? 0 : 1);
}

echo "RBAC Continuous Audit\n";
echo str_repeat('=', 60) . "\n";
echo 'Timestamp: ' . ($report['timestamp'] ?? '') . "\n";
echo 'Status:    ' . ($report['status'] ?? '') . "\n";
echo 'Critical:  ' . ($report['critical'] ?? 0) . "\n";
echo 'Warnings:  ' . ($report['warnings'] ?? 0) . "\n";
echo 'Report:    ' . $outputPath . "\n\n";

echo "Checks:\n";
foreach ($report['checks'] ?? [] as $name => $status) {
    echo "  {$name}: {$status}\n";
}

if (!empty($report['findings']['critical'])) {
    echo "\nCritical findings:\n";
    foreach (array_slice($report['findings']['critical'], 0, 10) as $f) {
        echo '  - ' . ($f['message'] ?? json_encode($f)) . "\n";
    }
}

exit(($report['status'] ?? 'FAIL') === 'PASS' ? 0 : 1);
