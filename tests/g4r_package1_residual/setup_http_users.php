<?php
// G4-R Package 1 residual R1 — create HTTP test users in mbrisk_test123 (test-only).
declare(strict_types=1);
require_once realpath(__DIR__ . '/../../tests/test_db_bootstrap.php');
test_db_guard();
if (DB_DATABASE !== 'mbrisk_test123') { fwrite(STDERR, "Refusing outside mbrisk_test123.\n"); exit(1); }

$db = db_open();
$pw = password_hash('P1-Test@123!', PASSWORD_BCRYPT);

// value, username, role_id, admin, is_system_admin role, scope_type
$users = [
    [10, 'p1_admin',   1, 1, 'GLOBAL_ADMIN'],  // system_admin
    [11, 'p1_auditor', 5, 0, 'AUDITOR'],       // auditor (no delete permission)
    [12, 'p1_user',    2, 0, 'RISK_TEAM'],     // plain user
];
foreach ($users as [$uid, $uname, $roleId, $admin, $roleSlug]) {
    $db->prepare("INSERT INTO user (value, enabled, lockout, type, username, name, email, salt, password, role_id, admin, multi_factor, change_password) VALUES (:v, 1, 0, 'simplerisk', :u, :u, :e, NULL, :p, :r, :a, 0, 0) ON DUPLICATE KEY UPDATE password=VALUES(password), enabled=1, admin=VALUES(admin), role_id=VALUES(role_id)")->execute([':v'=>$uid, ':u'=>$uname, ':e'=>"{$uname}@test.invalid", ':p'=>$pw, ':r'=>$roleId, ':a'=>$admin]);
    // role_scopes: link user to role (system_admin via role id 1 = GLOBAL_ADMIN)
    $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id, created_by) VALUES (:u, :r, 'GLOBAL', NULL, NULL, 9) ON DUPLICATE KEY UPDATE role_id=VALUES(role_id)")->execute([':u'=>$uid, ':r'=>$roleId]);
    echo "created user {$uname} (value={$uid}, role_id={$roleId}, admin={$admin})\n";
}
db_close($db);
echo "done\n";
