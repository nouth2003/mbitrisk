<?php
declare(strict_types=1);

/**
 * P6 Automated Verification Suite — Legacy / Imported Controls Hybrid Details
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
require_once __DIR__ . '/../includes/cm/CmTraceabilityService.php';

use Cm\CmTraceabilityService;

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

$uidGlobal = 9;

// TC-P6-01: Page-batched inline traceability for a 25-row Legacy page including #10475
$pageIds = $db->query("SELECT id FROM framework_controls WHERE deleted = 0 AND COALESCE(control_origin, '') <> 'cm_bridge' ORDER BY id DESC LIMIT 25")->fetchAll(PDO::FETCH_COLUMN);
$pageIds = array_map('intval', $pageIds);
if (!in_array(10475, $pageIds, true)) {
    $pageIds[0] = 10475;
}

$t0 = microtime(true);
$batch = CmTraceabilityService::getLegacyTraceabilityBatch($db, $uidGlobal, $pageIds);
$elapsedMs = round((microtime(true) - $t0) * 1000, 2);

assert_check(count($batch) === count($pageIds), 'TC-P6-01a: Batched loader returned all 25 Legacy Controls in scope');
assert_check($elapsedMs < 500.0, "TC-P6-01b: 25-row page batch executed in {$elapsedMs}ms (<500ms budget)");

// TC-P6-02: Verify #10475 inline hierarchy (Families + 4 Enterprise Controls + 4 Catalog Measures)
$t10475 = $batch[10475] ?? null;
assert_check($t10475 !== null, 'TC-P6-02a: Legacy #10475 present in batch result');
assert_check(count($t10475['legacy_control']['direct_families'] ?? []) === 2, 'TC-P6-02b: #10475 has 2 direct Control Families (M:N)');
assert_check((int) ($t10475['summary']['approved_mappings'] ?? 0) === 4, 'TC-P6-02c: #10475 has 4 approved Enterprise Security Controls');
assert_check((int) ($t10475['summary']['distinct_measures'] ?? 0) === 4, 'TC-P6-02d: #10475 exposes 4 distinct L3 Control Measures inline');

// TC-P6-03: Verify unmapped Legacy Control shows explicit 0 mappings & 0 measures (zero fake duplication)
$unmappedFound = false;
foreach ($batch as $fcId => $item) {
    if ($fcId !== 10475 && (int) $item['summary']['total_mappings'] === 0 && (int) $item['summary']['distinct_measures'] === 0) {
        $unmappedFound = true;
        break;
    }
}
assert_check($unmappedFound, 'TC-P6-03: Unmapped grandfathered Legacy controls show 0 mappings & 0 fake Measures');

// TC-P6-04: Verify Legacy Grandfathering invariants (#10475, #10488-#10491, 3,056 FC, 1,329 RCE untouched)
$fcCnt = (int) $db->query('SELECT COUNT(*) FROM framework_controls')->fetchColumn();
$rceCnt = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
assert_check($fcCnt === 3056, 'TC-P6-04a: framework_controls count immutable (3,056)');
assert_check($rceCnt === 1329, 'TC-P6-04b: risk_control_effectiveness count immutable (1,329)');

// TC-P6-05: Fail-closed RBAC scope rejects uid=0
$emptyUnauth = CmTraceabilityService::getLegacyTraceabilityBatch($db, 0, [10475]);
assert_check($emptyUnauth === [], 'TC-P6-05: Fail-closed scope returns empty array for uid=0');

echo "\nSUMMARY: PASSED={$passed}, FAILED={$failed}\n";
exit($failed > 0 ? 1 : 0);
