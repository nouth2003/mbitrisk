#!/usr/bin/env php
<?php

/**
 * RBAC access scenarios: admin, normal user, no-scope user.
 *
 * Usage: php scripts/rbac_access_test.php
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';

$failures = [];

function scenario(string $label, int $uid, array $expect): void
{
    global $failures;
    $perms = array_keys(rbac_unified_permission_set($uid));
    sort($perms);
    rbac_debug_log('effective_permissions', ['user_id' => $uid, 'count' => count($perms)]);

    echo "\n=== {$label} (user_id={$uid}) ===\n";
    echo '  system_admin: ' . (rbac_has_permission($uid, 'system_admin') ? 'yes' : 'no') . "\n";
    echo '  access: ' . (rbac_has_permission($uid, 'access') ? 'yes' : 'no') . "\n";
    echo '  riskmanagement: ' . (rbac_has_permission($uid, 'riskmanagement') ? 'yes' : 'no') . "\n";
    echo '  permission count: ' . count($perms) . "\n";

    foreach ($expect as $key => $wanted) {
        $got = rbac_has_permission($uid, $key);
        if ($got !== $wanted) {
            $failures[] = "{$label}: {$key} expected " . ($wanted ? 'allow' : 'deny') . ', got ' . ($got ? 'allow' : 'deny');
        }
    }
}

$db = db_open();

$adminStmt = $db->query(
    "SELECT u.value FROM user u
     INNER JOIN role_scopes rs ON rs.user_id = u.value
     INNER JOIN roles r ON r.id = rs.role_id AND r.is_system_admin = 1
     WHERE u.enabled = 1 LIMIT 1"
);
$adminId = (int) ($adminStmt->fetchColumn() ?: 9);

$normalStmt = $db->query(
    "SELECT u.value FROM user u
     INNER JOIN role_scopes rs ON rs.user_id = u.value
     WHERE u.enabled = 1 AND u.admin <> '1'
     GROUP BY u.value HAVING COUNT(rs.id) >= 1
     LIMIT 1"
);
$normalId = (int) ($normalStmt->fetchColumn() ?: 101);

$noScopeStmt = $db->query(
    'SELECT u.value FROM user u
     LEFT JOIN role_scopes rs ON rs.user_id = u.value
     WHERE u.enabled = 1 AND rs.user_id IS NULL LIMIT 1'
);
$noScopeId = (int) ($noScopeStmt->fetchColumn() ?: 0);

db_close($db);

scenario('Admin user', $adminId, [
    'system_admin' => true,
    'access' => true,
    'riskmanagement' => true,
]);

scenario('Normal user (has role_scopes)', $normalId, [
    'system_admin' => false,
    'access' => true,
]);

if ($noScopeId > 0) {
    scenario('No-role-scope user', $noScopeId, [
        'system_admin' => false,
        'access' => false,
        'riskmanagement' => false,
    ]);
} else {
    echo "\n=== No-role-scope user ===\n  (none found — OK after reconcile)\n";
}

if ($failures !== []) {
    echo "\nFAILURES:\n";
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}

echo "\nAll scenarios passed.\n";
exit(0);
