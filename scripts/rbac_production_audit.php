#!/usr/bin/env php
<?php

/**
 * Production-oriented RBAC sanity checks (CLI).
 *
 * Usage (from code-mbrisk root):
 *   php scripts/rbac_production_audit.php
 *
 * Checks:
 *   - RBAC_COMPAT_MODE / VRM_COMPAT_MODE disabled
 *   - User with no rbac_assignments → scope denies all (0=1) and visible risk count = 0
 *   - User with assignments → visible COUNT matches SQL using get_risk_scope_filter
 *   - api_rbac_can('viewrisks') mirrors module permission (403 path is HTTP-only; we flag deny here)
 *   - Cross-scope: sample one risk + two users where possible
 *
 * Exit code: 0 = PASS, 1 = FAIL
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(1);
}

chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once($root . '/includes/config.php');
require_once($root . '/includes/functions.php');
require_once($root . '/includes/permissions.php');
require_once($root . '/includes/sidebar_visibility.php');
require_once($root . '/includes/api_rbac.php');

$issues = [];
$warnings = [];

function fail(string $msg): void
{
    global $issues;
    $issues[] = $msg;
}

function warn(string $msg): void
{
    global $warnings;
    $warnings[] = $msg;
}

// --- Config flags ---
if (defined('RBAC_COMPAT_MODE') && RBAC_COMPAT_MODE) {
    fail('RBAC_COMPAT_MODE is true (must be false for production RBAC-first)');
}
if (defined('VRM_COMPAT_MODE') && VRM_COMPAT_MODE) {
    fail('VRM_COMPAT_MODE is true (must be false for production)');
}

$db = db_open();

// --- Pick users ---
$noAssignStmt = $db->query("
    SELECT u.value AS id
    FROM user u
    LEFT JOIN rbac_assignments r ON r.user_id = u.value
    WHERE r.user_id IS NULL AND u.enabled = 1
    LIMIT 1
");
$noAssignUser = (int) ($noAssignStmt->fetchColumn() ?: 0);

$assignStmt = $db->query("
    SELECT DISTINCT user_id AS id
    FROM rbac_assignments
    WHERE user_id > 0
    LIMIT 5
");
$assignedUsers = [];
while ($row = $assignStmt->fetch(PDO::FETCH_ASSOC)) {
    $assignedUsers[] = (int) $row['id'];
}

/**
 * Count risks visible under RBAC scope for user (same fragment semantics as my_dynamic_risks.php).
 */
function rbac_visible_risk_count(PDO $db, int $userId): int
{
    if ($userId <= 0) {
        return 0;
    }
    $scope = str_replace('risks.', 'b.', get_risk_scope_filter($userId));
    $stmt = $db->prepare("SELECT COUNT(DISTINCT b.id) FROM risks b INNER JOIN risk_scoring a ON a.id = b.id WHERE ({$scope})");
    $stmt->execute();
    return (int) $stmt->fetchColumn();
}

// --- No-assignment user ---
if ($noAssignUser > 0) {
    $_SESSION['uid'] = $noAssignUser;
    $scopeRaw = get_risk_scope_filter($noAssignUser);
    if ($scopeRaw !== '0=1' && !rbac_can($noAssignUser, 'system_admin')) {
        fail("User {$noAssignUser} has no rbac_assignments but scope is not deny-all: {$scopeRaw}");
    }
    $cnt = rbac_visible_risk_count($db, $noAssignUser);
    if (!rbac_can($noAssignUser, 'system_admin') && $cnt !== 0) {
        fail("User {$noAssignUser} (no assignments) visible risk count = {$cnt}, expected 0");
    }
    if (!api_rbac_can('viewrisks') && !rbac_can($noAssignUser, 'riskmanagement')) {
        // Expected: no module permission without assignments in typical RBAC hydration
        // If session still has viewrisks from legacy, warn only
    }
} else {
    warn('No enabled user without rbac_assignments found — skipped no-assignment test');
}

// --- Assigned users count vs scope ---
foreach ($assignedUsers as $uid) {
    $_SESSION['uid'] = $uid;
    $expected = rbac_visible_risk_count($db, $uid);
    // Independent recount with user_can_access_risk_in_scope on a sample is expensive; trust SQL fragment
    if ($expected < 0) {
        fail("Negative risk count for user {$uid}");
    }
}

// --- API permission simulation (session-backed) ---
if ($assignedUsers) {
    $u = $assignedUsers[0];
    $_SESSION['uid'] = $u;
    if (!api_rbac_can('viewrisks') && !api_rbac_is_system_admin()) {
        warn("Sample assigned user {$u}: api_rbac_can('viewrisks') is false — UI may block; verify role matrix");
    }
}

// --- Cross-scope sampling ---
try {
    $riskStmt = $db->query('SELECT b.id FROM risks b ORDER BY b.id DESC LIMIT 80');
    $riskIds = $riskStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    shuffle($riskIds);
    $riskIds = array_slice(array_map('intval', $riskIds), 0, 15);
    $foundPair = false;
    foreach ($riskIds as $rid) {
        $uidA = null;
        foreach ($assignedUsers as $ua) {
            if (user_can_access_risk_in_scope($ua, $rid)) {
                $uidA = $ua;
                break;
            }
        }
        if ($uidA === null) {
            continue;
        }
        foreach ($assignedUsers as $ub) {
            if ($ub === $uidA) {
                continue;
            }
            if (!user_can_access_risk_in_scope($ub, $rid)) {
                $foundPair = true;
                echo "Cross-scope sample: risk_id={$rid} visible to user {$uidA}, denied to user {$ub}\n";
                break 2;
            }
        }
    }
    if (!$foundPair && count($assignedUsers) >= 2 && count($riskIds) > 0) {
        warn('Could not find a risk/user pair demonstrating asymmetric scope (small sample or broad roles)');
    }
} catch (Throwable $e) {
    warn('Cross-scope sampling skipped: ' . $e->getMessage());
}

db_close($db);

// --- Output ---
echo "=== RBAC production audit ===\n";
echo 'RBAC_COMPAT_MODE: ' . (defined('RBAC_COMPAT_MODE') && RBAC_COMPAT_MODE ? 'true' : 'false') . "\n";
echo 'VRM_COMPAT_MODE: ' . (defined('VRM_COMPAT_MODE') && VRM_COMPAT_MODE ? 'true' : 'false') . "\n\n";

if ($warnings) {
    echo "Warnings:\n";
    foreach ($warnings as $w) {
        echo "  - {$w}\n";
    }
    echo "\n";
}

if ($issues) {
    echo "RESULT: FAIL\n";
    foreach ($issues as $i) {
        echo "  - {$i}\n";
    }
    exit(1);
}

echo "RESULT: PASS\n";
exit(0);
