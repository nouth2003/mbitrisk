<?php
declare(strict_types=1);

/**
 * P5 Automated Verification Suite — Enterprise Security Controls
 * Runs STRICTLY against mbrisk_test123 (never mbriskdata).
 */

$dbName = getenv('SIMPLERISK_DB_DATABASE') ?: '';
if ($dbName !== 'mbrisk_test123') {
    fwrite(STDERR, "SAFETY BLOCK: SIMPLERISK_DB_DATABASE must be 'mbrisk_test123', got '{$dbName}'.\n");
    exit(2);
}

if (!defined('DB_DATABASE')) {
    define('DB_DATABASE', 'mbrisk_test123');
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/cm/CmControlFamilyService.php';
require_once __DIR__ . '/../includes/cm/CmScopeService.php';

use Cm\CmControlFamilyService;

$db = new PDO(
    'mysql:host=' . DB_HOSTNAME . ';port=' . DB_PORT . ';dbname=mbrisk_test123;charset=utf8mb4',
    DB_USERNAME,
    DB_PASSWORD,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
if ((string) $db->query('SELECT DATABASE()')->fetchColumn() !== 'mbrisk_test123') {
    fwrite(STDERR, "SAFETY BLOCK: Not connected to mbrisk_test123.\n");
    exit(2);
}

$passed = 0;
$failed = 0;
function assert_check(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        echo "[PASS] {$label}\n";
        $passed++;
    } else {
        echo "[FAIL] {$label}\n";
        $failed++;
    }
}

// TC-P5-01: Enterprise Controls Family filter counts (44 total = 3 assigned to Family #1 + 41 unassigned)
$allCnt = (int) $db->query('SELECT COUNT(*) FROM ce_control_library')->fetchColumn();
$f1Cnt = (int) $db->query("SELECT COUNT(*) FROM ce_control_library c WHERE EXISTS (SELECT 1 FROM cm_control_family_map cfm WHERE cfm.enterprise_control_id = c.id AND cfm.family_id = 1 AND cfm.membership_status = 'ACTIVE')")->fetchColumn();
$unassignedCnt = (int) $db->query("SELECT COUNT(*) FROM ce_control_library c WHERE NOT EXISTS (SELECT 1 FROM cm_control_family_map cfm WHERE cfm.enterprise_control_id = c.id AND cfm.membership_status = 'ACTIVE')")->fetchColumn();
assert_check($allCnt === 44, 'TC-P5-01a: Total Enterprise Controls = 44');
assert_check($f1Cnt === 3, 'TC-P5-01b: Enterprise Controls in Family #1 = 3 (55,64,65)');
assert_check($unassignedCnt === 41, 'TC-P5-01c: Unassigned Enterprise Controls = 41 (untouched)');

// TC-P5-02: M:N multi-Family OCE/Measure/Impl non-duplication (rolled-back tx)
$db->beginTransaction();
try {
    $beforeMsr = (int) $db->query('SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id = 69')->fetchColumn();
    $beforeImpl = (int) $db->query('SELECT COUNT(*) FROM cm_control_implementations WHERE library_control_id = 69')->fetchColumn();

    CmControlFamilyService::importControlsToFamily($db, 1, [69], 9);
    CmControlFamilyService::importControlsToFamily($db, 2, [69], 9);

    $fams = CmControlFamilyService::getActiveFamiliesByEnterpriseControlIds($db, [69])[69] ?? [];
    $afterMsr = (int) $db->query('SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id = 69')->fetchColumn();
    $afterImpl = (int) $db->query('SELECT COUNT(*) FROM cm_control_implementations WHERE library_control_id = 69')->fetchColumn();

    assert_check(count($fams) === 2, 'TC-P5-02a: Enterprise Control #69 belongs to 2 Families (M:N)');
    assert_check($afterMsr === $beforeMsr && $afterMsr === 2, 'TC-P5-02b: Multi-Family M:N does not duplicate Measure count (2)');
    assert_check($afterImpl === $beforeImpl && $afterImpl === 1, 'TC-P5-02c: Multi-Family M:N does not duplicate Impl count (1)');
} finally {
    $db->rollBack();
}

// TC-P5-03: Legacy Source Lineage for Enterprise Control #69 & #72 -> Legacy #10475
$stmt = $db->prepare(
    "SELECT lem.mapping_type, lem.mapping_status, lcr.framework_control_id
     FROM cm_legacy_enterprise_map lem
     INNER JOIN cm_legacy_control_registry lcr ON lcr.id = lem.legacy_registry_id
     WHERE lem.enterprise_control_id = :id"
);
$stmt->execute([':id' => 69]);
$ll69 = $stmt->fetchAll(PDO::FETCH_ASSOC);
assert_check(count($ll69) === 1 && (int) $ll69[0]['framework_control_id'] === 10475 && $ll69[0]['mapping_status'] === 'APPROVED', 'TC-P5-03a: #69 lineage resolves to Legacy #10475 (APPROVED)');

$stmt->execute([':id' => 72]);
$ll72 = $stmt->fetchAll(PDO::FETCH_ASSOC);
assert_check(count($ll72) === 1 && (int) $ll72[0]['framework_control_id'] === 10475 && $ll72[0]['mapping_status'] === 'APPROVED', 'TC-P5-03b: #72 lineage resolves to Legacy #10475 (APPROVED)');

echo "\nSUMMARY: PASSED={$passed}, FAILED={$failed}\n";
exit($failed > 0 ? 1 : 0);
