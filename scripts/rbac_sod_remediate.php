#!/usr/bin/env php
<?php

/**
 * Remediate SoD conflicts: strip approve_level* from operational roles,
 * create dedicated approval roles, reassign reviewers.
 *
 * Usage:
 *   php scripts/rbac_sod_remediate.php --dry-run
 *   php scripts/rbac_sod_remediate.php --apply
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_governance.php';
require_once $root . '/includes/rbac_unified.php';
require_once $root . '/includes/rbac_unified_store.php';

$apply = in_array('--apply', $argv ?? [], true);
if ($apply) {
    rbac_governance_assert_script_may_mutate(basename(__FILE__));
}
$dryRun = !$apply;

/** Operational roles: keep submit_risks, remove approval levels. */
const OPERATIONAL_ROLE_SLUGS = [
    'CENTER_DIRECTOR',
    'RISK_MANAGER',
    'RISK_TEAM',
];

/** Permission keys removed from operational roles (submit vs approve SoD). */
const APPROVE_KEYS_TO_STRIP = [
    'approve_level1',
    'approve_level2',
    'risk.approve.level1',
    'risk.approve.level2',
    'risk.approve',
    'approve_risk',
];

const NEW_APPROVAL_ROLES = [
    'risk_reviewer_l1' => [
        'name' => 'Risk Reviewer Level 1',
        'permissions' => [
            'approve_level1',
            'risk.approve.level1',
            'riskmanagement',
            'view_all_risks',
            'view_risk',
            'risk.view',
            'risk.list',
            'review_risk',
            'review_risks',
            'risk.review',
        ],
    ],
    'risk_approver_l2' => [
        'name' => 'Risk Approver Level 2',
        'permissions' => [
            'approve_level2',
            'risk.approve.level2',
            'riskmanagement',
            'view_all_risks',
            'view_risk',
            'risk.view',
            'risk.list',
            'review_risk',
            'review_risks',
            'risk.review',
        ],
    ],
];

/**
 * user_id => role slugs to remove from role_scopes (user had submit + approve via mixed roles).
 * User 101: TEAM_LEAD adds approve_level1 while CENTER_DIRECTOR/RISK_MANAGER retain submit.
 */
const USER_SCOPE_REMOVALS = [
    101 => ['TEAM_LEAD'],
];

/**
 * Optional: assign dedicated approval roles (GLOBAL) only to users without submit_risks on any scope.
 * Leave empty here — assign via Admin → Role scopes after SoD cleanup.
 */
const USER_APPROVAL_ASSIGNMENTS = [];

$log = static function (string $msg) use ($dryRun): void {
    echo ($dryRun ? '[dry-run] ' : '') . $msg . "\n";
};

$db = db_open();

// --- 1) Resolve permission ids to strip ---
$stripIds = [];
$placeholders = implode(',', array_fill(0, count(APPROVE_KEYS_TO_STRIP), '?'));
$stmt = $db->prepare("SELECT id, `key` FROM permissions WHERE `key` IN ($placeholders)");
$stmt->execute(APPROVE_KEYS_TO_STRIP);
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $stripIds[(int) $row['id']] = $row['key'];
}

// --- 2) Strip approve permissions from operational roles ---
$rolesModified = [];
$slugPlaceholders = implode(',', array_fill(0, count(OPERATIONAL_ROLE_SLUGS), '?'));
$roleStmt = $db->prepare("SELECT id, slug, name, is_system_admin FROM roles WHERE slug IN ($slugPlaceholders)");
$roleStmt->execute(OPERATIONAL_ROLE_SLUGS);
$operationalRoles = $roleStmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($operationalRoles as $role) {
    $roleId = (int) $role['id'];
    if ($stripIds === []) {
        continue;
    }
    $idList = implode(',', array_map('intval', array_keys($stripIds)));
    $countStmt = $db->prepare(
        "SELECT COUNT(*) FROM role_permissions WHERE role_id = ? AND permission_id IN ($idList)"
    );
    $countStmt->execute([$roleId]);
    $toDelete = (int) $countStmt->fetchColumn();
    if ($toDelete > 0) {
        $rolesModified[] = [
            'slug' => $role['slug'],
            'name' => $role['name'],
            'removed_rows' => $toDelete,
        ];
        $log(sprintf('Role %s: remove %d approve permission row(s)', $role['slug'], $toDelete));
        if ($apply) {
            $del = $db->prepare(
                "DELETE FROM role_permissions WHERE role_id = ? AND permission_id IN ($idList)"
            );
            $del->execute([$roleId]);
        }
    }
}

// GLOBAL_ADMIN role row: strip approve levels only (system_admin users use break-glass set)
$gaStmt = $db->prepare("SELECT id FROM roles WHERE slug = 'GLOBAL_ADMIN' LIMIT 1");
$gaStmt->execute();
$gaId = (int) ($gaStmt->fetchColumn() ?: 0);
if ($gaId > 0 && $stripIds !== []) {
    $idList = implode(',', array_map('intval', array_keys($stripIds)));
    $countStmt = $db->prepare(
        "SELECT COUNT(*) FROM role_permissions WHERE role_id = ? AND permission_id IN ($idList)"
    );
    $countStmt->execute([$gaId]);
    $toDelete = (int) $countStmt->fetchColumn();
    if ($toDelete > 0) {
        $rolesModified[] = [
            'slug' => 'GLOBAL_ADMIN',
            'name' => 'Global Administrator',
            'removed_rows' => $toDelete,
        ];
        $log(sprintf('Role GLOBAL_ADMIN: remove %d approve permission row(s) from catalog row', $toDelete));
        if ($apply) {
            $del = $db->prepare(
                "DELETE FROM role_permissions WHERE role_id = ? AND permission_id IN ($idList)"
            );
            $del->execute([$gaId]);
        }
    }
}

// --- 3) Create / verify dedicated approval roles ---
$approvalRoleIds = [];
foreach (NEW_APPROVAL_ROLES as $slug => $def) {
    $find = $db->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
    $find->execute([$slug]);
    $roleId = (int) ($find->fetchColumn() ?: 0);

    if ($roleId <= 0) {
        $log("Create role $slug");
        if ($apply) {
            $maxBr = (int) $db->query('SELECT COALESCE(MAX(value), 0) FROM user_business_roles')->fetchColumn();
            $legacy = $maxBr + 1;
            $insBr = $db->prepare(
                'INSERT INTO user_business_roles (value, name, admin, `default`) VALUES (?, ?, 0, NULL)'
            );
            $insBr->execute([$legacy, $def['name']]);
            $insRole = $db->prepare(
                'INSERT INTO roles (slug, name, type, is_system_admin, is_default, legacy_business_role_value, is_active, is_assignable)
                 VALUES (?, ?, \'business_role\', 0, NULL, ?, 1, 1)'
            );
            $insRole->execute([$slug, $def['name'], $legacy]);
            $roleId = (int) $db->lastInsertId();
        }
    } else {
        $log("Role $slug exists (id=$roleId)");
    }
    $approvalRoleIds[$slug] = $roleId;

    if ($apply && $roleId > 0) {
        $permIds = [];
        foreach ($def['permissions'] as $pkey) {
            $ps = $db->prepare('SELECT id FROM permissions WHERE `key` = ? LIMIT 1');
            $ps->execute([$pkey]);
            $pid = (int) ($ps->fetchColumn() ?: 0);
            if ($pid > 0) {
                $permIds[] = $pid;
            } else {
                $log("  WARN: permission missing in catalog: $pkey");
            }
        }
        $db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$roleId]);
        $ins = $db->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)');
        foreach ($permIds as $pid) {
            $ins->execute([$roleId, $pid]);
        }
        $log("  Set " . count($permIds) . " permission(s) on $slug");
    }
}

// --- 4) Remove mixed-duty role scopes (submit holder also had approve via another role) ---
$scopeRemovals = [];
foreach (USER_SCOPE_REMOVALS as $userId => $slugList) {
    foreach ($slugList as $slug) {
        $rs = $db->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
        $rs->execute([$slug]);
        $roleId = (int) ($rs->fetchColumn() ?: 0);
        if ($roleId <= 0) {
            continue;
        }
        $log("Remove scope user $userId ← $slug");
        $scopeRemovals[] = ['user_id' => $userId, 'role_slug' => $slug];
        if ($apply) {
            $db->prepare('DELETE FROM role_scopes WHERE user_id = ? AND role_id = ?')->execute([$userId, $roleId]);
        }
    }
}

// --- 5) Optional: assign dedicated approval roles (GLOBAL scope) ---
$usersReassigned = [];
foreach (USER_APPROVAL_ASSIGNMENTS as $userId => $slugs) {
    foreach ($slugs as $slug) {
        $roleId = $approvalRoleIds[$slug] ?? 0;
        if ($roleId <= 0) {
            continue;
        }
        $exists = $db->prepare(
            'SELECT id FROM role_scopes WHERE user_id = ? AND role_id = ? AND scope_type = \'GLOBAL\' LIMIT 1'
        );
        $exists->execute([$userId, $roleId]);
        if ($exists->fetchColumn()) {
            $log("User $userId already has $slug (GLOBAL)");
            continue;
        }
        $log("Assign user $userId → $slug (GLOBAL)");
        $usersReassigned[] = ['user_id' => $userId, 'role_slug' => $slug];
        if ($apply) {
            $ins = $db->prepare(
                'INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id, created_by)
                 VALUES (?, ?, \'GLOBAL\', NULL, NULL, 9)'
            );
            $ins->execute([$userId, $roleId]);
        }
    }
}

db_close($db);

echo "\n--- Summary ---\n";
echo 'Roles modified: ' . count($rolesModified) . "\n";
foreach ($rolesModified as $r) {
    echo "  - {$r['slug']}: {$r['removed_rows']} row(s) removed\n";
}
echo 'Scope removals: ' . count($scopeRemovals) . "\n";
foreach ($scopeRemovals as $u) {
    echo "  - user {$u['user_id']} ✕ {$u['role_slug']}\n";
}
echo 'Users assigned approval roles: ' . count($usersReassigned) . "\n";
foreach ($usersReassigned as $u) {
    echo "  - user {$u['user_id']} → {$u['role_slug']}\n";
}

if ($dryRun) {
    echo "\nRe-run with --apply to persist changes.\n";
    exit(0);
}

echo "\nRun: php scripts/rbac_sod_check.php\n";
exit(0);
