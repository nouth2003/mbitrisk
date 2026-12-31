<?php
declare(strict_types=1);

/**
 * P4 Automated Verification Suite — Control Family Management
 * Runs STRICTLY against mbrisk_test123 (never mbriskdata).
 * All mutation tests run inside a rolled-back transaction to leave mbrisk_test123 clean.
 */

$dbName = getenv('SIMPLERISK_DB_DATABASE') ?: '';
if ($dbName !== 'mbrisk_test123') {
    fwrite(STDERR, "SAFETY BLOCK: SIMPLERISK_DB_DATABASE must be 'mbrisk_test123', got '{$dbName}'.\n");
    exit(2);
}

// Force SimpleRisk config to bind strictly to mbrisk_test123 (never mbriskdata).
if (!defined('DB_DATABASE')) {
    define('DB_DATABASE', 'mbrisk_test123');
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/cm/CmControlFamilyService.php';
require_once __DIR__ . '/../includes/cm/CmTraceabilityService.php';

use Cm\CmControlFamilyService;
use Cm\CmTraceabilityService;
use Cm\CmValidationException;
use Cm\CmAuthorizationException;

$db = new PDO(
    'mysql:host=' . DB_HOSTNAME . ';port=' . DB_PORT . ';dbname=mbrisk_test123;charset=utf8mb4',
    DB_USERNAME,
    DB_PASSWORD,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$curDb = (string) $db->query('SELECT DATABASE()')->fetchColumn();
if ($curDb !== 'mbrisk_test123') {
    fwrite(STDERR, "SAFETY BLOCK: Connected DB is '{$curDb}', expected 'mbrisk_test123'.\n");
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

$uidGlobal = 9; // admin (GLOBAL)

// TC-P4-01: listFamilies returns standardized_cnt, legacy_cnt, member_cnt, dependent_measure_cnt
$list = CmControlFamilyService::listFamilies($db, $uidGlobal, ['limit' => 25, 'offset' => 0]);
assert_check($list['total'] === 2, 'TC-P4-01a: listFamilies total = 2');
$f1 = null;
foreach ($list['rows'] as $row) {
    if ((int) $row['id'] === 1) {
        $f1 = $row;
    }
}
assert_check($f1 !== null, 'TC-P4-01b: Family #1 found');
assert_check((int) ($f1['standardized_cnt'] ?? -1) === 3, 'TC-P4-01c: Family #1 standardized_cnt = 3 (55,64,65)');
assert_check((int) ($f1['legacy_cnt'] ?? -1) === 6, 'TC-P4-01d: Family #1 legacy_cnt = 6');
assert_check((int) ($f1['member_cnt'] ?? -1) === 9, 'TC-P4-01e: Family #1 member_cnt = 9 (3 std + 6 leg)');
assert_check((int) ($f1['dependent_measure_cnt'] ?? -1) === 4, 'TC-P4-01f: Family #1 dependent_measure_cnt = 4 (via #10475 -> 69,72)');

// TC-P4-02: getFamilyHierarchy returns separated Standardized & Legacy controls + L3 Measures
$hier = CmTraceabilityService::getFamilyHierarchy($db, $uidGlobal, 1);
assert_check((int) $hier['summary']['standardized_count'] === 3, 'TC-P4-02a: hierarchy standardized_count = 3');
assert_check((int) $hier['summary']['legacy_count'] === 6, 'TC-P4-02b: hierarchy legacy_count = 6');
assert_check((int) $hier['summary']['distinct_measures'] === 4, 'TC-P4-02c: hierarchy distinct_measures = 4');

$fc10475 = null;
foreach ($hier['legacy_controls'] as $lc) {
    if ((int) $lc['framework_control_id'] === 10475) {
        $fc10475 = $lc;
    }
}
assert_check($fc10475 !== null, 'TC-P4-02d: Legacy #10475 present in Family #1 hierarchy');
assert_check(($fc10475['mapping_status'] ?? '') === 'MAPPED_APPROVED', 'TC-P4-02e: Legacy #10475 status = MAPPED_APPROVED');
assert_check(count($fc10475['mapped_enterprise_controls'] ?? []) === 4, 'TC-P4-02f: Legacy #10475 has 4 mapped Enterprise Controls');
assert_check((int) ($fc10475['measure_count'] ?? 0) === 4, 'TC-P4-02g: Legacy #10475 exposes 4 dependent L3 Measures');

// TC-P4-03: Fail-closed archive blocks archiving Family #1 while active members exist
$archiveBlocked = false;
try {
    CmControlFamilyService::updateFamily($db, 1, ['lifecycle_status' => 'archived'], $uidGlobal, (int) $f1['row_version']);
} catch (CmValidationException $e) {
    $archiveBlocked = str_contains($e->getMessage(), 'Cannot archive Control Family');
}
assert_check($archiveBlocked, 'TC-P4-03: Fail-closed archive blocked for Family #1 with active members');

// TC-P4-04: Soft-detach removes membership only (never deletes framework_controls row) — inside rolled-back tx
$db->beginTransaction();
try {
    $rm = CmControlFamilyService::removeFrameworkControlFromFamily($db, 1, 10483, $uidGlobal, 'P4 automated test');
    $fcStillExists = (int) $db->query('SELECT COUNT(*) FROM framework_controls WHERE id = 10483 AND deleted = 0')->fetchColumn();
    assert_check($fcStillExists === 1, 'TC-P4-04: Detaching #10483 preserves framework_controls row intact');
} finally {
    $db->rollBack();
}

// TC-P4-05: Scope isolation — invalid uid=0 rejected (fail-closed)
$scopeBlocked = false;
try {
    CmTraceabilityService::getFamilyHierarchy($db, 0, 1);
} catch (CmAuthorizationException $e) {
    $scopeBlocked = true;
}
assert_check($scopeBlocked, 'TC-P4-05: Fail-closed RBAC scope rejects uid=0');

db_close($db);

echo "\nSUMMARY: PASSED={$passed}, FAILED={$failed}\n";
exit($failed > 0 ? 1 : 0);
