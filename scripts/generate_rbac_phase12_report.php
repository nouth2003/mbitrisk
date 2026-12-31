#!/usr/bin/env php
<?php

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_continuous_governance.php';
require_once $root . '/includes/rbac_exceptions.php';

$db = db_open();
if (!rbac_governance_table_exists($db, 'rbac_audit_runs')) {
    $sql = file_get_contents($root . '/database/migrations/115_rbac_continuous_governance.sql');
    foreach (array_filter(array_map('trim', explode(';', (string) $sql))) as $stmt) {
        if ($stmt === '' || str_starts_with($stmt, '--')) {
            continue;
        }
        if (stripos($stmt, 'SELECT ') === 0) {
            continue;
        }
        try {
            $db->exec($stmt);
        } catch (Throwable $e) {
        }
    }
}
db_close($db);

exec('php ' . escapeshellarg($root . '/scripts/rbac_continuous_audit.php') . ' --store-history 2>&1', $auditOut, $auditExit);
exec('php ' . escapeshellarg($root . '/scripts/tests/rbac_governance_regression.php') . ' --json 2>&1', $regOut, $regExit);
$reg = json_decode(implode("\n", $regOut), true) ?? [];

$auditFile = $root . '/scripts/output/rbac_continuous_audit.json';
$cached = is_file($auditFile) ? json_decode((string) file_get_contents($auditFile), true) : [];
$sodCount = count($cached['sod_violations'] ?? []);
$critical = (int) ($cached['critical'] ?? 0);

$db = db_open();
$exceptionsEnabled = rbac_governance_table_exists($db, 'rbac_exceptions');
$reviewEnabled = rbac_governance_table_exists($db, 'rbac_access_reviews');
db_close($db);

$status = ($auditExit === 0 && $regExit === 0) ? 'PASS' : 'FAIL';

$report = [
    'phase' => '12',
    'status' => $status,
    'generated_at' => date('c'),
    'continuous_audit' => ['enabled' => true, 'last_status' => $auditExit === 0 ? 'PASS' : 'FAIL'],
    'access_review' => ['enabled' => $reviewEnabled],
    'sod' => ['enabled' => true, 'violations' => $sodCount],
    'exceptions' => ['enabled' => $exceptionsEnabled],
    'regression' => $reg['summary']['status'] ?? 'UNKNOWN',
    'security' => ['critical' => $critical],
];

$path = $root . '/scripts/output/rbac_phase12_report.json';
file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo "Phase 12 Report: {$path}\n";
echo "Status: {$status}\n";
exit($status === 'PASS' ? 0 : 1);
