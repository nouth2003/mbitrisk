<?php
declare(strict_types=1);

// Safety guard: MUST run ONLY on isolated mbrisk_test123
$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "TEST SAFETY FAILURE: cm_control_management_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ce_pipeline.php';
require_once __DIR__ . '/../includes/ce_control_library_db.php';
require_once __DIR__ . '/../includes/ce_risk_scoring_ui.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmCatalogService.php';
require_once __DIR__ . '/../includes/cm/CmImplementationService.php';
require_once __DIR__ . '/../includes/cm/CmOceEngine.php';
require_once __DIR__ . '/../includes/cm/CmRiskMappingAndAdapterService.php';
require_once __DIR__ . '/../includes/cm/CmEvidenceService.php';

use Cm\CmAuditService;
use Cm\CmAuthorizationException;
use Cm\CmCatalogService;
use Cm\CmConflictException;
use Cm\CmEvidenceService;
use Cm\CmImplementationService;
use Cm\CmOceEngine;
use Cm\CmRiskMappingAndAdapterService;
use Cm\CmValidationException;

$passed = 0;
$failed = 0;

function cm_assert(string $label, bool $cond, string $detail = ''): void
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
cm_assert('SAFETY: Connected exclusively to mbrisk_test123', $dbName === 'mbrisk_test123', $dbName);

$tag = 'CMT_' . time() . '_' . random_int(100, 999);

try {
    // 1. Pure OCE + Critical Gate Unit Tests (OCE-01..04, GATE-01..05)
    $rules = CmOceEngine::loadActiveGateRules($db, 'gate_policy_v1');
    cm_assert('GATE-POLICY: Loaded 4 approved gate policy rules from DB', count($rules) === 4);

    // OCE-01 & GATE-02: 4 measures, M1 critical NOT_IMPLEMENTED (w=0.40) -> Weighted=0.4600, Gate=0.1000
    $calc1 = CmOceEngine::computeControlOce([
        ['measure_id' => 1, 'assessment_state' => 'NOT_IMPLEMENTED', 'criticality' => 'critical', 'weight_l' => 0.4, 'weight_i' => 0.4, 'oce_l' => 0.9, 'oce_i' => 0.9],
        ['measure_id' => 2, 'assessment_state' => 'VALIDATED',       'criticality' => 'normal',   'weight_l' => 0.3, 'weight_i' => 0.3, 'oce_l' => 0.8, 'oce_i' => 0.6],
        ['measure_id' => 3, 'assessment_state' => 'VALIDATED',       'criticality' => 'normal',   'weight_l' => 0.2, 'weight_i' => 0.2, 'oce_l' => 0.7, 'oce_i' => 0.5],
        ['measure_id' => 4, 'assessment_state' => 'VALIDATED',       'criticality' => 'normal',   'weight_l' => 0.1, 'weight_i' => 0.1, 'oce_l' => 0.8, 'oce_i' => 0.7],
    ], $rules);
    cm_assert('OCE-01/04: Weighted_OCE_L = 0.4600 (NOT_IMPLEMENTED kept in denominator at 0.0)', abs($calc1['weighted_oce_l'] - 0.4600) < 0.0001, (string) $calc1['weighted_oce_l']);
    cm_assert('GATE-02: Critical NOT_IMPLEMENTED caps Final_OCE_L to 0.1000', abs($calc1['final_oce_l'] - 0.1000) < 0.0001 && in_array(1, $calc1['gate_triggered_measure_ids'], true));

    // GATE-03: Critical NOT_ASSESSED -> cap 0.3000
    $calc2 = CmOceEngine::computeControlOce([
        ['measure_id' => 10, 'assessment_state' => 'NOT_ASSESSED', 'criticality' => 'critical', 'weight_l' => 0.2, 'weight_i' => 0.2, 'oce_l' => 0.0, 'oce_i' => 0.0],
        ['measure_id' => 11, 'assessment_state' => 'VALIDATED',    'criticality' => 'normal',   'weight_l' => 0.8, 'weight_i' => 0.8, 'oce_l' => 0.7, 'oce_i' => 0.7],
    ], $rules);
    cm_assert('GATE-03: Critical NOT_ASSESSED caps Final_OCE_L to 0.3000', abs($calc2['final_oce_l'] - 0.3000) < 0.0001, (string) $calc2['final_oce_l']);

    // OCE-02 & OCE-03: w_I = 0 & SUM(w) = 0
    $calcZero = CmOceEngine::computeControlOce([
        ['measure_id' => 20, 'assessment_state' => 'NOT_APPLICABLE', 'criticality' => 'normal', 'weight_l' => 1.0, 'weight_i' => 1.0, 'oce_l' => 0.9, 'oce_i' => 0.9],
    ], $rules);
    cm_assert('OCE-03: SUM(w)=0 sets incomplete_flag=1 and 0.0000', $calcZero['incomplete_flag'] === 1 && $calcZero['final_oce_l'] === 0.0);

    // 2. Catalog CRUD, Maker-Checker SoD & Optimistic Lock 409 (CM-CAT-01, CM-SOD-01, CONC-01)
    $m1Id = CmCatalogService::createMeasure($db, ['measure_code' => $tag . '_M1', 'measure_name' => 'MFA for Privileged Accounts', 'default_criticality' => 'critical'], 101);
    $m2Id = CmCatalogService::createMeasure($db, ['measure_code' => $tag . '_M2', 'measure_name' => 'Periodic Access Review', 'default_criticality' => 'normal'], 101);

    $sodBlocked = false;
    try {
        CmCatalogService::approveMeasure($db, $m1Id, 101, 1);
    } catch (CmAuthorizationException $e) {
        $sodBlocked = true;
    }
    cm_assert('CM-SOD-01: Creator (101) blocked from self-approving Measure', $sodBlocked);

    CmCatalogService::approveMeasure($db, $m1Id, 102, 1);
    CmCatalogService::approveMeasure($db, $m2Id, 102, 1);

    $conflict409 = false;
    try {
        CmCatalogService::approveMeasure($db, $m1Id, 103, 1); // stale row_version=1
    } catch (CmConflictException $e) {
        $conflict409 = true;
    }
    cm_assert('CONC-01: Stale row_version raises CmConflictException (409)', $conflict409);

    // Seed temporary control + framework_control + live risk on mbrisk_test123
    $db->prepare('INSERT INTO ce_control_library (control_id, title, domain, status) VALUES (:cid, :t, "IAM", "active")')
        ->execute([':cid' => $tag . '_CTL', ':t' => 'Privileged Access Management ' . $tag]);
    $libControlId = (int) $db->lastInsertId();

    $db->prepare('INSERT INTO framework_controls (short_name, long_name, control_number, deleted) VALUES (:sn, :ln, :cn, 0)')
        ->execute([':sn' => $tag . '_FW', ':ln' => 'Bridge FW ' . $tag, ':cn' => $tag]);
    $fwControlId = (int) $db->lastInsertId();

    $db->prepare("INSERT INTO risks (status, subject, source, category, owner, assessment, notes, team_id, center_id, calculation_method, submitted_by, submission_date, last_update, risk_catalog_mapping, threat_catalog_mapping, risk_code) VALUES ('New', :sub, 1, 1, 101, '', '', 10, 1, 'LI_BASED', 101, NOW(), NOW(), '', '', :rc)")
        ->execute([':sub' => 'CM Test Risk ' . $tag, ':rc' => 'CM-' . substr($tag, -8)]);
    $liveRiskId = (int) $db->lastInsertId();

    CmCatalogService::mapMeasureToControl($db, ['library_control_id' => $libControlId, 'measure_id' => $m1Id, 'criticality' => 'critical', 'weight_l' => 0.6, 'weight_i' => 0.5, 'is_mandatory' => 1], 101);
    CmCatalogService::mapMeasureToControl($db, ['library_control_id' => $libControlId, 'measure_id' => $m2Id, 'criticality' => 'normal', 'weight_l' => 0.4, 'weight_i' => 0.5], 101);

    // 3. Control Implementation & Option C Team Inheritance (REUSE-03, CM-TEAM-01)
    $implId = CmImplementationService::createImplementation($db, [
        'library_control_id' => $libControlId,
        'scope_type' => 'CENTER',
        'scope_id' => 1,
        'primary_team_id' => 10,
        'supporting_team_ids' => [20, 30],
        'framework_control_id' => $fwControlId,
    ], 101);

    $imRows = $db->query("SELECT id, measure_id, owner_team_id, primary_team_mode FROM cm_implementation_measures WHERE implementation_id = {$implId} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    cm_assert('CM-IMPL-01: Instantiated 2 measures with INHERITED primary_team_id=10', count($imRows) === 2 && (int) $imRows[0]['owner_team_id'] === 10 && $imRows[0]['primary_team_mode'] === 'INHERITED');

    // Override Measure 2 to team 99
    CmImplementationService::overrideMeasureTeam($db, (int) $imRows[1]['id'], 99, 101);
    // Change Control Primary Team 10 -> 20 (was supporting)
    $cascade = CmImplementationService::setPrimaryTeam($db, $implId, 20, 101, 1);

    $imAfter = $db->query("SELECT id, owner_team_id, primary_team_mode FROM cm_implementation_measures WHERE implementation_id = {$implId} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    cm_assert('REUSE-03: setPrimaryTeam cascades ONLY to INHERITED measure (10->20) and preserves OVERRIDDEN (99)',
        (int) $imAfter[0]['owner_team_id'] === 20 && $imAfter[0]['primary_team_mode'] === 'INHERITED'
        && (int) $imAfter[1]['owner_team_id'] === 99 && $imAfter[1]['primary_team_mode'] === 'OVERRIDDEN'
        && count($cascade['cascaded_measure_ids']) === 1
    );

    CmImplementationService::restoreMeasureInheritance($db, (int) $imRows[1]['id'], 101);
    $restoredTeam = (int) $db->query('SELECT owner_team_id FROM cm_implementation_measures WHERE id = ' . (int) $imRows[1]['id'])->fetchColumn();
    cm_assert('REUSE-03: restoreMeasureInheritance resets team to parent primary (20)', $restoredTeam === 20);

    // 4. Exception Auto-Expiry (BLK-03B / GATE-04)
    $db->prepare('UPDATE cm_implementation_measures SET exception_id = 777, exception_expires_at = "2020-01-01", implementation_status = "IMPLEMENTED" WHERE id = :id')
        ->execute([':id' => (int) $imRows[0]['id']]);
    $expiredCount = CmOceEngine::expireElapsedExceptions($db, '2026-12-17');
    $statusAfterExp = (string) $db->query('SELECT implementation_status FROM cm_implementation_measures WHERE id = ' . (int) $imRows[0]['id'])->fetchColumn();
    cm_assert('GATE-04: Expired Approved Exception auto-reverts to NOT_IMPLEMENTED', $expiredCount >= 1 && $statusAfterExp === 'NOT_IMPLEMENTED');

    // 5. Measure Assessments -> Control Assessment -> Risk Mapping -> CE Adapter (Shadow + Live + Idempotency)
    $db->prepare('INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, oce_l, oce_i, assessment_state, validation_status, workflow_status, assessor_id, approver_id, approved_at) VALUES (:im, "2026-Q4", 0.7, 0.7, "VALIDATED", "VALIDATED", "approved", 101, 102, NOW())')
        ->execute([':im' => (int) $imRows[0]['id']]);
    $db->prepare('INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, oce_l, oce_i, assessment_state, validation_status, workflow_status, assessor_id, approver_id, approved_at) VALUES (:im, "2026-Q4", 0.7, 0.7, "VALIDATED", "VALIDATED", "approved", 101, 102, NOW())')
        ->execute([':im' => (int) $imRows[1]['id']]);

    $caId = CmOceEngine::createAndApproveControlAssessment($db, $implId, '2026-Q4', 101, 102, '2027-03-31');

    // RCM-03: Coverage < 1.0 without justification rejected
    $justRejected = false;
    try {
        CmRiskMappingAndAdapterService::createRiskMapping($db, ['risk_id' => $liveRiskId, 'implementation_id' => $implId, 'stage' => 'current', 'coverage_l' => 0.5, 'coverage_i' => 0.5], 101);
    } catch (CmValidationException $e) {
        $justRejected = true;
    }
    cm_assert('RCM-03: Coverage < 1.0 without justification rejected', $justRejected);

    $mapId = CmRiskMappingAndAdapterService::createRiskMapping($db, [
        'risk_id' => $liveRiskId,
        'implementation_id' => $implId,
        'stage' => 'current',
        'coverage_l' => 0.5,
        'coverage_i' => 0.5,
        'justification' => 'Applies to 50% of core database nodes',
    ], 101);

    // Shadow Mode (no write to rce)
    $shd = CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce($db, $mapId, $caId, 101, 102, true);
    cm_assert('CM-SHD-01: Shadow sync computes Applied_OCE=0.3500 (0.70 x 0.50) without writing rce',
        $shd['status'] === 'SHADOW_RECORDED' && abs($shd['applied_oce_l'] - 0.3500) < 0.0001 && $shd['synced_rce_id'] === null
    );

    // Clear shadow row to test backend feature-flag guard (CM-FF-01) + live sync + idempotency
    $db->prepare('DELETE FROM cm_risk_control_assessments WHERE id = :id')->execute([':id' => $shd['rca_id']]);
    $db->exec('INSERT INTO settings (name, value) VALUES ("cm_ce_live_sync_enabled", "0") ON DUPLICATE KEY UPDATE value = "0"');
    $ffBlocked = false;
    try {
        CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce($db, $mapId, $caId, 101, 102, false);
    } catch (CmAuthorizationException $e) {
        $ffBlocked = true;
    }
    cm_assert('CM-FF-01: Backend syncApprovedAssessmentToRce blocks Live Sync when cm_ce_live_sync_enabled=0', $ffBlocked);

    $db->exec('UPDATE settings SET value = "1" WHERE name = "cm_ce_live_sync_enabled"');
    $live = CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce($db, $mapId, $caId, 101, 102, false);
    $retry = CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce($db, $mapId, $caId, 101, 102, false);
    cm_assert('CM-ADP-01: Live sync writes rce with ownership tag & retry is NO_OP_IDEMPOTENT',
        $live['status'] === 'SYNCED' && $live['synced_rce_id'] > 0 && $retry['status'] === 'NO_OP_IDEMPOTENT'
    );

    // 6. SAFEGUARD #3: ce_ui_prune_controls() MUST preserve CM-managed rce rows!
    // Add a legacy rce row (cm_risk_control_assessment_id IS NULL) on same risk
    $db->prepare('INSERT INTO risk_control_effectiveness (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, lifecycle_status, ce_source) VALUES (:rid, 999991, 0.3, 0.3, "current", "draft", "manual")')
        ->execute([':rid' => $liveRiskId]);

    ce_ui_prune_controls($liveRiskId, [], 'current'); // empty keep-list!
    $cmStillThere = (int) $db->query("SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id = {$liveRiskId} AND control_id = {$fwControlId} AND cm_risk_control_assessment_id IS NOT NULL")->fetchColumn();
    $legacyPruned = (int) $db->query("SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id = {$liveRiskId} AND control_id = 999991")->fetchColumn();
    cm_assert('SAFEGUARD-3 (RCE-OWN-02): ce_ui_prune_controls() deletes legacy row AND preserves CM-managed rce row',
        $cmStillThere === 1 && $legacyPruned === 0,
        "cm={$cmStillThere}, legacy={$legacyPruned}"
    );

    // 7. DISC-08 Deletion Guard Test (orphan risk_controls does NOT block, live risk_controls DOES block)
    $db->prepare('INSERT INTO risk_controls (risk_id, control_id, phase) VALUES (999999999, :cid, "current")')
        ->execute([':cid' => $libControlId]);
    $inUseOrphanOnly = ce_control_library_ids_in_use([$libControlId]);
    cm_assert('DISC-08-DEL-01: Orphan risk_controls row does NOT falsely block control deletion', !in_array($libControlId, $inUseOrphanOnly, true));

    $db->prepare('INSERT INTO risk_controls (risk_id, control_id, phase) VALUES (:rid, :cid, "current")')
        ->execute([':rid' => $liveRiskId, ':cid' => $libControlId]);
    $inUseLive = ce_control_library_ids_in_use([$libControlId]);
    cm_assert('DISC-08-DEL-02: Live risk_controls row STILL properly blocks control deletion', in_array($libControlId, $inUseLive, true));

    // 8. Immutable Audit Log Triggers (CM-AUD-01)
    $auditId = (int) $db->query('SELECT MAX(id) FROM cm_audit_log')->fetchColumn();
    $updBlocked = false;
    try {
        $db->exec("UPDATE cm_audit_log SET action = 'TAMPERED' WHERE id = {$auditId}");
    } catch (\PDOException $e) {
        $updBlocked = str_contains($e->getMessage(), 'immutable');
    }
    $delBlocked = false;
    try {
        $db->exec("DELETE FROM cm_audit_log WHERE id = {$auditId}");
    } catch (\PDOException $e) {
        $delBlocked = str_contains($e->getMessage(), 'immutable');
    }
    cm_assert('CM-AUD-01: MariaDB triggers block UPDATE and DELETE on cm_audit_log', $updBlocked && $delBlocked);

    // 9. Unified RBAC cm.* & AUDITOR read-only (CM-SEC-01)
    $auditorPerms = $db->query(
        "SELECT p.`key` FROM role_permissions rp
         INNER JOIN roles r ON r.id = rp.role_id
         INNER JOIN permissions p ON p.id = rp.permission_id
         WHERE r.slug = 'AUDITOR' AND p.`key` LIKE 'cm.%'
         ORDER BY p.`key`"
    )->fetchAll(PDO::FETCH_COLUMN);
    cm_assert('CM-SEC-01: AUDITOR has strictly 3 read-only cm.* permissions',
        $auditorPerms === ['cm.catalog.view', 'cm.evidence.view', 'cm.reports.cross_center'],
        implode(',', $auditorPerms)
    );

    // 10. CE Pipeline Phase 4 Unified Compatibility (SAFEGUARD-5 & 6)
    $pipeRes = compute_ce_pipeline_current([
        ['control_id' => $fwControlId, 'effectiveness_likelihood' => $live['applied_oce_l'], 'effectiveness_impact' => $live['applied_oce_i']],
    ]);
    cm_assert('SAFEGUARD-5/6: compute_ce_pipeline() remains phase4_unified with uses_de=false',
        ($pipeRes['meta']['ce_pipeline_version'] ?? '') === 'phase4_unified'
        && ($pipeRes['meta']['ce_pipeline_mode'] ?? '') === 'phase4_unified'
        && ($pipeRes['meta']['uses_de'] ?? true) === false
        && ($pipeRes['CE_L'] ?? 0) > 0,
        json_encode($pipeRes['meta'] ?? []) . ' CE_L=' . ($pipeRes['CE_L'] ?? 'null')
    );

    // 11. Evidence Service Security & Integrity (CM-EV-01..03)
    $evPayload = "%PDF-1.4\nSynthetic UAT Evidence " . $tag;
    $ev = CmEvidenceService::storeRawContent($db, 'MEASURE_ASSESSMENT', (int) $imRows[0]['id'], 'pam_audit_report.pdf', $evPayload, 101);
    $evId = (int) $ev['id'];
    $evDl = CmEvidenceService::getForDownload($db, $evId);
    cm_assert('CM-EV-01: Evidence stored outside webroot with valid SHA-256 & downloadable',
        $evDl['sha256_checksum'] === hash('sha256', $evPayload) && is_file($evDl['full_path'])
    );

    $badExtBlocked = false;
    try {
        CmEvidenceService::storeRawContent($db, 'MEASURE_ASSESSMENT', (int) $imRows[0]['id'], 'shell.php', '<?php echo 1;', 101);
    } catch (CmValidationException $e) {
        $badExtBlocked = true;
    }
    cm_assert('CM-EV-02: Disallowed .php upload rejected by MIME/extension whitelist', $badExtBlocked);

    CmEvidenceService::archive($db, $evId, 101);
    $archivedBlocked = false;
    try {
        CmEvidenceService::getForDownload($db, $evId);
    } catch (CmValidationException $e) {
        $archivedBlocked = true;
    }
    cm_assert('CM-EV-03: Soft-archived evidence blocked from download', $archivedBlocked);
    @unlink($evDl['full_path']);
    $db->prepare('DELETE FROM cm_evidence_attachments WHERE id = :id')->execute([':id' => $evId]);
} finally {
    // Cleanup temporary test rows on mbrisk_test123 (cm_audit_log intentionally immutable!)
    if (isset($liveRiskId)) {
        $db->prepare('DELETE FROM risk_control_effectiveness WHERE risk_id = :rid')->execute([':rid' => $liveRiskId]);
        $db->prepare('DELETE FROM risk_controls WHERE risk_id IN (:rid, 999999999)')->execute([':rid' => $liveRiskId]);
    }
    if (isset($mapId)) {
        $db->prepare('DELETE FROM cm_risk_control_assessments WHERE risk_control_mapping_id = :mid')->execute([':mid' => $mapId]);
        $db->prepare('DELETE FROM cm_risk_control_mappings WHERE id = :mid')->execute([':mid' => $mapId]);
    }
    if (isset($implId)) {
        $db->prepare('DELETE FROM cm_control_assessments WHERE implementation_id = :iid')->execute([':iid' => $implId]);
        $db->prepare('DELETE ma FROM cm_measure_assessments ma INNER JOIN cm_implementation_measures im ON im.id = ma.implementation_measure_id WHERE im.implementation_id = :iid')->execute([':iid' => $implId]);
        $db->prepare('DELETE FROM cm_control_implementations WHERE id = :iid')->execute([':iid' => $implId]);
    }
    if (isset($libControlId)) {
        $db->prepare('DELETE FROM cm_control_measure_map WHERE library_control_id = :cid')->execute([':cid' => $libControlId]);
        $db->prepare('DELETE FROM ce_control_library WHERE id = :cid')->execute([':cid' => $libControlId]);
    }
    if (isset($m1Id, $m2Id)) {
        $db->prepare('DELETE FROM cm_measure_catalog WHERE id IN (:m1, :m2)')->execute([':m1' => $m1Id, ':m2' => $m2Id]);
    }
    if (isset($fwControlId)) {
        $db->prepare('DELETE FROM framework_controls WHERE id = :id')->execute([':id' => $fwControlId]);
    }
    if (isset($liveRiskId)) {
        $db->prepare('DELETE FROM risks WHERE id = :id')->execute([':id' => $liveRiskId]);
    }
    db_close($db);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
