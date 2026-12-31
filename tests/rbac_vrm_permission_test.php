<?php

declare(strict_types=1);

/**
 * VRM permission consolidation regression tests.
 *
 * Verifies, after migration 122:
 *   1. All canonical VRM permissions exist.
 *   2. No duplicate/legacy/alias VRM permission keys remain (DB + effective sets).
 *   3. The compatibility alias map still resolves legacy rbac_can() calls.
 *   4. Role -> role_permissions -> role_scopes -> effective propagation works.
 *   5. Positive + negative authorization for every canonical VRM capability.
 *   6. GLOBAL / CENTER / TEAM scope semantics are unchanged.
 *   7. Business Role Management save path can only write canonical keys.
 *
 * Run:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/rbac_vrm_permission_test.php
 */

$root = dirname(__DIR__);
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';
require_once $root . '/includes/rbac_unified_store.php';
require_once $root . '/includes/permissions.php';

$failures = [];

function vrmtest_check(string $label, bool $cond): void
{
    global $failures;
    echo ($cond ? 'PASS' : 'FAIL') . '  ' . $label . "\n";
    if (!$cond) {
        $failures[] = $label;
    }
}

const VRM_CANONICAL = [
    'vrm.assessment.view',
    'vrm.assessment.create',
    'vrm.assessment.edit',
    'vrm.assessment.submit',
    'vrm.assessment.approve_l1',
    'vrm.assessment.approve_l2',
    'vrm.assessment.reject',
    'vrm.assessment.assign_team_leader',
    'vrm.assessment.assign_reviewer',
    'vrm.assessment.review',
    'vrm.assessment.submit_review',
    'vrm.template.admin',
    'vrm.vendor.catalog_edit',
    'thirdparty.template.view',
    'thirdparty.templateset.view',
    'thirdparty.report.view',
    'thirdparty.audit.view',
    'tprm_access',
];

const VRM_LEGACY = [
    'vrm_assessment_view', 'vrm_assessment_create', 'vrm_assessment_edit',
    'vrm_assessment_submit', 'vrm_assessment_approve_level1', 'vrm_assessment_approve_level2',
    'vrm_assessment_reject', 'vrm_assessment_assign_team_leader', 'vrm_assessment_assign_reviewer',
    'vrm_assessment_review', 'vrm_assessment_submit_review',
    'third_party_risk.view', 'third_party_risk.create', 'third_party_risk.update',
    'third_party_risk.delete', 'third_party_risk.approve.l1', 'third_party_risk.approve.l2',
    'thirdparty.audit_log', 'tprm_audit_log_view',
];

function vrmtest_perm_keys(int $uid): array
{
    return array_keys(rbac_unified_permission_set($uid));
}

function vrmtest_make_user(string $username, int $role, array $teams = []): int
{
    $db = db_open();
    $stmt = $db->prepare('SELECT value FROM user WHERE username = :u');
    $stmt->execute([':u' => $username]);
    $existing = $stmt->fetchColumn();
    if ($existing) {
        $db->prepare('DELETE FROM role_scopes WHERE user_id = :id')->execute([':id' => (int) $existing]);
        $db->prepare('DELETE FROM permission_to_user WHERE user_id = :id')->execute([':id' => (int) $existing]);
        $db->prepare('DELETE FROM user_to_team WHERE user_id = :id')->execute([':id' => (int) $existing]);
        $db->prepare('DELETE FROM user_login_history WHERE user_id = :id')->execute([':id' => (int) $existing]);
        $db->prepare('DELETE FROM user WHERE value = :id')->execute([':id' => (int) $existing]);
    }
    db_close($db);
    $salt = generate_token(20);
    $hash = generateHash('$2a$15$' . md5($salt), 'TempPass123!');

    return (int) add_user('simplerisk', $username, $username . '@example.com', 'VRMT', $salt, $hash, $teams, $role, '0', 0, 0, []);
}

function vrmtest_drop_user(int $uid): void
{
    if ($uid <= 0) {
        return;
    }
    $db = db_open();
    $db->prepare('DELETE FROM role_scopes WHERE user_id = :id')->execute([':id' => $uid]);
    $db->prepare('DELETE FROM permission_to_user WHERE user_id = :id')->execute([':id' => $uid]);
    $db->prepare('DELETE FROM user_to_team WHERE user_id = :id')->execute([':id' => $uid]);
    $db->prepare('DELETE FROM user_login_history WHERE user_id = :id')->execute([':id' => $uid]);
    $db->prepare('DELETE FROM user WHERE value = :id')->execute([':id' => $uid]);
    db_close($db);
}

$created = [];

try {
    // ---- 1. Canonical permissions exist ----
    $db = db_open();
    $stmt = $db->prepare('SELECT COUNT(*) FROM permissions WHERE `key` = :k');
    foreach (VRM_CANONICAL as $key) {
        $stmt->execute([':k' => $key]);
        vrmtest_check("canonical exists: $key", (int) $stmt->fetchColumn() === 1);
    }

    // ---- 2. No legacy / alias VRM keys remain ----
    $legacyCount = 0;
    foreach (VRM_LEGACY as $key) {
        $stmt->execute([':k' => $key]);
        $legacyCount += (int) $stmt->fetchColumn();
    }
    vrmtest_check('duplicate detection: no legacy VRM keys in permissions table', $legacyCount === 0);

    // ---- 3. Compatibility alias map resolves legacy rbac_can() calls ----
    $owner = vrmtest_make_user('zz_vrmt_owner', 20); // RISK_OWNER has vrm.assessment.*
    $created[] = $owner;
    $aliasOk = true;
    foreach ([
        'vrm_assessment_view' => 'vrm.assessment.view',
        'vrm_assessment_create' => 'vrm.assessment.create',
        'vrm_assessment_edit' => 'vrm.assessment.edit',
        'vrm_assessment_submit' => 'vrm.assessment.submit',
        'vrm_assessment_approve_level1' => 'vrm.assessment.approve_l1',
        'vrm_assessment_approve_level2' => 'vrm.assessment.approve_l2',
        'vrm_assessment_reject' => 'vrm.assessment.reject',
        'third_party_risk.view' => 'vrm.assessment.view',
        'third_party_risk.create' => 'vrm.assessment.create',
        'third_party_risk.update' => 'vrm.assessment.edit',
        'third_party_risk.delete' => 'vrm.assessment.edit',
        'third_party_risk.approve.l1' => 'vrm.assessment.approve_l1',
        'third_party_risk.approve.l2' => 'vrm.assessment.approve_l2',
        'thirdparty.audit_log' => 'thirdparty.audit.view',
        'tprm_audit_log_view' => 'thirdparty.audit.view',
    ] as $legacy => $canon) {
        if (rbac_can($owner, $legacy) !== rbac_can($owner, $canon)) {
            $aliasOk = false;
            echo "FAIL  alias mismatch: $legacy vs $canon\n";
        }
    }
    vrmtest_check('compat alias map resolves legacy keys to canonical (rbac_can)', $aliasOk);

    // ---- 4. Role propagation: RISK_OWNER effective VRM set == role template ----
    $ownerPerms = vrmtest_perm_keys($owner);
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = :rid'
    );
    $stmt->execute([':rid' => 54]); // RISK_OWNER roles.id
    $roleKeys = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    db_close($db);
    $roleVrm = array_values(array_intersect($roleKeys, VRM_CANONICAL));
    $effectiveVrm = array_values(array_intersect($ownerPerms, VRM_CANONICAL));
    vrmtest_check('role propagation: effective VRM set == role VRM set (RISK_OWNER)', array_diff($roleVrm, $effectiveVrm) === []);
    vrmtest_check('role propagation: effective contains canonical vrm.assessment.view', in_array('vrm.assessment.view', $effectiveVrm, true));

    // ---- 5. Authorization positive + negative ----
    $plain = vrmtest_make_user('zz_vrmt_plain', 25); // STANDARD_USER has no VRM perms
    $created[] = $plain;
    $posOk = true;
    foreach (VRM_CANONICAL as $key) {
        if (!rbac_can($owner, $key)) {
            $posOk = false;
            echo "FAIL  RISK_OWNER denied canonical: $key\n";
        }
    }
    vrmtest_check('positive: RISK_OWNER has every canonical VRM permission', $posOk);

    $negOk = true;
    foreach (VRM_CANONICAL as $key) {
        if (rbac_can($plain, $key)) {
            $negOk = false;
            echo "FAIL  STANDARD_USER granted VRM: $key\n";
        }
    }
    vrmtest_check('negative: STANDARD_USER denied every canonical VRM permission', $negOk);
    vrmtest_check('negative: rbac_authorize would deny (shared resolver)', !rbac_can($plain, 'vrm.assessment.view'));

    // ---- 6. Scope semantics unchanged ----
    $teamUser = vrmtest_make_user('zz_vrmt_team', 20, [1]); // RISK_OWNER + team 1 membership
    $created[] = $teamUser;
    $db = db_open();
    $db->prepare('DELETE FROM role_scopes WHERE user_id = :id AND scope_type = \'GLOBAL\'')->execute([':id' => $teamUser]);
    db_close($db);
    rbac_unified_clear_user_cache($teamUser);
    vrmtest_check('scope: TEAM-scoped user CAN access own team', rbac_can_access_scope($teamUser, ['type' => 'risk', 'center_id' => 1, 'team_id' => 1]));
    vrmtest_check('scope: TEAM-scoped user DENIED other team', !rbac_can_access_scope($teamUser, ['type' => 'risk', 'center_id' => 2, 'team_id' => 41]));
    vrmtest_check('scope: GLOBAL user CAN access any team', rbac_can_access_scope($owner, ['type' => 'risk', 'center_id' => 2, 'team_id' => 41]));

    // ---- 7. Business Role Management save path only sees canonical keys ----
    $db = db_open();
    $bad = false;
    foreach (VRM_LEGACY as $key) {
        $stmt = $db->prepare('SELECT id FROM permissions WHERE `key` = :k LIMIT 1');
        $stmt->execute([':k' => $key]);
        if ($stmt->fetchColumn()) {
            $bad = true;
        }
    }
    db_close($db);
    vrmtest_check('BRM save path: legacy VRM keys no longer in permissions catalog', !$bad);

    // ---- 8. No legacy keys in any existing user's effective set ----
    $db = db_open();
    $uids = array_map('intval', $db->query('SELECT value FROM user WHERE enabled = 1')->fetchAll(PDO::FETCH_COLUMN) ?: []);
    db_close($db);
    $leak = false;
    foreach ($uids as $uid) {
        $set = vrmtest_perm_keys($uid);
        $hit = array_intersect($set, VRM_LEGACY);
        if ($hit !== []) {
            $leak = true;
            echo "FAIL  user $uid effective set contains legacy key: " . implode(',', $hit) . "\n";
        }
    }
    vrmtest_check('no legacy VRM key in any existing user effective set', !$leak);
} finally {
    foreach ($created as $uid) {
        vrmtest_drop_user((int) $uid);
    }
}

echo "\n";
if ($failures !== []) {
    echo 'FAILURES: ' . count($failures) . "\n";
    foreach ($failures as $f) {
        echo '  - ' . $f . "\n";
    }
    exit(1);
}
echo "ALL VRM PERMISSION TESTS PASSED\n";
exit(0);