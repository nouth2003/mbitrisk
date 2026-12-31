#!/usr/bin/env php
<?php

/**
 * CLI: detect and migrate users with session VRM permissions but no rbac_assignments.
 *
 * Usage:
 *   php vrm/scripts/migrate_legacy_vrm_users.php --list
 *   php vrm/scripts/migrate_legacy_vrm_users.php --apply [--user-id=123]
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/../../');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(1);
}

$_SERVER['DOCUMENT_ROOT'] = dirname($root);
chdir($root);

require_once($root . '/includes/config.php');
require_once($root . '/includes/functions.php');
require_once($root . '/includes/permissions.php');
require_once($root . '/includes/rbac_scope.php');
require_once($root . '/vrm/includes/vrm_compat.php');

$opts = getopt('', ['list', 'apply', 'user-id:']);
$listOnly = isset($opts['list']);
$apply = isset($opts['apply']);
$singleUser = isset($opts['user-id']) ? (int) $opts['user-id'] : 0;

if (!$listOnly && !$apply) {
    echo "Usage: php migrate_legacy_vrm_users.php --list | --apply [--user-id=N]\n";
    exit(0);
}

$users = vrm_detect_legacy_users_without_rbac();
if ($singleUser > 0) {
    $users = array_values(array_filter($users, static fn($u) => (int) $u['user_id'] === $singleUser));
}

if ($listOnly) {
    echo json_encode($users, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    echo 'Total: ' . count($users) . "\n";
    exit(0);
}

$createdBy = 1;
$migrated = 0;
foreach ($users as $u) {
    $uid = (int) $u['user_id'];
    $suggestion = $u['suggested_assignment'] ?? null;
    if (!$suggestion || ($suggestion['scope_type'] ?? '') === 'GLOBAL') {
        echo "SKIP user {$uid} ({$u['name']}): requires manual GLOBAL assignment — {$suggestion['note']}\n";
        continue;
    }
    if (vrm_migrate_user_to_rbac_assignment($uid, $suggestion, $createdBy)) {
        echo "MIGRATED user {$uid} ({$u['name']}) → {$suggestion['role']} TEAM {$suggestion['team_id']}\n";
        $migrated++;
    } else {
        echo "SKIP user {$uid}: already has assignment or insert failed\n";
    }
}

echo "Done. Migrated: {$migrated}\n";
