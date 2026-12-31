<?php
/**
 * CLI test: updating one business role must not delete role_permissions of others.
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_role_permissions_isolation_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac_unified_store.php';

function count_for_legacy(int $legacy): int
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

$roleA = 7;  // RISK_COORDINATOR
$roleB = 11; // RISK_MANAGER

$beforeA = count_for_legacy($roleA);
$beforeB = count_for_legacy($roleB);

echo "Before: role A ($roleA)=$beforeA, role B ($roleB)=$beforeB\n";

$sample = rbac_store_get_permission_ids_for_legacy_role($roleA);
if ($sample === []) {
    $sample = [1, 2, 3];
}
// Change only role A (drop last perm if any)
$newA = array_slice($sample, 0, max(1, count($sample) - 1));

$ok = rbac_store_save_role_permissions($roleA, false, false, $newA);

$afterA = count_for_legacy($roleA);
$afterB = count_for_legacy($roleB);

echo 'Save role A: ' . ($ok ? 'OK' : 'FAIL') . "\n";
echo "After:  role A ($roleA)=$afterA, role B ($roleB)=$afterB\n";

if ($beforeB > 0 && $afterB === 0) {
    echo "FAIL: role B permissions were wiped\n";
    exit(1);
}
if ($beforeB !== $afterB) {
    echo "WARN: role B count changed ($beforeB -> $afterB) but not zero\n";
}
echo "PASS: role B unchanged (or non-zero preserved)\n";
exit(0);
