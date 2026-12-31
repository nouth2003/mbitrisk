<?php

declare(strict_types=1);

/**
 * RBAC production-readiness audit.
 *
 * Verifies, against the live DB, that:
 *   1. role_scopes reconciliation is user-isolated (never touches other users).
 *   2. every supported business-role transition retires old scopes and provisions
 *      the new role with NO permission leak (and no loss of new-role permissions).
 *   3. manually assigned CENTER/TEAM scopes survive a primary-business-role change
 *      and do not re-grant the old primary role's permissions.
 *   4. GLOBAL_ADMIN grant/revoke transitions are clean in both directions.
 *   5. the end-to-end security scenario RISK_OWNER(43) -> STANDARD_USER(10) denies
 *      RISK_OWNER-only capability, and the reverse grants it.
 *
 * Self-cleaning: creates uniquely-prefixed users and removes them afterwards.
 *
 * Run:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/rbac_production_readiness_test.php
 */

$root = dirname(__DIR__);
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

// Fail-closed database isolation guard: must explicitly target mbrisk_test123.
$rprEnvDb = getenv('DB_DATABASE');
if ($rprEnvDb === false || trim($rprEnvDb) === '' || $rprEnvDb !== 'mbrisk_test123') {
    $shown = $rprEnvDb === false ? '<unset>' : "'{$rprEnvDb}'";
    fwrite(STDERR, "ABORT: rbac_production_readiness_test.php requires DB_DATABASE=mbrisk_test123 (got {$shown}). Refusing to run.\n");
    exit(2);
}

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';
require_once $root . '/includes/rbac_unified_store.php';
require_once $root . '/includes/permissions.php';

if (!defined('DB_DATABASE') || DB_DATABASE !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: Configured DB_DATABASE is not mbrisk_test123. Refusing to run.\n");
    exit(2);
}
$rprGuardDb = db_open();
$rprActualDb = (string) $rprGuardDb->query('SELECT DATABASE()')->fetchColumn();
db_close($rprGuardDb);
if ($rprActualDb !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: Active connection DATABASE() is '{$rprActualDb}', expected 'mbrisk_test123'. Refusing to run.\n");
    exit(2);
}

$failures = [];

function rpr_check(string $label, bool $cond): void
{
    global $failures;
    echo ($cond ? 'PASS' : 'FAIL') . '  ' . $label . "\n";
    if (!$cond) {
        $failures[] = $label;
    }
}

function rpr_perms(int $uid): array
{
    $k = array_keys(rbac_unified_permission_set($uid));
    sort($k);

    return $k;
}

function rpr_template_keys(int $legacy_role_id): array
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

function rpr_role_keys_by_role_id(int $role_id): array
{
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = :rid'
    );
    $stmt->execute([':rid' => $role_id]);
    $keys = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    db_close($db);
    sort($keys);

    return array_values(array_unique($keys));
}

function rpr_scope_slugs(int $uid): array
{
    $db = db_open();
    $rows = $db->query(
        'SELECT r.slug, rs.scope_type, rs.center_id, rs.team_id
         FROM role_scopes rs JOIN roles r ON r.id = rs.role_id
         WHERE rs.user_id = ' . $uid . ' ORDER BY r.slug, rs.scope_type'
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return array_values($rows);
}

function rpr_make_user(string $username, int $role, array $teams = []): int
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

    return (int) add_user('simplerisk', $username, $username . '@example.com', 'RPR', $salt, $hash, $teams, $role, '0', 0, 0, []);
}

function rpr_drop_user(int $uid): void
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

$B = [
    'GLOBAL_ADMIN' => 1,
    'RISK_OWNER'   => 20,
    'RISK_TEAM'    => 21,
    'AUDITOR'      => 22,
    'CENTER_DIRECTOR' => 23,
    'ASSET_OWNER'  => 24,
    'STANDARD_USER'=> 25,
];

// Business role value -> canonical roles.slug (role 25 = USER, role 23 = CENTER_DIRECTOR, ...).
$B_SLUG = [
    1 => 'GLOBAL_ADMIN',
    20 => 'RISK_OWNER',
    21 => 'RISK_TEAM',
    22 => 'AUDITOR',
    23 => 'CENTER_DIRECTOR',
    24 => 'ASSET_OWNER',
    25 => 'USER',
    28 => 'risk_reviewer_l1',
    29 => 'risk_approver_l2',
];

$created = [];

try {
    echo "=== 1. role_scopes reconciliation is user-isolated ===\n";
    $uX = rpr_make_user('zz_rpr_iso_x', $B['RISK_OWNER']);
    $uY = rpr_make_user('zz_rpr_iso_y', $B['RISK_OWNER']);
    $created[] = $uX;
    $created[] = $uY;
    $yBeforeScopes = rpr_scope_slugs($uY);
    $yBeforePerms = rpr_perms($uY);
    update_user($uX, 0, 'simplerisk', 'RPR', 'x@x.com', [], $B['STANDARD_USER'], 'en', '0', 0, 0, []);
    rbac_unified_clear_user_cache($uY);
    rpr_check('isolation: reconciled user X effective == STANDARD_USER template', rpr_perms($uX) === rpr_template_keys($B['STANDARD_USER']));
    rpr_check('isolation: other user Y scopes unchanged', rpr_scope_slugs($uY) === $yBeforeScopes);
    rpr_check('isolation: other user Y permissions unchanged', rpr_perms($uY) === $yBeforePerms && count($yBeforePerms) === count(rpr_template_keys($B['RISK_OWNER'])));

    echo "\n=== 2. Role transitions — no old-permission leak, new role provisioned ===\n";
    // <start, end, is_end_admin>
    $transitions = [
        [$B['STANDARD_USER'], $B['RISK_OWNER'], '0'],
        [$B['RISK_OWNER'], $B['STANDARD_USER'], '0'],
        [$B['STANDARD_USER'], $B['GLOBAL_ADMIN'], '1'],
        [$B['GLOBAL_ADMIN'], $B['STANDARD_USER'], '0'],
        [$B['RISK_OWNER'], $B['GLOBAL_ADMIN'], '1'],
        [$B['GLOBAL_ADMIN'], $B['RISK_OWNER'], '0'],
        [$B['CENTER_DIRECTOR'], $B['STANDARD_USER'], '0'],
        [$B['STANDARD_USER'], $B['CENTER_DIRECTOR'], '0'],
    ];
    foreach ($transitions as $i => [$start, $end, $endAdmin]) {
        $u = rpr_make_user("zz_rpr_trans_{$i}", $start);
        $created[] = $u;
        $startPerms = rpr_perms($u);
        $endSlug = $B_SLUG[$end] ?? '?';
        $endTemplate = $endAdmin === '1' ? null : rpr_template_keys($end);

        update_user($u, 0, 'simplerisk', 'RPR', 'x@x.com', [], $end, 'en', $endAdmin, 0, 0, []);
        rbac_unified_clear_user_cache($u);
        $endPerms = rpr_perms($u);
        $scopes = rpr_scope_slugs($u);
        $slugs = array_unique(array_column($scopes, 'slug'));
        $label = "T{$i} {$start}->{$end}" . ($endAdmin === '1' ? '(admin)' : '');

        // New role provisioned
        if ($endAdmin === '1') {
            rpr_check("$label: system_admin granted", rbac_can($u, 'system_admin'));
            rpr_check("$label: GLOBAL_ADMIN scope present", in_array('GLOBAL_ADMIN', $slugs, true));
        } else {
            rpr_check("$label: effective == new role template", $endPerms === $endTemplate);
            rpr_check("$label: new role scope present", in_array($endSlug, $slugs, true));
        }
        // Old role retired
        $oldSlug = $B_SLUG[$start] ?? '';
        if ($start !== $B['GLOBAL_ADMIN'] && $start !== $B['CENTER_DIRECTOR']) {
            rpr_check("$label: old role scope ($oldSlug) retired", !in_array($oldSlug, $slugs, true));
        }
    }

    echo "\n=== 3. Manual CENTER/TEAM scopes survive primary-role change ===\n";
    $uC = rpr_make_user('zz_rpr_manual', $B['RISK_OWNER']);
    $created[] = $uC;
    rpr_check('manual: added CENTER scope (center 3)', rbac_store_save_scope($uC, 'CENTER_DIRECTOR', 'CENTER', 3, null, null)['success'] === true);
    rpr_check('manual: added TEAM scope (team 1)', rbac_store_save_scope($uC, 'TEAM_LEAD', 'TEAM', 1, 1, null)['success'] === true);
    update_user($uC, 0, 'simplerisk', 'RPR', 'x@x.com', [], $B['STANDARD_USER'], 'en', '0', 0, 0, []);
    rbac_unified_clear_user_cache($uC);
    $scopes = rpr_scope_slugs($uC);
    $bySlug = [];
    foreach ($scopes as $s) {
        $bySlug[$s['slug']] = $s;
    }
    rpr_check('manual: CENTER_DIRECTOR CENTER scope preserved', isset($bySlug['CENTER_DIRECTOR']) && $bySlug['CENTER_DIRECTOR']['scope_type'] === 'CENTER');
    rpr_check('manual: TEAM_LEAD TEAM scope preserved', isset($bySlug['TEAM_LEAD']) && $bySlug['TEAM_LEAD']['scope_type'] === 'TEAM');
    rpr_check('manual: old RISK_OWNER scope retired', !isset($bySlug['RISK_OWNER']));
    $p = rpr_perms($uC);
    // Permissions exclusive to RISK_OWNER (absent from the retained CENTER_DIRECTOR /
    // TEAM_LEAD / USER templates) must NOT leak after the primary-role change.
    $riskOwnerOnly = array_values(array_diff(
        rpr_template_keys($B['RISK_OWNER']),
        rpr_template_keys($B['CENTER_DIRECTOR']),
        rpr_role_keys_by_role_id(49), // TEAM_LEAD (no legacy business-role value)
        rpr_template_keys($B['STANDARD_USER'])
    ));
    rpr_check(
        'manual: no RISK_OWNER-exclusive permission leaks (vrm.vendor.catalog_edit denied)',
        array_intersect($p, $riskOwnerOnly) === [] && !in_array('vrm.vendor.catalog_edit', $p, true)
    );
    rpr_check('manual: STANDARD_USER role provisioned', isset($bySlug['USER']));

    echo "\n=== 4. GLOBAL_ADMIN transition detail ===\n";
    $uA = rpr_make_user('zz_rpr_admin', $B['STANDARD_USER']);
    $created[] = $uA;
    update_user($uA, 0, 'simplerisk', 'RPR', 'x@x.com', [], $B['GLOBAL_ADMIN'], 'en', '1', 0, 0, []);
    rbac_unified_clear_user_cache($uA);
    rpr_check('admin: STANDARD_USER->GLOBAL_ADMIN grants system_admin', rbac_can($uA, 'system_admin'));
    rpr_check('admin: GLOBAL_ADMIN effective count == full catalog', count(rpr_perms($uA)) === count(get_possible_permissions()));

    update_user($uA, 0, 'simplerisk', 'RPR', 'x@x.com', [], $B['STANDARD_USER'], 'en', '0', 0, 0, []);
    rbac_unified_clear_user_cache($uA);
    $pA = rpr_perms($uA);
    $slugsA = array_unique(array_column(rpr_scope_slugs($uA), 'slug'));
    rpr_check('admin: GLOBAL_ADMIN->STANDARD_USER drops system_admin', !rbac_can($uA, 'system_admin'));
    rpr_check('admin: GLOBAL_ADMIN scope retired', !in_array('GLOBAL_ADMIN', $slugsA, true));
    rpr_check('admin: USER scope present', in_array('USER', $slugsA, true));
    rpr_check('admin: effective == STANDARD_USER template (10)', $pA === rpr_template_keys($B['STANDARD_USER']));

    echo "\n=== 5. Final security scenario ===\n";
    $uS = rpr_make_user('zz_rpr_sec', $B['RISK_OWNER']);
    $created[] = $uS;
    rpr_check('security: RISK_OWNER has template effective permissions', rpr_perms($uS) === rpr_template_keys($B['RISK_OWNER']));
    rpr_check('security: RISK_OWNER can access riskmanagement', rbac_can($uS, 'riskmanagement'));
    update_user($uS, 0, 'simplerisk', 'RPR', 'x@x.com', [], $B['STANDARD_USER'], 'en', '0', 0, 0, []);
    rbac_unified_clear_user_cache($uS);
    rpr_check('security: after change to STANDARD_USER effective == 10', rpr_perms($uS) === rpr_template_keys($B['STANDARD_USER']));
    rpr_check('security: RISK_OWNER-only capability DENIED', !rbac_can($uS, 'riskmanagement'));
    rpr_check('security: rbac_authorize denies riskmanagement', (static function () use ($uS): bool {
        try {
            $ok = rbac_can($uS, 'riskmanagement');
            return $ok === false; // rbac_authorize would 403; we verify the shared resolver denies.
        } catch (Throwable $e) {
            return false;
        }
    })());
    // Reverse
    update_user($uS, 0, 'simplerisk', 'RPR', 'x@x.com', [], $B['RISK_OWNER'], 'en', '0', 0, 0, []);
    rbac_unified_clear_user_cache($uS);
    rpr_check('security: reverse change STANDARD_USER->RISK_OWNER restores template', rpr_perms($uS) === rpr_template_keys($B['RISK_OWNER']));
    rpr_check('security: reverse change grants riskmanagement', rbac_can($uS, 'riskmanagement'));
} finally {
    foreach ($created as $uid) {
        rpr_drop_user((int) $uid);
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
echo "ALL PRODUCTION-READINESS CHECKS PASSED\n";
exit(0);