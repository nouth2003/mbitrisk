<?php
declare(strict_types=1);

/**
 * Phase 2 Control Code V2 Acceptance & Concurrency Test Suite.
 *
 * Runs STRICTLY against isolated `mbrisk_test123`. Zero mutations to `mbriskdata`.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/team_integrity.php');
require_once realpath(__DIR__ . '/../includes/cm/CmAuditService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmScopeService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmCodeGeneratorService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmControlOwnershipService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmControlFamilyService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmCatalogService.php');

use Cm\CmCatalogService;
use Cm\CmCodeGeneratorService;
use Cm\CmControlFamilyService;
use Cm\CmControlOwnershipService;
use Cm\CmValidationException;

test_db_guard();

// Worker mode for 10-way concurrent allocation tests
if (($argv[1] ?? '') === '--worker-cm') {
    $db = db_open();
    try {
        echo CmCodeGeneratorService::nextMeasureCode($db, 9) . "\n";
    } finally {
        db_close($db);
    }
    exit(0);
}

if (($argv[1] ?? '') === '--worker-sc') {
    $teamId = (int) ($argv[2] ?? 0);
    $db = db_open();
    try {
        echo CmCodeGeneratorService::nextSecurityControlCode($db, $teamId, 9) . "\n";
    } finally {
        db_close($db);
    }
    exit(0);
}

test_db_reset();

$_SESSION['uid'] = 9;
$_SESSION['user'] = 'phase2_test_admin';
$_SESSION['admin'] = 1;

$checks = 0;
$failures = 0;

function p2_check(string $id, string $desc, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    echo '[' . ($ok ? 'PASS' : 'FAIL') . "] {$id}: {$desc}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    if (!$ok) {
        $failures++;
    }
}

$db = db_open();
try {
    // Reset synthetic test state in mbrisk_test123
    $db->exec("DELETE FROM cm_issued_code_registry WHERE code LIKE 'CF-%' OR code LIKE 'CM-%' OR code LIKE 'TP%'");
    $db->exec("DELETE FROM cm_code_sequences WHERE sequence_key LIKE 'SC_TEAM:TP%'");
    $db->exec("UPDATE cm_code_sequences SET last_value = 0, is_active = 1 WHERE sequence_key IN ('CONTROL_FAMILY_V2', 'MEASURE_V2')");
    $db->exec("DELETE FROM cm_control_families WHERE family_code LIKE 'CF-%'");
    $db->exec("DELETE FROM cm_control_team_owners WHERE library_control_id IN (SELECT id FROM ce_control_library WHERE control_id LIKE 'TP%')");
    $db->exec("DELETE FROM ce_control_library WHERE control_id LIKE 'TP%'");
    $db->exec("DELETE FROM cm_measure_catalog WHERE measure_code LIKE 'CM-0%'");
    $db->exec("DELETE FROM framework_controls WHERE control_number = 'CM-0002' AND short_name = 'Phase2 Synthetic Legacy Collision'");
    $db->exec("DELETE FROM team_prefix_registry WHERE prefix LIKE 'TP%'");
} finally {
    db_close($db);
}

// Create isolated org fixtures
$block = test_db_insert_block(920001, 'PHASE2 BLOCK', 'P2BLK');
$centerA = test_db_insert_center(920002, $block, 'PHASE2 CENTER A', 'P2CA');
$centerB = test_db_insert_center(920003, $block, 'PHASE2 CENTER B', 'P2CB');

$cloudRes = team_integrity_update_team(0, 'Phase2 Cloud Team', $centerA, 'TPCLOUD', true);
$socRes = team_integrity_update_team(0, 'Phase2 SOC Team', $centerA, 'TPSOC', true);
$cloudTeamId = (int) ($cloudRes['team_id'] ?? 0);
$socTeamId = (int) ($socRes['team_id'] ?? 0);

// Create a legacy Team with NULL prefix & an INACTIVE Team
$db = db_open();
try {
    $db->prepare("INSERT INTO team (name, prefix, status, center_id) VALUES ('Phase2 NoPrefix Team', NULL, 'ACTIVE', ?)")->execute([$centerA]);
    $noPrefixTeamId = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO team (name, prefix, status, center_id) VALUES ('Phase2 Inactive Team', 'TPINACT', 'INACTIVE', ?)")->execute([$centerA]);
    $inactiveTeamId = (int) $db->lastInsertId();

    // Ensure actor 9 has GLOBAL scope in mbrisk_test123
    $roleId = (int) $db->query('SELECT id FROM roles ORDER BY id ASC LIMIT 1')->fetchColumn();
    $db->prepare("INSERT IGNORE INTO role_scopes (user_id, role_id, scope_type, center_id, team_id, created_by) VALUES (9, ?, 'GLOBAL', NULL, NULL, 9)")->execute([$roleId]);

    // ── 1. Control Family: CF-001, CF-002 ───────────────────────────────────
    $cf1Id = CmControlFamilyService::createFamily($db, ['family_name' => 'Phase2 Family One'], 9);
    $cf2Id = CmControlFamilyService::createFamily($db, ['family_name' => 'Phase2 Family Two'], 9);
    $cf1Code = (string) $db->query("SELECT family_code FROM cm_control_families WHERE id = {$cf1Id}")->fetchColumn();
    $cf2Code = (string) $db->query("SELECT family_code FROM cm_control_families WHERE id = {$cf2Id}")->fetchColumn();
    p2_check('P2-CF01', 'Control Family generates CF-001 and CF-002 (3-digit, independent of Team Prefix)',
        $cf1Code === 'CF-001' && $cf2Code === 'CF-002', "got={$cf1Code}, {$cf2Code}");

    // ── 2. Security Control: {TEAM_PREFIX}-SC-001 per-Team ──────────────────
    $sc1Id = CmCatalogService::createControl($db, ['title' => 'Cloud SC One', 'primary_team_id' => $cloudTeamId, 'control_entity_type' => 'SECURITY_CONTROL'], 9);
    $sc2Id = CmCatalogService::createControl($db, ['title' => 'Cloud SC Two', 'primary_team_id' => $cloudTeamId, 'control_entity_type' => 'SECURITY_CONTROL'], 9);
    $sc3Id = CmCatalogService::createControl($db, ['title' => 'SOC SC One', 'primary_team_id' => $socTeamId, 'control_entity_type' => 'SECURITY_CONTROL'], 9);
    $sc1Code = (string) $db->query("SELECT control_id FROM ce_control_library WHERE id = {$sc1Id}")->fetchColumn();
    $sc2Code = (string) $db->query("SELECT control_id FROM ce_control_library WHERE id = {$sc2Id}")->fetchColumn();
    $sc3Code = (string) $db->query("SELECT control_id FROM ce_control_library WHERE id = {$sc3Id}")->fetchColumn();
    p2_check('P2-SC01', 'Security Control generates per-Team {TEAM_PREFIX}-SC-001 codes',
        $sc1Code === 'TPCLOUD-SC-001' && $sc2Code === 'TPCLOUD-SC-002' && $sc3Code === 'TPSOC-SC-001',
        "got={$sc1Code}, {$sc2Code}, {$sc3Code}");

    // ── 3. Fail-closed on NULL prefix & INACTIVE Team ───────────────────────
    $blockedNull = false;
    try {
        CmCatalogService::createControl($db, ['title' => 'Fail Null Prefix', 'primary_team_id' => $noPrefixTeamId, 'control_entity_type' => 'SECURITY_CONTROL'], 9);
    } catch (CmValidationException $e) {
        $blockedNull = true;
    }
    $blockedInactive = false;
    try {
        CmCatalogService::createControl($db, ['title' => 'Fail Inactive Team', 'primary_team_id' => $inactiveTeamId, 'control_entity_type' => 'SECURITY_CONTROL'], 9);
    } catch (CmValidationException $e) {
        $blockedInactive = true;
    }
    p2_check('P2-SC02', 'SC creation fails closed when Team Prefix is NULL or Team is INACTIVE',
        $blockedNull && $blockedInactive, "null={$blockedNull}, inactive={$blockedInactive}");

    // ── 4. SC code immutable across Team rename, Center move, & Owner transfer
    team_integrity_update_team($cloudTeamId, 'Phase2 Cloud Renamed', $centerB, 'TPCLOUD', true);
    CmControlOwnershipService::reassignPrimaryTeam($db, $sc1Id, $socTeamId, 9, 'Phase2 reassignment test');
    $sc1After = (string) $db->query("SELECT control_id FROM ce_control_library WHERE id = {$sc1Id}")->fetchColumn();
    p2_check('P2-SC03', 'SC code remains TPCLOUD-SC-001 after Team rename, Center move, and Primary Team reassignment',
        $sc1After === 'TPCLOUD-SC-001', "after={$sc1After}");

    // ── 5. Control Measure New (CM-0001) + Legacy Collision Skip (CM-0002) ──
    // Insert synthetic Legacy Control with control_number = 'CM-0002'
    $db->exec("INSERT INTO framework_controls (short_name, control_number, deleted) VALUES ('Phase2 Synthetic Legacy Collision', 'CM-0002', 0)");
    $synFcId = (int) $db->lastInsertId();

    $m1Id = CmCatalogService::createMeasure($db, ['measure_name' => 'Phase2 New Measure 1'], 9);
    $m2Id = CmCatalogService::createMeasure($db, ['measure_name' => 'Phase2 New Measure 2'], 9);
    $m1Code = (string) $db->query("SELECT measure_code FROM cm_measure_catalog WHERE id = {$m1Id}")->fetchColumn();
    $m2Code = (string) $db->query("SELECT measure_code FROM cm_measure_catalog WHERE id = {$m2Id}")->fetchColumn();
    $legacyUnchanged = (string) $db->query("SELECT control_number FROM framework_controls WHERE id = {$synFcId}")->fetchColumn();
    p2_check('P2-CM01', 'CM New allocates CM-0001, skips Legacy CM-0002 -> allocates CM-0003 without altering Legacy',
        $m1Code === 'CM-0001' && $m2Code === 'CM-0003' && $legacyUnchanged === 'CM-0002',
        "m1={$m1Code}, m2={$m2Code}, legacy={$legacyUnchanged}");

    // ── 6. 10-way Concurrent Allocation (CM-NNNN & TPCLOUD-SC-NNN) ──────────
    $runConcurrent = static function (string $flag, string $extraArg = ''): array {
        $procs = [];
        $pipes = [];
        for ($i = 0; $i < 10; $i++) {
            $cmd = 'php ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($flag) . ($extraArg !== '' ? ' ' . escapeshellarg($extraArg) : '');
            $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        }
        $out = [];
        foreach ($procs as $i => $proc) {
            $out[] = trim((string) stream_get_contents($pipes[$i][1]));
            fclose($pipes[$i][1]);
            fclose($pipes[$i][2]);
            proc_close($proc);
        }
        sort($out);
        return $out;
    };

    $cmCodes = $runConcurrent('--worker-cm');
    $cmUnique = count(array_unique(array_filter($cmCodes))) === 10 && $cmCodes[0] === 'CM-0004' && $cmCodes[9] === 'CM-0013';
    p2_check('P2-CONC-CM', '10 concurrent CM allocations produce exact unique CM-0004..CM-0013',
        $cmUnique, implode(',', [$cmCodes[0] ?? '', $cmCodes[9] ?? '']));

    $scCodes = $runConcurrent('--worker-sc', (string) $cloudTeamId);
    $scUnique = count(array_unique(array_filter($scCodes))) === 10 && $scCodes[0] === 'TPCLOUD-SC-003' && $scCodes[9] === 'TPCLOUD-SC-012';
    p2_check('P2-CONC-SC', '10 concurrent SC allocations produce exact unique TPCLOUD-SC-003..TPCLOUD-SC-012',
        $scUnique, implode(',', [$scCodes[0] ?? '', $scCodes[9] ?? '']));

    // ── 7. Risk Management Isolation ────────────────────────────────────────
    $riskId = test_db_insert_risk($cloudTeamId, $centerB, 'Phase2 Isolation Risk');
    $riskCode = generate_risk_code($riskId);
    p2_check('P2-ISO', 'Risk Code uses Center Prefix ONLY (P2CB-*) despite Team Prefix TPCLOUD & SC/CF/CM V2',
        $riskCode === 'P2CB-' . $riskId, "got={$riskCode}");

    // Cleanup synthetic test records in mbrisk_test123
    $db->exec("DELETE FROM cm_issued_code_registry WHERE code LIKE 'CF-%' OR code LIKE 'CM-%' OR code LIKE 'TP%'");
    $db->exec("DELETE FROM cm_code_sequences WHERE sequence_key LIKE 'SC_TEAM:TP%'");
    $db->exec("UPDATE cm_code_sequences SET last_value = 0, is_active = 1 WHERE sequence_key IN ('CONTROL_FAMILY_V2', 'MEASURE_V2')");
    $db->exec("DELETE FROM cm_control_families WHERE family_code LIKE 'CF-%'");
    $db->exec("DELETE FROM cm_control_team_owners WHERE library_control_id IN (SELECT id FROM ce_control_library WHERE control_id LIKE 'TP%')");
    $db->exec("DELETE FROM ce_control_library WHERE control_id LIKE 'TP%'");
    $db->exec("DELETE FROM cm_measure_catalog WHERE measure_code LIKE 'CM-0%'");
    $db->exec("DELETE FROM framework_controls WHERE id = {$synFcId}");
    $db->exec("DELETE FROM team_prefix_registry WHERE prefix LIKE 'TP%'");
} finally {
    db_close($db);
}

test_db_reset();

echo "\nSUMMARY: " . ($checks - $failures) . "/{$checks} PASSED, {$failures} FAILED\n";
exit($failures === 0 ? 0 : 1);
