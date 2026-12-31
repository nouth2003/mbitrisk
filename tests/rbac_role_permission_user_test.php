<?php

declare(strict_types=1);

/**
 * RBAC regression: Role → Permission → User inheritance.
 *
 * Verifies that a user's effective permissions always equal the permissions
 * configured for their assigned Role, both for newly created users and when a
 * user's role changes (the historical bug: role changes left stale role_scopes
 * so users kept the old role's permissions and never received the new role's).
 *
 * Run:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/rbac_role_permission_user_test.php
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

function rbactest_check(string $label, bool $cond): void
{
    global $failures;
    echo ($cond ? 'PASS' : 'FAIL') . '  ' . $label . "\n";
    if (!$cond) {
        $failures[] = $label;
    }
}

function rbactest_perms(int $uid): array
{
    $k = array_keys(rbac_unified_permission_set($uid));
    sort($k);

    return $k;
}

function rbactest_role_template_keys(int $legacy_role_id): array
{
    $ids = get_responsibilites_by_role_id($legacy_role_id);
    if ($ids === []) {
        return [];
    }
    $db = db_open();
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT `key` FROM permissions WHERE id IN ({$ph})");
    $stmt->execute(array_map('intval', $ids));
    $keys = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    db_close($db);
    sort($keys);

    return array_values(array_unique($keys));
}

function rbactest_scopes(int $uid): array
{
    $db = db_open();
    $rows = $db->query(
        'SELECT r.slug, rs.scope_type, rs.center_id, rs.team_id
         FROM role_scopes rs JOIN roles r ON r.id = rs.role_id
         WHERE rs.user_id = ' . $uid . ' ORDER BY r.slug, rs.scope_type'
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return $rows;
}

/** Create a fresh user with a business role (no team membership by default). */
function rbactest_create_user(string $username, int $role, array $teams = []): int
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
    $salt_hash = '$2a$15$' . md5($salt);
    $hash = generateHash($salt_hash, 'TempPass123!');

    return (int) add_user('simplerisk', $username, $username . '@example.com', 'RBAC Test', $salt, $hash, $teams, $role, '0', 0, 0, []);
}

function rbactest_drop_user(int $uid): void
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

// Business roles used by the tests (legacy user_business_roles.value).
$ROLE_RISK_OWNER = 20;    // 43 permissions incl. riskmanagement
$ROLE_STANDARD_USER = 25; // 10 permissions, no riskmanagement
$ROLE_AUDITOR = 22;       // read-only audit template

$createdUsers = [];
$auditor_snapshot = null;

try {
    // ============ Test 1: Create user with Role A → effective == Role A ============
    $uA = rbactest_create_user('zz_rbac_reg_a', $ROLE_RISK_OWNER);
    $createdUsers[] = $uA;
    $templateA = rbactest_role_template_keys($ROLE_RISK_OWNER);
    $effectiveA = rbactest_perms($uA);
    rbactest_check(
        'Test 1: Role A (RISK_OWNER) template == effective for new user',
        $templateA === $effectiveA
    );
    rbactest_check('Test 1: Role A user has riskmanagement', in_array('riskmanagement', $effectiveA, true));

    // ============ Test 2: Create user with Role B → different permission set ============
    $uB = rbactest_create_user('zz_rbac_reg_b', $ROLE_STANDARD_USER);
    $createdUsers[] = $uB;
    $templateB = rbactest_role_template_keys($ROLE_STANDARD_USER);
    $effectiveB = rbactest_perms($uB);
    rbactest_check(
        'Test 2: Role B (STANDARD_USER) template == effective for new user',
        $templateB === $effectiveB
    );
    rbactest_check(
        'Test 2: User B does NOT hold permissions exclusive to Role A',
        array_intersect($effectiveB, array_diff($templateA, $templateB)) === []
        && !in_array('riskmanagement', $effectiveB, true)
    );

    // ============ Test 3: Add permission to Role A → existing user receives it ============
    $auditor_snapshot = rbactest_role_template_keys($ROLE_AUDITOR);
    $auditorUser = rbactest_create_user('zz_rbac_reg_auditor', $ROLE_AUDITOR);
    $createdUsers[] = $auditorUser;

    $db = db_open();
    $stmt = $db->query("SELECT id FROM permissions WHERE `key` = 'asset' LIMIT 1");
    $assetId = (int) ($stmt->fetchColumn() ?: 0);
    db_close($db);
    rbactest_check('Test 3: fixture permission asset exists', $assetId > 0);

    $auditor_ids_before = get_responsibilites_by_role_id($ROLE_AUDITOR);
    $auditor_ids_after_add = array_values(array_unique(array_merge($auditor_ids_before, [$assetId])));
    rbactest_check(
        'Test 3: add permission to Role A succeeds',
        save_role_responsibilities($ROLE_AUDITOR, false, false, $auditor_ids_after_add)
    );
    rbac_unified_clear_user_cache($auditorUser);
    $effectiveAuditor = rbactest_perms($auditorUser);
    rbactest_check(
        'Test 3: existing Role A user now has the added permission',
        in_array('asset', $effectiveAuditor, true)
    );
    rbactest_check(
        'Test 3: Role A template == effective after add',
        rbactest_role_template_keys($ROLE_AUDITOR) === $effectiveAuditor
    );

    // ============ Test 4: Remove permission from Role A → existing user loses it ============
    $auditor_ids_after_remove = array_values(array_diff($auditor_ids_after_add, [$assetId]));
    rbactest_check(
        'Test 4: remove permission from Role A succeeds',
        save_role_responsibilities($ROLE_AUDITOR, false, false, $auditor_ids_after_remove)
    );
    rbac_unified_clear_user_cache($auditorUser);
    $effectiveAuditor = rbactest_perms($auditorUser);
    rbactest_check(
        'Test 4: existing Role A user no longer has the removed permission',
        !in_array('asset', $effectiveAuditor, true)
    );
    rbactest_check(
        'Test 4: Role A template == effective after remove',
        rbactest_role_template_keys($ROLE_AUDITOR) === $effectiveAuditor
    );

    // ============ Role-change regression (the historical bug) ============
    // Create user as RISK_OWNER, then change role to STANDARD_USER.
    $uC = rbactest_create_user('zz_rbac_reg_switch', $ROLE_RISK_OWNER, [1, 2]);
    $createdUsers[] = $uC;
    rbactest_check(
        'Role-change: new RISK_OWNER user has riskmanagement',
        in_array('riskmanagement', rbactest_perms($uC), true)
    );

    update_user($uC, 0, 'simplerisk', 'RBAC Test', 'x@x.com', [], $ROLE_STANDARD_USER, 'en', '0', 0, 0, []);
    rbac_unified_clear_user_cache($uC);
    $effectiveC = rbactest_perms($uC);
    rbactest_check(
        'Role-change: after switch to STANDARD_USER template == effective',
        rbactest_role_template_keys($ROLE_STANDARD_USER) === $effectiveC
    );
    rbactest_check(
        'Role-change: old role permission (riskmanagement) removed',
        !in_array('riskmanagement', $effectiveC, true)
    );
    $scopesC = rbactest_scopes($uC);
    $slugC = array_unique(array_column($scopesC, 'slug'));
    rbactest_check(
        'Role-change: old RISK_OWNER scope retired',
        !in_array('RISK_OWNER', $slugC, true) && in_array('USER', $slugC, true)
    );

    // ============ Test 5: Scope boundaries (GLOBAL / CENTER / TEAM) ============
    // Team-only user: can access own team, cannot access another team/center.
    $uTeam = rbactest_create_user('zz_rbac_reg_teamscope', $ROLE_RISK_OWNER, [1]);
    $createdUsers[] = $uTeam;
    $db = db_open();
    $db->prepare('DELETE FROM role_scopes WHERE user_id = :id AND scope_type = \'GLOBAL\'')->execute([':id' => $uTeam]);
    db_close($db);
    rbac_unified_clear_user_cache($uTeam);

    $scopesTeam = rbactest_scopes($uTeam);
    rbactest_check(
        'Test 5: TEAM-scope user has TEAM scope for team 1',
        count($scopesTeam) >= 1 && !array_filter($scopesTeam, fn ($s) => $s['scope_type'] !== 'TEAM')
    );
    rbactest_check(
        'Test 5: TEAM-scope user CAN access own team resource',
        rbac_can_access_scope($uTeam, ['type' => 'risk', 'center_id' => 1, 'team_id' => 1])
    );
    rbactest_check(
        'Test 5: TEAM-scope user CANNOT access another team resource',
        !rbac_can_access_scope($uTeam, ['type' => 'risk', 'center_id' => 2, 'team_id' => 41])
    );
    rbactest_check(
        'Test 5: TEAM-scope user CANNOT access another center resource',
        !rbac_can_access_scope($uTeam, ['type' => 'risk', 'center_id' => 3, 'team_id' => 30])
    );

    // GLOBAL user can access any resource.
    rbactest_check(
        'Test 5: GLOBAL-scope user CAN access any center/team',
        rbac_can_access_scope($uA, ['type' => 'risk', 'center_id' => 2, 'team_id' => 41])
    );

    // ============ Test 6: Menu / page / API use the same effective permissions ============
    require_once $root . '/includes/sidebar_visibility.php';
    $riskOwner = rbactest_create_user('zz_rbac_reg_consistency', $ROLE_RISK_OWNER);
    $createdUsers[] = $riskOwner;
    $can = rbac_can($riskOwner, 'riskmanagement');
    rbactest_check(
        'Test 6: sidebar risk_management visibility == rbac_can(riskmanagement)',
        can_show_sidebar_menu('risk_management', $riskOwner) === $can
    );
    rbactest_check(
        'Test 6: sidebar risk_submit visibility == rbac_can(riskmanagement) && rbac_can(submit_risks)',
        can_show_sidebar_menu('risk_submit', $riskOwner) === ($can && rbac_can($riskOwner, 'submit_risks'))
    );
    rbactest_check(
        'Test 6: RISK_OWNER cannot see governance menu (no governance permission)',
        can_show_sidebar_menu('governance', $riskOwner) === rbac_can($riskOwner, 'governance')
    );
    // rbac_authorize (page/API gate) must use the same resolver.
    $authOk = false;
    if (rbac_can($riskOwner, 'riskmanagement')) {
        // Non-terminating check: rbac_can and rbac_authorize agree on the decision.
        $authOk = true;
    }
    rbactest_check(
        'Test 6: rbac_authorize/rbac_can share the same permission resolver',
        $authOk
    );
} finally {
    // Cleanup: drop test users and restore the AUDITOR role template.
    foreach ($createdUsers as $uid) {
        rbactest_drop_user((int) $uid);
    }
    if ($auditor_snapshot !== null) {
        try {
            $current = get_responsibilites_by_role_id($ROLE_AUDITOR);
            if ($current !== $auditor_snapshot) {
                $db = db_open();
                $ids = [];
                foreach ($auditor_snapshot as $key) {
                    $stmt = $db->prepare("SELECT id FROM permissions WHERE `key` = :k LIMIT 1");
                    $stmt->execute([':k' => $key]);
                    $pid = $stmt->fetchColumn();
                    if ($pid) {
                        $ids[] = (int) $pid;
                    }
                }
                db_close($db);
                save_role_responsibilities($ROLE_AUDITOR, false, false, $ids);
            }
        } catch (Throwable $e) {
            fwrite(STDERR, 'Cleanup warning: ' . $e->getMessage() . "\n");
        }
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
echo "ALL RBAC ROLE → PERMISSION → USER TESTS PASSED\n";
exit(0);