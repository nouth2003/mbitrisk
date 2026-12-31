<?php
declare(strict_types=1);

/**
 * R7-W4 Wave 1 Pilot Rehearsal (Risk #1059 TTQTDL-1059 mirror) on isolated DB_DATABASE=mbrisk_test123.
 * Mirrors exact #1059 production RCE values:
 *   - current: L = 0.7000, I = 0.9000
 *   - planned: L = 0.6000, I = 0.6667
 * Exercises: Evidence -> OCE -> Shadow Reconciliation (0.0000) -> Atomic Cutover (current + planned) -> Full Rollback Drill.
 * NEVER touches production mbriskdata!
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
if ((getenv('DB_DATABASE') ?: '') !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: MUST run with DB_DATABASE=mbrisk_test123\n");
    exit(2);
}

define('IN_SIMPLERISK', true);
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/cm/CmAuditService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmScopeService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmEvidenceService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmImplementationService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmOceEngine.php');
require_once realpath(__DIR__ . '/../includes/cm/CmRiskMappingAndAdapterService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyCutoverGuard.php');

use Cm\CmEvidenceService;
use Cm\CmImplementationService;
use Cm\CmLegacyCutoverGuard;
use Cm\CmOceEngine;
use Cm\CmRiskMappingAndAdapterService;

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

echo "=== R7-W4 WAVE 1 PILOT (#1059 MIRROR) FULL REHEARSAL ON mbrisk_test123 ===\n";

$riskId = 5001;
$makerUid = 9;
$checkerUid = 109;
$auditMinId = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM cm_audit_log')->fetchColumn();
$origLiveSync = (string) $db->query("SELECT value FROM settings WHERE name = 'cm_ce_live_sync_enabled' LIMIT 1")->fetchColumn();
$createdFcIds = [];
$createdEvidenceFiles = [];
$entId = 0;
$implId = 0;
$m1 = 0;
$m2 = 0;
$rcmCur = 0;
$rcmPlan = 0;

try {
    // 1. Ensure Checker #109 GLOBAL scope on mbrisk_test123
    $globalRoleId = (int) $db->query("SELECT id FROM roles WHERE slug = 'GLOBAL_ADMIN' LIMIT 1")->fetchColumn();
    $db->exec("DELETE FROM role_scopes WHERE user_id = {$checkerUid}");
    $db->exec("DELETE FROM user WHERE value = {$checkerUid}");
    $db->exec("INSERT INTO user (value, enabled, type, username, name, email, password, admin, role_id) VALUES ({$checkerUid}, 1, 'simplerisk', 'w1_pilot_checker', 'Wave 1 Pilot Checker', 'w1chk@test.local', 'x', 1, {$globalRoleId})");
    $db->exec("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES ({$checkerUid}, {$globalRoleId}, 'GLOBAL', NULL, NULL)");
    $db->exec("INSERT INTO settings (name, value) VALUES ('cm_ce_live_sync_enabled', '1') ON DUPLICATE KEY UPDATE value = '1'");

    // 2. Seed exact #1059 legacy RCE profile (current 0.7000/0.9000 + planned 0.6000/0.6667)
    $db->exec("DELETE FROM risk_control_effectiveness WHERE risk_id = {$riskId}");
    $db->exec("INSERT INTO framework_controls (short_name, description, is_implicit, definition_source, deleted) VALUES ('Legacy mitigation #1059-MIRROR', 'Synthetic implicit mirror', 1, 'manual', 0)");
    $fcLegacyId = (int) $db->lastInsertId();
    $createdFcIds[] = $fcLegacyId;

    $db->exec("INSERT INTO risk_control_effectiveness (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, ce_likelihood, ce_impact, status, lifecycle_status, ce_source) VALUES ({$riskId}, {$fcLegacyId}, 0.7000, 0.9000, 0.7000, 0.9000, 'current', 'approved', 'manual')");
    $legCurRceId = (int) $db->lastInsertId();
    $db->exec("INSERT INTO risk_control_effectiveness (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, ce_likelihood, ce_impact, status, lifecycle_status, ce_source) VALUES ({$riskId}, {$fcLegacyId}, 0.6000, 0.6667, 0.6000, 0.6667, 'planned', 'approved', 'calculated')");
    $legPlanRceId = (int) $db->lastInsertId();

    // 3. Seed Enterprise Control ISO27001-A.5.18 + 2 Measures (CM-A518-M01 0.60 + CM-A518-M02 0.40) + Implementation (with CC-01 Bridge)
    $db->exec("INSERT INTO ce_control_library (control_id, title, domain, status, approval_status, framework, version, owner_user_id) VALUES ('ISO27001-A.5.18-W1', 'Quyền truy cập (Wave 1 Pilot)', 'KS tổ chức/vận hành', 'active', 'approved', 'ISO/IEC 27001:2022', 1, {$checkerUid})");
    $entId = (int) $db->lastInsertId();

    $db->exec("INSERT INTO cm_measure_catalog (measure_code, measure_name, measure_type, default_criticality, effective_from, lifecycle_status, created_by, approved_by, approved_at) VALUES ('W1-A518-M01', 'Provisioning/Mover/Leaver', 'preventive', 'critical', '2026-12-21', 'approved', {$makerUid}, {$checkerUid}, NOW())");
    $m1 = (int) $db->lastInsertId();
    $db->exec("INSERT INTO cm_measure_catalog (measure_code, measure_name, measure_type, default_criticality, effective_from, lifecycle_status, created_by, approved_by, approved_at) VALUES ('W1-A518-M02', 'Periodic Access Review', 'detective', 'high', '2026-12-21', 'approved', {$makerUid}, {$checkerUid}, NOW())");
    $m2 = (int) $db->lastInsertId();

    $db->exec("INSERT INTO cm_control_measure_map (library_control_id, measure_id, criticality, weight_l, weight_i, effective_from) VALUES ({$entId}, {$m1}, 'critical', 0.60, 0.60, '2026-12-21')");
    $db->exec("INSERT INTO cm_control_measure_map (library_control_id, measure_id, criticality, weight_l, weight_i, effective_from) VALUES ({$entId}, {$m2}, 'high', 0.40, 0.40, '2026-12-21')");

    $primaryTeamId = (int) $db->query('SELECT value FROM team ORDER BY value LIMIT 1')->fetchColumn() ?: 1;
    $implId = CmImplementationService::createImplementation($db, [
        'library_control_id' => $entId,
        'library_version' => 1,
        'scope_type' => 'ORGANIZATION',
        'scope_id' => 0,
        'primary_team_id' => $primaryTeamId,
        'status' => 'active',
        'assessment_cycle' => 'quarterly',
    ], $checkerUid);
    $fcBridgeId = (int) $db->query("SELECT framework_control_id FROM cm_control_implementations WHERE id = {$implId}")->fetchColumn();
    $createdFcIds[] = $fcBridgeId;

    $ims = $db->query("SELECT id, measure_id FROM cm_implementation_measures WHERE implementation_id = {$implId} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $im1 = (int) $ims[0]['id'];
    $im2 = (int) $ims[1]['id'];

    // 4. Period 2026-Q4 (current stage: 0.7000 / 0.9000) & 2027-Q1-TARGET (planned stage: 0.6000 / 0.6667) + Distinct Evidence
    $db->exec("INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, assessment_state, oce_l, oce_i, workflow_status, assessor_id, approver_id, approved_at) VALUES ({$im1}, '2026-Q4', 'VALIDATED', 0.7000, 0.9000, 'approved', {$makerUid}, {$checkerUid}, NOW())");
    $ma1 = (int) $db->lastInsertId();
    $db->exec("INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, assessment_state, oce_l, oce_i, workflow_status, assessor_id, approver_id, approved_at) VALUES ({$im2}, '2026-Q4', 'VALIDATED', 0.7000, 0.9000, 'approved', {$makerUid}, {$checkerUid}, NOW())");
    $ma2 = (int) $db->lastInsertId();
    $ev1 = CmEvidenceService::storeRawContent($db, 'MEASURE_ASSESSMENT', $ma1, 'w1_1059_jml_evidence.txt', 'Simulated JML provisioning/revocation log', $makerUid);
    $ev2 = CmEvidenceService::storeRawContent($db, 'MEASURE_ASSESSMENT', $ma2, 'w1_1059_review_evidence.txt', 'Simulated Q4 periodic access recertification', $makerUid);
    $createdEvidenceFiles[] = CmEvidenceService::storageRoot() . '/' . $ev1['storage_path'];
    $createdEvidenceFiles[] = CmEvidenceService::storageRoot() . '/' . $ev2['storage_path'];

    $futureExp = date('Y-m-d', strtotime('+90 days'));
    $caCur = CmOceEngine::createAndApproveControlAssessment($db, $implId, '2026-Q4', $makerUid, $checkerUid, $futureExp);

    $db->exec("INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, assessment_state, oce_l, oce_i, workflow_status, assessor_id, approver_id, approved_at) VALUES ({$im1}, '2027-Q1-TARGET', 'VALIDATED', 0.6000, 0.6667, 'approved', {$makerUid}, {$checkerUid}, NOW())");
    $db->exec("INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, assessment_state, oce_l, oce_i, workflow_status, assessor_id, approver_id, approved_at) VALUES ({$im2}, '2027-Q1-TARGET', 'VALIDATED', 0.6000, 0.6667, 'approved', {$makerUid}, {$checkerUid}, NOW())");
    $caPlan = CmOceEngine::createAndApproveControlAssessment($db, $implId, '2027-Q1-TARGET', $makerUid, $checkerUid, $futureExp);

    $assert('W1-OCE-01', $caCur > 0 && $caPlan > 0, "Approved OCE assessments created (current#{$caCur}=0.7000/0.9000, target#{$caPlan}=0.6000/0.6667)");

    // 5. Create Risk-Control Mappings (current + target)
    $rcmCur = CmRiskMappingAndAdapterService::createRiskMapping($db, [
        'risk_id' => $riskId, 'implementation_id' => $implId, 'stage' => 'current',
        'applicability' => 'applicable', 'coverage_l' => 1.0, 'coverage_i' => 1.0,
    ], $makerUid);
    $rcmPlan = CmRiskMappingAndAdapterService::createRiskMapping($db, [
        'risk_id' => $riskId, 'implementation_id' => $implId, 'stage' => 'target',
        'applicability' => 'applicable', 'coverage_l' => 1.0, 'coverage_i' => 1.0,
    ], $makerUid);

    // 6. Shadow Reconciliation (current = 0.0000; single-stage planned alone = non-zero cross-control_id target drift!)
    $shCur = CmLegacyCutoverGuard::runShadowReconciliation($db, $riskId, $rcmCur, $caCur);
    $shPlanAlone = CmLegacyCutoverGuard::runShadowReconciliation($db, $riskId, $rcmPlan, $caPlan);
    $assert('W1-SHADOW-CUR', $shCur['delta_ce_l'] === 0.0 && $shCur['delta_ce_i'] === 0.0, "Current stage Shadow Reconciliation = 0.0000 (legacy={$shCur['legacy_ce_l']}/{$shCur['legacy_ce_i']}, cm={$shCur['proposed_cm_ce_l']}/{$shCur['proposed_cm_ce_i']})");

    // 7. Verify LEG-DEC-05 guard BLOCKS splitting same-control_id current+planned across two different control_ids!
    $splitBlocked = false;
    try {
        CmLegacyCutoverGuard::executeAtomicCutover($db, $riskId, $rcmPlan, $caPlan, $makerUid, $checkerUid, $shPlanAlone['reconciliation_hash']);
    } catch (\Cm\CmValidationException $e) {
        $splitBlocked = strpos($e->getMessage(), 'LEG-DEC-05 ZERO VARIANCE BLOCK') !== false;
    }
    $assert('W1-GUARD-SPLIT-BLOCK', $splitBlocked && $shPlanAlone['delta_ce_l'] !== 0.0, "Guard caught cross-control_id target-stage drift (delta_L={$shPlanAlone['delta_ce_l']}, delta_I={$shPlanAlone['delta_ce_i']}) and blocked single-stage planned cutover");

    // 8. Execute Paired-Stage Shadow Reconciliation & Atomic Cutover (BOTH current & planned in ONE atomic transaction!)
    $shPaired = CmLegacyCutoverGuard::runPairedStageShadowReconciliation($db, $riskId, $rcmCur, $caCur, $rcmPlan, $caPlan);
    $assert('W1-PAIRED-RECON-0000',
        $shPaired['delta_ce_l_current'] === 0.0
        && $shPaired['delta_ce_i_current'] === 0.0
        && $shPaired['delta_ce_l_target'] === 0.0
        && $shPaired['delta_ce_i_target'] === 0.0,
        "Paired-stage Shadow Reconciliation = EXACT 0.0000 on BOTH current ({$shPaired['proposed_ce_l_current']}/{$shPaired['proposed_ce_i_current']}) and target ({$shPaired['proposed_ce_l_target']}/{$shPaired['proposed_ce_i_target']})"
    );

    $cutPaired = CmLegacyCutoverGuard::executePairedStageAtomicCutover($db, $riskId, $rcmCur, $caCur, $rcmPlan, $caPlan, $makerUid, $checkerUid, $shPaired['reconciliation_hash']);
    $rceAfterPaired = $db->query("SELECT id, control_id, status, effectiveness_likelihood, effectiveness_impact, cm_risk_control_assessment_id FROM risk_control_effectiveness WHERE risk_id = {$riskId} ORDER BY status")->fetchAll(PDO::FETCH_ASSOC);
    $legacyLeft = (int) $db->query("SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id = {$riskId} AND cm_risk_control_assessment_id IS NULL")->fetchColumn();
    $assert('W1-PAIRED-CUTOVER',
        $cutPaired['status'] === 'PAIRED_CUTOVER_COMPLETED'
        && count($rceAfterPaired) === 2
        && $legacyLeft === 0,
        "Paired-Stage Atomic Cutover replaced BOTH current (0.70/0.90) & planned (0.60/0.6667) in ONE transaction: 2 Enterprise RCEs, 0 legacy RCEs"
    );

    // 9. Rollback Paired-Stage Cutover -> restores BOTH legacy RCE rows verbatim!
    $rbPaired = CmLegacyCutoverGuard::rollbackAtomicCutover($db, (int) $cutPaired['audit_log_id'], $checkerUid, 'Wave 1 Pilot paired-stage rollback drill');
    $restoredCur = $db->query("SELECT * FROM risk_control_effectiveness WHERE id = {$legCurRceId}")->fetch(PDO::FETCH_ASSOC);
    $restoredPlan = $db->query("SELECT * FROM risk_control_effectiveness WHERE id = {$legPlanRceId}")->fetch(PDO::FETCH_ASSOC);
    $entRemaining = (int) $db->query("SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id = {$riskId} AND cm_risk_control_assessment_id IS NOT NULL")->fetchColumn();
    $assert('W1-PAIRED-ROLLBACK',
        $rbPaired['status'] === 'CUTOVER_ROLLED_BACK'
        && $entRemaining === 0
        && $restoredCur && (string)$restoredCur['effectiveness_likelihood'] === '0.7000' && (string)$restoredCur['effectiveness_impact'] === '0.9000'
        && $restoredPlan && (string)$restoredPlan['effectiveness_likelihood'] === '0.6000' && (string)$restoredPlan['effectiveness_impact'] === '0.6667',
        "Paired-Stage Rollback restored BOTH legacy RCEs verbatim (current #{$legCurRceId}=0.7000/0.9000, planned #{$legPlanRceId}=0.6000/0.6667; 0 Enterprise RCEs remaining)"
    );
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    $failed++;
} finally {
    foreach ($createdEvidenceFiles as $fp) {
        if (is_file($fp)) {
            @unlink($fp);
        }
    }
    try {
        foreach ([$rcmCur, $rcmPlan] as $rid) {
            if ($rid > 0) {
                $db->exec("DELETE FROM cm_risk_control_assessments WHERE risk_control_mapping_id = {$rid}");
                $db->exec("DELETE FROM cm_risk_control_mappings WHERE id = {$rid}");
            }
        }
        $db->exec("DELETE FROM risk_control_effectiveness WHERE risk_id = {$riskId}");
        if ($implId > 0) {
            $db->exec("DELETE FROM cm_control_assessments WHERE implementation_id = {$implId}");
            $db->exec("DELETE FROM cm_evidence_attachments WHERE entity_type = 'MEASURE_ASSESSMENT' AND entity_id IN (SELECT id FROM cm_measure_assessments WHERE implementation_measure_id IN (SELECT id FROM cm_implementation_measures WHERE implementation_id = {$implId}))");
            $db->exec("DELETE FROM cm_measure_assessments WHERE implementation_measure_id IN (SELECT id FROM cm_implementation_measures WHERE implementation_id = {$implId})");
            $db->exec("DELETE FROM cm_implementation_measures WHERE implementation_id = {$implId}");
            $db->exec("DELETE FROM cm_implementation_teams WHERE implementation_id = {$implId}");
            $db->exec("DELETE FROM cm_control_implementations WHERE id = {$implId}");
        }
        if ($entId > 0) {
            $db->exec("DELETE FROM cm_control_measure_map WHERE library_control_id = {$entId}");
            $db->exec("DELETE FROM ce_control_library WHERE id = {$entId}");
        }
        if ($m1 > 0 || $m2 > 0) {
            $db->exec("DELETE FROM cm_measure_catalog WHERE id IN ({$m1}, {$m2})");
        }
        if ($createdFcIds !== []) {
            $db->exec("DELETE FROM framework_controls WHERE id IN (" . implode(',', $createdFcIds) . ")");
        }
        $db->exec("DELETE FROM role_scopes WHERE user_id = {$checkerUid}");
        $db->exec("DELETE FROM user WHERE value = {$checkerUid}");
        $db->exec("DELETE FROM cm_audit_log WHERE id > {$auditMinId}");
        if ($origLiveSync !== '') {
            $db->prepare("UPDATE settings SET value = :v WHERE name = 'cm_ce_live_sync_enabled'")->execute([':v' => $origLiveSync]);
        }
    } catch (Throwable $ce) {
        // Ignore cleanup noise
    }
}

echo "\nSUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed > 0 ? 1 : 0);
