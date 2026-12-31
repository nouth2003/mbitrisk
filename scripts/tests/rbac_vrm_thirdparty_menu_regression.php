#!/usr/bin/env php
<?php

/**
 * Third-party VRM menu capability regression (RISK_TEAM-only restricted menus).
 *
 * Usage: php scripts/tests/rbac_vrm_thirdparty_menu_regression.php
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
require_once $root . '/includes/sidebar_visibility.php';
require_once $root . '/vrm/includes/vrm_ui_access.php';

$failures = [];
$passes = [];

/**
 * @param object $db
 * @return list<array{uid:int, slug:string, username:string}>
 */
function vrm_test_users_by_role($db, string $roleSlug): array
{
    $stmt = $db->prepare(
        'SELECT u.value AS uid, UPPER(r.slug) AS slug, u.username
         FROM role_scopes rs
         INNER JOIN roles r ON r.id = rs.role_id
         INNER JOIN user u ON u.value = rs.user_id
         WHERE UPPER(r.slug) = :slug
         ORDER BY u.value ASC
         LIMIT 3'
    );
    $stmt->execute([':slug' => strtoupper($roleSlug)]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

$db = db_open();
$riskTeamUsers = vrm_test_users_by_role($db, 'RISK_TEAM');
$auditorUsers = vrm_test_users_by_role($db, 'AUDITOR');
$globalAdminUsers = vrm_test_users_by_role($db, 'GLOBAL_ADMIN');
db_close($db);

$restrictedMenus = [
    'vrm_templates' => VRM_CAP_THIRDPARTY_TEMPLATE_VIEW,
    'vrm_template_sets' => VRM_CAP_THIRDPARTY_TEMPLATESET_VIEW,
    'vrm_reports' => VRM_CAP_THIRDPARTY_REPORT_VIEW,
    'vrm_audit' => VRM_CAP_THIRDPARTY_AUDIT_VIEW,
];

$openMenus = ['vrm_vendors', 'vrm_approval'];

if ($riskTeamUsers === []) {
    $failures[] = 'Precondition: no RISK_TEAM user found in role_scopes';
} else {
    $rt = $riskTeamUsers[0];
    $uid = (int) $rt['uid'];
    foreach ($restrictedMenus as $menu => $cap) {
        if (!can_show_sidebar_menu($menu, $uid)) {
            $failures[] = "RISK_TEAM ({$rt['username']}): menu {$menu} expected visible";
        } elseif (!vrm_user_has_thirdparty_read_capability($uid, $cap)) {
            $failures[] = "RISK_TEAM ({$rt['username']}): capability {$cap} expected ALLOW";
        } else {
            $passes[] = "RISK_TEAM {$rt['username']}: {$menu} visible + {$cap} ALLOW";
        }
    }
}

if ($auditorUsers === []) {
    $auditor = ['uid' => 122, 'username' => 'cmc1'];
    $auditorUsers = [$auditor];
}

foreach ($auditorUsers as $aud) {
    $uid = (int) $aud['uid'];
    foreach ($restrictedMenus as $menu => $cap) {
        if (can_show_sidebar_menu($menu, $uid)) {
            $failures[] = 'AUDITOR (' . ($aud['username'] ?? $uid) . "): menu {$menu} expected hidden";
        } elseif (vrm_user_has_thirdparty_read_capability($uid, $cap)) {
            $failures[] = 'AUDITOR (' . ($aud['username'] ?? $uid) . "): capability {$cap} expected DENY";
        } else {
            $passes[] = 'AUDITOR ' . ($aud['username'] ?? (string) $uid) . ": {$menu} hidden + {$cap} DENY";
        }
    }
}

if ($globalAdminUsers !== []) {
    $ga = $globalAdminUsers[0];
    $uid = (int) $ga['uid'];
    foreach ($restrictedMenus as $menu => $cap) {
        if (!can_show_sidebar_menu($menu, $uid)) {
            $failures[] = "GLOBAL_ADMIN ({$ga['username']}): menu {$menu} expected visible (admin override)";
        } else {
            $passes[] = "GLOBAL_ADMIN {$ga['username']}: {$menu} visible (override)";
        }
    }
}

echo "VRM third-party menu capability regression\n";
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
