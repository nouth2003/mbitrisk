<?php
/**
 * Post-migration validation for 100_rbac_org_rebuild.sql
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_org_rebuild_validate.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac_unified_store.php';
require_once __DIR__ . '/../includes/rbac_sod.php';
require_once __DIR__ . '/../includes/permissions.php';

$fail = 0;

function check(bool $ok, string $label): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    if (!$ok) {
        $fail++;
    }
}

$db = db_open();

$users = (int) $db->query('SELECT COUNT(*) FROM `user`')->fetchColumn();
check($users === 1, "only one user (admin), count=$users");

$admin = $db->query("SELECT value, username, role_id, admin FROM `user` WHERE username='admin'")->fetch(PDO::FETCH_ASSOC);
check($admin && (int) $admin['admin'] === 1, 'admin flag set');
check($admin && (int) $admin['role_id'] === 1, 'admin business role_id=1');

$role_count = (int) $db->query('SELECT COUNT(*) FROM roles')->fetchColumn();
check($role_count >= 8, "roles recreated (count=$role_count)");

$required_slugs = [
    'GLOBAL_ADMIN', 'RISK_MANAGER', 'RISK_OWNER', 'AUDITOR', 'USER',
    'TEAM_LEAD', 'CENTER_DIRECTOR', 'ASSET_OWNER', 'RISK_TEAM',
];
foreach ($required_slugs as $slug) {
    $stmt = $db->prepare('SELECT id FROM roles WHERE slug = :s');
    $stmt->execute([':s' => $slug]);
    check((bool) $stmt->fetchColumn(), "role exists: $slug");
}

$stmt = $db->prepare('SELECT COUNT(*) FROM role_permissions WHERE role_id = (SELECT id FROM roles WHERE slug = :s)');
$stmt->execute([':s' => 'AUDITOR']);
$auditor_perms = (int) $stmt->fetchColumn();
check($auditor_perms > 0 && $auditor_perms < 30, "AUDITOR has read-only subset ($auditor_perms perms)");

$stmt->execute([':s' => 'GLOBAL_ADMIN']);
$ga_perms = (int) $stmt->fetchColumn();
$total_perms = (int) $db->query('SELECT COUNT(*) FROM permissions')->fetchColumn();
check($ga_perms === $total_perms, 'GLOBAL_ADMIN has all permissions');

$high_sod = (int) $db->query("SELECT COUNT(*) FROM rbac_sod_rules WHERE severity='HIGH' AND is_active=1")->fetchColumn();
check($high_sod >= 3, "SoD HIGH rules ($high_sod)");

db_close($db);

// SoD detect: AUDITOR + RISK_MANAGER slugs conflict
$v = rbac_sod_violations_for_role_slugs(['AUDITOR', 'RISK_MANAGER']);
check(count($v) >= 1, 'SoD detects AUDITOR+RISK_MANAGER');

// Self-approval
$risk = ['id' => 1, 'submitted_by' => 99, 'team_id' => 1, 'center_id' => 1];
check(rbac_risk_user_is_submitter(99, $risk), 'submitter detect');
check(!rbac_risk_user_is_submitter(100, $risk), 'non-submitter');

// Approve+create permission SoD still independent
require_once __DIR__ . '/../includes/rbac_permission_sod.php';
$db2 = db_open();
$approve_id = (int) $db2->query("SELECT id FROM permissions WHERE `key`='risk.approve' LIMIT 1")->fetchColumn();
$create_id = (int) $db2->query("SELECT id FROM permissions WHERE `key`='risk.create' LIMIT 1")->fetchColumn();
db_close($db2);
$roles_id = rbac_store_resolve_role_id_from_legacy(21);
if ($roles_id && $approve_id && $create_id) {
    require_once __DIR__ . '/../includes/rbac_permission_sod.php';
    $conf = rbac_permission_sod_detect_conflicts($roles_id, [$approve_id, $create_id]);
    check(count($conf) >= 1, 'permission-level SoD approve+create');
}

echo "\n" . ($fail === 0 ? 'ALL CHECKS PASSED' : "$fail CHECK(S) FAILED") . "\n";
exit($fail > 0 ? 1 : 0);
