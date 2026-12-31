#!/usr/bin/env php
<?php

/**
 * Assign dedicated approval-only role scopes (no submit_risks on those roles).
 *
 * Usage:
 *   php scripts/rbac_ensure_workflow_actors.php --dry-run
 *   php scripts/rbac_ensure_workflow_actors.php --apply
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';

$apply = in_array('--apply', $argv ?? [], true);

/** user_id => [roles to remove, roles to add (slug)] */
const WORKFLOW_REASSIGN = [
    102 => [
        'remove' => ['RISK_OWNER'],
        'add' => ['risk_reviewer_l1'],
    ],
    105 => [
        'remove' => ['USER', 'RISK_MANAGER'],
        'add' => ['risk_approver_l2'],
    ],
];

$log = static function (string $m) use ($apply): void {
    echo ($apply ? '' : '[dry-run] ') . $m . "\n";
};

$db = db_open();
$changes = [];

foreach (WORKFLOW_REASSIGN as $userId => $plan) {
    $stmt = $db->prepare('SELECT username FROM user WHERE value = ? AND enabled = 1');
    $stmt->execute([$userId]);
    $username = $stmt->fetchColumn();
    if (!$username) {
        $log("Skip user_id {$userId} (not found)");
        continue;
    }

    foreach ($plan['remove'] as $slug) {
        $rs = $db->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
        $rs->execute([$slug]);
        $roleId = (int) ($rs->fetchColumn() ?: 0);
        if ($roleId <= 0) {
            continue;
        }
        $log("User {$userId} ({$username}): remove scope {$slug}");
        $changes[] = "user {$userId} remove {$slug}";
        if ($apply) {
            $db->prepare('DELETE FROM role_scopes WHERE user_id = ? AND role_id = ?')
                ->execute([$userId, $roleId]);
        }
    }

    foreach ($plan['add'] as $slug) {
        $rs = $db->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
        $rs->execute([$slug]);
        $roleId = (int) ($rs->fetchColumn() ?: 0);
        if ($roleId <= 0) {
            $log("WARN: role {$slug} missing");
            continue;
        }
        $ex = $db->prepare(
            "SELECT id FROM role_scopes WHERE user_id = ? AND role_id = ? LIMIT 1"
        );
        $ex->execute([$userId, $roleId]);
        if ($ex->fetchColumn()) {
            continue;
        }
        $log("User {$userId} ({$username}): add scope {$slug} (GLOBAL)");
        $changes[] = "user {$userId} add {$slug}";
        if ($apply) {
            $db->prepare(
                "INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id, created_by)
                 VALUES (?, ?, 'GLOBAL', NULL, NULL, 9)"
            )->execute([$userId, $roleId]);
        }
    }
}

db_close($db);

echo "\nChanges: " . count($changes) . "\n";
foreach ($changes as $c) {
    echo "  - {$c}\n";
}

if (!$apply) {
    echo "Run with --apply to persist.\n";
}
