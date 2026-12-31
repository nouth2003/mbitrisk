#!/usr/bin/env php
<?php

/**
 * Segregation of Duties (SoD) — detect conflicting permissions on users and roles.
 *
 * Usage:
 *   php scripts/rbac_sod_check.php
 *   php scripts/rbac_sod_check.php --md > ../RBAC_SOD_REPORT.md
 *
 * Exit: 0 if no conflicts, 1 if any user or role has a defined SoD violation.
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';

$writeMd = in_array('--md', $argv ?? [], true);

/**
 * Validate a set of permission keys (by catalog id) before saving a role.
 *
 * @param list<int> $permissionIds permission.id values
 * @return list<string> Human-readable violations (empty = OK)
 */
function rbac_sod_validate_permission_ids(array $permissionIds): array
{
    $db = db_open();
    $placeholders = implode(',', array_fill(0, count($permissionIds), '?'));
    if ($placeholders === '') {
        db_close($db);

        return [];
    }
    $stmt = $db->prepare("SELECT `key` FROM permissions WHERE id IN ($placeholders)");
    $stmt->execute(array_values($permissionIds));
    $keys = $stmt->fetchAll(PDO::FETCH_COLUMN);
    db_close($db);

    $violations = [];
    foreach (SOD_CONFLICTS as $rule) {
        $hit = sod_present_in_set($rule['permissions'], $keys);
        if ($hit !== []) {
            $violations[] = $rule['label'] . ': ' . implode(', ', $hit);
        }
    }

    return $violations;
}

/** @var list<array{key:string,label:string,permissions:list<string>}> */
const SOD_CONFLICTS = [
    [
        'key' => 'submit_vs_approve',
        'label' => 'Risk submit vs approval',
        'permissions' => ['submit_risks', 'approve_level1', 'approve_level2'],
    ],
    [
        'key' => 'users_vs_audit',
        'label' => 'User management vs audit trail',
        'permissions' => ['manage_users', 'compliance'],
    ],
    [
        'key' => 'vrm_edit_vs_audit',
        'label' => 'VRM vendor catalog edit vs audit',
        'permissions' => ['vrm.vendor.catalog_edit', 'vrm.vendor.audit'],
    ],
];

/**
 * @param list<string> $permissionKeys
 * @return list<string> Keys present in the set (2+ = conflict for that rule)
 */
function sod_present_in_set(array $permissionKeys, array $set): array
{
    $present = [];
    foreach ($permissionKeys as $key) {
        if (in_array($key, $set, true)) {
            $present[] = $key;
        }
    }

    return count($present) >= 2 ? $present : [];
}

$db = db_open();

$roleRows = $db->query(
    'SELECT r.id, r.slug, r.name, r.is_system_admin,
            GROUP_CONCAT(DISTINCT p.`key` ORDER BY p.`key`) AS perm_keys
     FROM roles r
     LEFT JOIN role_permissions rp ON rp.role_id = r.id
     LEFT JOIN permissions p ON p.id = rp.permission_id
     GROUP BY r.id, r.slug, r.name, r.is_system_admin
     ORDER BY r.slug'
)->fetchAll(PDO::FETCH_ASSOC);

$userRows = $db->query(
    'SELECT DISTINCT u.value AS user_id, u.username
     FROM user u
     INNER JOIN role_scopes rs ON rs.user_id = u.value
     WHERE u.enabled = 1
     ORDER BY u.value'
)->fetchAll(PDO::FETCH_ASSOC);

db_close($db);

$roleConflicts = [];
foreach ($roleRows as $row) {
    $keys = $row['perm_keys'] !== null && $row['perm_keys'] !== ''
        ? explode(',', (string) $row['perm_keys'])
        : [];
    foreach (SOD_CONFLICTS as $rule) {
        if ($rule['key'] === 'submit_vs_approve' && !empty($row['is_system_admin'])) {
            continue;
        }
        $hit = sod_present_in_set($rule['permissions'], $keys);
        if ($hit !== []) {
            $roleConflicts[] = [
                'rule' => $rule,
                'role_id' => (int) $row['id'],
                'role_slug' => $row['slug'],
                'role_name' => $row['name'],
                'permissions' => $hit,
            ];
        }
    }
}

$userConflicts = [];
foreach ($userRows as $row) {
    $uid = (int) $row['user_id'];
    $effective = array_keys(rbac_unified_permission_set($uid));
    foreach (SOD_CONFLICTS as $rule) {
        if ($rule['key'] === 'submit_vs_approve' && rbac_unified_is_system_admin($uid)) {
            continue;
        }
        $hit = sod_present_in_set($rule['permissions'], $effective);
        if ($hit !== []) {
            $userConflicts[] = [
                'rule' => $rule,
                'user_id' => $uid,
                'username' => $row['username'],
                'permissions' => $hit,
            ];
        }
    }
}

$summary = [
    'generated_at' => date('c'),
    'rules' => count(SOD_CONFLICTS),
    'role_conflicts' => count($roleConflicts),
    'user_conflicts' => count($userConflicts),
    'total_conflicts' => count($roleConflicts) + count($userConflicts),
];

if ($writeMd) {
    $md = "# RBAC Segregation of Duties Report\n\n";
    $md .= '**Generated:** ' . $summary['generated_at'] . "\n\n";
    $md .= "## Summary\n\n";
    $md .= "| Metric | Count |\n|--------|------:|\n";
    foreach ($summary as $k => $v) {
        if ($k === 'generated_at') {
            continue;
        }
        $md .= '| ' . str_replace('_', ' ', $k) . ' | ' . $v . " |\n";
    }
    $md .= "\n## SoD rules\n\n";
    foreach (SOD_CONFLICTS as $rule) {
        $md .= '- **' . $rule['label'] . '** (`' . $rule['key'] . '`): must not combine `' . implode('` + `', $rule['permissions']) . "`\n";
    }
    $md .= "\n## Role conflicts\n\n";
    if ($roleConflicts === []) {
        $md .= "_None._\n\n";
    } else {
        $md .= "| Role | Rule | Conflicting permissions |\n|------|------|-------------------------|\n";
        foreach ($roleConflicts as $c) {
            $md .= sprintf(
                "| `%s` (%s) | %s | %s |\n",
                $c['role_slug'],
                $c['role_name'],
                $c['rule']['label'],
                implode(', ', $c['permissions'])
            );
        }
        $md .= "\n";
    }
    $md .= "## User conflicts (effective permissions)\n\n";
    if ($userConflicts === []) {
        $md .= "_None._\n\n";
    } else {
        $md .= "| User ID | Username | Rule | Conflicting permissions |\n|--------:|----------|------|-------------------------|\n";
        foreach ($userConflicts as $c) {
            $md .= sprintf(
                "| %d | %s | %s | %s |\n",
                $c['user_id'],
                $c['username'],
                $c['rule']['label'],
                implode(', ', $c['permissions'])
            );
        }
        $md .= "\n";
    }
    $md .= "## Remediation\n\n";
    $md .= "- Remove one permission from each conflicting pair on the role, or split duties across roles.\n";
    $md .= "- Re-run `php scripts/rbac_sod_check.php` after role editor changes.\n";
    echo $md;
    exit($summary['total_conflicts'] > 0 ? 1 : 0);
}

echo "RBAC SoD Check\n";
echo str_repeat('=', 40) . "\n";
foreach ($summary as $k => $v) {
    if ($k === 'generated_at') {
        continue;
    }
    echo str_pad($k . ':', 28) . $v . "\n";
}
if ($roleConflicts !== []) {
    echo "\nRole conflicts:\n";
    foreach (array_slice($roleConflicts, 0, 20) as $c) {
        echo "  - role {$c['role_slug']}: {$c['rule']['key']} => " . implode(', ', $c['permissions']) . "\n";
    }
}
if ($userConflicts !== []) {
    echo "\nUser conflicts:\n";
    foreach (array_slice($userConflicts, 0, 20) as $c) {
        echo "  - user {$c['user_id']} ({$c['username']}): {$c['rule']['key']} => " . implode(', ', $c['permissions']) . "\n";
    }
}
echo "\nRun with --md to write RBAC_SOD_REPORT.md\n";

exit($summary['total_conflicts'] > 0 ? 1 : 0);
