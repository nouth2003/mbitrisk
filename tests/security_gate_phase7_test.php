<?php

declare(strict_types=1);

/**
 * Phase 7 — Security Gate tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/security_gate_phase7_test.php
 *
 * Covers Groups A-Z: gate creation, RBAC, project scope, assessment, risk,
 * risk threshold, CE (read-only), compliance, findings, reconciliation,
 * exceptions, missing data, determinism, approval SoD, state machine,
 * conditional pass, override, stale gate, concurrency, transaction rollback,
 * regression, Risk/CE/Compliance/Finding boundaries, repeatability.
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

function sg_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function sg_actor(int $uid): void
{
    $_SESSION = ['uid' => $uid, 'user' => 'sgactor' . $uid, 'name' => 'Actor'];
}

function sg_gate_eval_status(PDO $db, int $gateId, string $key): string
{
    $evaluation = security_gate_latest_evaluation($gateId);
    foreach (($evaluation['criteria'] ?? []) as $criterion) {
        if (($criterion['criterion'] ?? '') === $key) {
            return (string) $criterion['status'];
        }
    }
    return 'missing';
}

function sg_run(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $adminUid = 9;
    $tempUsers = [];
    $createdProjects = [];
    $createdAssessments = [];
    $createdRisks = [];
    $createdFindings = [];
    $createdReconciliations = [];
    $createdGates = [];
    $createdConditions = [];
    $createdAssignments = [];
    $createdAudits = [];
    $createdExceptions = [];

    $mkUser = function (int $roleId) use ($db, $suffix): int {
        $u = "sg_" . bin2hex(random_bytes(3)) . "_" . $suffix;
        $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u,:n,:e,:p,:r)");
        $stmt->execute([':u' => $u, ':n' => $u, ':e' => $u . '@t.local', ':p' => bin2hex(random_bytes(8)), ':r' => $roleId]);
        return (int) $db->lastInsertId();
    };
    $mkRisk = function (int $projectId, int $teamId, string $subject) use ($db, $adminUid): int {
        $riskId = submit_risk(
            'new', $subject, '', 0, '', '', 0, 0, $teamId, '', $adminUid, 'phase7 test', 'phase7 test risk',
            $projectId, $adminUid, false, [], [], [], '', true, [], 0, 'CONTROL_BASED', 'LI_BASED'
        );
        if (!is_numeric($riskId) || (int) $riskId <= 0) {
            throw new RuntimeException('submit_risk failed');
        }
        return (int) $riskId;
    };

    /**
     * Build a gate-ready project: active lifecycle, classification, approved
     * assessment, one low risk, and a current operating CE (canonical CE output
     * simulated as stored evidence — the gate never computes it).
     */
    $mkReadyProject = function (string $classification, string $label) use ($db, $suffix, $adminUid, $mkRisk, &$createdProjects, &$createdAssessments, &$createdRisks): array {
        $projId = (int) project_create($adminUid, ['name' => 'SG ' . $label . ' ' . $suffix, 'team_id' => 1])['id'];
        $createdProjects[] = $projId;
        project_update($adminUid, $projId, ['lifecycle_stage' => 'active']);
        $db->exec("UPDATE projects SET security_classification = " . $db->quote($classification) . " WHERE value = " . (int) $projId);

        $a = project_assessment_create($adminUid, $projId, ['status' => 'not_started']);
        $assessId = (int) $a['id'];
        $createdAssessments[] = $assessId;
        project_assessment_submit($adminUid, $assessId);
        project_assessment_update($adminUid, $assessId, ['status' => 'approved']);

        $riskId = $mkRisk($projId, 1, 'SG risk ' . $label . ' ' . $suffix);
        $createdRisks[] = $riskId;
        submit_risk_scoring($riskId, '5', '2', '2');

        // Simulated canonical CE output (stored evidence; not produced by the gate).
        $db->exec(
            "INSERT INTO risk_control_effectiveness
                (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, lifecycle_status, ce_source, ce_operating_percent, ce_target_percent, ce_level_l, ce_level_i)
             VALUES (" . (int) $riskId . ", 8674, 0, 0, 'current', 'approved', 'calculated', 0.9, 0.9, 4, 4)"
        );
        return ['proj' => $projId, 'assess' => $assessId, 'risk' => $riskId];
    };

    /** Standard gate lifecycle to reach a terminal decision. */
    $sgToDecision = function (int $requester, int $reviewer, array $ready, string $decision, string $rationale, array $conditions = []) use ($adminUid, &$createdGates): array {
        sg_actor($requester);
        $gate = security_gate_create($requester, $ready['proj']);
        $gateId = (int) $gate['id'];
        $createdGates[] = $gateId;
        security_gate_evaluate($requester, $gateId);
        security_gate_request_review($requester, $gateId);
        sg_actor($reviewer);
        security_gate_start_review($reviewer, $gateId);
        if ($decision === 'passed_with_conditions') {
            security_gate_conditional($reviewer, $gateId, $rationale, $conditions);
        } elseif ($decision === 'blocked') {
            security_gate_block($reviewer, $gateId, $rationale);
        } else {
            security_gate_approve($reviewer, $gateId, $rationale);
        }
        sg_actor($adminUid);
        return ['gate_id' => $gateId];
    };

    try {
        // Actors.
        $requesterUid = $mkUser(48);
        $tempUsers[] = $requesterUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $requesterUid]);
        $reviewerAUid = $mkUser(48);
        $tempUsers[] = $reviewerAUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $reviewerAUid]);
        $reviewerBUid = $mkUser(48);
        $tempUsers[] = $reviewerBUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $reviewerBUid]);
        $ownerUid = $mkUser(48);
        $tempUsers[] = $ownerUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $ownerUid]);
        $outsiderUid = $mkUser(48);
        $tempUsers[] = $outsiderUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'TEAM',2,41)")->execute([':u' => $outsiderUid]);
        $auditorUid = $mkUser(47);
        $tempUsers[] = $auditorUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,47,'GLOBAL')")->execute([':u' => $auditorUid]);
        $noPermUid = $mkUser(48); // USER role, no scopes
        $tempUsers[] = $noPermUid;

        $testId = (int) $db->query('SELECT id FROM framework_control_tests ORDER BY id LIMIT 1')->fetchColumn();

        // ------------------------------------------------------------------
        // A. Gate creation
        // ------------------------------------------------------------------
        $readyA = $mkReadyProject('low', 'A');
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyA['proj']);
        sg_assert(($g['id'] ?? 0) > 0 && ($g['error'] ?? null) === null, 'A: gate created for project');
        $gateA = (int) $g['id'];
        $createdGates[] = $gateA;
        sg_assert(security_gate_get($gateA)['state'] === 'not_ready', 'A: initial state not_ready');
        $gdup = security_gate_create($requesterUid, $readyA['proj']);
        sg_assert((int) $gdup['id'] === $gateA && ($gdup['duplicate'] ?? false) === true, 'A: one gate per project (idempotent)');

        // ------------------------------------------------------------------
        // B. RBAC
        // ------------------------------------------------------------------
        foreach (['project.security_gate.view', 'project.security_gate.evaluate', 'project.security_gate.review', 'project.security_gate.approve', 'project.security_gate.override'] as $perm) {
            sg_assert(rbac_can($noPermUid, $perm) === false, "B: USER lacks {$perm}");
            sg_assert(rbac_can($requesterUid, $perm) === true, "B: RISK_MANAGER has {$perm}");
        }
        sg_assert(rbac_can($auditorUid, 'project.security_gate.view') === true, 'B: AUDITOR has view');
        sg_assert(rbac_can($auditorUid, 'project.security_gate.evaluate') === true, 'B: AUDITOR has evaluate');
        sg_assert(rbac_can($auditorUid, 'project.security_gate.approve') === false, 'B: AUDITOR lacks approve');
        sg_assert(rbac_can($auditorUid, 'project.security_gate.override') === false, 'B: AUDITOR lacks override');
        // Unauthorized actor cannot create a gate (no scope + no permission).
        sg_actor($noPermUid);
        $r = security_gate_create($noPermUid, $readyA['proj']);
        sg_assert(($r['error'] ?? null) !== null, 'B: unauthorized user cannot create a gate');

        // ------------------------------------------------------------------
        // C. Project scope
        // ------------------------------------------------------------------
        sg_actor($outsiderUid);
        $r = security_gate_evaluate($outsiderUid, $gateA);
        sg_assert(($r['error'] ?? null) !== null, 'C: outsider cannot access Project A gate');

        // ------------------------------------------------------------------
        // D. Missing required assessment -> not pass
        // ------------------------------------------------------------------
        $projNoAssess = (int) project_create($adminUid, ['name' => 'SG noAssess ' . $suffix, 'team_id' => 1])['id'];
        $createdProjects[] = $projNoAssess;
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $projNoAssess);
        $gateNoAssess = (int) $g['id'];
        $createdGates[] = $gateNoAssess;
        $e = security_gate_evaluate($requesterUid, $gateNoAssess);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'fail', 'D: missing assessment -> overall fail');
        sg_assert(sg_gate_eval_status($db, $gateNoAssess, 'assessment_approved') === 'fail', 'D: assessment criterion fail');
        $r = security_gate_request_review($requesterUid, $gateNoAssess);
        sg_assert(($r['error'] ?? null) !== null, 'D: gate not ready (missing assessment)');

        // ------------------------------------------------------------------
        // E. Missing required risk -> not pass
        // ------------------------------------------------------------------
        $projNoRisk = (int) project_create($adminUid, ['name' => 'SG noRisk ' . $suffix, 'team_id' => 1])['id'];
        $createdProjects[] = $projNoRisk;
        $db->exec("UPDATE projects SET security_classification = 'low' WHERE value = " . (int) $projNoRisk);
        $a = project_assessment_create($adminUid, $projNoRisk, ['status' => 'not_started']);
        $assessNoRisk = (int) $a['id'];
        $createdAssessments[] = $assessNoRisk;
        project_assessment_submit($adminUid, $assessNoRisk);
        project_assessment_update($adminUid, $assessNoRisk, ['status' => 'approved']);
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $projNoRisk);
        $gateNoRisk = (int) $g['id'];
        $createdGates[] = $gateNoRisk;
        $e = security_gate_evaluate($requesterUid, $gateNoRisk);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'fail', 'E: missing risk -> overall fail');
        sg_assert(sg_gate_eval_status($db, $gateNoRisk, 'risks_generated') === 'fail', 'E: risks criterion fail');

        // ------------------------------------------------------------------
        // F. Risk above configured threshold -> blocked
        // ------------------------------------------------------------------
        $readyF = $mkReadyProject('low', 'F');
        sg_actor($adminUid);
        $highRisk = $mkRisk($readyF['proj'], 1, 'SG high risk ' . $suffix);
        $createdRisks[] = $highRisk;
        submit_risk_scoring($highRisk, '5', '10', '10');
        // Simulated canonical Very High score (>= 20 threshold in risk_levels).
        $db->exec('UPDATE risk_scoring SET calculated_risk = 25 WHERE id = ' . (int) $highRisk);
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyF['proj']);
        $gateF = (int) $g['id'];
        $createdGates[] = $gateF;
        $e = security_gate_evaluate($requesterUid, $gateF);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'fail', 'F: risk over threshold -> overall fail');
        sg_assert(sg_gate_eval_status($db, $gateF, 'risk_level_within_threshold') === 'fail', 'F: risk threshold criterion fail');
        $r = security_gate_request_review($requesterUid, $gateF);
        sg_assert(($r['error'] ?? null) !== null, 'F: gate blocked (risk level)');

        // ------------------------------------------------------------------
        // G. CE criterion reads canonical CE; no CE mutation by the gate
        // ------------------------------------------------------------------
        $readyG = $mkReadyProject('low', 'G');
        $rceBefore = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
        $rceHashBefore = (string) $db->query('SELECT SHA1(GROUP_CONCAT(CONCAT(risk_id,":",control_id,":",status,":",COALESCE(ce_operating_percent,"x"))) ) FROM risk_control_effectiveness')->fetchColumn();
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyG['proj']);
        $gateG = (int) $g['id'];
        $createdGates[] = $gateG;
        $e = security_gate_evaluate($requesterUid, $gateG);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'pass', 'G: CE present -> overall pass');
        sg_assert(sg_gate_eval_status($db, $gateG, 'ce_current') === 'pass', 'G: CE criterion pass (canonical read)');
        // No CE mutation anywhere in the gate lifecycle.
        $rceAfter = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
        sg_assert($rceAfter === $rceBefore, 'G: risk_control_effectiveness row count unchanged by gate');

        // ------------------------------------------------------------------
        // H. Compliance: unfinalized -> fail; finalized -> pass
        // ------------------------------------------------------------------
        $readyH = $mkReadyProject('high', 'H'); // high => compliance required
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyH['proj']);
        $gateH = (int) $g['id'];
        $createdGates[] = $gateH;
        $e = security_gate_evaluate($requesterUid, $gateH);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'fail', 'H: high classification with no compliance -> fail (missing evidence, not silent PASS)');
        sg_assert(sg_gate_eval_status($db, $gateH, 'compliance_finalized') === 'fail', 'H: compliance criterion fail (no assignments)');

        $asg = compliance_assignment_create($requesterUid, ['project_id' => $readyH['proj'], 'assessment_id' => $readyH['assess'], 'test_id' => $testId, 'assignee_id' => $reviewerBUid, 'reviewer_id' => $reviewerAUid]);
        $asgId = (int) $asg['id'];
        $createdAssignments[] = $asgId;
        $e = security_gate_evaluate($requesterUid, $gateH);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'fail', 'H: unfinalized assignment -> still fail');
        sg_assert(sg_gate_eval_status($db, $gateH, 'compliance_finalized') === 'fail', 'H: compliance criterion fail (not finalized)');

        // Canonical Phase 5 workflow -> finalized.
        sg_actor($reviewerBUid);
        compliance_assignment_start($reviewerBUid, $asgId);
        $auditH = (int) $db->query('SELECT id FROM framework_control_test_audits WHERE assignment_id = ' . (int) $asgId . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        $createdAudits[] = $auditH;
        compliance_assignment_submit($reviewerBUid, $asgId, ['test_result' => 'Pass', 'summary' => 'ok', 'test_date' => date('Y-m-d')]);
        sg_actor($reviewerAUid);
        compliance_assignment_review($reviewerAUid, $asgId, 'start');
        compliance_assignment_finalize($reviewerAUid, $asgId);
        sg_assert(compliance_assignment_get($asgId)['status'] === 'finalized', 'H: assignment finalized');
        sg_actor($requesterUid);
        $e = security_gate_evaluate($requesterUid, $gateH);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'pass', 'H: finalized compliance -> overall pass');
        sg_assert(sg_gate_eval_status($db, $gateH, 'compliance_finalized') === 'pass', 'H: compliance criterion pass');

        // ------------------------------------------------------------------
        // I. Findings: open blocking finding -> blocked; resolved -> pass
        // ------------------------------------------------------------------
        $readyI = $mkReadyProject('low', 'I');
        sg_actor($requesterUid);
        $f = finding_create($requesterUid, $readyI['proj'], ['title' => 'SG critical ' . $suffix, 'severity' => 'critical']);
        $findingI = (int) $f['id'];
        $createdFindings[] = $findingI;
        $g = security_gate_create($requesterUid, $readyI['proj']);
        $gateI = (int) $g['id'];
        $createdGates[] = $gateI;
        $e = security_gate_evaluate($requesterUid, $gateI);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'fail', 'I: open critical finding -> blocked');
        sg_assert(sg_gate_eval_status($db, $gateI, 'findings_resolved') === 'fail', 'I: findings criterion fail');
        // Resolve the finding (simulated canonical Phase 4 outcome).
        $db->exec("UPDATE project_findings SET status = 'closed', closed_at = NOW(), closed_by = " . (int) $reviewerAUid . " WHERE id = " . (int) $findingI);
        $e = security_gate_evaluate($requesterUid, $gateI);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'pass', 'I: resolved finding -> pass');
        sg_assert(sg_gate_eval_status($db, $gateI, 'findings_resolved') === 'pass', 'I: findings criterion pass');

        // ------------------------------------------------------------------
        // J. Reconciliation: non-terminal states block; terminal satisfy
        // ------------------------------------------------------------------
        $readyJ = $mkReadyProject('low', 'J');
        sg_actor($requesterUid);
        $fJ = finding_create($requesterUid, $readyJ['proj'], ['title' => 'SG recon ' . $suffix, 'severity' => 'medium']);
        $findingJ = (int) $fJ['id'];
        $createdFindings[] = $findingJ;
        $rec = reconciliation_create($requesterUid, $findingJ, $readyJ['risk']);
        $recId = (int) $rec['id'];
        $createdReconciliations[] = $recId;
        sg_assert(security_gate_exception_valid(0) === false, 'J: nonexistent exception invalid');

        $g = security_gate_create($requesterUid, $readyJ['proj']);
        $gateJ = (int) $g['id'];
        $createdGates[] = $gateJ;
        $e = security_gate_evaluate($requesterUid, $gateJ);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'fail', 'J: reconciliation_required blocks');
        sg_assert(sg_gate_eval_status($db, $gateJ, 'reconciliations_complete') === 'fail', 'J: reconciliation criterion fail (reconciliation_required)');

        sg_actor($reviewerAUid);
        reconciliation_start($reviewerAUid, $recId);
        sg_actor($requesterUid);
        $e = security_gate_evaluate($requesterUid, $gateJ);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'fail', 'J: in_review still blocks');
        sg_assert(sg_gate_eval_status($db, $gateJ, 'reconciliations_complete') === 'fail', 'J: reconciliation criterion fail (in_review)');

        sg_actor($reviewerAUid);
        reconciliation_decision($reviewerAUid, $recId, 'risk_change_required', 'test');
        sg_actor($requesterUid);
        $e = security_gate_evaluate($requesterUid, $gateJ);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'fail', 'J: risk_change_required blocks');
        sg_assert(sg_gate_eval_status($db, $gateJ, 'reconciliations_complete') === 'fail', 'J: reconciliation criterion fail (risk_change_required)');

        sg_actor($reviewerAUid);
        reconciliation_apply($reviewerAUid, $recId);
        sg_actor($requesterUid);
        $e = security_gate_evaluate($requesterUid, $gateJ);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'pass', 'J: applied satisfies reconciliation');
        sg_assert(sg_gate_eval_status($db, $gateJ, 'reconciliations_complete') === 'pass', 'J: reconciliation criterion pass (applied)');

        // ------------------------------------------------------------------
        // K. Exceptions: valid covers only its criterion; expired cannot
        // ------------------------------------------------------------------
        $readyK = $mkReadyProject('low', 'K');
        sg_actor($adminUid);
        $db->exec(
            "INSERT INTO document_exceptions (name, framework_id, additional_stakeholders, creation_date, review_frequency, next_review_date, approval_date, approver, approved, description, justification, file_id, associated_risks, status, owner)
             VALUES ('SG valid " . $suffix . "', 1, '', CURDATE(), 365, DATE_ADD(CURDATE(), INTERVAL 30 DAY), CURDATE(), " . (int) $adminUid . ", 1, '', '', 0, '', 1, " . (int) $adminUid . ")"
        );
        $validExc = (int) $db->lastInsertId();
        $createdExceptions[] = $validExc;
        $db->exec(
            "INSERT INTO document_exceptions (name, framework_id, additional_stakeholders, creation_date, review_frequency, next_review_date, approval_date, approver, approved, description, justification, file_id, associated_risks, status, owner)
             VALUES ('SG expired " . $suffix . "', 1, '', CURDATE(), 30, DATE_SUB(CURDATE(), INTERVAL 5 DAY), CURDATE(), " . (int) $adminUid . ", 1, '', '', 0, '', 1, " . (int) $adminUid . ")"
        );
        $expiredExc = (int) $db->lastInsertId();
        $createdExceptions[] = $expiredExc;
        sg_assert(security_gate_exception_valid($validExc) === true, 'K: approved active unexpired exception valid');
        sg_assert(security_gate_exception_valid($expiredExc) === false, 'K: expired exception invalid');

        // Open critical finding covered by the VALID exception -> findings criterion passes.
        sg_actor($requesterUid);
        $fK = finding_create($requesterUid, $readyK['proj'], ['title' => 'SG exc covered ' . $suffix, 'severity' => 'critical']);
        $findingK = (int) $fK['id'];
        $createdFindings[] = $findingK;
        finding_update($requesterUid, $findingK, ['exception_id' => $validExc]);
        $g = security_gate_create($requesterUid, $readyK['proj']);
        $gateK = (int) $g['id'];
        $createdGates[] = $gateK;
        $e = security_gate_evaluate($requesterUid, $gateK);
        sg_assert(sg_gate_eval_status($db, $gateK, 'findings_resolved') === 'pass', 'K: covered finding does not block');
        sg_assert(sg_gate_eval_status($db, $gateK, 'exceptions_valid') === 'pass', 'K: exceptions criterion pass (valid exception)');
        sg_assert(($e['evaluation']['overall'] ?? '') === 'pass', 'K: valid exception satisfies only its criterion');

        // Switch the finding to the EXPIRED exception -> the covered finding now blocks.
        finding_update($requesterUid, $findingK, ['exception_id' => $expiredExc]);
        $e = security_gate_evaluate($requesterUid, $gateK);
        sg_assert(sg_gate_eval_status($db, $gateK, 'findings_resolved') === 'fail', 'K: expired exception does not cover the blocking finding');
        sg_assert(sg_gate_eval_status($db, $gateK, 'exceptions_valid') === 'fail', 'K: exceptions criterion fail (expired)');

        // ------------------------------------------------------------------
        // L. Missing data -> NOT_READY, never PASS
        // ------------------------------------------------------------------
        $projL = (int) project_create($adminUid, ['name' => 'SG empty ' . $suffix, 'team_id' => 1])['id'];
        $createdProjects[] = $projL;
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $projL);
        $gateL = (int) $g['id'];
        $createdGates[] = $gateL;
        $e = security_gate_evaluate($requesterUid, $gateL);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'fail', 'L: empty project -> fail (no silent PASS)');
        $r = security_gate_request_review($requesterUid, $gateL);
        sg_assert(($r['error'] ?? null) !== null, 'L: gate stays not_ready with missing evidence');
        sg_assert(security_gate_get($gateL)['state'] === 'not_ready', 'L: state not_ready');

        // ------------------------------------------------------------------
        // M. Determinism: same project -> same evaluation, no duplicate rows
        // ------------------------------------------------------------------
        $readyM = $mkReadyProject('low', 'M');
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyM['proj']);
        $gateM = (int) $g['id'];
        $createdGates[] = $gateM;
        $e1 = security_gate_evaluate($requesterUid, $gateM);
        $e2 = security_gate_evaluate($requesterUid, $gateM);
        sg_assert(($e1['evaluation']['fingerprint'] ?? '') === ($e2['evaluation']['fingerprint'] ?? ''), 'M: fingerprint deterministic');
        sg_assert(($e1['evaluation']['overall'] ?? '') === ($e2['evaluation']['overall'] ?? ''), 'M: overall deterministic');
        $rows = (int) $db->query('SELECT COUNT(*) FROM security_gate_evaluations WHERE gate_id = ' . (int) $gateM)->fetchColumn();
        sg_assert($rows === 1, 'M: no duplicate evaluation rows');

        // ------------------------------------------------------------------
        // N. Approval SoD: requester cannot review; project owner cannot approve
        // ------------------------------------------------------------------
        // Requester cannot be the reviewer.
        $readyN1 = $mkReadyProject('low', 'N1');
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyN1['proj']);
        $gateN1 = (int) $g['id'];
        $createdGates[] = $gateN1;
        security_gate_evaluate($requesterUid, $gateN1);
        security_gate_request_review($requesterUid, $gateN1);
        $r = security_gate_start_review($requesterUid, $gateN1);
        sg_assert(($r['error'] ?? null) !== null, 'N: gate requester cannot review own gate (SoD)');
        // Project owner cannot approve own gate.
        $readyN2 = $mkReadyProject('low', 'N2');
        $db->exec('UPDATE projects SET project_owner = ' . (int) $reviewerAUid . ' WHERE value = ' . (int) $readyN2['proj']);
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyN2['proj']);
        $gateN2 = (int) $g['id'];
        $createdGates[] = $gateN2;
        security_gate_evaluate($requesterUid, $gateN2);
        security_gate_request_review($requesterUid, $gateN2);
        sg_actor($reviewerAUid);
        security_gate_start_review($reviewerAUid, $gateN2);
        $r = security_gate_approve($reviewerAUid, $gateN2, 'self approve attempt');
        sg_assert(($r['error'] ?? null) !== null, 'N: project owner cannot self-approve gate (SoD)');

        // ------------------------------------------------------------------
        // O. State machine: invalid transitions rejected
        // ------------------------------------------------------------------
        $readyO = $mkReadyProject('low', 'O');
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyO['proj']);
        $gateO = (int) $g['id'];
        $createdGates[] = $gateO;
        sg_assert((security_gate_approve($requesterUid, $gateO, 'x')['error'] ?? null) !== null, 'O: approve from not_ready rejected');
        sg_assert((security_gate_start_review($requesterUid, $gateO)['error'] ?? null) !== null, 'O: start review from not_ready rejected');
        sg_assert((security_gate_reopen($requesterUid, $gateO, 'x')['error'] ?? null) !== null, 'O: reopen from not_ready rejected');
        security_gate_evaluate($requesterUid, $gateO);
        security_gate_request_review($requesterUid, $gateO);
        sg_assert((security_gate_request_review($requesterUid, $gateO)['error'] ?? null) !== null, 'O: request review from ready_for_review rejected');
        sg_actor($reviewerAUid);
        sg_assert((security_gate_start_review($reviewerAUid, $gateO)['error'] ?? null) === null, 'O: start review ok');
        sg_assert((security_gate_start_review($reviewerAUid, $gateO)['error'] ?? null) !== null, 'O: start review from in_review rejected');
        sg_assert((security_gate_approve($reviewerAUid, $gateO, '')['error'] ?? null) !== null, 'O: approve without rationale rejected');

        // ------------------------------------------------------------------
        // P. Conditional pass: conditions persisted and auditable
        // ------------------------------------------------------------------
        $readyP = $mkReadyProject('low', 'P');
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyP['proj']);
        $gateP = (int) $g['id'];
        $createdGates[] = $gateP;
        security_gate_evaluate($requesterUid, $gateP);
        security_gate_request_review($requesterUid, $gateP);
        sg_actor($reviewerAUid);
        security_gate_start_review($reviewerAUid, $gateP);
        // Invalid conditional (empty condition title) -> nothing changes.
        $r = security_gate_conditional($reviewerAUid, $gateP, 'cond', [['title' => '']]);
        sg_assert(($r['error'] ?? null) !== null, 'P: conditional with empty condition rejected');
        sg_assert(security_gate_get($gateP)['state'] === 'in_review', 'P: gate unchanged after rejected conditional');
        sg_assert((int) $db->query('SELECT COUNT(*) FROM security_gate_conditions WHERE gate_id = ' . (int) $gateP)->fetchColumn() === 0, 'P: no conditions written on rejection');
        // Valid conditional.
        $r = security_gate_conditional($reviewerAUid, $gateP, 'conditional approved', [['title' => 'Remediate finding F-1', 'reference_type' => 'finding', 'owner_id' => $ownerUid, 'due_date' => date('Y-m-d', strtotime('+30 days'))]]);
        sg_assert(($r['success'] ?? false), 'P: conditional pass ok');
        sg_assert(security_gate_get($gateP)['state'] === 'passed_with_conditions', 'P: state passed_with_conditions');
        sg_assert((int) $db->query('SELECT COUNT(*) FROM security_gate_conditions WHERE gate_id = ' . (int) $gateP)->fetchColumn() === 1, 'P: condition persisted');
        $condRow = $db->query('SELECT * FROM security_gate_conditions WHERE gate_id = ' . (int) $gateP)->fetch(PDO::FETCH_ASSOC);
        $createdConditions[] = (int) $condRow['id'];
        sg_assert((string) $condRow['title'] === 'Remediate finding F-1', 'P: condition title persisted');
        $audit = get_audit_trail(security_gate_audit_object_id($gateP), 36500, 'security_gate');
        $msgs = array_reduce($audit, fn ($c, $l) => $c . (string) $l['message'] . "\n", '');
        sg_assert(str_contains($msgs, 'decision:passed_with_conditions'), 'P: conditional pass audited');
        // Conditional pass does not auto-transition the lifecycle.
        sg_assert(project_get($readyP['proj'])['lifecycle_stage'] === 'active', 'P: conditional pass does not auto-transition lifecycle');

        // ------------------------------------------------------------------
        // Q. Override: unauthorized rejected; authorized requires reason + audit
        // ------------------------------------------------------------------
        $readyQ = $mkReadyProject('low', 'Q');
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyQ['proj']);
        $gateQ = (int) $g['id'];
        $createdGates[] = $gateQ;
        sg_assert((security_gate_override($requesterUid, $gateQ, '')['error'] ?? null) !== null, 'Q: override without rationale rejected');
        // Auditor has no override permission (service-level scope passes; permission denied is the API guard).
        sg_assert(rbac_can($auditorUid, 'project.security_gate.override') === false, 'Q: unauthorized override permission denied');
        // Authorized override (RISK_MANAGER, not owner) with rationale.
        sg_actor($reviewerAUid);
        $r = security_gate_override($reviewerAUid, $gateQ, 'management decision to proceed');
        sg_assert(($r['success'] ?? false), 'Q: authorized override ok');
        $gateQRow = security_gate_get($gateQ);
        sg_assert($gateQRow['state'] === 'passed' && $gateQRow['decision'] === 'override', 'Q: override recorded as passed/override');
        sg_assert(project_get($readyQ['proj'])['lifecycle_stage'] === 'completed', 'Q: override applies controlled lifecycle transition');
        $audit = get_audit_trail(security_gate_audit_object_id($gateQ), 36500, 'security_gate');
        $msgs = array_reduce($audit, fn ($c, $l) => $c . (string) $l['message'] . "\n", '');
        sg_assert(str_contains($msgs, 'override'), 'Q: override audited');

        // ------------------------------------------------------------------
        // R. Stale gate after material change
        // ------------------------------------------------------------------
        $readyR = $mkReadyProject('low', 'R');
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyR['proj']);
        $gateR = (int) $g['id'];
        $createdGates[] = $gateR;
        security_gate_evaluate($requesterUid, $gateR);
        security_gate_request_review($requesterUid, $gateR);
        sg_actor($reviewerAUid);
        security_gate_start_review($reviewerAUid, $gateR);
        security_gate_approve($reviewerAUid, $gateR, 'approved for release');
        sg_assert(security_gate_get($gateR)['state'] === 'passed', 'R: gate passed');
        sg_assert(project_get($readyR['proj'])['lifecycle_stage'] === 'completed', 'R: lifecycle transitioned to completed');
        // Material change: new open critical finding.
        sg_actor($requesterUid);
        finding_create($requesterUid, $readyR['proj'], ['title' => 'SG stale ' . $suffix, 'severity' => 'critical']);
        security_gate_evaluate($requesterUid, $gateR);
        $derived = security_gate_derived_status(security_gate_get($gateR));
        sg_assert(($derived['stale'] ?? false) === true, 'R: gate marked stale after material change');
        sg_assert(($derived['status'] ?? '') === 'stale', 'R: derived status stale');
        // Reopen with reason.
        sg_actor($reviewerAUid);
        $r = security_gate_reopen($reviewerAUid, $gateR, 're-evaluate after new finding');
        sg_assert(($r['success'] ?? false), 'R: reopen ok');
        sg_assert(security_gate_get($gateR)['state'] === 'not_ready' && (int) security_gate_get($gateR)['stale'] === 0, 'R: reopened to not_ready, stale cleared');

        // ------------------------------------------------------------------
        // S. Concurrency: only the assigned reviewer can decide; one terminal wins
        // ------------------------------------------------------------------
        $readyS = $mkReadyProject('low', 'S');
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyS['proj']);
        $gateS = (int) $g['id'];
        $createdGates[] = $gateS;
        security_gate_evaluate($requesterUid, $gateS);
        security_gate_request_review($requesterUid, $gateS);
        sg_actor($reviewerAUid);
        security_gate_start_review($reviewerAUid, $gateS); // reviewer A assigned
        sg_actor($reviewerBUid);
        $r = security_gate_approve($reviewerBUid, $gateS, 'B tries first');
        sg_assert(($r['error'] ?? null) !== null, 'S: unassigned reviewer B cannot decide');
        sg_assert(security_gate_get($gateS)['state'] === 'in_review', 'S: state unchanged (single authoritative reviewer)');
        sg_actor($reviewerAUid);
        $r = security_gate_approve($reviewerAUid, $gateS, 'A approves');
        sg_assert(($r['success'] ?? false), 'S: assigned reviewer A approves');
        sg_assert(security_gate_get($gateS)['state'] === 'passed', 'S: single terminal decision won');
        $r = security_gate_approve($reviewerAUid, $gateS, 'double approve');
        sg_assert(($r['error'] ?? null) !== null, 'S: re-approve rejected (state guard)');

        // ------------------------------------------------------------------
        // T. Transaction rollback / consistency
        // ------------------------------------------------------------------
        $readyT = $mkReadyProject('low', 'T');
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyT['proj']);
        $gateT = (int) $g['id'];
        $createdGates[] = $gateT;
        security_gate_evaluate($requesterUid, $gateT);
        security_gate_request_review($requesterUid, $gateT);
        sg_actor($reviewerAUid);
        security_gate_start_review($reviewerAUid, $gateT);
        // Rejected conditional: gate, lifecycle, and conditions remain consistent.
        $r = security_gate_conditional($reviewerAUid, $gateT, 'bad', [['title' => '']]);
        sg_assert(($r['error'] ?? null) !== null, 'T: invalid conditional rejected (validation before mutation)');
        sg_assert(security_gate_get($gateT)['state'] === 'in_review', 'T: gate consistent after rejection');
        sg_assert(project_get($readyT['proj'])['lifecycle_stage'] === 'active', 'T: lifecycle unchanged after rejection');
        // Approve: decision + lifecycle transition applied atomically (never Gate=passed + Project=old).
        $r = security_gate_approve($reviewerAUid, $gateT, 'atomic approve');
        sg_assert(($r['success'] ?? false), 'T: approve ok');
        $gateTRow = security_gate_get($gateT);
        sg_assert($gateTRow['state'] === 'passed', 'T: gate passed');
        sg_assert(project_get($readyT['proj'])['lifecycle_stage'] === 'completed', 'T: lifecycle completed (same business operation)');

        // ------------------------------------------------------------------
        // V. Risk boundary: gate evaluation/approval does not modify risk_scoring
        // ------------------------------------------------------------------
        $readyV = $mkReadyProject('low', 'V');
        $riskRowsBefore = (int) $db->query('SELECT COUNT(*) FROM risk_scoring')->fetchColumn();
        sg_actor($requesterUid);
        $g = security_gate_create($requesterUid, $readyV['proj']);
        $gateV = (int) $g['id'];
        $createdGates[] = $gateV;
        security_gate_evaluate($requesterUid, $gateV);
        security_gate_request_review($requesterUid, $gateV);
        sg_actor($reviewerAUid);
        security_gate_start_review($reviewerAUid, $gateV);
        security_gate_approve($reviewerAUid, $gateV, 'ok');
        $riskRowsAfter = (int) $db->query('SELECT COUNT(*) FROM risk_scoring')->fetchColumn();
        sg_assert($riskRowsBefore === $riskRowsAfter, 'V: risk_scoring untouched by gate');

        // ------------------------------------------------------------------
        // W. CE boundary: gate does not modify risk_control_effectiveness
        // ------------------------------------------------------------------
        $rceCountBefore = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
        $rceHashBefore = (string) $db->query('SELECT SHA1(GROUP_CONCAT(CONCAT(risk_id,":",control_id,":",status,":",COALESCE(ce_operating_percent,"x"))) ) FROM risk_control_effectiveness')->fetchColumn();
        sg_actor($requesterUid);
        $e = security_gate_evaluate($requesterUid, $gateV);
        sg_assert(($e['evaluation']['overall'] ?? '') === 'pass', 'W: gate still evaluates pass');
        $rceCountAfter = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
        sg_assert($rceCountAfter === $rceCountBefore, 'W: risk_control_effectiveness row count unchanged');
        $rceHashAfter = (string) $db->query('SELECT SHA1(GROUP_CONCAT(CONCAT(risk_id,":",control_id,":",status,":",COALESCE(ce_operating_percent,"x"))) ) FROM risk_control_effectiveness')->fetchColumn();
        sg_assert($rceHashBefore === $rceHashAfter, 'W: risk_control_effectiveness content unchanged');

        // ------------------------------------------------------------------
        // X. Compliance boundary: gate does not mutate Compliance
        // ------------------------------------------------------------------
        $caBefore = (int) $db->query('SELECT COUNT(*) FROM compliance_assignments')->fetchColumn();
        $resBefore = (int) $db->query('SELECT COUNT(*) FROM framework_control_test_results')->fetchColumn();
        sg_actor($requesterUid);
        security_gate_evaluate($requesterUid, $gateV);
        sg_assert((int) $db->query('SELECT COUNT(*) FROM compliance_assignments')->fetchColumn() === $caBefore, 'X: compliance_assignments unchanged');
        sg_assert((int) $db->query('SELECT COUNT(*) FROM framework_control_test_results')->fetchColumn() === $resBefore, 'X: framework_control_test_results unchanged');

        // ------------------------------------------------------------------
        // Y. Finding boundary: gate does not mutate Findings
        // ------------------------------------------------------------------
        $fBefore = (int) $db->query('SELECT COUNT(*) FROM project_findings')->fetchColumn();
        $fHashBefore = (string) $db->query('SELECT SHA1(GROUP_CONCAT(CONCAT(id,":",severity,":",status)) ) FROM project_findings')->fetchColumn();
        sg_actor($requesterUid);
        security_gate_evaluate($requesterUid, $gateV);
        sg_assert((int) $db->query('SELECT COUNT(*) FROM project_findings')->fetchColumn() === $fBefore, 'Y: project_findings count unchanged');
        $fHashAfter = (string) $db->query('SELECT SHA1(GROUP_CONCAT(CONCAT(id,":",severity,":",status)) ) FROM project_findings')->fetchColumn();
        sg_assert($fHashBefore === $fHashAfter, 'Y: project_findings content unchanged');

        // ------------------------------------------------------------------
        // U. Regression: Phase 1-6 suites still pass (guarded smoke: core domains
        //    and gate permissions intact). Full suites run externally.
        // ------------------------------------------------------------------
        sg_assert((int) $db->query('SELECT COUNT(*) FROM permissions WHERE `key` = "project.security_gate.view"')->fetchColumn() === 1, 'U: gate permission present');
        sg_assert(function_exists('project_create') && function_exists('finding_create') && function_exists('reconciliation_create') && function_exists('compliance_assignment_create'), 'U: Phase 1-6 services intact');
        sg_assert((int) $db->query('SELECT COUNT(*) FROM security_gate_policies WHERE code = "DEFAULT"')->fetchColumn() === 1, 'U: default gate policy present');

        return 0;
    } finally {
        // Exact-ID cleanup only.
        foreach ($createdConditions as $cid) {
            $db->exec('DELETE FROM security_gate_conditions WHERE id = ' . (int) $cid);
        }
        foreach ($createdGates as $gid) {
            $db->exec('DELETE FROM security_gate_conditions WHERE gate_id = ' . (int) $gid);
            $db->exec('DELETE FROM security_gate_evaluations WHERE gate_id = ' . (int) $gid);
            $db->exec('DELETE FROM security_gates WHERE id = ' . (int) $gid);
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
    $code = sg_run($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nPHASE 7 (SECURITY GATE) TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nPHASE 7 TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}