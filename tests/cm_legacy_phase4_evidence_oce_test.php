<?php
declare(strict_types=1);

/**
 * Automated Verification Suite for Legacy Control Management Phase 4 — Evidence & OCE Assurance.
 * Self-contained fixtures on isolated DB_DATABASE=mbrisk_test123 (NEVER production mbriskdata!).
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: cm_legacy_phase4_evidence_oce_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

define('IN_SIMPLERISK', true);
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/cm/CmAuditService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmScopeService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmEvidenceService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmOceEngine.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyControlService.php');

use Cm\CmAuthorizationException;
use Cm\CmEvidenceService;
use Cm\CmLegacyControlService;
use Cm\CmOceEngine;
use Cm\CmScopeService;
use Cm\CmValidationException;

$db = db_open();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
if ($dbName !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: Connected DB is '{$dbName}', expected mbrisk_test123!\n");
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

echo "=== Legacy Control Management Phase 4 — Evidence & OCE Suite (DB: {$dbName}) ===\n";

$rcePreHash = hash('sha256', json_encode($db->query('SELECT * FROM risk_control_effectiveness ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)));
$rsPreHash = hash('sha256', json_encode($db->query('SELECT * FROM risk_scoring ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)));

$createdEvidenceFiles = [];
$db->beginTransaction();

try {
    $makerUid = 9;
    $globalRoleId = (int) $db->query("SELECT id FROM roles WHERE slug = 'GLOBAL_ADMIN' LIMIT 1")->fetchColumn();
    $db->exec("INSERT INTO user (enabled, type, username, name, email, password, admin, role_id) VALUES (1, 'simplerisk', 'p4_global_checker', 'P4 Global Checker', 'p4chk@test.local', 'x', 1, {$globalRoleId})");
    $checkerUid = (int) $db->lastInsertId();
    $db->exec("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES ({$checkerUid}, {$globalRoleId}, 'GLOBAL', NULL, NULL)");

    $teamUid = (int) $db->query("SELECT user_id FROM role_scopes WHERE scope_type = 'TEAM' AND user_id NOT IN (SELECT user_id FROM role_scopes WHERE scope_type = 'GLOBAL') LIMIT 1")->fetchColumn();
    $teamScope = CmScopeService::resolveUserScope($db, $teamUid);
    $otherTeamId = 99991;
    $userTeamId = !empty($teamScope['team_ids']) ? (int) $teamScope['team_ids'][0] : 1;

    // Seed Legacy #10475 equivalent + Enterprise #69 (A.5.15) & #72 (A.5.18)
    $db->exec("INSERT INTO framework_controls (short_name, description, is_implicit, definition_source, deleted) VALUES ('[P4] Kiểm soát truy cập người dùng', 'Composite IAM', 0, 'manual', 0)");
    $fcId = (int) $db->lastInsertId();
    $db->exec("INSERT INTO cm_legacy_control_registry (framework_control_id, source_type, classification, lifecycle_status, governance_status, mapping_eligible, scope_type, scope_id, created_by, updated_by) VALUES ({$fcId}, 'MANUAL', 'BUSINESS', 'REVIEW_REQUIRED', 'NOT_READY', 1, 'TEAM', {$userTeamId}, {$makerUid}, {$makerUid})");
    $regId = (int) $db->lastInsertId();

    $db->exec("INSERT INTO ce_control_library (control_id, title, domain, status, approval_status, version) VALUES ('ISO27001-A.5.15-P4', 'Kiểm soát truy cập', 'KS tổ chức/vận hành', 'active', 'approved', 1)");
    $ent69 = (int) $db->lastInsertId();
    $db->exec("INSERT INTO ce_control_library (control_id, title, domain, status, approval_status, version) VALUES ('ISO27001-A.5.18-P4', 'Quyền truy cập', 'KS tổ chức/vận hành', 'active', 'approved', 1)");
    $ent72 = (int) $db->lastInsertId();

    // Map Legacy -> #69 and #72 (PARTIAL, APPROVED)
    $map69 = CmLegacyControlService::proposeMapping($db, $regId, $ent69, 'PARTIAL', 'P4 test A.5.15', $makerUid, 0.50);
    $map72 = CmLegacyControlService::proposeMapping($db, $regId, $ent72, 'PARTIAL', 'P4 test A.5.18', $makerUid, 0.60);
    CmLegacyControlService::approveMapping($db, $map69, $checkerUid, 1);
    CmLegacyControlService::approveMapping($db, $map72, $checkerUid, 1);

    // Seed distinct Measures for #69 (1 critical + 1 normal) and #72 (1 critical)
    $db->exec("INSERT INTO cm_measure_catalog (measure_code, measure_name, measure_type, default_criticality, effective_from, lifecycle_status, created_by) VALUES ('P4-M69-CRIT', 'Access Rule Enforcement', 'preventive', 'critical', '2026-12-21', 'approved', {$makerUid})");
    $m69Crit = (int) $db->lastInsertId();
    $db->exec("INSERT INTO cm_measure_catalog (measure_code, measure_name, measure_type, default_criticality, effective_from, lifecycle_status, created_by) VALUES ('P4-M69-NORM', 'RBAC Matrix Review', 'detective', 'normal', '2026-12-21', 'approved', {$makerUid})");
    $m69Norm = (int) $db->lastInsertId();
    $db->exec("INSERT INTO cm_measure_catalog (measure_code, measure_name, measure_type, default_criticality, effective_from, lifecycle_status, created_by) VALUES ('P4-M72-CRIT', 'Provisioning & Revocation SLA', 'preventive', 'critical', '2026-12-21', 'approved', {$makerUid})");
    $m72Crit = (int) $db->lastInsertId();

    $db->exec("INSERT INTO cm_control_measure_map (library_control_id, measure_id, criticality, weight_l, weight_i, effective_from) VALUES ({$ent69}, {$m69Crit}, 'critical', 0.60, 0.60, '2026-12-21')");
    $db->exec("INSERT INTO cm_control_measure_map (library_control_id, measure_id, criticality, weight_l, weight_i, effective_from) VALUES ({$ent69}, {$m69Norm}, 'normal', 0.40, 0.40, '2026-12-21')");
    $db->exec("INSERT INTO cm_control_measure_map (library_control_id, measure_id, criticality, weight_l, weight_i, effective_from) VALUES ({$ent72}, {$m72Crit}, 'critical', 1.00, 1.00, '2026-12-21')");

    // Seed Implementations: #69 in otherTeamId (out-of-scope for $teamUid), #72 in userTeamId (in-scope for $teamUid)
    $db->exec("INSERT INTO cm_control_implementations (library_control_id, library_version, scope_type, scope_id, primary_team_id, status, assessment_cycle, created_by, updated_by) VALUES ({$ent69}, 1, 'TEAM', {$otherTeamId}, {$otherTeamId}, 'active', 'quarterly', {$makerUid}, {$makerUid})");
    $impl69 = (int) $db->lastInsertId();
    $db->exec("INSERT INTO cm_control_implementations (library_control_id, library_version, scope_type, scope_id, primary_team_id, status, assessment_cycle, created_by, updated_by) VALUES ({$ent72}, 1, 'TEAM', {$userTeamId}, {$userTeamId}, 'active', 'quarterly', {$makerUid}, {$makerUid})");
    $impl72 = (int) $db->lastInsertId();

    $db->exec("INSERT INTO cm_implementation_measures (implementation_id, measure_id, owner_team_id, implementation_status) VALUES ({$impl69}, {$m69Crit}, {$otherTeamId}, 'IMPLEMENTED')");
    $im69Crit = (int) $db->lastInsertId();
    $db->exec("INSERT INTO cm_implementation_measures (implementation_id, measure_id, owner_team_id, implementation_status) VALUES ({$impl69}, {$m69Norm}, {$otherTeamId}, 'IMPLEMENTED')");
    $im69Norm = (int) $db->lastInsertId();
    $db->exec("INSERT INTO cm_implementation_measures (implementation_id, measure_id, owner_team_id, implementation_status) VALUES ({$impl72}, {$m72Crit}, {$userTeamId}, 'IMPLEMENTED')");
    $im72Crit = (int) $db->lastInsertId();

    // Seed Measure Assessments for Period 2026-Q4:
    // #69: Critical FAILED (0.00) + Normal VALIDATED (0.90) => Gate 0.1000!
    $db->exec("INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, assessment_state, oce_l, oce_i, workflow_status, assessor_id, approver_id, approved_at) VALUES ({$im69Crit}, '2026-Q4', 'FAILED', 0.0000, 0.0000, 'approved', {$makerUid}, {$checkerUid}, NOW())");
    $ma69Crit = (int) $db->lastInsertId();
    $db->exec("INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, assessment_state, oce_l, oce_i, workflow_status, assessor_id, approver_id, approved_at) VALUES ({$im69Norm}, '2026-Q4', 'VALIDATED', 0.9000, 0.9000, 'approved', {$makerUid}, {$checkerUid}, NOW())");

    // #72: Critical APPROVED_EXCEPTION (0.80) => Gate 0.3000!
    $futureExp = date('Y-m-d', strtotime('+60 days'));
    CmOceEngine::grantApprovedException($db, $im72Crit, $makerUid, $checkerUid, $futureExp, 'Approved temporary exception with compensating review');
    $db->exec("INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, assessment_state, oce_l, oce_i, workflow_status, assessor_id, approver_id, approved_at) VALUES ({$im72Crit}, '2026-Q4', 'APPROVED_EXCEPTION', 0.8000, 0.8000, 'approved', {$makerUid}, {$checkerUid}, NOW())");
    $ma72Crit = (int) $db->lastInsertId();

    // P4-EV-01: Valid evidence upload + disallowed extension block
    $ev1 = CmEvidenceService::storeRawContent($db, 'MEASURE_ASSESSMENT', $ma69Crit, 'a515_audit_log.txt', 'Phase 4 A.5.15 evidence payload', $makerUid);
    $createdEvidenceFiles[] = CmEvidenceService::storageRoot() . '/' . $ev1['storage_path'];
    $ev2 = CmEvidenceService::storeRawContent($db, 'MEASURE_ASSESSMENT', $ma72Crit, 'a518_review_signoff.txt', 'Phase 4 A.5.18 evidence payload', $makerUid);
    $createdEvidenceFiles[] = CmEvidenceService::storageRoot() . '/' . $ev2['storage_path'];
    $badExtBlocked = false;
    try {
        CmEvidenceService::storeRawContent($db, 'MEASURE_ASSESSMENT', $ma69Crit, 'malicious.php', '<?php echo 1;', $makerUid);
    } catch (CmValidationException $e) {
        $badExtBlocked = true;
    }
    $assert('P4-EV-01', $ev1['id'] > 0 && $ev2['id'] > 0 && $badExtBlocked, 'Valid evidence stored with SHA-256; disallowed .php blocked');

    // P4-EV-02: Non-destructive archive blocks download
    $evArch = CmEvidenceService::storeRawContent($db, 'MEASURE_ASSESSMENT', $ma72Crit, 'old_evidence.txt', 'Old copy', $makerUid);
    $createdEvidenceFiles[] = CmEvidenceService::storageRoot() . '/' . $evArch['storage_path'];
    CmEvidenceService::archive($db, $evArch['id'], $checkerUid);
    $archBlocked = false;
    try {
        CmEvidenceService::getForDownload($db, $evArch['id']);
    } catch (CmValidationException $e) {
        $archBlocked = true;
    }
    $assert('P4-EV-02', $archBlocked, 'Archived evidence retained in DB and blocked from download');

    // P4-SOD-01: Self-approval blocked on Control Assessment
    $caSodBlocked = false;
    try {
        CmOceEngine::createAndApproveControlAssessment($db, $impl69, '2026-Q4', $makerUid, $makerUid, $futureExp);
    } catch (CmAuthorizationException $e) {
        $caSodBlocked = true;
    }
    $assert('P4-SOD-01', $caSodBlocked, 'Control Assessment Maker-Checker SoD blocks self-approval');

    // P4-GATE-01 & P4-GATE-02: Approve assessments and verify 0.1000 & 0.3000 Critical Measure Gates
    $ca69 = CmOceEngine::createAndApproveControlAssessment($db, $impl69, '2026-Q4', $makerUid, $checkerUid, $futureExp);
    $ca72 = CmOceEngine::createAndApproveControlAssessment($db, $impl72, '2026-Q4', $makerUid, $checkerUid, $futureExp);
    $row69 = $db->query("SELECT final_oce_l, final_oce_i, gate_l, gate_i FROM cm_control_assessments WHERE id = {$ca69}")->fetch(PDO::FETCH_ASSOC);
    $row72 = $db->query("SELECT final_oce_l, final_oce_i, gate_l, gate_i FROM cm_control_assessments WHERE id = {$ca72}")->fetch(PDO::FETCH_ASSOC);
    $assert('P4-GATE-01', (float)$row69['final_oce_l'] === 0.1000 && (float)$row69['gate_l'] === 0.1000, "Critical FAILED capped #69 at 0.1000 (got {$row69['final_oce_l']})");
    $assert('P4-GATE-02', (float)$row72['final_oce_l'] === 0.3000 && (float)$row72['gate_l'] === 0.3000, "Critical APPROVED_EXCEPTION capped #72 at 0.3000 (got {$row72['final_oce_l']})");

    // P4-DETAIL-01: GLOBAL user sees OCE & Gate summary on Legacy detail, ZERO attachment paths leaked
    $detailGlobal = CmLegacyControlService::getDetail($db, $makerUid, $fcId);
    $byEnt = [];
    foreach ($detailGlobal['enterprise_mappings'] as $em) {
        $byEnt[(int)$em['enterprise_control_id']] = $em['enterprise_oce_summary'] ?? null;
    }
    $rawJson = json_encode($detailGlobal);
    $noPathLeak = strpos($rawJson, 'storage_path') === false
        && strpos($rawJson, 'a515_audit_log.txt') === false
        && strpos($rawJson, 'a518_review_signoff.txt') === false;
    $assert('P4-DETAIL-01',
        isset($byEnt[$ent69], $byEnt[$ent72])
        && $byEnt[$ent69]['latest_oce_l'] === 0.1
        && $byEnt[$ent69]['gate_triggered'] === true
        && $byEnt[$ent69]['evidence_count'] === 1
        && $byEnt[$ent72]['latest_oce_l'] === 0.3
        && $byEnt[$ent72]['gate_triggered'] === true
        && $byEnt[$ent72]['evidence_count'] === 1
        && $noPathLeak,
        'Legacy detail exposes scoped OCE & Gate summary with ZERO attachment path/file leakage'
    );

    // P4-IDOR-01: Scoped TEAM user cannot see out-of-scope #69 implementation/OCE, CAN see in-scope #72
    $canOther = CmScopeService::canAccessImplementation($db, $teamUid, $impl69);
    $detailTeam = CmLegacyControlService::getDetail($db, $teamUid, $fcId);
    $teamByEnt = [];
    foreach ($detailTeam['enterprise_mappings'] as $em) {
        $teamByEnt[(int)$em['enterprise_control_id']] = $em['enterprise_oce_summary'] ?? null;
    }
    $assert('P4-IDOR-01',
        !$canOther
        && $teamByEnt[$ent69]['implementation_count'] === 0
        && $teamByEnt[$ent69]['latest_oce_l'] === null
        && $teamByEnt[$ent69]['evidence_count'] === 0
        && $teamByEnt[$ent72]['implementation_count'] === 1
        && $teamByEnt[$ent72]['latest_oce_l'] === 0.3,
        "Cross-team IDOR blocked: team uid={$teamUid} sees 0 data for out-of-scope #69, sees 0.3000 for in-scope #72"
    );

    // P4-ZERO-CE-01: Zero diff on risk_control_effectiveness and risk_scoring
    $rcePostHash = hash('sha256', json_encode($db->query('SELECT * FROM risk_control_effectiveness ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)));
    $rsPostHash = hash('sha256', json_encode($db->query('SELECT * FROM risk_scoring ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)));
    $assert('P4-ZERO-CE-01', $rcePreHash === $rcePostHash && $rsPreHash === $rsPostHash, '0.0000 diff on risk_control_effectiveness and risk_scoring');

    $db->rollBack();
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
}

echo "\nSUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed > 0 ? 1 : 0);
