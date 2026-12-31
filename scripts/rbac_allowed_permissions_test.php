<?php
/**
 * Strict allowlist: permissions outside rbac_role_allowed_permissions are removed on save.
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_allowed_permissions_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac_unified_store.php';

if (!rbac_store_strict_mode_enabled()) {
    echo "SKIP: RBAC_STRICT_MODE is off\n";
    exit(0);
}

$legacyBrManagement = 23;
$extraKey = 'compliance';

$roleId = rbac_store_resolve_role_id_from_legacy($legacyBrManagement, true);
if ($roleId === null) {
    echo "FAIL: could not resolve role\n";
    exit(1);
}

// Self-cleaning: snapshot the target role's current role_permissions and restore
// them on exit, so running this test never mutates production-like RBAC data.
$dbSnap = db_open();
$snapStmt = $dbSnap->prepare('SELECT permission_id FROM role_permissions WHERE role_id = :rid');
$snapStmt->execute([':rid' => $roleId]);
$rolePermissionSnapshot = array_map('intval', $snapStmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
db_close($dbSnap);

function rbac_allowed_test_restore(int $roleId, array $snapshot): void
{
    $db = db_open();
    $db->prepare('DELETE FROM role_permissions WHERE role_id = :rid')->execute([':rid' => $roleId]);
    $ins = $db->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (:rid, :pid)');
    foreach ($snapshot as $pid) {
        $ins->execute([':rid' => $roleId, ':pid' => (int) $pid]);
    }
    db_close($db);
}

register_shutdown_function(function () use ($roleId, $rolePermissionSnapshot): void {
    try {
        rbac_allowed_test_restore($roleId, $rolePermissionSnapshot);
    } catch (Throwable $e) {
        error_log('[rbac_allowed_permissions_test] restore failed: ' . $e->getMessage());
    }
});

$db = db_open();
$stmt = $db->prepare('SELECT id FROM permissions WHERE `key` = :k LIMIT 1');
$stmt->execute([':k' => $extraKey]);
$extraPid = (int) ($stmt->fetchColumn() ?: 0);
if ($extraPid <= 0) {
    $allowed = rbac_store_get_allowed_permission_keys('CENTER_DIRECTOR');
    $stmt = $db->prepare(
        'SELECT rp.permission_id FROM role_permissions rp
         JOIN permissions p ON p.id = rp.permission_id
         WHERE rp.role_id = :rid AND p.`key` = :k LIMIT 1'
    );
    foreach (['plan_mitigations', 'close_risks', 'ai_access', 'compliance'] as $candidate) {
        if (in_array($candidate, $allowed, true)) {
            continue;
        }
        $stmt->execute([':rid' => $roleId, ':k' => $candidate]);
        $extraPid = (int) ($stmt->fetchColumn() ?: 0);
        if ($extraPid > 0) {
            break;
        }
    }
}
if ($extraPid <= 0) {
    db_close($db);
    echo "FAIL: no disallowed permission found to test with\n";
    exit(1);
}

$stmt = $db->prepare('SELECT `key` FROM permissions WHERE id = :id');
$stmt->execute([':id' => $extraPid]);
$extraKey = (string) ($stmt->fetchColumn() ?: $extraKey);

$allowed = rbac_store_get_allowed_permission_keys('CENTER_DIRECTOR');
$ph = implode(',', array_fill(0, count($allowed), '?'));
$stmt = $db->prepare(
    "SELECT p.id FROM permissions p WHERE p.`key` IN ($ph)"
);
$stmt->execute($allowed);
$payload = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
$payload[] = $extraPid;
$payload = array_values(array_unique($payload));
db_close($db);

echo "CENTER_DIRECTOR save with extra permission: $extraKey (id=$extraPid)\n";
echo 'Allowed keys: ' . implode(', ', $allowed) . "\n";

$ok = rbac_store_save_role_permissions($legacyBrManagement, false, false, $payload);
if (!$ok) {
    echo "FAIL: save returned false\n";
    exit(1);
}

$db = db_open();
$stmt = $db->prepare(
    'SELECT COUNT(*) FROM role_permissions WHERE role_id = :rid AND permission_id = :pid'
);
$stmt->execute([':rid' => $roleId, ':pid' => $extraPid]);
$stillThere = (int) $stmt->fetchColumn() === 1;

$stmt = $db->prepare(
    "SELECT p.`key` FROM role_permissions rp
     JOIN permissions p ON p.id = rp.permission_id
     WHERE rp.role_id = :rid"
);
$stmt->execute([':rid' => $roleId]);
$remaining = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
db_close($db);

$disallowed = array_diff($remaining, $allowed);

echo 'Remaining permissions: ' . implode(', ', $remaining) . "\n";

if (!$stillThere && $disallowed === []) {
    echo "PASS: extra permission removed; only allowlist keys remain\n";
    exit(0);
}

echo 'FAIL: extra still present=' . ($stillThere ? 'yes' : 'no')
    . ' disallowed=' . implode(',', $disallowed) . "\n";
exit(1);
