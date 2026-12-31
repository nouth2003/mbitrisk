<?php
declare(strict_types=1);

/**
 * MBIT-CM-IMPLEMENTATION-R1 — 21-Case Automated Acceptance & Regression Suite (T01-T21)
 * Target: Local preview database ONLY (`mbrisk_test123`). Fail-closed on any other DB.
 */

define('IN_SIMPLERISK', true);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac_unified.php';
require_once __DIR__ . '/../includes/rbac_scope.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmScopeService.php';
require_once __DIR__ . '/../includes/cm/CmControlFamilyService.php';
require_once __DIR__ . '/../includes/cm/CmControlOwnershipService.php';
require_once __DIR__ . '/../includes/cm/CmCodeGeneratorService.php';
require_once __DIR__ . '/../includes/cm/CmLegacyMeasureMapService.php';
require_once __DIR__ . '/../includes/cm/CmMeasureSourceService.php';
require_once __DIR__ . '/../includes/cm/CmCatalogService.php';

use Cm\CmAuthorizationException;
use Cm\CmCatalogService;
use Cm\CmControlFamilyService;
use Cm\CmLegacyMeasureMapService;
use Cm\CmMeasureSourceService;
use Cm\CmValidationException;

$db = db_open();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
if ($dbName !== 'mbrisk_test123') {
    fwrite(STDERR, "FAIL-CLOSED: Test suite requires mbrisk_test123, connected to {$dbName}\n");
    exit(1);
}

// Find an active global admin user in mbrisk_test123
$adminUid = (int) $db->query("SELECT value FROM user WHERE admin = 1 AND enabled = 1 ORDER BY value ASC LIMIT 1")->fetchColumn();
if ($adminUid <= 0) {
    $adminUid = 1;
}

$passed = 0;
$failed = 0;
function assertCase(string $id, bool $cond, string $detail): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$id}: {$detail}\n";
    } else {
        $failed++;
        echo "[FAIL] {$id}: {$detail}\n";
    }
}

echo "=== MBIT-CM-IMPLEMENTATION-R1 Acceptance Suite (DB={$dbName}, uid={$adminUid}) ===\n";

// T01: Family candidate search returns ONLY SECURITY_CONTROL
$t01 = CmControlFamilyService::listEnterpriseImportCandidates($db, $adminUid, 3, ['membership_filter' => 'all']);
$t01Codes = array_map(static fn(array $r): string => (string) $r['control_id'], $t01['rows']);
$t01AllSc = count($t01Codes) === 3 && count(array_filter($t01Codes, static fn(string $c): bool => str_starts_with($c, 'SC-'))) === 3;
assertCase('T01', $t01AllSc, 'Family candidates returned strictly 3 SECURITY_CONTROL rows: ' . implode(', ', $t01Codes));

// T02: Enterprise Control ID rejected by Family import
$t02Rejected = false;
try {
    CmControlFamilyService::importControlsToFamily($db, 3, [55], $adminUid);
} catch (CmValidationException $e) {
    $t02Rejected = str_contains($e->getMessage(), 'SECURITY_CONTROL');
}
assertCase('T02', $t02Rejected, 'Enterprise Control #55 (ISO27001-A.5.1) rejected by importControlsToFamily');

// T03: Legacy Control ID rejected by Family import (DEC-ARCH-04)
$t03Rejected = false;
$cffmBefore = (int) $db->query('SELECT COUNT(*) FROM cm_control_family_framework_map')->fetchColumn();
try {
    CmControlFamilyService::importFrameworkControlsToFamily($db, 3, [10475], $adminUid);
} catch (CmValidationException $e) {
    $t03Rejected = str_contains($e->getMessage(), 'DEC-ARCH-04');
}
$cffmAfter = (int) $db->query('SELECT COUNT(*) FROM cm_control_family_framework_map')->fetchColumn();
assertCase('T03', $t03Rejected && $cffmBefore === 44 && $cffmAfter === 44, "Legacy Family import rejected; cm_control_family_framework_map preserved at {$cffmAfter} rows");

// T04 & T05: Inactive Security Control & Inactive Family rejected (tested inside rolled-back tx)
$db->beginTransaction();
try {
    $db->exec("UPDATE ce_control_library SET status = 'inactive' WHERE id = 103");
    $t04Rej = false;
    try {
        CmControlFamilyService::importControlsToFamily($db, 1, [103], $adminUid);
    } catch (CmValidationException $e) {
        $t04Rej = true;
    }
    assertCase('T04', $t04Rej, 'Inactive Security Control #103 rejected by Family import');

    $db->exec("UPDATE cm_control_families SET lifecycle_status = 'inactive' WHERE id = 1");
    $t05RejCand = false;
    $t05RejImp = false;
    try {
        CmControlFamilyService::listEnterpriseImportCandidates($db, $adminUid, 1, []);
    } catch (CmValidationException $e) {
        $t05RejCand = true;
    }
    try {
        CmControlFamilyService::importControlsToFamily($db, 1, [101], $adminUid);
    } catch (CmValidationException $e) {
        $t05RejImp = true;
    }
    assertCase('T05', $t05RejCand && $t05RejImp, 'Inactive Family #1 rejected on both candidate search and import');
} finally {
    $db->rollBack();
}

// T06: 1,803 Legacy Control reconciliation
$cnt1803 = (int) $db->query('SELECT COUNT(*) FROM framework_controls fc INNER JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id WHERE fc.deleted = 0')->fetchColumn();
$dupMap = CmMeasureSourceService::loadCanonicalMapByDuplicateKey($db);
assertCase('T06', $cnt1803 === 1803 && count($dupMap) === 6, "Reconciled exact {$cnt1803} active Legacy Controls and " . count($dupMap) . ' duplicate groups');

// T07 & T15: Option B visibility, 4 distinct counts, Vietnamese/collation-safe search & pagination performance
$tStart = microtime(true);
$t07 = CmCatalogService::listMeasureImportCandidates($db, $adminUid, 101, ['membership_filter' => 'all', 'limit' => 50, 'offset' => 0]);
$elapsedMs = round((microtime(true) - $tStart) * 1000, 1);
$cnts = $t07['counts'] ?? [];
$t07Search = CmCatalogService::listMeasureImportCandidates($db, $adminUid, 101, ['membership_filter' => 'all', 'q' => 'Kiểm soát']);
$t07Ok = ($cnts['visible_sources'] ?? 0) === 1843
    && ($cnts['visible_catalog'] ?? 0) === 40
    && ($cnts['visible_legacy'] ?? 0) === 1803
    && ($cnts['eligible_sources'] ?? 0) === 40
    && ($cnts['materialized_measures'] ?? 0) === 40
    && ($cnts['active_associations'] ?? 0) === 40
    && $t07Search['total'] >= 1;
assertCase('T07', $t07Ok, "Option B counts verified (vis={$cnts['visible_sources']}, elig={$cnts['eligible_sources']}, mat={$cnts['materialized_measures']}, active={$cnts['active_associations']}; search_hits={$t07Search['total']}; {$elapsedMs}ms)");

$t15Page = CmCatalogService::listMeasureImportCandidates($db, $adminUid, 101, ['membership_filter' => 'all', 'limit' => 50, 'offset' => 1800]);
assertCase('T15', count($t15Page['rows']) === 43 && $t15Page['total'] === 1843, 'Pagination tail (offset=1800) returned exact remaining 43 of 1,843 rows');

// T08: Existing 40 Catalog Measures preserved, deprecated #1 excluded
$t08 = CmCatalogService::listMeasureImportCandidates($db, $adminUid, 101, ['source_origin' => 'CATALOG', 'membership_filter' => 'all', 'limit' => 100]);
$hasDep1 = false;
foreach ($t08['rows'] as $r) {
    if ((int) ($r['measure_id'] ?? 0) === 1) {
        $hasDep1 = true;
    }
}
$imFkCount = (int) $db->query('SELECT COUNT(*) FROM cm_implementation_measures')->fetchColumn();
assertCase('T08', $t08['total'] === 40 && !$hasDep1 && $imFkCount === 5, "40 approved Catalog Measures preserved; deprecated #1 excluded; cm_implementation_measures={$imFkCount}");

// T09, T10, T11, T12, T17: Full Import -> Duplicate -> Remove -> Re-import -> Concurrency -> Audit (in rolled-back tx!)
$db->beginTransaction();
try {
    // Measure #6 was previously expired (id=72, version=1 REMOVED) on Control #101 -> importing it is a real RE-IMPORT (version=2)!
    $imp1 = CmCatalogService::importMeasuresToControl($db, 101, [6], $adminUid, ['family_id' => 3]);
    $impDup = CmCatalogService::importMeasuresToControl($db, 101, [6], $adminUid, ['family_id' => 3]);
    assertCase('T09', $imp1['added'] === [6] && $imp1['reimported'] === [6] && $impDup['added'] === [] && $impDup['already_present'] === [6], 'Re-import on #101/#6 succeeded (v2) and duplicate while ACTIVE skipped idempotently');

    // T12: DB-level unique active_pair_key prevents concurrent duplicate active insert
    $t12Blocked = false;
    try {
        $db->exec("INSERT INTO cm_control_measure_map (library_control_id, measure_id, is_mandatory, display_order, criticality, weight_l, weight_i, version, membership_status, effective_from, created_by, row_version) VALUES (101, 6, 1, 99, 'normal', 0.1, 0.1, 99, 'ACTIVE', CURDATE(), {$adminUid}, 1)");
    } catch (\PDOException $e) {
        $t12Blocked = ((string) $e->getCode() === '23000');
    }
    assertCase('T12', $t12Blocked, 'DB UNIQUE uq_cmm_active_pair enforced at most 1 ACTIVE association under concurrent insert');

    // T10: Remove v2 -> verify effective_to >= effective_from (same-day fix!) and history preserved
    $remCnt = CmCatalogService::removeMeasuresFromControl($db, 101, [6], $adminUid, 'R1 acceptance removal test');
    $v2Row = $db->query("SELECT version, membership_status, effective_from, effective_to, removed_by, removal_reason, active_pair_key FROM cm_control_measure_map WHERE library_control_id=101 AND measure_id=6 ORDER BY version DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $sameDayOk = $v2Row && $v2Row['membership_status'] === 'REMOVED' && $v2Row['effective_to'] >= $v2Row['effective_from'] && $v2Row['active_pair_key'] === null && (int) $v2Row['removed_by'] === $adminUid;
    assertCase('T10', $remCnt === 1 && $sameDayOk, "Removed v{$v2Row['version']} safely (from={$v2Row['effective_from']}, to={$v2Row['effective_to']}, key=NULL)");

    // T11: Re-import AGAIN after same-day removal -> inserts version=3 ACTIVE, preserving v1 & v2!
    $imp3 = CmCatalogService::importMeasuresToControl($db, 101, [6], $adminUid, ['family_id' => 3]);
    $allVers = $db->query("SELECT version, membership_status FROM cm_control_measure_map WHERE library_control_id=101 AND measure_id=6 ORDER BY version ASC")->fetchAll(PDO::FETCH_ASSOC);
    assertCase('T11', $imp3['added'] === [6] && $imp3['reimported'] === [6] && count($allVers) === 3 && (int) $allVers[2]['version'] === 3 && $allVers[2]['membership_status'] === 'ACTIVE', 'Second re-import created version=3 ACTIVE while preserving v1 & v2 REMOVED history');

    // T17: Audit events recorded for REIMPORT_MEASURE & REMOVE_MEASURE
    $audActions = $db->query("SELECT action FROM cm_audit_log WHERE object_type='CONTROL_MEASURE_MAP' AND action IN ('REIMPORT_MEASURE','REMOVE_MEASURE') ORDER BY id DESC LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
    assertCase('T17', in_array('REIMPORT_MEASURE', $audActions, true) && in_array('REMOVE_MEASURE', $audActions, true), 'Audit log captured REIMPORT_MEASURE and REMOVE_MEASURE events');
} finally {
    $db->rollBack();
}

// T13: Deprecated Catalog Measure #1 & Retired Legacy Control (deleted=1) rejected
$t13Cat = false;
try {
    CmCatalogService::importMeasuresToControl($db, 101, [1], $adminUid, ['family_id' => 3]);
} catch (CmValidationException $e) {
    $t13Cat = true;
}
$retiredFcId = (int) $db->query('SELECT id FROM framework_controls WHERE deleted = 1 LIMIT 1')->fetchColumn();
$t13Leg = false;
try {
    CmCatalogService::importMeasuresToControl($db, 101, [], $adminUid, ['family_id' => 3, 'legacy_framework_control_ids' => [$retiredFcId]]);
} catch (CmValidationException $e) {
    $t13Leg = true;
}
assertCase('T13', $t13Cat && $t13Leg, "Deprecated Catalog #1 and retired Legacy #{$retiredFcId} both rejected");

// T14: Unauthorized invalid user rejected
$t14Rej = false;
try {
    CmCatalogService::listMeasureImportCandidates($db, 0, 101, []);
} catch (CmAuthorizationException $e) {
    $t14Rej = true;
}
assertCase('T14', $t14Rej, 'Unauthorized uid=0 rejected with CmAuthorizationException');

// T16: Family context & mismatched family_id rejected
$t16Fams = $t07['control_families'] ?? [];
$t16Mismatch = false;
try {
    CmCatalogService::importMeasuresToControl($db, 101, [6], $adminUid, ['family_id' => 1]);
} catch (CmValidationException $e) {
    $t16Mismatch = true;
}
assertCase('T16', count($t16Fams) === 1 && (int) $t16Fams[0]['id'] === 3 && $t16Mismatch, 'Family context returned CF-0001 (#3) and mismatched family_id=1 rejected');

// T18: Option B — PLACEHOLDER/ARCHIVED (#8672) rejected server-side
$t18Rej = false;
try {
    CmCatalogService::importMeasuresToControl($db, 101, [], $adminUid, ['family_id' => 3, 'legacy_framework_control_ids' => [8672]]);
} catch (CmValidationException $e) {
    $t18Rej = str_contains($e->getMessage(), 'Option B');
}
assertCase('T18', $t18Rej, 'PLACEHOLDER/ARCHIVED #8672 rejected server-side (DEC-ARCH-02 Option B)');

// T19: Option B fail-closed — PLACEHOLDER/ACTIVE (#8674) & BUSINESS/REVIEW_REQUIRED (#10475) rejected
$t19Act = false;
$t19Rev = false;
try {
    CmCatalogService::importMeasuresToControl($db, 101, [], $adminUid, ['family_id' => 3, 'legacy_framework_control_ids' => [8674]]);
} catch (CmValidationException $e) {
    $t19Act = str_contains($e->getMessage(), 'DEC-ARCH-02B');
}
try {
    CmCatalogService::importMeasuresToControl($db, 101, [], $adminUid, ['family_id' => 3, 'legacy_framework_control_ids' => [10475]]);
} catch (CmValidationException $e) {
    $t19Rev = str_contains($e->getMessage(), 'DEC-ARCH-02C');
}
assertCase('T19', $t19Act && $t19Rev, 'PLACEHOLDER/ACTIVE #8674 (DEC-ARCH-02B) and BUSINESS/REVIEW_REQUIRED #10475 (DEC-ARCH-02C) both rejected fail-closed');

// T20: On-demand materialization, duplicate canonicalization (DEC-ARCH-03) & reuse across 2 Security Controls (rolled-back tx)
$db->beginTransaction();
try {
    // Temporarily promote duplicate pair 9640 & 9659 inside rolled-back tx to verify canonicalization + reuse
    $db->exec("UPDATE cm_legacy_control_registry SET classification='BUSINESS', lifecycle_status='ACTIVE', governance_status='APPROVED', mapping_eligible=1 WHERE framework_control_id IN (9640, 9659)");
    // Import secondary alias #9659 into SC-000001 (#101) -> must materialize canonical LEG-MSR-9640!
    $resAlias = CmCatalogService::importMeasuresToControl($db, 101, [], $adminUid, ['family_id' => 3, 'legacy_framework_control_ids' => [9659]]);
    $boundId = (int) ($resAlias['added'][0] ?? 0);
    $boundRow = $db->query("SELECT mc.measure_code, mc.source_origin, msm.source_framework_control_id FROM cm_measure_catalog mc INNER JOIN cm_measure_source_map msm ON msm.measure_id = mc.id WHERE mc.id = {$boundId}")->fetch(PDO::FETCH_ASSOC);
    // Import canonical #9640 into SC-000002 (#102) -> must reuse exact same measure_id (zero new materialization)!
    $resReuse = CmCatalogService::importMeasuresToControl($db, 102, [], $adminUid, ['family_id' => 3, 'legacy_framework_control_ids' => [9640]]);
    $t20Ok = $boundRow
        && $boundRow['measure_code'] === 'LEG-MSR-9640'
        && $boundRow['source_origin'] === 'LEGACY_CONTROL'
        && (int) $boundRow['source_framework_control_id'] === 9640
        && $resAlias['materialized'] === [$boundId]
        && $resReuse['added'] === [$boundId]
        && $resReuse['materialized'] === [];
    assertCase('T20', $t20Ok, "Alias #9659 materialized canonical {$boundRow['measure_code']} (#{$boundId}) and SC-000002 reused it with 0 duplicates");
} finally {
    $db->rollBack();
}

// T21: Active count excludes removed rows + Legacy Measure write path retired (DEC-ARCH-05) while reader works
$activeCnt101 = (int) $db->query("SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id = 101 AND membership_status = 'ACTIVE'")->fetchColumn();
$totalCnt101 = (int) $db->query("SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id = 101")->fetchColumn();
$t21WriteRej = false;
try {
    CmLegacyMeasureMapService::importMeasuresToLegacyControl($db, 10475, [2], $adminUid, ['family_id' => 3]);
} catch (CmValidationException $e) {
    $t21WriteRej = str_contains($e->getMessage(), 'DEC-ARCH-05');
}
$t21Reader = CmLegacyMeasureMapService::listLegacySecurityControls($db, $adminUid, ['limit' => 5]);
assertCase('T21', $activeCnt101 === 12 && $totalCnt101 === 13 && $t21WriteRej && is_array($t21Reader['rows']), "SC-000001 active measure_cnt={$activeCnt101} (vs total {$totalCnt101}); legacy measure write retired (DEC-ARCH-05); reader intact");

db_close($db);
echo "\n=== SUMMARY: {$passed} PASSED, {$failed} FAILED ===\n";
exit($failed === 0 ? 0 : 1);
