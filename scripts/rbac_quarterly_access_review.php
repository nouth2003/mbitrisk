#!/usr/bin/env php
<?php

/**
 * Quarterly access review report — inactive users, role assignments, approver validation.
 *
 * Usage:
 *   php scripts/rbac_quarterly_access_review.php
 *   php scripts/rbac_quarterly_access_review.php --md > ../RBAC_ACCESS_REVIEW.md
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';

$writeMd = in_array('--md', $argv ?? [], true);
$inactiveDays = 90;

$db = db_open();

$inactive = $db->query(
    "SELECT value, username, name, last_login, enabled, lockout
     FROM user
     WHERE enabled = 1 AND lockout = 0
       AND (last_login IS NULL OR last_login < DATE_SUB(NOW(), INTERVAL {$inactiveDays} DAY))
     ORDER BY last_login IS NULL DESC, last_login"
)->fetchAll(PDO::FETCH_ASSOC);

$noScopes = $db->query(
    "SELECT u.value, u.username, u.name
     FROM user u
     LEFT JOIN role_scopes rs ON rs.user_id = u.value
     WHERE u.enabled = 1 AND rs.id IS NULL AND u.admin = 0
     ORDER BY u.value"
)->fetchAll(PDO::FETCH_ASSOC);

$assignments = $db->query(
    'SELECT u.value, u.username, u.name, u.lockout, GROUP_CONCAT(r.slug ORDER BY r.slug) AS roles
     FROM user u
     JOIN role_scopes rs ON rs.user_id = u.value
     JOIN roles r ON r.id = rs.role_id
     WHERE u.enabled = 1
     GROUP BY u.value, u.username, u.name, u.lockout
     ORDER BY u.value'
)->fetchAll(PDO::FETCH_ASSOC);

db_close($db);

$approvers = [];
$sodFlags = [];
foreach ($assignments as $row) {
    $uid = (int) $row['value'];
    $set = rbac_unified_permission_set($uid);
    $hasSubmit = !empty($set['submit_risks']);
    $hasL1 = !empty($set['approve_level1']);
    $hasL2 = !empty($set['approve_level2']);
    if ($hasL1 || $hasL2) {
        $approvers[] = [
            'user_id' => $uid,
            'username' => $row['username'],
            'name' => $row['name'],
            'lockout' => (int) $row['lockout'],
            'roles' => $row['roles'],
            'submit_risks' => $hasSubmit,
            'l1' => $hasL1,
            'l2' => $hasL2,
            'is_svc' => str_starts_with((string) $row['username'], 'svc.'),
        ];
    }
    if ($hasSubmit && ($hasL1 || $hasL2) && !rbac_unified_is_system_admin($uid)) {
        $sodFlags[] = $row['username'] . " (uid {$uid})";
    }
}

$humanApprovers = array_filter($approvers, static fn($a) => !$a['is_svc'] && $a['lockout'] === 0);

if ($writeMd) {
    $md = "# RBAC Quarterly Access Review\n\n";
    $md .= '**Generated:** ' . date('c') . "\n\n";
    $md .= "## Inactive users (no login >= {$inactiveDays} days)\n\n";
    if ($inactive === []) {
        $md .= "_None._\n\n";
    } else {
        $md .= "| user_id | username | last_login |\n|--------:|----------|------------|\n";
        foreach ($inactive as $u) {
            $md .= sprintf(
                "| %d | `%s` | %s |\n",
                $u['value'],
                $u['username'],
                $u['last_login'] ?? 'never'
            );
        }
        $md .= "\n**Action:** disable or remove role_scopes.\n\n";
    }
    $md .= "## Users without role_scopes\n\n";
    $md .= $noScopes === [] ? "_None._\n\n" : implode("\n", array_map(
        static fn($u) => '- `' . $u['username'] . '` (uid ' . $u['value'] . ')',
        $noScopes
    )) . "\n\n";
    $md .= "## Approver validation (human, active)\n\n";
    $md .= "| uid | username | roles | L1 | L2 | submit |\n|----:|----------|-------|----|----|--------|\n";
    foreach ($humanApprovers as $a) {
        $md .= sprintf(
            "| %d | `%s` | %s | %s | %s | %s |\n",
            $a['user_id'],
            $a['username'],
            $a['roles'],
            $a['l1'] ? 'yes' : 'no',
            $a['l2'] ? 'yes' : 'no',
            $a['submit_risks'] ? '**yes**' : 'no'
        );
    }
    if ($sodFlags !== []) {
        $md .= "\n## SoD review required\n\n";
        foreach ($sodFlags as $f) {
            $md .= "- {$f}\n";
        }
    }
    echo $md;
    exit(0);
}

echo "Inactive (>= {$inactiveDays}d): " . count($inactive) . "\n";
echo "No role_scopes: " . count($noScopes) . "\n";
echo "Human approvers: " . count($humanApprovers) . "\n";
echo "SoD flags: " . count($sodFlags) . "\n";
