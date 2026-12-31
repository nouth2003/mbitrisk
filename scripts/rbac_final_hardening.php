#!/usr/bin/env php
<?php

/**
 * Post-SoD RBAC final hardening validation.
 *
 * Usage:
 *   php scripts/rbac_final_hardening.php
 *   php scripts/rbac_final_hardening.php --md > ../RBAC_FINAL_READINESS.md
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/permissions.php';
require_once $root . '/includes/rbac_unified.php';

$writeMd = in_array('--md', $argv ?? [], true);
$failures = [];
$warnings = [];

const WORKFLOW_PERMS = [
    'submit' => 'submit_risks',
    'approve_l1' => 'approve_level1',
    'approve_l2' => 'approve_level2',
];

const READ_ONLY_HINTS = ['view_', 'reporting.view', 'risk.view', 'view_risk', 'view_all_risks'];

/**
 * @return list<array{user_id:int,username:string,perms:array<string,bool>}>
 */
function load_active_users_with_perms(): array
{
    $db = db_open();
    $users = $db->query(
        'SELECT value AS user_id, username FROM user WHERE enabled = 1 ORDER BY value'
    )->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $out = [];
    foreach ($users as $u) {
        $uid = (int) $u['user_id'];
        $set = rbac_unified_permission_set($uid);
        $perms = [];
        foreach (array_keys($set) as $k) {
            $perms[$k] = true;
        }
        $out[] = [
            'user_id' => $uid,
            'username' => (string) $u['username'],
            'perms' => $perms,
            'is_system_admin' => rbac_unified_is_system_admin($uid),
        ];
    }

    return $out;
}

function user_has_perm(array $user, string $key): bool
{
    return !empty($user['perms'][$key]);
}

function user_has_sod_submit_approve_conflict(array $user): bool
{
    if (!empty($user['is_system_admin'])) {
        return false;
    }
    $hasSubmit = user_has_perm($user, 'submit_risks');
    $hasL1 = user_has_perm($user, 'approve_level1');
    $hasL2 = user_has_perm($user, 'approve_level2');

    return $hasSubmit && ($hasL1 || $hasL2);
}

// --- STEP 1: Approval coverage ---
$users = load_active_users_with_perms();
$coverage = [];
foreach (WORKFLOW_PERMS as $step => $permKey) {
    $holders = [];
    foreach ($users as $u) {
        if (user_has_perm($u, $permKey)) {
            $holders[] = $u['user_id'] . ' (' . $u['username'] . ')';
        }
    }
    $coverage[$step] = [
        'permission' => $permKey,
        'holders' => $holders,
        'count' => count($holders),
    ];
    if ($holders === [] && $step !== 'submit') {
        $warnings[] = "Missing active approver for {$permKey} ({$step})";
    }
    if ($step === 'submit' && $holders === []) {
        $failures[] = 'No active user has submit_risks';
    }
}

$sodViolators = [];
foreach ($users as $u) {
    if (user_has_sod_submit_approve_conflict($u)) {
        $sodViolators[] = $u['user_id'] . ' (' . $u['username'] . ')';
        $failures[] = 'SoD: user ' . $u['user_id'] . ' has both submit_risks and approve level(s)';
    }
}

// --- STEP 2: Role assignment validation ---
$db = db_open();
$roleRows = $db->query(
    'SELECT u.value AS user_id, u.username, r.slug, r.name
     FROM user u
     LEFT JOIN role_scopes rs ON rs.user_id = u.value
     LEFT JOIN roles r ON r.id = rs.role_id
     WHERE u.enabled = 1
     ORDER BY u.value, r.slug'
)->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

$userProfiles = [];
foreach ($users as $u) {
    $uid = $u['user_id'];
    $roles = [];
    foreach ($roleRows as $rr) {
        if ((int) $rr['user_id'] === $uid && $rr['slug'] !== null) {
            $roles[] = $rr['slug'];
        }
    }
    $permCount = count($u['perms']);
    $hasWrite = user_has_perm($u, 'submit_risks')
        || user_has_perm($u, 'modify_risks')
        || user_has_perm($u, 'approve_level1')
        || user_has_perm($u, 'approve_level2');
    $onlyRead = $permCount > 0 && !$hasWrite && !($u['is_system_admin'] ?? false);
    $category = 'ok';
    if ($roles === []) {
        $category = 'orphan';
        $failures[] = "Orphan user {$uid} ({$u['username']}): no role_scopes";
    } elseif ($permCount === 0) {
        $category = 'no_effective_permissions';
        $failures[] = "User {$uid} ({$u['username']}): zero effective permissions";
    } elseif ($onlyRead) {
        $category = 'read_only';
        $warnings[] = "User {$uid} ({$u['username']}): appears read-only only";
    }
    $userProfiles[] = [
        'user_id' => $uid,
        'username' => $u['username'],
        'roles' => $roles,
        'perm_count' => $permCount,
        'category' => $category,
        'submit' => user_has_perm($u, 'submit_risks'),
        'approve_l1' => user_has_perm($u, 'approve_level1'),
        'approve_l2' => user_has_perm($u, 'approve_level2'),
        'system_admin' => !empty($u['is_system_admin']),
    ];
}

// Pick workflow actors (non-admin where possible)
$submitter = null;
$approverL1 = null;
$approverL2 = null;
foreach ($users as $u) {
    if (!empty($u['is_system_admin'])) {
        continue;
    }
    if ($submitter === null && user_has_perm($u, 'submit_risks') && !user_has_perm($u, 'approve_level1')) {
        $submitter = $u;
    }
    if ($approverL1 === null && user_has_perm($u, 'approve_level1') && !user_has_perm($u, 'submit_risks')) {
        $approverL1 = $u;
    }
    if ($approverL2 === null && user_has_perm($u, 'approve_level2') && !user_has_perm($u, 'submit_risks')) {
        $approverL2 = $u;
    }
}

// Fallback actors for simulation
if ($submitter === null) {
    foreach ($users as $u) {
        if (user_has_perm($u, 'submit_risks')) {
            $submitter = $u;
            break;
        }
    }
}
if ($approverL1 === null) {
    foreach ($users as $u) {
        if (user_has_perm($u, 'approve_level1')) {
            $approverL1 = $u;
            break;
        }
    }
}
if ($approverL2 === null) {
    foreach ($users as $u) {
        if (user_has_perm($u, 'approve_level2')) {
            $approverL2 = $u;
            break;
        }
    }
}

$simRisk = [
    'id' => 999001,
    'team_id' => 52,
    'center_id' => 15,
    'submitted_by' => $submitter['user_id'] ?? 0,
];

$workflowSim = [];
if ($submitter === null) {
    $failures[] = 'Workflow: no submitter candidate';
} else {
    $workflowSim['A_submitter'] = [
        'user_id' => $submitter['user_id'],
        'username' => $submitter['username'],
        'submit_risks' => rbac_can($submitter['user_id'], 'submit_risks'),
    ];
}

if ($approverL1 === null) {
    $warnings[] = 'Workflow: no dedicated L1 approver (submit+approve separated)';
} else {
    $l1ok = can_approve_level_1($approverL1['user_id'], $simRisk);
    $selfL1 = ($approverL1['user_id'] === ($submitter['user_id'] ?? -1));
    $workflowSim['B_approver_l1'] = [
        'user_id' => $approverL1['user_id'],
        'username' => $approverL1['username'],
        'can_approve_l1' => $l1ok,
        'self_submission_blocked' => $selfL1 ? !can_approve_level_1($approverL1['user_id'], $simRisk) : true,
    ];
    if (!$l1ok) {
        $failures[] = 'Workflow: L1 approver cannot approve_level_1 on simulated risk';
    }
    if ($selfL1 && can_approve_level_1($approverL1['user_id'], $simRisk)) {
        $failures[] = 'Workflow: submitter can self-approve L1';
    }
}

if ($approverL2 === null) {
    $warnings[] = 'Workflow: no dedicated L2 approver';
} else {
    $l2ok = can_approve_level_2($approverL2['user_id'], $simRisk);
    $selfL2 = ($approverL2['user_id'] === ($submitter['user_id'] ?? -1));
    $workflowSim['C_approver_l2'] = [
        'user_id' => $approverL2['user_id'],
        'username' => $approverL2['username'],
        'can_approve_l2' => $l2ok,
        'self_submission_blocked' => $selfL2 ? !can_approve_level_2($approverL2['user_id'], $simRisk) : true,
    ];
    if (!$l2ok) {
        $warnings[] = 'Workflow: L2 approver cannot approve_level_2 on simulated risk (may need center scope)';
    }
}

// Self-approval block for submitter
if ($submitter !== null) {
    $selfBlockL1 = !can_approve_level_1($submitter['user_id'], $simRisk);
    $selfBlockL2 = !can_approve_level_2($submitter['user_id'], $simRisk);
    $workflowSim['self_approval_denied'] = ['l1' => $selfBlockL1, 'l2' => $selfBlockL2];
    if (!$selfBlockL1 || !$selfBlockL2) {
        $failures[] = 'Workflow: submitter must not approve own risk';
    }
}

// --- STEP 4: Break-glass ---
$adminId = 9;
foreach ($users as $u) {
    if (!empty($u['is_system_admin'])) {
        $adminId = $u['user_id'];
        break;
    }
}
$breakGlass = [
    'user_id' => $adminId,
    'system_admin' => rbac_unified_is_system_admin($adminId),
    'submit_risks' => rbac_can($adminId, 'submit_risks'),
    'approve_l1' => rbac_can($adminId, 'approve_level1'),
    'approve_level2' => rbac_can($adminId, 'approve_level2'),
    'riskmanagement' => rbac_can($adminId, 'riskmanagement'),
    'sod_exempt' => true,
];

// --- STEP 5: Audit logging probe ---
$auditProbe = [];
if (function_exists('rbac_access_audit_log')) {
    rbac_access_audit_log($adminId, 'system_admin', null, true, 'probe');
    $auditProbe['rbac_access_audit_log'] = 'available';
} else {
    $auditProbe['rbac_access_audit_log'] = 'missing';
    $warnings[] = 'rbac_access_audit_log() not defined';
}

$db = db_open();
try {
    $db->query('SELECT 1 FROM permission_log LIMIT 1');
    $auditProbe['permission_log_table'] = 'exists';
} catch (Throwable $e) {
    $auditProbe['permission_log_table'] = 'will_create_on_first_check';
}
db_close($db);

$reassignments = [];
if ($coverage['approve_l1']['count'] === 0) {
    $reassignments[] = 'Assign risk_reviewer_l1 or TEAM_LEAD (GLOBAL/TEAM scope) to at least one non-submitter user';
}
if ($coverage['approve_l2']['count'] === 0) {
    $reassignments[] = 'Assign risk_approver_l2 or CENTER_DIRECTOR approval scope to at least one non-submitter user';
}
foreach ($users as $u) {
    if (user_has_perm($u, 'approve_level1') && user_has_perm($u, 'submit_risks') && empty($u['is_system_admin'])) {
        $reassignments[] = "User {$u['user_id']} ({$u['username']}): remove approve_level1 or submit_risks from one role";
    }
}

$ready = $failures === [] ? 'READY' : 'NOT_READY';

// --- Output ---
if ($writeMd) {
    $md = "# RBAC Final Readiness Report\n\n";
    $md .= '**Generated:** ' . date('c') . "\n\n";
    $md .= '**Status:** ' . $ready . "\n\n";

    $md .= "## Step 1 — Approval coverage\n\n";
    $md .= "| Step | Permission | Active users | Count |\n|------|------------|--------------|------:|\n";
    foreach ($coverage as $step => $c) {
        $md .= sprintf(
            "| %s | `%s` | %s | %d |\n",
            $step,
            $c['permission'],
            $c['holders'] !== [] ? implode(', ', $c['holders']) : '_none_',
            $c['count']
        );
    }
    $md .= "\n**SoD violators (submit + approve):** " . ($sodViolators === [] ? '_none_' : implode(', ', $sodViolators)) . "\n\n";

    $md .= "## Step 2 — User profiles\n\n";
    $md .= "| User | Roles | Perms | Submit | L1 | L2 | Admin | Category |\n";
    $md .= "|------|-------|------:|--------|----|----|-------|----------|\n";
    foreach ($userProfiles as $p) {
        $md .= sprintf(
            "| %d %s | %s | %d | %s | %s | %s | %s | %s |\n",
            $p['user_id'],
            $p['username'],
            $p['roles'] !== [] ? implode(', ', $p['roles']) : '—',
            $p['perm_count'],
            $p['submit'] ? 'yes' : 'no',
            $p['approve_l1'] ? 'yes' : 'no',
            $p['approve_l2'] ? 'yes' : 'no',
            $p['system_admin'] ? 'yes' : 'no',
            $p['category']
        );
    }

    $md .= "\n## Step 3 — Workflow simulation\n\n```json\n";
    $md .= json_encode($workflowSim, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n```\n\n";

    $md .= "## Step 4 — Break-glass (system_admin)\n\n```json\n";
    $md .= json_encode($breakGlass, JSON_PRETTY_PRINT) . "\n```\n\n";

    $md .= "## Step 5 — Audit logging\n\n";
    foreach ($auditProbe as $k => $v) {
        $md .= "- **{$k}:** {$v}\n";
    }

    $md .= "\n## Users needing reassignment\n\n";
    if ($reassignments === []) {
        $md .= "_None required beyond routine role editor hygiene._\n";
    } else {
        foreach ($reassignments as $r) {
            $md .= "- {$r}\n";
        }
    }

    if ($warnings !== []) {
        $md .= "\n## Warnings\n\n";
        foreach ($warnings as $w) {
            $md .= "- {$w}\n";
        }
    }
    if ($failures !== []) {
        $md .= "\n## Failures\n\n";
        foreach ($failures as $f) {
            $md .= "- {$f}\n";
        }
    }

    echo $md;
    exit($failures !== [] ? 1 : 0);
}

echo "RBAC Final Hardening\n" . str_repeat('=', 40) . "\n";
echo "Status: {$ready}\n\n";
echo "Approval coverage:\n";
foreach ($coverage as $step => $c) {
    echo "  {$step} ({$c['permission']}): {$c['count']} user(s)\n";
}
echo "\nSoD violators: " . ($sodViolators === [] ? 'none' : implode(', ', $sodViolators)) . "\n";
echo "\nWorkflow sim: " . json_encode($workflowSim, JSON_UNESCAPED_SLASHES) . "\n";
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
