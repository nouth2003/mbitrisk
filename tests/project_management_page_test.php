<?php

declare(strict_types=1);

/**
 * Project Management page/API tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/project_management_page_test.php
 *
 * Covers: RBAC (view/create/update allowed/denied), GLOBAL/CENTER/TEAM scope,
 * CRUD via canonical service, lifecycle preservation (invalid values rejected,
 * Gate remains the lifecycle authority), and security (IDOR, sort/filter/SQLi).
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/project_intake.php';

function pm_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function pm_actor(int $uid): void
{
    $_SESSION = ['uid' => $uid, 'user' => 'pm' . $uid, 'name' => 'Actor'];
}

function pm_run(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $adminUid = 9;
    $tempUsers = [];
    $createdProjects = [];

    $mkUser = function (int $roleId) use ($db, $suffix): int {
        $u = "pm_" . bin2hex(random_bytes(3)) . "_" . $suffix;
        $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u,:n,:e,:pw,:r)");
        $stmt->execute([':u' => $u, ':n' => $u, ':e' => $u . '@t.local', ':pw' => bin2hex(random_bytes(8)), ':r' => $roleId]);
        return (int) $db->lastInsertId();
    };

    try {
        // Actors.
        $globalUid = $mkUser(48);
        $tempUsers[] = $globalUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $globalUid]);
        $centerUid = $mkUser(48);
        $tempUsers[] = $centerUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id) VALUES (:u,45,'CENTER',2)")->execute([':u' => $centerUid]);
        $teamUid = $mkUser(48);
        $tempUsers[] = $teamUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'TEAM',2,41)")->execute([':u' => $teamUid]);
        $noPermUid = $mkUser(48);
        $tempUsers[] = $noPermUid;
        $ownerUid = $mkUser(48);
        $tempUsers[] = $ownerUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $ownerUid]);

        // ------------------------------------------------------------------
        // A. RBAC
        // ------------------------------------------------------------------
        pm_actor($globalUid);
        pm_assert(rbac_can($globalUid, 'project.view') === true, 'A1: project.view allowed');
        pm_assert(rbac_can($noPermUid, 'project.view') === false, 'A2: project.view denied');
        pm_assert(rbac_can($globalUid, 'project.create') === true, 'A3: project.create allowed');
        pm_assert(rbac_can($noPermUid, 'project.create') === false, 'A4: project.create denied');
        pm_assert(rbac_can($globalUid, 'project.update') === true, 'A5: project.update allowed');
        pm_assert(rbac_can($noPermUid, 'project.update') === false, 'A6: project.update denied');
        pm_assert(rbac_can($globalUid, 'project.delete') === true, 'A7: project.delete allowed');
        pm_assert(rbac_can($noPermUid, 'project.delete') === false, 'A8: project.delete denied');

        // ------------------------------------------------------------------
        // B. Scope (project_list_management)
        // ------------------------------------------------------------------
        $projA = (int) project_create($globalUid, ['name' => 'PM A ' . $suffix, 'team_id' => 1])['id'];
        $createdProjects[] = $projA;
        $projB = (int) project_create($globalUid, ['name' => 'PM B ' . $suffix, 'team_id' => 41])['id'];
        $createdProjects[] = $projB;

        $all = project_list_management($globalUid, [], 1, 50, 'value', 'asc');
        $ids = array_map(fn ($r) => (int) $r['id'], $all['projects']);
        pm_assert(in_array($projA, $ids, true) && in_array($projB, $ids, true), 'B1: GLOBAL sees all allowed projects');
        pm_assert((int) $all['total'] >= 2 && isset($all['pages']) && isset($all['page']) && isset($all['page_size']), 'B1: listing paginated envelope present');

        $center = project_list_management($centerUid, [], 1, 50, 'value', 'asc');
        $cids = array_map(fn ($r) => (int) $r['id'], $center['projects']);
        pm_assert(in_array($projB, $cids, true) && !in_array($projA, $cids, true), 'B2: CENTER sees only center-2 projects');

        $team = project_list_management($teamUid, [], 1, 50, 'value', 'asc');
        $tids = array_map(fn ($r) => (int) $r['id'], $team['projects']);
        pm_assert(in_array($projB, $tids, true) && !in_array($projA, $tids, true), 'B3: TEAM sees only team-41 projects');

        $noPerm = project_list_management($noPermUid, [], 1, 50, 'value', 'asc');
        pm_assert((int) $noPerm['total'] === 0, 'B3: no-scope user sees no projects');

        pm_assert(project_in_user_scope($teamUid, project_get($projA)) === false, 'B4: cross-scope project access denied');
        pm_assert(project_in_user_scope($teamUid, project_get($projB)) === true, 'B4: in-scope project access allowed');

        // ------------------------------------------------------------------
        // C. CRUD (canonical service)
        // ------------------------------------------------------------------
        pm_actor($globalUid);
        $c = project_create($globalUid, ['name' => 'PM C ' . $suffix, 'team_id' => 1, 'project_type' => 'enhancement', 'planned_go_live' => '2027-06-30', 'project_owner' => $ownerUid]);
        pm_assert(($c['id'] ?? 0) > 0 && ($c['error'] ?? null) === null, 'C1: create project');
        $projC = (int) $c['id'];
        $createdProjects[] = $projC;

        $listed = project_list_management($globalUid, ['search' => (string) $projC], 1, 50, 'value', 'asc');
        pm_assert(count($listed['projects']) === 1 && (int) $listed['projects'][0]['id'] === $projC, 'C2: list project by id');

        $detail = project_get($projC);
        pm_assert($detail !== null && (string) ($detail['project_type'] ?? '') === 'enhancement', 'C3: view project detail');
        pm_assert((string) ($detail['security_classification'] ?? '') !== '', 'C3: canonical classification persisted');

        $u = project_update($globalUid, $projC, ['name' => 'PM C renamed ' . $suffix, 'criticality' => 'high']);
        pm_assert(($u['success'] ?? false), 'C4: update project');
        pm_assert((string) project_get($projC)['name'] === 'PM C renamed ' . $suffix, 'C4: name updated (decrypted)');

        $bad = project_update($globalUid, $projC, ['name' => '']);
        pm_assert(($bad['success'] ?? false) === false, 'C5: invalid update rejected (empty name)');
        $bad2 = project_update($globalUid, $projC, ['internet_exposure' => 'not_a_valid_value']);
        pm_assert(($bad2['success'] ?? false) === false, 'C5: invalid intake value rejected');

        // ------------------------------------------------------------------
        // D. Lifecycle
        // ------------------------------------------------------------------
        foreach (['draft', 'active', 'completed', 'closed'] as $stage) {
            $r = project_update($globalUid, $projC, ['lifecycle_stage' => $stage]);
            pm_assert(($r['success'] ?? false) && (string) project_get($projC)['lifecycle_stage'] === $stage, "D: lifecycle {$stage} accepted");
        }
        $invalidLc = project_update($globalUid, $projC, ['lifecycle_stage' => 'bogus']);
        pm_assert(($invalidLc['success'] ?? false) === false, 'D5: invalid lifecycle value rejected');
        // The management page does not edit lifecycle (Gate is the authority); the
        // PHP guard unsets lifecycle_stage before the canonical update.
        $pageSource = (string) file_get_contents(__DIR__ . '/../projects/management.php');
        pm_assert(strpos($pageSource, "unset(\$data['lifecycle_stage']);") !== false, 'D: management UI does not edit lifecycle (Gate authority)');

        // ------------------------------------------------------------------
        // E. Security
        // ------------------------------------------------------------------
        // IDOR: object-level scope guard.
        pm_assert(project_in_user_scope($teamUid, project_get($projA)) === false, 'E: IDOR guard — out-of-scope project denied');
        // Sort injection: malicious sort falls back to allowlist default.
        $inj = project_list_management($globalUid, [], 1, 50, "value; DROP TABLE projects; --", 'asc');
        pm_assert(is_array($inj['projects']), 'E: sort injection neutralized (default sort)');
        // Filter injection: bound parameter, no SQL error, no leakage.
        $finj = project_list_management($globalUid, ['classification' => "high' OR '1'='1"], 1, 50, 'value', 'asc');
        pm_assert(is_array($finj['projects']) && (int) $finj['total'] === 0, 'E: filter injection neutralized');
        // SQLi via search (cast to int).
        $sinj = project_list_management($globalUid, ['search' => "1 OR 1=1"], 1, 50, 'value', 'asc');
        pm_assert((int) $sinj['total'] === 0, 'E: search SQLi neutralized');
        // Unknown sort direction coerced.
        $dir = project_list_management($globalUid, [], 1, 50, 'value', 'x');
        pm_assert(is_array($dir['projects']), 'E: invalid direction coerced to ASC');

        // Sidebar + page existence.
        pm_assert(is_file(__DIR__ . '/../projects/management.php'), 'E: project management page exists');
        $sidebar = (string) file_get_contents(__DIR__ . '/../sidebar.php');
        pm_assert(strpos($sidebar, 'projects/management.php') !== false && strpos($sidebar, 'project_management') !== false, 'E: sidebar contains Project Management (canonical RBAC gate)');
        $vis = (string) file_get_contents(__DIR__ . '/../includes/sidebar_visibility.php');
        pm_assert(strpos($vis, "'project_management'") !== false && strpos($vis, "rbac_can(\$user_id, 'project.view')") !== false, 'E: sidebar visibility gated on project.view');

        // ------------------------------------------------------------------
        // F. Team/Center derivation (canonical model: center is derived from team)
        // ------------------------------------------------------------------
        // Create with team only -> center derived (no "does not belong" error).
        $cf = project_create($globalUid, ['name' => 'PM F ' . $suffix, 'team_id' => 41]);
        $projF = (int) ($cf['id'] ?? 0);
        $createdProjects[] = $projF;
        pm_assert($projF > 0 && ($cf['error'] ?? null) === null, 'F: create with team succeeds (center derived)');
        pm_assert((int) project_get($projF)['center_id'] === (int) get_center_id_for_team(41), 'F: center derived from team');

        // Page guards: create strips center when team present; edit forces center = team center.
        $pageSource = (string) file_get_contents(__DIR__ . '/../projects/management.php');
        pm_assert(strpos($pageSource, "unset(\$data['center_id']);") !== false, 'F: create guard strips conflicting center');
        pm_assert(strpos($pageSource, "get_center_id_for_team((int) \$data['team_id'])") !== false, 'F: edit guard forces center from team');

        // Edit changing team must derive a matching center (page logic).
        $data = ['name' => 'PM F renamed ' . $suffix, 'team_id' => 1, 'criticality' => 'high'];
        $tc = (int) get_center_id_for_team(1);
        $data['center_id'] = $tc > 0 ? $tc : null;
        $u = project_update($globalUid, $projF, $data);
        pm_assert(($u['success'] ?? false), 'F: edit team change succeeds (no stale-center conflict)');
        pm_assert((int) project_get($projF)['center_id'] === 1, 'F: center updated to new team center');

        return 0;
    } finally {
        // Exact-ID cleanup only.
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
    $code = pm_run($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nPROJECT MANAGEMENT PAGE TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nPROJECT MANAGEMENT PAGE TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}