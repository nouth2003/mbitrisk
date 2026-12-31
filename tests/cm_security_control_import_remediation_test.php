<?php
declare(strict_types=1);

/**
 * Security Control Import Flow Remediation — Reproduction & Acceptance Test Suite
 *
 * Target: Isolated local test database (mbrisk_test123) ONLY.
 * Refuses to run if connected to production database `mbriskdata`.
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/cm/CmAuditService.php';
require_once dirname(__DIR__) . '/includes/cm/CmScopeService.php';
require_once dirname(__DIR__) . '/includes/cm/CmCodeGeneratorService.php';
require_once dirname(__DIR__) . '/includes/cm/CmControlOwnershipService.php';
require_once dirname(__DIR__) . '/includes/cm/CmLegacyMeasureMapService.php';
require_once dirname(__DIR__) . '/includes/cm/CmControlFamilyService.php';
require_once dirname(__DIR__) . '/includes/cm/CmCatalogService.php';

use Cm\CmAuthorizationException;
use Cm\CmCatalogService;
use Cm\CmControlFamilyService;
use Cm\CmValidationException;

$host = getenv('SIMPLERISK_DB_HOSTNAME') ?: 'mbrisk-db';
$port = getenv('SIMPLERISK_DB_PORT') ?: '3306';
$dbName = getenv('SIMPLERISK_DB_DATABASE') ?: 'mbrisk_test123';
$user = getenv('SIMPLERISK_DB_USERNAME') ?: 'simplerisk';
$pass = getenv('SIMPLERISK_DB_PASSWORD') ?: 'simplerisk';

if ($dbName === 'mbriskdata') {
    fwrite(STDERR, "ABORT: Refusing to run test suite against production database 'mbriskdata'.\n");
    exit(2);
}

$db = new PDO(
    "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$actualDb = (string) $db->query('SELECT DATABASE()')->fetchColumn();
if ($actualDb !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: Expected database 'mbrisk_test123', got '{$actualDb}'.\n");
    exit(2);
}

$passed = 0;
$failed = 0;
$failures = [];

$assert = static function (string $name, bool $cond, string $detail = '') use (&$passed, &$failed, &$failures): void {
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    } else {
        $failed++;
        $failures[] = "{$name}: {$detail}";
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

// Pick an admin user ID with valid RBAC scope
$adminUid = (int) $db->query("SELECT value FROM user WHERE admin = 1 ORDER BY value ASC LIMIT 1")->fetchColumn();
if ($adminUid <= 0) {
    $adminUid = 1;
}

// Pick an active Control Family and an active Enterprise Control that belongs to it
$famRows = $db->query("SELECT id, family_code, family_name FROM cm_control_families WHERE lifecycle_status = 'active' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$assert('T01 Active Control Families exist in mbrisk_test123', count($famRows) >= 2, 'count=' . count($famRows));

$targetFamId = (int) ($famRows[2]['id'] ?? $famRows[0]['id']);
$otherFamId = (int) ($famRows[0]['id'] === $targetFamId ? $famRows[1]['id'] : $famRows[0]['id']);

$mappedCtrlId = (int) $db->query(
    "SELECT cfm.enterprise_control_id
     FROM cm_control_family_map cfm
     INNER JOIN ce_control_library cl ON cl.id = cfm.enterprise_control_id
     WHERE cfm.family_id = {$targetFamId}
       AND cfm.membership_status = 'ACTIVE'
       AND cl.status = 'active'
       AND cl.approval_status <> 'deprecated'
     ORDER BY cl.id ASC LIMIT 1"
)->fetchColumn();

$assert('T02 Found active Enterprise Control in target Family', $mappedCtrlId > 0, "family_id={$targetFamId}, control_id={$mappedCtrlId}");

// ---------------------------------------------------------------------------
// 1. UI / Source-Level Contract Checks (Issue A1 & Issue A3)
// ---------------------------------------------------------------------------
$cfPanelSrc = (string) file_get_contents(dirname(__DIR__) . '/governance/includes/cm_control_family_panel.php');
$scPanelSrc = (string) file_get_contents(dirname(__DIR__) . '/governance/includes/cm_security_controls_panel.php');

$assert(
    'T03 [Issue A1] Control Family add modal exposes Enterprise vs Legacy track selector',
    strpos($cfPanelSrc, 'gov-cf-add-track') !== false
        && strpos($cfPanelSrc, "track=' + encodeURIComponent(") !== false
        && strpos($cfPanelSrc, "fd.append('enterprise_control_ids[]'") !== false,
    'Expected gov-cf-add-track selector and dynamic enterprise/legacy submission'
);

$assert(
    'T04 [Issue A3] Security Control Import Measure modal has Family selector & fetches full active controls independently of table pagination',
    strpos($scPanelSrc, 'gov-sc-im-family-filter') !== false
        && strpos($scPanelSrc, 'loadImportModalControls') !== false,
    'Expected gov-sc-im-family-filter and loadImportModalControls() decoupled from state.controls'
);

// ---------------------------------------------------------------------------
// 2. Service & SQL Tests inside Rolled-Back Transaction (Realistic Fixtures)
// ---------------------------------------------------------------------------
$db->beginTransaction();
try {
    // Create realistic temporary fixtures: inactive control, deprecated control, draft measure
    $db->exec(
        "INSERT INTO ce_control_library
            (control_id, title, domain, control_class, status, framework, category, control_type, is_custom, version, effective_from, approval_status, created_by, row_version, created_at)
         VALUES
            ('TMP-INACTIVE-991', 'Temp Inactive Control', 'Test', 'General', 'inactive', 'Enterprise', 'Operational', 'preventive', 1, 1, CURDATE(), 'approved', {$adminUid}, 1, NOW()),
            ('TMP-DEPREC-992', 'Temp Deprecated Control', 'Test', 'General', 'active', 'Enterprise', 'Operational', 'preventive', 1, 1, CURDATE(), 'deprecated', {$adminUid}, 1, NOW())"
    );
    $inactiveCtrlId = (int) $db->query("SELECT id FROM ce_control_library WHERE control_id = 'TMP-INACTIVE-991'")->fetchColumn();
    $deprecatedCtrlId = (int) $db->query("SELECT id FROM ce_control_library WHERE control_id = 'TMP-DEPREC-992'")->fetchColumn();

    $db->exec(
        "INSERT INTO cm_measure_catalog
            (measure_code, measure_name, measure_type, default_criticality, lifecycle_status, version, created_by, row_version, created_at)
         VALUES
            ('TMP-DRAFT-M991', 'Temp Draft Measure', 'preventive', 'normal', 'draft', 1, {$adminUid}, 1, NOW())"
    );
    $draftMeasureId = (int) $db->query("SELECT id FROM cm_measure_catalog WHERE measure_code = 'TMP-DRAFT-M991'")->fetchColumn();
    $deprecatedMeasureId = (int) $db->query("SELECT id FROM cm_measure_catalog WHERE lifecycle_status = 'deprecated' ORDER BY id ASC LIMIT 1")->fetchColumn();

    // T05 [Issue A2]: listEnterpriseImportCandidates must exclude inactive and deprecated controls
    $entCand = CmControlFamilyService::listEnterpriseImportCandidates($db, $adminUid, $targetFamId, [
        'membership_filter' => 'all',
        'limit' => 100,
    ]);
    $candIds = array_map(static fn(array $r): int => (int) $r['id'], $entCand['rows']);
    $assert(
        'T05 [Issue A2] listEnterpriseImportCandidates excludes inactive & deprecated controls',
        !in_array($inactiveCtrlId, $candIds, true) && !in_array($deprecatedCtrlId, $candIds, true),
        'inactive_present=' . (in_array($inactiveCtrlId, $candIds, true) ? 'YES' : 'NO')
        . ', deprecated_present=' . (in_array($deprecatedCtrlId, $candIds, true) ? 'YES' : 'NO')
        . ', total=' . $entCand['total']
    );

    // T06 [Issue A2]: importControlsToFamily server-side rejects inactive/deprecated controls
    $rejectedInactive = false;
    try {
        CmControlFamilyService::importControlsToFamily($db, $targetFamId, [$inactiveCtrlId], $adminUid);
    } catch (CmValidationException $e) {
        $rejectedInactive = true;
    }
    $rejectedDeprecated = false;
    try {
        CmControlFamilyService::importControlsToFamily($db, $targetFamId, [$deprecatedCtrlId], $adminUid);
    } catch (CmValidationException $e) {
        $rejectedDeprecated = true;
    }
    $assert(
        'T06 [Issue A2] importControlsToFamily server-side rejects inactive & deprecated Enterprise Controls',
        $rejectedInactive && $rejectedDeprecated,
        'rejected_inactive=' . ($rejectedInactive ? 'YES' : 'NO') . ', rejected_deprecated=' . ($rejectedDeprecated ? 'YES' : 'NO')
    );

    // T07 [Issue B1]: listMeasureImportCandidates excludes deprecated (#1) and draft measures, returns control_families & legacy_parent_count
    $msrCand = CmCatalogService::listMeasureImportCandidates($db, $adminUid, $mappedCtrlId, [
        'membership_filter' => 'all',
        'limit' => 100,
    ]);
    $msrIds = array_map(static fn(array $r): int => (int) $r['id'], $msrCand['rows']);
    $hasLegacyProv = isset($msrCand['rows'][0]) && array_key_exists('legacy_parent_count', $msrCand['rows'][0]);
    $hasControlFamilies = array_key_exists('control_families', $msrCand) && is_array($msrCand['control_families']);
    $assert(
        'T07 [Issue B1] listMeasureImportCandidates excludes deprecated & draft measures',
        !in_array($deprecatedMeasureId, $msrIds, true) && !in_array($draftMeasureId, $msrIds, true) && $msrCand['total'] === 40,
        'deprecated_present=' . (in_array($deprecatedMeasureId, $msrIds, true) ? 'YES' : 'NO')
        . ', draft_present=' . (in_array($draftMeasureId, $msrIds, true) ? 'YES' : 'NO')
        . ', total=' . $msrCand['total']
    );
    $assert(
        'T08 [Issue B1] listMeasureImportCandidates exposes control_families context and legacy_parent_count provenance',
        $hasControlFamilies && $hasLegacyProv,
        'control_families=' . ($hasControlFamilies ? count($msrCand['control_families']) : 'MISSING')
        . ', legacy_parent_count=' . ($hasLegacyProv ? 'PRESENT' : 'MISSING')
    );

    // T09 [Issue B2]: importMeasuresToControl server-side rejects deprecated & draft measures (UI bypass protection)
    $rejectedDepMsr = false;
    try {
        CmCatalogService::importMeasuresToControl($db, $mappedCtrlId, [$deprecatedMeasureId], $adminUid, ['family_id' => $targetFamId]);
    } catch (CmValidationException $e) {
        $rejectedDepMsr = true;
    }
    $rejectedDraftMsr = false;
    try {
        CmCatalogService::importMeasuresToControl($db, $mappedCtrlId, [$draftMeasureId], $adminUid, ['family_id' => $targetFamId]);
    } catch (CmValidationException $e) {
        $rejectedDraftMsr = true;
    }
    $assert(
        'T09 [Issue B2] importMeasuresToControl rejects deprecated & draft measures server-side',
        $rejectedDepMsr && $rejectedDraftMsr,
        'rejected_deprecated=' . ($rejectedDepMsr ? 'YES' : 'NO') . ', rejected_draft=' . ($rejectedDraftMsr ? 'YES' : 'NO')
    );

    // T10 [Issue B2]: importMeasuresToControl rejects deprecated target Security Control
    $unmappedApprovedMsrId = (int) $db->query(
        "SELECT mc.id FROM cm_measure_catalog mc
         WHERE mc.lifecycle_status = 'approved'
           AND NOT EXISTS (
               SELECT 1 FROM cm_control_measure_map cmm
               WHERE cmm.measure_id = mc.id AND cmm.library_control_id = {$mappedCtrlId}
                 AND (cmm.effective_to IS NULL OR cmm.effective_to >= CURDATE())
           )
         ORDER BY mc.id ASC LIMIT 1"
    )->fetchColumn();

    $rejectedDepTarget = false;
    try {
        CmCatalogService::importMeasuresToControl($db, $deprecatedCtrlId, [$unmappedApprovedMsrId], $adminUid);
    } catch (CmValidationException $e) {
        $rejectedDepTarget = true;
    }
    $assert(
        'T10 [Issue B2] importMeasuresToControl rejects deprecated target Security Control',
        $rejectedDepTarget,
        'rejected=' . ($rejectedDepTarget ? 'YES' : 'NO')
    );

    // T11 [Issue B2]: importMeasuresToControl enforces Family membership when family_id is provided
    $rejectedWrongFam = false;
    try {
        CmCatalogService::importMeasuresToControl($db, $mappedCtrlId, [$unmappedApprovedMsrId], $adminUid, ['family_id' => $otherFamId]);
    } catch (CmValidationException $e) {
        $rejectedWrongFam = true;
    }
    $assert(
        'T11 [Issue B2] importMeasuresToControl rejects mismatched family_id server-side',
        $rejectedWrongFam,
        "control_id={$mappedCtrlId}, wrong_family_id={$otherFamId}, rejected=" . ($rejectedWrongFam ? 'YES' : 'NO')
    );

    // T12 [Persistence & Duplicate Idempotency]: Valid import succeeds, persists, and repeat import skips duplicate
    $beforeMapCnt = (int) $db->query("SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id = {$mappedCtrlId}")->fetchColumn();
    $res1 = CmCatalogService::importMeasuresToControl($db, $mappedCtrlId, [$unmappedApprovedMsrId], $adminUid, ['family_id' => $targetFamId]);
    $afterMapCnt = (int) $db->query("SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id = {$mappedCtrlId}")->fetchColumn();
    $res2 = CmCatalogService::importMeasuresToControl($db, $mappedCtrlId, [$unmappedApprovedMsrId], $adminUid, ['family_id' => $targetFamId]);
    $afterDupCnt = (int) $db->query("SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id = {$mappedCtrlId}")->fetchColumn();

    $assert(
        'T12 [Persistence & Idempotency] Valid measure import persists once and skips duplicate',
        count($res1['added']) === 1
            && $afterMapCnt === ($beforeMapCnt + 1)
            && count($res2['added']) === 0
            && count($res2['already_present']) === 1
            && $afterDupCnt === $afterMapCnt,
        "before={$beforeMapCnt}, after1={$afterMapCnt}, after2={$afterDupCnt}"
    );

    // T13 [Existing mapping exclusion]: Newly mapped measure is excluded by not_in_control filter
    $notInCand = CmCatalogService::listMeasureImportCandidates($db, $adminUid, $mappedCtrlId, [
        'membership_filter' => 'not_in_control',
        'limit' => 100,
    ]);
    $notInIds = array_map(static fn(array $r): int => (int) $r['id'], $notInCand['rows']);
    $assert(
        'T13 [Exclusion] Mapped measure excluded from not_in_control candidates',
        !in_array($unmappedApprovedMsrId, $notInIds, true),
        "measure_id={$unmappedApprovedMsrId}, not_in_control_total={$notInCand['total']}"
    );

    // T14 [RBAC / Scope]: Unauthorized user ID rejected on both selectors
    $unauthA = false;
    try {
        CmControlFamilyService::listEnterpriseImportCandidates($db, 999999, $targetFamId);
    } catch (CmAuthorizationException $e) {
        $unauthA = true;
    }
    $unauthB = false;
    try {
        CmCatalogService::listMeasureImportCandidates($db, 999999, $mappedCtrlId);
    } catch (CmAuthorizationException $e) {
        $unauthB = true;
    }
    $assert(
        'T14 [RBAC] Unauthorized user rejected on both import candidate endpoints',
        $unauthA && $unauthB,
        'unauth_family=' . ($unauthA ? 'YES' : 'NO') . ', unauth_measure=' . ($unauthB ? 'YES' : 'NO')
    );
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
