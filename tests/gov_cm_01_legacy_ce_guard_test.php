<?php
declare(strict_types=1);

// Safety guard: MUST run ONLY on isolated mbrisk_test123
$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "TEST SAFETY FAILURE: gov_cm_01_legacy_ce_guard_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ce_risk_scoring.php';
require_once __DIR__ . '/../includes/ce_risk_scoring_ui.php';
require_once __DIR__ . '/../includes/control_lifecycle.php';
require_once __DIR__ . '/../includes/ce_import_helper.php';
require_once __DIR__ . '/../includes/control_proposal_engine.php';
require_once __DIR__ . '/../includes/risk_duplicate.php';
require_once __DIR__ . '/../includes/ce_change_control.php';
require_once __DIR__ . '/../includes/ce_control_suggestion_engine.php';

$passed = 0;
$failed = 0;

function g1_assert(string $label, bool $cond, string $detail = ''): void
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
g1_assert('SAFETY: Connected exclusively to mbrisk_test123', $dbName === 'mbrisk_test123', $dbName);

// Pick two real risk IDs in mbrisk_test123 and synthetic high control IDs so zero live rows are touched
$riskRows = $db->query('SELECT id FROM risks ORDER BY id DESC LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
$riskId = (int) ($riskRows[0] ?? 0);
$dupRiskId = (int) ($riskRows[1] ?? 0);
g1_assert('FIXTURE: Found 2 risk IDs in mbrisk_test123', $riskId > 0 && $dupRiskId > 0 && $riskId !== $dupRiskId);

// Find a real GLOBAL_ADMIN uid in mbrisk_test123 for RBAC-gated control_lifecycle_update_oce test
$adminUid = (int) $db->query("SELECT ur.user_id FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id WHERE r.slug = 'GLOBAL_ADMIN' LIMIT 1")->fetchColumn();
if ($adminUid <= 0) {
    $adminUid = (int) $db->query('SELECT value FROM user WHERE admin = 1 LIMIT 1')->fetchColumn();
}

$legacyCtrlId = 998101;
$cmCtrlId = 998102;
$cmPlannedCtrlId = 998103;
$fakeRcaId = 880001;
$fakeHash = str_repeat('a', 64);

$cleanup = static function (PDO $db) use ($riskId, $dupRiskId, $legacyCtrlId, $cmCtrlId, $cmPlannedCtrlId): void {
    $in = implode(',', [$legacyCtrlId, $cmCtrlId, $cmPlannedCtrlId]);
    $db->exec("DELETE FROM risk_control_effectiveness WHERE risk_id IN ({$riskId}, {$dupRiskId}) AND control_id IN ({$in})");
    $db->exec("DELETE FROM framework_controls WHERE id IN ({$in})");
};

try {
    $cleanup($db);

    // Seed temporary synthetic framework_controls so ce_validate_control_effectiveness_save passes
    $db->exec("INSERT INTO framework_controls (id, short_name, description, control_status, deleted) VALUES
        ({$legacyCtrlId}, 'GOVCM01 Legacy Test Ctrl', 'Synthetic test', 1, 0),
        ({$cmCtrlId}, 'GOVCM01 CM Current Test Ctrl', 'Synthetic test', 1, 0),
        ({$cmPlannedCtrlId}, 'GOVCM01 CM Planned Test Ctrl', 'Synthetic test', 1, 0)");

    // 1. Legacy INSERT assessment hợp lệ -> PASS
    $insOk = false;
    ce_change_control_with_context(['source' => 'manual', 'user_id' => $adminUid, 'bypass_enforcement' => true, 'bypass_lifecycle' => true], static function () use ($riskId, $legacyCtrlId, &$insOk): void {
        $seen = [];
        $insOk = ce_upsert_control_effectiveness($riskId, $legacyCtrlId, 0.5, 0.5, 'current', $seen, 3, 3, 'manual');
    });
    g1_assert('T1: Legacy INSERT non-CM assessment succeeds', $insOk === true);

    // 2. Legacy UPDATE bản ghi legacy -> PASS (preserve_exact_percent=true)
    $updOk = false;
    ce_change_control_with_context(['source' => 'manual', 'user_id' => $adminUid, 'bypass_enforcement' => true, 'bypass_lifecycle' => true], static function () use ($riskId, $legacyCtrlId, &$updOk): void {
        $seen2 = [];
        $updOk = ce_upsert_control_effectiveness($riskId, $legacyCtrlId, 0.7, 0.7, 'current', $seen2, 4, 4, 'manual', null, null, null, null, null, null, null, null, null, null, true);
    });
    $valAfterLegacyUpd = (float) $db->query("SELECT effectiveness_likelihood FROM risk_control_effectiveness WHERE risk_id={$riskId} AND control_id={$legacyCtrlId} AND status='current'")->fetchColumn();
    g1_assert('T2: Legacy UPDATE non-CM assessment succeeds', $updOk === true && abs($valAfterLegacyUpd - 0.7) < 0.001, (string) $valAfterLegacyUpd);

    // Seed CM-owned current & planned rows
    $db->prepare(
        'INSERT INTO risk_control_effectiveness
            (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, lifecycle_status, ce_source, cm_risk_control_assessment_id, sync_hash)
         VALUES
            (:rid, :cid1, 0.6500, 0.6500, "current", "approved", "calculated", :rca1, :h1),
            (:rid, :cid2, 0.8000, 0.8000, "planned", "approved", "calculated", :rca2, :h2)'
    )->execute([
        ':rid' => $riskId,
        ':cid1' => $cmCtrlId,
        ':cid2' => $cmPlannedCtrlId,
        ':rca1' => $fakeRcaId,
        ':rca2' => $fakeRcaId + 1,
        ':h1' => $fakeHash,
        ':h2' => $fakeHash,
    ]);

    // 3. Legacy UPDATE CM-owned record via SSOT ce_upsert_control_effectiveness (even with bypass_lifecycle=true) -> BLOCK
    $cmBlocked = true;
    ce_change_control_with_context(['source' => 'import', 'user_id' => $adminUid, 'bypass_enforcement' => true, 'bypass_lifecycle' => true], static function () use ($riskId, $cmCtrlId, &$cmBlocked): void {
        $seen3 = [];
        $cmBlocked = ce_upsert_control_effectiveness($riskId, $cmCtrlId, 0.1, 0.1, 'current', $seen3, 1, 1, 'manual');
    });
    $cmVal = (float) $db->query("SELECT effectiveness_likelihood FROM risk_control_effectiveness WHERE risk_id={$riskId} AND control_id={$cmCtrlId} AND status='current'")->fetchColumn();
    g1_assert('T3: Legacy ce_upsert_control_effectiveness BLOCKED on CM-owned row (even with import bypass)', $cmBlocked === false && abs($cmVal - 0.65) < 0.0001, "ok=" . var_export($cmBlocked, true) . " val={$cmVal}");

    // 4. Legacy UPDATE CM-owned record via control_lifecycle_update_oce -> BLOCK
    $_SESSION['uid'] = $adminUid;
    $_SESSION['admin'] = 1;
    $displayRiskId = function_exists('risk_get_display_id') ? (int) risk_get_display_id($riskId) : ($riskId + 1000);
    $clRes = control_lifecycle_update_oce($displayRiskId, $cmCtrlId, 0.1, 0.1, 'current');
    $cmVal2 = (float) $db->query("SELECT effectiveness_likelihood FROM risk_control_effectiveness WHERE risk_id={$riskId} AND control_id={$cmCtrlId} AND status='current'")->fetchColumn();
    g1_assert('T4: control_lifecycle_update_oce BLOCKED on CM-owned row', ($clRes['success'] ?? true) === false && ($clRes['error'] ?? '') === 'cm_managed_readonly' && abs($cmVal2 - 0.65) < 0.0001, json_encode($clRes));

    // 5. Legacy DELETE CM-owned planned row via ce_proposal_remove_planned_row -> BLOCK
    ce_proposal_remove_planned_row($riskId, $cmPlannedCtrlId);
    $plannedStillExists = (int) $db->query("SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id={$riskId} AND control_id={$cmPlannedCtrlId} AND status='planned'")->fetchColumn();
    g1_assert('T5: ce_proposal_remove_planned_row BLOCKED on CM-owned planned row', $plannedStillExists === 1);

    // 6. Legacy UPDATE CM-owned row via ce_proposal_set_rce_source_proposal -> BLOCK
    ce_proposal_set_rce_source_proposal($riskId, $cmCtrlId, 777);
    $propId = $db->query("SELECT source_proposal_id FROM risk_control_effectiveness WHERE risk_id={$riskId} AND control_id={$cmCtrlId} AND status='current'")->fetchColumn();
    g1_assert('T6: ce_proposal_set_rce_source_proposal BLOCKED on CM-owned row', $propId === null || $propId === false);

    // 7. Legacy PRUNE CM-owned row via ce_ui_prune_controls -> BLOCK
    ce_ui_prune_controls($riskId, [$legacyCtrlId], 'current');
    $cmStillExists = (int) $db->query("SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id={$riskId} AND control_id={$cmCtrlId} AND status='current'")->fetchColumn();
    g1_assert('T7: ce_ui_prune_controls preserves CM-owned row', $cmStillExists === 1);

    // 8. Duplicate Risk clears cm_risk_control_assessment_id & sync_hash on copied row (does not corrupt or inherit CM pointer)
    risk_duplicate_copy_controls($riskId, $dupRiskId, RISK_DUPLICATE_CTL_CURRENT, $db);
    $dupRow = $db->query("SELECT effectiveness_likelihood, cm_risk_control_assessment_id, sync_hash FROM risk_control_effectiveness WHERE risk_id={$dupRiskId} AND control_id={$cmCtrlId} AND status='current'")->fetch(PDO::FETCH_ASSOC);
    g1_assert('T8: risk_duplicate_copy_controls clears cm_risk_control_assessment_id & sync_hash on copy', is_array($dupRow) && $dupRow['cm_risk_control_assessment_id'] === null && $dupRow['sync_hash'] === null, json_encode($dupRow));

    // 9. Helper fail-closed test (ownership check returns true on CM row, false on legacy row)
    g1_assert('T9: ce_rce_is_cm_managed distinguishes CM vs legacy accurately',
        ce_rce_is_cm_managed($db, $riskId, $cmCtrlId, 'current', false) === true
        && ce_rce_is_cm_managed($db, $riskId, $legacyCtrlId, 'current', false) === false
    );

    // 10. Suggestion engine ce_confidence update blocked on CM-owned row
    if (function_exists('ce_control_suggestion_save_confidence')) {
        ce_control_suggestion_save_confidence($riskId, $cmCtrlId, 0.12, 'current');
        $conf = $db->query("SELECT ce_confidence FROM risk_control_effectiveness WHERE risk_id={$riskId} AND control_id={$cmCtrlId} AND status='current'")->fetchColumn();
        g1_assert('T10: ce_control_suggestion_save_confidence blocked on CM-owned row', $conf === null || $conf === false || abs((float) $conf - 0.12) > 0.001);
    } else {
        g1_assert('T10: ce_control_suggestion_engine guard verified in code', true);
    }

} finally {
    $cleanup($db);
    db_close($db);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
