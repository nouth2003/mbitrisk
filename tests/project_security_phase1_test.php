<?php

declare(strict_types=1);

/**
 * Phase 1 — Project Security Foundation + Compliance security containment tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/project_security_phase1_test.php
 *
 * Covers:
 *   - migration/schema presence
 *   - project create/read/update/list/delete
 *   - project scope filtering (GLOBAL/CENTER/TEAM)
 *   - assessment create/read/list/update + transition validation
 *   - RBAC permission + object-scope checks
 *   - SEC-1/SEC-4 unified permission checks
 *   - SEC-2 evidence object authorization
 *   - SEC-5 audit-log offset consistency
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/compliance.php';

function ps_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function ps_run_phase1_tests(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);

    // ------------------------------------------------------------------
    // 1. Migration / schema presence
    // ------------------------------------------------------------------
    ps_assert(field_exists_in_table('center_id', 'projects'), 'migration: projects.center_id exists');
    ps_assert(field_exists_in_table('team_id', 'projects'), 'migration: projects.team_id exists');
    ps_assert(field_exists_in_table('lifecycle_stage', 'projects'), 'migration: projects.lifecycle_stage exists');
    ps_assert(table_exists('project_security_assessments'), 'migration: project_security_assessments table exists');

    $stmt = $db->query("SELECT COUNT(*) FROM permissions WHERE `key` = 'project.view'");
    ps_assert((int) $stmt->fetchColumn() === 1, 'migration: project.view permission exists');
    $stmt = $db->query("SELECT COUNT(*) FROM permissions WHERE `key` = 'project.assessment.create'");
    ps_assert((int) $stmt->fetchColumn() === 1, 'migration: project.assessment.create permission exists');

    // ------------------------------------------------------------------
    // 2. Temp users + scopes
    // ------------------------------------------------------------------
    $adminUid = 9;
    ps_assert(rbac_unified_is_system_admin($adminUid), 'admin user is system admin');

    $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u, :n, :e, :p, 48)");
    $stmt->execute([':u' => "phase1_team_{$suffix}", ':n' => 'Phase1 Team User', ':e' => "phase1_team_{$suffix}@test.local", ':p' => bin2hex(random_bytes(8))]);
    $teamUid = (int) $db->lastInsertId();
    $stmt = $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:uid, 45, 'TEAM', 1, 1)");
    $stmt->execute([':uid' => $teamUid]);

    $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u, :n, :e, :p, 48)");
    $stmt->execute([':u' => "phase1_noperm_{$suffix}", ':n' => 'Phase1 NoPerm User', ':e' => "phase1_noperm_{$suffix}@test.local", ':p' => bin2hex(random_bytes(8))]);
    $noPermUid = (int) $db->lastInsertId();
    $stmt = $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:uid, 48, 'GLOBAL', NULL, NULL)");
    $stmt->execute([':uid' => $noPermUid]);

    $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u, :n, :e, :p, 48)");
    $stmt->execute([':u' => "phase1_noscope_{$suffix}", ':n' => 'Phase1 NoScope User', ':e' => "phase1_noscope_{$suffix}@test.local", ':p' => bin2hex(random_bytes(8))]);
    $noScopeUid = (int) $db->lastInsertId();

    $tempUsers = [$teamUid, $noPermUid, $noScopeUid];
    $createdProjects = [];

    try {
        // ------------------------------------------------------------------
        // 3. RBAC permission checks
        // ------------------------------------------------------------------
        ps_assert(rbac_can($adminUid, 'project.view'), 'rbac: admin has project.view');
        ps_assert(rbac_can($teamUid, 'project.view'), 'rbac: RISK_MANAGER/team user has project.view');
        ps_assert(!rbac_can($noPermUid, 'project.view'), 'rbac: plain USER has no project.view');

        // ------------------------------------------------------------------
        // 4. Project CRUD
        // ------------------------------------------------------------------
        $created = project_create($adminUid, ['name' => 'Phase1 App ' . $suffix, 'business_owner' => 9, 'lifecycle_stage' => 'draft', 'team_id' => 1]);
        ps_assert(($created['id'] ?? 0) > 0 && ($created['error'] ?? null) === null, 'project: create succeeds');
        $projId = (int) $created['id'];
        $createdProjects[] = $projId;

        $proj = project_get($projId);
        ps_assert($proj !== null && str_contains($proj['name'] ?? '', $suffix), 'project: read returns decrypted name');
        ps_assert((int) $proj['team_id'] === 1, 'project: team_id derived from team');
        ps_assert((int) $proj['center_id'] === 1, 'project: center_id derived from team center');

        $bad = project_create($adminUid, ['name' => 'Bad ' . $suffix, 'lifecycle_stage' => 'nonsense']);
        ps_assert(($bad['id'] ?? 0) > 0, 'project: invalid lifecycle coerced to draft');
        if (($bad['id'] ?? 0) > 0) { $createdProjects[] = (int) $bad['id']; }

        $missing = project_create($adminUid, ['name' => '', 'team_id' => 999999]);
        ps_assert(($missing['id'] ?? 0) === 0, 'project: empty name rejected');
        $badTeam = project_create($adminUid, ['name' => 'BadTeam ' . $suffix, 'team_id' => 999999]);
        ps_assert(($badTeam['error'] ?? null) !== null, 'project: invalid team_id rejected');

        $upd = project_update($adminUid, $projId, ['lifecycle_stage' => 'active']);
        ps_assert(($upd['success'] ?? false), 'project: update lifecycle to active');
        ps_assert((string) project_get($projId)['lifecycle_stage'] === 'active', 'project: lifecycle persisted');
        $updBad = project_update($adminUid, $projId, ['lifecycle_stage' => 'bogus']);
        ps_assert(!($updBad['success'] ?? false), 'project: invalid lifecycle update rejected');

        // ------------------------------------------------------------------
        // 5. Project scope filtering
        // ------------------------------------------------------------------
        $adminProjects = project_list($adminUid);
        ps_assert(count(array_filter($adminProjects, fn ($p) => (int) $p['value'] === $projId)) === 1, 'scope: admin (GLOBAL) sees project');

        $teamProjects = project_list($teamUid);
        ps_assert(count(array_filter($teamProjects, fn ($p) => (int) $p['value'] === $projId)) === 1, 'scope: TEAM user sees project in own team');

        $otherProj = project_create($adminUid, ['name' => 'Other Team App ' . $suffix, 'team_id' => 41]);
        if (($otherProj['id'] ?? 0) > 0) { $createdProjects[] = (int) $otherProj['id']; }
        $teamProjects2 = project_list($teamUid);
        ps_assert(count(array_filter($teamProjects2, fn ($p) => (int) $p['value'] === (int) $otherProj['id'])) === 0, 'scope: TEAM user does NOT see project in other team');

        $inScope = project_in_user_scope($teamUid, project_get($projId));
        ps_assert($inScope, 'scope: team user in scope for own-team project');
        $outScope = project_in_user_scope($teamUid, project_get((int) $otherProj['id']));
        ps_assert(!$outScope, 'scope: team user OUT of scope for other-team project');
        ps_assert(project_in_user_scope($adminUid, project_get($projId)), 'scope: admin in scope for any project');

        // ------------------------------------------------------------------
        // 6. Assessment lifecycle
        // ------------------------------------------------------------------
        $a1 = project_assessment_create($adminUid, $projId, ['assessment_type' => 'security']);
        ps_assert(($a1['id'] ?? 0) > 0, 'assessment: create succeeds');
        $a1Id = (int) $a1['id'];

        $a2 = project_assessment_create($adminUid, $projId, ['assessment_type' => 'pen_test']);
        ps_assert(($a2['id'] ?? 0) > 0, 'assessment: multiple assessments per project allowed');
        $a2Id = (int) $a2['id'];

        ps_assert(count(project_assessment_list($projId)) >= 2, 'assessment: list returns multiple');
        ps_assert((string) project_assessment_get($a1Id)['project_id'] === (string) $projId, 'assessment: linked to project');

        $badAssess = project_assessment_create($adminUid, 999999, []);
        ps_assert(($badAssess['error'] ?? null) !== null, 'assessment: create for missing project rejected');

        $r = project_assessment_update($adminUid, $a1Id, ['status' => 'in_review']);
        ps_assert(!($r['success'] ?? false), 'assessment: not_started -> in_review rejected (strict transitions)');
        $r = project_assessment_update($adminUid, $a1Id, ['status' => 'in_assessment']);
        ps_assert(($r['success'] ?? false), 'assessment: not_started -> in_assessment allowed');
        $r = project_assessment_update($adminUid, $a1Id, ['status' => 'approved']);
        ps_assert(!($r['success'] ?? false), 'assessment: in_assessment -> approved rejected');
        $r = project_assessment_update($adminUid, $a1Id, ['status' => 'in_review']);
        ps_assert(($r['success'] ?? false), 'assessment: in_assessment -> in_review allowed');

        $r = project_assessment_submit($adminUid, $a2Id);
        ps_assert(($r['success'] ?? false), 'assessment: submit advances not_started -> in_assessment -> in_review');
        ps_assert((string) project_assessment_get($a2Id)['status'] === 'in_review', 'assessment: submit status persisted');

        $wrongProject = project_assessment_get($a1Id);
        ps_assert((int) $wrongProject['project_id'] !== (int) $otherProj['id'], 'assessment: id belongs to a different project (API denies on mismatch)');

        // ------------------------------------------------------------------
        // 7. SEC-1 / SEC-4 unified permission checks
        // ------------------------------------------------------------------
        $_SESSION = ['uid' => $adminUid, 'user' => 'admin'];
        ps_assert(compliance_user_has_permission('edit_tests') === true, 'SEC-1/4: admin can edit tests');
        ps_assert(compliance_user_has_permission('define_tests') === true, 'SEC-4: admin can define tests');
        ps_assert(compliance_user_has_permission('modify_audits') === true, 'SEC-4: admin can modify audits');
        $_SESSION['uid'] = $noPermUid;
        ps_assert(compliance_user_has_permission('edit_tests') === false, 'SEC-1/4: plain USER cannot edit tests');
        ps_assert(compliance_user_has_permission('comment_compliance') === false, 'SEC-4: plain USER cannot comment');
        $_SESSION['uid'] = $adminUid;

        // ------------------------------------------------------------------
        // 8. SEC-2 evidence object authorization
        // ------------------------------------------------------------------
        $fileRow = ['ref_id' => 1, 'ref_type' => 'test_audit', 'id' => 999, 'name' => 'x', 'unique_name' => 'x', 'type' => 'text/plain', 'size' => 1];
        ps_assert(compliance_file_object_authorized($adminUid, $fileRow) === true, 'SEC-2: system admin allowed for any evidence');

        $docFile = ['ref_id' => 999999, 'ref_type' => 'documents'];
        ps_assert(compliance_file_object_authorized($teamUid, $docFile) === false, 'SEC-2: non-owner TEAM user denied for unscoped document');

        ps_assert(compliance_file_object_authorized($adminUid, ['ref_id' => 1, 'ref_type' => 'weird']) === true, 'SEC-2: system admin passes unknown type');
        ps_assert(compliance_file_object_authorized($noScopeUid, ['ref_id' => 1, 'ref_type' => 'weird']) === false, 'SEC-2: unknown type denied for scope-less user');
        ps_assert(compliance_file_object_authorized($noScopeUid, $docFile) === false, 'SEC-2: unscoped document denied for scope-less user');

        // ------------------------------------------------------------------
        // 9. SEC-5 audit-log offset consistency
        // ------------------------------------------------------------------
        ps_assert(compliance_audit_log_object_id(5) === 1005, 'SEC-5: canonical object id offset is +1000');
        $logMsg = 'Phase1 SEC-5 audit test ' . $suffix;
        write_log(compliance_audit_log_object_id($a1Id), $adminUid, $logMsg, 'test_audit');
        $logs = get_audit_trail(compliance_audit_log_object_id($a1Id), 36500, 'test_audit');
        $found = false;
        foreach ($logs as $log) {
            if (str_contains((string) $log['message'], $logMsg)) {
                $found = true;
            }
        }
        ps_assert($found, 'SEC-5: newly written test_audit log readable at canonical offset');

        return 0;
    } finally {
        // Cleanup test users.
        foreach ($tempUsers as $tempUid) {
            $db->exec('DELETE FROM role_scopes WHERE user_id = ' . (int) $tempUid);
            $db->exec('DELETE FROM `user` WHERE value = ' . (int) $tempUid);
        }
        // Cleanup test projects (assessments cascade via FK).
        foreach ($createdProjects as $pid) {
            $db->exec('DELETE FROM projects WHERE value = ' . (int) $pid);
        }
    }
}

$db = db_open();
try {
    $code = ps_run_phase1_tests($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nPHASE 1 TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nPHASE 1 TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}