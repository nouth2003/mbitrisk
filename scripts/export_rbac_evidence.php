#!/usr/bin/env php
<?php

/**
 * Export RBAC audit evidence (ISO 27001 / SOC2).
 *
 * Usage:
 *   php scripts/export_rbac_evidence.php
 *   php scripts/export_rbac_evidence.php --format=json
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_continuous_governance.php';
require_once $root . '/includes/rbac_exceptions.php';
require_once $root . '/includes/rbac_sod_governance.php';
require_once $root . '/scripts/rbac_template_lib.php';

$format = 'json';
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--format=')) {
        $format = substr($arg, 9);
    }
}

$db = db_open();

$rolePerms = rbac_template_load_role_permissions($db);
$templateDiff = rbac_template_build_diff_report($db);
$continuous = rbac_governance_run_continuous_audit($db);

$userAssignments = $db->query(
    'SELECT u.value AS user_id, u.username, UPPER(r.slug) AS role_slug,
            rs.scope_type, rs.center_id, rs.team_id
     FROM role_scopes rs
     INNER JOIN user u ON u.value = rs.user_id
     INNER JOIN roles r ON r.id = rs.role_id
     WHERE u.enabled = 1
     ORDER BY u.username, role_slug'
)->fetchAll(PDO::FETCH_ASSOC);

$policy = require $root . '/scripts/rbac_policy.php';
$capabilityMatrix = $policy['policies'] ?? [];

$exceptions = rbac_exception_list_active($db);
$reviews = [];
if (rbac_governance_table_exists($db, 'rbac_access_reviews')) {
    $reviews = $db->query('SELECT * FROM rbac_access_reviews ORDER BY id DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

$auditRuns = [];
if (rbac_governance_table_exists($db, 'rbac_audit_runs')) {
    $auditRuns = $db->query('SELECT * FROM rbac_audit_runs ORDER BY run_time DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

db_close($db);

$evidence = [
    'generated_at' => date('c'),
    'platform' => 'mBrisk SimpleRisk fork',
    'sections' => [
        'role_matrix' => $rolePerms,
        'capability_matrix' => $capabilityMatrix,
        'user_role_assignments' => $userAssignments,
        'scope_assignments' => $userAssignments,
        'continuous_audit' => $continuous,
        'template_diff' => $templateDiff,
        'sod_results' => $continuous['sod_violations'] ?? [],
        'exceptions' => $exceptions,
        'access_reviews' => $reviews,
        'audit_run_history' => $auditRuns,
    ],
];

$outDir = $root . '/scripts/output';
if (!is_dir($outDir)) {
    mkdir($outDir, 0755, true);
}

$jsonPath = $outDir . '/RBAC_Evidence_Report.json';
file_put_contents($jsonPath, json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

if (php_sapi_name() !== 'cli' || isset($_GET['format'])) {
    header('Content-Type: application/json; charset=UTF-8');
    if (($format ?? '') === 'download') {
        header('Content-Disposition: attachment; filename="RBAC_Evidence_Report.json"');
    }
    readfile($jsonPath);
    exit;
}

echo "Evidence exported: {$jsonPath}\n";
echo 'Status: ' . ($continuous['status'] ?? 'UNKNOWN') . "\n";
