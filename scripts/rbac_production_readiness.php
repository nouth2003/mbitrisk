#!/usr/bin/env php
<?php

/**
 * Production RBAC readiness verification.
 *
 * Usage:
 *   php scripts/rbac_production_readiness.php
 *   php scripts/rbac_production_readiness.php --apply   # rename service accounts + lockout
 *   php scripts/rbac_production_readiness.php --md > ../RBAC_PRODUCTION_READINESS.md
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/api_rbac.php';
require_once $root . '/includes/rbac_unified.php';

$apply = in_array('--apply', $argv ?? [], true);
$writeMd = in_array('--md', $argv ?? [], true);

$failures = [];
$warnings = [];
$results = [];

/** Non-production username patterns → service account mapping. */
const SERVICE_ACCOUNT_RENAMES = [
    102 => [
        'old_username' => 'demo1',
        'new_username' => 'svc.risk_reviewer_l1',
        'new_name' => 'Svc L1 Risk Reviewer (no login)',
        'lockout' => 1,
    ],
    105 => [
        'old_username' => 'import',
        'new_username' => 'svc.risk_approver_l2',
        'new_name' => 'Svc L2 Risk Approver (no login)',
        'lockout' => 1,
    ],
];

const NON_HUMAN_PATTERNS = ['/^demo/i', '/^import$/i', '/^test/i', '/^workflow_/i'];

const REQUIRED_WORKFLOW_PERMS = ['submit_risks', 'approve_level1', 'approve_level2', 'system_admin', 'riskmanagement'];

/** Catalog keys required for production workflow (excludes synthetic `access` in rbac_unified). */
const CRITICAL_PERMS = [
    'submit_risks', 'approve_level1', 'approve_level2', 'system_admin',
    'riskmanagement', 'modify_risks', 'view_all_risks',
    'governance', 'compliance', 'admin.users',
];

// --- STEP 1 & 2: Non-human accounts + naming ---
$db = db_open();
$users = $db->query(
    'SELECT value, username, name, enabled, lockout, admin FROM user WHERE enabled = 1 ORDER BY value'
)->fetchAll(PDO::FETCH_ASSOC);

$nonHuman = [];
$replacements = [];
foreach ($users as $u) {
    $uname = (string) $u['username'];
    foreach (NON_HUMAN_PATTERNS as $pat) {
        if (preg_match($pat, $uname)) {
            $nonHuman[] = $u;
            break;
        }
    }
}

foreach (SERVICE_ACCOUNT_RENAMES as $uid => $spec) {
    $replacements[] = array_merge(['user_id' => $uid], $spec);
    if ($apply) {
        $stmt = $db->prepare(
            'UPDATE user SET username = :username, name = :name, lockout = :lockout WHERE value = :id'
        );
        $stmt->execute([
            ':username' => $spec['new_username'],
            ':name' => $spec['new_name'],
            ':lockout' => $spec['lockout'],
            ':id' => $uid,
        ]);
    }
}

$roles = $db->query('SELECT slug, name FROM roles WHERE slug IN (\'risk_reviewer_l1\', \'risk_approver_l2\')')->fetchAll(PDO::FETCH_ASSOC);
$namingOk = count($roles) === 2;
if (!$namingOk) {
    $failures[] = 'Missing risk_reviewer_l1 or risk_approver_l2 role';
}

foreach ($users as $u) {
    if (preg_match('/^(demo|test|import|workflow_)/i', (string) $u['username'])) {
        if (!isset(SERVICE_ACCOUNT_RENAMES[(int) $u['value']])) {
            $warnings[] = 'Non-human username still present: ' . $u['username'] . ' (user_id=' . $u['value'] . ')';
        }
    }
}

db_close($db);

$results['step1_non_human'] = ['found' => count($nonHuman), 'replacements' => $replacements];
$results['step2_roles'] = $roles;

// --- STEP 3: Audit logging ---
$auditLogEnabled = defined('RBAC_AUDIT_LOG') && RBAC_AUDIT_LOG;
$results['step3_audit_env'] = [
    'RBAC_AUDIT_LOG' => $auditLogEnabled,
    'RBAC_DEBUG' => defined('RBAC_DEBUG') && RBAC_DEBUG,
];

if (!$auditLogEnabled) {
    $warnings[] = 'RBAC_AUDIT_LOG is false in this PHP process — set in .env and restart mbrisk-web';
}

$testUid = 101;
$testRiskId = 999002;
$GLOBALS['__rbac_unified_perm_cache'] = [];
if (function_exists('rbac_access_audit_log')) {
    rbac_access_audit_log($testUid, 'approve_level1', $testRiskId, false, 'production_probe_deny');
    rbac_access_audit_log(9, 'system_admin', null, true, 'production_probe_allow_elevated');
}
$results['step3_probe'] = $auditLogEnabled
    ? 'rbac_access_audit_log active — grep docker logs for [RBAC_ACCESS]'
    : 'disabled until RBAC_AUDIT_LOG=true in container env';

// --- STEP 4: Deny visibility ---
$denyTests = [];
$GLOBALS['__rbac_unified_perm_cache'] = [];

// User 105 after rename should only have approve_level2 — deny system_admin
$uid105 = 105;
$denyTests[] = [
    'user_id' => $uid105,
    'permission' => 'system_admin',
    'expected' => false,
    'got' => rbac_can($uid105, 'system_admin'),
];

$uid101 = 101;
$denyTests[] = [
    'user_id' => $uid101,
    'permission' => 'approve_level2',
    'expected' => false,
    'got' => rbac_can($uid101, 'approve_level2'),
];

foreach ($denyTests as $t) {
    if ($t['got'] !== $t['expected']) {
        $failures[] = sprintf(
            'Deny test failed: user %d permission %s expected %s got %s',
            $t['user_id'],
            $t['permission'],
            $t['expected'] ? 'allow' : 'deny',
            $t['got'] ? 'allow' : 'deny'
        );
    }
}

// api_rbac deny simulation (no session — uid 0)
$_SESSION = [];
$apiDenied = !api_rbac_can('system_admin');
$denyTests[] = ['context' => 'api_unauthenticated', 'permission' => 'system_admin', 'expected' => false, 'got' => $apiDenied];
if ($apiDenied !== true) {
    $failures[] = 'Unauthenticated api_rbac_can should be false';
}

$results['step4_deny'] = $denyTests;

// --- STEP 5: Drift (subprocess) ---
$driftJson = shell_exec('php ' . escapeshellarg($root . '/scripts/rbac_permission_drift.php') . ' --json 2>/dev/null');
$drift = is_string($driftJson) && $driftJson !== '' ? json_decode($driftJson, true) : null;
$results['step5_drift'] = is_array($drift) ? $drift : ['error' => 'drift script failed'];
if (is_array($drift) && ($drift['critical_missing_count'] ?? 0) > 0) {
    $failures[] = 'Critical permissions missing in DB: ' . implode(', ', $drift['critical_missing']);
}
if (is_array($drift) && ($drift['unmapped_mutating_apis'] ?? 0) > 0) {
    $failures[] = 'Unmapped mutating APIs: ' . $drift['unmapped_mutating_apis'];
}

// --- STEP 6: Export hint ---
$exportDir = realpath($root . '/../rbac_backup');
$results['step6_backup'] = $exportDir !== false ? $exportDir : '../rbac_backup';

// Run other validators
$sodExit = 0;
$accessExit = 0;
if ($writeMd) {
    exec('php ' . escapeshellarg($root . '/scripts/rbac_sod_check.php') . ' >/dev/null 2>&1', $_, $sodExit);
    exec('php ' . escapeshellarg($root . '/scripts/rbac_access_test.php') . ' >/dev/null 2>&1', $_, $accessExit);
} else {
    passthru('php ' . escapeshellarg($root . '/scripts/rbac_sod_check.php') . ' 2>&1', $sodExit);
    passthru('php ' . escapeshellarg($root . '/scripts/rbac_access_test.php') . ' 2>&1', $accessExit);
}
if ($sodExit !== 0) {
    $failures[] = 'rbac_sod_check.php exit ' . $sodExit;
}
if ($accessExit !== 0) {
    $failures[] = 'rbac_access_test.php exit ' . $accessExit;
}

$ready = $failures === [] ? 'PRODUCTION_READY' : 'NOT_READY';

if ($writeMd) {
    $md = "# RBAC Production Readiness\n\n";
    $md .= '**Generated:** ' . date('c') . "\n\n";
    $md .= '**Status:** ' . $ready . "\n\n";
    $md .= "## Step 1–2 — Service accounts & naming\n\n";
    $md .= "| user_id | Old | New username | Lockout | Display name |\n";
    $md .= "|--------:|-----|--------------|---------|--------------|\n";
    foreach ($replacements as $r) {
        $md .= sprintf(
            "| %d | `%s` | `%s` | %d | %s |\n",
            $r['user_id'],
            $r['old_username'],
            $r['new_username'],
            $r['lockout'],
            $r['new_name']
        );
    }
    $md .= "\nRoles: `risk_reviewer_l1`, `risk_approver_l2` — " . ($namingOk ? 'present' : 'MISSING') . "\n\n";
    $md .= "## Step 3 — Audit logging\n\n";
    $md .= '- `RBAC_AUDIT_LOG`: ' . ($auditLogEnabled ? 'true' : '**set .env and restart web**') . "\n";
    $md .= "- Log format: `[RBAC_ACCESS] result=ALLOW|DENY uid= permission= resource_id= context= elevated=`\n\n";
    $md .= "## Step 4 — Deny tests\n\n| user_id | permission | expected | got |\n|--------:|------------|----------|-----|\n";
    foreach ($denyTests as $t) {
        if (isset($t['user_id'])) {
            $md .= sprintf(
                "| %d | `%s` | %s | %s |\n",
                $t['user_id'],
                $t['permission'],
                $t['expected'] ? 'allow' : 'deny',
                $t['got'] ? 'allow' : 'deny'
            );
        }
    }
    $driftSummary = is_array($drift) ? $drift : [];
    $md .= "\n## Step 5 — Drift\n\n";
    $md .= '- Critical catalog keys missing: **' . ($driftSummary['critical_missing_count'] ?? '?') . "**\n";
    $md .= '- Unmapped mutating APIs: **' . ($driftSummary['unmapped_mutating_apis'] ?? '?') . "**\n";
    $md .= "- Code-only permission refs (aliases): " . ($driftSummary['missing_in_db'] ?? '?') . " — expected\n\n";
    $exportHint = glob($root . '/rbac_backup/rbac_export_*') ?: [];
    $latestExport = $exportHint !== [] ? basename((string) end($exportHint)) : '(run rbac_export_state.php)';
    $md .= "## Step 6 — Backup\n\nLatest export: `code-mbrisk/rbac_backup/{$latestExport}/`\n\n";
    if ($warnings !== []) {
        $md .= "## Warnings\n\n";
        foreach ($warnings as $w) {
            $md .= "- {$w}\n";
        }
    }
    if ($failures !== []) {
        $md .= "## Failures\n\n";
        foreach ($failures as $f) {
            $md .= "- {$f}\n";
        }
    }
    echo $md;
    exit($failures !== [] ? 1 : 0);
}

echo "RBAC Production Readiness: {$ready}\n\n";
echo "Replacements planned/applied: " . count($replacements) . "\n";
foreach ($replacements as $r) {
    echo "  user {$r['user_id']}: {$r['old_username']} → {$r['new_username']} (lockout={$r['lockout']})\n";
}
echo "\nRBAC_AUDIT_LOG in process: " . ($auditLogEnabled ? 'yes' : 'no — update .env') . "\n";
echo "Deny tests: " . ($failures === [] ? 'OK' : 'FAILED') . "\n";
if ($warnings !== []) {
    echo "\nWarnings:\n";
    foreach ($warnings as $w) {
        echo "  - {$w}\n";
    }
}
if ($failures !== []) {
    echo "\nFailures:\n";
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
}
exit($failures !== [] ? 1 : 0);
