<?php
declare(strict_types=1);

// Safety guard: MUST run ONLY on isolated mbrisk_test123
$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "TEST SAFETY FAILURE: gov_cm_phase3_ui_integration_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmImplementationService.php';
require_once __DIR__ . '/../includes/cm/CmRiskMappingAndAdapterService.php';

use Cm\CmImplementationService;
use Cm\CmRiskMappingAndAdapterService;

$passed = 0;
$failed = 0;

function p3_assert(string $label, bool $cond, string $detail = ''): void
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
p3_assert('SAFETY: Connected exclusively to mbrisk_test123', $dbName === 'mbrisk_test123', $dbName);

$libId = (int) $db->query('SELECT id FROM ce_control_library ORDER BY id ASC LIMIT 1')->fetchColumn();
$teamId = (int) $db->query('SELECT value FROM team ORDER BY value ASC LIMIT 1')->fetchColumn();
$riskId = (int) $db->query('SELECT id FROM risks ORDER BY id DESC LIMIT 1')->fetchColumn();

$implId = 0;
$mapId = 0;
$fwBridgeId = 0;

$cleanup = static function (PDO $db) use (&$mapId, &$implId, &$fwBridgeId): void {
    if ($mapId > 0) $db->exec("DELETE FROM cm_risk_control_mappings WHERE id = {$mapId}");
    if ($implId > 0) $db->exec("DELETE FROM cm_control_implementations WHERE id = {$implId}");
    if ($fwBridgeId > 0) $db->exec("DELETE FROM framework_controls WHERE id = {$fwBridgeId} AND control_origin = 'cm_bridge'");
};

try {
    // 1. Test retireRiskMapping preserves row & writes cm_audit_log
    $implId = CmImplementationService::createImplementation($db, [
        'library_control_id' => $libId,
        'scope_type' => 'TEAM',
        'scope_id' => 980701,
        'primary_team_id' => $teamId,
    ], 101);
    $fwBridgeId = (int) $db->query("SELECT framework_control_id FROM cm_control_implementations WHERE id = {$implId}")->fetchColumn();

    $mapId = CmRiskMappingAndAdapterService::createRiskMapping($db, [
        'risk_id' => $riskId,
        'implementation_id' => $implId,
        'stage' => 'current',
        'applicability' => 'applicable',
        'coverage_l' => 1.0,
        'coverage_i' => 1.0,
    ], 101);

    CmRiskMappingAndAdapterService::retireRiskMapping($db, $mapId, 102, 'No longer applicable in Phase 3 test');
    $status = (string) $db->query("SELECT workflow_status FROM cm_risk_control_mappings WHERE id = {$mapId}")->fetchColumn();
    $audCnt = (int) $db->query("SELECT COUNT(*) FROM cm_audit_log WHERE object_type = 'RISK_MAPPING' AND object_id = {$mapId} AND action = 'RETIRE'")->fetchColumn();
    p3_assert('P3-1: retireRiskMapping sets workflow_status=retired and logs RETIRE in cm_audit_log', $status === 'retired' && $audCnt >= 1, "status={$status}, aud={$audCnt}");

    // 2. Verify GOV-CM-07 feature flag & panel wiring in governance/index.php
    $govSrc = (string) file_get_contents(__DIR__ . '/../governance/index.php');
    p3_assert('P3-2: governance/index.php integrates Enterprise Controls behind gov_cm_unified_ui_enabled',
        strpos($govSrc, 'gov_cm_unified_ui_enabled') !== false
        && strpos($govSrc, 'controls-enterprise-view') !== false
        && strpos($govSrc, 'cm_enterprise_controls_panel.php') !== false
        && strpos($govSrc, 'Legacy / Imported Controls') !== false
    );

    // 3. Verify GOV-CM-08 UX enhancements across control-management/*
    $implSrc = (string) file_get_contents(__DIR__ . '/../control-management/implementations.php');
    $assSrc = (string) file_get_contents(__DIR__ . '/../control-management/assessments.php');
    $rmSrc = (string) file_get_contents(__DIR__ . '/../control-management/risk_mappings.php');
    $audSrc = (string) file_get_contents(__DIR__ . '/../control-management/audit.php');

    p3_assert('P3-3: implementations.php has supporting_team_ids[] and override_measure_team UI form',
        strpos($implSrc, 'supporting_team_ids[]') !== false
        && strpos($implSrc, 'value="override_measure_team"') !== false
        && strpos($implSrc, 'library_control_id') !== false
    );
    p3_assert('P3-4: assessments.php has Evidence upload/download wiring & Submitter dropdown',
        strpos($assSrc, 'api/evidence.php') !== false
        && strpos($assSrc, 'cm-ev-upload-form') !== false
        && strpos($assSrc, '<select name="submitted_by"') !== false
    );
    p3_assert('P3-5: risk_mappings.php has retire_mapping action & UTF-8 safe mb_substr',
        strpos($rmSrc, 'retire_mapping') !== false
        && strpos($rmSrc, 'mb_substr') !== false
    );
    p3_assert('P3-6: audit.php supports object_id filter & word-break formatting',
        strpos($audSrc, 'object_id') !== false
        && strpos($audSrc, 'word-break:break-word') !== false
    );

} finally {
    $cleanup($db);
    db_close($db);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
