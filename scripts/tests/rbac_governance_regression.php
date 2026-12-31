#!/usr/bin/env php
<?php

/**
 * RBAC governance regression tests — Phase 12.
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/../..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';
require_once $root . '/includes/rbac_middleware.php';
require_once $root . '/includes/rbac_sod_governance.php';
require_once $root . '/includes/rbac_continuous_governance.php';

$jsonOut = in_array('--json', $argv ?? [], true);
$tests = [];
$failed = 0;

$pass = static function (string $name, bool $ok, string $detail = '') use (&$tests, &$failed): void {
    $tests[] = ['name' => $name, 'status' => $ok ? 'PASS' : 'FAIL', 'detail' => $detail];
    if (!$ok) {
        $failed++;
    }
};

$db = db_open();

// Test 1 — RISK_OWNER demo1
$ownerUid = (int) $db->query("SELECT value FROM user WHERE username='demo1' LIMIT 1")->fetchColumn();
$own = ['type' => 'risk', 'id' => 1, 'owner' => $ownerUid, 'team_id' => 0, 'center_id' => 0, 'submitted_by' => $ownerUid];
$for = ['type' => 'risk', 'id' => 2, 'owner' => $ownerUid + 1, 'team_id' => 0, 'center_id' => 0, 'submitted_by' => 0];
if ($ownerUid > 0) {
    $pass('RISK_OWNER view own', RBACMiddleware::check($ownerUid, 'risk.view', $own));
    $pass('RISK_OWNER edit own', RBACMiddleware::check($ownerUid, 'risk.edit', $own));
    $pass('RISK_OWNER global view DENY', !rbac_can($ownerUid, 'view_all_risks'));
    $pass('RISK_OWNER foreign DENY', !RBACMiddleware::check($ownerUid, 'risk.view', $for));
}

// Test 2 — AUDITOR
$audUid = (int) $db->query(
    "SELECT rs.user_id FROM role_scopes rs JOIN roles r ON r.id=rs.role_id
     WHERE UPPER(r.slug)='AUDITOR' LIMIT 1"
)->fetchColumn();
if ($audUid > 0) {
    $pass('AUDITOR view GLOBAL', rbac_can($audUid, 'view_all_risks'));
    $pass('AUDITOR edit DENY', !rbac_can($audUid, 'modify_risks'));
}

// Test 3 — REVIEWER template
$pass('REVIEWER comment (template)', (bool) $db->query(
    "SELECT 1 FROM roles r JOIN role_permissions rp ON rp.role_id=r.id
     JOIN permissions p ON p.id=rp.permission_id
     WHERE UPPER(r.slug)='RISK_REVIEWER_L1' AND p.`key`='comment_risk_management' LIMIT 1"
)->fetchColumn());
$pass('REVIEWER edit DENY (template)', !(bool) $db->query(
    "SELECT 1 FROM roles r JOIN role_permissions rp ON rp.role_id=r.id
     JOIN permissions p ON p.id=rp.permission_id
     WHERE UPPER(r.slug)='RISK_REVIEWER_L1' AND p.`key`='modify_risks' LIMIT 1"
)->fetchColumn());

// Test 4 — SoD simulation
$sodHits = rbac_sod_governance_simulate_roles(['RISK_OWNER', 'RISK_APPROVER_L2']);
$pass('SoD RISK_OWNER+RISK_APPROVER_L2 detected', $sodHits !== []);

// Test 5 — Continuous audit engine
$audit = rbac_governance_run_continuous_audit($db);
$pass('Continuous audit runs', isset($audit['checks']['permission_escalation']));
$pass('Continuous audit critical=0', (int) ($audit['critical'] ?? 1) === 0, 'critical=' . ($audit['critical'] ?? '?'));

db_close($db);

$report = ['tests' => $tests, 'summary' => ['status' => $failed === 0 ? 'PASS' : 'FAIL', 'failed' => $failed]];

if ($jsonOut) {
    echo json_encode($report, JSON_PRETTY_PRINT) . "\n";
} else {
    echo "RBAC Governance Regression\n";
    echo str_repeat('=', 60) . "\n";
    foreach ($tests as $t) {
        echo ($t['status'] === 'PASS' ? '✔' : '❌') . " {$t['name']}: {$t['status']}";
        if ($t['detail'] !== '') {
            echo " ({$t['detail']})";
        }
        echo "\n";
    }
    echo "\nResult: {$report['summary']['status']}\n";
}

exit($failed > 0 ? 1 : 0);
