#!/usr/bin/env php
<?php

/**
 * Generate migration 113 final report from audit + regression outputs.
 *
 * Usage: php scripts/generate_migration_113_report.php
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';
require_once $root . '/includes/rbac_middleware.php';

$prePath = $root . '/scripts/output/pre_migration_rbac_audit.json';
$postPath = $root . '/scripts/output/rbac_capability_audit.json';
$outPath = $root . '/scripts/output/rbac_migration_113_report.json';

$pre = is_file($prePath) ? json_decode((string) file_get_contents($prePath), true) : [];
$post = is_file($postPath) ? json_decode((string) file_get_contents($postPath), true) : [];

$preOwner = $pre['roles']['RISK_OWNER'] ?? [];
$postOwner = $post['roles']['RISK_OWNER'] ?? [];

$db = db_open();
$demoUid = (int) $db->query("SELECT value FROM user WHERE username = 'demo1' LIMIT 1")->fetchColumn();
$foreign = null;
if ($demoUid > 0) {
    $stmt = $db->prepare(
        'SELECT id, owner, team_id, center_id, submitted_by FROM risks
         WHERE owner != :uid AND owner > 0 ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([':uid' => $demoUid]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $foreign = [
            'type' => 'risk',
            'id' => (int) $row['id'],
            'owner' => (int) $row['owner'],
            'team_id' => (int) ($row['team_id'] ?? 0),
            'center_id' => (int) ($row['center_id'] ?? 0),
            'submitted_by' => (int) ($row['submitted_by'] ?? 0),
        ];
    }
}
$own = [
    'type' => 'risk',
    'id' => 999999,
    'owner' => $demoUid,
    'team_id' => 0,
    'center_id' => 0,
    'submitted_by' => $demoUid,
];
db_close($db);

$riskOwnerCritical = ($postOwner['status'] ?? '') === 'CRITICAL' ? count($postOwner['issues'] ?? []) : 0;
$globalCritical = (int) ($post['summary']['critical'] ?? 0);
$auditPass = ($postOwner['status'] ?? '') === 'PASS';
$regressionPass = $demoUid > 0
    && !rbac_can($demoUid, 'view_all_risks')
    && RBACMiddleware::check($demoUid, 'risk.edit', $own)
    && ($foreign === null || !RBACMiddleware::check($demoUid, 'risk.edit', $foreign));

$report = [
    'migration' => '113_risk_owner_permission_hardening',
    'executed_at' => date('c'),
    'status' => ($auditPass && $regressionPass) ? 'PASS' : 'FAIL',
    'before' => [
        'risk_owner_permissions' => count($preOwner['actual_permissions'] ?? []),
        'critical_findings' => (int) ($pre['summary']['critical'] ?? 0),
        'risk_owner_status' => $preOwner['status'] ?? 'UNKNOWN',
        'risk_owner_issues' => $preOwner['issues'] ?? [],
    ],
    'after' => [
        'risk_owner_permissions' => count($postOwner['actual_permissions'] ?? []),
        'critical_findings' => $riskOwnerCritical,
        'global_critical_findings' => $globalCritical,
        'risk_owner_status' => $postOwner['status'] ?? 'UNKNOWN',
        'risk_owner_permissions' => $postOwner['actual_permissions'] ?? [],
    ],
    'demo1' => [
        'user_id' => $demoUid,
        'role' => 'RISK_OWNER',
        'view_all_risks' => $demoUid > 0 ? rbac_can($demoUid, 'view_all_risks') : null,
        'own_risk_edit' => $demoUid > 0 ? RBACMiddleware::check($demoUid, 'risk.edit', $own) : null,
        'foreign_risk_edit' => ($demoUid > 0 && $foreign !== null)
            ? RBACMiddleware::check($demoUid, 'risk.edit', $foreign)
            : null,
        'foreign_risk_view' => ($demoUid > 0 && $foreign !== null)
            ? RBACMiddleware::check($demoUid, 'risk.view', $foreign)
            : null,
    ],
    'rollback' => [
        'backup' => 'scripts/output/rbac_backup_before_113.sql',
        'note' => 'Restore role_permissions and role_scopes from backup if rollback required',
    ],
    'checks' => [
        'capability_audit' => $auditPass ? 'PASS' : 'FAIL',
        'demo1_regression' => $regressionPass ? 'PASS' : 'FAIL',
    ],
];

$outDir = dirname($outPath);
if (!is_dir($outDir)) {
    mkdir($outDir, 0755, true);
}
file_put_contents($outPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo "Report: {$outPath}\n";
echo "Status: {$report['status']}\n";
exit($report['status'] === 'PASS' ? 0 : 1);
