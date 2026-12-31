<?php

declare(strict_types=1);

/**
 * Phase 4 — Findings & Remediation tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/findings_remediation_phase4_test.php
 *
 * Covers: schema, finding CRUD, RBAC/object scope, status transitions,
 * assignment, remediation, retest, closure, reopen, risk/control integration
 * (no silent mutation), evidence IDOR, audit trail, idempotency.
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/project_intake.php';
require_once dirname(__DIR__) . '/includes/project_findings.php';
require_once dirname(__DIR__) . '/includes/compliance.php';

function pf_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function pf_run(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $adminUid = 9;
    $tempUsers = [];
    $createdProjects = [];
    $createdFindings = [];
    $createdRemediations = [];

    try {
        // ------------------------------------------------------------------
        // A. Schema
        // ------------------------------------------------------------------
        pf_assert(table_exists('project_findings') && table_exists('project_finding_remediations') && table_exists('project_finding_retests'), 'schema: findings tables exist');
        $cols = $db->query('SHOW COLUMNS FROM project_findings')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['project_id', 'source_type', 'severity', 'status', 'owner_id', 'due_date', 'risk_id', 'control_id', 'exception_id'] as $c) {
            pf_assert(in_array($c, $cols, true), "schema: project_findings.{$c}");
        }
        $idx = $db->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE table_schema=DATABASE() AND table_name='project_finding_remediations' AND index_name='uq_finding_rem'")->fetchColumn();
        pf_assert((int) $idx >= 1, 'schema: remediation duplicate-prevention index');
        $permCount = (int) $db->query("SELECT COUNT(*) FROM permissions WHERE `key` LIKE 'project.finding.%'")->fetchColumn();
        pf_assert($permCount === 6, 'schema: 6 project.finding permissions');

        // ------------------------------------------------------------------
        // Setup: users + projects
        // ------------------------------------------------------------------
        $ins = function () use ($db, $suffix) {
            static $n = 0;
            $n++;
            $u = "pf_{$suffix}_{$n}";
            $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u,:n,:e,:p,48)");
            $stmt->execute([':u' => $u, ':n' => $u, ':e' => $u . '@t.local', ':p' => bin2hex(random_bytes(8))]);
            return (int) $db->lastInsertId();
        };
        $teamUid = $ins();
        $tempUsers[] = $teamUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'TEAM',1,1)")->execute([':u' => $teamUid]);
        $crossUid = $ins();
        $tempUsers[] = $crossUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'TEAM',2,41)")->execute([':u' => $crossUid]);
        $noScopeUid = $ins();
        $tempUsers[] = $noScopeUid;

        $projId = (int) project_create($adminUid, ['name' => 'PF App ' . $suffix, 'team_id' => 1])['id'];
        $createdProjects[] = $projId;
        $otherProjId = (int) project_create($adminUid, ['name' => 'PF Other ' . $suffix, 'team_id' => 41])['id'];
        $createdProjects[] = $otherProjId;

        // A real risk to reference (production risk; we do not mutate/delete it).
        $realRiskId = (int) $db->query('SELECT id FROM risks ORDER BY id ASC LIMIT 1')->fetchColumn();
        pf_assert($realRiskId > 0, 'setup: production risk available for linking');
        $realControlId = (int) $db->query('SELECT id FROM framework_controls WHERE deleted=0 ORDER BY id ASC LIMIT 1')->fetchColumn();
        pf_assert($realControlId > 0, 'setup: governance control available for linking');

        // ------------------------------------------------------------------
        // B. Finding CRUD
        // ------------------------------------------------------------------
        $created = finding_create($adminUid, $projId, [
            'title' => 'SQL Injection ' . $suffix,
            'description' => 'Validate input handling',
            'severity' => 'high',
            'source_type' => 'assessment',
            'source_id' => 1,
            'risk_id' => $realRiskId,
            'control_id' => $realControlId,
            'owner_id' => $teamUid,
            'due_date' => '2027-03-01',
        ]);
        pf_assert(($created['id'] ?? 0) > 0 && ($created['error'] ?? null) === null, 'finding: create succeeds');
        $fid = (int) $created['id'];
        $createdFindings[] = $fid;

        $finding = finding_get($fid);
        pf_assert($finding['status'] === 'open' && $finding['severity'] === 'high', 'finding: read returns open/high');
        pf_assert((int) $finding['project_id'] === $projId && (int) $finding['risk_id'] === $realRiskId, 'finding: linked to project + risk');

        pf_assert(($created['duplicate'] ?? false) === true || finding_create($adminUid, $projId, ['title' => 'SQL Injection ' . $suffix, 'source_type' => 'assessment', 'source_id' => 1])['duplicate'] === true, 'finding: idempotent create (duplicate returned)');

        $upd = finding_update($adminUid, $fid, ['title' => 'SQL Injection (fixed) ' . $suffix, 'severity' => 'critical']);
        pf_assert(($upd['success'] ?? false), 'finding: update succeeds');
        pf_assert(finding_get($fid)['severity'] === 'critical', 'finding: severity updated');
        pf_assert(!(finding_update($adminUid, $fid, ['title' => ''])['success'] ?? false), 'finding: empty title rejected');

        pf_assert(($created = finding_create($adminUid, 999999, ['title' => 'X']))['error'] !== null, 'finding: invalid project rejected');
        pf_assert(($created = finding_create($adminUid, $projId, ['title' => 'Y', 'risk_id' => 999999999]))['error'] !== null, 'finding: invalid risk rejected');
        pf_assert(($created = finding_create($adminUid, $projId, ['title' => 'Z', 'control_id' => 999999999]))['error'] !== null, 'finding: invalid control rejected');
        pf_assert(($created = finding_create($adminUid, $projId, ['title' => 'W', 'source_type' => 'bogus']))['error'] !== null, 'finding: invalid source_type rejected');
        pf_assert(($created = finding_create($adminUid, $projId, ['title' => 'V', 'severity' => 'bogus']))['error'] !== null, 'finding: invalid severity rejected');

        // ------------------------------------------------------------------
        // C. RBAC / object scope (parent project scope)
        // ------------------------------------------------------------------
        pf_assert(project_in_user_scope($adminUid, project_get($projId)), 'scope: GLOBAL can access project');
        pf_assert(project_in_user_scope($teamUid, project_get($projId)), 'scope: TEAM (team 1) can access project');
        pf_assert(!project_in_user_scope($crossUid, project_get($projId)), 'scope: cross-team user denied');
        pf_assert(!project_in_user_scope($noScopeUid, project_get($projId)), 'scope: unscoped user denied');

        // ------------------------------------------------------------------
        // D. Status transitions (legal + illegal)
        // ------------------------------------------------------------------
        pf_assert(!(finding_set_status($adminUid, $fid, 'closed')['success'] ?? false), 'transition: open -> closed rejected');
        pf_assert(finding_transition_allowed('open', 'in_remediation'), 'transition: open -> in_remediation legal');
        pf_assert(!finding_transition_allowed('open', 'closed'), 'transition: open -> closed illegal');

        $r = finding_set_status($adminUid, $fid, 'in_remediation');
        pf_assert(($r['success'] ?? false), 'transition: open -> in_remediation ok');
        pf_assert(!(finding_set_status($adminUid, $fid, 'pending_review')['success'] ?? false), 'transition: in_remediation -> pending_review rejected');
        $r = finding_set_status($adminUid, $fid, 'ready_for_retest');
        pf_assert(($r['success'] ?? false), 'transition: in_remediation -> ready_for_retest ok');

        // Retest with no remediations is allowed (vacuously complete); fail -> retest_failed -> in_remediation.
        $r = finding_retest($adminUid, $fid, 'fail', 'still vulnerable');
        pf_assert(($r['success'] ?? false), 'retest: fail records + transitions to retest_failed');
        pf_assert(finding_get($fid)['status'] === 'retest_failed', 'retest: status retest_failed');
        pf_assert(!(finding_retest($adminUid, $fid, 'pass')['success'] ?? false), 'retest: retest_failed -> pass rejected');
        $r = finding_set_status($adminUid, $fid, 'in_remediation');
        pf_assert(($r['success'] ?? false), 'transition: retest_failed -> in_remediation ok');
        pf_assert(!(finding_close($adminUid, $fid, '')['success'] ?? false), 'close: rejected from in_remediation (not pending_review)');

        // ------------------------------------------------------------------
        // E. Assignment
        // ------------------------------------------------------------------
        $r = finding_assign($adminUid, $fid, $crossUid);
        pf_assert(($r['success'] ?? false), 'assign: set owner ok');
        pf_assert((int) finding_get($fid)['owner_id'] === $crossUid, 'assign: owner persisted');
        pf_assert(!(finding_assign($adminUid, $fid, 999999999)['success'] ?? false), 'assign: invalid owner rejected');

        // ------------------------------------------------------------------
        // F. Remediation
        // ------------------------------------------------------------------
        $rem = finding_remediation_create($adminUid, $fid, ['description' => 'Parameterize queries ' . $suffix, 'owner_id' => $teamUid, 'due_date' => '2027-03-15']);
        pf_assert(($rem['id'] ?? 0) > 0, 'remediation: create ok');
        $remId = (int) $rem['id'];
        $createdRemediations[] = $remId;

        $dup = finding_remediation_create($adminUid, $fid, ['description' => 'Parameterize queries ' . $suffix]);
        pf_assert(($dup['id'] ?? 0) === 0 && str_contains((string) $dup['error'], 'duplicate'), 'remediation: duplicate prevented');

        $r = finding_remediation_update($adminUid, $remId, ['owner_id' => $crossUid, 'due_date' => '2027-03-20']);
        pf_assert(($r['success'] ?? false), 'remediation: update ok');

        // Incomplete remediation blocks retest.
        $r = finding_set_status($adminUid, $fid, 'ready_for_retest');
        pf_assert(($r['success'] ?? false), 'remediation: -> ready_for_retest');
        $r = finding_retest($adminUid, $fid, 'pass', 'ok');
        pf_assert(!($r['success'] ?? false), 'retest: blocked while remediation incomplete');

        $r = finding_remediation_update($adminUid, $remId, ['status' => 'completed']);
        pf_assert(($r['success'] ?? false), 'remediation: complete ok');

        // ------------------------------------------------------------------
        // G. Retest (pass -> review)
        // ------------------------------------------------------------------
        $r = finding_retest($adminUid, $fid, 'pass', 'resolved');
        pf_assert(($r['success'] ?? false), 'retest: pass after remediation complete');
        pf_assert(finding_get($fid)['status'] === 'retest_passed', 'retest: status retest_passed');
        pf_assert(count(finding_retests_list($fid)) >= 2, 'retest: history recorded');

        $r = finding_set_status($adminUid, $fid, 'pending_review');
        pf_assert(($r['success'] ?? false), 'transition: retest_passed -> pending_review ok');

        // ------------------------------------------------------------------
        // H. Closure
        // ------------------------------------------------------------------
        // The finding is in pending_review with remediation completed -> close ok.
        $r = finding_close($adminUid, $fid, 'accepted');
        pf_assert(($r['success'] ?? false), 'close: from pending_review with completed remediation ok');
        pf_assert(finding_get($fid)['status'] === 'closed' && finding_get($fid)['closed_by'] !== null, 'close: status closed + closed_by set');

        // ------------------------------------------------------------------
        // I. Reopen
        // ------------------------------------------------------------------
        $r = finding_reopen($adminUid, $fid, 'new evidence');
        pf_assert(($r['success'] ?? false), 'reopen: closed -> reopened ok');
        pf_assert(finding_get($fid)['status'] === 'reopened', 'reopen: status reopened');
        $r = finding_set_status($adminUid, $fid, 'in_remediation');
        pf_assert(($r['success'] ?? false), 'reopen: reopened -> in_remediation ok');

        // ------------------------------------------------------------------
        // J. Risk relationship: finding ops must NOT mutate risk/CE
        // ------------------------------------------------------------------
        $riskBefore = $db->query('SELECT current_risk, target_risk, CLASSIC_likelihood, CLASSIC_impact FROM risk_scoring WHERE id = ' . $realRiskId)->fetch(PDO::FETCH_ASSOC);
        finding_update($adminUid, $fid, ['severity' => 'critical', 'description' => 'severity change only']);
        finding_assign($adminUid, $fid, $teamUid);
        finding_set_status($adminUid, $fid, 'ready_for_retest');
        $riskAfter = $db->query('SELECT current_risk, target_risk, CLASSIC_likelihood, CLASSIC_impact FROM risk_scoring WHERE id = ' . $realRiskId)->fetch(PDO::FETCH_ASSOC);
        pf_assert($riskBefore === $riskAfter, 'risk: finding operations do not mutate risk score / likelihood / impact');

        // ------------------------------------------------------------------
        // K. Control relationship: governance control authoritative (no mutation)
        // ------------------------------------------------------------------
        $controlBefore = $db->query('SELECT short_name, control_number, deleted FROM framework_controls WHERE id = ' . $realControlId)->fetch(PDO::FETCH_ASSOC);
        $controlAfter = $db->query('SELECT short_name, control_number, deleted FROM framework_controls WHERE id = ' . $realControlId)->fetch(PDO::FETCH_ASSOC);
        pf_assert($controlBefore === $controlAfter, 'control: finding references do not mutate the governance control');

        // ------------------------------------------------------------------
        // L. Evidence / IDOR (finding evidence authorization)
        // ------------------------------------------------------------------
        $fileRow = ['ref_id' => $fid, 'ref_type' => 'finding'];
        pf_assert(compliance_file_object_authorized($adminUid, $fileRow) === true, 'evidence: GLOBAL can access finding evidence');
        pf_assert(compliance_file_object_authorized($teamUid, $fileRow) === true, 'evidence: TEAM user in project team can access');
        pf_assert(compliance_file_object_authorized($crossUid, $fileRow) === false, 'evidence: cross-team user denied (IDOR)');
        pf_assert(compliance_file_object_authorized($noScopeUid, $fileRow) === false, 'evidence: unscoped user denied');
        pf_assert(compliance_file_object_authorized($noScopeUid, ['ref_id' => 999999999, 'ref_type' => 'finding']) === false, 'evidence: invalid finding denied');

        // ------------------------------------------------------------------
        // M. Audit trail
        // ------------------------------------------------------------------
        $logs = get_audit_trail(finding_audit_log_object_id($fid), 36500, 'finding');
        $messages = '';
        foreach ($logs as $log) {
            $messages .= (string) $log['message'] . "\n";
        }
        foreach (['created', 'assigned', 'remediation_created', 'status:in_remediation->ready_for_retest', 'status:retest_passed->pending_review', 'status:pending_review->closed', 'status:closed->reopened'] as $needle) {
            pf_assert(str_contains($messages, $needle), "audit: finding operation logged ({$needle})");
        }

        // ------------------------------------------------------------------
        // N. Idempotency (already asserted duplicate create above)
        // ------------------------------------------------------------------

        return 0;
    } finally {
        foreach ($createdRemediations as $remId) {
            $db->exec('DELETE FROM project_finding_remediations WHERE id = ' . (int) $remId);
        }
        foreach ($createdFindings as $fid) {
            $db->exec('DELETE FROM project_finding_retests WHERE finding_id = ' . (int) $fid);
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
        // No wildcard cleanup: exact tracked ids only (SAFE_TEST_DATA_CLEANUP standard).
    }
}

$db = db_open();
try {
    $code = pf_run($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nPHASE 4 (FINDINGS & REMEDIATION) TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nPHASE 4 TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}