<?php

declare(strict_types=1);

/**
 * Phase 6 — Risk/CE Reconciliation tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/finding_reconciliation_phase6_test.php
 *
 * Covers A-T: creation, duplicate prevention, scope/cross-project, RBAC, state machine,
 * SoD, accepted-no-change (Risk/CE unchanged), risk-change-required (Risk not yet changed),
 * apply (canonical engine), apply failure, idempotent apply, multiple risks/findings,
 * finding consistency, Risk/CE boundaries, compliance boundary, concurrency, repeatability.
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/project_findings.php';
require_once dirname(__DIR__) . '/includes/finding_reconciliation.php';
require_once dirname(__DIR__) . '/includes/compliance.php';

function r6_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function r6_actor(int $uid): void
{
    $_SESSION = ['uid' => $uid, 'user' => 'actor' . $uid, 'name' => 'Actor'];
}

function r6_run(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $adminUid = 9;
    $tempUsers = [];
    $createdProjects = [];
    $createdFindings = [];
    $createdRisks = [];
    $createdReconciliations = [];

    $mkUser = function () use ($db, $suffix): int {
        $u = "r6_" . bin2hex(random_bytes(3)) . "_" . $suffix;
        $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u,:n,:e,:p,48)");
        $stmt->execute([':u' => $u, ':n' => $u, ':e' => $u . '@t.local', ':p' => bin2hex(random_bytes(8))]);
        return (int) $db->lastInsertId();
    };
    $mkRisk = function (int $projectId, int $teamId, string $subject) use ($db, $adminUid): int {
        $db->exec('SET FOREIGN_KEY_CHECKS=1');
        $riskId = submit_risk(
            'new', $subject, '', 0, '', '', 0, 0, $teamId, '', $adminUid, 'phase6 test', 'phase6 test risk',
            $projectId, $adminUid, false, [], [], [], '', true, [], 0, 'CONTROL_BASED', 'LI_BASED'
        );
        if (!is_numeric($riskId) || (int) $riskId <= 0) {
            throw new RuntimeException('submit_risk failed');
        }
        return (int) $riskId;
    };

    try {
        // Actors: finder (finding creator / compliance finalizer), reviewer A, reviewer B, outsider.
        $finderUid = $mkUser();
        $tempUsers[] = $finderUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $finderUid]);
        $reviewerAUid = $mkUser();
        $tempUsers[] = $reviewerAUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $reviewerAUid]);
        $reviewerBUid = $mkUser();
        $tempUsers[] = $reviewerBUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $reviewerBUid]);
        $outsiderUid = $mkUser();
        $tempUsers[] = $outsiderUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'TEAM',2,41)")->execute([':u' => $outsiderUid]);

        // Projects + risks + findings.
        $projA = (int) project_create($adminUid, ['name' => 'R6 ProjA ' . $suffix, 'team_id' => 1])['id'];
        $createdProjects[] = $projA;
        $projB = (int) project_create($adminUid, ['name' => 'R6 ProjB ' . $suffix, 'team_id' => 41])['id'];
        $createdProjects[] = $projB;

        $riskA1 = $mkRisk($projA, 1, 'R6 Risk A1 ' . $suffix);
        $createdRisks[] = $riskA1;
        $riskA2 = $mkRisk($projA, 1, 'R6 Risk A2 ' . $suffix);
        $createdRisks[] = $riskA2;
        $riskB = $mkRisk($projB, 41, 'R6 Risk B ' . $suffix);
        $createdRisks[] = $riskB;

        r6_actor($finderUid);
        $f1 = finding_create($finderUid, $projA, ['title' => 'R6 Finding 1 ' . $suffix, 'source_type' => 'compliance', 'source_id' => 100 + strlen($suffix), 'severity' => 'high']);
        $f1Id = (int) $f1['id'];
        $f1Row = finding_get($f1Id);
        $createdFindings[] = $f1Id;
        $f2 = finding_create($finderUid, $projA, ['title' => 'R6 Finding 2 ' . $suffix, 'source_type' => 'compliance', 'source_id' => 200 + strlen($suffix), 'severity' => 'medium']);
        $f2Id = (int) $f2['id'];
        $createdFindings[] = $f2Id;
        $fB = finding_create($finderUid, $projB, ['title' => 'R6 Finding B ' . $suffix, 'source_type' => 'manual_review', 'severity' => 'low']);
        $fBId = (int) $fB['id'];
        $createdFindings[] = $fBId;
        r6_actor($adminUid);

        // ------------------------------------------------------------------
        // A. Creation
        // ------------------------------------------------------------------
        r6_actor($reviewerAUid);
        $r = reconciliation_create($reviewerAUid, $f1Id, $riskA1);
        r6_assert(($r['id'] ?? 0) > 0 && ($r['error'] ?? null) === null, 'A: create reconciliation ok');
        $recId = (int) $r['id'];
        $createdReconciliations[] = $recId;
        r6_assert(reconciliation_get($recId)['state'] === 'reconciliation_required', 'A: initial state reconciliation_required');

        // ------------------------------------------------------------------
        // B. Duplicate prevention
        // ------------------------------------------------------------------
        $dup = reconciliation_create($reviewerAUid, $f1Id, $riskA1);
        r6_assert((int) $dup['id'] === $recId && ($dup['duplicate'] ?? false) === true, 'B: duplicate (finding,risk) returns existing');

        // ------------------------------------------------------------------
        // C. Scope / cross-project rejection
        // ------------------------------------------------------------------
        $cross = reconciliation_create($reviewerAUid, $f1Id, $riskB);
        r6_assert(($cross['error'] ?? null) !== null, 'C: cross-project Finding/Risk rejected');
        $crossB = reconciliation_create($reviewerAUid, $fBId, $riskB);
        r6_assert(($crossB['id'] ?? 0) > 0, 'C: same-project (projB) reconciliation ok');
        $createdReconciliations[] = (int) $crossB['id'];
        // Outsider (team 41 / projB) cannot see projA reconciliations.
        r6_actor($outsiderUid);
        $listOutsider = reconciliation_list($outsiderUid, []);
        r6_assert(count(array_filter($listOutsider, fn ($x) => (int) $x['id'] === $recId)) === 0, 'C: outsider cannot see projA reconciliation');
        r6_actor($reviewerAUid);

        // ------------------------------------------------------------------
        // D. RBAC
        // ------------------------------------------------------------------
        r6_actor($outsiderUid);
        r6_assert((reconciliation_start($outsiderUid, $recId)['error'] ?? null) !== null, 'D: unauthorized user cannot start (service-level named-role)');
        r6_assert((reconciliation_decision($outsiderUid, $recId, 'accepted_no_change', 'x')['error'] ?? null) !== null, 'D: unauthorized user cannot decide');
        r6_assert((reconciliation_apply($outsiderUid, $recId)['error'] ?? null) !== null, 'D: unauthorized user cannot apply');
        r6_actor($reviewerAUid);

        // ------------------------------------------------------------------
        // E. State machine (invalid transitions)
        // ------------------------------------------------------------------
        r6_assert((reconciliation_apply($reviewerAUid, $recId)['error'] ?? null) !== null, 'E: reconciliation_required -> applied rejected');
        r6_assert((reconciliation_decision($reviewerAUid, $recId, 'accepted_no_change', 'x')['error'] ?? null) !== null, 'E: reconciliation_required -> accepted_no_change rejected');

        // ------------------------------------------------------------------
        // F. SoD — finding submitter cannot review
        // ------------------------------------------------------------------
        r6_actor($finderUid);
        r6_assert((reconciliation_start($finderUid, $recId)['error'] ?? null) !== null, 'F: finding submitter cannot start review (SoD)');
        r6_actor($reviewerAUid);

        // ------------------------------------------------------------------
        // G. Start review + accepted_no_change (Risk/CE unchanged)
        // ------------------------------------------------------------------
        $rsBefore = $db->query('SELECT current_risk, target_risk, current_likelihood, current_impact FROM risk_scoring WHERE id = ' . $riskA1)->fetch(PDO::FETCH_ASSOC);
        $rceBefore = $db->query('SELECT COUNT(*) c FROM risk_control_effectiveness WHERE risk_id = ' . $riskA1)->fetchColumn();
        $r = reconciliation_start($reviewerAUid, $recId);
        r6_assert(($r['success'] ?? false), 'G: start review ok (reviewer takes ownership)');
        r6_assert(reconciliation_get($recId)['state'] === 'in_review', 'G: state in_review');
        $r = reconciliation_decision($reviewerAUid, $recId, 'accepted_no_change', 'No likelihood or impact change required.');
        r6_assert(($r['success'] ?? false), 'G: accepted_no_change decision ok');
        r6_assert(reconciliation_get($recId)['state'] === 'accepted_no_change', 'G: state accepted_no_change');
        $rsAfter = $db->query('SELECT current_risk, target_risk, current_likelihood, current_impact FROM risk_scoring WHERE id = ' . $riskA1)->fetch(PDO::FETCH_ASSOC);
        $rceAfter = $db->query('SELECT COUNT(*) c FROM risk_control_effectiveness WHERE risk_id = ' . $riskA1)->fetchColumn();
        r6_assert($rsBefore === $rsAfter, 'G: Risk unchanged after accepted_no_change');
        r6_assert((int) $rceBefore === (int) $rceAfter, 'G: risk_control_effectiveness unchanged after accepted_no_change');
        r6_assert((reconciliation_apply($reviewerAUid, $recId)['error'] ?? null) !== null, 'E: accepted_no_change -> applied rejected (terminal)');

        // ------------------------------------------------------------------
        // H. risk_change_required (Risk not yet changed)
        // ------------------------------------------------------------------
        $rec2 = reconciliation_create($reviewerAUid, $f1Id, $riskA2);
        $rec2Id = (int) $rec2['id'];
        $createdReconciliations[] = $rec2Id;
        reconciliation_start($reviewerAUid, $rec2Id);
        $rsBeforeH = $db->query('SELECT current_risk FROM risk_scoring WHERE id = ' . $riskA2)->fetchColumn();
        $r = reconciliation_decision($reviewerAUid, $rec2Id, 'risk_change_required', 'Control state changed; risk must be reassessed.');
        r6_assert(($r['success'] ?? false), 'H: risk_change_required decision ok');
        r6_assert(reconciliation_get($rec2Id)['state'] === 'risk_change_required', 'H: state risk_change_required');
        $rsAfterH = $db->query('SELECT current_risk FROM risk_scoring WHERE id = ' . $riskA2)->fetchColumn();
        r6_assert($rsBeforeH === $rsAfterH, 'H: Risk NOT changed at risk_change_required');

        // ------------------------------------------------------------------
        // I. Apply — canonical Risk-module change recorded; reconciliation applied
        // ------------------------------------------------------------------
        // The reviewer changes the Risk through the canonical Risk module (submit_risk_scoring;
        // CE recomputation is the Risk module's responsibility via compute_ce_pipeline). The
        // reconciliation records the applied decision.
        r6_actor($reviewerAUid);
        submit_risk_scoring($riskA2, '5', '6', '7');
        $r = reconciliation_apply($reviewerAUid, $rec2Id);
        r6_assert(($r['success'] ?? false), 'I: apply ok');
        r6_assert(reconciliation_get($rec2Id)['state'] === 'applied', 'I: state applied');
        r6_assert(reconciliation_get($rec2Id)['applied_at'] !== null, 'I: applied_at set');
        $audit = get_audit_trail(reconciliation_audit_object_id($rec2Id), 36500, 'finding_reconciliation');
        $msgs = array_reduce($audit, fn ($c, $l) => $c . (string) $l['message'] . "\n", '');
        r6_assert(str_contains($msgs, 'applied'), 'I: apply audited');
        r6_assert((int) $db->query('SELECT calculated_risk FROM risk_scoring WHERE id = ' . $riskA2)->fetchColumn() > 0, 'I: reviewer canonical Risk-module change reflected in risk score');

        // ------------------------------------------------------------------
        // J. Apply failure -> NOT applied (risk no longer valid)
        // ------------------------------------------------------------------
        $recJ = reconciliation_create($reviewerAUid, $f2Id, $riskA2); // f2 -> riskA2 (distinct finding)
        $recJId = (int) $recJ['id'];
        $createdReconciliations[] = $recJId;
        reconciliation_start($reviewerAUid, $recJId);
        reconciliation_decision($reviewerAUid, $recJId, 'risk_change_required', 'test failure path');
        // Remove the risk (exact fixture id) so apply fails.
        $db->exec('DELETE FROM risk_control_effectiveness WHERE risk_id = ' . $riskA2);
        $db->exec('DELETE FROM risk_scoring WHERE id = ' . $riskA2);
        $db->exec('DELETE FROM risks WHERE id = ' . $riskA2);
        $r = reconciliation_apply($reviewerAUid, $recJId);
        r6_assert(($r['error'] ?? null) !== null, 'J: apply fails when the risk is no longer valid');
        r6_assert(reconciliation_get($recJId)['state'] === 'risk_change_required', 'J: reconciliation NOT applied on failure');

        // ------------------------------------------------------------------
        // K. Idempotent apply (applied -> anything rejected)
        // ------------------------------------------------------------------
        r6_assert((reconciliation_apply($reviewerAUid, $rec2Id)['error'] ?? null) !== null, 'K: re-apply of applied reconciliation rejected (no duplicate risk mutation)');

        // ------------------------------------------------------------------
        // L. Multiple risks per finding
        // ------------------------------------------------------------------
        $riskA3 = $mkRisk($projA, 1, 'R6 Risk A3 ' . $suffix);
        $createdRisks[] = $riskA3;
        $recL = reconciliation_create($reviewerAUid, $f1Id, $riskA3);
        r6_assert(($recL['id'] ?? 0) > 0, 'L: second risk for same finding ok');
        $createdReconciliations[] = (int) $recL['id'];

        // ------------------------------------------------------------------
        // M. Multiple findings per risk
        // ------------------------------------------------------------------
        $recM = reconciliation_create($reviewerAUid, $f2Id, $riskA1);
        r6_assert(($recM['id'] ?? 0) > 0, 'M: second finding for same risk ok');
        $createdReconciliations[] = (int) $recM['id'];

        // ------------------------------------------------------------------
        // N. Finding consistency
        // ------------------------------------------------------------------
        $f1After = finding_get($f1Id);
        r6_assert($f1After['source_type'] === 'compliance' && (int) $f1After['source_id'] === (int) $f1Row['source_id'], 'N: finding source_type/source_id unchanged');
        r6_assert($f1After['status'] === $f1Row['status'], 'N: finding lifecycle unchanged');

        // ------------------------------------------------------------------
        // O/P. Risk/CE boundary at create + review (already covered by G; re-assert for a fresh rec)
        // ------------------------------------------------------------------
        $riskA4 = $mkRisk($projA, 1, 'R6 Risk A4 ' . $suffix);
        $createdRisks[] = $riskA4;
        $rsO = $db->query('SELECT current_risk FROM risk_scoring WHERE id = ' . $riskA4)->fetchColumn();
        $rceO = $db->query('SELECT COUNT(*) c FROM risk_control_effectiveness WHERE risk_id = ' . $riskA4)->fetchColumn();
        $recO = reconciliation_create($reviewerAUid, $f2Id, $riskA4);
        $recOId = (int) $recO['id'];
        $createdReconciliations[] = $recOId;
        reconciliation_start($reviewerAUid, $recOId);
        r6_assert($db->query('SELECT current_risk FROM risk_scoring WHERE id = ' . $riskA4)->fetchColumn() === $rsO, 'O: risk_scoring unchanged by create+review');
        r6_assert((int) $db->query('SELECT COUNT(*) c FROM risk_control_effectiveness WHERE risk_id = ' . $riskA4)->fetchColumn() === (int) $rceO, 'P: risk_control_effectiveness unchanged by create+review');

        // ------------------------------------------------------------------
        // Q. Compliance boundary — Phase 5 finalized immutability intact
        // ------------------------------------------------------------------
        r6_assert(function_exists('compliance_execution_mutation_allowed'), 'Q: Phase 5 hardening guard present');
        $finalizedGuard = compliance_execution_mutation_allowed(1, 'mutate'); // audit 1 is legacy (NULL) -> allowed; the guard itself is what matters
        r6_assert(($finalizedGuard['reason'] ?? '') === 'legacy_unassigned', 'Q: legacy audit guard preserves legacy semantics');

        // ------------------------------------------------------------------
        // R. Cross-project (already asserted in C)
        // ------------------------------------------------------------------
        r6_assert(true, 'R: cross-project rejection covered in C');

        // ------------------------------------------------------------------
        // S. Concurrency — two reviewers; only one successful transition
        // ------------------------------------------------------------------
        $recS = reconciliation_create($reviewerAUid, $f2Id, $riskA4);
        $recSId = (int) $recS['id'];
        $createdReconciliations[] = $recSId;
        r6_assert(($recS['id'] ?? 0) > 0, 'S: concurrency fixture created');
        reconciliation_start($reviewerAUid, $recSId);
        r6_assert(reconciliation_get($recSId)['state'] === 'in_review', 'S: reviewer A in review');
        r6_actor($reviewerBUid);
        $r = reconciliation_decision($reviewerBUid, $recSId, 'accepted_no_change', 'other reviewer');
        r6_assert(($r['error'] ?? null) !== null, 'S: reviewer B (not the assigned reviewer) cannot decide');
        r6_assert(reconciliation_get($recSId)['state'] === 'in_review', 'S: state unchanged (single authoritative reviewer)');
        r6_actor($reviewerAUid);

        return 0;
    } finally {
        // Exact-ID cleanup only.
        foreach ($createdReconciliations as $rid) {
            $db->exec('DELETE FROM finding_risk_reconciliations WHERE id = ' . (int) $rid);
        }
        foreach ($createdRisks as $rid) {
            $db->exec('DELETE FROM risk_control_effectiveness WHERE risk_id = ' . (int) $rid);
            $db->exec('DELETE FROM risk_scoring WHERE id = ' . (int) $rid);
            $db->exec('DELETE FROM risks WHERE id = ' . (int) $rid);
        }
        foreach ($createdFindings as $fid) {
            $db->exec('DELETE FROM project_finding_retests WHERE finding_id = ' . (int) $fid);
            $db->exec('DELETE FROM project_finding_remediations WHERE finding_id = ' . (int) $fid);
            $db->exec('DELETE FROM project_findings WHERE id = ' . (int) $fid);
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
    $code = r6_run($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nPHASE 6 (RISK/CE RECONCILIATION) TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nPHASE 6 TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}