<?php
/**
 * Protected permissions survive business-role save when unchecked in UI payload.
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_protected_permissions_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac_unified_store.php';

$legacyBrManagement = 23;

$roleId = rbac_store_resolve_role_id_from_legacy($legacyBrManagement, true);
if ($roleId === null) {
    echo "FAIL: could not resolve role for business_role_id=$legacyBrManagement\n";
    exit(1);
}

// Self-cleaning: snapshot the target role's role_permissions and restore them on
// exit so this destructive test never leaves production-like RBAC data mutated.
$dbSnap = db_open();
$snapStmt = $dbSnap->prepare('SELECT permission_id FROM role_permissions WHERE role_id = :rid');
$snapStmt->execute([':rid' => $roleId]);
$rolePermissionSnapshot = array_map('intval', $snapStmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
db_close($dbSnap);

register_shutdown_function(function () use ($roleId, $rolePermissionSnapshot): void {
    try {
        $db = db_open();
        $db->prepare('DELETE FROM role_permissions WHERE role_id = :rid')->execute([':rid' => $roleId]);
        $ins = $db->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (:rid, :pid)');
        foreach ($rolePermissionSnapshot as $pid) {
            $ins->execute([':rid' => $roleId, ':pid' => (int) $pid]);
        }
        db_close($db);
    } catch (Throwable $e) {
        error_log('[rbac_protected_permissions_test] restore failed: ' . $e->getMessage());
    }
});

$db = db_open();
$stmt = $db->prepare(
    'SELECT p.id FROM permissions p WHERE p.`key` = :k LIMIT 1'
);
$stmt->execute([':k' => 'vrm.template.admin']);
$templateAdminPid = (int) ($stmt->fetchColumn() ?: 0);
if ($templateAdminPid <= 0) {
    db_close($db);
    echo "FAIL: vrm.template.admin permission missing\n";
    exit(1);
}

$stmt = $db->prepare(
    'SELECT permission_id FROM role_permissions WHERE role_id = :rid AND permission_id = :pid'
);
$stmt->execute([':rid' => $roleId, ':pid' => $templateAdminPid]);
$hadBefore = (bool) $stmt->fetchColumn();

$stmt = $db->prepare(
    'SELECT permission_id FROM role_permissions WHERE role_id = :rid ORDER BY permission_id ASC LIMIT 15'
);
$stmt->execute([':rid' => $roleId]);
$subset = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
$subset = array_values(array_filter($subset, static fn (int $id): bool => $id !== $templateAdminPid));
if (count($subset) < 3) {
    db_close($db);
    echo "FAIL: not enough permissions on CENTER_DIRECTOR to test subset save\n";
    exit(1);
}

db_close($db);

echo 'CENTER_DIRECTOR roles.id=' . $roleId . ' had vrm.template.admin before=' . ($hadBefore ? 'yes' : 'no') . "\n";
echo 'Saving subset of ' . count($subset) . " permissions (excluding vrm.template.admin)\n";

$ok = rbac_store_save_role_permissions($legacyBrManagement, false, false, $subset);
if (!$ok) {
    echo "FAIL: rbac_store_save_role_permissions returned false\n";
    exit(1);
}

$db = db_open();
$stmt = $db->prepare(
    'SELECT COUNT(*) FROM role_permissions WHERE role_id = :rid AND permission_id = :pid'
);
$stmt->execute([':rid' => $roleId, ':pid' => $templateAdminPid]);
$stillThere = (int) $stmt->fetchColumn() === 1;
db_close($db);

// Restore full BR_MANAGEMENT template (test save intentionally uses a tiny subset).
$restoreKeys = [
    'access', 'riskmanagement', 'risk.view', 'viewrisks', 'view_all_risks', 'review_risks',
    'approve_level2', 'risk.approve.level2', 'governance', 'governance.view',
    'review_cycle_view', 'review_cycle.view', 'manage_review_cycle',
    'risk_execution', 'risk_governance', 'risk_reporting', 'reporting.view',
    'vrm.assessment.view', 'vrm.assessment.approve_l2', 'vrm.template.admin',
];
$db = db_open();
$ph = implode(',', array_fill(0, count($restoreKeys), '?'));
$stmt = $db->prepare(
    "INSERT IGNORE INTO role_permissions (role_id, permission_id)
     SELECT ?, p.id FROM permissions p WHERE p.`key` IN ($ph)"
);
$stmt->execute(array_merge([$roleId], $restoreKeys));
db_close($db);

if ($stillThere) {
    echo "PASS: vrm.template.admin still present after save without it in UI payload\n";
    exit(0);
}

echo "FAIL: vrm.template.admin was removed by save\n";
exit(1);
