<?php
/**
 * RBAC config keys exist in permissions catalog; semantic aliases resolve; baseline inserts.
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_config_permission_keys_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac_unified_store.php';

$fail = false;
$catalog = rbac_store_permission_catalog_index();
echo 'Catalog permissions: ' . count($catalog) . "\n";

$semantic = [
    'risk.view_all' => 'view_all_risks',
    'risk.governance' => 'governance',
    'review_cycle.manage' => 'manage_review_cycle',
    'risk.execution' => 'risk_execution',
];

foreach ($semantic as $input => $expected) {
    $resolved = rbac_unified_resolve_permission($input);
    if ($resolved !== $expected || !isset($catalog[$expected])) {
        echo "FAIL alias $input => $resolved (expected $expected)\n";
        $fail = true;
    } else {
        echo "OK alias $input => $resolved\n";
    }
}

$baseline = rbac_store_get_baseline_permission_keys('CENTER_DIRECTOR');
$missing = array_filter($baseline, static fn (string $k): bool => !isset($catalog[$k]));
if ($missing !== []) {
    echo 'FAIL baseline keys missing from catalog: ' . implode(', ', $missing) . "\n";
    $fail = true;
} else {
    echo 'OK baseline keys (' . count($baseline) . '): ' . implode(', ', $baseline) . "\n";
}

// Unknown key must warn and be dropped (capture via test hook: normalize returns empty for bad key)
$bad = rbac_store_normalize_role_permission_keys(['not.a.real.permission.key'], 'test');
if ($bad !== []) {
    echo "FAIL unknown key should be dropped after warning\n";
    $fail = true;
} else {
    echo "OK unknown config key dropped with warning (see error_log)\n";
}

$legacy = 23;
$roleId = rbac_store_resolve_role_id_from_legacy($legacy, true);

// Self-cleaning: snapshot the target role's role_permissions and restore them on
// exit so this destructive test (it re-saves CENTER_DIRECTOR) never leaves
// production-like RBAC data mutated.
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
        error_log('[rbac_config_permission_keys_test] restore failed: ' . $e->getMessage());
    }
});

$db = db_open();
$subset = [];
foreach ($baseline as $k) {
    if ($k === 'governance') {
        continue;
    }
    $s = $db->prepare('SELECT id FROM permissions WHERE `key` = ?');
    $s->execute([$k]);
    $id = (int) $s->fetchColumn();
    if ($id > 0) {
        $subset[] = $id;
    }
}
db_close($db);

rbac_store_save_role_permissions($legacy, false, false, $subset);

$db = db_open();
$stmt = $db->prepare(
    'SELECT COUNT(*) FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
     WHERE rp.role_id = ? AND p.`key` = ?'
);
foreach (['governance', 'view_all_risks'] as $mustHave) {
    $stmt->execute([$roleId, $mustHave]);
    if ((int) $stmt->fetchColumn() < 1) {
        echo "FAIL baseline insert miss for $mustHave\n";
        $fail = true;
    } else {
        echo "OK role has baseline key $mustHave after save\n";
    }
}
db_close($db);

if ($fail) {
    exit(1);
}
echo "PASS: config keys aligned with permissions catalog\n";
exit(0);
