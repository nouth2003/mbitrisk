<?php

declare(strict_types=1);

/**
 * Phase 5 — Compliance Assignment Integration tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/compliance_assignment_phase5_test.php
 *
 * Covers test groups A-L: assignment validation, project/assessment isolation,
 * execution linkage, single-result, SoD, finalization (PASS/FAIL), finding
 * provenance + idempotency, Risk/CE immutability, evidence authorization,
 * RBAC scope, legacy compatibility.
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/project_assessment.php';
require_once dirname(__DIR__) . '/includes/project_findings.php';
require_once dirname(__DIR__) . '/includes/compliance_assignment.php';
require_once dirname(__DIR__) . '/includes/compliance.php';

function ca_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function ca_set_actor(int $uid): void
{
    $_SESSION = ['uid' => $uid, 'user' => 'actor' . $uid, 'name' => 'Actor'];
}

function ca_run(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $adminUid = 9;
    $tempUsers = [];
    $createdProjects = [];
    $createdAssessments = [];
    $createdAssignments = [];
    $createdAudits = [];
    $createdResults = [];
    $createdFindings = [];
    $createdFiles = [];

    $mkUser = function (string $tag) use ($db, $suffix): int {
        $u = "ca_{$tag}_{$suffix}";
        $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u,:n,:e,:p,48)");
        $stmt->execute([':u' => $u, ':n' => $u, ':e' => $u . '@t.local', ':p' => bin2hex(random_bytes(8))]);
        return (int) $db->lastInsertId();
    };

    try {
        // Executor + Reviewer: RISK_MANAGER role (has compliance.* permissions) + GLOBAL scope.
        $executorUid = $mkUser('exec');
        $tempUsers[] = $executorUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'GLOBAL',NULL,NULL)")->execute([':u' => $executorUid]);
        $reviewerUid = $mkUser('rev');
        $tempUsers[] = $reviewerUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'GLOBAL',NULL,NULL)")->execute([':u' => $reviewerUid]);

        // Team-41 user for cross-scope isolation.
        $crossUid = $mkUser('cross');
        $tempUsers[] = $crossUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'TEAM',2,41)")->execute([':u' => $crossUid]);

        // Projects + assessment + test definition.
        $projA = (int) project_create($adminUid, ['name' => 'CA ProjA ' . $suffix, 'team_id' => 1])['id'];
        $createdProjects[] = $projA;
        $projB = (int) project_create($adminUid, ['name' => 'CA ProjB ' . $suffix, 'team_id' => 41])['id'];
        $createdProjects[] = $projB;

        $assessA = (int) project_assessment_create($adminUid, $projA, [])['id'];
        $createdAssessments[] = $assessA;
        $assessB = (int) project_assessment_create($adminUid, $projA, [])['id'];
        $createdAssessments[] = $assessB;
        $assessBofB = (int) project_assessment_create($adminUid, $projB, [])['id'];
        $createdAssessments[] = $assessBofB;

        $testId = (int) $db->query('SELECT id FROM framework_control_tests ORDER BY id LIMIT 1')->fetchColumn();
        ca_assert($testId > 0, 'setup: test definition available');

        // ------------------------------------------------------------------
        // A. Assignment validation
        // ------------------------------------------------------------------
        ca_set_actor($adminUid);
        $r = compliance_assignment_create($adminUid, ['project_id' => $projA, 'assessment_id' => $assessA, 'test_id' => $testId, 'assignee_id' => $executorUid, 'reviewer_id' => $reviewerUid]);
        ca_assert(($r['id'] ?? 0) > 0 && ($r['error'] ?? null) === null, 'A: create assignment ok');
        $asgId = (int) $r['id'];
        $createdAssignments[] = $asgId;

        $asg = compliance_assignment_get($asgId);
        ca_assert((int) $asg['project_id'] === $projA && (int) $asg['assessment_id'] === $assessA, 'A: assignment bound to project + assessment');
        ca_assert((int) $asg['assignee_id'] === $executorUid && (int) $asg['reviewer_id'] === $reviewerUid, 'A: assignee + reviewer stored');
        ca_assert($asg['status'] === 'assigned', 'A: initial status assigned');

        ca_assert(compliance_assignment_create($adminUid, ['project_id' => 999999999, 'test_id' => $testId, 'assignee_id' => $executorUid, 'reviewer_id' => $reviewerUid])['error'] !== null, 'A: invalid project rejected');
        ca_assert(compliance_assignment_create($adminUid, ['project_id' => $projA, 'test_id' => 999999999, 'assignee_id' => $executorUid, 'reviewer_id' => $reviewerUid])['error'] !== null, 'A: invalid test rejected');
        ca_assert(compliance_assignment_create($adminUid, ['project_id' => $projA, 'test_id' => $testId, 'assignee_id' => 999999999, 'reviewer_id' => $reviewerUid])['error'] !== null, 'A: invalid assignee rejected');
        ca_assert(compliance_assignment_create($adminUid, ['project_id' => $projA, 'test_id' => $testId, 'assignee_id' => $executorUid, 'reviewer_id' => 999999999])['error'] !== null, 'A: invalid reviewer rejected');
        ca_assert(compliance_assignment_create($adminUid, ['project_id' => $projA, 'test_id' => $testId, 'assignee_id' => $executorUid, 'reviewer_id' => $executorUid])['error'] !== null, 'A: reviewer == assignee rejected (SoD)');
        ca_assert(compliance_assignment_create($adminUid, ['project_id' => $projA, 'assessment_id' => $assessBofB, 'test_id' => $testId, 'assignee_id' => $executorUid, 'reviewer_id' => $reviewerUid])['error'] !== null, 'A: assessment from another project rejected');

        $r = compliance_assignment_update($adminUid, $asgId, ['reviewer_id' => $executorUid]);
        ca_assert(($r['error'] ?? null) !== null, 'A: update to reviewer==assignee rejected');

        // ------------------------------------------------------------------
        // B. Project isolation (list scope)
        // ------------------------------------------------------------------
        ca_set_actor($crossUid);
        $crossList = compliance_assignment_list($crossUid, []);
        ca_assert(count(array_filter($crossList, fn ($x) => (int) $x['id'] === $asgId)) === 0, 'B: team-41 user does not see projA assignment');
        ca_set_actor($adminUid);
        $adminList = compliance_assignment_list($adminUid, []);
        ca_assert(count(array_filter($adminList, fn ($x) => (int) $x['id'] === $asgId)) === 1, 'B: GLOBAL sees assignment');

        // ------------------------------------------------------------------
        // C. Assessment isolation
        // ------------------------------------------------------------------
        $onlyA = compliance_assignment_list($adminUid, ['assessment_id' => $assessA]);
        ca_assert(count(array_filter($onlyA, fn ($x) => (int) $x['id'] === $asgId)) === 1, 'C: filter by assessment A returns assignment');
        $onlyB = compliance_assignment_list($adminUid, ['assessment_id' => $assessB]);
        ca_assert(count(array_filter($onlyB, fn ($x) => (int) $x['id'] === $asgId)) === 0, 'C: filter by assessment B excludes assignment');

        // ------------------------------------------------------------------
        // D. Execution linkage
        // ------------------------------------------------------------------
        ca_set_actor($executorUid);
        $r = compliance_assignment_start($executorUid, $asgId);
        ca_assert(($r['success'] ?? false), 'D: start execution by assignee');
        $auditId = (int) $r['audit_id'];
        $createdAudits[] = $auditId;
        $audit = get_framework_control_test_audit_by_id($auditId);
        ca_assert((int) $audit['assignment_id'] === $asgId, 'D: audit.assignment_id set');
        ca_assert((int) $audit['test_id'] === $testId, 'D: audit references test definition');
        ca_assert((int) $audit['tester'] === $executorUid, 'D: audit tester = assignee');
        ca_assert(compliance_assignment_get($asgId)['status'] === 'in_progress', 'D: assignment in_progress');
        // Idempotent start.
        $r = compliance_assignment_start($executorUid, $asgId);
        ca_assert((int) $r['audit_id'] === $auditId, 'D: start is idempotent (reuses execution)');

        // Non-assignee cannot start.
        ca_set_actor($reviewerUid);
        ca_assert((compliance_assignment_start($reviewerUid, $asgId)['error'] ?? null) !== null, 'D: reviewer cannot start execution');

        // ------------------------------------------------------------------
        // E. Result model (single authoritative result)
        // ------------------------------------------------------------------
        ca_set_actor($executorUid);
        $r = compliance_assignment_submit($executorUid, $asgId, ['test_result' => 'Pass', 'summary' => 'ok', 'test_date' => date('Y-m-d')]);
        ca_assert(($r['success'] ?? false), 'E: submit result by assignee');
        $createdResults[] = (int) compliance_assignment_get($asgId)['id']; // placeholder no-op
        $resultRows = $db->query('SELECT COUNT(*) FROM framework_control_test_results WHERE test_audit_id = ' . $auditId)->fetchColumn();
        ca_assert((int) $resultRows === 1, 'E: exactly one authoritative result row');
        ca_assert(compliance_assignment_get($asgId)['status'] === 'submitted', 'E: assignment submitted');
        // Cannot submit twice.
        ca_assert((compliance_assignment_submit($executorUid, $asgId, ['test_result' => 'Fail', 'test_date' => date('Y-m-d')])['error'] ?? null) !== null, 'E: double submit rejected');

        // ------------------------------------------------------------------
        // F. SoD
        // ------------------------------------------------------------------
        ca_set_actor($reviewerUid);
        ca_assert((compliance_assignment_finalize($reviewerUid, $asgId)['error'] ?? null) !== null, 'F: finalize before review rejected');
        $r = compliance_assignment_review($reviewerUid, $asgId, 'start');
        ca_assert(($r['success'] ?? false), 'F: reviewer starts review (submitted -> under_review)');
        ca_set_actor($executorUid);
        ca_assert((compliance_assignment_finalize($executorUid, $asgId)['error'] ?? null) !== null, 'F: assignee cannot self-finalize (SoD)');
        ca_set_actor($reviewerUid);

        // ------------------------------------------------------------------
        // G. Finalization — PASS -> no finding
        // ------------------------------------------------------------------
        $r = compliance_assignment_finalize($reviewerUid, $asgId);
        ca_assert(($r['success'] ?? false) && $r['finding_id'] === null, 'G: PASS + finalized -> no finding');
        ca_assert(compliance_assignment_get($asgId)['status'] === 'finalized', 'G: assignment finalized');

        // ------------------------------------------------------------------
        // G2. FAIL + finalized -> exactly one finding (idempotent)
        // ------------------------------------------------------------------
        $r = compliance_assignment_reopen($reviewerUid, $asgId);
        ca_assert(($r['success'] ?? false), 'G: reviewer reopens finalized assignment');
        ca_set_actor($executorUid);
        $r = compliance_assignment_start($executorUid, $asgId);
        $audit2 = (int) $r['audit_id'];
        $createdAudits[] = $audit2;
        $r = compliance_assignment_submit($executorUid, $asgId, ['test_result' => 'Fail', 'summary' => 'vuln found', 'test_date' => date('Y-m-d')]);
        ca_assert(($r['success'] ?? false), 'G: resubmit Fail');
        $resultId2 = (int) get_framework_control_test_audit_by_id($audit2)['result_id'];
        ca_set_actor($reviewerUid);
        compliance_assignment_review($reviewerUid, $asgId, 'start');
        $r = compliance_assignment_finalize($reviewerUid, $asgId);
        ca_assert(($r['success'] ?? false) && $r['finding_id'] !== null, 'G: FAIL + finalized -> finding created');
        $findingId = (int) $r['finding_id'];
        $createdFindings[] = $findingId;

        $f = finding_get($findingId);
        ca_assert($f['source_type'] === 'compliance' && (int) $f['source_id'] === (int) $resultId2, 'G: finding source_type=compliance, source_id=result');
        ca_assert((int) $f['project_id'] === $projA && (int) $f['assessment_id'] === $assessA, 'G: finding bound to project + assessment');

        // Idempotency: call the finding factory directly again with the same result.
        $again = compliance_finding_from_result(compliance_assignment_get($asgId), get_framework_control_test_audit_by_id($audit2), $resultId2, $reviewerUid);
        ca_assert((int) $again['id'] === $findingId && $again['created'] === false, 'G: finding creation idempotent (no duplicate)');
        $findingCount = $db->query("SELECT COUNT(*) FROM project_findings WHERE source_type='compliance' AND source_id = " . $resultId2)->fetchColumn();
        ca_assert((int) $findingCount === 1, 'G: exactly one finding per result');

        // ------------------------------------------------------------------
        // H. Finding provenance
        // ------------------------------------------------------------------
        ca_assert((int) $f['control_id'] === (int) get_framework_control_test_audit_by_id($audit2)['framework_control_id'], 'H: finding references governance control');

        // ------------------------------------------------------------------
        // I. Risk / CE immutability
        // ------------------------------------------------------------------
        $riskId = (int) $db->query('SELECT id FROM risks ORDER BY id ASC LIMIT 1')->fetchColumn();
        $rsBefore = $db->query('SELECT current_risk, target_risk, current_likelihood, current_impact, target_likelihood, target_impact FROM risk_scoring WHERE id = ' . $riskId)->fetch(PDO::FETCH_ASSOC);
        $rceBefore = $db->query('SELECT COUNT(*) c FROM risk_control_effectiveness WHERE risk_id = ' . $riskId)->fetchColumn();
        // (finalization already happened; verify a fresh FAIL finalize does not touch risk/CE)
        compliance_assignment_reopen($reviewerUid, $asgId);
        ca_set_actor($executorUid);
        compliance_assignment_start($executorUid, $asgId);
        $audit3 = (int) compliance_assignment_current_audit_id($asgId);
        $createdAudits[] = $audit3;
        compliance_assignment_submit($executorUid, $asgId, ['test_result' => 'Fail', 'summary' => 'again', 'test_date' => date('Y-m-d')]);
        ca_set_actor($reviewerUid);
        compliance_assignment_review($reviewerUid, $asgId, 'start');
        compliance_assignment_finalize($reviewerUid, $asgId);
        $rsAfter = $db->query('SELECT current_risk, target_risk, current_likelihood, current_impact, target_likelihood, target_impact FROM risk_scoring WHERE id = ' . $riskId)->fetch(PDO::FETCH_ASSOC);
        $rceAfter = $db->query('SELECT COUNT(*) c FROM risk_control_effectiveness WHERE risk_id = ' . $riskId)->fetchColumn();
        ca_assert($rsBefore === $rsAfter, 'I: Risk scores unchanged after finalization (Risk boundary)');
        ca_assert((int) $rceBefore === (int) $rceAfter, 'I: risk_control_effectiveness unchanged (CE boundary)');

        // ------------------------------------------------------------------
        // J. Evidence authorization
        // ------------------------------------------------------------------
        $fileRow = ['ref_id' => $audit3, 'ref_type' => 'test_audit'];
        ca_assert(compliance_file_object_authorized($executorUid, $fileRow) === true, 'J: executor (tester) can access evidence');
        ca_assert(compliance_file_object_authorized($reviewerUid, $fileRow) === true, 'J: reviewer (control scope via global) can access evidence');
        ca_assert(compliance_file_object_authorized($crossUid, $fileRow) === false, 'J: cross-team user denied evidence (IDOR)');

        // ------------------------------------------------------------------
        // K. RBAC scope for review actions
        // ------------------------------------------------------------------
        ca_set_actor($crossUid);
        ca_assert((compliance_assignment_review($crossUid, $asgId, 'start')['error'] ?? null) !== null, 'K: non-reviewer cannot review');
        ca_assert((compliance_assignment_finalize($crossUid, $asgId)['error'] ?? null) !== null, 'K: non-reviewer cannot finalize');

        // ------------------------------------------------------------------
        // L. Legacy compatibility: existing audits (assignment_id NULL) work
        // ------------------------------------------------------------------
        ca_set_actor($adminUid);
        $legacyAudits = $db->query('SELECT COUNT(*) FROM framework_control_test_audits WHERE assignment_id IS NULL')->fetchColumn();
        ca_assert((int) $legacyAudits >= 2, 'L: legacy audits retain NULL assignment_id');
        $legacyAuditId = (int) $db->query('SELECT id FROM framework_control_test_audits WHERE assignment_id IS NULL ORDER BY id LIMIT 1')->fetchColumn();
        ca_assert((int) get_framework_control_test_audit_by_id($legacyAuditId)['id'] === $legacyAuditId, 'L: legacy audit readable');
        $legacyTestId = (int) $db->query('SELECT test_id FROM framework_control_test_audits WHERE assignment_id IS NULL ORDER BY id LIMIT 1')->fetchColumn();
        $maxAuditBefore = (int) $db->query('SELECT MAX(id) FROM framework_control_test_audits')->fetchColumn();
        initiate_test_audit($legacyTestId, 0, []);
        $legacyStartAuditId = (int) $db->query('SELECT MAX(id) FROM framework_control_test_audits')->fetchColumn();
        ca_assert($legacyStartAuditId > $maxAuditBefore, 'L: legacy initiate (no assignment) still works');
        $createdAudits[] = $legacyStartAuditId;

        return 0;
    } finally {
        // Exact-ID cleanup only.
        foreach ($createdFiles as $fid) {
            $db->exec('DELETE FROM compliance_files WHERE id = ' . (int) $fid);
        }
        foreach ($createdFindings as $fid) {
            $db->exec('DELETE FROM project_finding_retests WHERE finding_id = ' . (int) $fid);
            $db->exec('DELETE FROM project_finding_remediations WHERE finding_id = ' . (int) $fid);
            $db->exec('DELETE FROM project_findings WHERE id = ' . (int) $fid);
        }
        foreach ($createdResults as $rid) {
            $db->exec('DELETE FROM framework_control_test_results WHERE id = ' . (int) $rid);
        }
        foreach ($createdAudits as $aid) {
            $db->exec('DELETE FROM framework_control_test_results WHERE test_audit_id = ' . (int) $aid);
            $db->exec('DELETE FROM framework_control_test_comments WHERE test_audit_id = ' . (int) $aid);
            $db->exec('DELETE FROM framework_control_test_audits WHERE id = ' . (int) $aid);
        }
        foreach ($createdAssignments as $aid) {
            $db->exec('DELETE FROM compliance_assignments WHERE id = ' . (int) $aid);
        }
        foreach ($createdAssessments as $aid) {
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
    $code = ca_run($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nPHASE 5 (COMPLIANCE ASSIGNMENT) TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nPHASE 5 TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}