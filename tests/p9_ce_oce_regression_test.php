<?php
declare(strict_types=1);

/**
 * P9 — Mandatory 12-Point CE/OCE Compatibility & 0.0000-Delta Regression Suite
 * Runs STRICTLY against mbrisk_test123 (zero production code or mbriskdata writes).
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
require_once __DIR__ . '/../includes/ce_pipeline.php';
require_once __DIR__ . '/../includes/ce_aggregation_safeguards.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmOceEngine.php';
require_once __DIR__ . '/../includes/cm/CmControlFamilyService.php';

use Cm\CmOceEngine;
use Cm\CmControlFamilyService;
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

// TC-P9-01 & TC-P9-03: Row counts of risks (598), RCE (1,329), risk_controls (200), cm_risk_control_mappings (2)
assert_check((int) $db->query('SELECT COUNT(*) FROM risks')->fetchColumn() === 598, 'TC-P9-01: risks count = 598');
assert_check((int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn() === 1329, 'TC-P9-03a: risk_control_effectiveness count = 1,329');
assert_check((int) $db->query('SELECT COUNT(*) FROM risk_controls')->fetchColumn() === 200, 'TC-P9-03b: risk_controls count = 200');
assert_check((int) $db->query('SELECT COUNT(*) FROM cm_risk_control_mappings')->fetchColumn() === 2, 'TC-P9-03c: cm_risk_control_mappings count = 2');

// TC-P9-04: Legacy ID (#10475 = 3 RCE), CC01 bridges (#10488-#10491), 9 active placeholders (18 RCE)
$rce10475 = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness WHERE control_id = 10475')->fetchColumn();
$phRce = (int) $db->query("SELECT COUNT(*) FROM risk_control_effectiveness rce INNER JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = rce.control_id WHERE lcr.classification = 'PLACEHOLDER' AND lcr.lifecycle_status = 'ACTIVE'")->fetchColumn();
$bridges = array_map('intval', $db->query('SELECT framework_control_id FROM cm_control_implementations ORDER BY id ASC')->fetchAll(PDO::FETCH_COLUMN));
assert_check($rce10475 === 3, 'TC-P9-04a: Legacy #10475 RCE rows = 3');
assert_check($phRce === 18, 'TC-P9-04b: 9 active placeholders RCE rows = 18');
assert_check($bridges === [10488, 10489, 10490, 10491], 'TC-P9-04c: CC01 bridges #10488-#10491 immutable');

// TC-P9-05: Historical snapshot integrity (157 risk_review_snapshots)
assert_check((int) $db->query('SELECT COUNT(*) FROM risk_review_snapshots')->fetchColumn() === 157, 'TC-P9-05: risk_review_snapshots count = 157');

// TC-P9-06: Protected CE/OCE constants & SHA-256 hashes vs P2.1 baseline
assert_check(CE_PIPELINE_MODE === 'phase4_unified', 'TC-P9-06a: CE_PIPELINE_MODE === phase4_unified');
assert_check(abs(CE_TOTAL_CAP_DEFAULT - 0.95) < 1e-9, 'TC-P9-06b: CE_TOTAL_CAP_DEFAULT === 0.95');
assert_check(abs(CE_CORRELATION_FACTOR_DEFAULT - 0.7) < 1e-9, 'TC-P9-06c: rho === 0.7');
assert_check(abs(CE_DAMPENING_ALPHA_DEFAULT - 0.5) < 1e-9, 'TC-P9-06d: alpha === 0.5');

$expectedHashes = [
    __DIR__ . '/../includes/ce_pipeline.php' => '4900063b50562cb4580a5e1fa3865d21239b737cfd68c165a961bf28de93028b',
    __DIR__ . '/../includes/ce_aggregation_safeguards.php' => '9df6ab7a9ab7015ef5c10009554a197de85ea0f90eba9a2d3a253e6d6cacc02f',
    __DIR__ . '/../includes/cm/CmOceEngine.php' => 'b40d66c5f0e70106eebbf436797ed376e39388f45cea677958830243cc6cf94c',
    __DIR__ . '/../includes/cm/CmRiskMappingAndAdapterService.php' => 'ffca3ec9beb23f28eb0f294cf36a502970b5c42909880473299da5b6bd12fbe0',
];
foreach ($expectedHashes as $path => $expected) {
    $actual = hash_file('sha256', $path);
    assert_check($actual === $expected, 'TC-P9-06e: SHA-256 unchanged for ' . basename($path));
}

// TC-P9-02, TC-P9-07, TC-P9-10: Deterministic OCE calculation & Critical Measure Gate (0.10 / 0.30)
$rules = CmOceEngine::loadActiveGateRules($db);
$calcValid = CmOceEngine::computeControlOce([
    ['measure_id' => 2, 'assessment_state' => 'VALIDATED', 'criticality' => 'critical', 'weight_l' => 0.7, 'weight_i' => 0.7, 'oce_l' => 0.9, 'oce_i' => 0.9],
    ['measure_id' => 3, 'assessment_state' => 'VALIDATED', 'criticality' => 'normal',   'weight_l' => 0.3, 'weight_i' => 0.3, 'oce_l' => 0.5, 'oce_i' => 0.5],
], $rules);
assert_check($calcValid['final_oce_l'] === 0.78 && $calcValid['gate_l'] === null, 'TC-P9-02/07a: Deterministic weighted OCE = 0.7800');

$calcInc = CmOceEngine::computeControlOce([
    ['measure_id' => 2, 'assessment_state' => 'NOT_APPLICABLE', 'criticality' => 'critical', 'weight_l' => 1.0, 'weight_i' => 1.0, 'oce_l' => 0.0, 'oce_i' => 0.0],
], $rules);
assert_check($calcInc['incomplete_flag'] === 1, 'TC-P9-07b: SUM(weight)=0 sets incomplete_flag = 1');

$calcGateFailed = CmOceEngine::computeControlOce([
    ['measure_id' => 2, 'assessment_state' => 'FAILED',    'criticality' => 'critical', 'weight_l' => 0.7, 'weight_i' => 0.7, 'oce_l' => 0.0, 'oce_i' => 0.0],
    ['measure_id' => 3, 'assessment_state' => 'VALIDATED', 'criticality' => 'normal',   'weight_l' => 0.3, 'weight_i' => 0.3, 'oce_l' => 0.9, 'oce_i' => 0.9],
], $rules);
assert_check($calcGateFailed['gate_l'] === 0.1 && $calcGateFailed['final_oce_l'] === 0.1, 'TC-P9-10a: Critical Measure Gate cap = 0.1000 on FAILED');

$calcGateNotAssessed = CmOceEngine::computeControlOce([
    ['measure_id' => 2, 'assessment_state' => 'NOT_ASSESSED', 'criticality' => 'critical', 'weight_l' => 0.5, 'weight_i' => 0.5, 'oce_l' => 0.0, 'oce_i' => 0.0],
    ['measure_id' => 3, 'assessment_state' => 'VALIDATED',    'criticality' => 'normal',   'weight_l' => 0.5, 'weight_i' => 0.5, 'oce_l' => 0.9, 'oce_i' => 0.9],
], $rules);
assert_check($calcGateNotAssessed['gate_l'] === 0.3 && $calcGateNotAssessed['final_oce_l'] === 0.3, 'TC-P9-10b: Critical Measure Gate cap = 0.3000 on NOT_ASSESSED');

// TC-P9-08 & TC-P9-09: Multi-Family M:N invariance & idempotent duplicate pair handling (rolled-back tx)
$db->beginTransaction();
try {
    CmControlFamilyService::importControlsToFamily($db, 1, [69], 9);
    $dupRes = CmControlFamilyService::importControlsToFamily($db, 1, [69], 9);
    CmControlFamilyService::importControlsToFamily($db, 2, [69], 9);
    assert_check(in_array(69, $dupRes['already_present'], true), 'TC-P9-08: Duplicate active Family pair handled idempotently');
    $rceAfter = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
    $msrAfter = (int) $db->query('SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id = 69')->fetchColumn();
    assert_check($rceAfter === 1329 && $msrAfter === 2, 'TC-P9-09: Multi-Family M:N produces 0.0000 change in RCE & Measure count');
} finally {
    $db->rollBack();
}

// TC-P9-11: Maker-Checker SoD in CmOceEngine & risk_approvals preserved (12,278)
$sodBlocked = false;
try {
    CmOceEngine::createAndApproveControlAssessment($db, 1, '2026-Q4', 9, 9);
} catch (CmAuthorizationException $e) {
    $sodBlocked = true;
}
assert_check($sodBlocked, 'TC-P9-11a: CmOceEngine SoD blocks self-approval');
assert_check((int) $db->query('SELECT COUNT(*) FROM risk_approvals')->fetchColumn() === 12278, 'TC-P9-11b: risk_approvals count = 12,278');

// TC-P9-12: Feature flags & rollback readiness verified
$liveSync = (string) $db->query("SELECT value FROM settings WHERE name = 'cm_ce_live_sync_enabled'")->fetchColumn();
$cfFlag = (string) $db->query("SELECT value FROM settings WHERE name = 'gov_control_family_ui_enabled'")->fetchColumn();
assert_check($liveSync === '1' && $cfFlag === '1', 'TC-P9-12: Protected feature flags intact & ready for <1s rollback');

echo "\nSUMMARY: PASSED={$passed}, FAILED={$failed}\n";
exit($failed > 0 ? 1 : 0);
