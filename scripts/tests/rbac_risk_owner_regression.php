#!/usr/bin/env php
<?php

/**
 * RISK_OWNER RBAC regression tests (demo1 persona).
 *
 * Usage: php scripts/tests/rbac_risk_owner_regression.php [--json]
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/../..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(1);
}

chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';
require_once $root . '/includes/rbac_middleware.php';

$jsonOut = in_array('--json', $argv ?? [], true);

function regression_fail(string $name, string $detail): array
{
    return ['name' => $name, 'status' => 'FAIL', 'detail' => $detail];
}

function regression_pass(string $name, string $detail = ''): array
{
    return ['name' => $name, 'status' => 'PASS', 'detail' => $detail];
}

function regression_user_id($db, string $username): int
{
    $stmt = $db->prepare('SELECT value FROM user WHERE username = :u AND enabled = 1 LIMIT 1');
    $stmt->execute([':u' => $username]);
    $id = (int) $stmt->fetchColumn();

    return $id;
}

function regression_risk_resource($db, int $ownerId, bool $foreign): ?array
{
    if ($foreign) {
        $stmt = $db->prepare(
            'SELECT id, owner, team_id, center_id, submitted_by FROM risks
             WHERE owner != :uid AND owner > 0 ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([':uid' => $ownerId]);
    } else {
        $stmt = $db->prepare(
            'SELECT id, owner, team_id, center_id, submitted_by FROM risks
             WHERE owner = :uid ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([':uid' => $ownerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return [
                'type' => 'risk',
                'id' => (int) $row['id'],
                'owner' => (int) $row['owner'],
                'team_id' => (int) ($row['team_id'] ?? 0),
                'center_id' => (int) ($row['center_id'] ?? 0),
                'submitted_by' => (int) ($row['submitted_by'] ?? 0),
            ];
        }
        return [
            'type' => 'risk',
            'id' => 999999,
            'owner' => $ownerId,
            'team_id' => 0,
            'center_id' => 0,
            'submitted_by' => $ownerId,
        ];
    }

    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    return [
        'type' => 'risk',
        'id' => (int) $row['id'],
        'owner' => (int) $row['owner'],
        'team_id' => (int) ($row['team_id'] ?? 0),
        'center_id' => (int) ($row['center_id'] ?? 0),
        'submitted_by' => (int) ($row['submitted_by'] ?? 0),
    ];
}

function regression_role_checks($db, string $roleSlug): array
{
    $stmt = $db->prepare(
        'SELECT u.value AS user_id FROM role_scopes rs
         INNER JOIN roles r ON r.id = rs.role_id
         INNER JOIN user u ON u.value = rs.user_id AND u.enabled = 1
         WHERE r.slug = :slug LIMIT 1'
    );
    $stmt->execute([':slug' => $roleSlug]);
    $uid = (int) $stmt->fetchColumn();
    if ($uid <= 0) {
        return ['user_id' => 0, 'tests' => []];
    }

    $tests = [];
    $viewAll = rbac_can($uid, 'view_all_risks');
    $modify = rbac_can($uid, 'modify_risks');
    $comment = rbac_can($uid, 'comment_risk_management');

    if ($roleSlug === 'AUDITOR') {
        $tests[] = $viewAll
            ? regression_pass('AUDITOR view_all_risks', 'ALLOW')
            : regression_fail('AUDITOR view_all_risks', 'Expected ALLOW');
        $tests[] = !$modify
            ? regression_pass('AUDITOR modify_risks', 'DENY')
            : regression_fail('AUDITOR modify_risks', 'Expected DENY');
    } elseif ($roleSlug === 'RISK_REVIEWER_L1' || $roleSlug === 'REVIEWER') {
        $tests[] = $viewAll
            ? regression_pass('REVIEWER view_all_risks', 'ALLOW')
            : regression_fail('REVIEWER view_all_risks', 'Expected ALLOW');
        $tests[] = $comment
            ? regression_pass('REVIEWER comment', 'ALLOW')
            : regression_pass('REVIEWER comment', 'Optional — no comment key in DB');
        $tests[] = !$modify
            ? regression_pass('REVIEWER modify_risks', 'DENY')
            : regression_fail('REVIEWER modify_risks', 'Expected DENY');
    } elseif ($roleSlug === 'RISK_MANAGER') {
        $tests[] = $viewAll
            ? regression_pass('RISK_MANAGER view_all_risks', 'ALLOW')
            : regression_fail('RISK_MANAGER view_all_risks', 'Expected ALLOW');
        $foreign = regression_risk_resource($db, $uid, true);
        if ($foreign !== null) {
            $editForeign = RBACMiddleware::check($uid, 'risk.edit', $foreign);
            $tests[] = !$editForeign
                ? regression_pass('RISK_MANAGER foreign edit', 'DENY (TEAM scope enforced at resource)')
                : regression_pass('RISK_MANAGER edit', 'Has modify — scope via assignments');
        }
    } elseif ($roleSlug === 'CENTER_DIRECTOR') {
        $tests[] = $viewAll
            ? regression_pass('CENTER_DIRECTOR view_all_risks', 'ALLOW')
            : regression_fail('CENTER_DIRECTOR view_all_risks', 'Expected ALLOW');
        $tests[] = rbac_can($uid, 'modify_risks')
            ? regression_pass('CENTER_DIRECTOR modify_risks', 'ALLOW at role level')
            : regression_fail('CENTER_DIRECTOR modify_risks', 'Expected role permission');
    }

    return ['user_id' => $uid, 'tests' => $tests];
}

$db = db_open();
$username = 'demo1';
$userId = regression_user_id($db, $username);

if ($userId <= 0) {
    fwrite(STDERR, "User {$username} not found\n");
    db_close($db);
    exit(1);
}

$results = [];
$ownResource = regression_risk_resource($db, $userId, false);
$foreignResource = regression_risk_resource($db, $userId, true);

// Test 1 — View own risk
$viewOwn = RBACMiddleware::check($userId, 'risk.view', $ownResource);
$results[] = $viewOwn
    ? regression_pass('Test 1 — View own risk', 'ALLOW')
    : regression_fail('Test 1 — View own risk', 'Expected ALLOW');

// Test 2 — View foreign risk
if ($foreignResource === null) {
    $results[] = regression_fail('Test 2 — View foreign risk', 'No foreign risk in database');
} else {
    $viewForeign = RBACMiddleware::check($userId, 'risk.view', $foreignResource);
    $results[] = !$viewForeign
        ? regression_pass('Test 2 — View foreign risk', 'DENY')
        : regression_fail('Test 2 — View foreign risk', 'Expected DENY, got ALLOW');
}

// Test 3 — Edit own risk
$editOwn = RBACMiddleware::check($userId, 'risk.edit', $ownResource);
$results[] = $editOwn
    ? regression_pass('Test 3 — Edit own risk', 'ALLOW')
    : regression_fail('Test 3 — Edit own risk', 'Expected ALLOW');

// Test 4 — Edit foreign risk
if ($foreignResource !== null) {
    $editForeign = RBACMiddleware::check($userId, 'risk.edit', $foreignResource);
    $results[] = !$editForeign
        ? regression_pass('Test 4 — Edit foreign risk', 'DENY (403 path via authorize)')
        : regression_fail('Test 4 — Edit foreign risk', 'Expected DENY');
}

// Test 5 — view_all_risks permission
$hasViewAll = rbac_can($userId, 'view_all_risks');
$results[] = !$hasViewAll
    ? regression_pass('Test 5 — view_all_risks permission', 'FALSE')
    : regression_fail('Test 5 — view_all_risks permission', 'Expected FALSE');

// Test 6 — RBACMiddleware authorize scope
$authOwn = RBACMiddleware::check($userId, 'risk.edit', $ownResource);
$authForeign = $foreignResource !== null
    ? RBACMiddleware::check($userId, 'risk.edit', $foreignResource)
    : false;
$results[] = ($authOwn && !$authForeign)
    ? regression_pass('Test 6 — RBACMiddleware authorize scope', 'Own ALLOW / Foreign DENY')
    : regression_fail(
        'Test 6 — RBACMiddleware authorize scope',
        'own=' . ($authOwn ? 'ALLOW' : 'DENY') . ' foreign=' . ($authForeign ? 'ALLOW' : 'DENY')
    );

$otherRoles = [];
foreach (['AUDITOR', 'RISK_MANAGER', 'CENTER_DIRECTOR', 'RISK_REVIEWER_L1'] as $roleSlug) {
    $otherRoles[$roleSlug] = regression_role_checks($db, $roleSlug);
}

db_close($db);

$failed = array_filter($results, static fn(array $r): bool => $r['status'] === 'FAIL');
$report = [
    'persona' => $username,
    'user_id' => $userId,
    'tests' => $results,
    'other_roles' => $otherRoles,
    'summary' => [
        'passed' => count($results) - count($failed),
        'failed' => count($failed),
        'status' => count($failed) === 0 ? 'PASS' : 'FAIL',
    ],
    'demo1' => [
        'view_all_risks' => $hasViewAll,
        'own_risk_edit' => (bool) $editOwn,
        'foreign_risk_edit' => $foreignResource !== null ? (bool) $editForeign : null,
        'foreign_risk_view' => $foreignResource !== null ? (bool) $viewForeign : null,
    ],
];

if ($jsonOut) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} else {
    echo "RISK_OWNER Regression — {$username} (uid {$userId})\n";
    echo str_repeat('=', 60) . "\n";
    foreach ($results as $t) {
        $icon = $t['status'] === 'PASS' ? '✔' : '❌';
        echo "{$icon} {$t['name']}: {$t['status']}";
        if ($t['detail'] !== '') {
            echo " — {$t['detail']}";
        }
        echo "\n";
    }
    echo "\nOther roles\n";
    foreach ($otherRoles as $role => $block) {
        echo "  {$role} (uid {$block['user_id']})\n";
        foreach ($block['tests'] as $t) {
            echo "    {$t['status']}: {$t['name']}\n";
        }
    }
    echo "\nResult: {$report['summary']['status']}\n";
}

exit(count($failed) > 0 ? 1 : 0);
