<?php
declare(strict_types=1);

/**
 * P7 Automated Verification Suite — Control Measures & Governance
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
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmCatalogService.php';

use Cm\CmCatalogService;
use Cm\CmAuthorizationException;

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

// TC-P7-01: Catalog count unchanged (6 total: 5 mapped, 1 orphan id=1), zero auto-inserts
$totalMeasures = (int) $db->query('SELECT COUNT(*) FROM cm_measure_catalog')->fetchColumn();
$mappedMeasures = (int) $db->query('SELECT COUNT(DISTINCT measure_id) FROM cm_control_measure_map')->fetchColumn();
$orphanMeasures = (int) $db->query('SELECT COUNT(*) FROM cm_measure_catalog mc LEFT JOIN cm_control_measure_map cmm ON cmm.measure_id = mc.id WHERE cmm.id IS NULL')->fetchColumn();
assert_check($totalMeasures === 6, 'TC-P7-01a: cm_measure_catalog count = 6 (zero auto-inserts)');
assert_check($mappedMeasures === 5, 'TC-P7-01b: Mapped Measures = 5');
assert_check($orphanMeasures === 1, 'TC-P7-01c: Orphan Measures = 1 (id=1 flagged)');

// TC-P7-02: Duplicate measure_code blocked by uq_cm_mc_code (rolled-back tx)
$dupBlocked = false;
$db->beginTransaction();
try {
    CmCatalogService::createMeasure($db, [
        'measure_code' => 'CM-A515-M01',
        'measure_name' => 'Duplicate test',
        'default_criticality' => 'normal',
    ], 9);
} catch (\Throwable $e) {
    $dupBlocked = true;
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}
assert_check($dupBlocked, 'TC-P7-02: Duplicate measure_code CM-A515-M01 blocked');

// TC-P7-03: Maker-Checker SoD blocks self-approval of a newly created draft Measure (rolled-back tx)
$sodBlocked = false;
$db->beginTransaction();
try {
    $newMid = CmCatalogService::createMeasure($db, [
        'measure_code' => 'MSR-P7TEST-01',
        'measure_name' => 'P7 SoD Test Measure',
        'default_criticality' => 'normal',
    ], 9);
    CmCatalogService::approveMeasure($db, $newMid, 9, 1);
} catch (CmAuthorizationException $e) {
    $sodBlocked = true;
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}
assert_check($sodBlocked, 'TC-P7-03: Maker-Checker SoD blocks self-approval of draft Measure');

// TC-P7-04: Verify cm_control_measure_map weights untouched
$sumWL = (float) $db->query('SELECT SUM(weight_l) FROM cm_control_measure_map WHERE library_control_id = 69')->fetchColumn();
assert_check(abs($sumWL - 1.0) < 0.0001, 'TC-P7-04: OCE weights for #69 untouched (SUM weight_l = 1.0000)');

echo "\nSUMMARY: PASSED={$passed}, FAILED={$failed}\n";
exit($failed > 0 ? 1 : 0);
