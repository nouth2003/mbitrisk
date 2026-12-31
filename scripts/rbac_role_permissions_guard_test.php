<?php
/**
 * Anti-regression: updating role A must not change role B permissions.
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_role_permissions_guard_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac_unified_store.php';

function guard_count_legacy(int $legacy): int
{
    $rid = rbac_store_resolve_role_id_from_legacy($legacy);
    if ($rid === null) {
        return -1;
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT COUNT(*) FROM role_permissions WHERE role_id = :rid');
    $stmt->execute([':rid' => $rid]);
    $n = (int) $stmt->fetchColumn();
    db_close($db);

    return $n;
}

/** @return int[] */
function guard_pick_permission_ids(int $n): array
{
    $db = db_open();
    $stmt = $db->query('SELECT id FROM permissions ORDER BY id ASC LIMIT ' . (int) $n);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    db_close($db);

    return $ids;
}

// Business role values (user_business_roles.value)
$roleA = 7;  // RISK_COORDINATOR — target ~10 perms
$roleB = 11; // RISK_MANAGER — target ~20 perms

$permsA = guard_pick_permission_ids(10);
$permsB = guard_pick_permission_ids(20);
if (count($permsA) < 5 || count($permsB) < 10) {
    echo "SKIP: not enough permissions in DB\n";
    exit(0);
}

echo "Setup: role A ($roleA) with " . count($permsA) . " perms, role B ($roleB) with " . count($permsB) . " perms\n";

rbac_store_save_role_permissions($roleA, false, false, $permsA);
rbac_store_save_role_permissions($roleB, false, false, $permsB);

$beforeA = guard_count_legacy($roleA);
$beforeB = guard_count_legacy($roleB);

echo "Before update: A=$beforeA, B=$beforeB\n";

if ($beforeB < 1) {
    echo "FAIL: role B has no permissions after setup\n";
    exit(1);
}

// Update role A only (remove one permission)
$newA = array_slice($permsA, 0, max(1, count($permsA) - 1));
$ok = rbac_store_save_role_permissions($roleA, false, false, $newA);

$afterA = guard_count_legacy($roleA);
$afterB = guard_count_legacy($roleB);

echo 'Update role A: ' . ($ok ? 'OK' : 'FAIL') . "\n";
echo "After update:  A=$afterA, B=$afterB\n";

$fail = false;

if (!$ok) {
    echo "FAIL: save returned false\n";
    $fail = true;
}
if ($afterA === $beforeA) {
    echo "FAIL: role A count unchanged ($beforeA)\n";
    $fail = true;
}
if ($beforeB !== $afterB) {
    echo "FAIL: role B changed ($beforeB -> $afterB)\n";
    $fail = true;
}
if ($beforeB > 0 && $afterB === 0) {
    echo "FAIL: role B permissions wiped\n";
    $fail = true;
}

// VIEW write must be blocked when strict
if (rbac_store_strict_mode_enabled()) {
    $db = db_open();
    try {
        $db->exec('INSERT INTO role_responsibilities (role_id, permission_id) VALUES (1, 1)');
        echo "FAIL: INSERT into role_responsibilities should be blocked by trigger\n";
        $fail = true;
    } catch (Throwable $e) {
        echo "OK: VIEW write blocked (" . $e->getMessage() . ")\n";
    }
    db_close($db);
}

exit($fail ? 1 : 0);
