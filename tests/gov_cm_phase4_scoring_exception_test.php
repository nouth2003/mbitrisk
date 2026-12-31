<?php
declare(strict_types=1);

// Safety guard: MUST run ONLY on isolated mbrisk_test123
$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "TEST SAFETY FAILURE: gov_cm_phase4_scoring_exception_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ce_pipeline.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmCatalogService.php';
require_once __DIR__ . '/../includes/cm/CmImplementationService.php';
require_once __DIR__ . '/../includes/cm/CmOceEngine.php';
require_once __DIR__ . '/../includes/cm/CmRiskMappingAndAdapterService.php';

use Cm\CmAuthorizationException;
use Cm\CmCatalogService;
use Cm\CmImplementationService;
use Cm\CmOceEngine;
use Cm\CmRiskMappingAndAdapterService;
use Cm\CmValidationException;

$passed = 0;
$failed = 0;

function p4_assert(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

$db = db_open();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
p4_assert('SAFETY: Connected exclusively to mbrisk_test123', $dbName === 'mbrisk_test123', $dbName);

$libId = (int) $db->query('SELECT id FROM ce_control_library ORDER BY id ASC LIMIT 1')->fetchColumn();
$teamId = (int) $db->query('SELECT value FROM team ORDER BY value ASC LIMIT 1')->fetchColumn();
$riskId = (int) $db->query('SELECT id FROM risks ORDER BY id DESC LIMIT 1')->fetchColumn();

$prevLiveFlag = $db->query('SELECT value FROM settings WHERE name = "cm_ce_live_sync_enabled" LIMIT 1')->fetchColumn();
$measureId = 0;
$implId = 0;
$caId = 0;
$mapId = 0;
$rcaId = 0;
$fwBridgeId = 0;
$tag = 'P4_' . time();

$cleanup = static function (PDO $db) use (&$rcaId, &$mapId, &$caId, &$implId, &$measureId, &$fwBridgeId, $riskId, $prevLiveFlag): void {
    if ($fwBridgeId > 0) {
        $db->exec("DELETE FROM risk_control_effectiveness WHERE risk_id = {$riskId} AND control_id = {$fwBridgeId}");
        $db->exec("DELETE FROM ce_effectiveness_audit_log WHERE risk_id = {$riskId} AND control_id = {$fwBridgeId}");
    }
    if ($rcaId > 0) $db->exec("DELETE FROM cm_risk_control_assessments WHERE id = {$rcaId}");
    if ($mapId > 0) $db->exec("DELETE FROM cm_risk_control_mappings WHERE id = {$mapId}");
    if ($caId > 0) $db->exec("DELETE FROM cm_control_assessments WHERE id = {$caId}");
    if ($implId > 0) {
        $db->exec("DELETE FROM cm_measure_assessments WHERE implementation_measure_id IN (SELECT id FROM cm_implementation_measures WHERE implementation_id = {$implId})");
        $db->exec("DELETE FROM cm_control_implementations WHERE id = {$implId}");
    }
    if ($measureId > 0) {
        $db->exec("DELETE FROM cm_control_measure_map WHERE measure_id = {$measureId}");
        $db->exec("DELETE FROM cm_measure_catalog WHERE id = {$measureId}");
    }
    if ($fwBridgeId > 0) {
        $db->exec("DELETE FROM framework_controls WHERE id = {$fwBridgeId} AND control_origin = 'cm_bridge'");
    }
    if ($prevLiveFlag !== false) {
        $db->prepare('UPDATE settings SET value = :v WHERE name = "cm_ce_live_sync_enabled"')->execute([':v' => $prevLiveFlag]);
    }
};

try {
    // Enable live sync in mbrisk_test123 for GOV-CM-09 test
    $db->exec('INSERT INTO settings (name, value) VALUES ("cm_ce_live_sync_enabled", "1") ON DUPLICATE KEY UPDATE value = "1"');

    // Create critical measure + implementation
    $measureId = CmCatalogService::createMeasure($db, [
        'measure_code' => $tag . '_CRIT',
        'measure_name' => 'Phase 4 Critical Measure',
        'default_criticality' => 'critical',
    ], 101);
    CmCatalogService::approveMeasure($db, $measureId, 102, 1);
    CmCatalogService::mapMeasureToControl($db, [
        'library_control_id' => $libId,
        'measure_id' => $measureId,
        'criticality' => 'critical',
        'weight_l' => 1.0,
        'weight_i' => 1.0,
    ], 101);

    $implId = CmImplementationService::createImplementation($db, [
        'library_control_id' => $libId,
        'scope_type' => 'TEAM',
        'scope_id' => 980901,
        'primary_team_id' => $teamId,
    ], 101);
    $fwBridgeId = (int) $db->query("SELECT framework_control_id FROM cm_control_implementations WHERE id = {$implId}")->fetchColumn();
    $imId = (int) $db->query("SELECT id FROM cm_implementation_measures WHERE implementation_id = {$implId} LIMIT 1")->fetchColumn();

    // GOV-CM-10 Test 1: Maker-Checker SoD blocks self-approving exception
    $sodBlocked = false;
    try {
        CmOceEngine::grantApprovedException($db, $imId, 101, 101, date('Y-m-d', strtotime('+30 days')), 'Self approve attempt');
    } catch (CmAuthorizationException $e) {
        $sodBlocked = true;
    }
    p4_assert('E1: grantApprovedException blocks Maker-Checker SoD self-approval', $sodBlocked);

    // GOV-CM-10 Test 2: Critical measure TTL > 90 days rejected (BLK-03B Option A)
    $ttlBlocked = false;
    try {
        CmOceEngine::grantApprovedException($db, $imId, 101, 102, date('Y-m-d', strtotime('+120 days')), 'Too long for critical');
    } catch (CmValidationException $e) {
        $ttlBlocked = strpos($e->getMessage(), '90 days') !== false;
    }
    p4_assert('E2: Critical measure exception > 90 days rejected per BLK-03B', $ttlBlocked);

    // GOV-CM-10 Test 3: Valid critical exception (<= 90 days) succeeds & logs EXCEPTION_APPROVE
    $expDate = date('Y-m-d', strtotime('+45 days'));
    $exRes = CmOceEngine::grantApprovedException($db, $imId, 101, 102, $expDate, 'Approved compensating WAF control');
    $audEx = (int) $db->query("SELECT COUNT(*) FROM cm_audit_log WHERE object_type = 'EXCEPTION' AND object_id = {$imId} AND action = 'EXCEPTION_APPROVE'")->fetchColumn();
    p4_assert('E3: Valid 45-day critical exception granted & audited', $exRes['exception_expires_at'] === $expDate && $audEx >= 1);

    // GOV-CM-10 Test 4: expireElapsedExceptions auto-reverts when today > expiry
    $futureToday = date('Y-m-d', strtotime('+60 days'));
    $reverted = CmOceEngine::expireElapsedExceptions($db, $futureToday);
    $imAfter = $db->query("SELECT exception_id, implementation_status FROM cm_implementation_measures WHERE id = {$imId}")->fetch(PDO::FETCH_ASSOC);
    p4_assert('E4: expireElapsedExceptions auto-reverts elapsed exception to NOT_IMPLEMENTED',
        $reverted >= 1 && $imAfter['exception_id'] === null && $imAfter['implementation_status'] === 'NOT_IMPLEMENTED'
    );

    // GOV-CM-09 Test 5: Live CE Sync writes rce + ce_effectiveness_audit_log + triggers risk_scoring recalculation
    $db->prepare('INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, oce_l, oce_i, assessment_state, workflow_status, assessor_id, approver_id, approved_at) VALUES (:im, "2026-Q4", 0.70, 0.70, "VALIDATED", "approved", 101, 102, NOW())')
        ->execute([':im' => $imId]);
    $caId = CmOceEngine::createAndApproveControlAssessment($db, $implId, '2026-Q4', 101, 102, '2027-12-31');
    $mapId = CmRiskMappingAndAdapterService::createRiskMapping($db, [
        'risk_id' => $riskId,
        'implementation_id' => $implId,
        'stage' => 'current',
        'applicability' => 'applicable',
        'coverage_l' => 1.0,
        'coverage_i' => 1.0,
    ], 101);

    $syncRes = CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce($db, $mapId, $caId, 101, 102, false);
    $rcaId = (int) ($syncRes['rca_id'] ?? 0);
    $ceAudCnt = (int) $db->query("SELECT COUNT(*) FROM ce_effectiveness_audit_log WHERE risk_id = {$riskId} AND control_id = {$fwBridgeId}")->fetchColumn();
    p4_assert('S1: Live CE Sync writes rce, logs 2 ce_effectiveness_audit_log rows (L/I), and triggers risk_scoring recalc',
        ($syncRes['status'] ?? '') === 'SYNCED'
        && $ceAudCnt === 2
        && ($syncRes['risk_scoring_recalculated'] ?? false) === true,
        json_encode($syncRes) . " ceAud={$ceAudCnt}"
    );

    // Verify CE pipeline mode untouched
    p4_assert('S2: CE_PIPELINE_MODE remains phase4_unified (zero engine edits)', CE_PIPELINE_MODE === 'phase4_unified');

} finally {
    $cleanup($db);
    db_close($db);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
