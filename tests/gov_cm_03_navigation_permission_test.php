<?php
declare(strict_types=1);

// Safety guard: MUST run ONLY on isolated mbrisk_test123
$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "TEST SAFETY FAILURE: gov_cm_03_navigation_permission_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac_unified.php';
require_once __DIR__ . '/../includes/sidebar_visibility.php';

$passed = 0;
$failed = 0;

function g3_assert(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

$db = db_open();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
g3_assert('SAFETY: Connected exclusively to mbrisk_test123', $dbName === 'mbrisk_test123', $dbName);

$roleMap = [];
foreach ($db->query('SELECT id, slug FROM roles')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $roleMap[$r['slug']] = (int) $r['id'];
}
$teamId = (int) $db->query('SELECT value FROM team ORDER BY value ASC LIMIT 1')->fetchColumn();

$uidCmNoGov = 999301;   // TEAM_LEAD: has cm.catalog.view, NO legacy governance
$uidAuditor = 999302;   // AUDITOR: has cm.catalog.view, NO legacy governance
$uidAdmin = 999303;     // GLOBAL_ADMIN: has BOTH
$uidNoPerms = 999304;   // No roles -> NO cm.catalog.view, NO governance
$fakeUids = [$uidCmNoGov, $uidAuditor, $uidAdmin, $uidNoPerms];

$cleanup = static function (PDO $db) use ($fakeUids): void {
    $inU = implode(',', $fakeUids);
    $db->exec("DELETE FROM role_scopes WHERE user_id IN ({$inU})");
    $db->exec("DELETE FROM `user` WHERE value IN ({$inU})");
};

try {
    $cleanup($db);

    $insUser = $db->prepare('INSERT INTO `user` (value, enabled, username, name, email, password, salt, admin, type, role_id) VALUES (:v, 1, :u, :n, :e, "x", "x", 0, "simplerisk", 0)');
    foreach ($fakeUids as $fuid) {
        $insUser->execute([':v' => $fuid, ':u' => 'govcm03_u_' . $fuid, ':n' => 'Nav ' . $fuid, ':e' => 'govcm03_' . $fuid . '@test.local']);
    }

    $insScope = $db->prepare('INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u, :r, :st, :c, :t)');
    $insScope->execute([':u' => $uidCmNoGov, ':r' => $roleMap['TEAM_LEAD'], ':st' => 'TEAM', ':c' => null, ':t' => $teamId]);
    $insScope->execute([':u' => $uidAuditor, ':r' => $roleMap['AUDITOR'], ':st' => 'GLOBAL', ':c' => null, ':t' => null]);
    $insScope->execute([':u' => $uidAdmin, ':r' => $roleMap['GLOBAL_ADMIN'], ':st' => 'GLOBAL', ':c' => null, ':t' => null]);

    // 1. User with cm.catalog.view but NO legacy governance (TEAM_LEAD) -> CM menu shown, legacy governance hidden
    g3_assert('N1: TEAM_LEAD (cm.catalog.view, no governance) sees control_management menu, NOT legacy governance',
        can_show_sidebar_menu('control_management', $uidCmNoGov) === true
        && can_show_sidebar_menu('governance', $uidCmNoGov) === false
    );

    // 2. AUDITOR (cm.catalog.view, no governance) -> CM menu shown, legacy governance hidden
    g3_assert('N2: AUDITOR (cm.catalog.view, no governance) sees control_management menu, NOT legacy governance',
        can_show_sidebar_menu('control_management', $uidAuditor) === true
        && can_show_sidebar_menu('governance', $uidAuditor) === false
    );

    // 3. GLOBAL_ADMIN -> sees control_management strictly via cm.catalog.view
    g3_assert('N3: GLOBAL_ADMIN sees control_management menu via cm.catalog.view',
        can_show_sidebar_menu('control_management', $uidAdmin) === true
    );

    // 4. User without cm.catalog.view -> CM menu hidden
    g3_assert('N4: User without cm.catalog.view does NOT see control_management menu',
        can_show_sidebar_menu('control_management', $uidNoPerms) === false
        && can_show_sidebar_menu('governance', $uidNoPerms) === false
    );

    // 5. Unauthenticated user (uid=0) -> hidden
    g3_assert('N5: Unauthenticated uid=0 does NOT see control_management menu',
        can_show_sidebar_menu('control_management', 0) === false
    );

    // 6. Active menu detection logic in sidebar.php verified
    $sidebarSrc = (string) file_get_contents(__DIR__ . '/../sidebar.php');
    g3_assert('N6: sidebar.php checks $sidebar_show_control_management independently & sets active state for /control-management/',
        strpos($sidebarSrc, "can_show_sidebar_menu('control_management'") !== false
        && strpos($sidebarSrc, "strpos((string) \$_SERVER['SCRIPT_NAME'], '/control-management/')") !== false
        && strpos($sidebarSrc, 'if ($sidebar_show_governance || $sidebar_show_control_management)') !== false
    );

} finally {
    $cleanup($db);
    db_close($db);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
