<?php
declare(strict_types=1);

// Safety guard: MUST run ONLY on isolated mbrisk_test123
$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "TEST SAFETY FAILURE: gov_cm_05_cc01_bridge_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmCatalogService.php';
require_once __DIR__ . '/../includes/cm/CmImplementationService.php';
require_once __DIR__ . '/../includes/cm/CmOceEngine.php';
require_once __DIR__ . '/../includes/cm/CmRiskMappingAndAdapterService.php';

use Cm\CmCatalogService;
use Cm\CmImplementationService;
use Cm\CmOceEngine;
use Cm\CmRiskMappingAndAdapterService;

$passed = 0;
$failed = 0;

function g5_assert(string $label, bool $cond, string $detail = ''): void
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
g5_assert('SAFETY: Connected exclusively to mbrisk_test123', $dbName === 'mbrisk_test123', $dbName);

$libCtrl = $db->query('SELECT id, control_id FROM ce_control_library ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$libId = (int) ($libCtrl['id'] ?? 0);
$libCode = (string) ($libCtrl['control_id'] ?? '');
$teamId = (int) $db->query('SELECT value FROM team ORDER BY value ASC LIMIT 1')->fetchColumn();
$riskId = (int) $db->query('SELECT id FROM risks ORDER BY id DESC LIMIT 1')->fetchColumn();

$impl1 = 0;
$impl2 = 0;
$measureId = 0;
$mapId = 0;
$caId = 0;
$rcaId = 0;
$fwBridgeId = 0;
$scopeId1 = 980501;
$scopeId2 = 980502;
$tag = 'G5_' . time();

$cleanup = static function (PDO $db) use (&$rcaId, &$mapId, &$caId, &$impl1, &$impl2, &$measureId, &$fwBridgeId, $riskId): void {
    if ($fwBridgeId > 0) {
        $db->exec("DELETE FROM risk_control_effectiveness WHERE risk_id = {$riskId} AND control_id = {$fwBridgeId}");
    }
    if ($rcaId > 0) $db->exec("DELETE FROM cm_risk_control_assessments WHERE id = {$rcaId}");
    if ($mapId > 0) $db->exec("DELETE FROM cm_risk_control_mappings WHERE id = {$mapId}");
    if ($caId > 0) $db->exec("DELETE FROM cm_control_assessments WHERE id = {$caId}");
    foreach ([$impl1, $impl2] as $iid) {
        if ($iid > 0) {
            $db->exec("DELETE FROM cm_measure_assessments WHERE implementation_measure_id IN (SELECT id FROM cm_implementation_measures WHERE implementation_id = {$iid})");
            $db->exec("DELETE FROM cm_control_implementations WHERE id = {$iid}");
        }
    }
    if ($measureId > 0) {
        $db->exec("DELETE FROM cm_control_measure_map WHERE measure_id = {$measureId}");
        $db->exec("DELETE FROM cm_measure_catalog WHERE id = {$measureId}");
    }
    if ($fwBridgeId > 0) {
        $db->exec("DELETE FROM framework_controls WHERE id = {$fwBridgeId} AND control_origin = 'cm_bridge'");
    }
};

try {
    $measureId = CmCatalogService::createMeasure($db, [
        'measure_code' => $tag . '_M1',
        'measure_name' => 'GOV-CM-05 Bridge Test Measure',
        'default_criticality' => 'normal',
    ], 101);
    CmCatalogService::approveMeasure($db, $measureId, 102, 1);
    CmCatalogService::mapMeasureToControl($db, [
        'library_control_id' => $libId,
        'measure_id' => $measureId,
        'weight_l' => 1.0,
        'weight_i' => 1.0,
    ], 101);

    // T1: createImplementation WITHOUT framework_control_id -> auto-creates CC-01 bridge
    $impl1 = CmImplementationService::createImplementation($db, [
        'library_control_id' => $libId,
        'scope_type' => 'TEAM',
        'scope_id' => $scopeId1,
        'primary_team_id' => $teamId,
    ], 101);
    $fwBridgeId = (int) $db->query("SELECT framework_control_id FROM cm_control_implementations WHERE id = {$impl1}")->fetchColumn();
    $fwOrigin = (string) $db->query("SELECT control_origin FROM framework_controls WHERE id = {$fwBridgeId}")->fetchColumn();
    g5_assert('B1: createImplementation auto-creates CC-01 bridge (framework_control_id > 0, origin=cm_bridge)',
        $fwBridgeId > 0 && $fwOrigin === 'cm_bridge',
        "fwId={$fwBridgeId}, origin={$fwOrigin}"
    );

    // T2: Second implementation for SAME library_control_id reuses SAME bridge row (1:1 idempotent)
    $impl2 = CmImplementationService::createImplementation($db, [
        'library_control_id' => $libId,
        'scope_type' => 'TEAM',
        'scope_id' => $scopeId2,
        'primary_team_id' => $teamId,
    ], 101);
    $fwBridgeId2 = (int) $db->query("SELECT framework_control_id FROM cm_control_implementations WHERE id = {$impl2}")->fetchColumn();
    g5_assert('B2: Second implementation reuses 1:1 bridge row idempotently', $fwBridgeId2 === $fwBridgeId);

    // T3: Approved CE Adapter Shadow & Live Sync succeed using auto-bridged framework_control_id
    $imId = (int) $db->query("SELECT id FROM cm_implementation_measures WHERE implementation_id = {$impl1} LIMIT 1")->fetchColumn();
    $db->prepare('INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, oce_l, oce_i, assessment_state, workflow_status, assessor_id, approver_id, approved_at) VALUES (:im, "2026-Q4", 0.70, 0.70, "VALIDATED", "approved", 101, 102, NOW())')
        ->execute([':im' => $imId]);
    $caId = CmOceEngine::createAndApproveControlAssessment($db, $impl1, '2026-Q4', 101, 102, '2027-12-31');
    $mapId = CmRiskMappingAndAdapterService::createRiskMapping($db, [
        'risk_id' => $riskId,
        'implementation_id' => $impl1,
        'stage' => 'current',
        'applicability' => 'applicable',
        'coverage_l' => 1.0,
        'coverage_i' => 1.0,
    ], 101);

    $syncRes = CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce($db, $mapId, $caId, 101, 102, true);
    $rcaId = (int) ($syncRes['rca_id'] ?? 0);
    g5_assert('B3: Approved CE Adapter succeeds without CC-01 error on auto-bridged implementation',
        ($syncRes['status'] ?? '') === 'SHADOW_RECORDED' && $rcaId > 0,
        json_encode($syncRes)
    );

    // T4: Audit log recorded CREATE_CC01_BRIDGE
    $audCnt = (int) $db->query("SELECT COUNT(*) FROM cm_audit_log WHERE object_type = 'FRAMEWORK_BRIDGE' AND object_id = {$fwBridgeId} AND action = 'CREATE_CC01_BRIDGE'")->fetchColumn();
    g5_assert('B4: CREATE_CC01_BRIDGE recorded in immutable cm_audit_log', $audCnt >= 1);

} finally {
    $cleanup($db);
    db_close($db);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
