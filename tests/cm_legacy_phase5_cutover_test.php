<?php
declare(strict_types=1);

/**
 * Automated Verification Suite for Legacy Control Management Phase 5 — Atomic CE Cutover & Rollback.
 * Self-contained fixtures on isolated DB_DATABASE=mbrisk_test123 (NEVER production mbriskdata!).
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: cm_legacy_phase5_cutover_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

define('IN_SIMPLERISK', true);
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/cm/CmAuditService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmScopeService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmOceEngine.php');
require_once realpath(__DIR__ . '/../includes/cm/CmRiskMappingAndAdapterService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyCutoverGuard.php');

use Cm\CmAuthorizationException;
use Cm\CmConflictException;
use Cm\CmLegacyCutoverGuard;
use Cm\CmOceEngine;
use Cm\CmRiskMappingAndAdapterService;
use Cm\CmValidationException;

$db = db_open();
if ((string) $db->query('SELECT DATABASE()')->fetchColumn() !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: Connected DB mismatch\n");
    exit(2);
}

$passed = 0;
$failed = 0;
$assert = static function (string $id, bool $cond, string $detail = '') use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "  [PASS] {$id}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    } else {
        $failed++;
        echo "  [FAIL] {$id}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

echo "=== Legacy Control Management Phase 5 — Atomic CE Cutover Suite (DB: mbrisk_test123) ===\n";

$cleanupIds = [
    'user_id' => 0,
    'fc_ids' => [],
    'ent_id' => 0,
    'impl_id' => 0,
    'm_id' => 0,
    'im_id' => 0,
    'rcm_id' => 0,
    'risk_id' => 5001,
    'rce_ids' => [],
    'audit_min_id' => (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM cm_audit_log')->fetchColumn(),
];
$origLiveSync = (string) $db->query("SELECT value FROM settings WHERE name = 'cm_ce_live_sync_enabled' LIMIT 1")->fetchColumn();

try {
    $makerUid = 9;
    $globalRoleId = (int) $db->query("SELECT id FROM roles WHERE slug = 'GLOBAL_ADMIN' LIMIT 1")->fetchColumn();
    $db->exec("DELETE FROM role_scopes WHERE user_id IN (SELECT value FROM user WHERE username = 'p5_cutover_checker')");
    $db->exec("DELETE FROM user WHERE username = 'p5_cutover_checker'");
    $db->exec("INSERT INTO user (enabled, type, username, name, email, password, admin, role_id) VALUES (1, 'simplerisk', 'p5_cutover_checker', 'P5 Cutover Checker', 'p5chk@test.local', 'x', 1, {$globalRoleId})");
    $checkerUid = (int) $db->lastInsertId();
    $cleanupIds['user_id'] = $checkerUid;
    $db->exec("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES ({$checkerUid}, {$globalRoleId}, 'GLOBAL', NULL, NULL)");

    $db->exec("INSERT INTO settings (name, value) VALUES ('cm_ce_live_sync_enabled', '1') ON DUPLICATE KEY UPDATE value = '1'");

    // Use existing synthetic Risk #5001 + clean RCE for deterministic cutover test
    $riskId = 5001;
    $db->exec("DELETE FROM risk_control_effectiveness WHERE risk_id = {$riskId}");

    $db->exec("INSERT INTO framework_controls (short_name, description, is_implicit, definition_source, deleted) VALUES ('Legacy mitigation #P5', 'Synthetic placeholder', 1, 'manual', 0)");
    $fcLegacyId = (int) $db->lastInsertId();
    $cleanupIds['fc_ids'][] = $fcLegacyId;
    $db->exec("INSERT INTO risk_control_effectiveness (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, ce_likelihood, ce_impact, status, lifecycle_status, ce_source) VALUES ({$riskId}, {$fcLegacyId}, 0.7000, 0.7000, 0.7000, 0.7000, 'current', 'approved', 'manual')");
    $legacyRceId = (int) $db->lastInsertId();
    $cleanupIds['rce_ids'][] = $legacyRceId;
    $preLegacySnapshot = $db->query("SELECT * FROM risk_control_effectiveness WHERE id = {$legacyRceId}")->fetch(PDO::FETCH_ASSOC);

    // Seed Enterprise Control + CC-01 Bridge + Implementation + Measure
    $db->exec("INSERT INTO ce_control_library (control_id, title, domain, status, approval_status, version) VALUES ('ISO27001-A.5.15-P5', 'Access Control P5', 'KS tổ chức/vận hành', 'active', 'approved', 1)");
    $entId = (int) $db->lastInsertId();
    $cleanupIds['ent_id'] = $entId;
    $db->exec("INSERT INTO framework_controls (short_name, description, is_implicit, definition_source, control_origin, deleted) VALUES ('ISO27001-A.5.15-P5 Bridge', 'CC-01 bridge', 0, 'manual', 'cm_bridge', 0)");
    $fcBridgeId = (int) $db->lastInsertId();
    $cleanupIds['fc_ids'][] = $fcBridgeId;
    $db->exec("INSERT INTO cm_control_implementations (library_control_id, library_version, scope_type, scope_id, primary_team_id, framework_control_id, status, assessment_cycle, created_by, updated_by) VALUES ({$entId}, 1, 'ORGANIZATION', 0, 1, {$fcBridgeId}, 'active', 'quarterly', {$makerUid}, {$makerUid})");
    $implId = (int) $db->lastInsertId();
    $cleanupIds['impl_id'] = $implId;

    $db->exec("INSERT INTO cm_measure_catalog (measure_code, measure_name, measure_type, default_criticality, effective_from, lifecycle_status, created_by) VALUES ('P5-M1', 'Access Enforcement P5', 'preventive', 'normal', '2026-12-21', 'approved', {$makerUid})");
    $mId = (int) $db->lastInsertId();
    $cleanupIds['m_id'] = $mId;
    $db->exec("INSERT INTO cm_control_measure_map (library_control_id, measure_id, criticality, weight_l, weight_i, effective_from) VALUES ({$entId}, {$mId}, 'normal', 1.00, 1.00, '2026-12-21')");
    $db->exec("INSERT INTO cm_implementation_measures (implementation_id, measure_id, owner_team_id, implementation_status) VALUES ({$implId}, {$mId}, 1, 'IMPLEMENTED')");
    $imId = (int) $db->lastInsertId();
    $cleanupIds['im_id'] = $imId;

    // Risk-Control Mapping (coverage 1.0)
    $rcmId = CmRiskMappingAndAdapterService::createRiskMapping($db, [
        'risk_id' => $riskId,
        'implementation_id' => $implId,
        'stage' => 'current',
        'applicability' => 'applicable',
        'coverage_l' => 1.0,
        'coverage_i' => 1.0,
    ], $makerUid);
    $cleanupIds['rcm_id'] = $rcmId;

    $futureExp = date('Y-m-d', strtotime('+90 days'));

    // Assessment A: Non-zero variance (0.5000 vs legacy 0.7000)
    $db->exec("INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, assessment_state, oce_l, oce_i, workflow_status, assessor_id, approver_id, approved_at) VALUES ({$imId}, '2026-Q3', 'VALIDATED', 0.5000, 0.5000, 'approved', {$makerUid}, {$checkerUid}, NOW())");
    $caNonZero = CmOceEngine::createAndApproveControlAssessment($db, $implId, '2026-Q3', $makerUid, $checkerUid, $futureExp);

    // Assessment B: Exact 0.0000 variance (0.7000 vs legacy 0.7000)
    $db->exec("INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, assessment_state, oce_l, oce_i, workflow_status, assessor_id, approver_id, approved_at) VALUES ({$imId}, '2026-Q4', 'VALIDATED', 0.7000, 0.7000, 'approved', {$makerUid}, {$checkerUid}, NOW())");
    $caZeroVar = CmOceEngine::createAndApproveControlAssessment($db, $implId, '2026-Q4', $makerUid, $checkerUid, $futureExp);

    // P5-DC-01: Direct Live Sync without cutover is blocked by Double-Count Guard
    $dcBlocked = false;
    try {
        CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce($db, $rcmId, $caZeroVar, $makerUid, $checkerUid, false);
    } catch (CmValidationException $e) {
        $dcBlocked = strpos($e->getMessage(), 'DOUBLE_COUNT_SYNTHETIC_CATCHALL') !== false;
    }
    $assert('P5-DC-01', $dcBlocked, 'Direct Live Sync blocked by CmLegacyCutoverGuard (DOUBLE_COUNT_SYNTHETIC_CATCHALL)');

    // P5-SHADOW-01: Shadow Reconciliation computes exact 0.0000 delta without DB writes
    $shadowZero = CmLegacyCutoverGuard::runShadowReconciliation($db, $riskId, $rcmId, $caZeroVar);
    $shadowNonZero = CmLegacyCutoverGuard::runShadowReconciliation($db, $riskId, $rcmId, $caNonZero);
    $assert('P5-SHADOW-01',
        $shadowZero['delta_ce_l'] === 0.0 && $shadowZero['delta_ce_i'] === 0.0
        && $shadowZero['double_count_detected'] === true
        && $shadowNonZero['delta_ce_l'] !== 0.0,
        "Shadow reconciliation verified (zero-var delta=0.0000; non-zero delta={$shadowNonZero['delta_ce_l']})"
    );

    // P5-VAR-01: Non-zero variance blocked by LEG-DEC-05 Option A
    $varBlocked = false;
    try {
        CmLegacyCutoverGuard::executeAtomicCutover($db, $riskId, $rcmId, $caNonZero, $makerUid, $checkerUid, $shadowNonZero['reconciliation_hash']);
    } catch (CmValidationException $e) {
        $varBlocked = strpos($e->getMessage(), 'LEG-DEC-05 ZERO VARIANCE BLOCK') !== false;
    }
    $assert('P5-VAR-01', $varBlocked, 'Non-zero variance cutover blocked by LEG-DEC-05 (0.0000 strict)');

    // P5-SOD-01: Maker self-approval blocked
    $sodBlocked = false;
    try {
        CmLegacyCutoverGuard::executeAtomicCutover($db, $riskId, $rcmId, $caZeroVar, $makerUid, $makerUid, $shadowZero['reconciliation_hash']);
    } catch (CmAuthorizationException $e) {
        $sodBlocked = true;
    }
    $assert('P5-SOD-01', $sodBlocked, 'Maker self-approval blocked on Atomic Cutover');

    // P5-KS-01: Kill-switch cm_ce_live_sync_enabled = 0 blocks cutover
    $db->exec("UPDATE settings SET value = '0' WHERE name = 'cm_ce_live_sync_enabled'");
    $ksBlocked = false;
    try {
        CmLegacyCutoverGuard::executeAtomicCutover($db, $riskId, $rcmId, $caZeroVar, $makerUid, $checkerUid, $shadowZero['reconciliation_hash']);
    } catch (CmAuthorizationException $e) {
        $ksBlocked = strpos($e->getMessage(), 'kill-switch') !== false;
    }
    $db->exec("UPDATE settings SET value = '1' WHERE name = 'cm_ce_live_sync_enabled'");
    $assert('P5-KS-01', $ksBlocked, 'Kill-switch cm_ce_live_sync_enabled=0 blocked Atomic Cutover');

    // P5-HASH-01: Stale reconciliation hash rejected
    $hashBlocked = false;
    try {
        CmLegacyCutoverGuard::executeAtomicCutover($db, $riskId, $rcmId, $caZeroVar, $makerUid, $checkerUid, str_repeat('0', 64));
    } catch (CmConflictException $e) {
        $hashBlocked = true;
    }
    $assert('P5-HASH-01', $hashBlocked, 'Stale/mismatched reconciliation_hash blocked (409 CmConflictException)');

    // P5-CUT-01: Atomic Cutover succeeds cleanly at 0.0000 variance with 0 double-counting
    $cutRes = CmLegacyCutoverGuard::executeAtomicCutover($db, $riskId, $rcmId, $caZeroVar, $makerUid, $checkerUid, $shadowZero['reconciliation_hash']);
    $activeRowsAfter = $db->query("SELECT id, control_id, effectiveness_likelihood, effectiveness_impact, cm_risk_control_assessment_id FROM risk_control_effectiveness WHERE risk_id = {$riskId} AND status = 'current'")->fetchAll(PDO::FETCH_ASSOC);
    $assert('P5-CUT-01',
        $cutRes['status'] === 'CUTOVER_COMPLETED'
        && $cutRes['delta_ce_l'] === 0.0
        && $cutRes['delta_ce_i'] === 0.0
        && count($activeRowsAfter) === 1
        && (int)$activeRowsAfter[0]['control_id'] === $fcBridgeId
        && (int)$activeRowsAfter[0]['cm_risk_control_assessment_id'] === (int)$cutRes['rca_id'],
        "Atomic Cutover succeeded: 1 tagged Enterprise RCE row (id={$cutRes['synced_rce_id']}), 0 legacy RCE rows, 0.0000 delta"
    );

    // P5-RB-01: Rollback-to-Legacy-RCE restores exact pre-cutover legacy row
    $rbRes = CmLegacyCutoverGuard::rollbackAtomicCutover($db, (int)$cutRes['audit_log_id'], $checkerUid, 'Phase 5 UAT rollback drill');
    $restoredRow = $db->query("SELECT * FROM risk_control_effectiveness WHERE id = {$legacyRceId}")->fetch(PDO::FETCH_ASSOC);
    $remainingRows = $db->query("SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id = {$riskId} AND status = 'current'")->fetchColumn();
    $assert('P5-RB-01',
        $rbRes['status'] === 'CUTOVER_ROLLED_BACK'
        && (int)$remainingRows === 1
        && $restoredRow !== false
        && (int)$restoredRow['control_id'] === $fcLegacyId
        && (string)$restoredRow['effectiveness_likelihood'] === (string)$preLegacySnapshot['effectiveness_likelihood']
        && $restoredRow['cm_risk_control_assessment_id'] === null,
        "Atomic Rollback restored exact legacy RCE #{$legacyRceId} (0.7000/0.7000) and removed Enterprise RCE"
    );

} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    $failed++;
} finally {
    // Clean up test fixtures on mbrisk_test123 cleanly
    try {
        if ($cleanupIds['rcm_id'] > 0) {
            $db->exec("DELETE FROM cm_risk_control_assessments WHERE risk_control_mapping_id = {$cleanupIds['rcm_id']}");
            $db->exec("DELETE FROM cm_risk_control_mappings WHERE id = {$cleanupIds['rcm_id']}");
        }
        $db->exec("DELETE FROM risk_control_effectiveness WHERE risk_id = {$cleanupIds['risk_id']}");
        if ($cleanupIds['impl_id'] > 0) {
            $db->exec("DELETE FROM cm_control_assessments WHERE implementation_id = {$cleanupIds['impl_id']}");
            if ($cleanupIds['im_id'] > 0) {
                $db->exec("DELETE FROM cm_measure_assessments WHERE implementation_measure_id = {$cleanupIds['im_id']}");
                $db->exec("DELETE FROM cm_implementation_measures WHERE id = {$cleanupIds['im_id']}");
            }
            $db->exec("DELETE FROM cm_control_implementations WHERE id = {$cleanupIds['impl_id']}");
        }
        if ($cleanupIds['ent_id'] > 0) {
            $db->exec("DELETE FROM cm_control_measure_map WHERE library_control_id = {$cleanupIds['ent_id']}");
            $db->exec("DELETE FROM ce_control_library WHERE id = {$cleanupIds['ent_id']}");
        }
        if ($cleanupIds['m_id'] > 0) {
            $db->exec("DELETE FROM cm_measure_catalog WHERE id = {$cleanupIds['m_id']}");
        }
        if ($cleanupIds['fc_ids'] !== []) {
            $db->exec("DELETE FROM framework_controls WHERE id IN (" . implode(',', $cleanupIds['fc_ids']) . ")");
        }
        if ($cleanupIds['user_id'] > 0) {
            $db->exec("DELETE FROM role_scopes WHERE user_id = {$cleanupIds['user_id']}");
            $db->exec("DELETE FROM user WHERE value = {$cleanupIds['user_id']}");
        }
        $db->exec("DELETE FROM cm_audit_log WHERE id > {$cleanupIds['audit_min_id']}");
        if ($origLiveSync !== '') {
            $db->prepare("UPDATE settings SET value = :v WHERE name = 'cm_ce_live_sync_enabled'")->execute([':v' => $origLiveSync]);
        }
    } catch (Throwable $ce) {
        // Ignore cleanup noise
    }
}

echo "\nSUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed > 0 ? 1 : 0);
