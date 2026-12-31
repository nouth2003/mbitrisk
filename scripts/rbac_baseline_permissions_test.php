<?php
/**
 * Baseline permissions are restored after business-role save when unchecked in UI.
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_baseline_permissions_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac_unified_store.php';

$legacyBrManagement = 23;
$baselineKey = 'governance';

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
        error_log('[rbac_baseline_permissions_test] restore failed: ' . $e->getMessage());
    }
});

$db = db_open();
$stmt = $db->prepare('SELECT p.id FROM permissions p WHERE p.`key` = :k LIMIT 1');
$stmt->execute([':k' => $baselineKey]);
$governancePid = (int) ($stmt->fetchColumn() ?: 0);
if ($governancePid <= 0) {
    db_close($db);
    echo "FAIL: $baselineKey permission missing in DB\n";
    exit(1);
}

$stmt = $db->prepare(
    'SELECT permission_id FROM role_permissions WHERE role_id = :rid ORDER BY permission_id ASC'
);
$stmt->execute([':rid' => $roleId]);
$all = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
$subset = array_values(array_filter($all, static fn (int $id): bool => $id !== $governancePid));
if (count($subset) < 3) {
    db_close($db);
    echo "FAIL: not enough permissions on CENTER_DIRECTOR to test\n";
    exit(1);
}
db_close($db);

echo "CENTER_DIRECTOR roles.id=$roleId — saving without $baselineKey in payload\n";

$ok = rbac_store_save_role_permissions($legacyBrManagement, false, false, $subset);
if (!$ok) {
    echo "FAIL: rbac_store_save_role_permissions returned false\n";
    exit(1);
}

$db = db_open();
$stmt = $db->prepare(
    'SELECT COUNT(*) FROM role_permissions WHERE role_id = :rid AND permission_id = :pid'
);
$stmt->execute([':rid' => $roleId, ':pid' => $governancePid]);
$restored = (int) $stmt->fetchColumn() === 1;

$baselineKeys = rbac_store_get_baseline_permission_keys('CENTER_DIRECTOR');
$ph = implode(',', array_fill(0, count($baselineKeys), '?'));
$stmt = $db->prepare(
    "SELECT p.`key` FROM role_permissions rp
     JOIN permissions p ON p.id = rp.permission_id
     WHERE rp.role_id = ? AND p.`key` IN ($ph)"
);
$stmt->execute(array_merge([$roleId], $baselineKeys));
$present = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
db_close($db);

echo 'Baseline keys configured: ' . implode(', ', $baselineKeys) . "\n";
echo 'Baseline keys present after save: ' . implode(', ', $present) . "\n";

if ($restored && count($present) === count($baselineKeys)) {
    echo "PASS: $baselineKey and full baseline set restored after UI save\n";
    exit(0);
}

echo "FAIL: baseline not fully restored (governance=" . ($restored ? 'yes' : 'no')
    . ', present=' . count($present) . '/' . count($baselineKeys) . ")\n";
exit(1);
