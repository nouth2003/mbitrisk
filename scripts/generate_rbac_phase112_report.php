#!/usr/bin/env php
<?php

/**
 * Generate Phase 11.2 final report.
 *
 * Usage: php scripts/generate_rbac_phase112_report.php
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once __DIR__ . '/rbac_template_lib.php';

$auditPath = $root . '/scripts/output/rbac_capability_audit.json';
$templatePath = $root . '/scripts/output/rbac_template_before_114.json';
$outPath = $root . '/scripts/output/rbac_phase112_report.json';

$audit = is_file($auditPath) ? json_decode((string) file_get_contents($auditPath), true) : [];
$template = is_file($templatePath) ? json_decode((string) file_get_contents($templatePath), true) : [];

$db = db_open();
$templateAfter = rbac_template_build_diff_report($db);
db_close($db);

$critical = (int) ($audit['summary']['critical'] ?? 0);
$templateDrift = (int) ($templateAfter['summary']['needs_normalization'] ?? 0);

$personaExit = 0;
$personaOutput = [];
exec('php ' . escapeshellarg($root . '/scripts/tests/rbac_persona_matrix.php') . ' --json 2>&1', $personaOutput, $personaExit);
$persona = json_decode(implode("\n", $personaOutput), true) ?? ['summary' => ['status' => 'UNKNOWN']];

$status = ($critical === 0 && $templateDrift === 0 && ($persona['summary']['status'] ?? '') === 'PASS')
    ? 'PASS'
    : 'FAIL';

$report = [
    'phase' => '11.2',
    'status' => $status,
    'generated_at' => date('c'),
    'template_normalization' => [
        'roles_updated' => count(rbac_template_config()['normalization_targets']),
        'before_needs_normalization' => (int) ($template['summary']['needs_normalization'] ?? 0),
        'after_needs_normalization' => $templateDrift,
        'warnings_remaining' => $templateDrift,
    ],
    'security' => [
        'critical' => $critical,
    ],
    'regression' => [
        'persona_tests' => $persona['summary']['status'] ?? 'UNKNOWN',
    ],
    'audit_summary' => $audit['summary'] ?? [],
    'template_after_summary' => $templateAfter['summary'] ?? [],
];

$outDir = dirname($outPath);
if (!is_dir($outDir)) {
    mkdir($outDir, 0755, true);
}
file_put_contents($outPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo "Phase 11.2 Report: {$outPath}\n";
echo "Status: {$status}\n";
exit($status === 'PASS' ? 0 : 1);
