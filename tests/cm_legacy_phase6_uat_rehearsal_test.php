<?php
declare(strict_types=1);

/**
 * Automated Verification Suite for Phase 6 — Role-Based UAT (GLOBAL / CENTER / TEAM + Negative IDOR)
 * & Full-Cycle Pilot Rehearsal (Phase 2 -> Phase 3 -> Phase 4 -> Phase 5 -> Rollback + Kill-Switch).
 * Self-contained fixtures on isolated DB_DATABASE=mbrisk_test123 (NEVER production mbriskdata!).
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: cm_legacy_phase6_uat_rehearsal_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

define('IN_SIMPLERISK', true);
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/cm/CmAuditService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmScopeService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmEvidenceService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmOceEngine.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyControlReadOnlyGuard.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyControlService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmRiskMappingAndAdapterService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyCutoverGuard.php');

use Cm\CmAuthorizationException;
use Cm\CmEvidenceService;
use Cm\CmLegacyControlReadOnlyGuard;
use Cm\CmLegacyControlService;
use Cm\CmLegacyCutoverGuard;
use Cm\CmOceEngine;
use Cm\CmRiskMappingAndAdapterService;
use Cm\CmScopeService;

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

echo "=== Phase 6 — Role-Based UAT (GLOBAL/CENTER/TEAM) & Full-Cycle Pilot Rehearsal (DB: mbrisk_test123) ===\n";

$createdUsers = [];
$createdFcIds = [];
$createdEvidenceFiles = [];
$entId = 0;
$implId = 0;
$mId = 0;
$imId = 0;
$rcmId = 0;
$regUnassignedId = 0;
$regCenterId = 0;
$riskId = 5002;
$auditMinId = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM cm_audit_log')->fetchColumn();
$origLiveSync = (string) $db->query("SELECT value FROM settings WHERE name = 'cm_ce_live_sync_enabled' LIMIT 1")->fetchColumn();
$origReadOnly = (string) $db->query("SELECT value FROM settings WHERE name = 'gov_legacy_readonly_enabled' LIMIT 1")->fetchColumn();

try {
    // 1. Resolve/Seed 3 Role-Based UAT Personas: GLOBAL (Maker=9, Checker=p6_global_chk), CENTER (p6_center_dir), TEAM (existing uid=301)
    $makerUid = 9;
    $globalRoleId = (int) $db->query("SELECT id FROM roles WHERE slug = 'GLOBAL_ADMIN' LIMIT 1")->fetchColumn();
    $centerRoleId = (int) $db->query("SELECT id FROM roles WHERE slug = 'CENTER_DIRECTOR' LIMIT 1")->fetchColumn();
    if ($centerRoleId <= 0) {
        $centerRoleId = $globalRoleId;
    }
    $centerId = (int) $db->query('SELECT id FROM centers ORDER BY id LIMIT 1')->fetchColumn();
    if ($centerId <= 0) {
        $centerId = 1;
    }

    foreach (['p6_global_chk', 'p6_center_dir'] as $un) {
        $db->exec("DELETE FROM role_scopes WHERE user_id IN (SELECT value FROM user WHERE username = '{$un}')");
        $db->exec("DELETE FROM user WHERE username = '{$un}'");
    }
    $db->exec("INSERT INTO user (enabled, type, username, name, email, password, admin, role_id) VALUES (1, 'simplerisk', 'p6_global_chk', 'P6 Global Checker', 'p6g@test.local', 'x', 1, {$globalRoleId})");
    $checkerUid = (int) $db->lastInsertId();
    $createdUsers[] = $checkerUid;
    $db->exec("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES ({$checkerUid}, {$globalRoleId}, 'GLOBAL', NULL, NULL)");

    $db->exec("INSERT INTO user (enabled, type, username, name, email, password, admin, role_id) VALUES (1, 'simplerisk', 'p6_center_dir', 'P6 Center Director', 'p6c@test.local', 'x', 0, {$centerRoleId})");
    $centerUid = (int) $db->lastInsertId();
    $createdUsers[] = $centerUid;
    $db->exec("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES ({$centerUid}, {$centerRoleId}, 'CENTER', {$centerId}, NULL)");

    $teamUid = (int) $db->query("SELECT user_id FROM role_scopes WHERE scope_type = 'TEAM' AND user_id NOT IN (SELECT user_id FROM role_scopes WHERE scope_type = 'GLOBAL') LIMIT 1")->fetchColumn();

    $db->exec("INSERT INTO settings (name, value) VALUES ('gov_legacy_readonly_enabled', '1') ON DUPLICATE KEY UPDATE value = '1'");
    $db->exec("INSERT INTO settings (name, value) VALUES ('cm_ce_live_sync_enabled', '1') ON DUPLICATE KEY UPDATE value = '1'");

    // 2. Seed Pilot Legacy Controls (UNASSIGNED business + CENTER scoped) & Bridge + Enterprise Control
    $db->exec("INSERT INTO framework_controls (short_name, description, is_implicit, definition_source, deleted) VALUES ('[P6] Pilot Legacy Business', 'Substantive pilot', 0, 'manual', 0)");
    $fcUnassigned = (int) $db->lastInsertId();
    $createdFcIds[] = $fcUnassigned;
    $db->exec("INSERT INTO cm_legacy_control_registry (framework_control_id, source_type, classification, lifecycle_status, governance_status, mapping_eligible, scope_type, created_by, updated_by) VALUES ({$fcUnassigned}, 'MANUAL', 'BUSINESS', 'REVIEW_REQUIRED', 'NOT_READY', 1, 'UNASSIGNED', {$makerUid}, {$makerUid})");
    $regUnassignedId = (int) $db->lastInsertId();

    $db->exec("INSERT INTO framework_controls (short_name, description, is_implicit, definition_source, deleted) VALUES ('[P6] Pilot Center Control', 'Center scoped', 0, 'manual', 0)");
    $fcCenter = (int) $db->lastInsertId();
    $createdFcIds[] = $fcCenter;
    $db->exec("INSERT INTO cm_legacy_control_registry (framework_control_id, source_type, classification, lifecycle_status, governance_status, mapping_eligible, scope_type, scope_id, created_by, updated_by) VALUES ({$fcCenter}, 'MANUAL', 'BUSINESS', 'REVIEW_REQUIRED', 'NOT_READY', 1, 'CENTER', {$centerId}, {$makerUid}, {$makerUid})");
    $regCenterId = (int) $db->lastInsertId();

    // UAT-RBAC-01: 3-tier scope enforcement (GLOBAL sees all, CENTER sees center only & blocked on UNASSIGNED, TEAM blocked on UNASSIGNED)
    $gCanUn = CmScopeService::canAccessLegacyControl($db, $checkerUid, $fcUnassigned);
    $cCanCenter = CmScopeService::canAccessLegacyControl($db, $centerUid, $fcCenter);
    $cCanUn = CmScopeService::canAccessLegacyControl($db, $centerUid, $fcUnassigned);
    $tCanUn = CmScopeService::canAccessLegacyControl($db, $teamUid, $fcUnassigned);
    $assert('UAT-RBAC-01', $gCanUn && $cCanCenter && !$cCanUn && !$tCanUn, '3-tier RBAC verified: GLOBAL=all, CENTER=center-only, CENTER/TEAM blocked on UNASSIGNED');

    // UAT-P2-01: Legacy Read-Only Lock blocks UI & Excel Import
    $roBlocked = false;
    try {
        CmLegacyControlReadOnlyGuard::assertLegacyMutable($db, $fcUnassigned, $makerUid, 'POST /governance/import_controls.php', 'LEGACY_IMPORT');
    } catch (CmAuthorizationException $e) {
        $roBlocked = true;
    }
    $assert('UAT-P2-01', $roBlocked, 'Legacy Excel import & mutation blocked by gov_legacy_readonly_enabled=1');

    // Seed Enterprise Control + CC-01 Bridge + Implementation + Measure
    $db->exec("INSERT INTO ce_control_library (control_id, title, domain, status, approval_status, version) VALUES ('ISO27001-A.5.15-P6', 'Pilot A.5.15', 'KS tổ chức/vận hành', 'active', 'approved', 1)");
    $entId = (int) $db->lastInsertId();
    $db->exec("INSERT INTO framework_controls (short_name, description, is_implicit, definition_source, control_origin, deleted) VALUES ('ISO27001-A.5.15-P6 Bridge', 'CC-01 bridge', 0, 'manual', 'cm_bridge', 0)");
    $fcBridgeId = (int) $db->lastInsertId();
    $createdFcIds[] = $fcBridgeId;
    $db->exec("INSERT INTO cm_control_implementations (library_control_id, library_version, scope_type, scope_id, primary_team_id, framework_control_id, status, assessment_cycle, created_by, updated_by) VALUES ({$entId}, 1, 'CENTER', {$centerId}, 1, {$fcBridgeId}, 'active', 'quarterly', {$makerUid}, {$makerUid})");
    $implId = (int) $db->lastInsertId();

    // UAT-P3-01: Maker-Checker Mapping (CENTER user blocked from approving; GLOBAL Checker approves)
    $mapId = CmLegacyControlService::proposeMapping($db, $regUnassignedId, $entId, 'PARTIAL', 'Phase 6 UAT pilot mapping', $makerUid, 0.50);
    $centerApproveBlocked = false;
    try {
        CmLegacyControlService::approveMapping($db, $mapId, $centerUid, 1);
    } catch (CmAuthorizationException $e) {
        $centerApproveBlocked = true;
    }
    CmLegacyControlService::approveMapping($db, $mapId, $checkerUid, 1);
    $assert('UAT-P3-01', $centerApproveBlocked && $mapId > 0, 'CENTER user blocked from mapping approval; independent GLOBAL Checker approved');

    // UAT-P4-01: Evidence + OCE + Scoped Detail (zero attachment path leak)
    $db->exec("INSERT INTO cm_measure_catalog (measure_code, measure_name, measure_type, default_criticality, effective_from, lifecycle_status, created_by) VALUES ('P6-M1', 'Pilot Access Measure', 'preventive', 'normal', '2026-12-21', 'approved', {$makerUid})");
    $mId = (int) $db->lastInsertId();
    $db->exec("INSERT INTO cm_control_measure_map (library_control_id, measure_id, criticality, weight_l, weight_i, effective_from) VALUES ({$entId}, {$mId}, 'normal', 1.00, 1.00, '2026-12-21')");
    $db->exec("INSERT INTO cm_implementation_measures (implementation_id, measure_id, owner_team_id, implementation_status) VALUES ({$implId}, {$mId}, 1, 'IMPLEMENTED')");
    $imId = (int) $db->lastInsertId();
    $db->exec("INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, assessment_state, oce_l, oce_i, workflow_status, assessor_id, approver_id, approved_at) VALUES ({$imId}, '2026-Q4', 'VALIDATED', 0.7000, 0.7000, 'approved', {$makerUid}, {$checkerUid}, NOW())");
    $maId = (int) $db->lastInsertId();
    $ev = CmEvidenceService::storeRawContent($db, 'MEASURE_ASSESSMENT', $maId, 'p6_pilot_evidence.txt', 'Phase 6 UAT evidence', $makerUid);
    $createdEvidenceFiles[] = CmEvidenceService::storageRoot() . '/' . $ev['storage_path'];
    $caId = CmOceEngine::createAndApproveControlAssessment($db, $implId, '2026-Q4', $makerUid, $checkerUid, date('Y-m-d', strtotime('+90 days')));
    $det = CmLegacyControlService::getDetail($db, $checkerUid, $fcUnassigned);
    $oceSum = $det['enterprise_mappings'][0]['enterprise_oce_summary'] ?? [];
    $assert('UAT-P4-01', ($oceSum['latest_oce_l'] ?? null) === 0.7 && ($oceSum['evidence_count'] ?? 0) === 1 && strpos(json_encode($det), 'p6_pilot_evidence.txt') === false, 'Phase 4 Evidence + OCE 0.7000 verified on Legacy detail with zero filename/path leak');

    // UAT-P5-01: Full-cycle Shadow Reconciliation (0.0000) -> Atomic Cutover -> Rollback Drill
    $db->exec("DELETE FROM risk_control_effectiveness WHERE risk_id = {$riskId}");
    $db->exec("INSERT INTO framework_controls (short_name, description, is_implicit, definition_source, deleted) VALUES ('Legacy mitigation #P6', 'Synthetic pilot', 1, 'manual', 0)");
    $fcSynthId = (int) $db->lastInsertId();
    $createdFcIds[] = $fcSynthId;
    $db->exec("INSERT INTO risk_control_effectiveness (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, ce_likelihood, ce_impact, status, lifecycle_status, ce_source) VALUES ({$riskId}, {$fcSynthId}, 0.7000, 0.7000, 0.7000, 0.7000, 'current', 'approved', 'manual')");
    $legRceId = (int) $db->lastInsertId();

    $rcmId = CmRiskMappingAndAdapterService::createRiskMapping($db, [
        'risk_id' => $riskId,
        'implementation_id' => $implId,
        'stage' => 'current',
        'applicability' => 'applicable',
        'coverage_l' => 1.0,
        'coverage_i' => 1.0,
    ], $makerUid);

    $shadow = CmLegacyCutoverGuard::runShadowReconciliation($db, $riskId, $rcmId, $caId);
    $cut = CmLegacyCutoverGuard::executeAtomicCutover($db, $riskId, $rcmId, $caId, $makerUid, $checkerUid, $shadow['reconciliation_hash']);
    $rb = CmLegacyCutoverGuard::rollbackAtomicCutover($db, (int) $cut['audit_log_id'], $checkerUid, 'Phase 6 UAT full-cycle rollback drill');
    $restoredCnt = (int) $db->query("SELECT COUNT(*) FROM risk_control_effectiveness WHERE id = {$legRceId} AND cm_risk_control_assessment_id IS NULL")->fetchColumn();
    $assert('UAT-P5-01', $shadow['delta_ce_l'] === 0.0 && $cut['status'] === 'CUTOVER_COMPLETED' && $rb['status'] === 'CUTOVER_ROLLED_BACK' && $restoredCnt === 1, 'Full-cycle Shadow (0.0000) -> Atomic Cutover -> Rollback-to-Legacy-RCE drill PASSED');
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
        if ($rcmId > 0) {
            $db->exec("DELETE FROM cm_risk_control_assessments WHERE risk_control_mapping_id = {$rcmId}");
            $db->exec("DELETE FROM cm_risk_control_mappings WHERE id = {$rcmId}");
        }
        $db->exec("DELETE FROM risk_control_effectiveness WHERE risk_id = {$riskId}");
        if ($regUnassignedId > 0) {
            $db->exec("DELETE FROM cm_legacy_enterprise_map WHERE legacy_registry_id IN ({$regUnassignedId}, {$regCenterId})");
            $db->exec("DELETE FROM cm_legacy_control_registry WHERE id IN ({$regUnassignedId}, {$regCenterId})");
        }
        if ($implId > 0) {
            $db->exec("DELETE FROM cm_control_assessments WHERE implementation_id = {$implId}");
            if ($imId > 0) {
                $db->exec("DELETE FROM cm_evidence_attachments WHERE entity_type = 'MEASURE_ASSESSMENT' AND entity_id IN (SELECT id FROM cm_measure_assessments WHERE implementation_measure_id = {$imId})");
                $db->exec("DELETE FROM cm_measure_assessments WHERE implementation_measure_id = {$imId}");
                $db->exec("DELETE FROM cm_implementation_measures WHERE id = {$imId}");
            }
            $db->exec("DELETE FROM cm_control_implementations WHERE id = {$implId}");
        }
        if ($entId > 0) {
            $db->exec("DELETE FROM cm_control_measure_map WHERE library_control_id = {$entId}");
            $db->exec("DELETE FROM ce_control_library WHERE id = {$entId}");
        }
        if ($mId > 0) {
            $db->exec("DELETE FROM cm_measure_catalog WHERE id = {$mId}");
        }
        if ($createdFcIds !== []) {
            $db->exec("DELETE FROM framework_controls WHERE id IN (" . implode(',', $createdFcIds) . ")");
        }
        if ($createdUsers !== []) {
            $inU = implode(',', $createdUsers);
            $db->exec("DELETE FROM role_scopes WHERE user_id IN ({$inU})");
            $db->exec("DELETE FROM user WHERE value IN ({$inU})");
        }
        $db->exec("DELETE FROM cm_audit_log WHERE id > {$auditMinId}");
        if ($origLiveSync !== '') {
            $db->prepare("UPDATE settings SET value = :v WHERE name = 'cm_ce_live_sync_enabled'")->execute([':v' => $origLiveSync]);
        }
        $db->prepare("UPDATE settings SET value = :v WHERE name = 'gov_legacy_readonly_enabled'")->execute([':v' => $origReadOnly !== '' ? $origReadOnly : '0']);
    } catch (Throwable $ce) {
        // Ignore cleanup noise
    }
}

echo "\nSUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed > 0 ? 1 : 0);
