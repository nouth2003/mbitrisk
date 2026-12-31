<?php
declare(strict_types=1);

/**
 * MBIT Local Post-Go-Live Release Verification Suite (mbrisk_test123 ONLY)
 * Verifies DEC-R3-02, DEC-R3-03, DEC-R3-04 (REJECT), DEC-R3-05 (REJECT),
 * DEC-R3-06, DEC-R3-07, DEC-R3-08, DEC-R3-09, and CE/OCE protected hashes.
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

$targetDb = (string) (getenv('DB_DATABASE') ?: getenv('SIMPLERISK_DB_DATABASE') ?: '');
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: Fail-closed guard! Must run against mbrisk_test123 (got '{$targetDb}').\n");
    exit(1);
}

$host = getenv('SIMPLERISK_DB_HOSTNAME') ?: 'mbrisk-db';
$port = getenv('SIMPLERISK_DB_PORT') ?: '3306';
$user = getenv('SIMPLERISK_DB_USERNAME') ?: 'root';
$pass = getenv('SIMPLERISK_DB_PASSWORD') ?: (getenv('MARIADB_ROOT_PASSWORD') ?: '');

$db = new PDO("mysql:host={$host};port={$port};dbname={$targetDb};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

if ((string) $db->query('SELECT DATABASE()')->fetchColumn() !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: Connected DB mismatch.\n");
    exit(1);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmScopeService.php';
require_once __DIR__ . '/../includes/cm/CmCodeGeneratorService.php';
require_once __DIR__ . '/../includes/cm/CmControlOwnershipService.php';
require_once __DIR__ . '/../includes/cm/CmCatalogService.php';
require_once __DIR__ . '/../includes/cm/CmControlFamilyService.php';
require_once __DIR__ . '/../includes/cm/CmLegacyMeasureMapService.php';
require_once __DIR__ . '/../includes/cm/CmLegacyControlReadOnlyGuard.php';
require_once __DIR__ . '/../includes/cm/CmOceEngine.php';
require_once __DIR__ . '/../includes/ce_pipeline.php';

use Cm\CmCatalogService;
use Cm\CmControlFamilyService;
use Cm\CmLegacyControlReadOnlyGuard;
use Cm\CmLegacyMeasureMapService;
use Cm\CmValidationException;

$pass = 0;
$fail = 0;
function ok(string $id, bool $cond, string $msg): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$id} — {$msg}\n";
    } else {
        $fail++;
        echo "[FAIL] {$id} — {$msg}\n";
    }
}

echo "=== MBIT LOCAL POST-GO-LIVE RELEASE TEST SUITE (DB: mbrisk_test123) ===\n";

$uid = (int) $db->query("SELECT u.value FROM user u JOIN role_scopes rs ON rs.user_id=u.value WHERE rs.scope_type='ALL' LIMIT 1")->fetchColumn();
if ($uid <= 0) {
    $uid = 9;
}

// 1. CE/OCE Protected Hashes
ok('CE-HASH-01', hash_file('sha256', __DIR__ . '/../includes/ce_pipeline.php') === '4900063b50562cb4580a5e1fa3865d21239b737cfd68c165a961bf28de93028b', 'ce_pipeline.php SHA-256 preserved');
ok('CE-HASH-02', hash_file('sha256', __DIR__ . '/../includes/cm/CmOceEngine.php') === 'b40d66c5f0e70106eebbf436797ed376e39388f45cea677958830243cc6cf94c', 'CmOceEngine.php SHA-256 preserved');
ok('CE-HASH-03', hash_file('sha256', __DIR__ . '/../includes/ce_aggregation_safeguards.php') === '9df6ab7a9ab7015ef5c10009554a197de85ea0f90eba9a2d3a253e6d6cacc02f', 'ce_aggregation_safeguards.php SHA-256 preserved');

// 2. DEC-R3-04 REJECT & DEC-R3-05 REJECT preserved
ok('DEC-R3-04-REJECT', CmLegacyControlReadOnlyGuard::isReadOnlyEnabled($db) === false, 'gov_legacy_readonly_enabled remains 0 (REJECT preserved)');
ok('DEC-R3-05-REJECT', method_exists(CmCatalogService::class, 'bulkImportSecurityControls'), 'bulkImportSecurityControls remains intact (REJECT preserved)');

// 3. DEC-R3-06: Separate Enterprise, Legacy, Crosswalk & Distinct Union Measure counts
$fams = CmControlFamilyService::listFamilies($db, $uid, ['limit' => 20]);
$firstRow = $fams['rows'][0] ?? [];
ok('DEC-R3-06', array_key_exists('enterprise_measure_cnt', $firstRow) && array_key_exists('legacy_measure_cnt', $firstRow) && array_key_exists('crosswalk_measure_cnt', $firstRow) && array_key_exists('distinct_measure_cnt', $firstRow), 'Family summary exposes enterprise, legacy, crosswalk & distinct union measure counts');

// 4. DEC-R3-07: Mandatory family_id in Legacy Measure mapping
$rejectedNoFam = false;
try {
    CmLegacyMeasureMapService::importMeasuresToLegacyControl($db, 10475, [2], $uid, []);
} catch (CmValidationException $e) {
    $rejectedNoFam = str_contains($e->getMessage(), 'Mandatory family_id');
}
ok('DEC-R3-07', $rejectedNoFam, 'Missing family_id rejected server-side on Legacy Measure import');

// 5. DEC-R3-02: ARCHIVED Legacy Control blocked
$archivedId = (int) $db->query("SELECT fc.id FROM framework_controls fc JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id=fc.id WHERE fc.deleted=0 AND lcr.lifecycle_status='ARCHIVED' LIMIT 1")->fetchColumn();
$famId = CmControlFamilyService::createFamily($db, ['family_name' => 'Local-R4-Test-' . time(), 'lifecycle_status' => 'active'], $uid);
$blockedArch = false;
if ($archivedId > 0) {
    try {
        CmControlFamilyService::importFrameworkControlsToFamily($db, $famId, [$archivedId], $uid);
    } catch (CmValidationException $e) {
        $blockedArch = true;
    }
}
ok('DEC-R3-02', $blockedArch, "ARCHIVED Legacy Control #{$archivedId} blocked from Family import");

// 6. DEC-R3-03: Enterprise deprecation expires active Family membership & Measure mapping
$ctrlId = CmCatalogService::createControl($db, [
    'control_id' => 'SC-R4-' . substr((string) time(), -5),
    'title' => 'Local R4 Deprecation Test',
    'domain' => 'Access Control',
    'framework' => 'ISO/IEC 27001:2022',
    'primary_team_id' => 5,
], $uid);
CmControlFamilyService::importControlsToFamily($db, $famId, [$ctrlId], $uid);
$rv = (int) $db->query("SELECT row_version FROM ce_control_library WHERE id = {$ctrlId}")->fetchColumn();
CmCatalogService::deprecateControl($db, $ctrlId, $uid, $rv);
$activeMapAfter = (int) $db->query("SELECT COUNT(*) FROM cm_control_family_map WHERE enterprise_control_id = {$ctrlId} AND membership_status = 'ACTIVE'")->fetchColumn();
$removedMapAfter = (int) $db->query("SELECT COUNT(*) FROM cm_control_family_map WHERE enterprise_control_id = {$ctrlId} AND membership_status = 'REMOVED'")->fetchColumn();
ok('DEC-R3-03', $activeMapAfter === 0 && $removedMapAfter >= 1, 'Enterprise deprecation expires active Family membership while retaining historical row');

// Cleanup transient records
$db->exec("DELETE FROM cm_control_family_map WHERE enterprise_control_id = {$ctrlId}");
$db->exec("DELETE FROM cm_control_team_owners WHERE library_control_id = {$ctrlId}");
$db->exec("DELETE FROM ce_control_library WHERE id = {$ctrlId}");
CmControlFamilyService::deleteFamily($db, $famId, $uid, 'Cleanup local test');

// 7. DEC-R3-08 & DEC-R3-09 static/code checks
$lmSrc = file_get_contents(__DIR__ . '/../governance/includes/cm_legacy_manage_panel.php') ?: '';
$lmSvc = file_get_contents(__DIR__ . '/../includes/cm/CmLegacyMeasureMapService.php') ?: '';
ok('DEC-R3-08', str_contains($lmSvc, 'IMPORT_LEGACY_MEASURE') && str_contains($lmSvc, 'REMOVE_LEGACY_MEASURE'), 'Legacy-specific audit event names verified');
ok('DEC-R3-09', str_contains($lmSrc, 'Confirm Legacy Measure Import') && str_contains($lmSrc, 'Remove Legacy Control Measure Association'), 'Source-specific Legacy UI confirmations verified');

echo "\n=== SUMMARY: {$pass} PASSED, {$fail} FAILED ===\n";
exit($fail > 0 ? 1 : 0);
