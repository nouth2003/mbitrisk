#!/usr/bin/env php
<?php

/**
 * AUDITOR read-access regression (cmc1) — list, detail, edit, delete, foreign risk.
 *
 * Usage: php scripts/tests/rbac_auditor_detail_regression.php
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
require_once $root . '/includes/sidebar_visibility.php';

$username = 'cmc1';
$expectedUid = 122;
$sampleCode = 'DATA-5352';
$failures = [];
$passes = [];

$db = db_open();
$stmt = $db->prepare('SELECT value FROM user WHERE username = :u LIMIT 1');
$stmt->execute([':u' => $username]);
$userId = (int) $stmt->fetchColumn();

if ($userId !== $expectedUid) {
    fwrite(STDERR, "Expected uid {$expectedUid}, got {$userId}\n");
    exit(1);
}

$roleSlug = $db->query(
    "SELECT r.slug FROM role_scopes rs
     INNER JOIN roles r ON r.id = rs.role_id
     WHERE rs.user_id = {$userId} LIMIT 1"
)->fetchColumn();
if (strtoupper((string) $roleSlug) !== 'AUDITOR') {
    $failures[] = "Precondition: expected AUDITOR role, got " . ($roleSlug ?: 'none');
}

$sample = $db->prepare('SELECT id, owner, team_id, center_id, submitted_by, risk_code FROM risks WHERE risk_code = :c LIMIT 1');
$sample->execute([':c' => $sampleCode]);
$sample = $sample->fetch(PDO::FETCH_ASSOC) ?: $db->query(
    'SELECT id, owner, team_id, center_id, submitted_by, risk_code FROM risks WHERE status != "Closed" ORDER BY id DESC LIMIT 1'
)->fetch(PDO::FETCH_ASSOC);

db_close($db);

if (!$sample) {
    fwrite(STDERR, "No sample risk found\n");
    exit(1);
}

$resource = [
    'type' => 'risk',
    'id' => (int) $sample['id'],
    'owner' => (int) ($sample['owner'] ?? 0),
    'team_id' => (int) ($sample['team_id'] ?? 0),
    'center_id' => (int) ($sample['center_id'] ?? 0),
    'submitted_by' => (int) ($sample['submitted_by'] ?? 0),
];

// Test 1 — risk list
if (can_show_sidebar_menu('my_reporting', $userId) && get_risk_scope_filter($userId) === '1=1') {
    $passes[] = 'Test 1: Risk list PASS';
} else {
    $failures[] = 'Test 1: Risk list expected PASS';
}

// Test 2 — risk detail (middleware capability path)
$viewEval = rbac_middleware_evaluate($userId, 'risk.view', $resource);
if ($viewEval['allowed'] ?? false) {
    $passes[] = 'Test 2: Risk detail (' . ($sample['risk_code'] ?? 'sample') . ') PASS';
} else {
    $failures[] = 'Test 2: Risk detail expected PASS — ' . ($viewEval['reason'] ?? 'denied');
}

// Test 3 — edit DENY
$editEval = rbac_middleware_evaluate($userId, 'risk.edit', $resource);
if (!($editEval['allowed'] ?? false)) {
    $passes[] = 'Test 3: Edit 403 DENY PASS';
} else {
    $failures[] = 'Test 3: Edit expected DENY';
}

// Test 4 — delete DENY
if (!rbac_can($userId, 'delete_risks') && !rbac_can($userId, 'modify_risks')) {
    $passes[] = 'Test 4: Delete DENY PASS';
} else {
    $failures[] = 'Test 4: Delete expected DENY';
}

// Test 5 — foreign risk (owner != cmc1) still viewable (GLOBAL)
if ((int) ($sample['owner'] ?? 0) !== $userId && ($viewEval['allowed'] ?? false)) {
    $passes[] = 'Test 5: Foreign risk GLOBAL view PASS';
} elseif ((int) ($sample['owner'] ?? 0) === $userId) {
    $passes[] = 'Test 5: Foreign risk skipped (sample is owned by user; view still PASS)';
} else {
    $failures[] = 'Test 5: AUDITOR should view foreign risk (GLOBAL)';
}

// Test 6 — api_guard_risk_view module pre-check (read APIs on detail page)
require_once $root . '/includes/api_rbac_guards.php';
if (rbac_core_can_risk_view($userId)) {
    $passes[] = 'Test 6: api_guard_risk_view capability pre-check PASS';
} else {
    $failures[] = 'Test 6: api_guard_risk_view expected rbac_core_can_risk_view ALLOW';
}

echo "RBAC AUDITOR detail regression ({$username}, uid={$userId})\n";
echo str_repeat('=', 55) . "\n";
foreach ($passes as $p) {
    echo "  ✔ {$p}\n";
}
foreach ($failures as $f) {
    echo "  ✘ {$f}\n";
}
echo str_repeat('=', 55) . "\n";
echo count($passes) . ' passed, ' . count($failures) . " failed\n";

exit($failures === [] ? 0 : 1);
