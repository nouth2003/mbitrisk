<?php
declare(strict_types=1);

/**
 * P8 Automated Verification Suite — Implementation & Team Ownership Integration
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
use Cm\CmScopeService;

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

// TC-P8-01: Existing 4 implementations, 4 CC01 bridges (#10488-#10491), 4 Primary teams, 5 impl measures immutable
$impls = $db->query('SELECT id, library_control_id, primary_team_id, framework_control_id FROM cm_control_implementations ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
assert_check(count($impls) === 4, 'TC-P8-01a: cm_control_implementations count = 4');
$fwBridges = array_map(static fn(array $r): int => (int) $r['framework_control_id'], $impls);
assert_check($fwBridges === [10488, 10489, 10490, 10491], 'TC-P8-01b: CC01 bridges #10488-#10491 preserved');

$imCnt = (int) $db->query('SELECT COUNT(*) FROM cm_implementation_measures')->fetchColumn();
$itCnt = (int) $db->query("SELECT COUNT(*) FROM cm_implementation_teams WHERE assignment_type = 'PRIMARY'")->fetchColumn();
$rcmCnt = (int) $db->query('SELECT COUNT(*) FROM cm_risk_control_mappings')->fetchColumn();
assert_check($imCnt === 5, 'TC-P8-01c: cm_implementation_measures count = 5');
assert_check($itCnt === 4, 'TC-P8-01d: cm_implementation_teams PRIMARY count = 4');
assert_check($rcmCnt === 2, 'TC-P8-01e: cm_risk_control_mappings count = 2 (risks 1592, 2999)');

// TC-P8-02: L1 Control Family attaches cleanly to Implementation #1 (library_control_id = 55 -> Family #1)
$fams55 = CmControlFamilyService::getActiveFamiliesByEnterpriseControlIds($db, [55])[55] ?? [];
assert_check(count($fams55) === 1 && (int) $fams55[0]['id'] === 1, 'TC-P8-02: Implementation #1 resolves to L1 Control Family #1');

// TC-P8-03: Zero auto-created implementations for unmapped Legacy Controls
$legacyImplCount = (int) $db->query(
    'SELECT COUNT(*) FROM cm_control_implementations ci INNER JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = ci.framework_control_id'
)->fetchColumn();
assert_check($legacyImplCount === 0, 'TC-P8-03: Zero auto-created implementations on Legacy Registry controls');

// TC-P8-04: Fail-closed implementationWhereSql for uid=0
assert_check(CmScopeService::implementationWhereSql($db, 0, 'ci') === '1=0', 'TC-P8-04: Fail-closed implementation scope returns 1=0 for uid=0');

echo "\nSUMMARY: PASSED={$passed}, FAILED={$failed}\n";
exit($failed > 0 ? 1 : 0);
