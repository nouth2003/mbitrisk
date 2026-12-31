<?php

declare(strict_types=1);

/**
 * Pre-Phase-5 Readiness verification.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/pre_phase5_readiness_test.php
 *
 * Verifies:
 *   - the 5 recovered accounts (exact ids/usernames, no duplicates, change_password)
 *   - identity references resolve (stakeholders + audit trail)
 *   - RBAC resolution path runs for recovered accounts (deterministic)
 *   - cleanup safety: no broad/wildcard destructive patterns in Phase 1-4 tests
 *   - migration safety: no destructive statements in migrations 126-129
 *   - zero test residue
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';

function pr_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$root = dirname(__DIR__);
$db = db_open();

// ---------------------------------------------------------------------------
// 1. Recovered accounts (exact ids).
// ---------------------------------------------------------------------------
$accounts = [
    113 => 'huongnt56',
    991006 => 'hoaivt',
    991008 => 'huongtm1',
    991020 => 'haidv3',
    991021 => 'honglv.ho',
];

foreach ($accounts as $uid => $username) {
    $stmt = $db->prepare('SELECT value, username, change_password, role_id FROM `user` WHERE value = :id');
    $stmt->execute([':id' => $uid]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    pr_assert($row !== false, "account: user {$uid} ({$username}) exists");
    pr_assert($row['username'] === $username, "account: user {$uid} username matches exactly");
    pr_assert((int) $row['change_password'] === 1, "account: user {$uid} change_password = 1 (ADMIN RESET REQUIRED)");
}

// No duplicate usernames.
foreach ($accounts as $uid => $username) {
    $stmt = $db->prepare('SELECT COUNT(*) FROM `user` WHERE username = :u');
    $stmt->execute([':u' => $username]);
    pr_assert((int) $stmt->fetchColumn() === 1, "account: no duplicate username {$username}");
}

// ---------------------------------------------------------------------------
// 2. Identity references resolve to the reconstructed accounts.
// ---------------------------------------------------------------------------
$ids = array_keys($accounts);
$in = implode(',', $ids);
$stakeholderRefs = (int) $db->query("SELECT COUNT(*) FROM risk_to_additional_stakeholder WHERE user_id IN ($in)")->fetchColumn();
$auditRefs = (int) $db->query("SELECT COUNT(*) FROM audit_log WHERE user_id IN ($in)")->fetchColumn();
pr_assert($stakeholderRefs > 0, "identity: {$stakeholderRefs} stakeholder references resolve");
pr_assert($auditRefs > 0, "identity: {$auditRefs} historical audit entries resolve (not rewritten)");

// ---------------------------------------------------------------------------
// 3. RBAC resolution path is deterministic for recovered accounts.
//    Current reconstructed state: role_id=0, no role_scopes → effective set empty.
//    This is the UNKNOWN state; admin must confirm the original roles.
// ---------------------------------------------------------------------------
foreach ($ids as $uid) {
    $set = rbac_unified_permission_set((int) $uid);
    pr_assert(is_array($set), "rbac: permission set resolves for user {$uid}");
}
$noPermUser = 113;
pr_assert(rbac_can($noPermUser, 'project.finding.view') === false, "rbac: recovered user has no unverified permissions (UNKNOWN role)");
pr_assert(rbac_can_access_scope($noPermUser, ['center_id' => 1, 'team_id' => 1]) === false, "rbac: recovered user has no scopes (UNKNOWN)");

// ---------------------------------------------------------------------------
// 4. Cleanup safety — Phase 1-4 test files must not use broad/wildcard cleanup
//    against identity tables.
// ---------------------------------------------------------------------------
$testFiles = [
    $root . '/tests/project_security_phase1_test.php',
    $root . '/tests/security_intake_phase2_test.php',
    $root . '/tests/security_assessment_phase3_test.php',
    $root . '/tests/hardening_phase1to3_test.php',
    $root . '/tests/findings_remediation_phase4_test.php',
];
foreach ($testFiles as $file) {
    $content = (string) file_get_contents($file);
    $forbidden = preg_match('/DELETE FROM [`"]?(user|role_scopes|roles|permissions)[`"]?\s+WHERE\s+[^\n]*LIKE/i', $content);
    pr_assert($forbidden === 0, "cleanup: no wildcard identity cleanup in " . basename($file));
    // Ensure user/role_scopes deletes use exact-id predicates.
    $badUserDelete = preg_match('/DELETE FROM [`"]?user[`"]?\s+WHERE\s+username/i', $content);
    pr_assert($badUserDelete === 0, "cleanup: no username-based user delete in " . basename($file));
}

// ---------------------------------------------------------------------------
// 5. Migration safety — migrations 126-129 have no destructive statements.
// ---------------------------------------------------------------------------
$migrations = glob($root . '/database/migrations/12[6-9]_*.sql');
pr_assert(count($migrations) >= 4, 'migration: 126-129 present');
foreach ($migrations as $file) {
    $content = (string) file_get_contents($file);
    foreach (['DELETE FROM', 'TRUNCATE', 'DROP TABLE', 'DROP DATABASE'] as $bad) {
        // Ignore the read-only verification SELECT ... LIKE occurrences.
        pr_assert(stripos($content, $bad) === false, "migration: no {$bad} in " . basename($file));
    }
}

// ---------------------------------------------------------------------------
// 6. Zero test residue.
// ---------------------------------------------------------------------------
pr_assert((int) $db->query('SELECT COUNT(*) FROM projects')->fetchColumn() === 0, 'residue: no projects');
pr_assert((int) $db->query('SELECT COUNT(*) FROM project_findings')->fetchColumn() === 0, 'residue: no findings');
pr_assert((int) $db->query('SELECT COUNT(*) FROM project_assessment_to_risks')->fetchColumn() === 0, 'residue: no assessment risk links');

db_close($db);
fwrite(STDOUT, "\nPRE-PHASE-5 READINESS TEST: PASS (operational recovery still required for the 5 accounts)\n");
exit(0);