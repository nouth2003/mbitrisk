<?php
declare(strict_types=1);

/**
 * R7-W9 Automated Test & Benchmark Suite — Control Family Management & Legacy Control Measure Traceability.
 * Covers CF-01..CF-12, LT-01..LT-15, RBAC/scope enforcement, deduplication, and p95 latency benchmarks.
 *
 * SAFETY GUARD: Runs EXCLUSIVELY on DB_DATABASE=mbrisk_test123 (NEVER production mbriskdata!).
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: cm_r7_w9_control_family_traceability_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

define('IN_SIMPLERISK', true);
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/governance.php');
require_once realpath(__DIR__ . '/../includes/rbac_unified.php');
require_once realpath(__DIR__ . '/../includes/cm/CmAuditService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmScopeService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyControlService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmControlFamilyService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmTraceabilityService.php');

use Cm\CmAuthorizationException;
use Cm\CmConflictException;
use Cm\CmControlFamilyService;
use Cm\CmLegacyControlService;
use Cm\CmTraceabilityService;
use Cm\CmValidationException;

$db = db_open();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
if ($dbName !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: Connected DB is '{$dbName}', expected mbrisk_test123!\n");
    exit(2);
}

$passed = 0;
$failed = 0;
$assert = static function (string $id, bool $cond, string $detail = '') use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "  [PASS] {$id}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    } else {
        $failed++;
        echo "  [FAIL] {$id}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

echo "=== R7-W9 Control Family & Legacy Traceability Test Suite (DB: {$dbName}) ===\n";

// Track all created IDs for clean teardown
$created = [
    'family_ids' => [],
    'ec_ids' => [],
    'fc_ids' => [],
    'reg_ids' => [],
    'map_ids' => [],
    'impl_ids' => [],
    'measure_ids' => [],
    'cmm_ids' => [],
    'im_ids' => [],
    'ma_ids' => [],
    'ev_ids' => [],
    'team_ids' => [],
    'user_ids' => [],
];

// Find an existing GLOBAL_ADMIN user and an existing AUDITOR/TEAM user or seed temporary role_scopes
$globalUid = (int) $db->query("
    SELECT rs.user_id FROM role_scopes rs
    INNER JOIN roles r ON r.id = rs.role_id
    WHERE r.slug = 'GLOBAL_ADMIN' AND rs.scope_type = 'GLOBAL'
    LIMIT 1
")->fetchColumn();
if ($globalUid <= 0) {
    $globalUid = 1;
}
$auditorUid = (int) $db->query("
    SELECT rs.user_id FROM role_scopes rs
    INNER JOIN roles r ON r.id = rs.role_id
    WHERE r.slug = 'AUDITOR'
    LIMIT 1
")->fetchColumn();

$teamLeadRoleId = (int) $db->query("SELECT id FROM roles WHERE slug = 'TEAM_LEAD' LIMIT 1")->fetchColumn();
$auditorRoleId = (int) $db->query("SELECT id FROM roles WHERE slug = 'AUDITOR' LIMIT 1")->fetchColumn();
$unscopedUid = 999801;

// Ensure 2 teams exist for cross-scope testing
$teams = $db->query("SELECT value, center_id FROM team ORDER BY value ASC LIMIT 2")->fetchAll(PDO::FETCH_ASSOC);
$teamAId = isset($teams[0]) ? (int) $teams[0]['value'] : 1;
$teamBId = isset($teams[1]) ? (int) $teams[1]['value'] : ($teamAId + 1);
$centerAId = isset($teams[0]['center_id']) && (int) $teams[0]['center_id'] > 0 ? (int) $teams[0]['center_id'] : 1;
$centerBId = isset($teams[1]['center_id']) && (int) $teams[1]['center_id'] > 0 ? (int) $teams[1]['center_id'] : ($centerAId + 1);
if ($centerBId === $centerAId) {
    $centerBId = $centerAId + 99;
}

// Seed temporary synthetic user(s) in `user` + `role_scopes` for cross-scope & AUDITOR tests
$uTag = 'r7w9_t_' . substr((string) time(), -5);
$uIns = $db->prepare("INSERT INTO user (enabled, type, username, name, email, password, salt, admin, multi_factor, role_id) VALUES (1, 'simplerisk', ?, ?, ?, 'x', 'x', 0, 0, 0)");
$uIns->execute([$uTag . '_tl', 'R7W9 Team Lead', $uTag . '_tl@test.local']);
$teamScopedUid = (int) $db->lastInsertId();
$created['user_ids'][] = $teamScopedUid;

if ($teamLeadRoleId > 0) {
    $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, team_id) VALUES (?, ?, 'TEAM', ?)")
        ->execute([$teamScopedUid, $teamLeadRoleId, $teamAId]);
}

if ($auditorUid > 0) {
    $auditorSynthUid = $auditorUid;
} else {
    $uIns->execute([$uTag . '_aud', 'R7W9 Auditor', $uTag . '_aud@test.local']);
    $auditorSynthUid = (int) $db->lastInsertId();
    $created['user_ids'][] = $auditorSynthUid;
    if ($auditorRoleId > 0) {
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (?, ?, 'GLOBAL')")
            ->execute([$auditorSynthUid, $auditorRoleId]);
    }
}

try {
    // -------------------------------------------------------------------------
    // SEED SELF-CONTAINED FIXTURES ON mbrisk_test123
    // -------------------------------------------------------------------------
    $runTag = 'R7W9T' . substr((string) time(), -5);

    // 4 Enterprise Controls mirroring #10475 (#69 A.5.15, #72 A.5.18, #95 A.8.2, #99 A.8.15)
    $ecDefs = [
        [$runTag . '-A515', 'Test Access Control (A.5.15)', 'ISO/IEC 27001:2022', 'Org'],
        [$runTag . '-A518', 'Test Access Rights (A.5.18)', 'ISO/IEC 27001:2022', 'Org'],
        [$runTag . '-A82',  'Test Privileged Access (A.8.2)', 'ISO/IEC 27001:2022', 'Tech'],
        [$runTag . '-A815', 'Test Logging (A.8.15)', 'NIST CSF', 'Tech'],
    ];
    $ecIns = $db->prepare("INSERT INTO ce_control_library (control_id, title, framework, domain, status, approval_status, owner_user_id, version) VALUES (?, ?, ?, ?, 'active', 'approved', ?, 1)");
    foreach ($ecDefs as $d) {
        $ecIns->execute([$d[0], $d[1], $d[2], $d[3], $globalUid]);
        $created['ec_ids'][] = (int) $db->lastInsertId();
    }
    [$ec69, $ec72, $ec95, $ec99] = $created['ec_ids'];

    // 3 Legacy Controls: (1) #10475 mirror (4 mappings + pending/rejected), (2) Unmapped, (3) Out-of-scope CENTER B
    $fcIns = $db->prepare("INSERT INTO framework_controls (short_name, description, control_status, deleted) VALUES (?, ?, 1, 0)");
    $fcIns->execute([$runTag . ' Legacy #10475 Mirror', 'Mirrors #10475 traceability']);
    $fcMirror = (int) $db->lastInsertId();
    $created['fc_ids'][] = $fcMirror;

    $fcIns->execute([$runTag . ' Legacy Unmapped', 'No enterprise mappings']);
    $fcUnmapped = (int) $db->lastInsertId();
    $created['fc_ids'][] = $fcUnmapped;

    $fcIns->execute([$runTag . ' Legacy Center B Scoped', 'Restricted to Center B']);
    $fcCenterB = (int) $db->lastInsertId();
    $created['fc_ids'][] = $fcCenterB;

    $regIns = $db->prepare("INSERT INTO cm_legacy_control_registry (framework_control_id, source_type, classification, lifecycle_status, governance_status, mapping_eligible, scope_type, scope_id, scope_resolution_method, is_cm_bridge) VALUES (?, 'MANUAL', 'BUSINESS', 'REVIEW_REQUIRED', 'APPROVED', 1, ?, ?, 'GOVERNANCE_ASSIGNED', 0)");
    $regIns->execute([$fcMirror, 'TEAM', $teamAId]);
    $regMirror = (int) $db->lastInsertId();
    $created['reg_ids'][] = $regMirror;

    $regIns->execute([$fcUnmapped, 'GLOBAL', null]);
    $regUnmapped = (int) $db->lastInsertId();
    $created['reg_ids'][] = $regUnmapped;

    $regIns->execute([$fcCenterB, 'CENTER', $centerBId]);
    $regCenterB = (int) $db->lastInsertId();
    $created['reg_ids'][] = $regCenterB;

    // Seed Legacy–Enterprise Mappings on $regMirror: 4 APPROVED + 1 PROPOSED (on $ec99? No, active_pair_key unique, so seed 3 APPROVED + 1 PROPOSED + 1 REJECTED)
    // Wait: to test LT-01 (4 approved) AND LT-08 (pending + rejected), let's add 1 extra EC for PROPOSED!
    $ecIns->execute([$runTag . '-PEND', 'Test Pending Mapping Control', 'ISO/IEC 27001:2022', 'Org', $globalUid]);
    $ecPend = (int) $db->lastInsertId();
    $created['ec_ids'][] = $ecPend;

    $mapIns = $db->prepare("INSERT INTO cm_legacy_enterprise_map (legacy_registry_id, enterprise_control_id, enterprise_control_version, mapping_type, mapping_status, mapping_confidence, mapping_reason, maker_user_id, checker_user_id, approved_at, effective_from, version) VALUES (?, ?, 1, ?, ?, ?, 'R7-W9 test', ?, ?, ?, CURDATE(), ?)");
    foreach ([$ec69, $ec72, $ec95, $ec99] as $idx => $ecId) {
        $mapIns->execute([$regMirror, $ecId, 'PARTIAL', 'APPROVED', 0.5 + ($idx * 0.05), $globalUid, $globalUid + 1, date('Y-m-d H:i:s'), 1]);
        $created['map_ids'][] = (int) $db->lastInsertId();
    }
    // Pending (PROPOSED) mapping on $ecPend
    $mapIns->execute([$regMirror, $ecPend, 'RELATED', 'PROPOSED', 0.4, $globalUid, null, null, 1]);
    $created['map_ids'][] = (int) $db->lastInsertId();
    // Historical REJECTED mapping on $ec69 (version 2; active_pair_key is NULL for REJECTED)
    $mapIns->execute([$regMirror, $ec69, 'EQUIVALENT', 'REJECTED', 0.9, $globalUid, $globalUid + 1, null, 2]);
    $created['map_ids'][] = (int) $db->lastInsertId();

    // Seed Implementations:
    // - $ec69 -> Impl 1 (Team A, 2 Measures: M1 assessed w/o evidence, M2 not assessed)
    // - $ec69 -> Impl 2 (Team B, out-of-scope for $teamScopedUid!)
    // - $ec72 -> Impl 3 (Team A, 0 Measures — tests LT-06!)
    // - $ec95, $ec99 -> 0 Implementations
    $implIns = $db->prepare("INSERT INTO cm_control_implementations (library_control_id, library_version, scope_type, scope_id, primary_team_id, status, assessment_cycle) VALUES (?, 1, 'TEAM', ?, ?, 'active', 'quarterly')");
    $implIns->execute([$ec69, $teamAId, $teamAId]);
    $impl69A = (int) $db->lastInsertId();
    $created['impl_ids'][] = $impl69A;

    $implIns->execute([$ec69, $teamBId, $teamBId]);
    $impl69B = (int) $db->lastInsertId();
    $created['impl_ids'][] = $impl69B;

    $implIns->execute([$ec72, $teamAId, $teamAId]);
    $impl72A = (int) $db->lastInsertId();
    $created['impl_ids'][] = $impl72A;

    $itIns = $db->prepare("INSERT INTO cm_implementation_teams (implementation_id, team_id, assignment_type) VALUES (?, ?, ?)");
    $itIns->execute([$impl69A, $teamAId, 'PRIMARY']);
    if ($teamBId !== $teamAId) {
        $itIns->execute([$impl69A, $teamBId, 'SUPPORTING']);
    }
    $itIns->execute([$impl69B, $teamBId, 'PRIMARY']);
    $itIns->execute([$impl72A, $teamAId, 'PRIMARY']);

    // Seed 2 Measures + 2 versions in cm_control_measure_map (to test LT-11 duplicate path deduplication!)
    $mcIns = $db->prepare("INSERT INTO cm_measure_catalog (measure_code, measure_name, description, measure_type, default_criticality, lifecycle_status) VALUES (?, ?, 'Test measure desc', 'preventive', ?, 'approved')");
    $mcIns->execute([$runTag . '-M01', 'Logic Access RBAC Measure', 'critical']);
    $m1 = (int) $db->lastInsertId();
    $created['measure_ids'][] = $m1;

    $mcIns->execute([$runTag . '-M02', 'Physical Access Measure', 'normal']);
    $m2 = (int) $db->lastInsertId();
    $created['measure_ids'][] = $m2;

    $cmmIns = $db->prepare("INSERT INTO cm_control_measure_map (library_control_id, measure_id, is_mandatory, criticality, weight_l, weight_i, version, effective_from) VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE())");
    $cmmIns->execute([$ec69, $m1, 1, 'critical', 0.7000, 0.7000, 1]);
    $created['cmm_ids'][] = (int) $db->lastInsertId();
    // Duplicate active version 2 of same control-measure pair (tests LT-11 deduplication!)
    $cmmIns->execute([$ec69, $m1, 1, 'critical', 0.7500, 0.7500, 2]);
    $created['cmm_ids'][] = (int) $db->lastInsertId();
    $cmmIns->execute([$ec69, $m2, 0, 'normal', 0.2500, 0.2500, 1]);
    $created['cmm_ids'][] = (int) $db->lastInsertId();

    $imIns = $db->prepare("INSERT INTO cm_implementation_measures (implementation_id, measure_id, applicability, is_mandatory, owner_team_id, primary_team_mode, implementation_status) VALUES (?, ?, 'applicable', ?, ?, 'INHERITED', ?)");
    $imIns->execute([$impl69A, $m1, 1, $teamAId, 'IMPLEMENTED']);
    $im1 = (int) $db->lastInsertId();
    $created['im_ids'][] = $im1;

    $imIns->execute([$impl69A, $m2, 0, $teamAId, 'NOT_IMPLEMENTED']);
    $im2 = (int) $db->lastInsertId();
    $created['im_ids'][] = $im2;

    // Seed 1 Measure Assessment on $im1 with ZERO evidence (tests LT-10), and 0 Assessments on $im2 (tests LT-09)
    $maIns = $db->prepare("INSERT INTO cm_measure_assessments (implementation_measure_id, assessment_period, oce_l, oce_i, assessment_state, validation_status, workflow_status, assessor_id, approver_id, approved_at) VALUES (?, '2026-Q4', 0.8000, 0.8000, 'VALIDATED', 'VALIDATED', 'approved', ?, ?, NOW())");
    $maIns->execute([$im1, $globalUid, $globalUid + 1]);
    $created['ma_ids'][] = (int) $db->lastInsertId();

    // =========================================================================
    // PART A: CONTROL FAMILY TESTS (CF-01 .. CF-12)
    // =========================================================================
    echo "\n--- Part A: Control Family Tests (CF-01..CF-12) ---\n";

    // CF-01: Create valid Family
    $fam1Id = CmControlFamilyService::createFamily($db, [
        'family_code' => $runTag . '-IAM',
        'family_name' => 'Identity & Access Management',
        'description' => 'IAM controls family',
        'owner_team_id' => $teamAId,
        'lifecycle_status' => 'active',
    ], $globalUid);
    $created['family_ids'][] = $fam1Id;
    $auditCnt = (int) $db->query("SELECT COUNT(*) FROM cm_audit_log WHERE object_type = 'CONTROL_FAMILY' AND object_id = {$fam1Id} AND action = 'CREATE'")->fetchColumn();
    $assert('CF-01', $fam1Id > 0 && $auditCnt === 1, "Created family #{$fam1Id} with audit_log");

    // CF-02: Duplicate Family code rejected
    $dupCodeRejected = false;
    try {
        CmControlFamilyService::createFamily($db, [
            'family_code' => $runTag . '-IAM',
            'family_name' => 'Duplicate IAM',
        ], $globalUid);
    } catch (CmConflictException $e) {
        $dupCodeRejected = true;
    }
    $assert('CF-02', $dupCodeRejected, 'Duplicate family_code rejected with CmConflictException');

    // CF-03: Import existing Enterprise Control (source count unchanged)
    $ecCountBefore = (int) $db->query('SELECT COUNT(*) FROM ce_control_library')->fetchColumn();
    $impRes1 = CmControlFamilyService::importControlsToFamily($db, $fam1Id, [$ec69], $globalUid);
    $ecCountAfter = (int) $db->query('SELECT COUNT(*) FROM ce_control_library')->fetchColumn();
    $assert('CF-03', $impRes1['added'] === [$ec69] && $ecCountBefore === $ecCountAfter, 'Membership created; ce_control_library count unchanged');

    // CF-04: Import same Control twice -> no duplicate membership
    $impResDup = CmControlFamilyService::importControlsToFamily($db, $fam1Id, [$ec69], $globalUid);
    $activePairCnt = (int) $db->query("SELECT COUNT(*) FROM cm_control_family_map WHERE family_id = {$fam1Id} AND enterprise_control_id = {$ec69} AND membership_status = 'ACTIVE'")->fetchColumn();
    $assert('CF-04', $impResDup['added'] === [] && $impResDup['already_present'] === [$ec69] && $activePairCnt === 1, 'Idempotent repeat import; active count = 1');

    // CF-05: Import multiple Controls (both Enterprise Controls & Control Measures framework_controls)
    $impResMulti = CmControlFamilyService::importControlsToFamily($db, $fam1Id, [$ec72, $ec95], $globalUid);
    $fwImpRes = CmControlFamilyService::importFrameworkControlsToFamily($db, $fam1Id, [$fcMirror, $fcUnmapped], $globalUid);
    $fwImpDup = CmControlFamilyService::importFrameworkControlsToFamily($db, $fam1Id, [$fcMirror], $globalUid);
    $det1 = CmControlFamilyService::getFamilyDetail($db, $globalUid, $fam1Id);
    $assert('CF-05', count($impResMulti['added']) === 2 && count($fwImpRes['added']) === 2 && $fwImpDup['already_present'] === [$fcMirror] && $det1['total_controls'] === 2, 'Multi-import succeeded (EC + 2 Control Measures); idempotent repeat; total active Control Measures = 2');

    // CF-06: Search and filter Control Measures (framework_controls)
    $candNotIn = CmControlFamilyService::listImportCandidates($db, $globalUid, $fam1Id, [
        'q' => $runTag,
        'membership_filter' => 'not_in_family',
    ]);
    $candAll = CmControlFamilyService::listImportCandidates($db, $globalUid, $fam1Id, [
        'q' => $runTag,
        'membership_filter' => 'all',
    ]);
    $assert('CF-06', $candNotIn['total'] === 1 && (int) $candNotIn['rows'][0]['id'] === $fcCenterB && $candAll['total'] === 3, 'Search + membership filters accurate on framework_controls');

    // Verify Remove Control Measure from Family preserves framework_controls & registry
    CmControlFamilyService::removeFrameworkControlFromFamily($db, $fam1Id, $fcUnmapped, $globalUid, 'Remove test');
    $fcUnmappedStillExists = (int) $db->query("SELECT COUNT(*) FROM framework_controls WHERE id = {$fcUnmapped} AND deleted = 0")->fetchColumn();
    $det1AfterRem = CmControlFamilyService::getFamilyDetail($db, $globalUid, $fam1Id);
    $assert('CF-08b', $fcUnmappedStillExists === 1 && $det1AfterRem['total_controls'] === 1, 'Remove Control Measure from Family removes membership only; framework_controls row preserved');

    // Create 2nd Family for M:N multi-family testing (LT-04)
    $fam2Id = CmControlFamilyService::createFamily($db, [
        'family_code' => $runTag . '-SEC',
        'family_name' => 'Core Security Controls',
        'lifecycle_status' => 'active',
    ], $globalUid);
    $created['family_ids'][] = $fam2Id;
    CmControlFamilyService::importControlsToFamily($db, $fam2Id, [$ec69], $globalUid);

    // CF-07 & CF-08: Remove Control from Family (membership removed ONLY; source EC, Impls, Measures, Mappings preserved)
    CmControlFamilyService::removeControlFromFamily($db, $fam1Id, $ec69, $globalUid, 'Reclassification test');
    $ec69InFam1 = (int) $db->query("SELECT COUNT(*) FROM cm_control_family_map WHERE family_id = {$fam1Id} AND enterprise_control_id = {$ec69} AND membership_status = 'ACTIVE'")->fetchColumn();
    $ec69RemovedRow = (int) $db->query("SELECT COUNT(*) FROM cm_control_family_map WHERE family_id = {$fam1Id} AND enterprise_control_id = {$ec69} AND membership_status = 'REMOVED'")->fetchColumn();
    $assert('CF-07', $ec69InFam1 === 0 && $ec69RemovedRow === 1, 'Membership transitioned ACTIVE -> REMOVED');

    $ec69StillExists = (int) $db->query("SELECT COUNT(*) FROM ce_control_library WHERE id = {$ec69}")->fetchColumn();
    $implsStillExist = (int) $db->query("SELECT COUNT(*) FROM cm_control_implementations WHERE library_control_id = {$ec69}")->fetchColumn();
    $measuresStillExist = (int) $db->query("SELECT COUNT(*) FROM cm_implementation_measures WHERE implementation_id = {$impl69A}")->fetchColumn();
    $mapsStillExist = (int) $db->query("SELECT COUNT(*) FROM cm_legacy_enterprise_map WHERE enterprise_control_id = {$ec69}")->fetchColumn();
    $assert('CF-08', $ec69StillExists === 1 && $implsStillExist === 2 && $measuresStillExist === 2 && $mapsStillExist === 2, 'Source EC, Implementations, Measures, and Legacy Mappings 100% preserved');

    // Re-import $ec69 into $fam1Id so $ec69 belongs to BOTH $fam1Id and $fam2Id for LT-04!
    $reImp = CmControlFamilyService::importControlsToFamily($db, $fam1Id, [$ec69], $globalUid);
    $assert('CF-07b', $reImp['added'] === [$ec69], 'Re-import after removal succeeded cleanly');

    // CF-09: Unauthorized Family creation blocked
    $unauthCreateBlocked = false;
    try {
        CmControlFamilyService::createFamily($db, ['family_code' => $runTag . '-UNAUTH', 'family_name' => 'No Scope'], $unscopedUid);
    } catch (CmAuthorizationException $e) {
        $unauthCreateBlocked = true;
    }
    $auditorCannotManage = !rbac_can($auditorSynthUid, 'cm.catalog.manage');
    $assert('CF-09', $unauthCreateBlocked && $auditorCannotManage, 'Unscoped user & AUDITOR blocked from Family creation');

    // CF-10: Unauthorized membership removal blocked
    $unauthRemoveBlocked = false;
    try {
        CmControlFamilyService::removeControlFromFamily($db, $fam1Id, $ec69, $unscopedUid);
    } catch (CmAuthorizationException $e) {
        $unauthRemoveBlocked = true;
    }
    $assert('CF-10', $unauthRemoveBlocked && $auditorCannotManage, 'Unauthorized membership removal blocked');

    // CF-11: Invalid Control ID rejected
    $invalidIdRejected = false;
    try {
        CmControlFamilyService::importControlsToFamily($db, $fam1Id, [99999999], $globalUid);
    } catch (CmValidationException $e) {
        $invalidIdRejected = true;
    }
    $assert('CF-11', $invalidIdRejected, 'Non-existent Enterprise Control ID rejected');

    // CF-12: Concurrent duplicate import enforced at DB UNIQUE constraint (uq_cfm_active_pair)
    $dbUniqueBlocked = false;
    try {
        $db->prepare("INSERT INTO cm_control_family_map (family_id, enterprise_control_id, membership_status, added_by) VALUES (?, ?, 'ACTIVE', ?)")
            ->execute([$fam1Id, $ec69, $globalUid]);
    } catch (\PDOException $e) {
        $dbUniqueBlocked = ((int) ($e->errorInfo[1] ?? 0) === 1062);
    }
    $assert('CF-12', $dbUniqueBlocked, 'DB UNIQUE uq_cfm_active_pair blocks concurrent duplicate active memberships');

    // =========================================================================
    // PART B: LEGACY DETAILS TRACEABILITY TESTS (LT-01 .. LT-15)
    // =========================================================================
    echo "\n--- Part B: Legacy Details Traceability Tests (LT-01..LT-15) ---\n";

    $trace = CmTraceabilityService::getLegacyTraceability($db, $globalUid, $fcMirror);
    $mapsByEc = [];
    foreach ($trace['enterprise_mappings'] as $m) {
        $mapsByEc[(int) $m['enterprise_control_id']][] = $m;
    }

    // LT-01: Legacy #10475 mirror displays all 4 approved mappings
    $assert('LT-01', $trace['summary']['approved_mappings'] === 4 && isset($mapsByEc[$ec69], $mapsByEc[$ec72], $mapsByEc[$ec95], $mapsByEc[$ec99]), 'All 4 approved Enterprise Controls returned');

    // LT-02: Enterprise Control Family membership displayed
    $ec72Approved = $mapsByEc[$ec72][0];
    $assert('LT-02', count($ec72Approved['families']) === 1 && $ec72Approved['families'][0]['family_code'] === $runTag . '-IAM', 'Actual Family displayed for mapped control');

    // LT-03: Multiple Enterprise Controls mapped to one Legacy Control
    $assert('LT-03', $trace['summary']['total_mappings'] === 6, 'All mappings (4 approved + 1 proposed + 1 rejected) represented');

    // LT-04: Enterprise Control belonging to multiple Families (M:N) without duplication
    $ec69Approved = null;
    foreach ($mapsByEc[$ec69] as $row) {
        if ($row['mapping_status'] === 'APPROVED') {
            $ec69Approved = $row;
            break;
        }
    }
    $famCodes69 = array_map(static fn(array $f): string => $f['family_code'], $ec69Approved['families']);
    $assert('LT-04', count($famCodes69) === 2 && count(array_unique($famCodes69)) === 2, 'Both Families (' . implode(', ', $famCodes69) . ') displayed without duplication');

    // LT-05: Implementation with multiple Measures
    $impl69ARow = null;
    foreach ($ec69Approved['implementations'] as $imp) {
        if ((int) $imp['implementation_id'] === $impl69A) {
            $impl69ARow = $imp;
            break;
        }
    }
    $assert('LT-05', $impl69ARow !== null && count($impl69ARow['measures']) === 2, 'Implementation #A displays both dependent Measures');

    // LT-06: Implementation without Measures -> explicit empty array
    $assert('LT-06', count($ec72Approved['implementations']) === 1 && $ec72Approved['implementations'][0]['measures'] === [], 'Implementation without Measures returns explicit empty list');

    // LT-07: Enterprise Control without Family membership -> explicit empty array
    $ec99Approved = $mapsByEc[$ec99][0];
    $assert('LT-07', $ec99Approved['families'] === [] && $ec99Approved['implementations'] === [], 'Unassigned EC returns explicit empty families & implementations');

    // LT-08: Pending & Rejected mappings clearly distinguished (not approved)
    $pendRow = $mapsByEc[$ecPend][0] ?? null;
    $rejRow = null;
    foreach ($mapsByEc[$ec69] as $row) {
        if ($row['mapping_status'] === 'REJECTED') {
            $rejRow = $row;
            break;
        }
    }
    $assert('LT-08', $pendRow !== null && $pendRow['is_approved'] === false && $rejRow !== null && $rejRow['is_approved'] === false && $trace['summary']['non_approved_mappings'] === 2, 'PROPOSED & REJECTED mappings flagged is_approved=false');

    // LT-09 & LT-10 & LT-11: Measure status truth & duplicate path deduplication
    $msByCode = [];
    foreach ($impl69ARow['measures'] as $ms) {
        $msByCode[$ms['measure_code']] = $ms;
    }
    $ms1 = $msByCode[$runTag . '-M01'] ?? null;
    $ms2 = $msByCode[$runTag . '-M02'] ?? null;
    $assert('LT-09', $ms2 !== null && $ms2['definition_status'] === 'approved' && $ms2['implementation_status'] === 'NOT_IMPLEMENTED' && $ms2['assessment']['has_assessment'] === false && $ms2['assessment']['assessment_state'] === 'NOT_ASSESSED', 'Unassessed Measure truthfully shows NOT_ASSESSED');
    $assert('LT-10', $ms1 !== null && $ms1['assessment']['has_assessment'] === true && $ms1['assessment']['workflow_status'] === 'approved' && $ms1['evidence']['has_evidence'] === false && $ms1['evidence']['total_count'] === 0, 'Approved assessment with 0 evidence truthfully shows has_evidence=false');
    $assert('LT-11', count($impl69ARow['measures']) === 2 && $ms1['weight_l'] === 0.75, 'Duplicate cm_control_measure_map versions deduplicated (latest v2 weight 0.75 kept, zero duplicate rows)');

    // LT-12 & LT-13: Existing Legacy Detail API & UI renderer backward compatibility + Measures links preserved
    $legacyDetail = CmLegacyControlService::getDetail($db, $globalUid, $fcMirror);
    $countsBatch = CmTraceabilityService::getLegacyMappingCountsBatch($db, $globalUid, [$fcMirror, $fcUnmapped]);
    $unmappedTrace = CmTraceabilityService::getLegacyTraceability($db, $globalUid, $fcUnmapped);
    $assert('LT-12', isset($legacyDetail['registry'], $legacyDetail['enterprise_mappings']) && $unmappedTrace['enterprise_mappings'] === [] && ($countsBatch[$fcMirror]['approved'] ?? 0) === 4 && ($countsBatch[$fcUnmapped]['total'] ?? -1) === 0, 'Existing getDetail(), unmapped empty state, and batch counts intact');

    $renderedHtml = display_control_detail_tabs_view(
        ['id' => $fcMirror, 'short_name' => 'Test', 'description' => 'Desc', 'control_status' => 1, 'control_owner_name' => 'Admin'],
        null,
        ['traceability_enabled' => true, 'legacy_mapping_counts_by_control' => $countsBatch]
    );
    $assert('LT-13', str_contains($renderedHtml, 'r7-legacy-traceability-card') && str_contains($renderedHtml, '4 Approved Mappings') && str_contains($renderedHtml, 'control-view-tab-effectiveness-') && str_contains($renderedHtml, 'control-view-tab-legacy-'), 'Legacy Details preserves existing tabs and renders Traceability mount');

    // LT-14: Unauthorized / unscoped user blocked
    $lt14Blocked = false;
    try {
        CmTraceabilityService::getLegacyTraceability($db, $unscopedUid, $fcMirror);
    } catch (CmAuthorizationException $e) {
        $lt14Blocked = true;
    }
    $assert('LT-14', $lt14Blocked, 'Unscoped/unauthorized user blocked with CmAuthorizationException');

    // LT-15: Cross-scope access blocked + Implementation scope filtering enforced
    $crossScopeBlocked = false;
    try {
        CmTraceabilityService::getLegacyTraceability($db, $teamScopedUid, $fcCenterB);
    } catch (CmAuthorizationException $e) {
        $crossScopeBlocked = true;
    }
    $teamATrace = CmTraceabilityService::getLegacyTraceability($db, $teamScopedUid, $fcMirror);
    $teamAImplIds = [];
    foreach ($teamATrace['enterprise_mappings'] as $m) {
        foreach ($m['implementations'] as $imp) {
            $teamAImplIds[] = (int) $imp['implementation_id'];
        }
    }
    $teamAImplIds = array_values(array_unique($teamAImplIds));
    $assert('LT-15', $crossScopeBlocked && in_array($impl69A, $teamAImplIds, true) && !in_array($impl69B, $teamAImplIds, true), 'Cross-scope Legacy Control blocked; out-of-scope Team B Implementation filtered out');

    // =========================================================================
    // PART C: PERFORMANCE BENCHMARKS (Target p95 < 300 ms)
    // =========================================================================
    echo "\n--- Part C: Performance Benchmarks (20 iterations each, target p95 < 300 ms) ---\n";
    $bench = static function (string $label, callable $fn) use ($assert): void {
        $times = [];
        for ($i = 0; $i < 20; $i++) {
            $t0 = microtime(true);
            $fn();
            $times[] = (microtime(true) - $t0) * 1000.0;
        }
        sort($times);
        $p50 = $times[9];
        $p95 = $times[18];
        $max = $times[19];
        $assert("PERF-{$label}", $p95 < 300.0, sprintf('p50=%.2fms p95=%.2fms max=%.2fms', $p50, $p95, $max));
    };

    $bench('listFamilies', static fn() => CmControlFamilyService::listFamilies($db, $globalUid, ['limit' => 25, 'offset' => 0]));
    $bench('getFamilyDetail', static fn() => CmControlFamilyService::getFamilyDetail($db, $globalUid, $fam1Id));
    $bench('listImportCandidates', static fn() => CmControlFamilyService::listImportCandidates($db, $globalUid, $fam1Id, ['limit' => 50]));
    $bench('getLegacyTraceability', static fn() => CmTraceabilityService::getLegacyTraceability($db, $globalUid, $fcMirror));
    $bench('getLegacyMappingCountsBatch', static fn() => CmTraceabilityService::getLegacyMappingCountsBatch($db, $globalUid, [$fcMirror, $fcUnmapped, $fcCenterB]));

} finally {
    // Clean up all synthetic test fixtures on mbrisk_test123 (cm_audit_log intentionally immutable)
    $delIn = static function (PDO $db, string $table, string $col, array $ids): void {
        if ($ids === []) {
            return;
        }
        $in = implode(',', array_map('intval', $ids));
        $db->exec("DELETE FROM `{$table}` WHERE `{$col}` IN ({$in})");
    };

    $delIn($db, 'cm_measure_assessments', 'id', $created['ma_ids']);
    $delIn($db, 'cm_implementation_measures', 'id', $created['im_ids']);
    $delIn($db, 'cm_control_measure_map', 'id', $created['cmm_ids']);
    $delIn($db, 'cm_implementation_teams', 'implementation_id', $created['impl_ids']);
    $delIn($db, 'cm_control_implementations', 'id', $created['impl_ids']);
    $delIn($db, 'cm_measure_catalog', 'id', $created['measure_ids']);
    $delIn($db, 'cm_control_family_framework_map', 'family_id', $created['family_ids']);
    $delIn($db, 'cm_control_family_map', 'family_id', $created['family_ids']);
    $delIn($db, 'cm_control_families', 'id', $created['family_ids']);
    $delIn($db, 'cm_legacy_enterprise_map', 'id', $created['map_ids']);
    $delIn($db, 'cm_legacy_control_registry', 'id', $created['reg_ids']);
    $delIn($db, 'ce_control_library', 'id', $created['ec_ids']);
    $delIn($db, 'framework_controls', 'id', $created['fc_ids']);
    $delIn($db, 'role_scopes', 'user_id', $created['user_ids']);
    $delIn($db, 'user', 'value', $created['user_ids']);
    db_close($db);
}

echo "\n=== SUMMARY: {$passed} PASSED, {$failed} FAILED ===\n";
exit($failed > 0 ? 1 : 0);
