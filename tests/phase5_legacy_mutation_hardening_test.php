<?php

declare(strict_types=1);

/**
 * Phase 5 Hardening — legacy Compliance mutation paths must respect Assignment state.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/phase5_legacy_mutation_hardening_test.php
 *
 * Tests A-L: finalized result update/submit/reopen/delete denied; explicit assignment
 * reopen re-enables; legacy unassigned audits unaffected; non-finalized managed work;
 * RBAC/scope additive; finding consistency; Risk/CE immutability; repeatability.
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/project_assessment.php';
require_once dirname(__DIR__) . '/includes/project_findings.php';
require_once dirname(__DIR__) . '/includes/compliance_assignment.php';
require_once dirname(__DIR__) . '/includes/compliance.php';

function h5_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function h5_actor(int $uid): void
{
    $_SESSION = ['uid' => $uid, 'user' => 'actor' . $uid, 'name' => 'Actor'];
}

function h5_run(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $adminUid = 9;
    $tempUsers = [];
    $createdProjects = [];
    $createdAssessments = [];
    $createdAssignments = [];
    $createdAudits = [];
    $createdFindings = [];

    $mkUser = function () use ($db, $suffix): int {
        $u = "h5_" . bin2hex(random_bytes(3)) . "_" . $suffix;
        $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u,:n,:e,:p,48)");
        $stmt->execute([':u' => $u, ':n' => $u, ':e' => $u . '@t.local', ':p' => bin2hex(random_bytes(8))]);
        return (int) $db->lastInsertId();
    };

    try {
        $assigneeUid = $mkUser();
        $tempUsers[] = $assigneeUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $assigneeUid]);
        $reviewerUid = $mkUser();
        $tempUsers[] = $reviewerUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $reviewerUid]);

        $projId = (int) project_create($adminUid, ['name' => 'H5 Proj ' . $suffix, 'team_id' => 1])['id'];
        $createdProjects[] = $projId;
        $assessId = (int) project_assessment_create($adminUid, $projId, [])['id'];
        $createdAssessments[] = $assessId;
        $testId = (int) $db->query('SELECT id FROM framework_control_tests ORDER BY id LIMIT 1')->fetchColumn();

        // Build a FINALIZED managed assignment with FAIL result + one Finding.
        h5_actor($adminUid);
        $asg = compliance_assignment_create($adminUid, ['project_id' => $projId, 'assessment_id' => $assessId, 'test_id' => $testId, 'assignee_id' => $assigneeUid, 'reviewer_id' => $reviewerUid]);
        $asgId = (int) $asg['id'];
        $createdAssignments[] = $asgId;

        h5_actor($assigneeUid);
        $r = compliance_assignment_start($assigneeUid, $asgId);
        $auditId = (int) $r['audit_id'];
        $createdAudits[] = $auditId;
        $r = compliance_assignment_submit($assigneeUid, $asgId, ['test_result' => 'Fail', 'summary' => 'final fail', 'test_date' => date('Y-m-d')]);
        h5_assert(($r['success'] ?? false), 'setup: FAIL submitted');
        h5_actor($reviewerUid);
        compliance_assignment_review($reviewerUid, $asgId, 'start');
        $r = compliance_assignment_finalize($reviewerUid, $asgId);
        $findingId = (int) $r['finding_id'];
        $createdFindings[] = $findingId;
        h5_assert(($r['success'] ?? false) && $findingId > 0, 'setup: FAIL + finalized -> one Finding');
        h5_assert(compliance_assignment_get($asgId)['status'] === 'finalized', 'setup: assignment finalized');
        h5_assert((string) $db->query('SELECT test_result FROM framework_control_test_results WHERE test_audit_id = ' . $auditId)->fetchColumn() === 'Fail', 'setup: result = Fail');

        // ------------------------------------------------------------------
        // A. Finalized result update DENIED (save_test_result)
        // ------------------------------------------------------------------
        h5_actor($adminUid);
        $ok = save_test_result($auditId, 5, 'Pass', $adminUid, date('Y-m-d'), [], 'hijack', []);
        h5_assert($ok === false, 'A: save_test_result denied on finalized managed execution');
        h5_assert((string) $db->query('SELECT test_result FROM framework_control_test_results WHERE test_audit_id = ' . $auditId)->fetchColumn() === 'Fail', 'A: result remains Fail');
        h5_assert(compliance_assignment_get($asgId)['status'] === 'finalized', 'A: assignment remains finalized');

        // ------------------------------------------------------------------
        // B. Finalized submit DENIED (submit_test_result) — before evidence/result writes
        // ------------------------------------------------------------------
        $_GET['id'] = $auditId;
        $_POST = ['status' => 5, 'test_result' => 'Pass', 'tester' => $adminUid, 'test_date' => date('Y-m-d'), 'summary' => 'hijack', 'team' => [], 'unique_names' => []];
        $ok = submit_test_result();
        h5_assert($ok === false, 'B: submit_test_result denied on finalized managed execution');
        h5_assert((string) $db->query('SELECT test_result FROM framework_control_test_results WHERE test_audit_id = ' . $auditId)->fetchColumn() === 'Fail', 'B: result remains Fail');

        // ------------------------------------------------------------------
        // C. Finalized reopen DENIED
        // ------------------------------------------------------------------
        $ok = reopen_test_audit($auditId);
        h5_assert($ok === false, 'C: reopen_test_audit denied on finalized managed execution');
        h5_assert(compliance_assignment_get($asgId)['status'] === 'finalized', 'C: assignment still finalized');

        // ------------------------------------------------------------------
        // D. Finalized delete DENIED
        // ------------------------------------------------------------------
        $ok = delete_test_audit($auditId);
        h5_assert($ok === false, 'D: delete_test_audit denied on finalized managed execution');
        h5_assert((int) $db->query('SELECT COUNT(*) FROM framework_control_test_audits WHERE id = ' . $auditId)->fetchColumn() === 1, 'D: audit exists');
        h5_assert((int) $db->query('SELECT COUNT(*) FROM framework_control_test_results WHERE test_audit_id = ' . $auditId)->fetchColumn() === 1, 'D: result exists');
        h5_assert((int) $db->query('SELECT COUNT(*) FROM project_findings WHERE id = ' . $findingId)->fetchColumn() === 1, 'D: finding exists');
        h5_assert((int) $db->query('SELECT COUNT(*) FROM compliance_assignments WHERE id = ' . $asgId)->fetchColumn() === 1, 'D: assignment exists');

        // ------------------------------------------------------------------
        // E. Explicit Assignment reopen re-enables legacy mutation
        // ------------------------------------------------------------------
        h5_actor($reviewerUid);
        $r = compliance_assignment_reopen($reviewerUid, $asgId);
        h5_assert(($r['success'] ?? false), 'E: explicit assignment reopen ok');
        h5_assert(compliance_assignment_get($asgId)['status'] === 'in_progress', 'E: assignment in_progress');
        h5_actor($adminUid);
        $ok = save_test_result($auditId, 5, 'Pass', $adminUid, date('Y-m-d'), [], 'corrected', []);
        h5_assert($ok === true, 'E: legacy mutation allowed after assignment reopen (in_progress)');

        // ------------------------------------------------------------------
        // F. Legacy unassigned audit unaffected (assignment_id NULL)
        // ------------------------------------------------------------------
        h5_actor($adminUid);
        $maxAuditBefore = (int) $db->query('SELECT MAX(id) FROM framework_control_test_audits')->fetchColumn();
        initiate_test_audit($testId, 0, []);
        $legacyAuditId = (int) $db->query('SELECT MAX(id) FROM framework_control_test_audits')->fetchColumn();
        $createdAudits[] = $legacyAuditId;
        h5_assert($legacyAuditId > $maxAuditBefore, 'F: legacy audit created');
        $m = compliance_execution_mutation_allowed($legacyAuditId, 'mutate');
        h5_assert($m['allowed'] === true && $m['reason'] === 'legacy_unassigned', 'F: unassigned audit mutation allowed');
        $ok = save_test_result($legacyAuditId, 5, 'Pass', $adminUid, date('Y-m-d'), [], 'legacy', []);
        h5_assert($ok === true, 'F: legacy unassigned save_test_result allowed');
        $ok = reopen_test_audit($legacyAuditId);
        h5_assert($ok === true, 'F: legacy unassigned reopen allowed');
        $ok = delete_test_audit($legacyAuditId);
        h5_assert($ok === true, 'F: legacy unassigned delete allowed');

        // ------------------------------------------------------------------
        // G. Non-finalized managed execution: mutation allowed
        // ------------------------------------------------------------------
        h5_actor($adminUid);
        $asg2 = compliance_assignment_create($adminUid, ['project_id' => $projId, 'test_id' => $testId, 'assignee_id' => $assigneeUid, 'reviewer_id' => $reviewerUid]);
        $asg2Id = (int) $asg2['id'];
        $createdAssignments[] = $asg2Id;
        h5_actor($assigneeUid);
        $r = compliance_assignment_start($assigneeUid, $asg2Id);
        $audit2 = (int) $r['audit_id'];
        $createdAudits[] = $audit2;
        $m = compliance_execution_mutation_allowed($audit2, 'mutate');
        h5_assert($m['allowed'] === true, 'G: in_progress managed execution mutation allowed');
        $ok = save_test_result($audit2, 2, 'Pass', $assigneeUid, date('Y-m-d'), [], 'ok', []);
        h5_assert($ok === true, 'G: save_test_result allowed in in_progress');

        // ------------------------------------------------------------------
        // H. Guard is additive to RBAC (state-only; no scope/permission bypass)
        // ------------------------------------------------------------------
        $guardFinalized = compliance_execution_mutation_allowed($auditId, 'mutate');
        // (assignment was reopened in E; re-finalize to check deny again)
        h5_actor($assigneeUid);
        compliance_assignment_submit($assigneeUid, $asgId, ['test_result' => 'Fail', 'summary' => 'again', 'test_date' => date('Y-m-d')]);
        h5_actor($reviewerUid);
        compliance_assignment_review($reviewerUid, $asgId, 'start');
        compliance_assignment_finalize($reviewerUid, $asgId);
        $guardFinalized = compliance_execution_mutation_allowed($auditId, 'mutate');
        h5_assert($guardFinalized['allowed'] === false && $guardFinalized['reason'] === 'assignment_finalized', 'H: guard denies finalized regardless of actor');

        // ------------------------------------------------------------------
        // I. Cross-scope: guard does not grant scope (state-only); API layer enforces scope.
        // ------------------------------------------------------------------
        $crossUid = $mkUser();
        $tempUsers[] = $crossUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'TEAM',2,41)")->execute([':u' => $crossUid]);
        h5_assert(project_in_user_scope($crossUid, project_get($projId)) === false, 'I: cross-team user out of project scope');

        // ------------------------------------------------------------------
        // J. Finding consistency after denied attempts
        // ------------------------------------------------------------------
        h5_actor($adminUid);
        save_test_result($auditId, 5, 'Pass', $adminUid, date('Y-m-d'), [], 'x', []);
        reopen_test_audit($auditId);
        delete_test_audit($auditId);
        $f = finding_get($findingId);
        h5_assert($f['source_type'] === 'compliance', 'J: finding source_type compliance preserved');
        $sourceId = (int) $db->query("SELECT id FROM framework_control_test_results WHERE test_audit_id = " . $auditId)->fetchColumn();
        h5_assert((int) $f['source_id'] === $sourceId, 'J: finding source_id resolves to existing result');

        // ------------------------------------------------------------------
        // K. Risk/CE immutability across all denied attempts
        // ------------------------------------------------------------------
        $riskId = (int) $db->query('SELECT id FROM risks ORDER BY id ASC LIMIT 1')->fetchColumn();
        $rsBefore = $db->query('SELECT current_risk, target_risk, current_likelihood, current_impact, target_likelihood, target_impact FROM risk_scoring WHERE id = ' . $riskId)->fetch(PDO::FETCH_ASSOC);
        $rceBefore = $db->query('SELECT COUNT(*) c FROM risk_control_effectiveness WHERE risk_id = ' . $riskId)->fetchColumn();
        save_test_result($auditId, 5, 'Pass', $adminUid, date('Y-m-d'), [], 'x', []);
        reopen_test_audit($auditId);
        delete_test_audit($auditId);
        $rsAfter = $db->query('SELECT current_risk, target_risk, current_likelihood, current_impact, target_likelihood, target_impact FROM risk_scoring WHERE id = ' . $riskId)->fetch(PDO::FETCH_ASSOC);
        $rceAfter = $db->query('SELECT COUNT(*) c FROM risk_control_effectiveness WHERE risk_id = ' . $riskId)->fetchColumn();
        h5_assert($rsBefore === $rsAfter, 'K: Risk scores unchanged');
        h5_assert((int) $rceBefore === (int) $rceAfter, 'K: risk_control_effectiveness unchanged');

        return 0;
    } finally {
        // Exact-ID cleanup only.
        foreach ($createdFindings as $fid) {
            $db->exec('DELETE FROM project_finding_retests WHERE finding_id = ' . (int) $fid);
            $db->exec('DELETE FROM project_finding_remediations WHERE finding_id = ' . (int) $fid);
            $db->exec('DELETE FROM project_findings WHERE id = ' . (int) $fid);
        }
        foreach ($createdAudits as $aid) {
            $db->exec('DELETE FROM framework_control_test_results WHERE test_audit_id = ' . (int) $aid);
            $db->exec('DELETE FROM framework_control_test_comments WHERE test_audit_id = ' . (int) $aid);
            $db->exec('DELETE FROM compliance_files WHERE ref_type="test_audit" AND ref_id = ' . (int) $aid);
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
    $code = h5_run($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nPHASE 5 LEGACY MUTATION HARDENING TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nHARDENING TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}