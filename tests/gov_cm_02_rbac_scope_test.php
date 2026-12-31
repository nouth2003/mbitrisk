<?php
declare(strict_types=1);

// Safety guard: MUST run ONLY on isolated mbrisk_test123
$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "TEST SAFETY FAILURE: gov_cm_02_rbac_scope_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac_unified.php';
require_once __DIR__ . '/../includes/rbac_scope.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmScopeService.php';
require_once __DIR__ . '/../includes/cm/CmCatalogService.php';
require_once __DIR__ . '/../includes/cm/CmImplementationService.php';
require_once __DIR__ . '/../includes/cm/CmEvidenceService.php';

use Cm\CmCatalogService;
use Cm\CmEvidenceService;
use Cm\CmImplementationService;
use Cm\CmScopeService;

$passed = 0;
$failed = 0;

function g2_assert(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

$db = db_open();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
g2_assert('SAFETY: Connected exclusively to mbrisk_test123', $dbName === 'mbrisk_test123', $dbName);

// Find 2 distinct centers and 2 distinct teams in different centers in mbrisk_test123
$teamRows = $db->query('SELECT value AS team_id, center_id FROM team WHERE center_id IS NOT NULL AND center_id > 0 ORDER BY center_id, value')->fetchAll(PDO::FETCH_ASSOC);
$teamA = null;
$teamB = null;
foreach ($teamRows as $tr) {
    if ($teamA === null) {
        $teamA = $tr;
    } elseif ((int) $tr['center_id'] !== (int) $teamA['center_id']) {
        $teamB = $tr;
        break;
    }
}
g2_assert('FIXTURE: Found 2 teams across 2 distinct centers', $teamA !== null && $teamB !== null);

$teamAId = (int) $teamA['team_id'];
$centerAId = (int) $teamA['center_id'];
$teamBId = (int) $teamB['team_id'];
$centerBId = (int) $teamB['center_id'];

$roleMap = [];
foreach ($db->query('SELECT id, slug FROM roles')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $roleMap[$r['slug']] = (int) $r['id'];
}

$libCtrlId = (int) $db->query('SELECT id FROM ce_control_library ORDER BY id ASC LIMIT 1')->fetchColumn();
g2_assert('FIXTURE: Found ce_control_library control', $libCtrlId > 0);

// Synthetic user IDs & fixtures (cleaned up in finally)
$uidGlobalAdmin = 999201;
$uidAuditor = 999202;
$uidTeamA = 999203;
$uidCenterA = 999204;
$uidNoScope = 999205;
$uidUser = 999206;
$fakeUids = [$uidGlobalAdmin, $uidAuditor, $uidTeamA, $uidCenterA, $uidNoScope, $uidUser];

$implAId = 0;
$implBId = 0;
$measureId = 0;
$maAId = 0;
$maBId = 0;
$evAId = 0;
$evBId = 0;
$evAPath = '';
$evBPath = '';

$cleanup = static function (PDO $db) use ($fakeUids, &$evAId, &$evBId, &$evAPath, &$evBPath, &$maAId, &$maBId, &$implAId, &$implBId, &$measureId): void {
    $inU = implode(',', $fakeUids);
    $db->exec("DELETE FROM role_scopes WHERE user_id IN ({$inU})");
    if (table_exists('user_roles')) {
        $db->exec("DELETE FROM user_roles WHERE user_id IN ({$inU})");
    }
    $db->exec("DELETE FROM `user` WHERE value IN ({$inU})");
    if ($evAId > 0) $db->exec("DELETE FROM cm_evidence_attachments WHERE id = {$evAId}");
    if ($evBId > 0) $db->exec("DELETE FROM cm_evidence_attachments WHERE id = {$evBId}");
    if ($evAPath !== '' && is_file($evAPath)) @unlink($evAPath);
    if ($evBPath !== '' && is_file($evBPath)) @unlink($evBPath);
    if ($maAId > 0) $db->exec("DELETE FROM cm_measure_assessments WHERE id = {$maAId}");
    if ($maBId > 0) $db->exec("DELETE FROM cm_measure_assessments WHERE id = {$maBId}");
    if ($implAId > 0) $db->exec("DELETE FROM cm_control_implementations WHERE id = {$implAId}");
    if ($implBId > 0) $db->exec("DELETE FROM cm_control_implementations WHERE id = {$implBId}");
    if ($measureId > 0) {
        $db->exec("DELETE FROM cm_control_measure_map WHERE measure_id = {$measureId}");
        $db->exec("DELETE FROM cm_measure_catalog WHERE id = {$measureId}");
    }
};

try {
    $cleanup($db);

    // Seed synthetic user rows (for fk_role_scopes_user) and role_scopes for matrix testing
    $insUser = $db->prepare('INSERT INTO `user` (value, enabled, username, name, email, password, salt, admin, type, role_id) VALUES (:v, 1, :u, :n, :e, "x", "x", 0, "simplerisk", 0)');
    foreach ($fakeUids as $fuid) {
        $insUser->execute([':v' => $fuid, ':u' => 'govcm02_u_' . $fuid, ':n' => 'Test ' . $fuid, ':e' => 'govcm02_' . $fuid . '@test.local']);
    }

    $insScope = $db->prepare('INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u, :r, :st, :c, :t)');
    $insScope->execute([':u' => $uidGlobalAdmin, ':r' => $roleMap['GLOBAL_ADMIN'], ':st' => 'GLOBAL', ':c' => null, ':t' => null]);
    $insScope->execute([':u' => $uidAuditor, ':r' => $roleMap['AUDITOR'], ':st' => 'GLOBAL', ':c' => null, ':t' => null]);
    $insScope->execute([':u' => $uidTeamA, ':r' => $roleMap['TEAM_LEAD'], ':st' => 'TEAM', ':c' => null, ':t' => $teamAId]);
    $insScope->execute([':u' => $uidCenterA, ':r' => $roleMap['CENTER_DIRECTOR'], ':st' => 'CENTER', ':c' => $centerAId, ':t' => null]);
    $readOnlyRoleId = $roleMap['USER'] ?? $roleMap['risk_reviewer_l1'] ?? $roleMap['AUDITOR'];
    $insScope->execute([':u' => $uidUser, ':r' => $readOnlyRoleId, ':st' => 'TEAM', ':c' => null, ':t' => $teamAId]);
    // Note: $uidNoScope intentionally has ZERO role_scopes rows!

    // Create 1 measure mapped to $libCtrlId, then 2 scoped implementations (Team A vs Team B)
    $tag = 'G2_' . time();
    $measureId = CmCatalogService::createMeasure($db, [
        'measure_code' => $tag . '_M1',
        'measure_name' => 'GOV-CM-02 Scope Test Measure',
        'default_criticality' => 'normal',
    ], $uidGlobalAdmin);
    CmCatalogService::mapMeasureToControl($db, [
        'library_control_id' => $libCtrlId,
        'measure_id' => $measureId,
        'weight_l' => 1.0,
        'weight_i' => 1.0,
    ], $uidGlobalAdmin);

    $implAId = CmImplementationService::createImplementation($db, [
        'library_control_id' => $libCtrlId,
        'scope_type' => 'TEAM',
        'scope_id' => $teamAId,
        'primary_team_id' => $teamAId,
    ], $uidGlobalAdmin);
    $implBId = CmImplementationService::createImplementation($db, [
        'library_control_id' => $libCtrlId,
        'scope_type' => 'TEAM',
        'scope_id' => $teamBId,
        'primary_team_id' => $teamBId,
    ], $uidGlobalAdmin);

    $imAId = (int) $db->query("SELECT id FROM cm_implementation_measures WHERE implementation_id = {$implAId} LIMIT 1")->fetchColumn();
    $imBId = (int) $db->query("SELECT id FROM cm_implementation_measures WHERE implementation_id = {$implBId} LIMIT 1")->fetchColumn();

    $db->prepare('INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, oce_l, oce_i, assessment_state, workflow_status, assessor_id) VALUES (:im, "2026-Q4", 0.7, 0.7, "VALIDATED", "submitted", :u)')
        ->execute([':im' => $imAId, ':u' => $uidTeamA]);
    $maAId = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, oce_l, oce_i, assessment_state, workflow_status, assessor_id) VALUES (:im, "2026-Q4", 0.7, 0.7, "VALIDATED", "submitted", :u)')
        ->execute([':im' => $imBId, ':u' => $uidGlobalAdmin]);
    $maBId = (int) $db->lastInsertId();

    $evA = CmEvidenceService::storeRawContent($db, 'MEASURE_ASSESSMENT', $maAId, 'teamA_evidence.txt', 'Team A secret evidence', $uidTeamA);
    $evAId = (int) $evA['id'];
    $evAPath = CmEvidenceService::storageRoot() . '/' . $evA['storage_path'];

    $evB = CmEvidenceService::storeRawContent($db, 'MEASURE_ASSESSMENT', $maBId, 'teamB_evidence.txt', 'Team B secret evidence', $uidGlobalAdmin);
    $evBId = (int) $evB['id'];
    $evBPath = CmEvidenceService::storageRoot() . '/' . $evB['storage_path'];

    // 1. GLOBAL_ADMIN -> sees both Team A and Team B
    g2_assert('M1: GLOBAL_ADMIN accesses both Team A and Team B implementations',
        CmScopeService::canAccessImplementation($db, $uidGlobalAdmin, $implAId) === true
        && CmScopeService::canAccessImplementation($db, $uidGlobalAdmin, $implBId) === true
    );

    // 2. AUDITOR -> has view/evidence/cross_center, NO write permissions
    g2_assert('M2: AUDITOR has cm.catalog.view + cm.evidence.view, DENIED write permissions',
        rbac_can($uidAuditor, 'cm.catalog.view') === true
        && rbac_can($uidAuditor, 'cm.evidence.view') === true
        && rbac_can($uidAuditor, 'cm.catalog.manage') === false
        && rbac_can($uidAuditor, 'cm.implementation.manage') === false
        && rbac_can($uidAuditor, 'cm.assessment.submit') === false
        && rbac_can($uidAuditor, 'cm.risk_mapping.approve') === false
    );

    // 3. USER -> view only, NO manage/submit/approve
    g2_assert('M3: USER has view only, DENIED manage/submit/approve',
        rbac_can($uidUser, 'cm.catalog.view') === true
        && rbac_can($uidUser, 'cm.implementation.manage') === false
        && rbac_can($uidUser, 'cm.assessment.submit') === false
    );

    // 4. TEAM_LEAD (Team A) -> ALLOW Team A, DENY Team B (Cross-Team IDOR blocked)
    g2_assert('M4: TEAM user accesses Team A impl, BLOCKED on Team B impl (Cross-Team)',
        CmScopeService::canAccessImplementation($db, $uidTeamA, $implAId) === true
        && CmScopeService::canAccessImplementation($db, $uidTeamA, $implBId) === false
    );

    // 5. TEAM_LEAD (Team A) -> cannot create implementation in Team B or ORGANIZATION
    g2_assert('M5: TEAM user BLOCKED from creating impl in Team B or ORGANIZATION',
        CmScopeService::canCreateImplementationInScope($db, $uidTeamA, 'TEAM', $teamAId, $teamAId) === true
        && CmScopeService::canCreateImplementationInScope($db, $uidTeamA, 'TEAM', $teamBId, $teamBId) === false
        && CmScopeService::canCreateImplementationInScope($db, $uidTeamA, 'ORGANIZATION', 0, $teamAId) === false
    );

    // 6. CENTER_DIRECTOR (Center A) -> ALLOW Center A (Team A), DENY Center B (Team B)
    g2_assert('M6: CENTER user accesses Center A (Team A), BLOCKED on Center B (Team B)',
        CmScopeService::canAccessImplementation($db, $uidCenterA, $implAId) === true
        && CmScopeService::canAccessImplementation($db, $uidCenterA, $implBId) === false
    );

    // 7. Evidence IDOR check: Team A user can access Team A evidence, DENIED Team B evidence (both download & upload target)
    g2_assert('M7: Evidence IDOR blocked — Team A user ALLOW evA, DENY evB (download + upload target)',
        CmScopeService::canAccessEvidence($db, $uidTeamA, $evAId) === true
        && CmScopeService::canAccessEvidence($db, $uidTeamA, $evBId) === false
        && CmScopeService::canAccessEvidenceTarget($db, $uidTeamA, 'MEASURE_ASSESSMENT', $maAId) === true
        && CmScopeService::canAccessEvidenceTarget($db, $uidTeamA, 'MEASURE_ASSESSMENT', $maBId) === false
    );

    // 8. User with NULL / missing role_scopes -> FAIL-CLOSED DENY (never defaults to GLOBAL)
    g2_assert('M8: User with NO role_scopes DENIED fail-closed (hasValidScope=false, sql=1=0)',
        CmScopeService::hasValidScope($db, $uidNoScope) === false
        && CmScopeService::implementationWhereSql($db, $uidNoScope, 'ci') === '1=0'
        && CmScopeService::canAccessImplementation($db, $uidNoScope, $implAId) === false
        && CmScopeService::canAccessEvidence($db, $uidNoScope, $evAId) === false
    );

    // 9. Unauthenticated user (uid=0) -> FAIL-CLOSED DENY
    g2_assert('M9: Unauthenticated uid=0 DENIED fail-closed',
        CmScopeService::hasValidScope($db, 0) === false
        && CmScopeService::canAccessImplementation($db, 0, $implAId) === false
        && CmScopeService::canAccessEvidence($db, 0, $evAId) === false
        && CmScopeService::canAccessRisk($db, 0, 1) === false
    );

    // 10. Risk scope filter integration (fail-closed for no-scope, scoped SQL for Team A)
    $riskSqlNoScope = CmScopeService::riskWhereSql($db, $uidNoScope, 'r');
    $riskSqlTeamA = CmScopeService::riskWhereSql($db, $uidTeamA, 'r');
    g2_assert('M10: Risk scope filter fail-closed for no-scope & scoped for TEAM user',
        $riskSqlNoScope === '1=0'
        && $riskSqlTeamA !== '' && $riskSqlTeamA !== '1=1' && $riskSqlTeamA !== '1=0',
        "noScope={$riskSqlNoScope}; teamA={$riskSqlTeamA}"
    );

} finally {
    $cleanup($db);
    db_close($db);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
