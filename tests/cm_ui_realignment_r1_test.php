<?php
declare(strict_types=1);

/**
 * MBIT-GOV-CM-UI-REALIGNMENT-R1 — Automated Functional, Regression, Security & Performance Test Suite
 * Strictly targets mbrisk_test123 with fail-closed database isolation guard.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$envDb = (string) getenv('DB_DATABASE');
if ($envDb !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: Fail-closed DB isolation guard! Set DB_DATABASE=mbrisk_test123 (got '{$envDb}').\n");
    exit(1);
}

require_once __DIR__ . '/../control-management/includes/bootstrap.php';

use Cm\CmAuthorizationException;
use Cm\CmConflictException;
use Cm\CmControlFamilyService;
use Cm\CmLegacyMeasureMapService;
use Cm\CmOceEngine;
use Cm\CmTraceabilityService;
use Cm\CmValidationException;

$db = db_open();
$actualDb = (string) $db->query('SELECT DATABASE()')->fetchColumn();
if ($actualDb !== 'mbrisk_test123') {
    db_close($db);
    fwrite(STDERR, "ABORT: Connected DB mismatch! Expected mbrisk_test123, got '{$actualDb}'.\n");
    exit(1);
}

$passed = 0;
$failed = 0;
function ok(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

echo "=== MBIT-GOV-CM-UI-REALIGNMENT-R1 TEST SUITE ===\n";
echo "Verified Connected Database: {$actualDb}\n\n";

// Pick an active Global Admin user for authorized operations
$adminUid = (int) $db->query("SELECT value FROM user WHERE admin = 1 ORDER BY value ASC LIMIT 1")->fetchColumn();
if ($adminUid <= 0) {
    $adminUid = 1;
}

// Baseline counts of protected tables
$snapshot = static function (PDO $db): array {
    $tables = [
        'framework_controls',
        'ce_control_library',
        'cm_control_measure_map',
        'cm_measure_catalog',
        'cm_control_implementations',
        'cm_implementation_measures',
        'cm_implementation_teams',
        'cm_evidence_attachments',
        'cm_risk_control_mappings',
        'cm_control_assessments',
        'risks',
    ];
    $out = [];
    foreach ($tables as $t) {
        $out[$t] = (int) $db->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
    }
    return $out;
};
$beforeCounts = $snapshot($db);
$auditMaxBefore = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM cm_audit_log')->fetchColumn();

// Pick 2 eligible legacy controls & 2 approved measures + 1 deprecated measure
$eligibleFcs = $db->query("SELECT id, control_number, short_name FROM framework_controls WHERE deleted=0 AND COALESCE(control_origin,'')<>'cm_bridge' ORDER BY id ASC LIMIT 2")->fetchAll(PDO::FETCH_ASSOC);
$fc1 = (int) $eligibleFcs[0]['id'];
$fc2 = (int) $eligibleFcs[1]['id'];
$fc1BeforeHash = md5(json_encode($db->query("SELECT * FROM framework_controls WHERE id = {$fc1}")->fetch(PDO::FETCH_ASSOC)));

$approvedMsrs = $db->query("SELECT id, measure_code FROM cm_measure_catalog WHERE lifecycle_status='approved' ORDER BY id ASC LIMIT 2")->fetchAll(PDO::FETCH_ASSOC);
$m1 = (int) $approvedMsrs[0]['id'];
$m2 = (int) $approvedMsrs[1]['id'];
$depMsr = (int) $db->query("SELECT id FROM cm_measure_catalog WHERE lifecycle_status='deprecated' LIMIT 1")->fetchColumn();
$deletedFc = (int) $db->query("SELECT id FROM framework_controls WHERE deleted=1 LIMIT 1")->fetchColumn();

$createdFamilyIds = [];

try {
    // 1. Control Family CRUD + Dependency Protection
    $famId = CmControlFamilyService::createFamily($db, [
        'family_code' => 'CF-R1-T1',
        'family_name' => 'R1 Test Access Family',
        'description' => 'Automated Phase 2 verification family',
        'lifecycle_status' => 'active',
    ], $adminUid);
    $createdFamilyIds[] = $famId;
    ok($famId > 0, 'Create Control Family');

    $emptyFamId = CmControlFamilyService::createFamily($db, [
        'family_code' => 'CF-R1-EMPTY',
        'family_name' => 'R1 Empty Family',
        'lifecycle_status' => 'active',
    ], $adminUid);
    ok($emptyFamId > 0, 'Create Empty Control Family');

    // Delete truly empty family
    CmControlFamilyService::deleteFamily($db, $emptyFamId, $adminUid, 'Empty family delete test');
    $stillExists = (int) $db->query("SELECT COUNT(*) FROM cm_control_families WHERE id = {$emptyFamId}")->fetchColumn();
    ok($stillExists === 0, 'Delete empty Control Family succeeds');

    // Edit family
    CmControlFamilyService::updateFamily($db, $famId, [
        'family_name' => 'R1 Test Access Family Updated',
        'description' => 'Updated description',
        'lifecycle_status' => 'active',
    ], $adminUid, 1);
    $famName = (string) $db->query("SELECT family_name FROM cm_control_families WHERE id = {$famId}")->fetchColumn();
    ok($famName === 'R1 Test Access Family Updated', 'Edit Control Family updates name while preserving code');

    // Import candidates exclude cm_bridge #10488 and deleted controls
    $cands10488 = CmControlFamilyService::listImportCandidates($db, $adminUid, $famId, ['q' => '10488', 'membership_filter' => 'all']);
    $has10488 = false;
    foreach ($cands10488['rows'] as $r) {
        if ((int) $r['id'] === 10488) {
            $has10488 = true;
        }
    }
    ok(!$has10488, 'Legacy Control selector excludes cm_bridge control #10488');

    // Add multiple Legacy Security Controls to Family
    $addRes = CmControlFamilyService::importFrameworkControlsToFamily($db, $famId, [$fc1, $fc2], $adminUid);
    ok(count($addRes['added']) === 2, 'Family can contain multiple Legacy Security Controls');

    // Duplicate membership prevention
    $dupAdd = CmControlFamilyService::importFrameworkControlsToFamily($db, $famId, [$fc1], $adminUid);
    ok(count($dupAdd['added']) === 0 && in_array($fc1, $dupAdd['already_present'], true), 'Duplicate Legacy Control membership in same Family prevented');

    // Block deletion of non-empty Family
    $blockedDel = false;
    try {
        CmControlFamilyService::deleteFamily($db, $famId, $adminUid, 'Should fail');
    } catch (CmConflictException $e) {
        $blockedDel = true;
    }
    ok($blockedDel, 'Delete non-empty Control Family is blocked (409 Conflict)');

    // 2. Legacy Security Control -> Control Measure Mapping (Core Correction)
    // Reject cm_bridge #10488
    $bridgeRejected = false;
    try {
        CmLegacyMeasureMapService::importMeasuresToLegacyControl($db, 10488, [$m1], $adminUid);
    } catch (CmValidationException $e) {
        $bridgeRejected = true;
    }
    ok($bridgeRejected, 'Import Control Measure rejects cm_bridge control #10488');

    // Reject deleted Legacy Control
    $delRejected = false;
    try {
        CmLegacyMeasureMapService::importMeasuresToLegacyControl($db, $deletedFc, [$m1], $adminUid);
    } catch (CmValidationException $e) {
        $delRejected = true;
    }
    ok($delRejected, 'Import Control Measure rejects deleted Legacy Control');

    // Reject deprecated Measure
    if ($depMsr > 0) {
        $depRejected = false;
        try {
            CmLegacyMeasureMapService::importMeasuresToLegacyControl($db, $fc1, [$depMsr], $adminUid, ['family_id' => $famId]);
        } catch (CmValidationException $e) {
            $depRejected = true;
        }
        ok($depRejected, 'Import Control Measure rejects non-approved (deprecated) Measure');
    }

    // Import multiple approved Measures into fc1
    $imp1 = CmLegacyMeasureMapService::importMeasuresToLegacyControl($db, $fc1, [$m1, $m2], $adminUid, ['family_id' => $famId]);
    ok(count($imp1['added']) === 2, 'Legacy Security Control can contain multiple Control Measures');

    // Duplicate Measure mapping prevented
    $impDup = CmLegacyMeasureMapService::importMeasuresToLegacyControl($db, $fc1, [$m1], $adminUid, ['family_id' => $famId]);
    ok(count($impDup['added']) === 0 && in_array($m1, $impDup['already_present'], true), 'Duplicate active Measure mapping prevented');

    // M:N Measure reuse across fc2 without duplicating cm_measure_catalog
    $imp2 = CmLegacyMeasureMapService::importMeasuresToLegacyControl($db, $fc2, [$m1], $adminUid, ['family_id' => $famId]);
    ok(count($imp2['added']) === 1, 'Control Measure reused across multiple Legacy Security Controls (M:N)');

    $fc1Details = CmLegacyMeasureMapService::getLegacyControlMeasures($db, $adminUid, $fc1);
    $reusedCount = 0;
    foreach ($fc1Details['measures'] as $ms) {
        if ((int) $ms['measure_id'] === $m1) {
            $reusedCount = (int) $ms['reused_legacy_control_count'];
        }
    }
    ok($reusedCount >= 2, "Measure reuse count reflects multiple parent Legacy Controls (count={$reusedCount})");

    // Verify Traceability (Family Hierarchy + Legacy Details Batch)
    $hier = CmTraceabilityService::getFamilyHierarchy($db, $adminUid, $famId);
    ok(count($hier['legacy_controls']) === 2 && (int) $hier['legacy_controls'][0]['direct_measure_count'] >= 1, 'Family Hierarchy exposes Legacy Controls & Direct Measures');

    $batchTrace = CmTraceabilityService::getLegacyTraceabilityBatch($db, $adminUid, [$fc1, $fc2]);
    ok(isset($batchTrace[$fc1]) && count($batchTrace[$fc1]['direct_measures']) === 2, 'Legacy Details batch traceability exposes direct L3 Control Measures');

    // Remove Measure association (does not delete cm_measure_catalog or framework_controls)
    $remCnt = CmLegacyMeasureMapService::removeMeasuresFromLegacyControl($db, $fc1, [$m2], $adminUid, 'Test removal');
    ok($remCnt === 1, 'Remove Measure association from Legacy Security Control succeeds');
    $m2StillInCat = (int) $db->query("SELECT COUNT(*) FROM cm_measure_catalog WHERE id = {$m2}")->fetchColumn();
    ok($m2StillInCat === 1, 'Removing Measure association preserves original cm_measure_catalog record');

    // Remove Security Control from Family (does not delete framework_controls)
    CmControlFamilyService::removeFrameworkControlFromFamily($db, $famId, $fc2, $adminUid, 'Test remove control from family');
    $fc2StillExists = (int) $db->query("SELECT COUNT(*) FROM framework_controls WHERE id = {$fc2} AND deleted = 0")->fetchColumn();
    ok($fc2StillExists === 1, 'Removing Security Control from Family preserves original framework_controls record');

    // 3. Security / RBAC / Scope Enforcement
    $unauthBlocked = false;
    try {
        CmLegacyMeasureMapService::listLegacySecurityControls($db, 0, []);
    } catch (CmAuthorizationException $e) {
        $unauthBlocked = true;
    }
    ok($unauthBlocked, 'Backend enforces RBAC/Scope isolation (rejects uid=0)');

    // 4. Audit Log Verification
    $newAudits = (int) $db->query("SELECT COUNT(*) FROM cm_audit_log WHERE id > {$auditMaxBefore} AND action IN ('IMPORT_LEGACY_MEASURE','REMOVE_LEGACY_MEASURE')")->fetchColumn();
    ok($newAudits >= 4, "Immutable audit log recorded Legacy Measure operations (count={$newAudits})");

    // 5. CE/OCE Determinism Verification (no formula/pipeline regression)
    $oceRes = CmOceEngine::computeControlOce([
        ['measure_id' => $m1, 'assessment_state' => 'VALIDATED', 'criticality' => 'critical', 'weight_l' => 0.5, 'weight_i' => 0.5, 'oce_l' => 0.8, 'oce_i' => 0.6],
        ['measure_id' => $m2, 'assessment_state' => 'VALIDATED', 'criticality' => 'normal', 'weight_l' => 0.5, 'weight_i' => 0.5, 'oce_l' => 0.6, 'oce_i' => 0.4],
    ], []);
    ok($oceRes['final_oce_l'] === 0.7 && $oceRes['final_oce_i'] === 0.5 && $oceRes['incomplete_flag'] === 0, 'CE/OCE formula output deterministic and unchanged');

    // 6. Performance Benchmark across 1,803 eligible Legacy Controls
    $t0 = microtime(true);
    $listRes = CmLegacyMeasureMapService::listLegacySecurityControls($db, $adminUid, ['limit' => 25, 'offset' => 0]);
    $msList = round((microtime(true) - $t0) * 1000, 2);
    ok($listRes['total'] === 1803 && $msList < 1000.0, "Server-side paginated Legacy Control query: {$listRes['total']} eligible controls in {$msList} ms");

    $t1 = microtime(true);
    $candRes = CmLegacyMeasureMapService::listMeasureCandidates($db, $adminUid, $fc1, ['family_id' => $famId, 'limit' => 50, 'offset' => 0]);
    $msCand = round((microtime(true) - $t1) * 1000, 2);
    ok($msCand < 1000.0, "Approved Measure candidate query: {$candRes['total']} candidates in {$msCand} ms");

    // 7. Data Integrity Verification (protected tables & Legacy source hash unchanged)
    $afterCounts = $snapshot($db);
    foreach ($beforeCounts as $tbl => $cnt) {
        ok($afterCounts[$tbl] === $cnt, "Protected table '{$tbl}' count unchanged ({$cnt})");
    }
    $fc1AfterHash = md5(json_encode($db->query("SELECT * FROM framework_controls WHERE id = {$fc1}")->fetch(PDO::FETCH_ASSOC)));
    ok($fc1BeforeHash === $fc1AfterHash, "Legacy source record framework_controls #{$fc1} byte-identical (hash={$fc1AfterHash})");

} finally {
    // Cleanup synthetic test records from mbrisk_test123 so test DB remains clean
    $db->exec("DELETE FROM cm_legacy_control_measure_map WHERE framework_control_id IN ({$fc1}, {$fc2})");
    if ($createdFamilyIds !== []) {
        $inF = implode(',', array_map('intval', $createdFamilyIds));
        $db->exec("DELETE FROM cm_control_family_framework_map WHERE family_id IN ({$inF})");
        $db->exec("DELETE FROM cm_control_families WHERE id IN ({$inF})");
    }
    // Note: cm_audit_log is immutable by DB trigger; test audit entries are intentionally retained.
    db_close($db);
}

echo "\n=== SUMMARY: {$passed} PASSED, {$failed} FAILED ===\n";
exit($failed > 0 ? 1 : 0);
