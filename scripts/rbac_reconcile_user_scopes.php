#!/usr/bin/env php
<?php

/**
 * Provision missing role_scopes from user.role_id / rbac_business_role_map.
 *
 * Usage:
 *   php scripts/rbac_reconcile_user_scopes.php [--dry-run]
 */

declare(strict_types=1);

$dryRun = in_array('--dry-run', $argv ?? [], true);
$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified_store.php';

$db = db_open();
$stmt = $db->query(
    'SELECT u.value AS user_id, u.username, u.role_id, u.admin
     FROM user u
     LEFT JOIN role_scopes rs ON rs.user_id = u.value
     WHERE u.enabled = 1 AND rs.user_id IS NULL
     ORDER BY u.value'
);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
db_close($db);

if ($rows === []) {
    echo "No users without role_scopes.\n";
    exit(0);
}

echo ($dryRun ? '[dry-run] ' : '') . 'Users missing role_scopes: ' . count($rows) . "\n";

foreach ($rows as $row) {
    $uid = (int) $row['user_id'];
    $businessRole = (int) ($row['role_id'] ?? 0);
    $isAdmin = ($row['admin'] ?? '') === '1' || $businessRole === 1;
    echo "  user {$uid} ({$row['username']}) role_id={$businessRole} admin=" . ($isAdmin ? 'Y' : 'N') . "\n";
    if (!$dryRun) {
        rbac_store_reconcile_primary_scope_from_business_role($uid, $businessRole, $isAdmin, null);
    }
}

if ($dryRun) {
    echo "Re-run without --dry-run to apply.\n";
}

exit(0);
