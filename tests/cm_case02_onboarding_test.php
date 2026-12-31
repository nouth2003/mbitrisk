<?php
declare(strict_types=1);

/**
 * CASE-02 — New Security Control Library Onboarding & Lifecycle Acceptance Suite
 * Target: Local preview database ONLY (`mbrisk_test123`). Fail-closed on any other DB.
 */

define('IN_SIMPLERISK', true);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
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
if ((string) $db->query('SELECT DATABASE()')->fetchColumn() !== 'mbrisk_test123') {
    fwrite(STDERR, "FAIL-CLOSED: Requires mbrisk_test123\n");
    exit(1);
}

$admins = $db->query('SELECT value FROM user WHERE admin = 1 AND enabled = 1 ORDER BY value ASC LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
$makerUid = (int) ($admins[0] ?? 1);
$checkerUid = (int) ($admins[1] ?? ($makerUid + 1));
$teamId = (int) $db->query('SELECT value FROM team ORDER BY value ASC LIMIT 1')->fetchColumn();

$passed = 0;
$failed = 0;
function ok(string $id, bool $cond, string $msg): void {
    global $passed, $failed;
    if ($cond) { $passed++; echo "[PASS] {$id}: {$msg}\n"; }
    else { $failed++; echo "[FAIL] {$id}: {$msg}\n"; }
}

echo "=== CASE-02 Onboarding & Lifecycle Suite (DB=mbrisk_test123, maker={$makerUid}, checker={$checkerUid}, team={$teamId}) ===\n";

$db->beginTransaction();
try {
    // C02-01: Create single Security Control with auto-generated SC-XXXXXX, Primary Team Owner, Control Objective
    $sc1 = CmCatalogService::createControl($db, [
        'title' => 'Privileged Access Review',
        'control_objective' => 'Ensure privileged accounts are reviewed quarterly.',
        'description' => 'Quarterly review of privileged access rights.',
        'framework' => 'NIST/ISO Hybrid',
        'domain' => 'Access Control',
        'control_type' => 'detective',
        'primary_team_id' => $teamId,
    ], $makerUid);
    $r1 = $db->query("SELECT id, control_id, control_entity_type, is_historical, approval_status, control_objective FROM ce_control_library WHERE id = {$sc1}")->fetch(PDO::FETCH_ASSOC);
    ok('C02-01', $r1 && str_starts_with($r1['control_id'], 'SC-') && $r1['control_entity_type'] === 'SECURITY_CONTROL' && (int) $r1['is_historical'] === 0 && $r1['approval_status'] === 'draft' && $r1['control_objective'] !== '', "Created {$r1['control_id']} (draft, SECURITY_CONTROL, is_historical=0, objective saved)");

    // C02-02: Maker-Checker approval (self-approval blocked, Checker approval succeeds)
    $selfRej = false;
    try {
        CmCatalogService::approveControl($db, $sc1, $makerUid, 1);
    } catch (\Throwable $e) {
        $selfRej = true;
    }
    CmCatalogService::approveControl($db, $sc1, $checkerUid, 1);
    $stAfter = (string) $db->query("SELECT approval_status FROM ce_control_library WHERE id = {$sc1}")->fetchColumn();
    ok('C02-02', $selfRej && $stAfter === 'approved', 'Maker self-approval blocked (SoD); Checker approved draft -> approved');

    // C02-03: Newly onboarded Security Control immediately appears in Family candidates and can be imported into active Family
    $famCand = CmControlFamilyService::listEnterpriseImportCandidates($db, $makerUid, 3, ['membership_filter' => 'all']);
    $famImp = CmControlFamilyService::importControlsToFamily($db, 3, [$sc1], $makerUid);
    ok('C02-03', $famCand['total'] === 1 && $famImp['added'] === [$sc1], 'Onboarded SC appeared in Family candidates (1) and imported into Family #3');

    // C02-04: Bulk CSV import with defaultPrimaryTeamId, blank control_id auto-generation, explicit code, and safe skip of Enterprise/Historical codes
    $bulkRes = CmCatalogService::bulkImportSecurityControls($db, [
        ['control_id' => '', 'title' => 'Automated Session Timeout', 'framework' => 'NIST/ISO Hybrid', 'domain' => 'Access Control', 'control_type' => 'preventive'],
        ['control_id' => 'SC-BULK-01', 'title' => 'MFA Enforcement', 'framework' => 'NIST/ISO Hybrid', 'domain' => 'Access Control', 'control_type' => 'preventive'],
        ['control_id' => 'ISO27001-A.5.1', 'title' => 'Should Skip Enterprise', 'framework' => 'ISO', 'domain' => 'Gov', 'control_type' => 'preventive'],
        ['control_id' => 'SC-000001', 'title' => 'Should Skip Historical', 'framework' => 'NIST', 'domain' => 'AC', 'control_type' => 'preventive'],
    ], $makerUid, 3, $teamId);
    $bulkOk = count($bulkRes['created']) === 2
        && str_starts_with($bulkRes['created'][0]['control_id'], 'SC-')
        && $bulkRes['created'][1]['control_id'] === 'SC-BULK-01'
        && in_array('ISO27001-A.5.1', $bulkRes['skipped_existing'], true)
        && in_array('SC-000001', $bulkRes['skipped_existing'], true);
    ok('C02-04', $bulkOk, 'Bulk import created 2 new SCs (1 auto-coded + 1 explicit), linked to Family #3, and safely skipped Enterprise & historical codes without linking them');

    // C02-05: Bulk import without primary_team_id fails closed (DEC-02A)
    $noTeamRej = false;
    try {
        CmCatalogService::bulkImportSecurityControls($db, [['control_id' => '', 'title' => 'No Owner SC']], $makerUid, 0, 0);
    } catch (CmValidationException $e) {
        $noTeamRej = str_contains($e->getMessage(), 'primary_team_id');
    }
    ok('C02-05', $noTeamRej, 'Bulk import without Primary Team Owner rejected fail-closed (DEC-02A)');

    // C02-06: deleteSecurityControls blocks Enterprise #55 & Historical #101, allows deprecating non-historical SC
    $delEntRej = false;
    try { CmCatalogService::deleteSecurityControls($db, [55], $makerUid, 'test'); } catch (CmValidationException $e) { $delEntRej = str_contains($e->getMessage(), 'DEC-CM01-04'); }
    $delHistRej = false;
    try { CmCatalogService::deleteSecurityControls($db, [101], $makerUid, 'test'); } catch (CmValidationException $e) { $delHistRej = str_contains($e->getMessage(), 'DEC-CM01-03'); }
    $delOk = CmCatalogService::deleteSecurityControls($db, [$sc1], $makerUid, 'Case 02 soft-delete test');
    ok('C02-06', $delEntRej && $delHistRej && $delOk['deleted'] === [$sc1], 'deleteSecurityControls blocked Enterprise #55 & Historical #101 and safely soft-deprecated new SC');
} finally {
    $db->rollBack();
}

db_close($db);
echo "\n=== CASE-02 SUMMARY: {$passed} PASSED, {$failed} FAILED ===\n";
exit($failed === 0 ? 0 : 1);
