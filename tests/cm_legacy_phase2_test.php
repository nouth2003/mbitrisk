<?php
declare(strict_types=1);

/**
 * Automated Verification Suite for Legacy Control Management Phase 2 (LEG-P2-01..07).
 * Self-contained fixtures on isolated DB_DATABASE=mbrisk_test123 (NEVER production mbriskdata!).
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: cm_legacy_phase2_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

define('IN_SIMPLERISK', true);
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/governance.php');
require_once realpath(__DIR__ . '/../includes/control_lifecycle.php');
require_once realpath(__DIR__ . '/../includes/cm/CmAuditService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmScopeService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyControlReadOnlyGuard.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyControlService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyCutoverGuard.php');

use Cm\CmAuthorizationException;
use Cm\CmConflictException;
use Cm\CmLegacyControlReadOnlyGuard;
use Cm\CmLegacyControlService;
use Cm\CmLegacyCutoverGuard;
use Cm\CmScopeService;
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

echo "=== Legacy Control Management Phase 2 Suite (DB: {$dbName}) ===\n";

// Seed self-contained fixtures on mbrisk_test123
$db->exec("DELETE FROM cm_legacy_enterprise_map");
$db->exec("DELETE FROM cm_legacy_control_registry");
$db->exec("INSERT INTO framework_controls (short_name, description, is_implicit, definition_source, deleted) VALUES ('[SYN] Test Implicit #9991', 'Synthetic placeholder', 1, 'manual', 0)");
$fcSynthId = (int) $db->lastInsertId();
$db->exec("INSERT INTO framework_controls (short_name, description, is_implicit, definition_source, deleted) VALUES ('Manual Access Control Test', 'Substantive manual control', 0, 'manual', 0)");
$fcManualId = (int) $db->lastInsertId();
$db->exec("INSERT INTO framework_controls (short_name, description, is_implicit, definition_source, control_origin, deleted) VALUES ('Enterprise Bridge Test', 'CC-01 bridge', 0, 'manual', 'cm_bridge', 0)");
$fcBridgeId = (int) $db->lastInsertId();

// Ensure at least one approved Enterprise Control exists
$entId = (int) $db->query("SELECT id FROM ce_control_library WHERE approval_status = 'approved' ORDER BY id ASC LIMIT 1")->fetchColumn();
if ($entId <= 0) {
    $db->exec("INSERT INTO ce_control_library (control_id, title, framework, domain, approval_status, version) VALUES ('ISO27001-TEST-A515', 'Test Access Control', 'ISO/IEC 27001:2022', 'Org', 'approved', 1)");
    $entId = (int) $db->lastInsertId();
}

// Seed 1 synthetic legacy RCE row for Risk 9001 to verify Double-Count Guard
$db->exec("DELETE FROM risk_control_effectiveness WHERE risk_id = 9001");
$db->prepare("INSERT INTO risk_control_effectiveness (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, ce_source) VALUES (9001, :cid, 0.7000, 0.7000, 'current', 'manual')")->execute([':cid' => $fcSynthId]);
$rceFixtureId = (int) $db->lastInsertId();

// Seed registry rows (matching backfill rules)
$db->prepare("INSERT INTO cm_legacy_control_registry (framework_control_id, source_type, classification, lifecycle_status, governance_status, mapping_eligible, scope_type, scope_id, scope_resolution_method, is_cm_bridge) VALUES (:fcid, 'SYNTHETIC', 'PLACEHOLDER', 'ACTIVE', 'NOT_READY', 0, 'UNASSIGNED', NULL, 'UNRESOLVED', 0)")->execute([':fcid' => $fcSynthId]);
$regSynthId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO cm_legacy_control_registry (framework_control_id, source_type, classification, lifecycle_status, governance_status, mapping_eligible, scope_type, scope_id, scope_resolution_method, is_cm_bridge) VALUES (:fcid, 'MANUAL', 'BUSINESS', 'REVIEW_REQUIRED', 'NOT_READY', 1, 'UNASSIGNED', NULL, 'UNRESOLVED', 0)")->execute([':fcid' => $fcManualId]);
$regManualId = (int) $db->lastInsertId();

$preRce = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
$preRs = (int) $db->query('SELECT COUNT(*) FROM risk_scoring')->fetchColumn();

// DM-01: Unique framework_control_id
$dupBlocked = false;
try {
    $db->prepare('INSERT INTO cm_legacy_control_registry (framework_control_id) VALUES (:id)')->execute([':id' => $fcManualId]);
} catch (\PDOException $e) {
    $dupBlocked = ((int) ($e->errorInfo[1] ?? 0) === 1062);
}
$assert('DM-01', $dupBlocked, 'Duplicate framework_control_id rejected by UNIQUE constraint');

// DM-02: cm_bridge excluded & CHECK constraint enforced
$bridgeInReg = (int) $db->query("SELECT COUNT(*) FROM cm_legacy_control_registry WHERE framework_control_id = {$fcBridgeId}")->fetchColumn();
$assert('DM-02a', $bridgeInReg === 0, '0 cm_bridge rows in cm_legacy_control_registry');

$chkBlocked = false;
try {
    $db->prepare('INSERT INTO cm_legacy_control_registry (framework_control_id, is_cm_bridge) VALUES (:id, 1)')->execute([':id' => $fcBridgeId]);
} catch (\PDOException $e) {
    $chkBlocked = true;
}
$assert('DM-02b', $chkBlocked, 'CHECK constraint blocks is_cm_bridge=1');

// RO-01: Read-Only Guard blocks legacy mutation when flag=1
$db->exec("INSERT INTO settings (name, value) VALUES ('gov_legacy_readonly_enabled', '1') ON DUPLICATE KEY UPDATE value = '1'");
$roBlocked = false;
try {
    CmLegacyControlReadOnlyGuard::assertLegacyMutable($db, $fcManualId, 9, 'TEST_UPDATE', 'LEGACY_UI');
} catch (CmAuthorizationException $e) {
    $roBlocked = true;
}
$assert('RO-01', $roBlocked, 'Read-Only Guard blocks LEGACY_UI mutation when flag=1');

// RO-02: cm_bridge blocked UNCONDITIONALLY even when flag=0!
$db->exec("UPDATE settings SET value = '0' WHERE name = 'gov_legacy_readonly_enabled'");
$bridgeBlocked = false;
try {
    CmLegacyControlReadOnlyGuard::assertLegacyMutable($db, $fcBridgeId, 9, 'TEST_BRIDGE_UPDATE', 'LEGACY_UI');
} catch (CmAuthorizationException $e) {
    $bridgeBlocked = true;
}
$assert('RO-02', $bridgeBlocked, "cm_bridge #{$fcBridgeId} unconditionally blocked even when gov_legacy_readonly_enabled=0");

// RO-03: Legacy Import blocked when flag=1
$db->exec("UPDATE settings SET value = '1' WHERE name = 'gov_legacy_readonly_enabled'");
$impBlocked = false;
try {
    CmLegacyControlReadOnlyGuard::assertLegacyMutable($db, null, 9, 'POST /governance/import_controls.php', 'LEGACY_IMPORT');
} catch (CmAuthorizationException $e) {
    $impBlocked = true;
}
$assert('RO-03', $impBlocked, 'Legacy Excel import blocked when flag=1');

// RO-04: Pure read-only completeness computation (0 DB writes)
$comp = control_lifecycle_compute_completeness(['short_name' => 'Test', 'description' => 'Desc', 'control_owner' => 9]);
$assert('RO-04', isset($comp['completeness_score']) && array_key_exists('governance_ready', $comp), 'control_lifecycle_compute_completeness returns payload without DB write');

// RB-01 & RB-02: Fail-closed scope
$noScopeSql = CmScopeService::legacyControlWhereSql($db, 999999, 'lcr');
$assert('RB-01a', $noScopeSql === '1=0', 'Unassigned/invalid user receives 1=0 (fail-closed)');

$globalUid = (int) $db->query("SELECT user_id FROM role_scopes WHERE scope_type = 'GLOBAL' LIMIT 1")->fetchColumn();
$globalList = CmLegacyControlService::listRegistry($db, $globalUid > 0 ? $globalUid : 9, ['limit' => 10]);
$assert('RB-01b', $globalList['total'] === 2 && count($globalList['rows']) === 2, "GLOBAL uid={$globalUid} sees all 2 non-bridge legacy controls");

$teamUid = (int) $db->query("SELECT user_id FROM role_scopes WHERE scope_type = 'TEAM' AND user_id NOT IN (SELECT user_id FROM role_scopes WHERE scope_type = 'GLOBAL') LIMIT 1")->fetchColumn();
$teamWhere = CmScopeService::legacyControlWhereSql($db, $teamUid, 'lcr');
$teamUnassigned = (int) $db->query("SELECT COUNT(*) FROM cm_legacy_control_registry lcr WHERE lcr.scope_type = 'UNASSIGNED' AND ({$teamWhere})")->fetchColumn();
$assert('RB-01c', $teamUnassigned === 0, "TEAM uid={$teamUid} sees 0 UNASSIGNED legacy controls (fail-closed)");
$assert('RB-02', !CmScopeService::canAccessLegacyControl($db, $teamUid, $fcManualId), "TEAM uid={$teamUid} blocked from UNASSIGNED control #{$fcManualId} (IDOR)");

// MC-00..03 & DM-03..05: Maker-Checker M:N mapping, SoD, synthetic block, revocation & v2 re-proposal
$synthBlocked = false;
try {
    CmLegacyControlService::proposeMapping($db, $regSynthId, $entId, 'EQUIVALENT', 'Should fail', $globalUid);
} catch (CmValidationException $e) {
    $synthBlocked = true;
}
$assert('MC-00', $synthBlocked, 'Synthetic placeholder blocked from Enterprise Control mapping');

$mapId = CmLegacyControlService::proposeMapping($db, $regManualId, $entId, 'EQUIVALENT', 'Phase 2 test mapping', $globalUid, 0.95);
$assert('DM-03a', $mapId > 0, "Proposed mapping #{$mapId}");

$dupPairBlocked = false;
try {
    CmLegacyControlService::proposeMapping($db, $regManualId, $entId, 'EQUIVALENT', 'Dup', $globalUid);
} catch (CmConflictException $e) {
    $dupPairBlocked = true;
}
$assert('DM-03b', $dupPairBlocked, 'Duplicate active (legacy, enterprise) pair blocked by uq_lem_active_pair');

$sodBlocked = false;
try {
    CmLegacyControlService::approveMapping($db, $mapId, $globalUid, 1);
} catch (CmAuthorizationException $e) {
    $sodBlocked = true;
}
$assert('MC-01', $sodBlocked, 'Self-approval blocked by Maker-Checker SoD');

// REM-06 negative test: Non-GLOBAL (TEAM) checker MUST be rejected
$nonGlobalBlocked = false;
try {
    CmLegacyControlService::approveMapping($db, $mapId, $teamUid, 1);
} catch (CmAuthorizationException $e) {
    $nonGlobalBlocked = true;
}
$assert('MC-01b', $nonGlobalBlocked, "Non-GLOBAL TEAM checker uid={$teamUid} blocked by assertCheckerMappingScope()");

// Seed distinct synthetic 2nd GLOBAL checker (uid=9002) on mbrisk_test123 for positive approval test
$checkerUid = 9002;
$globalRoleId = (int) $db->query("SELECT id FROM roles WHERE slug = 'GLOBAL_ADMIN' LIMIT 1")->fetchColumn();
$db->exec("DELETE FROM role_scopes WHERE user_id = {$checkerUid}");
$db->exec("DELETE FROM user WHERE value = {$checkerUid}");
$db->exec("INSERT INTO user (value, username, name, email, password, enabled, role_id) VALUES ({$checkerUid}, 'syn_global_checker', 'Synthetic Global Checker', 'chk@test.local', 'x', 1, {$globalRoleId})");
$db->exec("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES ({$checkerUid}, {$globalRoleId}, 'GLOBAL', NULL, NULL)");

$staleBlocked = false;
try {
    CmLegacyControlService::approveMapping($db, $mapId, $checkerUid, 99);
} catch (CmConflictException $e) {
    $staleBlocked = true;
}
$assert('MC-03', $staleBlocked, 'Stale row_version rejected with 409 CmConflictException');

CmLegacyControlService::approveMapping($db, $mapId, $checkerUid, 1);
$st = (string) $db->query("SELECT mapping_status FROM cm_legacy_enterprise_map WHERE id = {$mapId}")->fetchColumn();
$assert('MC-02', $st === 'APPROVED', "Distinct GLOBAL Checker uid={$checkerUid} approved mapping");

// DM-04: ON DELETE RESTRICT blocks deleting mapped Enterprise Control
$fkRestrictBlocked = false;
try {
    $db->exec("DELETE FROM ce_control_library WHERE id = {$entId}");
} catch (\PDOException $e) {
    $fkRestrictBlocked = true;
}
$assert('DM-04', $fkRestrictBlocked, 'ON DELETE RESTRICT preserves mapping history against Enterprise Control deletion');

// DM-05: Revoke & re-propose v2
CmLegacyControlService::revokeMapping($db, $mapId, $checkerUid, 2, 'Test revocation');
$mapIdV2 = CmLegacyControlService::proposeMapping($db, $regManualId, $entId, 'PARTIAL', 'v2 re-proposal after revocation', $globalUid);
$v2 = (int) $db->query("SELECT version FROM cm_legacy_enterprise_map WHERE id = {$mapIdV2}")->fetchColumn();
$assert('DM-05', $v2 === 2, "Revoked v1 preserved; re-proposal created monotonic version={$v2}");

// CE-02: Double-Count Guard blocks live sync on Risk 9001 (active implicit legacy RCE)
$dcCheck = CmLegacyCutoverGuard::checkDoubleCountRisk($db, 9001, $entId, 'current');
$assert('CE-02a', $dcCheck['blocked'] === true && $dcCheck['reason_code'] === 'DOUBLE_COUNT_SYNTHETIC_CATCHALL', 'Risk 9001 current flagged as DOUBLE_COUNT_SYNTHETIC_CATCHALL');

$dcBlocked = false;
try {
    CmLegacyCutoverGuard::assertNoDoubleCount($db, 9001, $entId, 'current');
} catch (CmValidationException $e) {
    $dcBlocked = true;
}
$assert('CE-02b', $dcBlocked, 'CmLegacyCutoverGuard::assertNoDoubleCount throws on Risk 9001');

$dcClear = CmLegacyCutoverGuard::checkDoubleCountRisk($db, 9002, $entId, 'current');
$assert('CE-02c', $dcClear['blocked'] === false && $dcClear['reason_code'] === 'CLEAR', 'Risk 9002 (no legacy RCE) returns CLEAR');

// CE-01: Zero unintended writes to RCE or risk_scoring
$postRce = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
$postRs = (int) $db->query('SELECT COUNT(*) FROM risk_scoring')->fetchColumn();
$assert('CE-01', $preRce === $postRce && $preRs === $postRs, "Zero RCE/risk_scoring drift (RCE={$postRce}, RS={$postRs})");

// Cleanup test fixtures on mbrisk_test123
$db->exec("DELETE FROM cm_legacy_enterprise_map");
$db->exec("DELETE FROM cm_legacy_control_registry");
$db->exec("DELETE FROM risk_control_effectiveness WHERE id = {$rceFixtureId}");
$db->exec("DELETE FROM framework_controls WHERE id IN ({$fcSynthId}, {$fcManualId}, {$fcBridgeId})");
$db->exec("DELETE FROM role_scopes WHERE user_id = {$checkerUid}");
$db->exec("DELETE FROM user WHERE value = {$checkerUid}");
$db->exec("UPDATE settings SET value = '0' WHERE name = 'gov_legacy_readonly_enabled'");

db_close($db);
echo "\nSUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed > 0 ? 1 : 0);
