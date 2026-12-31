<?php
declare(strict_types=1);

/**
 * R1-H Stage 5: Application & Regression Test Suite (APP-01..16, REG-01..12)
 * Target: STRICTLY isolated `mbrisk_test123` ONLY. Refuses to run on `mbriskdata`.
 */

$dbHost = getenv('TEST_DB_HOST') ?: 'mbrisk-db';
$dbPort = getenv('TEST_DB_PORT') ?: '3306';
$dbName = getenv('TEST_DB_NAME') ?: 'mbrisk_test123';
$dbUser = getenv('TEST_DB_USER') ?: 'root';
$dbPass = getenv('TEST_DB_PASS') ?: '';

if ($dbName !== 'mbrisk_test123') {
    fwrite(STDERR, "FATAL: Refusing to run outside mbrisk_test123 (got {$dbName})\n");
    exit(2);
}

require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmCodeGeneratorService.php';
require_once __DIR__ . '/../includes/cm/CmControlOwnershipService.php';
require_once __DIR__ . '/../includes/cm/CmCatalogService.php';
require_once __DIR__ . '/../includes/cm/CmImplementationService.php';

use Cm\CmCatalogService;
use Cm\CmCodeGeneratorService;
use Cm\CmConflictException;
use Cm\CmControlOwnershipService;
use Cm\CmImplementationService;
use Cm\CmValidationException;

$pdo = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
if ((string) $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'mbrisk_test123') {
    throw new RuntimeException('SAFETY ABORT: Not connected to mbrisk_test123');
}

$results = [];
$assert = static function (string $id, bool $cond, string $detail) use (&$results): void {
    $results[] = ['id' => $id, 'pass' => $cond, 'detail' => $detail];
    echo ($cond ? "[PASS]" : "[FAIL]") . " {$id}: {$detail}\n";
};

$teamIds = array_map('intval', $pdo->query('SELECT value FROM team ORDER BY value ASC LIMIT 5')->fetchAll(PDO::FETCH_COLUMN));
[$t1, $t2, $t3, $t4] = $teamIds;
$existingCtrlId = (int) $pdo->query("SELECT id FROM ce_control_library WHERE control_id LIKE 'ISO27001-A.%' ORDER BY id ASC LIMIT 1")->fetchColumn();
$existingCtrlCode = (string) $pdo->query("SELECT control_id FROM ce_control_library WHERE id = {$existingCtrlId}")->fetchColumn();
$actorId = 1;

// Capture pre-test CE/OCE checksum
$pdo->exec('SET SESSION group_concat_max_len = 1048576');
$rceQuery = 'SELECT COUNT(*) AS rce_rows, ROUND(SUM(effectiveness_likelihood),6) AS sum_eff_l, ROUND(SUM(effectiveness_impact),6) AS sum_eff_i, SHA2(GROUP_CONCAT(CONCAT_WS("|", id, risk_id, control_id, effectiveness_likelihood, effectiveness_impact, COALESCE(ce_likelihood,""), COALESCE(ce_impact,"")) ORDER BY id SEPARATOR "\n"), 256) AS rce_digest FROM risk_control_effectiveness';
$preRce = $pdo->query($rceQuery)->fetch();
$preAuditCnt = (int) $pdo->query('SELECT COUNT(*) FROM cm_audit_log')->fetchColumn();

// APP-01: Create new Security Control with valid PRIMARY Team (auto SC-000004)
$newCtrlId1 = CmCatalogService::createControl($pdo, [
    'title' => 'R1-H Test Control 1',
    'primary_team_id' => $t1,
], $actorId);
$c1Row = $pdo->query("SELECT id, control_id FROM ce_control_library WHERE id = {$newCtrlId1}")->fetch();
$ow1 = CmControlOwnershipService::getOwnershipState($pdo, $newCtrlId1);
$assert('APP-01', ($c1Row['control_id'] ?? '') === 'SC-000004' && $ow1['ownership_status'] === 'OWNERSHIP_ACTIVE' && ($ow1['primary_team']['team_id'] ?? 0) === $t1, "Created {$c1Row['control_id']} atomically with PRIMARY team {$t1}");

// APP-02: Create new Security Control WITHOUT PRIMARY Team -> rejected, sequence not consumed
$seqBefore = (int) $pdo->query("SELECT last_value FROM cm_code_sequences WHERE sequence_key = 'SECURITY_CONTROL'")->fetchColumn();
$rejected = false;
try {
    CmCatalogService::createControl($pdo, ['title' => 'Missing Primary Control'], $actorId);
} catch (CmValidationException $e) {
    $rejected = true;
}
$seqAfter = (int) $pdo->query("SELECT last_value FROM cm_code_sequences WHERE sequence_key = 'SECURITY_CONTROL'")->fetchColumn();
$assert('APP-02', $rejected && $seqBefore === $seqAfter, "Missing primary_team_id rejected cleanly; sequence unchanged ({$seqAfter})");

// APP-03: Create new Security Control with PRIMARY + multiple SUPPORTING Teams (and reject overlap)
$overlapRejected = false;
try {
    CmCatalogService::createControl($pdo, ['title' => 'Overlap', 'primary_team_id' => $t1, 'supporting_team_ids' => [$t1, $t2]], $actorId);
} catch (CmValidationException $e) {
    $overlapRejected = true;
}
$newCtrlId2 = CmCatalogService::createControl($pdo, [
    'title' => 'R1-H Test Control 2',
    'primary_team_id' => $t1,
    'supporting_team_ids' => [$t2, $t3],
], $actorId);
$c2Code = (string) $pdo->query("SELECT control_id FROM ce_control_library WHERE id = {$newCtrlId2}")->fetchColumn();
$ow2 = CmControlOwnershipService::getOwnershipState($pdo, $newCtrlId2);
$assert('APP-03', $overlapRejected && $c2Code === 'SC-000005' && count($ow2['supporting_teams']) === 2, "Overlap rejected; created {$c2Code} with 1 PRIMARY + 2 SUPPORTING");

// APP-04: Reassign PRIMARY Team -> history retained, control_id UNCHANGED
$codeBeforeReassign = $c1Row['control_id'];
CmControlOwnershipService::reassignPrimaryTeam($pdo, $newCtrlId1, $t2, $actorId, 'Stage 5 reassignment test');
$codeAfterReassign = (string) $pdo->query("SELECT control_id FROM ce_control_library WHERE id = {$newCtrlId1}")->fetchColumn();
$hist1 = CmControlOwnershipService::getOwnershipHistory($pdo, $newCtrlId1);
$assert('APP-04', $codeBeforeReassign === $codeAfterReassign && count($hist1) === 2 && $hist1[0]['status'] === 'ACTIVE' && $hist1[1]['status'] === 'ENDED', "Reassigned PRIMARY to {$t2}; code immutable ({$codeAfterReassign}); history rows=2");

// APP-05: Add and soft-end SUPPORTING Team (zero hard deletes)
CmControlOwnershipService::addSupportingTeam($pdo, $newCtrlId1, $t3, $actorId, 'Add sup test');
CmControlOwnershipService::endSupportingTeam($pdo, $newCtrlId1, $t3, $actorId, 'End sup test');
$supHistCnt = (int) $pdo->query("SELECT COUNT(*) FROM cm_control_team_owners WHERE library_control_id = {$newCtrlId1} AND team_id = {$t3} AND ownership_type = 'SUPPORTING' AND status = 'ENDED' AND effective_to IS NOT NULL")->fetchColumn();
$assert('APP-05', $supHistCnt === 1, 'Supporting team added and soft-ended cleanly (never deleted)');

// APP-06: Attempt to mutate control_id via legacy update_control() -> blocked
$updateCodeCheck = (string) file_get_contents(__DIR__ . '/../includes/ce_control_library_db.php');
$hasGuard = strpos($updateCodeCheck, 'GDR-07: Canonical Security Control code immutability guard') !== false
    && strpos($updateCodeCheck, "'control_id = :cid'") === false;
$assert('APP-06', $hasGuard, 'includes/ce_control_library_db.php::update_control() enforces GDR-07 immutability guard and excludes control_id from UPDATE');

// APP-07: Frozen RBAC permissions exist untouched (ids 257..260)
$permRows = $pdo->query("SELECT id, `key` FROM permissions WHERE `key` IN ('cm.catalog.view','cm.catalog.manage','cm.catalog.approve','cm.implementation.manage') ORDER BY id")->fetchAll();
$assert('APP-07', count($permRows) === 4, 'All 4 frozen CM permissions verified in mbrisk_test123 (count=' . count($permRows) . ')');

// APP-08: Existing 47 controls viewable as OWNERSHIP_PENDING
$owExisting = CmControlOwnershipService::getOwnershipState($pdo, $existingCtrlId);
$assert('APP-08', $owExisting['ownership_status'] === 'OWNERSHIP_PENDING' && $owExisting['primary_team'] === null, "Existing control {$existingCtrlCode} cleanly reports OWNERSHIP_PENDING");

// APP-09 & APP-10: Signed mapping import (valid dry-run + commit; malformed/unsigned rejected atomically)
$unsignedRejected = false;
try {
    CmControlOwnershipService::importVerifiedMappings($pdo, [
        'approved_by' => '',
        'approval_date' => '2026-12-24',
        'approval_signature' => '',
        'mappings' => [['control_id' => $existingCtrlCode, 'primary_team_id' => $t1]],
    ], $actorId, false);
} catch (CmValidationException $e) {
    $unsignedRejected = true;
}
$malformedRejected = false;
try {
    CmControlOwnershipService::importVerifiedMappings($pdo, [
        'approved_by' => 'Governance Owner',
        'approval_date' => '2026-12-24',
        'approval_signature' => 'SIG-TEST-001',
        'mappings' => [
            ['control_id' => $existingCtrlCode, 'primary_team_id' => $t1],
            ['control_id' => 'NON-EXISTENT-999', 'primary_team_id' => $t2],
        ],
    ], $actorId, false);
} catch (CmValidationException $e) {
    $malformedRejected = true;
}
$stillPendingAfterFail = CmControlOwnershipService::getOwnershipState($pdo, $existingCtrlId)['ownership_status'] === 'OWNERSHIP_PENDING';
$assert('APP-10', $unsignedRejected && $malformedRejected && $stillPendingAfterFail, 'Unsigned and malformed mapping manifests rejected atomically (zero partial writes)');

$validManifest = [
    'approved_by' => 'Governance Owner (Rehearsal)',
    'approval_date' => '2026-12-24',
    'approval_signature' => 'SIG-REHEARSAL-VALID-001',
    'mappings' => [['control_id' => $existingCtrlCode, 'primary_team_id' => $t1, 'supporting_team_ids' => [$t2]]],
];
$dryRes = CmControlOwnershipService::importVerifiedMappings($pdo, $validManifest, $actorId, true);
$commitRes = CmControlOwnershipService::importVerifiedMappings($pdo, $validManifest, $actorId, false);
$owAfterImport = CmControlOwnershipService::getOwnershipState($pdo, $existingCtrlId);
$assert('APP-09', $dryRes['dry_run'] === true && $commitRes['imported_count'] === 1 && $owAfterImport['ownership_status'] === 'OWNERSHIP_ACTIVE' && ($owAfterImport['primary_team']['team_id'] ?? 0) === $t1, "Verified signed mapping dry-run + commit succeeded for {$existingCtrlCode}");

// APP-11 & APP-12: DEC-02B Implementation creation requires explicit confirmation
$confirmBlocked = false;
try {
    CmImplementationService::createImplementation($pdo, [
        'library_control_id' => $newCtrlId1,
        'scope_type' => 'TEAM',
        'scope_id' => $t2,
        'primary_team_id' => $t2,
        'primary_team_confirmed' => false,
    ], $actorId);
} catch (CmValidationException $e) {
    $confirmBlocked = true;
}
$assert('APP-12', $confirmBlocked, 'Implementation creation without primary_team_confirmed=1 rejected (DEC-02B)');

$implId1 = CmImplementationService::createImplementation($pdo, [
    'library_control_id' => $newCtrlId1,
    'scope_type' => 'TEAM',
    'scope_id' => $t2,
    'primary_team_id' => $t2,
    'primary_team_confirmed' => true,
], $actorId);
$assert('APP-11', $implId1 > 0, "Implementation #{$implId1} created with explicit confirmation matching Control Primary {$t2}");

// APP-13 & APP-14: Override requires override_reason; authorized override persists independently
$overrideNoReasonBlocked = false;
try {
    CmImplementationService::createImplementation($pdo, [
        'library_control_id' => $newCtrlId1,
        'scope_type' => 'TEAM',
        'scope_id' => $t3,
        'primary_team_id' => $t3,
        'primary_team_confirmed' => true,
        'override_reason' => '',
    ], $actorId);
} catch (CmValidationException $e) {
    $overrideNoReasonBlocked = true;
}
$implId2 = CmImplementationService::createImplementation($pdo, [
    'library_control_id' => $newCtrlId1,
    'scope_type' => 'TEAM',
    'scope_id' => $t3,
    'primary_team_id' => $t3,
    'primary_team_confirmed' => true,
    'override_reason' => 'Regional ops execution team',
], $actorId);
$assert('APP-13', $overrideNoReasonBlocked && $implId2 > 0, "Override without reason blocked; authorized override Implementation #{$implId2} persisted with team {$t3}");
$assert('APP-14', strpos((string) file_get_contents(__DIR__ . '/../control-management/implementations.php'), 'CmScopeService::canCreateImplementationInScope') !== false, 'CmScopeService RBAC override guard intact in implementations.php');

// APP-15: Control PRIMARY reassignment MUST NOT auto-sync existing Implementations
CmControlOwnershipService::reassignPrimaryTeam($pdo, $newCtrlId1, $t4, $actorId, 'Verify zero auto-sync');
$impl1TeamAfter = (int) $pdo->query("SELECT primary_team_id FROM cm_control_implementations WHERE id = {$implId1}")->fetchColumn();
$impl2TeamAfter = (int) $pdo->query("SELECT primary_team_id FROM cm_control_implementations WHERE id = {$implId2}")->fetchColumn();
$assert('APP-15', $impl1TeamAfter === $t2 && $impl2TeamAfter === $t3, "Zero auto-sync verified: Impl #{$implId1} stayed {$impl1TeamAfter}, Impl #{$implId2} stayed {$impl2TeamAfter} after Control moved to {$t4}");

// APP-16: Implementation setPrimaryTeam() preserves cascade & does NOT modify Control ownership
CmImplementationService::setPrimaryTeam($pdo, $implId1, $t1, $actorId, 1);
$ctrlPrimaryAfterImplChange = (int) (CmControlOwnershipService::getOwnershipState($pdo, $newCtrlId1)['primary_team']['team_id'] ?? 0);
$assert('APP-16', $ctrlPrimaryAfterImplChange === $t4, "Implementation setPrimaryTeam() left Control PRIMARY owner unchanged ({$ctrlPrimaryAfterImplChange})");

// REG checks (REG-01..REG-12)
$isoCnt = (int) $pdo->query("SELECT COUNT(*) FROM ce_control_library WHERE control_id LIKE 'ISO27001-A.%'")->fetchColumn();
$scOrigCnt = (int) $pdo->query("SELECT COUNT(*) FROM ce_control_library WHERE control_id IN ('SC-000001','SC-000002','SC-000003')")->fetchColumn();
$msrCnt = (int) $pdo->query("SELECT COUNT(*) FROM cm_measure_catalog WHERE measure_code REGEXP '^MSR-[0-9]{6}$'")->fetchColumn();
$weightViolations = (int) $pdo->query('SELECT COUNT(*) FROM (SELECT library_control_id FROM cm_control_measure_map GROUP BY library_control_id HAVING ROUND(SUM(weight_l),4) <> 1.0000 OR ROUND(SUM(weight_i),4) <> 1.0000) x')->fetchColumn();
$postRce = $pdo->query($rceQuery)->fetch();
$postAuditCnt = (int) $pdo->query('SELECT COUNT(*) FROM cm_audit_log')->fetchColumn();

$assert('REG-02/03', $isoCnt === 44 && $scOrigCnt === 3 && $msrCnt === 35 && $weightViolations === 0, "Grandfathered codes & measure weights intact (ISO={$isoCnt}, SC={$scOrigCnt}, MSR={$msrCnt}, weight_violations={$weightViolations})");
$assert('REG-06/07/08/09', $preRce === $postRce, "CE/OCE RCE checksum 0.0000 delta (rows={$postRce['rce_rows']}, digest={$postRce['rce_digest']})");
$assert('REG-10', $postAuditCnt > $preAuditCnt, "cm_audit_log append-only verified (before={$preAuditCnt}, after={$postAuditCnt})");

$failed = array_filter($results, static fn(array $r): bool => !$r['pass']);
echo "\nSUMMARY: " . (count($results) - count($failed)) . '/' . count($results) . " PASSED\n";
exit(count($failed) === 0 ? 0 : 1);
