<?php
/**
 * Semantic RBAC policy tests.
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_permission_semantic_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac_unified_store.php';
require_once __DIR__ . '/../includes/rbac_permission_policy.php';

function perm_id_by_key(string $key): int
{
    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM permissions WHERE `key` = :k LIMIT 1');
    $stmt->execute([':k' => $key]);
    $id = (int) ($stmt->fetchColumn() ?: 0);
    db_close($db);

    return $id;
}

function assert_throws(callable $fn, string $label): bool
{
    try {
        $fn();
        echo "FAIL: $label — expected exception\n";

        return false;
    } catch (RbacStoreException $e) {
        echo "PASS: $label — blocked ({$e->getMessage()})\n";

        return true;
    }
}

function assert_saves(int $legacy, array $pids, string $label): bool
{
    try {
        $ok = rbac_store_save_role_permissions($legacy, false, false, $pids);
        if (!$ok) {
            echo "FAIL: $label — save returned false\n";

            return false;
        }
        echo "PASS: $label\n";

        return true;
    } catch (RbacStoreException $e) {
        echo "FAIL: $label — {$e->getMessage()}\n";

        return false;
    }
}

$fail = false;

$teamLeadLegacy = 9;   // TEAM_LEAD
$userRoleLegacy = 0;   // resolve USER slug role if any
$db = db_open();
$stmt = $db->query("SELECT legacy_business_role_value FROM roles WHERE slug = 'USER' AND legacy_business_role_value IS NOT NULL LIMIT 1");
$userRoleLegacy = (int) ($stmt->fetchColumn() ?: 0);
$globalAdminLegacy = 1;
db_close($db);

// Self-cleaning: snapshot the USER and GLOBAL_ADMIN role_permissions and restore
// them on exit so this test never leaves production-like RBAC data mutated
// (previously it overwrote the USER role with a single permission and never
// restored it).
function rbac_semantic_snapshot_role(int $legacyRoleId): array
{
    $roleId = rbac_store_resolve_role_id_from_legacy($legacyRoleId, true);
    if ($roleId === null) {
        return [];
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT permission_id FROM role_permissions WHERE role_id = :rid');
    $stmt->execute([':rid' => $roleId]);
    $snapshot = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    db_close($db);

    return [$roleId, $snapshot];
}

$semanticSnapshots = [];
if ($userRoleLegacy) {
    $semanticSnapshots[] = rbac_semantic_snapshot_role($userRoleLegacy);
}
if ($globalAdminLegacy) {
    $semanticSnapshots[] = rbac_semantic_snapshot_role($globalAdminLegacy);
}

register_shutdown_function(function () use ($semanticSnapshots): void {
    foreach ($semanticSnapshots as [$roleId, $snapshot]) {
        if ($roleId === null || $roleId <= 0) {
            continue;
        }
        try {
            $db = db_open();
            $db->prepare('DELETE FROM role_permissions WHERE role_id = :rid')->execute([':rid' => $roleId]);
            $ins = $db->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (:rid, :pid)');
            foreach ($snapshot as $pid) {
                $ins->execute([':rid' => $roleId, ':pid' => (int) $pid]);
            }
            db_close($db);
        } catch (Throwable $e) {
            error_log('[rbac_permission_semantic_test] restore failed role_id=' . $roleId . ': ' . $e->getMessage());
        }
    }
});

$systemPerm = perm_id_by_key('system.admin');
$userPerm = perm_id_by_key('asset.view');
if ($userPerm === 0) {
    $userPerm = perm_id_by_key('reporting.view');
}
$adminPerm = perm_id_by_key('admin.settings');

echo "IDs: system.admin=$systemPerm asset/reporting=$userPerm admin.settings=$adminPerm\n";
echo "USER legacy=$userRoleLegacy TEAM_LEAD legacy=$teamLeadLegacy\n\n";

if ($systemPerm && $teamLeadLegacy) {
    $fail = !assert_throws(
        static fn () => rbac_store_save_role_permissions($teamLeadLegacy, false, false, [$systemPerm]),
        'SYSTEM permission → TEAM_LEAD'
    ) || $fail;
} else {
    echo "SKIP: SYSTEM→TEAM_LEAD (missing perm or role)\n";
}

if ($userPerm && $userRoleLegacy) {
    $fail = !assert_saves($userRoleLegacy, [$userPerm], 'USER permission → USER role') || $fail;
} elseif ($userPerm && $teamLeadLegacy) {
    $fail = !assert_saves($teamLeadLegacy, [$userPerm], 'USER permission → TEAM_LEAD (USER policy)') || $fail;
} else {
    echo "SKIP: USER permission test\n";
}

if ($adminPerm && $globalAdminLegacy) {
    $fail = !assert_saves($globalAdminLegacy, [$adminPerm], 'ADMIN permission → GLOBAL_ADMIN') || $fail;
    try {
        rbac_store_save_role_permissions($globalAdminLegacy, true, false, []);
        echo "NOTE: restored GLOBAL_ADMIN all-permissions flag after test\n";
    } catch (RbacStoreException $e) {
        echo "WARN: could not restore GLOBAL_ADMIN permissions: {$e->getMessage()}\n";
    }
} else {
    echo "SKIP: ADMIN→GLOBAL_ADMIN\n";
}

exit($fail ? 1 : 0);
