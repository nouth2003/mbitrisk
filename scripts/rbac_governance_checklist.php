#!/usr/bin/env php
<?php

/**
 * Enterprise RBAC governance checklist — validates freeze, audit, workflow, backup.
 *
 * Usage:
 *   php scripts/rbac_governance_checklist.php
 *   php scripts/rbac_governance_checklist.php --md > ../RBAC_GOVERNANCE_CHECKLIST.md
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_governance.php';
require_once $root . '/includes/rbac_unified.php';
require_once $root . '/includes/permissions.php';

$writeMd = in_array('--md', $argv ?? [], true);
$checks = [];
$failures = [];

$add = static function (string $step, string $item, bool $ok, string $detail = '') use (&$checks, &$failures): void {
    $checks[] = ['step' => $step, 'item' => $item, 'ok' => $ok, 'detail' => $detail];
    if (!$ok) {
        $failures[] = "[{$step}] {$item}" . ($detail !== '' ? " — {$detail}" : '');
    }
};

// STEP 1 — Freeze
$add('1', 'RBAC_MODEL_FROZEN enabled', RBAC_MODEL_FROZEN, 'env RBAC_MODEL_FROZEN=true');
$add('1', 'RBAC_STRICT_MODE / unified enabled', defined('RBAC_UNIFIED_ENABLED') && RBAC_UNIFIED_ENABLED);

// STEP 2 — Audit retention
$add('2', 'RBAC_AUDIT_LOG enabled', defined('RBAC_AUDIT_LOG') && RBAC_AUDIT_LOG);
$add('2', 'Retention >= 90 days', RBAC_AUDIT_RETENTION_DAYS >= 90, (string) RBAC_AUDIT_RETENTION_DAYS . ' days');

$db = db_open();
$add('2', 'permission_log table exists', (bool) $db->query("SHOW TABLES LIKE 'permission_log'")->fetchColumn());
$add('2', 'Append-only triggers installed', rbac_governance_audit_protection_installed($db));
db_close($db);

// STEP 3 — Documentation (files on disk)
$docFiles = [
    $root . '/docs/RBAC_GOVERNANCE.md',
    $root . '/../RBAC_GOVERNANCE.md',
];
$docOk = false;
foreach ($docFiles as $path) {
    if (is_file($path)) {
        $docOk = true;
        break;
    }
}
$add('3', 'RBAC governance documentation present', $docOk);

// STEP 4 — Access review script
$add('4', 'Quarterly access review script', is_file($root . '/scripts/rbac_quarterly_access_review.php'));

// STEP 5 — Backup policy
$backupDir = $root . '/rbac_backup';
$latest = null;
if (is_dir($backupDir)) {
    $dirs = glob($backupDir . '/rbac_export_*', GLOB_ONLYDIR) ?: [];
    rsort($dirs);
    $latest = $dirs[0] ?? null;
}
$backupAgeOk = false;
if ($latest !== null) {
    $age = time() - filemtime($latest);
    $backupAgeOk = $age < 8 * 86400; // within 7 days + slack
    $add('5', 'Recent RBAC export (< 8 days)', $backupAgeOk, basename($latest));
} else {
    $add('5', 'Recent RBAC export (< 8 days)', false, 'run rbac_weekly_export.sh');
}

$add('5', 'Weekly export script present', is_file($root . '/scripts/cron/rbac_weekly_export.sh'));

// Workflow + SoD + human approvers
$humanL1 = 0;
$humanL2 = 0;
$db = db_open();
$rows = $db->query(
    "SELECT u.value, u.username, u.lockout, u.enabled
     FROM user u WHERE u.username IN ('nguyen.thi.huong','tran.van.duc')"
)->fetchAll(PDO::FETCH_ASSOC);
db_close($db);
foreach ($rows as $r) {
    if ($r['username'] === 'nguyen.thi.huong' && (int) $r['enabled'] === 1 && (int) $r['lockout'] === 0) {
        $humanL1 = (int) $r['value'];
    }
    if ($r['username'] === 'tran.van.duc' && (int) $r['enabled'] === 1 && (int) $r['lockout'] === 0) {
        $humanL2 = (int) $r['value'];
    }
}
$add('Workflow', 'Human L1 approver (106)', $humanL1 > 0, "uid={$humanL1}");
$add('Workflow', 'Human L2 approver (107)', $humanL2 > 0, "uid={$humanL2}");

$sodExit = 0;
exec('php ' . escapeshellarg($root . '/scripts/rbac_sod_check.php') . ' 2>/dev/null', $_, $sodExit);
$add('Workflow', 'SoD check pass', $sodExit === 0);

$hardenExit = 0;
exec('php ' . escapeshellarg($root . '/scripts/rbac_final_hardening.php') . ' 2>/dev/null', $out, $hardenExit);
$add('Workflow', 'Final hardening READY', $hardenExit === 0);

$svcScopes = 0;
$db = db_open();
$svcScopes = (int) $db->query(
    "SELECT COUNT(*) FROM role_scopes rs
     JOIN user u ON u.value = rs.user_id
     WHERE u.username LIKE 'svc.%'"
)->fetchColumn();
db_close($db);
$add('Workflow', 'Service accounts detached from workflow', $svcScopes === 0, "scopes={$svcScopes}");

$status = $failures === [] ? 'AUDIT_READY' : 'NOT_READY';

if ($writeMd) {
    $md = "# RBAC Governance Checklist\n\n";
    $md .= '**Generated:** ' . date('c') . "\n\n";
    $md .= '**Status:** **' . $status . "**\n\n";
    $md .= "| Step | Check | Result | Detail |\n|------|-------|--------|--------|\n";
    foreach ($checks as $c) {
        $md .= sprintf(
            "| %s | %s | %s | %s |\n",
            $c['step'],
            $c['item'],
            $c['ok'] ? 'PASS' : 'FAIL',
            $c['detail']
        );
    }
    if ($failures !== []) {
        $md .= "\n## Failures\n\n";
        foreach ($failures as $f) {
            $md .= "- {$f}\n";
        }
    }
    echo $md;
    exit($failures === [] ? 0 : 1);
}

echo "RBAC Governance: {$status}\n\n";
foreach ($checks as $c) {
    echo sprintf(
        "  [%s] %s %s %s\n",
        $c['ok'] ? 'PASS' : 'FAIL',
        $c['step'],
        $c['item'],
        $c['detail'] !== '' ? "({$c['detail']})" : ''
    );
}
exit($failures === [] ? 0 : 1);
