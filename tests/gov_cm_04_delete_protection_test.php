<?php
declare(strict_types=1);

// Safety guard: MUST run ONLY on isolated mbrisk_test123
$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "TEST SAFETY FAILURE: gov_cm_04_delete_protection_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/governance.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmImplementationService.php';

use Cm\CmImplementationService;

$passed = 0;
$failed = 0;

function g4_assert(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

$db = db_open();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
g4_assert('SAFETY: Connected exclusively to mbrisk_test123', $dbName === 'mbrisk_test123', $dbName);

$liveRiskId = (int) $db->query('SELECT id FROM risks ORDER BY id DESC LIMIT 1')->fetchColumn();
$libCtrlId = (int) $db->query('SELECT id FROM ce_control_library ORDER BY id ASC LIMIT 1')->fetchColumn();
$teamId = (int) $db->query('SELECT value FROM team ORDER BY value ASC LIMIT 1')->fetchColumn();
g4_assert('FIXTURE: Found live risk, library control, and team', $liveRiskId > 0 && $libCtrlId > 0 && $teamId > 0);

// Synthetic control IDs (cleaned up in finally)
$ctrlUnused = 998401;
$ctrlCmRef = 998402;
$ctrlLiveRce = 998403;
$ctrlHistRce = 998404;
$ctrlMultiRef = 998405;
$allCtrls = [$ctrlUnused, $ctrlCmRef, $ctrlLiveRce, $ctrlHistRce, $ctrlMultiRef];
$implIds = [];

$cleanup = static function (PDO $db) use ($allCtrls, &$implIds, $liveRiskId): void {
    foreach ($implIds as $iid) {
        $db->exec("DELETE FROM cm_control_implementations WHERE id = {$iid}");
    }
    $in = implode(',', $allCtrls);
    $db->exec("DELETE FROM risk_control_effectiveness WHERE control_id IN ({$in})");
    $db->exec("DELETE FROM framework_control_type_mappings WHERE control_id IN ({$in})");
    $db->exec("DELETE FROM framework_controls WHERE id IN ({$in})");
};

try {
    $cleanup($db);

    foreach ($allCtrls as $cid) {
        $db->exec("INSERT INTO framework_controls (id, short_name, description, control_status, deleted) VALUES ({$cid}, 'GOVCM04 Test {$cid}', 'Synthetic test', 1, 0)");
    }

    // Seed CM implementation referencing $ctrlCmRef and $ctrlMultiRef
    $impl1 = CmImplementationService::createImplementation($db, [
        'library_control_id' => $libCtrlId,
        'scope_type' => 'TEAM',
        'scope_id' => $teamId + 90001,
        'primary_team_id' => $teamId,
        'framework_control_id' => $ctrlCmRef,
    ], 1);
    $implIds[] = $impl1;

    $impl2 = CmImplementationService::createImplementation($db, [
        'library_control_id' => $libCtrlId,
        'scope_type' => 'TEAM',
        'scope_id' => $teamId + 90002,
        'primary_team_id' => $teamId,
        'framework_control_id' => $ctrlMultiRef,
    ], 1);
    $implIds[] = $impl2;

    // Seed live RCE referencing $ctrlLiveRce (draft) and $ctrlMultiRef
    $db->prepare(
        'INSERT INTO risk_control_effectiveness (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, lifecycle_status, ce_source)
         VALUES (:rid, :c1, 0.5, 0.5, "current", "draft", "manual"), (:rid, :c2, 0.5, 0.5, "current", "draft", "manual")'
    )->execute([':rid' => $liveRiskId, ':c1' => $ctrlLiveRce, ':c2' => $ctrlMultiRef]);

    // Seed historical (orphan risk_id = 9999999) RCE referencing $ctrlHistRce
    $db->prepare(
        'INSERT INTO risk_control_effectiveness (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, lifecycle_status, ce_source)
         VALUES (9999999, :ch, 0.5, 0.5, "current", "draft", "manual")'
    )->execute([':ch' => $ctrlHistRce]);

    // T1: Unused control -> deleted cleanly
    $resUnused = delete_framework_control($ctrlUnused);
    $cntUnused = (int) $db->query("SELECT COUNT(*) FROM framework_controls WHERE id = {$ctrlUnused}")->fetchColumn();
    g4_assert('D1: Control with ZERO references can be deleted', $resUnused === true && $cntUnused === 0);

    // T2: Control referenced by cm_control_implementations -> BLOCKED & row untouched
    $resCm = delete_framework_control($ctrlCmRef);
    $rowCm = $db->query("SELECT id, deleted FROM framework_controls WHERE id = {$ctrlCmRef}")->fetch(PDO::FETCH_ASSOC);
    g4_assert('D2: Control referenced by cm_control_implementations BLOCKED from delete', $resCm === false && is_array($rowCm) && (int) $rowCm['deleted'] === 0);

    // T3: Control referenced by live risk_control_effectiveness (even draft) -> BLOCKED & row untouched
    $resLiveRce = delete_framework_control($ctrlLiveRce);
    $rowLiveRce = $db->query("SELECT id, deleted FROM framework_controls WHERE id = {$ctrlLiveRce}")->fetch(PDO::FETCH_ASSOC);
    g4_assert('D3: Control referenced by live risk_control_effectiveness (draft) BLOCKED', $resLiveRce === false && is_array($rowLiveRce) && (int) $rowLiveRce['deleted'] === 0);

    // T4: Control with multiple references (CM + live RCE) -> BLOCKED
    $resMulti = delete_framework_control($ctrlMultiRef);
    $rowMulti = $db->query("SELECT id, deleted FROM framework_controls WHERE id = {$ctrlMultiRef}")->fetch(PDO::FETCH_ASSOC);
    g4_assert('D4: Control with multiple references BLOCKED', $resMulti === false && is_array($rowMulti) && (int) $rowMulti['deleted'] === 0);

    // T5: Control with ONLY historical/orphan RCE -> Soft-deleted (deleted=1), NOT Hard-Deleted (preserves history)
    $resHist = delete_framework_control($ctrlHistRce);
    $rowHist = $db->query("SELECT id, deleted FROM framework_controls WHERE id = {$ctrlHistRce}")->fetch(PDO::FETCH_ASSOC);
    g4_assert('D5: Control with historical RCE soft-deleted (deleted=1), history preserved', $resHist === true && is_array($rowHist) && (int) $rowHist['deleted'] === 1);

    // T6: Bulk delete via organization_controls_bulk_delete reports referenced controls as in_use & blocks them
    $bulkRes = organization_controls_bulk_delete([$ctrlCmRef, $ctrlLiveRce]);
    g4_assert('D6: organization_controls_bulk_delete blocks CM & live RCE controls',
        $bulkRes['deleted'] === 0
        && in_array($ctrlCmRef, $bulkRes['in_use'], true)
        && in_array($ctrlLiveRce, $bulkRes['in_use'], true),
        json_encode($bulkRes)
    );

    // T7: Failed delete leaves zero partial state (type mappings intact)
    $db->exec("INSERT INTO framework_control_type_mappings (control_id, control_type_id) VALUES ({$ctrlCmRef}, 1)");
    $resAgain = delete_framework_control($ctrlCmRef);
    $typeMapCnt = (int) $db->query("SELECT COUNT(*) FROM framework_control_type_mappings WHERE control_id = {$ctrlCmRef}")->fetchColumn();
    g4_assert('D7: Failed delete leaves zero partial state (junction rows preserved)', $resAgain === false && $typeMapCnt === 1);

} finally {
    $cleanup($db);
    db_close($db);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
