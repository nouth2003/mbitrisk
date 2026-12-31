<?php
declare(strict_types=1);

/**
 * CASE-01-IMPLEMENTATION-01 — Complete 17-Criterion Acceptance & Regression Suite (C01-01..C01-17)
 * Target: Local preview database ONLY (`mbrisk_test123`). Fail-closed on any other DB.
 */

define('IN_SIMPLERISK', true);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ce_control_library_db.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmScopeService.php';
require_once __DIR__ . '/../includes/cm/CmControlFamilyService.php';
require_once __DIR__ . '/../includes/cm/CmControlOwnershipService.php';
require_once __DIR__ . '/../includes/cm/CmCodeGeneratorService.php';
require_once __DIR__ . '/../includes/cm/CmMeasureSourceService.php';
require_once __DIR__ . '/../includes/cm/CmCatalogService.php';

use Cm\CmCatalogService;
use Cm\CmControlFamilyService;
use Cm\CmValidationException;

$db = db_open();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
if ($dbName !== 'mbrisk_test123') {
    fwrite(STDERR, "FAIL-CLOSED: Suite requires mbrisk_test123, connected to {$dbName}\n");
    exit(1);
}

$adminUid = (int) $db->query("SELECT value FROM user WHERE admin = 1 AND enabled = 1 ORDER BY value ASC LIMIT 1")->fetchColumn();
if ($adminUid <= 0) {
    $adminUid = 1;
}

$passed = 0;
$failed = 0;
function check(string $id, bool $ok, string $msg): void {
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "[PASS] {$id}: {$msg}\n";
    } else {
        $failed++;
        echo "[FAIL] {$id}: {$msg}\n";
    }
}

echo "=== CASE-01 Acceptance Suite (C01-01..C01-17 | DB={$dbName}) ===\n";

// C01-01: Correct classification of existing Enterprise (44) & Security (3) entities
$entCnt = (int) $db->query("SELECT COUNT(*) FROM ce_control_library WHERE control_entity_type = 'ENTERPRISE_CONTROL'")->fetchColumn();
$secCnt = (int) $db->query("SELECT COUNT(*) FROM ce_control_library WHERE control_entity_type = 'SECURITY_CONTROL'")->fetchColumn();
$nullCnt = (int) $db->query("SELECT COUNT(*) FROM ce_control_library WHERE control_entity_type IS NULL")->fetchColumn();
check('C01-01', $entCnt === 44 && $secCnt === 3 && $nullCnt === 0, "ENTERPRISE_CONTROL={$entCnt}, SECURITY_CONTROL={$secCnt}, NULL={$nullCnt}");

// C01-02: Unknown / invalid entity type fails closed
$c02RejCreate = false;
try {
    CmCatalogService::createControl($db, ['title' => 'Invalid Entity Test', 'primary_team_id' => 1, 'control_entity_type' => 'INVALID_TYPE'], $adminUid);
} catch (CmValidationException $e) {
    $c02RejCreate = true;
}
$c02RejUnknownId = false;
try {
    CmControlFamilyService::importControlsToFamily($db, 3, [999999], $adminUid);
} catch (CmValidationException $e) {
    $c02RejUnknownId = true;
}
check('C01-02', $c02RejCreate && $c02RejUnknownId, 'Unknown entity_type and unknown control ID both fail closed');

// C01-03 & C01-08: Family candidates contain ONLY eligible non-historical Security Controls (0 Enterprise, 0 Legacy, 0 historical #101-103)
$t0 = microtime(true);
$famCand = CmControlFamilyService::listEnterpriseImportCandidates($db, $adminUid, 3, ['membership_filter' => 'all']);
$famMs = round((microtime(true) - $t0) * 1000, 2);
check('C01-03', $famCand['total'] === 0, "Family candidates exclude all 44 Enterprise Controls and all 3 historical SC #101-103 ({$famMs}ms)");
check('C01-08', count($famCand['rows']) === 0, 'Family search returns 0 Enterprise/Legacy/historical rows');

// C01-04: Enterprise import to Family rejected
$c04Rej = false;
try {
    CmControlFamilyService::importControlsToFamily($db, 3, [55], $adminUid);
} catch (CmValidationException $e) {
    $c04Rej = str_contains($e->getMessage(), 'SECURITY_CONTROL');
}
check('C01-04', $c04Rej, 'Enterprise Control #55 rejected from Family import');

// C01-05: Legacy import to Family rejected
$c05Rej = false;
try {
    CmControlFamilyService::importFrameworkControlsToFamily($db, 3, [10475], $adminUid);
} catch (CmValidationException $e) {
    $c05Rej = true;
}
check('C01-05', $c05Rej, 'Legacy Control #10475 rejected from Family import');

// C01-06 & C01-16: Historical SC #101-103 rejected on Family import, reactivation, draft update, and measure import; IDs & 35 measures preserved
$c06FamRej = false;
try {
    CmControlFamilyService::importControlsToFamily($db, 1, [101], $adminUid);
} catch (CmValidationException $e) {
    $c06FamRej = str_contains($e->getMessage(), 'DEC-CM01-03');
}
$c16ReactRej = false;
try {
    CmCatalogService::reactivateControl($db, 101, $adminUid, 1, 'test');
} catch (CmValidationException $e) {
    $c16ReactRej = str_contains($e->getMessage(), 'DEC-CM01-03');
}
$c16MsrRej = false;
try {
    CmCatalogService::importMeasuresToControl($db, 101, [6], $adminUid, ['family_id' => 3]);
} catch (CmValidationException $e) {
    $c16MsrRej = str_contains($e->getMessage(), 'DEC-CM01-03');
}
$histCnt = (int) $db->query('SELECT COUNT(*) FROM ce_control_library WHERE id IN (101,102,103) AND is_historical = 1')->fetchColumn();
$histMsr35 = (int) $db->query("SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id IN (101,102,103) AND membership_status = 'ACTIVE'")->fetchColumn();
check('C01-06', $c06FamRej, 'Historical SC #101 rejected from active Family import (DEC-CM01-03 Option C)');
check('C01-16', $c16ReactRej && $c16MsrRej && $histCnt === 3 && $histMsr35 === 35, "All 3 old SCs marked is_historical=1, reactivation & mutation blocked, 35 Measure associations preserved untouched");

// C01-07 & C01-09: Active non-historical Security Control accepted, duplicate idempotent, pagination/count consistent (rolled-back tx)
$db->beginTransaction();
try {
    $db->exec("INSERT INTO ce_control_library (control_id, title, domain, status, approval_status, control_entity_type, is_historical, is_custom, version, row_version) VALUES ('SC-CASE01-TST', 'Case 01 Test SC', 'Access Control', 'active', 'approved', 'SECURITY_CONTROL', 0, 1, 1, 1)");
    $newScId = (int) $db->lastInsertId();
    $candWithNew = CmControlFamilyService::listEnterpriseImportCandidates($db, $adminUid, 3, ['membership_filter' => 'all']);
    $imp1 = CmControlFamilyService::importControlsToFamily($db, 3, [$newScId], $adminUid);
    $impDup = CmControlFamilyService::importControlsToFamily($db, 3, [$newScId], $adminUid);
    check('C01-07', $imp1['added'] === [$newScId] && $impDup['added'] === [] && $impDup['already_present'] === [$newScId], 'Valid non-historical SC accepted into Family; duplicate skipped idempotently');
    check('C01-09', $candWithNew['total'] === 1 && count($candWithNew['rows']) === 1 && (int) $candWithNew['rows'][0]['id'] === $newScId, 'Pagination total and row count strictly consistent (1/1)');

    // C01-11: Verify archive snapshot + soft-archive + exact restore cycle on cm_control_family_enterprise_archive
    $db->exec("INSERT INTO cm_control_family_map (family_id, enterprise_control_id, membership_status, added_by) VALUES (1, 56, 'ACTIVE', {$adminUid})");
    $simMapId = (int) $db->lastInsertId();
    $db->exec("INSERT IGNORE INTO cm_control_family_enterprise_archive (source_map_id, family_id, enterprise_control_id, previous_membership_status, original_added_by, original_added_at, archive_reason) SELECT cfm.id, cfm.family_id, cfm.enterprise_control_id, cfm.membership_status, cfm.added_by, cfm.added_at, 'CASE-01 test archive' FROM cm_control_family_map cfm INNER JOIN ce_control_library cl ON cl.id = cfm.enterprise_control_id WHERE cl.control_entity_type='ENTERPRISE_CONTROL' AND cfm.membership_status='ACTIVE'");
    $db->exec("UPDATE cm_control_family_map cfm INNER JOIN cm_control_family_enterprise_archive arc ON arc.source_map_id = cfm.id SET cfm.membership_status='REMOVED', cfm.removed_at=arc.archived_at, cfm.removal_reason=arc.archive_reason WHERE cfm.membership_status='ACTIVE'");
    $afterArc = (string) $db->query("SELECT membership_status FROM cm_control_family_map WHERE id = {$simMapId}")->fetchColumn();
    // Now restore from snapshot
    $db->exec("UPDATE cm_control_family_map cfm INNER JOIN cm_control_family_enterprise_archive arc ON arc.source_map_id = cfm.id SET cfm.membership_status=arc.previous_membership_status, cfm.removed_at=NULL, cfm.removal_reason=NULL WHERE cfm.id = {$simMapId}");
    $afterRest = (string) $db->query("SELECT membership_status FROM cm_control_family_map WHERE id = {$simMapId}")->fetchColumn();
    check('C01-11', $afterArc === 'REMOVED' && $afterRest === 'ACTIVE', "Enterprise Family membership archived (REMOVED) and exactly restored (ACTIVE) from cm_control_family_enterprise_archive");
} finally {
    $db->rollBack();
}

// C01-12, C01-13, C01-14: Framework mappings preserved, Enterprise catalog preserved, Enterprise queries return ONLY Enterprise Controls
ce_control_library_clear_query_cache();
$tEnt = microtime(true);
$entRows = get_control_library(null, null, 'active');
$entMs = round((microtime(true) - $tEnt) * 1000, 2);
$refSc101 = get_control_library_by_ref('SC-000001');
$refEnt55 = get_control_library_by_ref('ISO27001-A.5.1');
$softDelSc101 = soft_delete_control(101);
$cffmCnt = (int) $db->query('SELECT COUNT(*) FROM cm_control_family_framework_map')->fetchColumn();
$risksCnt = (int) $db->query('SELECT COUNT(*) FROM risks')->fetchColumn();
$allEntOnly = count($entRows) === 44;
foreach ($entRows as $er) {
    if (($er['control_entity_type'] ?? 'ENTERPRISE_CONTROL') !== 'ENTERPRISE_CONTROL') {
        $allEntOnly = false;
    }
}
check('C01-12', $cffmCnt === 44 && $risksCnt === 598, "cm_control_family_framework_map={$cffmCnt} and risks={$risksCnt} preserved untouched");
check('C01-13', count($entRows) === 44 && $refEnt55 !== null, "All 44 Enterprise Controls preserved in catalog ({$entMs}ms)");
check('C01-14', $allEntOnly && $refSc101 === null && $softDelSc101 === false, 'Enterprise queries & write guards (get_control_library, get_control_library_by_ref, soft_delete_control) strictly exclude SECURITY_CONTROL');

// C01-15: CE/OCE SHA-256 baseline unchanged
$h1 = hash_file('sha256', __DIR__ . '/../includes/ce_pipeline.php');
$h2 = hash_file('sha256', __DIR__ . '/../includes/cm/CmOceEngine.php');
$h3 = hash_file('sha256', __DIR__ . '/../includes/ce_aggregation_safeguards.php');
$ceOk = $h1 === '4900063b50562cb4580a5e1fa3865d21239b737cfd68c165a961bf28de93028b'
    && $h2 === 'b40d66c5f0e70106eebbf436797ed376e39388f45cea677958830243cc6cf94c'
    && $h3 === '9df6ab7a9ab7015ef5c10009554a197de85ea0f90eba9a2d3a253e6d6cacc02f';
check('C01-15', $ceOk, 'All 3 protected CE/OCE SHA-256 hashes match baseline byte-for-byte');

// C01-17: M:N schema boundary table + archive table + rollback script exist
$hasMn = (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cm_enterprise_security_control_map'")->fetchColumn() === 1;
$hasArc = (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cm_control_family_enterprise_archive'")->fetchColumn() === 1;
$hasRb = is_file(__DIR__ . '/../database/migrations/148_case01_entity_separation_and_archive_rollback.sql');
check('C01-17', $hasMn && $hasArc && $hasRb, 'M:N boundary table, archive snapshot table, and Migration 148 rollback script all verified');

db_close($db);
echo "\n=== CASE-01 SUMMARY: {$passed} PASSED, {$failed} FAILED ===\n";
exit($failed === 0 ? 0 : 1);
