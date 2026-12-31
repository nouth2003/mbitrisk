<?php
declare(strict_types=1);

/**
 * Targeted Remediation Verification Suite for REM-01, REM-02, REM-05, REM-06, REM-08.
 * MUST run ONLY against disposable DB_DATABASE=mbrisk_legacy_rem_test (NEVER mbriskdata!).
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_legacy_rem_test') {
    fwrite(STDERR, "ABORT: Must run with DB_DATABASE=mbrisk_legacy_rem_test (got '{$targetDb}').\n");
    exit(2);
}

define('IN_SIMPLERISK', true);
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/governance.php');
require_once realpath(__DIR__ . '/../includes/ce_pipeline.php');
require_once realpath(__DIR__ . '/../includes/cm/CmAuditService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmScopeService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyControlReadOnlyGuard.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyControlService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyCutoverGuard.php');
require_once realpath(__DIR__ . '/../includes/cm/CmRiskMappingAndAdapterService.php');

use Cm\CmAuthorizationException;
use Cm\CmConflictException;
use Cm\CmLegacyControlReadOnlyGuard;
use Cm\CmLegacyControlService;
use Cm\CmLegacyCutoverGuard;
use Cm\CmRiskMappingAndAdapterService;
use Cm\CmValidationException;

$db = db_open();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
if ($dbName !== 'mbrisk_legacy_rem_test') {
    fwrite(STDERR, "ABORT: Connected to '{$dbName}', expected mbrisk_legacy_rem_test!\n");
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

echo "=== Phase 2 Remediation Verification Suite (DB: {$dbName}) ===\n";

// Seed synthetic roles, scopes, teams, risks, controls, and registry rows
$db->exec("DELETE FROM cm_risk_control_assessments");
$db->exec("DELETE FROM cm_risk_control_mappings");
$db->exec("DELETE FROM cm_control_assessments");
$db->exec("DELETE FROM cm_control_implementations");
$db->exec("DELETE FROM cm_legacy_enterprise_map");
$db->exec("DELETE FROM cm_legacy_control_registry");
$db->exec("DELETE FROM risk_control_effectiveness");
$db->exec("DELETE FROM framework_controls");
$db->exec("DELETE FROM risks");
$db->exec("DELETE FROM role_scopes");
$db->exec("DELETE FROM team");
$db->exec("DELETE FROM centers");
$db->exec("DELETE FROM ce_control_library");
$db->exec("DELETE FROM roles WHERE id IN (44, 45, 49)");
$db->exec("DELETE FROM user WHERE value IN (901, 902, 903, 904)");

$db->exec("INSERT INTO roles (id, name, slug) VALUES (44, 'Synthetic Global', 'global_admin'), (45, 'Synthetic Center', 'center_mgr'), (49, 'Synthetic Team', 'team_lead')");
$db->exec("INSERT INTO user (value, username, name, email, password, enabled, role_id) VALUES
    (901, 'syn_global_1', 'Synthetic Global 1', 'g1@test.local', 'x', 1, 44),
    (902, 'syn_global_2', 'Synthetic Global 2', 'g2@test.local', 'x', 1, 44),
    (903, 'syn_center_1', 'Synthetic Center 1', 'c1@test.local', 'x', 1, 45),
    (904, 'syn_team_1',   'Synthetic Team 1',   't1@test.local', 'x', 1, 49)");
$db->exec("INSERT INTO centers (id, name, prefix) VALUES (101, 'Center A', 'CA'), (102, 'Center B', 'CB')");
$db->exec("INSERT INTO team (value, name, center_id) VALUES (201, 'Team A1', 101), (202, 'Team B1', 102)");
$db->exec("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES
    (901, 44, 'GLOBAL', NULL, NULL),
    (902, 44, 'GLOBAL', NULL, NULL),
    (903, 45, 'CENTER', 101, NULL),
    (904, 49, 'TEAM', NULL, 201)");

$prevMode = (string) $db->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$db->exec("SET SESSION sql_mode = ''");
$db->exec("INSERT INTO risks (id, risk_code, subject, status, center_id) VALUES
    (5001, 'CA-5001', 'Synthetic Risk Center A', 'New', 101),
    (5002, 'CB-5002', 'Synthetic Risk Center B', 'New', 102)");
$db->prepare('SET SESSION sql_mode = :m')->execute([':m' => $prevMode]);

$db->exec("INSERT INTO framework_controls (id, short_name, description, is_implicit, definition_source, deleted) VALUES
    (6001, '[SYN] Center A Implicit', 'Synthetic A', 1, 'manual', 0),
    (6002, '[SYN] Center B Implicit', 'Synthetic B', 1, 'manual', 0),
    (6003, 'Unassigned Manual Control', 'Substantive manual', 0, 'manual', 0)");
$db->exec("INSERT INTO framework_controls (id, short_name, description, is_implicit, definition_source, control_origin, deleted) VALUES
    (6004, 'Enterprise Bridge', 'CC-01 Bridge', 0, 'manual', 'cm_bridge', 0)");

$db->exec("INSERT INTO cm_legacy_control_registry (id, framework_control_id, source_type, classification, lifecycle_status, governance_status, mapping_eligible, scope_type, scope_id, scope_resolution_method, is_cm_bridge) VALUES
    (1, 6001, 'SYNTHETIC', 'PLACEHOLDER', 'ACTIVE', 'NOT_READY', 0, 'CENTER', 101, 'VERIFIED_RISK', 0),
    (2, 6002, 'SYNTHETIC', 'PLACEHOLDER', 'ACTIVE', 'NOT_READY', 0, 'CENTER', 102, 'VERIFIED_RISK', 0),
    (3, 6003, 'MANUAL', 'BUSINESS', 'REVIEW_REQUIRED', 'NOT_READY', 1, 'UNASSIGNED', NULL, 'UNRESOLVED', 0)");

$db->exec("INSERT INTO ce_control_library (id, control_id, title, framework, domain, approval_status, version) VALUES
    (701, 'ISO27001-A.5.15', 'Access Control', 'ISO/IEC 27001:2022', 'Org', 'approved', 1)");

// --- REM-01: Legacy DataTable & get_framework_controls_* Scope Enforcement ---
$_SESSION['uid'] = 901; // GLOBAL
$cntGlobal = get_framework_controls_count(false, 901);
$listGlobal = get_framework_controls_by_filter();
$assert('REM-01-GLOBAL', $cntGlobal === 3 && count($listGlobal) === 3, "GLOBAL sees 3 non-bridge controls (bridge #6004 excluded)");

$_SESSION['uid'] = 903; // CENTER 101
$cntCenterA = get_framework_controls_count(false, 903);
$listCenterA = get_framework_controls_by_filter();
$idsCenterA = array_map(static fn($r) => (int) $r['id'], $listCenterA);
$assert('REM-01-CENTER-IN', $cntCenterA === 1 && $idsCenterA === [6001], "CENTER 101 sees ONLY in-scope #6001 (0 UNASSIGNED, 0 Center B)");

$_SESSION['uid'] = 904; // TEAM 201 (no TEAM-scoped controls)
$cntTeamA = get_framework_controls_count(false, 904);
$listTeamA = get_framework_controls_by_filter();
$assert('REM-01-TEAM-UNASSIGNED', $cntTeamA === 0 && count($listTeamA) === 0, "TEAM 201 sees 0 UNASSIGNED & 0 out-of-scope controls");

$_SESSION['uid'] = 999999; // No scope
$cntNoScope = get_framework_controls_count(false, 999999);
$listNoScope = get_framework_controls_by_filter();
$assert('REM-01-NOSCOPE', $cntNoScope === 0 && count($listNoScope) === 0, "No-scope user fails closed (0 rows, 0 count)");

$_SESSION['uid'] = 0; // Unauthenticated
$cntUnauth = get_framework_controls_count(false, 0);
$assert('REM-01-UNAUTH', $cntUnauth === 0, "Unauthenticated user fails closed (0 count)");

// --- REM-05: Fail-Closed Read-Only Feature Flag ---
$db->exec("INSERT INTO settings (name, value) VALUES ('gov_legacy_readonly_enabled', '1') ON DUPLICATE KEY UPDATE value = '1'");
$assert('REM-05-FLAG-1', CmLegacyControlReadOnlyGuard::isReadOnlyEnabled($db) === true, "Flag='1' -> true");

$db->exec("UPDATE settings SET value = '0' WHERE name = 'gov_legacy_readonly_enabled'");
$assert('REM-05-FLAG-0', CmLegacyControlReadOnlyGuard::isReadOnlyEnabled($db) === false, "Flag='0' -> false");

$bridgeStillBlocked = false;
try {
    CmLegacyControlReadOnlyGuard::assertLegacyMutable($db, 6004, 901, 'TEST', 'LEGACY_UI');
} catch (CmAuthorizationException $e) {
    $bridgeStillBlocked = true;
}
$assert('REM-05-BRIDGE-OFF', $bridgeStillBlocked, "cm_bridge #6004 still unconditionally blocked when Flag='0'");

$db->exec("DELETE FROM settings WHERE name = 'gov_legacy_readonly_enabled'");
$assert('REM-05-MISSING', CmLegacyControlReadOnlyGuard::isReadOnlyEnabled($db) === true, "Missing flag fails CLOSED (true)");

$db->exec("INSERT INTO settings (name, value) VALUES ('gov_legacy_readonly_enabled', 'corrupt_val')");
$assert('REM-05-INVALID', CmLegacyControlReadOnlyGuard::isReadOnlyEnabled($db) === true, "Invalid flag value fails CLOSED (true)");

$db->exec("UPDATE settings SET value = '1' WHERE name = 'gov_legacy_readonly_enabled'");

// --- REM-06: Explicit Scope Validation on Mapping State Transitions ---
$mapId = CmLegacyControlService::proposeMapping($db, 3, 701, 'EQUIVALENT', 'Test mapping #6003 -> A.5.15', 901, 0.95);
$centerApproveBlocked = false;
try {
    CmLegacyControlService::approveMapping($db, $mapId, 903, 1); // CENTER user
} catch (CmAuthorizationException $e) {
    $centerApproveBlocked = true;
}
$assert('REM-06-CENTER-APPROVE', $centerApproveBlocked, "CENTER checker blocked from approving mapping");

$teamApproveBlocked = false;
try {
    CmLegacyControlService::approveMapping($db, $mapId, 904, 1); // TEAM user
} catch (CmAuthorizationException $e) {
    $teamApproveBlocked = true;
}
$assert('REM-06-TEAM-APPROVE', $teamApproveBlocked, "TEAM checker blocked from approving mapping");

$unauthApproveBlocked = false;
try {
    CmLegacyControlService::approveMapping($db, $mapId, 0, 1);
} catch (CmAuthorizationException $e) {
    $unauthApproveBlocked = true;
}
$assert('REM-06-UNAUTH', $unauthApproveBlocked, "Unauthenticated checker blocked");

$sodBlocked = false;
try {
    CmLegacyControlService::approveMapping($db, $mapId, 901, 1); // Maker = 901
} catch (CmAuthorizationException $e) {
    $sodBlocked = true;
}
$assert('REM-06-SOD', $sodBlocked, "Maker cannot approve own proposal");

CmLegacyControlService::approveMapping($db, $mapId, 902, 1); // Distinct GLOBAL checker
$assert('REM-06-GLOBAL-APPROVE', true, "Distinct GLOBAL checker uid=902 approved mapping");

$centerRevokeBlocked = false;
try {
    CmLegacyControlService::revokeMapping($db, $mapId, 903, 2, 'Should fail');
} catch (CmAuthorizationException $e) {
    $centerRevokeBlocked = true;
}
$assert('REM-06-CENTER-REVOKE', $centerRevokeBlocked, "CENTER checker blocked from revoking mapping");

CmLegacyControlService::revokeMapping($db, $mapId, 902, 2, 'Valid GLOBAL revocation');
$assert('REM-06-GLOBAL-REVOKE', true, "Distinct GLOBAL checker uid=902 revoked mapping");

// --- REM-02: Atomic Double-Count Guard inside syncApprovedAssessmentToRce() & Authoritative Shadow ---
$db->exec("INSERT INTO settings (name, value) VALUES ('cm_ce_live_sync_enabled', '1') ON DUPLICATE KEY UPDATE value = '1'");
$db->exec("INSERT INTO risk_control_effectiveness (id, risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, ce_source) VALUES (8001, 5001, 6001, 0.7000, 0.7000, 'current', 'manual')");
$db->exec("INSERT INTO cm_control_implementations (id, library_control_id, library_version, scope_type, scope_id, primary_team_id, framework_control_id, status, created_by) VALUES (1, 701, 1, 'ORGANIZATION', 0, 201, 6004, 'active', 901)");
$db->exec("INSERT INTO cm_risk_control_mappings (id, risk_id, library_control_id, implementation_id, stage, applicability, coverage_l, coverage_i, workflow_status, created_by) VALUES (1, 5001, 701, 1, 'current', 'applicable', 1.0000, 1.0000, 'approved', 901)");
$db->exec("INSERT INTO cm_control_assessments (id, implementation_id, assessment_period, weighted_oce_l, weighted_oce_i, weights_snapshot_json, final_oce_l, final_oce_i, workflow_status, valid_until, submitted_by, approved_by) VALUES (1, 1, '2026-Q4', 0.6000, 0.6000, '{}', 0.6000, 0.6000, 'approved', '2027-12-31', 901, 902)");

// Direct service call to syncApprovedAssessmentToRce(..., false) MUST be blocked atomically!
$directBlocked = false;
try {
    CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce($db, 1, 1, 901, 902, false);
} catch (CmValidationException $e) {
    $directBlocked = str_contains($e->getMessage(), 'DOUBLE_COUNT_SYNTHETIC_CATCHALL');
}
$rceAfterBlock = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
$rcaAfterBlock = (int) $db->query('SELECT COUNT(*) FROM cm_risk_control_assessments')->fetchColumn();
$assert('REM-02-DIRECT-BYPASS', $directBlocked && $rceAfterBlock === 1 && $rcaAfterBlock === 0, "Direct syncApprovedAssessmentToRce blocked atomically; 0 partial RCA/RCE writes");

// Invalid IDs fail closed
$invalidGuard = false;
try {
    CmLegacyCutoverGuard::checkDoubleCountRisk($db, 0, 701, 'current', false);
} catch (CmValidationException $e) {
    $invalidGuard = true;
}
$assert('REM-02-FAILCLOSED', $invalidGuard, "Invalid risk_id=0 fails closed");

// Shadow reconciliation delegates to compute_ce_pipeline_stages() & is strictly read-only + deterministic
$sh1 = CmLegacyCutoverGuard::runShadowReconciliation($db, 5001, 1, 1);
$sh2 = CmLegacyCutoverGuard::runShadowReconciliation($db, 5001, 1, 1);
$expectedLegacy = compute_ce_pipeline_stages([[
    'id' => 8001, 'control_id' => 6001, 'effectiveness_likelihood' => 0.7, 'effectiveness_impact' => 0.7, 'ce_confidence' => 1.0, 'status' => 'current'
]], []);
$expectedProposed = compute_ce_pipeline_stages([[
    'control_id' => 6004, 'effectiveness_likelihood' => 0.6, 'effectiveness_impact' => 0.6, 'ce_likelihood' => 0.6, 'ce_impact' => 0.6, 'ce_confidence' => 1.0, 'status' => 'current'
]], []);
$rceAfterShadow = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
$assert('REM-02-SHADOW-PIPELINE',
    $sh1['ce_pipeline_version'] === 'phase4_unified'
    && abs($sh1['legacy_ce_l'] - round((float) $expectedLegacy['CE_L_current'], 4)) < 1e-6
    && abs($sh1['proposed_cm_ce_l'] - round((float) $expectedProposed['CE_L_current'], 4)) < 1e-6
    && $sh1['reconciliation_hash'] === $sh2['reconciliation_hash']
    && $rceAfterShadow === 1,
    "Shadow matches compute_ce_pipeline_stages (v={$sh1['ce_pipeline_version']}, leg={$sh1['legacy_ce_l']}, prop={$sh1['proposed_cm_ce_l']}), deterministic, 0 DB writes"
);

// --- REM-08: Verify import_controls.php hides GET form when locked ---
$impSrc = file_get_contents(realpath(__DIR__ . '/../governance/import_controls.php'));
$assert('REM-08-LOCKED-GET',
    str_contains((string) $impSrc, 'CmLegacyControlReadOnlyGuard::isReadOnlyEnabled($roCheckDb)')
    && str_contains((string) $impSrc, 'Legacy Control Import Disabled (Read-Only Mode)'),
    "governance/import_controls.php conditionally hides upload form and displays Read-Only notice when locked"
);

db_close($db);
echo "\nSUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed > 0 ? 1 : 0);
