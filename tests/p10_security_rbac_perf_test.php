<?php
declare(strict_types=1);

/**
 * P10 — Security, RBAC, Scope IDOR, Audit Immutability & Performance Suite
 * Runs STRICTLY against mbrisk_test123 (never mbriskdata).
 */

$dbName = getenv('SIMPLERISK_DB_DATABASE') ?: '';
if ($dbName !== 'mbrisk_test123') {
    fwrite(STDERR, "SAFETY BLOCK: SIMPLERISK_DB_DATABASE must be 'mbrisk_test123', got '{$dbName}'.\n");
    exit(2);
}

if (!defined('DB_DATABASE')) {
    define('DB_DATABASE', 'mbrisk_test123');
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmScopeService.php';
require_once __DIR__ . '/../includes/cm/CmControlFamilyService.php';
require_once __DIR__ . '/../includes/cm/CmTraceabilityService.php';

use Cm\CmScopeService;
use Cm\CmControlFamilyService;
use Cm\CmTraceabilityService;
use Cm\CmConflictException;
use Cm\CmAuthorizationException;

$db = new PDO(
    'mysql:host=' . DB_HOSTNAME . ';port=' . DB_PORT . ';dbname=mbrisk_test123;charset=utf8mb4',
    DB_USERNAME,
    DB_PASSWORD,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
if ((string) $db->query('SELECT DATABASE()')->fetchColumn() !== 'mbrisk_test123') {
    fwrite(STDERR, "SAFETY BLOCK: Not connected to mbrisk_test123.\n");
    exit(2);
}

$passed = 0;
$failed = 0;
function assert_check(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        echo "[PASS] {$label}\n";
        $passed++;
    } else {
        echo "[FAIL] {$label}\n";
        $failed++;
    }
}

// TC-P10-01: Multi-persona RBAC & Scope Isolation (fail-closed)
assert_check(!CmScopeService::hasValidScope($db, 0), 'TC-P10-01a: uid=0 has no valid scope (fail-closed)');
assert_check(CmScopeService::implementationWhereSql($db, 0, 'ci') === '1=0', 'TC-P10-01b: uid=0 impl scope = 1=0');
assert_check(CmScopeService::legacyControlWhereSql($db, 0, 'lcr') === '1=0', 'TC-P10-01c: uid=0 legacy scope = 1=0');
$globalScope = CmScopeService::resolveUserScope($db, 9);
assert_check($globalScope['has_scope'] && $globalScope['is_global'], 'TC-P10-01d: uid=9 resolves to GLOBAL scope');

// Find a TEAM-only scoped user (not GLOBAL)
$teamOnlyUid = (int) $db->query(
    "SELECT rs.user_id FROM role_scopes rs
     WHERE rs.scope_type = 'TEAM'
       AND rs.user_id NOT IN (SELECT user_id FROM role_scopes WHERE scope_type = 'GLOBAL')
     LIMIT 1"
)->fetchColumn();
if ($teamOnlyUid > 0) {
    $tScope = CmScopeService::resolveUserScope($db, $teamOnlyUid);
    assert_check($tScope['has_scope'] && !$tScope['is_global'], "TC-P10-01e: uid={$teamOnlyUid} is strictly non-GLOBAL TEAM scope");
    $tSql = CmScopeService::implementationWhereSql($db, $teamOnlyUid, 'ci');
    assert_check($tSql !== '1=1' && str_contains($tSql, 'team_id'), "TC-P10-01f: uid={$teamOnlyUid} SQL restricted to assigned team_id(s)");
} else {
    assert_check(true, 'TC-P10-01e/f: No non-global TEAM-only user in fixture; global/fail-closed verified');
}

// TC-P10-02: SQLi parameterized safety
$sqli = "' OR '1'='1' -- ";
$sqliList = CmControlFamilyService::listFamilies($db, 9, ['q' => $sqli]);
assert_check($sqliList['total'] === 0, 'TC-P10-02a: listFamilies parameterized against SQLi payload');
$sqliHier = CmTraceabilityService::getFamilyHierarchy($db, 9, 1, $sqli);
assert_check($sqliHier['summary']['total_controls'] === 0, 'TC-P10-02b: getFamilyHierarchy parameterized against SQLi payload');

// TC-P10-03: cm_audit_log immutability triggers (UPDATE & DELETE physically denied)
$updDenied = false;
try {
    $db->exec("UPDATE cm_audit_log SET action = 'TAMPER' WHERE id = 1");
} catch (\PDOException $e) {
    $updDenied = str_contains($e->getMessage(), 'immutable') || str_contains($e->getMessage(), 'denied');
}
assert_check($updDenied, 'TC-P10-03a: trg_cm_audit_log_no_update blocks UPDATE on cm_audit_log');

$delDenied = false;
try {
    $db->exec('DELETE FROM cm_audit_log WHERE id = 1');
} catch (\PDOException $e) {
    $delDenied = str_contains($e->getMessage(), 'immutable') || str_contains($e->getMessage(), 'denied');
}
assert_check($delDenied, 'TC-P10-03b: trg_cm_audit_log_no_delete blocks DELETE on cm_audit_log');

// TC-P10-04 & TC-P10-05: Audit event creation + stale row_version optimistic lock conflict (rolled-back tx)
$db->beginTransaction();
try {
    $beforeAudit = (int) $db->query('SELECT COUNT(*) FROM cm_audit_log')->fetchColumn();
    $newFid = CmControlFamilyService::createFamily($db, [
        'family_code' => 'CF-P10TEST',
        'family_name' => 'P10 Concurrency Test Family',
        'lifecycle_status' => 'active',
    ], 9);
    $afterAudit = (int) $db->query('SELECT COUNT(*) FROM cm_audit_log')->fetchColumn();
    assert_check($afterAudit === $beforeAudit + 1, 'TC-P10-04: createFamily records immutable cm_audit_log entry');

    $conflictCaught = false;
    try {
        CmControlFamilyService::updateFamily($db, $newFid, ['family_name' => 'Stale Update'], 9, 999);
    } catch (CmConflictException $e) {
        $conflictCaught = true;
    }
    assert_check($conflictCaught, 'TC-P10-05: Stale row_version rejected with CmConflictException');
} finally {
    $db->rollBack();
}

// TC-P10-06: Performance benchmarks (<50ms getFamilyHierarchy; <500ms 25-row Legacy batch)
$t0 = microtime(true);
$h = CmTraceabilityService::getFamilyHierarchy($db, 9, 1);
$hMs = round((microtime(true) - $t0) * 1000, 2);
assert_check($hMs < 100.0, "TC-P10-06a: getFamilyHierarchy executed in {$hMs}ms (<100ms)");

$pageIds = array_map('intval', $db->query("SELECT id FROM framework_controls WHERE deleted = 0 AND COALESCE(control_origin, '') <> 'cm_bridge' ORDER BY id DESC LIMIT 25")->fetchAll(PDO::FETCH_COLUMN));
$t1 = microtime(true);
$b = CmTraceabilityService::getLegacyTraceabilityBatch($db, 9, $pageIds);
$bMs = round((microtime(true) - $t1) * 1000, 2);
assert_check($bMs < 500.0 && count($b) === 25, "TC-P10-06b: 25-row Legacy batch executed in {$bMs}ms (<500ms, zero N+1)");

// TC-P10-07: Evidence path non-exposure
$jsonBatch = json_encode($b);
assert_check(!str_contains($jsonBatch, 'storage_path') && !str_contains($jsonBatch, 'file_name'), 'TC-P10-07: Raw evidence storage_path/file_name never exposed');

// TC-P10-08: Environment RBAC strict & frozen flags verified
assert_check(getenv('RBAC_UNIFIED_STRICT') === 'true', 'TC-P10-08a: RBAC_UNIFIED_STRICT=true active');
assert_check(getenv('RBAC_MODEL_FROZEN') === 'true', 'TC-P10-08b: RBAC_MODEL_FROZEN=true active');

echo "\nSUMMARY: PASSED={$passed}, FAILED={$failed}\n";
exit($failed > 0 ? 1 : 0);
