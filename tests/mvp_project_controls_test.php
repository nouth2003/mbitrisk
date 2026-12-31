<?php

declare(strict_types=1);

/**
 * Project Management MVP — Comprehensive Isolated Integration Tests.
 *
 * Runs ONLY against mbrisk_test123 (enforced via test_db_guard()).
 *
 * Run inside Docker:
 *   docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
 *     php /var/www/simplerisk/tests/mvp_project_controls_test.php
 */

require_once dirname(__DIR__) . '/tests/test_db_bootstrap.php';
test_db_guard();

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/project_risk.php';
require_once dirname(__DIR__) . '/projects/mvp/includes/helpers.php';
require_once dirname(__DIR__) . '/projects/mvp/includes/authorization.php';
require_once dirname(__DIR__) . '/projects/mvp/services/MvpProjectControlAuditService.php';
require_once dirname(__DIR__) . '/projects/mvp/services/MvpProjectAccessService.php';
require_once dirname(__DIR__) . '/projects/mvp/services/MvpProjectRiskService.php';
require_once dirname(__DIR__) . '/projects/mvp/services/MvpProjectControlService.php';
require_once dirname(__DIR__) . '/projects/mvp/services/MvpProjectMeasureService.php';

$passed = 0;
$failed = 0;

function mvp_assert(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        fwrite(STDOUT, "PASS: {$label}\n");
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}

// 1. Reset isolated test DB & seed synthetic fixtures (never real business data).
test_db_reset();

$db = db_open();

// Ensure all 5 MVP tables exist in mbrisk_test123.
$mvpTables = $db->query("SHOW TABLES LIKE 'mvp_%'")->fetchAll(PDO::FETCH_COLUMN);
mvp_assert(count($mvpTables) === 5, 'DB: all 5 mvp_* tables present in mbrisk_test123');

// Seed 2 synthetic centers and 4 synthetic teams (cross-center included).
$db->exec("INSERT INTO centers (id, name, unit_type, parent_center_id, prefix) VALUES
    (101, 'MVP Center A', 'CENTER', NULL, 'MVPA'),
    (102, 'MVP Center B', 'CENTER', NULL, 'MVPB')");
$db->exec("INSERT INTO team (value, name, center_id) VALUES
    (201, 'MVP Team A1', 101),
    (202, 'MVP Team A2', 101),
    (203, 'MVP Team B1', 102),
    (204, 'MVP Team B2', 102)");

// Seed synthetic RBAC permissions & roles needed for project.view / project.update.
$db->exec("INSERT IGNORE INTO permissions (`key`, name, description) VALUES
    ('project.view', 'Project View', 'View projects'),
    ('project.update', 'Project Update', 'Update projects')");
$rolesByName = [];
foreach ($db->query("SELECT id, name FROM roles")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $rolesByName[$r['name']] = (int) $r['id'];
}
$globalAdminRoleId = $rolesByName['GLOBAL_ADMIN'] ?? 1;
$teamLeadRoleId = $rolesByName['TEAM_LEAD'] ?? 3;
$auditorRoleId = $rolesByName['AUDITOR'] ?? 5;

// Grant project.view + project.update to GLOBAL_ADMIN and TEAM_LEAD; view-only to AUDITOR.
$stmtPerm = $db->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT :rid, id FROM permissions WHERE `key` = :pkey");
foreach (['project.view', 'project.update'] as $pk) {
    $stmtPerm->execute([':rid' => $globalAdminRoleId, ':pkey' => $pk]);
    $stmtPerm->execute([':rid' => $teamLeadRoleId, ':pkey' => $pk]);
}
$stmtPerm->execute([':rid' => $auditorRoleId, ':pkey' => 'project.view']);

// Seed synthetic users:
//   uid 9 (already seeded as phase0_test_admin) -> GLOBAL scope
//   uid 301 -> TEAM 201 (Center 101) with project.view + project.update
//   uid 302 -> TEAM 203 (Center 102) with project.view only (AUDITOR)
$db->exec("INSERT INTO `user` (value, enabled, lockout, type, username, name, email, password, role_id, admin) VALUES
    (301, 1, 0, 'simplerisk', 'mvp_user_a1', 'MVP User A1', 'a1@example.invalid', REPEAT('x', 60), {$teamLeadRoleId}, 0),
    (302, 1, 0, 'simplerisk', 'mvp_viewer_b1', 'MVP Viewer B1', 'b1@example.invalid', REPEAT('x', 60), {$auditorRoleId}, 0)");
$db->exec("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES
    (9, {$globalAdminRoleId}, 'GLOBAL', NULL, NULL),
    (301, {$teamLeadRoleId}, 'TEAM', 101, 201),
    (302, {$auditorRoleId}, 'TEAM', 102, 203)");

// Seed 2 synthetic projects: Project 9001 (Center 101, Team 201), Project 9002 (Center 102, Team 203).
$db->exec("INSERT INTO projects (value, name, status, lifecycle_stage, center_id, team_id, project_owner) VALUES
    (9001, 'MVP Synthetic Project Alpha', 1, 'active', 101, 201, 301),
    (9002, 'MVP Synthetic Project Beta', 1, 'active', 102, 203, 302)");

// Seed 2 valid risks (5001, 5002) + 1 dangling project_risks row referencing missing risk 999999.
$db->exec("INSERT INTO risks
    (id, status, subject, source, category, owner, assessment, notes,
     team_id, center_id, calculation_method, submitted_by,
     submission_date, last_update, risk_catalog_mapping, threat_catalog_mapping, risk_code)
    VALUES
    (5001, 'New', 'Synthetic Risk One', 1, 1, 301, '', '', 201, 101, 'LI_BASED', 301, NOW(), NOW(), '', '', 'MVP-RSK-001'),
    (5002, 'New', 'Synthetic Risk Two', 1, 1, 302, '', '', 203, 102, 'LI_BASED', 302, NOW(), NOW(), '', '', 'MVP-RSK-002')");
$db->exec("INSERT INTO risk_scoring (id, scoring_method, calculated_risk, current_risk, target_risk) VALUES
    (5001, 1, 12, 12, 6),
    (5002, 1, 9, 9, 4)");
$db->exec("INSERT INTO project_risks (project_id, risk_id, relationship_type, is_primary, created_by) VALUES
    (9001, 5001, 'project_specific', 1, 9),
    (9001, 999999, 'project_specific', 0, 9),
    (9002, 5002, 'project_specific', 1, 9)");

// Seed verified active library control + inactive control (must be rejected).
$db->exec("INSERT INTO ce_control_library (control_id, title, domain, status, description, framework) VALUES
    ('ISO27001-A.5.1', 'Chính sách an toàn thông tin', 'Organizational', 'active', 'Verified active policy control', 'ISO/IEC 27001:2022'),
    ('ISO27001-A.99.9', 'Inactive Legacy Control', 'Organizational', 'inactive', 'Must not be selectable', 'ISO/IEC 27001:2022')");

db_close($db);

// Clear any cached RBAC maps.
$_SESSION = ['uid' => 301, 'user' => 'mvp_user_a1'];

// -----------------------------------------------------------------------------
// A. Project Isolation & Dangling Risk Filtering
// -----------------------------------------------------------------------------
mvp_assert(Mvp\ProjectAccessService::resolve(301, 9001)['ok'] === true, 'Isolation: authorized project 9001 accessible to user 301');
mvp_assert(Mvp\ProjectAccessService::resolve(301, 9002)['ok'] === false, 'Isolation: unauthorized project 9002 denied for user 301');
mvp_assert(Mvp\ProjectAccessService::resolve(9, 9002)['ok'] === true, 'Isolation: global admin can access project 9002');

$risks9001 = Mvp\ProjectRiskService::list(301, 9001);
mvp_assert(count($risks9001) === 1 && (int) $risks9001[0]['risk_id'] === 5001, 'Integrity: only valid risk 5001 shown; dangling risk 999999 filtered out');
mvp_assert(($risks9001[0]['risk_code'] ?? '') === 'MVP-RSK-001', 'Integrity: risk_code enriched from risks table');
mvp_assert(Mvp\ProjectRiskService::get(301, 9001, 999999) === null, 'Integrity: dangling risk 999999 rejected by ProjectRiskService::get');
mvp_assert(Mvp\ProjectRiskService::get(301, 9001, 5002) === null, 'Isolation: unlinked risk 5002 rejected on project 9001');

// Verify dangling row in project_risks was NOT modified/deleted.
$db = db_open();
$danglingLeft = (int) $db->query('SELECT COUNT(*) FROM project_risks WHERE project_id = 9001 AND risk_id = 999999')->fetchColumn();
db_close($db);
mvp_assert($danglingLeft === 1, 'Non-interference: dangling project_risks row preserved untouched');

// -----------------------------------------------------------------------------
// B. Control Sources (Library vs Project-Local) & Non-Mutation of Shared Library
// -----------------------------------------------------------------------------
$libSearch = Mvp\ProjectControlService::librarySearch('', 50);
mvp_assert(count($libSearch) === 1 && $libSearch[0]['control_id'] === 'ISO27001-A.5.1', 'Library: only active verified controls exposed in search');

$badLib = Mvp\ProjectControlService::assignLibrary(301, 9001, 5001, 'ISO27001-A.99.9');
mvp_assert($badLib['ok'] === false, 'Library: inactive library control rejected');

$unknownLib = Mvp\ProjectControlService::assignLibrary(301, 9001, 5001, 'NON-EXISTENT-CTL');
mvp_assert($unknownLib['ok'] === false, 'Library: unknown/unverified library control rejected');

$badRiskAssign = Mvp\ProjectControlService::assignLibrary(301, 9001, 999999, 'ISO27001-A.5.1');
mvp_assert($badRiskAssign['ok'] === false, 'Integrity: control assignment on dangling risk rejected');

$libAssign = Mvp\ProjectControlService::assignLibrary(301, 9001, 5001, 'ISO27001-A.5.1');
mvp_assert($libAssign['ok'] === true && $libAssign['control']['control_source'] === 'LIBRARY', 'Library: verified control assigned with LIBRARY source');
$libCtlId = (int) $libAssign['control']['id'];
mvp_assert(!empty($libAssign['control']['snapshot_json']), 'Library: snapshot_json captured at assignment time');

$dupLib = Mvp\ProjectControlService::assignLibrary(301, 9001, 5001, 'ISO27001-A.5.1');
mvp_assert($dupLib['ok'] === false, 'Library: duplicate control assignment prevented cleanly');

$roUpdate = Mvp\ProjectControlService::updateLocal(301, 9001, 5001, $libCtlId, ['control_name' => 'Hacked']);
mvp_assert($roUpdate['ok'] === false, 'Library: library control metadata cannot be edited');

$localCreate = Mvp\ProjectControlService::createLocal(301, 9001, 5001, [
    'control_code' => 'PRJ-9001-CTL-1',
    'control_name' => 'Zero-Trust Project Segmentation',
    'framework' => 'Internal Standard',
    'control_description' => 'Project-scoped local control',
]);
mvp_assert($localCreate['ok'] === true && $localCreate['control']['control_source'] === 'PROJECT_LOCAL', 'Local: project-local control created');
$localCtlId = (int) $localCreate['control']['id'];

$localUpdate = Mvp\ProjectControlService::updateLocal(301, 9001, 5001, $localCtlId, [
    'control_name' => 'Zero-Trust Project Segmentation v2',
    'framework' => 'Internal Standard v2',
    'control_description' => 'Updated local description',
]);
mvp_assert($localUpdate['ok'] === true && $localUpdate['control']['control_name'] === 'Zero-Trust Project Segmentation v2', 'Local: project-local control updated');

// Confirm shared ce_control_library still has exactly 2 rows (local control never inserted there).
$db = db_open();
$libCount = (int) $db->query('SELECT COUNT(*) FROM ce_control_library')->fetchColumn();
db_close($db);
mvp_assert($libCount === 2, 'Non-interference: project-local control never modifies shared ce_control_library');

// Cross-project IDOR check on control.
$crossProjCtl = Mvp\ProjectControlService::resolve(9, 9002, 5002, $libCtlId);
mvp_assert($crossProjCtl['ok'] === false, 'IDOR: cross-project control access rejected');

// SQL injection probe in library search & local creation.
$sqliSearch = Mvp\ProjectControlService::librarySearch("' OR '1'='1", 50);
mvp_assert(count($sqliSearch) === 0, 'Security: SQL injection payload in librarySearch returns 0 rows safely');

// -----------------------------------------------------------------------------
// C. Team Assignments (Control Level)
// -----------------------------------------------------------------------------
$badTeam = Mvp\ProjectControlService::setPrimaryTeam(301, 9001, 5001, $libCtlId, 999999);
mvp_assert($badTeam['ok'] === false, 'Teams: invalid team ID rejected');

$setPri1 = Mvp\ProjectControlService::setPrimaryTeam(301, 9001, 5001, $libCtlId, 201);
mvp_assert($setPri1['ok'] === true, 'Teams: primary team 201 assigned to control');

$overlapSup = Mvp\ProjectControlService::addSupportingTeam(301, 9001, 5001, $libCtlId, 201);
mvp_assert($overlapSup['ok'] === false, 'Teams: primary team cannot also be added as supporting');

$addSupSameCenter = Mvp\ProjectControlService::addSupportingTeam(301, 9001, 5001, $libCtlId, 202);
$addSupCrossCenter = Mvp\ProjectControlService::addSupportingTeam(301, 9001, 5001, $libCtlId, 203);
mvp_assert($addSupSameCenter['ok'] === true && $addSupCrossCenter['ok'] === true, 'Teams: multiple supporting teams including cross-center team 203 accepted for authorized user');

$dupSup = Mvp\ProjectControlService::addSupportingTeam(301, 9001, 5001, $libCtlId, 202);
mvp_assert($dupSup['ok'] === false, 'Teams: duplicate supporting team rejected');

// -----------------------------------------------------------------------------
// D. Measures & Option C Inheritance
// -----------------------------------------------------------------------------
$m1Res = Mvp\ProjectMeasureService::create(301, 9001, 5001, $libCtlId, ['measure_name' => 'Measure One (Inherited)']);
$m2Res = Mvp\ProjectMeasureService::create(301, 9001, 5001, $libCtlId, ['measure_name' => 'Measure Two (Will Override)']);
mvp_assert($m1Res['ok'] && $m2Res['ok'], 'Measures: multiple measures created under one control');
$m1Id = (int) $m1Res['measure']['id'];
$m2Id = (int) $m2Res['measure']['id'];

$m1Teams = Mvp\ProjectMeasureService::teams($m1Id);
$m2Teams = Mvp\ProjectMeasureService::teams($m2Id);
mvp_assert(
    $m1Res['measure']['primary_team_mode'] === 'INHERITED'
    && ($m1Teams['primary']['team_id'] ?? 0) === 201
    && ($m2Teams['primary']['team_id'] ?? 0) === 201,
    'Inheritance: new measures default to INHERITED and receive parent primary team 201'
);

// Override M2 primary team to 204.
$ovrRes = Mvp\ProjectMeasureService::overridePrimary(301, 9001, 5001, $libCtlId, $m2Id, 204);
$m2AfterOvr = Mvp\ProjectMeasureService::resolve(301, 9001, 5001, $libCtlId, $m2Id)['measure'];
$m2TeamsAfterOvr = Mvp\ProjectMeasureService::teams($m2Id);
$ctlTeamsBeforeCascade = Mvp\ProjectControlService::teams($libCtlId);
mvp_assert(
    $ovrRes['ok'] === true
    && $m2AfterOvr['primary_team_mode'] === 'OVERRIDDEN'
    && ($m2TeamsAfterOvr['primary']['team_id'] ?? 0) === 204
    && ($ctlTeamsBeforeCascade['primary']['team_id'] ?? 0) === 201,
    'Inheritance: overriding M2 sets OVERRIDDEN=204 without changing parent control primary team 201'
);

// Independent supporting teams on measure M1.
$m1AddSup = Mvp\ProjectMeasureService::addSupportingTeam(301, 9001, 5001, $libCtlId, $m1Id, 204);
mvp_assert($m1AddSup['ok'] === true, 'Measures: supporting team 204 added to measure M1 independently');
$ctlTeamsNow = Mvp\ProjectControlService::teams($libCtlId);
$ctlSupIds = array_column($ctlTeamsNow['supporting'], 'team_id');
mvp_assert(!in_array(204, $ctlSupIds, true), 'Measures: supporting team on measure does not sync back to parent control');

// Change parent Control primary team from 201 -> 202 (which was supporting on control!).
// Verify: M1 (INHERITED) updates to 202; M2 (OVERRIDDEN) stays 204; control supporting team 203 remains intact!
$cascadeRes = Mvp\ProjectControlService::setPrimaryTeam(301, 9001, 5001, $libCtlId, 202);
$m1TeamsAfterCascade = Mvp\ProjectMeasureService::teams($m1Id);
$m2TeamsAfterCascade = Mvp\ProjectMeasureService::teams($m2Id);
$ctlTeamsAfterCascade = Mvp\ProjectControlService::teams($libCtlId);
$ctlSupIdsAfter = array_column($ctlTeamsAfterCascade['supporting'], 'team_id');
mvp_assert(
    $cascadeRes['ok'] === true
    && ($m1TeamsAfterCascade['primary']['team_id'] ?? 0) === 202
    && ($m2TeamsAfterCascade['primary']['team_id'] ?? 0) === 204
    && in_array(203, $ctlSupIdsAfter, true)
    && !in_array(202, $ctlSupIdsAfter, true),
    'Cascade: parent primary change updates INHERITED M1->202, preserves OVERRIDDEN M2=204, keeps supporting 203, prevents overlap on 202'
);

// Test restoreInheritance on M2 when parentPrimary (202) was previously added as SUPPORTING on M2!
Mvp\ProjectMeasureService::addSupportingTeam(301, 9001, 5001, $libCtlId, $m2Id, 202);
$restoreRes = Mvp\ProjectMeasureService::restoreInheritance(301, 9001, 5001, $libCtlId, $m2Id);
$m2AfterRestore = Mvp\ProjectMeasureService::resolve(301, 9001, 5001, $libCtlId, $m2Id)['measure'];
$m2TeamsAfterRestore = Mvp\ProjectMeasureService::teams($m2Id);
mvp_assert(
    $restoreRes['ok'] === true
    && $m2AfterRestore['primary_team_mode'] === 'INHERITED'
    && ($m2TeamsAfterRestore['primary']['team_id'] ?? 0) === 202
    && empty($m2TeamsAfterRestore['supporting']),
    'Restore inheritance: M2 reverts to INHERITED=202 and clears prior supporting overlap cleanly'
);

// -----------------------------------------------------------------------------
// E. Authorization & Audit Verification
// -----------------------------------------------------------------------------
mvp_assert(Mvp\ProjectAccessService::canView(302) === true && Mvp\ProjectAccessService::canUpdate(302) === false, 'RBAC: viewer 302 has project.view only, no project.update');
$crossMeasure = Mvp\ProjectMeasureService::resolve(9, 9002, 5002, $libCtlId, $m1Id);
mvp_assert($crossMeasure['ok'] === false, 'IDOR: cross-project measure access rejected');

$projectAudit = Mvp\ProjectControlAuditService::listForProject(9001, 5001, 50);
$actions = array_column($projectAudit, 'action');
$expectedActions = [
    'control.created',
    'control.updated',
    'control.primary_team.assigned',
    'control.primary_team.changed',
    'control.supporting_team.added',
    'measure.created',
    'measure.primary_team.overridden',
    'measure.primary_team.inherited_updated',
    'measure.inheritance.restored',
    'measure.supporting_team.added',
];
foreach ($expectedActions as $act) {
    mvp_assert(in_array($act, $actions, true), "Audit: event '{$act}' recorded");
}

// Verify audit_log (shared core audit) was NEVER written with synthetic IDs by MVP.
$db = db_open();
$sharedAuditCnt = (int) $db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
db_close($db);
mvp_assert($sharedAuditCnt === 0, 'Non-interference: shared audit_log untouched by MVP operations');

fwrite(STDOUT, "\nSUMMARY: {$passed} passed, {$failed} failed\n");
exit($failed === 0 ? 0 : 1);
