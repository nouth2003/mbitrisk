<?php

declare(strict_types=1);

/**
 * Phase 8 — Post-Production Security Monitoring & Reassessment tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/security_monitoring_phase8_test.php
 *
 * Covers Groups A-Z + AA+ : monitoring creation/activation, RBAC, project scope,
 * periodic review, due detection, trigger creation/idempotency, reassessment
 * lifecycle/SoD, classification/profile/risk/finding/compliance/reconciliation/
 * exception/gate triggers, gate re-entry, stale detection, concurrency,
 * transaction rollback, lifecycle boundary, Risk/CE/Compliance/Finding/
 * Reconciliation boundaries, review-cycle integration, incident extension point,
 * multiple triggers, duplicate suppression, history preservation, closed/
 * completed/conditional/override behavior, performance, repeatability.
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/project_intake.php';
require_once dirname(__DIR__) . '/includes/project_assessment.php';
require_once dirname(__DIR__) . '/includes/project_findings.php';
require_once dirname(__DIR__) . '/includes/finding_reconciliation.php';
require_once dirname(__DIR__) . '/includes/compliance.php';
require_once dirname(__DIR__) . '/includes/compliance_assignment.php';
require_once dirname(__DIR__) . '/includes/security_gate.php';
require_once dirname(__DIR__) . '/includes/security_monitoring.php';

function p8_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function p8_actor(int $uid): void
{
    $_SESSION = ['uid' => $uid, 'user' => 'p8actor' . $uid, 'name' => 'Actor'];
}

function p8_run(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $adminUid = 9;
    $tempUsers = [];
    $createdProjects = [];
    $createdAssessments = [];
    $createdRisks = [];
    $createdFindings = [];
    $createdReconciliations = [];
    $createdAssignments = [];
    $createdAudits = [];
    $createdGates = [];
    $createdMonitoring = [];
    $createdRequests = [];
    $createdExceptions = [];

    $mkUser = function (int $roleId) use ($db, $suffix): int {
        $u = "p8_" . bin2hex(random_bytes(3)) . "_" . $suffix;
        $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u,:n,:e,:p,:r)");
        $stmt->execute([':u' => $u, ':n' => $u, ':e' => $u . '@t.local', ':p' => bin2hex(random_bytes(8)), ':r' => $roleId]);
        return (int) $db->lastInsertId();
    };
    $mkRisk = function (int $projectId, int $teamId, string $subject) use ($db, $adminUid): int {
        $riskId = submit_risk(
            'new', $subject, '', 0, '', '', 0, 0, $teamId, '', $adminUid, 'phase8 test', 'phase8 test risk',
            $projectId, $adminUid, false, [], [], [], '', true, [], 0, 'CONTROL_BASED', 'LI_BASED'
        );
        if (!is_numeric($riskId) || (int) $riskId <= 0) {
            throw new RuntimeException('submit_risk failed');
        }
        return (int) $riskId;
    };

    $mkProject = function (string $classification, string $label) use ($db, $suffix, $adminUid, $mkRisk, &$createdProjects, &$createdAssessments, &$createdRisks): array {
        $projId = (int) project_create($adminUid, ['name' => 'P8 ' . $label . ' ' . $suffix, 'team_id' => 1])['id'];
        $createdProjects[] = $projId;
        project_update($adminUid, $projId, ['lifecycle_stage' => 'active']);
        $db->exec("UPDATE projects SET security_classification = " . $db->quote($classification) . " WHERE value = " . (int) $projId);

        $a = project_assessment_create($adminUid, $projId, ['status' => 'not_started']);
        $assessId = (int) $a['id'];
        $createdAssessments[] = $assessId;
        project_assessment_submit($adminUid, $assessId);
        project_assessment_update($adminUid, $assessId, ['status' => 'approved']);

        $riskId = $mkRisk($projId, 1, 'P8 risk ' . $label . ' ' . $suffix);
        $createdRisks[] = $riskId;
        submit_risk_scoring($riskId, '5', '2', '2');
        $db->exec(
            "INSERT INTO risk_control_effectiveness
                (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, lifecycle_status, ce_source, ce_operating_percent, ce_target_percent, ce_level_l, ce_level_i)
             VALUES (" . (int) $riskId . ", 8674, 0, 0, 'current', 'approved', 'calculated', 0.9, 0.9, 4, 4)"
        );
        return ['proj' => $projId, 'assess' => $assessId, 'risk' => $riskId];
    };

    // A project that has passed the Security Gate (active -> completed).
    // The gate requester and reviewer must differ (Phase 7 SoD).
    $mkLiveProject = function (string $classification, string $label, int $requester, int $reviewer) use ($adminUid, $mkProject, &$createdGates): array {
        $ready = $mkProject($classification, $label);
        p8_actor($requester);
        $gate = security_gate_create($requester, $ready['proj']);
        $gateId = (int) $gate['id'];
        $createdGates[] = $gateId;
        security_gate_evaluate($requester, $gateId);
        security_gate_request_review($requester, $gateId);
        p8_actor($reviewer);
        security_gate_start_review($reviewer, $gateId);
        security_gate_approve($reviewer, $gateId, 'go-live approval');
        $ready['gate_id'] = $gateId;
        return $ready;
    };

    /** Drive a reassessment through completion. */
    $driveReassessment = function (int $requestId, int $assignee, int $reviewer) use ($db): bool {
        p8_actor($assignee);
        $r = security_reassessment_assign($assignee, $requestId, $assignee);
        if (!($r['success'] ?? false)) {
            return false;
        }
        $r = security_reassessment_start($assignee, $requestId);
        if (!($r['success'] ?? false)) {
            return false;
        }
        $r = security_reassessment_capture_evidence($assignee, $requestId);
        if (($r['error'] ?? null) !== null) {
            return false;
        }
        $r = security_reassessment_submit($assignee, $requestId);
        if (!($r['success'] ?? false)) {
            return false;
        }
        p8_actor($reviewer);
        $r = security_reassessment_review($reviewer, $requestId, 'start');
        if (!($r['success'] ?? false)) {
            return false;
        }
        $r = security_reassessment_complete($reviewer, $requestId, 'reviewed');
        return (bool) ($r['success'] ?? false);
    };

    try {
        // Actors.
        $managerUid = $mkUser(48);
        $tempUsers[] = $managerUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $managerUid]);
        $assigneeUid = $mkUser(48);
        $tempUsers[] = $assigneeUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $assigneeUid]);
        $reviewerUid = $mkUser(48);
        $tempUsers[] = $reviewerUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $reviewerUid]);
        $outsiderUid = $mkUser(48);
        $tempUsers[] = $outsiderUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'TEAM',2,41)")->execute([':u' => $outsiderUid]);
        $auditorUid = $mkUser(47);
        $tempUsers[] = $auditorUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,47,'GLOBAL')")->execute([':u' => $auditorUid]);
        $noPermUid = $mkUser(48);
        $tempUsers[] = $noPermUid;
        $testId = (int) $db->query('SELECT id FROM framework_control_tests ORDER BY id LIMIT 1')->fetchColumn();

        // ------------------------------------------------------------------
        // A. Monitoring creation
        // ------------------------------------------------------------------
        $projA = $mkProject('low', 'A');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projA['proj']);
        p8_assert(($m['id'] ?? 0) > 0 && ($m['error'] ?? null) === null, 'A: monitoring created');
        $monA = (int) $m['id'];
        $createdMonitoring[] = $monA;
        p8_assert(security_monitoring_get($monA)['status'] === 'active', 'A: initial status active');
        $mdup = security_monitoring_create($managerUid, $projA['proj']);
        p8_assert((int) $mdup['id'] === $monA && ($mdup['duplicate'] ?? false) === true, 'A: one monitoring per project (idempotent)');

        // ------------------------------------------------------------------
        // B. Monitoring activation (posture snapshot captured)
        // ------------------------------------------------------------------
        $snapA = security_monitoring_latest_snapshot($monA);
        p8_assert($snapA !== null && !empty($snapA['fingerprint']), 'B: posture snapshot captured on activation');
        p8_assert((string) security_monitoring_get($monA)['posture_fingerprint'] === (string) $snapA['fingerprint'], 'B: monitoring fingerprint synced');
        p8_assert($snapA['classification'] === 'low', 'B: snapshot classification stored');

        // ------------------------------------------------------------------
        // C. RBAC
        // ------------------------------------------------------------------
        foreach (['project.monitoring.view', 'project.monitoring.manage', 'project.monitoring.reassess', 'project.monitoring.review', 'project.monitoring.configure'] as $perm) {
            p8_assert(rbac_can($noPermUid, $perm) === false, "C: USER lacks {$perm}");
            p8_assert(rbac_can($managerUid, $perm) === true, "C: RISK_MANAGER has {$perm}");
        }
        p8_assert(rbac_can($auditorUid, 'project.monitoring.view') === true, 'C: AUDITOR has view');
        p8_assert(rbac_can($auditorUid, 'project.monitoring.manage') === false, 'C: AUDITOR lacks manage');
        p8_assert(rbac_can($auditorUid, 'project.monitoring.reassess') === false, 'C: AUDITOR lacks reassess');
        p8_assert(rbac_can($auditorUid, 'project.monitoring.review') === false, 'C: AUDITOR lacks review');
        p8_actor($noPermUid);
        $r = security_monitoring_create($noPermUid, $projA['proj']);
        p8_assert(($r['error'] ?? null) !== null, 'C: unauthorized user cannot create monitoring');

        // ------------------------------------------------------------------
        // D. Project scope
        // ------------------------------------------------------------------
        p8_actor($outsiderUid);
        $r = security_monitoring_detect_changes($outsiderUid, $monA);
        p8_assert(($r['error'] ?? null) !== null, 'D: outsider cannot access Project A monitoring');

        // ------------------------------------------------------------------
        // E/F. Periodic review + due detection (idempotent)
        // ------------------------------------------------------------------
        $projE = $mkProject('low', 'E');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projE['proj']);
        $monE = (int) $m['id'];
        $createdMonitoring[] = $monE;
        p8_assert((string) security_monitoring_get($monE)['next_review_due'] !== '', 'E: next_review_due scheduled');
        // Force the review due date into the past.
        $db->exec('UPDATE security_monitoring SET next_review_due = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE id = ' . (int) $monE);
        $r = security_monitoring_detect_due_reviews($managerUid, $projE['proj']);
        p8_assert(count($r['due']) === 1, 'F: due review detected');
        p8_assert(security_monitoring_get($monE)['status'] === 'review_due', 'F: monitoring status review_due');
        $periodicRequest = (int) $db->query('SELECT id FROM security_reassessment_requests WHERE monitoring_id = ' . (int) $monE . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        $createdRequests[] = $periodicRequest;
        p8_assert($periodicRequest > 0, 'F: periodic_review reassessment created');
        $r = security_monitoring_detect_due_reviews($managerUid, $projE['proj']);
        p8_assert(count($r['due']) === 0, 'F: due detection idempotent (no duplicate)');
        p8_assert((int) $db->query('SELECT COUNT(*) FROM security_reassessment_requests WHERE monitoring_id = ' . (int) $monE . ' AND type = "periodic_review"')->fetchColumn() === 1, 'F: no duplicate periodic request');

        // ------------------------------------------------------------------
        // G. Trigger creation (new critical finding)
        // ------------------------------------------------------------------
        $projG = $mkProject('low', 'G');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projG['proj']);
        $monG = (int) $m['id'];
        $createdMonitoring[] = $monG;
        p8_actor($adminUid);
        $fG = finding_create($adminUid, $projG['proj'], ['title' => 'P8 critical ' . $suffix, 'severity' => 'critical']);
        $createdFindings[] = (int) $fG['id'];
        p8_actor($managerUid);
        $r = security_monitoring_detect_changes($managerUid, $monG);
        p8_assert(count($r['detected']) >= 1, 'G: material change detected');
        $types = array_column($r['detected'], 'trigger_type');
        p8_assert(in_array('new_critical_finding', $types, true), 'G: new_critical_finding trigger logged');
        p8_assert(security_monitoring_get($monG)['status'] === 'reassessment_required', 'G: monitoring status reassessment_required');
        $reqG = (int) $db->query('SELECT id FROM security_reassessment_requests WHERE monitoring_id = ' . (int) $monG . ' AND status = "required" ORDER BY id DESC LIMIT 1')->fetchColumn();
        $createdRequests[] = $reqG;
        p8_assert($reqG > 0, 'G: reassessment request created from trigger');

        // ------------------------------------------------------------------
        // H. Trigger idempotency (duplicate suppression)
        // ------------------------------------------------------------------
        $r = security_monitoring_detect_changes($managerUid, $monG);
        p8_assert(count($r['detected']) === 0, 'H: no duplicate triggers on re-detection');
        p8_assert((int) $db->query('SELECT COUNT(*) FROM security_reassessment_triggers WHERE monitoring_id = ' . (int) $monG)->fetchColumn() >= 1, 'H: triggers persisted');

        // ------------------------------------------------------------------
        // I. Reassessment lifecycle
        // ------------------------------------------------------------------
        $projI = $mkProject('low', 'I');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projI['proj']);
        $monI = (int) $m['id'];
        $createdMonitoring[] = $monI;
        $created = security_reassessment_create($managerUid, $monI, 'periodic_review', 'periodic_review', 'periodic', (int) $projI['proj'], 'periodic:I', 'periodic review');
        $reqI = (int) $created['id'];
        $createdRequests[] = $reqI;
        p8_assert($reqI > 0, 'I: request created (required)');
        p8_assert(security_reassessment_get($reqI)['status'] === 'required', 'I: status required');
        p8_actor($assigneeUid);
        $r = security_reassessment_assign($assigneeUid, $reqI, $assigneeUid);
        p8_assert(($r['success'] ?? false), 'I: assign ok');
        p8_assert(security_reassessment_get($reqI)['status'] === 'assigned', 'I: status assigned');
        $r = security_reassessment_start($assigneeUid, $reqI);
        p8_assert(($r['success'] ?? false), 'I: start ok');
        p8_assert(security_reassessment_get($reqI)['status'] === 'in_progress', 'I: status in_progress');
        p8_assert(security_monitoring_get($monI)['status'] === 'under_review', 'I: monitoring under_review while reassessment active');
        $r = security_reassessment_capture_evidence($assigneeUid, $reqI);
        p8_assert(($r['error'] ?? null) === null, 'I: evidence captured');
        $r = security_reassessment_submit($assigneeUid, $reqI);
        p8_assert(($r['success'] ?? false), 'I: submit ok');
        p8_assert(security_reassessment_get($reqI)['status'] === 'submitted', 'I: status submitted');
        p8_actor($reviewerUid);
        $r = security_reassessment_review($reviewerUid, $reqI, 'start');
        p8_assert(($r['success'] ?? false), 'I: review ok');
        p8_assert(security_reassessment_get($reqI)['status'] === 'under_review', 'I: status under_review');
        $r = security_reassessment_complete($reviewerUid, $reqI, 'all clear');
        p8_assert(($r['success'] ?? false), 'I: complete ok');
        p8_assert(security_reassessment_get($reqI)['status'] === 'completed', 'I: status completed');
        p8_assert(security_monitoring_get($monI)['status'] === 'active', 'I: monitoring resumed active');

        // ------------------------------------------------------------------
        // J. Reassessment SoD
        // ------------------------------------------------------------------
        $projJ = $mkProject('low', 'J');
        $db->exec('UPDATE projects SET project_owner = ' . (int) $assigneeUid . ' WHERE value = ' . (int) $projJ['proj']);
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projJ['proj']);
        $monJ = (int) $m['id'];
        $createdMonitoring[] = $monJ;
        $created = security_reassessment_create($managerUid, $monJ, 'periodic_review', 'periodic_review', 'periodic', (int) $projJ['proj'], 'periodic:J', 'periodic');
        $reqJ = (int) $created['id'];
        $createdRequests[] = $reqJ;
        // Assignee == project owner -> rejected.
        $r = security_reassessment_assign($managerUid, $reqJ, $assigneeUid);
        p8_assert(($r['error'] ?? null) !== null, 'J: project owner cannot be assignee (SoD)');
        p8_assert(security_reassessment_get($reqJ)['status'] === 'required', 'J: state unchanged after SoD rejection');
        // Assign a different assignee, then reviewer == assignee -> rejected.
        $r = security_reassessment_assign($managerUid, $reqJ, $reviewerUid);
        p8_assert(($r['success'] ?? false), 'J: valid assign ok');
        p8_actor($reviewerUid);
        security_reassessment_start($reviewerUid, $reqJ);
        security_reassessment_capture_evidence($reviewerUid, $reqJ);
        security_reassessment_submit($reviewerUid, $reqJ);
        $r = security_reassessment_review($reviewerUid, $reqJ, 'start');
        p8_assert(($r['error'] ?? null) !== null, 'J: assignee cannot review own reassessment (SoD)');
        p8_actor($managerUid);
        $r = security_reassessment_review($managerUid, $reqJ, 'start');
        p8_assert(($r['success'] ?? false), 'J: independent reviewer can review');

        // ------------------------------------------------------------------
        // K. Classification trigger
        // ------------------------------------------------------------------
        $projK = $mkProject('low', 'K');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projK['proj']);
        $monK = (int) $m['id'];
        $createdMonitoring[] = $monK;
        p8_actor($adminUid);
        project_set_classification_override($adminUid, $projK['proj'], 'high', 'material change test');
        p8_actor($managerUid);
        $r = security_monitoring_detect_changes($managerUid, $monK);
        $types = array_column($r['detected'], 'trigger_type');
        p8_assert(in_array('classification_change', $types, true), 'K: classification_change trigger');

        // ------------------------------------------------------------------
        // L. Profile trigger
        // ------------------------------------------------------------------
        $projL = $mkProject('low', 'L');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projL['proj']);
        $monL = (int) $m['id'];
        $createdMonitoring[] = $monL;
        p8_actor($adminUid);
        project_set_profiles($projL['proj'], ['WEB-INTERNET']);
        p8_actor($managerUid);
        $r = security_monitoring_detect_changes($managerUid, $monL);
        $types = array_column($r['detected'], 'trigger_type');
        p8_assert(in_array('profile_change', $types, true), 'L: profile_change trigger');

        // ------------------------------------------------------------------
        // M. Risk trigger
        // ------------------------------------------------------------------
        $projM = $mkProject('low', 'M');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projM['proj']);
        $monM = (int) $m['id'];
        $createdMonitoring[] = $monM;
        p8_actor($adminUid);
        $newRisk = $mkRisk($projM['proj'], 1, 'P8 new risk ' . $suffix);
        $createdRisks[] = $newRisk;
        submit_risk_scoring($newRisk, '5', '2', '2');
        p8_actor($managerUid);
        $r = security_monitoring_detect_changes($managerUid, $monM);
        $types = array_column($r['detected'], 'trigger_type');
        p8_assert(in_array('risk_change', $types, true), 'M: risk_change trigger');

        // ------------------------------------------------------------------
        // N. Finding trigger (covered in G) — reopening a critical finding
        // ------------------------------------------------------------------
        $projN = $mkProject('low', 'N');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projN['proj']);
        $monN = (int) $m['id'];
        $createdMonitoring[] = $monN;
        p8_actor($adminUid);
        $fN = finding_create($adminUid, $projN['proj'], ['title' => 'P8 reopen ' . $suffix, 'severity' => 'critical']);
        $fNid = (int) $fN['id'];
        $createdFindings[] = $fNid;
        p8_actor($managerUid);
        security_monitoring_detect_changes($managerUid, $monN);
        $db->exec("UPDATE project_findings SET status = 'closed', closed_at = NOW(), closed_by = " . (int) $reviewerUid . " WHERE id = " . (int) $fNid);
        security_monitoring_detect_changes($managerUid, $monN);
        $db->exec("UPDATE project_findings SET status = 'reopened', closed_at = NULL, closed_by = NULL WHERE id = " . (int) $fNid);
        $r = security_monitoring_detect_changes($managerUid, $monN);
        $types = array_column($r['detected'], 'trigger_type');
        p8_assert(in_array('new_critical_finding', $types, true), 'N: reopened critical finding triggers reassessment');

        // ------------------------------------------------------------------
        // O. Compliance trigger (finalized FAIL)
        // ------------------------------------------------------------------
        $projO = $mkProject('high', 'O');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projO['proj']);
        $monO = (int) $m['id'];
        $createdMonitoring[] = $monO;
        $asg = compliance_assignment_create($managerUid, ['project_id' => $projO['proj'], 'assessment_id' => $projO['assess'], 'test_id' => $testId, 'assignee_id' => $assigneeUid, 'reviewer_id' => $reviewerUid]);
        $asgO = (int) $asg['id'];
        $createdAssignments[] = $asgO;
        p8_actor($assigneeUid);
        compliance_assignment_start($assigneeUid, $asgO);
        $auditO = (int) $db->query('SELECT id FROM framework_control_test_audits WHERE assignment_id = ' . (int) $asgO . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        $createdAudits[] = $auditO;
        compliance_assignment_submit($assigneeUid, $asgO, ['test_result' => 'Fail', 'summary' => 'control failed', 'test_date' => date('Y-m-d')]);
        p8_actor($reviewerUid);
        compliance_assignment_review($reviewerUid, $asgO, 'start');
        compliance_assignment_finalize($reviewerUid, $asgO);
        p8_actor($managerUid);
        $r = security_monitoring_detect_changes($managerUid, $monO);
        $types = array_column($r['detected'], 'trigger_type');
        p8_assert(in_array('compliance_failure', $types, true), 'O: finalized FAIL compliance trigger');
        // Track any finding created by the FAIL finalization (Phase 5).
        $fOfind = $db->query("SELECT id FROM project_findings WHERE project_id = " . (int) $projO['proj'] . " AND source_type = 'compliance' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN, 0);
        foreach ($fOfind as $fid) {
            $createdFindings[] = (int) $fid;
        }

        // ------------------------------------------------------------------
        // P. Reconciliation trigger (non-terminal)
        // ------------------------------------------------------------------
        $projP = $mkProject('low', 'P');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projP['proj']);
        $monP = (int) $m['id'];
        $createdMonitoring[] = $monP;
        p8_actor($reviewerUid);
        $fP = finding_create($reviewerUid, $projP['proj'], ['title' => 'P8 recon ' . $suffix, 'severity' => 'medium']);
        $fPid = (int) $fP['id'];
        $createdFindings[] = $fPid;
        $rec = reconciliation_create($reviewerUid, $fPid, $projP['risk']);
        $createdReconciliations[] = (int) $rec['id'];
        p8_actor($managerUid);
        $r = security_monitoring_detect_changes($managerUid, $monP);
        $types = array_column($r['detected'], 'trigger_type');
        p8_assert(in_array('reconciliation_change', $types, true), 'P: non-terminal reconciliation trigger');

        // ------------------------------------------------------------------
        // Q. Exception expiry trigger
        // ------------------------------------------------------------------
        $projQ = $mkProject('low', 'Q');
        $db->exec(
            "INSERT INTO document_exceptions (name, framework_id, additional_stakeholders, creation_date, review_frequency, next_review_date, approval_date, approver, approved, description, justification, file_id, associated_risks, status, owner)
             VALUES ('P8 exc " . $suffix . "', 1, '', CURDATE(), 30, DATE_ADD(CURDATE(), INTERVAL 30 DAY), CURDATE(), " . (int) $adminUid . ", 1, '', '', 0, '', 1, " . (int) $adminUid . ")"
        );
        $excQ = (int) $db->lastInsertId();
        $createdExceptions[] = $excQ;
        p8_actor($adminUid);
        $fQ = finding_create($adminUid, $projQ['proj'], ['title' => 'P8 exc finding ' . $suffix, 'severity' => 'critical']);
        $fQid = (int) $fQ['id'];
        $createdFindings[] = $fQid;
        finding_update($adminUid, $fQid, ['exception_id' => $excQ]);
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projQ['proj']);
        $monQ = (int) $m['id'];
        $createdMonitoring[] = $monQ;
        // Expire the exception.
        $db->exec('UPDATE document_exceptions SET next_review_date = DATE_SUB(CURDATE(), INTERVAL 5 DAY) WHERE value = ' . (int) $excQ);
        $r = security_monitoring_detect_changes($managerUid, $monQ);
        $types = array_column($r['detected'], 'trigger_type');
        p8_assert(in_array('exception_expiry', $types, true), 'Q: exception expiry trigger');

        // ------------------------------------------------------------------
        // R. Gate re-entry (canonical reopen; never auto-approve)
        // ------------------------------------------------------------------
        $liveR = $mkLiveProject('low', 'R', $managerUid, $reviewerUid);
        p8_assert((string) project_get($liveR['proj'])['lifecycle_stage'] === 'completed', 'R: project completed (go-live)');
        p8_assert(security_gate_get($liveR['gate_id'])['state'] === 'passed', 'R: gate passed');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $liveR['proj']);
        $monR = (int) $m['id'];
        $createdMonitoring[] = $monR;
        p8_actor($adminUid);
        finding_create($adminUid, $liveR['proj'], ['title' => 'P8 postgo ' . $suffix, 'severity' => 'critical']);
        p8_actor($managerUid);
        $r = security_monitoring_detect_changes($managerUid, $monR);
        p8_assert(count($r['detected']) >= 1, 'R: material change detected post go-live');
        $reqR = (int) $db->query('SELECT id FROM security_reassessment_requests WHERE monitoring_id = ' . (int) $monR . ' AND status = "required" ORDER BY id DESC LIMIT 1')->fetchColumn();
        $createdRequests[] = $reqR;
        p8_assert($reqR > 0, 'R: reassessment request created');
        // The triggered reassessment must require gate re-entry.
        $gateReq = (int) $db->query('SELECT COUNT(*) FROM security_reassessment_triggers WHERE reassessment_request_id = ' . (int) $reqR . ' AND requires_gate = 1')->fetchColumn();
        p8_assert($gateReq >= 1, 'R: trigger requires gate re-entry');
        p8_assert($driveReassessment($reqR, $assigneeUid, $reviewerUid), 'R: reassessment completed');
        $gateR = security_gate_get($liveR['gate_id']);
        p8_assert($gateR['state'] === 'not_ready', 'R: canonical gate reopened (not auto-approved)');
        p8_assert((string) security_monitoring_get($monR)['status'] === 'reassessment_required', 'R: monitoring awaits gate re-evaluation');
        p8_assert(project_get($liveR['proj'])['lifecycle_stage'] === 'completed', 'R: lifecycle unchanged by monitoring');

        // ------------------------------------------------------------------
        // S. Stale detection (posture fingerprint drift)
        // ------------------------------------------------------------------
        $projS = $mkProject('low', 'S');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projS['proj']);
        $monS = (int) $m['id'];
        $createdMonitoring[] = $monS;
        $fp1 = security_monitoring_posture_fingerprint($projS['proj']);
        p8_actor($adminUid);
        finding_create($adminUid, $projS['proj'], ['title' => 'P8 stale ' . $suffix, 'severity' => 'critical']);
        $fp2 = security_monitoring_posture_fingerprint($projS['proj']);
        p8_assert($fp1 !== $fp2, 'S: material change changes posture fingerprint');
        p8_actor($managerUid);
        $r = security_monitoring_detect_changes($managerUid, $monS);
        p8_assert(count($r['detected']) >= 1, 'S: drift detected as trigger');

        // ------------------------------------------------------------------
        // T. Concurrency (guarded transitions; single valid outcome)
        // ------------------------------------------------------------------
        $projT = $mkProject('low', 'T');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projT['proj']);
        $monT = (int) $m['id'];
        $createdMonitoring[] = $monT;
        $created = security_reassessment_create($managerUid, $monT, 'periodic_review', 'periodic_review', 'periodic', (int) $projT['proj'], 'periodic:T', 'periodic');
        $reqT = (int) $created['id'];
        $createdRequests[] = $reqT;
        p8_actor($assigneeUid);
        security_reassessment_assign($assigneeUid, $reqT, $assigneeUid);
        security_reassessment_start($assigneeUid, $reqT);
        security_reassessment_capture_evidence($assigneeUid, $reqT);
        security_reassessment_submit($assigneeUid, $reqT);
        p8_actor($reviewerUid);
        security_reassessment_review($reviewerUid, $reqT, 'start');
        security_reassessment_complete($reviewerUid, $reqT, 'done');
        $r = security_reassessment_complete($reviewerUid, $reqT, 'double complete');
        p8_assert(($r['error'] ?? null) !== null, 'T: re-complete rejected (state guard)');
        p8_assert(security_reassessment_get($reqT)['status'] === 'completed', 'T: single terminal outcome');

        // ------------------------------------------------------------------
        // U. Transaction rollback / validation before mutation
        // ------------------------------------------------------------------
        $projU = $mkProject('low', 'U');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projU['proj']);
        $monU = (int) $m['id'];
        $createdMonitoring[] = $monU;
        $created = security_reassessment_create($managerUid, $monU, 'periodic_review', 'periodic_review', 'periodic', (int) $projU['proj'], 'periodic:U', 'periodic');
        $reqU = (int) $created['id'];
        $createdRequests[] = $reqU;
        // Submit without evidence -> rejected, nothing changes.
        p8_actor($assigneeUid);
        security_reassessment_assign($assigneeUid, $reqU, $assigneeUid);
        security_reassessment_start($assigneeUid, $reqU);
        $r = security_reassessment_submit($assigneeUid, $reqU);
        p8_assert(($r['error'] ?? null) !== null, 'U: submit without evidence rejected (no silent completion)');
        p8_assert(security_reassessment_get($reqU)['status'] === 'in_progress', 'U: state unchanged after rejected submit');
        // Complete without review -> rejected.
        p8_actor($reviewerUid);
        $r = security_reassessment_complete($reviewerUid, $reqU, 'skip');
        p8_assert(($r['error'] ?? null) !== null, 'U: complete without review rejected');

        // ------------------------------------------------------------------
        // V. Project lifecycle boundary
        // ------------------------------------------------------------------
        $projV = $mkProject('low', 'V');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projV['proj']);
        $monV = (int) $m['id'];
        $createdMonitoring[] = $monV;
        $lifecycleBefore = (string) project_get($projV['proj'])['lifecycle_stage'];
        p8_actor($adminUid);
        finding_create($adminUid, $projV['proj'], ['title' => 'P8 lc ' . $suffix, 'severity' => 'critical']);
        p8_actor($managerUid);
        security_monitoring_detect_changes($managerUid, $monV);
        p8_assert((string) project_get($projV['proj'])['lifecycle_stage'] === $lifecycleBefore, 'V: monitoring never changes project lifecycle');

        // ------------------------------------------------------------------
        // W/X/Y/Z. Domain boundaries (no mutation by Phase 8)
        // ------------------------------------------------------------------
        $liveW = $mkLiveProject('low', 'W', $managerUid, $reviewerUid);
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $liveW['proj']);
        $monW = (int) $m['id'];
        $createdMonitoring[] = $monW;
        // Test fixture: a material change for detection (created by the TEST, not Phase 8).
        p8_actor($adminUid);
        finding_create($adminUid, $liveW['proj'], ['title' => 'P8 boundary ' . $suffix, 'severity' => 'critical']);

        // Baseline AFTER all fixtures are in place, BEFORE the Phase 8 operation.
        $riskScoringCount = (int) $db->query('SELECT COUNT(*) FROM risk_scoring')->fetchColumn();
        $rceCount = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
        $rceHash = (string) $db->query('SELECT SHA1(GROUP_CONCAT(CONCAT(risk_id,":",control_id,":",status,":",COALESCE(ce_operating_percent,"x"))) ) FROM risk_control_effectiveness')->fetchColumn();
        $resultsCount = (int) $db->query('SELECT COUNT(*) FROM framework_control_test_results')->fetchColumn();
        $findingsHash = (string) $db->query('SELECT SHA1(GROUP_CONCAT(CONCAT(id,":",severity,":",status)) ) FROM project_findings')->fetchColumn();
        $reconCount = (int) $db->query('SELECT COUNT(*) FROM finding_risk_reconciliations')->fetchColumn();
        $reviewCyclesCount = (int) $db->query('SELECT COUNT(*) FROM risk_review_cycles')->fetchColumn();

        p8_actor($managerUid);
        security_monitoring_detect_changes($managerUid, $monW);

        p8_assert((int) $db->query('SELECT COUNT(*) FROM risk_scoring')->fetchColumn() === $riskScoringCount, 'W: risk_scoring untouched by Phase 8');
        p8_assert((int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn() === $rceCount, 'X: risk_control_effectiveness untouched by Phase 8');
        p8_assert((string) $db->query('SELECT SHA1(GROUP_CONCAT(CONCAT(risk_id,":",control_id,":",status,":",COALESCE(ce_operating_percent,"x"))) ) FROM risk_control_effectiveness')->fetchColumn() === $rceHash, 'X: CE content unchanged');
        p8_assert((int) $db->query('SELECT COUNT(*) FROM framework_control_test_results')->fetchColumn() === $resultsCount, 'Y: framework_control_test_results untouched');
        p8_assert((string) $db->query('SELECT SHA1(GROUP_CONCAT(CONCAT(id,":",severity,":",status)) ) FROM project_findings')->fetchColumn() === $findingsHash, 'Z: project_findings untouched by Phase 8');
        p8_assert((int) $db->query('SELECT COUNT(*) FROM finding_risk_reconciliations')->fetchColumn() === $reconCount, 'Z: finding_risk_reconciliations untouched by Phase 8');
        p8_assert((int) $db->query('SELECT COUNT(*) FROM risk_review_cycles')->fetchColumn() === $reviewCyclesCount, 'AA: review cycles untouched by Phase 8');

        // ------------------------------------------------------------------
        // AB. Incident integration (extension point; no incident module exists)
        // ------------------------------------------------------------------
        $projAB = $mkProject('low', 'AB');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projAB['proj']);
        $monAB = (int) $m['id'];
        $createdMonitoring[] = $monAB;
        $r = security_monitoring_detect_incident($managerUid, $monAB, 'security incident reported', 'INC-2026-001');
        p8_assert(($r['trigger_id'] ?? 0) > 0, 'AB: security_incident trigger logged');
        $reqAB = (int) $db->query('SELECT id FROM security_reassessment_requests WHERE monitoring_id = ' . (int) $monAB . ' AND status = "required" ORDER BY id DESC LIMIT 1')->fetchColumn();
        $createdRequests[] = $reqAB;
        p8_assert($reqAB > 0, 'AB: incident triggers reassessment');

        // ------------------------------------------------------------------
        // AC. Multiple triggers / AD. duplicate suppression (same project)
        // ------------------------------------------------------------------
        $projAC = $mkProject('low', 'AC');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projAC['proj']);
        $monAC = (int) $m['id'];
        $createdMonitoring[] = $monAC;
        p8_actor($adminUid);
        finding_create($adminUid, $projAC['proj'], ['title' => 'P8 multi ' . $suffix, 'severity' => 'critical']);
        project_set_classification_override($adminUid, $projAC['proj'], 'high', 'material change test');
        p8_actor($managerUid);
        $r = security_monitoring_detect_changes($managerUid, $monAC);
        $types = array_column($r['detected'], 'trigger_type');
        p8_assert(count(array_unique($types)) >= 2, 'AC: multiple material changes detected');
        p8_assert(in_array('new_critical_finding', $types, true) && in_array('classification_change', $types, true), 'AC: both triggers logged');
        $triggerCount = (int) $db->query('SELECT COUNT(*) FROM security_reassessment_triggers WHERE monitoring_id = ' . (int) $monAC)->fetchColumn();
        $r = security_monitoring_detect_changes($managerUid, $monAC);
        p8_assert(count($r['detected']) === 0, 'AD: no duplicates on re-detection');
        p8_assert((int) $db->query('SELECT COUNT(*) FROM security_reassessment_triggers WHERE monitoring_id = ' . (int) $monAC)->fetchColumn() === $triggerCount, 'AD: trigger count stable (idempotent)');

        // ------------------------------------------------------------------
        // AE. Historical reassessment preservation
        // ------------------------------------------------------------------
        $projAE = $mkProject('low', 'AE');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projAE['proj']);
        $monAE = (int) $m['id'];
        $createdMonitoring[] = $monAE;
        $c1 = security_reassessment_create($managerUid, $monAE, 'periodic_review', 'periodic_review', 'periodic', (int) $projAE['proj'], 'periodic:AE1', 'first');
        $reqAE1 = (int) $c1['id'];
        $createdRequests[] = $reqAE1;
        p8_assert($driveReassessment($reqAE1, $assigneeUid, $reviewerUid), 'AE: first reassessment completed');
        p8_assert(security_reassessment_get($reqAE1)['status'] === 'completed', 'AE: history preserved (completed)');
        $c2 = security_reassessment_create($managerUid, $monAE, 'periodic_review', 'periodic_review', 'periodic', (int) $projAE['proj'], 'periodic:AE2', 'second');
        $reqAE2 = (int) $c2['id'];
        $createdRequests[] = $reqAE2;
        p8_assert($reqAE2 > 0 && $reqAE2 !== $reqAE1, 'AE: second reassessment allowed after completion');
        p8_assert((int) $db->query('SELECT COUNT(*) FROM security_reassessment_requests WHERE monitoring_id = ' . (int) $monAE)->fetchColumn() === 2, 'AE: both reassessments preserved');

        // ------------------------------------------------------------------
        // AF/AG. Closed / completed project behavior
        // ------------------------------------------------------------------
        $projAF = $mkProject('low', 'AF');
        $db->exec("UPDATE projects SET lifecycle_stage = 'closed' WHERE value = " . (int) $projAF['proj']);
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projAF['proj']);
        $monAF = (int) $m['id'];
        $createdMonitoring[] = $monAF;
        p8_assert((string) project_get($projAF['proj'])['lifecycle_stage'] === 'closed', 'AF: monitoring does not reopen closed project');
        $r = security_monitoring_detect_changes($managerUid, $monAF);
        p8_assert(($r['error'] ?? null) === null, 'AG: monitoring detect works on a completed project');

        // ------------------------------------------------------------------
        // AH. Conditional Gate behavior (re-entry reopens conditional gate too)
        // ------------------------------------------------------------------
        $projAH = $mkProject('low', 'AH');
        p8_actor($managerUid);
        $gate = security_gate_create($managerUid, $projAH['proj']);
        $gateAH = (int) $gate['id'];
        $createdGates[] = $gateAH;
        security_gate_evaluate($managerUid, $gateAH);
        security_gate_request_review($managerUid, $gateAH);
        p8_actor($reviewerUid);
        security_gate_start_review($reviewerUid, $gateAH);
        security_gate_conditional($reviewerUid, $gateAH, 'conditional go-live', [['title' => 'Remediate before next review', 'due_date' => date('Y-m-d', strtotime('+30 days'))]]);
        p8_assert(security_gate_get($gateAH)['state'] === 'passed_with_conditions', 'AH: conditional gate passed');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projAH['proj']);
        $monAH = (int) $m['id'];
        $createdMonitoring[] = $monAH;
        p8_actor($adminUid);
        finding_create($adminUid, $projAH['proj'], ['title' => 'P8 cond ' . $suffix, 'severity' => 'critical']);
        p8_actor($managerUid);
        $r = security_monitoring_detect_changes($managerUid, $monAH);
        p8_assert(count($r['detected']) >= 1, 'AH: change detected after conditional pass');
        $r = security_monitoring_request_gate_reevaluation($managerUid, $monAH, 're-evaluate after conditional-pass material change');
        p8_assert(($r['success'] ?? false) && ($r['gate_reopened'] ?? false), 'AH: conditional gate reopened for re-evaluation');
        p8_assert(security_gate_get($gateAH)['state'] === 'not_ready', 'AH: gate re-entered the canonical workflow (not approved)');

        // ------------------------------------------------------------------
        // AI. Override behavior (gate override + monitoring gate_stale)
        // ------------------------------------------------------------------
        $projAI = $mkProject('low', 'AI');
        p8_actor($managerUid);
        $gate = security_gate_create($managerUid, $projAI['proj']);
        $gateAI = (int) $gate['id'];
        $createdGates[] = $gateAI;
        security_gate_override($managerUid, $gateAI, 'management override');
        p8_assert(security_gate_get($gateAI)['state'] === 'passed' && security_gate_get($gateAI)['decision'] === 'override', 'AI: gate override recorded');
        p8_actor($managerUid);
        $m = security_monitoring_create($managerUid, $projAI['proj']);
        $monAI = (int) $m['id'];
        $createdMonitoring[] = $monAI;
        p8_actor($adminUid);
        finding_create($adminUid, $projAI['proj'], ['title' => 'P8 ovr ' . $suffix, 'severity' => 'critical']);
        p8_actor($managerUid);
        $r = security_monitoring_detect_changes($managerUid, $monAI);
        $types = array_column($r['detected'], 'trigger_type');
        p8_assert(in_array('gate_stale', $types, true) || in_array('new_critical_finding', $types, true), 'AI: material change on overridden project detected');

        // ------------------------------------------------------------------
        // AJ. Performance (bounded; no N+1 full load)
        // ------------------------------------------------------------------
        $t0 = microtime(true);
        security_monitoring_detect_due_reviews($managerUid);
        $elapsed = microtime(true) - $t0;
        p8_assert($elapsed < 5.0, 'AJ: due-review detection within budget (' . round($elapsed, 3) . 's)');
        $t0 = microtime(true);
        $view = security_monitoring_view(security_monitoring_get($monI));
        $elapsed = microtime(true) - $t0;
        p8_assert(!empty($view['posture']), 'AJ: monitoring view renders');
        p8_assert($elapsed < 5.0, 'AJ: monitoring view within budget (' . round($elapsed, 3) . 's)');

        // ------------------------------------------------------------------
        // U. Regression (Phase 1-7 services intact)
        // ------------------------------------------------------------------
        p8_assert(function_exists('security_gate_approve') && function_exists('finding_create') && function_exists('reconciliation_create') && function_exists('compliance_assignment_create'), 'U: Phase 1-7 services intact');
        p8_assert((int) $db->query('SELECT COUNT(*) FROM security_monitoring_policies WHERE code = "DEFAULT"')->fetchColumn() === 1, 'U: default monitoring policy present');

        return 0;
    } finally {
        // Exact-ID cleanup only. security_monitoring rows cascade to snapshots,
        // reassessment requests, and triggers (FK CASCADE).
        foreach ($createdMonitoring as $mid) {
            $db->exec('DELETE FROM security_monitoring WHERE id = ' . (int) $mid);
        }
        foreach ($createdExceptions as $eid) {
            $db->exec('DELETE FROM document_exceptions WHERE value = ' . (int) $eid);
        }
        foreach ($createdReconciliations as $rid) {
            $db->exec('DELETE FROM finding_risk_reconciliations WHERE id = ' . (int) $rid);
        }
        foreach ($createdAssignments as $aid) {
            $db->exec('DELETE FROM compliance_assignments WHERE id = ' . (int) $aid);
        }
        foreach ($createdAudits as $aid) {
            $db->exec('DELETE FROM framework_control_test_results WHERE test_audit_id = ' . (int) $aid);
            $db->exec('DELETE FROM framework_control_test_comments WHERE test_audit_id = ' . (int) $aid);
            $db->exec('DELETE FROM framework_control_test_audits WHERE id = ' . (int) $aid);
        }
        foreach ($createdFindings as $fid) {
            $db->exec('DELETE FROM project_finding_retests WHERE finding_id = ' . (int) $fid);
            $db->exec('DELETE FROM project_finding_remediations WHERE finding_id = ' . (int) $fid);
            $db->exec('DELETE FROM project_findings WHERE id = ' . (int) $fid);
        }
        foreach ($createdGates as $gid) {
            $db->exec('DELETE FROM security_gate_conditions WHERE gate_id = ' . (int) $gid);
            $db->exec('DELETE FROM security_gate_evaluations WHERE gate_id = ' . (int) $gid);
            $db->exec('DELETE FROM security_gates WHERE id = ' . (int) $gid);
        }
        foreach ($createdRisks as $riskId) {
            $db->exec('DELETE FROM risk_control_effectiveness WHERE risk_id = ' . (int) $riskId);
            $db->exec('DELETE FROM risk_scoring WHERE id = ' . (int) $riskId);
            $db->exec('DELETE FROM risks WHERE id = ' . (int) $riskId);
        }
        foreach ($createdAssessments as $aid) {
            $db->exec('DELETE FROM project_assessment_to_risks WHERE assessment_id = ' . (int) $aid);
            $db->exec('DELETE FROM project_security_assessments WHERE id = ' . (int) $aid);
        }
        foreach ($createdProjects as $pid) {
            $db->exec('DELETE FROM project_security_profile_links WHERE project_id = ' . (int) $pid);
            $db->exec('DELETE FROM projects WHERE value = ' . (int) $pid);
        }
        foreach ($tempUsers as $uid) {
            $db->exec('DELETE FROM role_scopes WHERE user_id = ' . (int) $uid);
            $db->exec('DELETE FROM `user` WHERE value = ' . (int) $uid);
        }
    }
}

$db = db_open();
try {
    $code = p8_run($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nPHASE 8 (SECURITY MONITORING & REASSESSMENT) TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nPHASE 8 TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}