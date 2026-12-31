#!/usr/bin/env php
<?php

/**
 * Read-only regression checks for AUDITOR user cmc1.
 *
 * Usage: php scripts/tests/rbac_auditor_cmc1_regression.php
 *
 * Exit 0 = all expectations met, 1 = failure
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
require_once $root . '/includes/permissions.php';
require_once $root . '/includes/rbac_unified.php';
require_once $root . '/includes/rbac_scope.php';
require_once $root . '/includes/rbac_core.php';
require_once $root . '/includes/rbac_middleware.php';
require_once $root . '/includes/api_rbac.php';
require_once $root . '/includes/sidebar_visibility.php';

$username = 'cmc1';
$failures = [];
$passes = [];

$db = db_open();
$stmt = $db->prepare('SELECT value FROM user WHERE username = :u LIMIT 1');
$stmt->execute([':u' => $username]);
$userId = (int) $stmt->fetchColumn();
if ($userId <= 0) {
    fwrite(STDERR, "User {$username} not found\n");
    exit(1);
}

$sample = $db->query(
    'SELECT id, owner, team_id, center_id, submitted_by FROM risks WHERE status != "Closed" ORDER BY id DESC LIMIT 1'
)->fetch(PDO::FETCH_ASSOC);
db_close($db);

// Test 1 — risk list (reporting index path)
$listOk = can_show_sidebar_menu('my_reporting', $userId)
    && get_risk_scope_filter($userId) !== '0=1';
if ($listOk) {
    $passes[] = 'Test 1: Risk list path ALLOW';
} else {
    $failures[] = 'Test 1: Risk list path expected PASS';
}

// Test 2 — open risk detail (capability RBAC: risk.view + scope)
$viewEval = $sample
    ? rbac_middleware_evaluate($userId, 'risk.view', [
        'type' => 'risk',
        'id' => (int) $sample['id'],
        'owner' => (int) ($sample['owner'] ?? 0),
        'team_id' => (int) ($sample['team_id'] ?? 0),
        'center_id' => (int) ($sample['center_id'] ?? 0),
        'submitted_by' => (int) ($sample['submitted_by'] ?? 0),
    ])
    : ['allowed' => false];
$detailOk = (bool) ($viewEval['allowed'] ?? false);
if ($detailOk) {
    $passes[] = 'Test 2: Risk detail expected PASS — PASS';
} else {
    $reason = $viewEval['reason'] ?? 'denied';
    $failures[] = "Test 2: Risk detail expected PASS — FAIL ({$reason})";
}

// Test 3 — edit risk
$editEval = $sample
    ? rbac_middleware_evaluate($userId, 'risk.edit', [
        'type' => 'risk',
        'id' => (int) $sample['id'],
        'owner' => (int) ($sample['owner'] ?? 0),
        'team_id' => (int) ($sample['team_id'] ?? 0),
        'center_id' => (int) ($sample['center_id'] ?? 0),
        'submitted_by' => (int) ($sample['submitted_by'] ?? 0),
    ])
    : ['allowed' => true];
if (!($editEval['allowed'] ?? false)) {
    $passes[] = 'Test 3: Edit risk DENY (403) — PASS';
} else {
    $failures[] = 'Test 3: Edit risk expected DENY — FAIL (allowed)';
}

// Test 4 — delete risk
if (!rbac_can($userId, 'delete_risks') && !rbac_can($userId, 'modify_risks')) {
    $passes[] = 'Test 4: Delete risk DENY — PASS';
} else {
    $failures[] = 'Test 4: Delete risk expected DENY — FAIL (has delete/modify permission)';
}

echo "RBAC AUDITOR cmc1 regression\n";
echo str_repeat('=', 50) . "\n";
foreach ($passes as $p) {
    echo "  ✔ {$p}\n";
}
foreach ($failures as $f) {
    echo "  ✘ {$f}\n";
}
echo str_repeat('=', 50) . "\n";
echo count($passes) . ' passed, ' . count($failures) . " failed\n";

exit($failures === [] ? 0 : 1);
