<?php
/**
 * Phase 1 Acceptance Test Suite — Team Prefix (12 Required Criteria).
 *
 * Runs STRICTLY against isolated `mbrisk_test123`. Zero mutations to `mbriskdata`.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/team_integrity.php');
require_once realpath(__DIR__ . '/../includes/team_audit.php');

test_db_guard();
test_db_reset();

// Ensure synthetic test registry entries are clean in mbrisk_test123
$dbInit = db_open();
try {
    if (team_integrity_prefix_registry_exists($dbInit)) {
        $dbInit->exec("DELETE FROM team_prefix_registry WHERE prefix LIKE 'TP%'");
    }
} finally {
    db_close($dbInit);
}

$_SESSION['uid'] = 9;
$_SESSION['user'] = 'phase1_test_admin';
$_SESSION['admin'] = 1;

$checks = 0;
$failures = 0;

function p1_check(string $id, string $desc, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    $status = $ok ? 'PASS' : 'FAIL';
    echo "[{$status}] {$id}: {$desc}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    if (!$ok) {
        $failures++;
    }
}

function p1_audit_rows(int $teamId): array
{
    $db = db_open();
    try {
        $stmt = $db->prepare('SELECT * FROM team_audit_log WHERE team_id = :id ORDER BY id ASC');
        $stmt->execute([':id' => $teamId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } finally {
        db_close($db);
    }
}

// Fixtures in isolated mbrisk_test123
$block = test_db_insert_block(910001, 'PHASE1 BLOCK', 'P1BLK');
$centerA = test_db_insert_center(910002, $block, 'PHASE1 CENTER A', 'P1CA');
$centerB = test_db_insert_center(910003, $block, 'PHASE1 CENTER B', 'P1CB');

$db = db_open();
try {
    $roleId = (int) $db->query('SELECT id FROM roles ORDER BY id ASC LIMIT 1')->fetchColumn();
} finally {
    db_close($db);
}

// ── T01: Create Team with valid Prefix ─────────────────────────────────────
$resCreate = team_integrity_update_team(0, 'Phase1 Cloud Team', $centerA, 'tpcloud', true);
$teamId = (int) ($resCreate['team_id'] ?? 0);
$ctx = team_integrity_team_context($teamId);
p1_check('T01a', 'Create Team with valid Prefix succeeds and uppercases', !empty($resCreate['success']) && $teamId > 0 && ($ctx['prefix'] ?? '') === 'TPCLOUD', 'prefix=' . ($ctx['prefix'] ?? 'NULL'));

// Verify permanent registry entry
$db = db_open();
try {
    $regTeam = (int) $db->query("SELECT team_id FROM team_prefix_registry WHERE prefix = 'TPCLOUD'")->fetchColumn();
} finally {
    db_close($db);
}
p1_check('T01b', 'Prefix recorded in team_prefix_registry', $regTeam === $teamId, "reg_team={$regTeam}");

// ── T02: Create Team with duplicate Prefix ─────────────────────────────────
$resDup = team_integrity_update_team(0, 'Phase1 Dup Team', $centerA, 'TPCLOUD', true);
p1_check('T02a', 'Create Team with duplicate Prefix is rejected', empty($resDup['success']), (string) ($resDup['message'] ?? ''));

// Create & delete a disposable team, then verify its prefix cannot be reused
$resDisp = team_integrity_update_team(0, 'Phase1 Disposable Team', $centerA, 'TPREUSE', true);
$dispId = (int) ($resDisp['team_id'] ?? 0);
$resDelDisp = team_integrity_delete_team($dispId);
$resReuse = team_integrity_update_team(0, 'Phase1 Reuse Attempt', $centerA, 'TPREUSE', true);
p1_check('T02b', 'Deleted Team Prefix cannot be reused (team_prefix_registry)', !empty($resDelDisp['success']) && empty($resReuse['success']), (string) ($resReuse['message'] ?? ''));

// ── T03: Create Team with invalid format / missing Prefix ──────────────────
$resEmpty = team_integrity_update_team(0, 'Phase1 Empty Prefix', $centerA, '', true);
$resDash = team_integrity_update_team(0, 'Phase1 Dash Prefix', $centerA, 'TP-CLOUD', true);
$resDiacritic = team_integrity_update_team(0, 'Phase1 VN Prefix', $centerA, 'PHÒNG1', true);
$resSpace = team_integrity_update_team(0, 'Phase1 Space Prefix', $centerA, 'TP 01', true);
p1_check('T03a', 'Create Team with empty Prefix is rejected', empty($resEmpty['success']), (string) ($resEmpty['message'] ?? ''));
p1_check('T03b', 'Create Team with hyphen/symbol Prefix is rejected', empty($resDash['success']), (string) ($resDash['message'] ?? ''));
p1_check('T03c', 'Create Team with Vietnamese diacritic Prefix is rejected', empty($resDiacritic['success']), (string) ($resDiacritic['message'] ?? ''));
p1_check('T03d', 'Create Team with whitespace Prefix is rejected', empty($resSpace['success']), (string) ($resSpace['message'] ?? ''));

// ── T04: Create Team with Prefix exceeding 10-char limit ───────────────────
$resLong = team_integrity_update_team(0, 'Phase1 Long Prefix', $centerA, 'TP123456789', true);
$resExact10 = team_integrity_update_team(0, 'Phase1 Exact 10 Team', $centerA, 'TP12345678', true);
p1_check('T04a', 'Create Team with 11-char Prefix is rejected', empty($resLong['success']), (string) ($resLong['message'] ?? ''));
p1_check('T04b', 'Create Team with 10-char Prefix succeeds', !empty($resExact10['success']), (string) ($resExact10['message'] ?? ''));

// Add User-to-Team and Role Scope before T05/T06 to verify T11 preservation
$db = db_open();
try {
    $db->prepare('INSERT INTO user_to_team (user_id, team_id) VALUES (9, ?)')->execute([$teamId]);
    $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id, created_at, updated_at, created_by) VALUES (9, ?, 'TEAM', ?, ?, NOW(), NOW(), 9)")
        ->execute([$roleId, $centerA, $teamId]);
} finally {
    db_close($db);
}

// ── T05: Edit Team Name while preserving Prefix ────────────────────────────
$resRename = team_integrity_update_team($teamId, 'Phase1 Cloud Team Renamed', $centerA, 'TPCLOUD', true);
$ctxAfterRename = team_integrity_team_context($teamId);
p1_check('T05', 'Rename Team preserves Prefix unchanged', !empty($resRename['success']) && ($ctxAfterRename['name'] ?? '') === 'Phase1 Cloud Team Renamed' && ($ctxAfterRename['prefix'] ?? '') === 'TPCLOUD');

// ── T06: Move Team to another Center while preserving Prefix ───────────────
$resMove = team_integrity_update_team($teamId, 'Phase1 Cloud Team Renamed', $centerB, 'TPCLOUD', true);
$ctxAfterMove = team_integrity_team_context($teamId);
p1_check('T06', 'Move Team to Center B preserves Prefix unchanged', !empty($resMove['success']) && (int) ($ctxAfterMove['center_id'] ?? 0) === $centerB && ($ctxAfterMove['prefix'] ?? '') === 'TPCLOUD');

// ── T07: Lock-on-Use Prefix policy (editable before SC issued, locked after SC issued)
$resClearPreSc = team_integrity_update_team($teamId, 'Phase1 Cloud Team Renamed', $centerB, '', true);
p1_check('T07a', 'Clearing assigned Prefix to empty is rejected even before SC issued', empty($resClearPreSc['success']), (string) ($resClearPreSc['message'] ?? ''));

// Before any SC is issued, System Admin CAN edit Team Prefix (e.g., TPCLOUD -> TPCLD)
$resEditPreSc = team_integrity_update_team($teamId, 'Phase1 Cloud Team Renamed', $centerB, 'TPCLD', true);
$ctxAfterPreSc = team_integrity_team_context($teamId);
p1_check('T07b', 'Pre-SC Team Prefix edit succeeds (TPCLOUD -> TPCLD)', !empty($resEditPreSc['success']) && ($ctxAfterPreSc['prefix'] ?? '') === 'TPCLD', 'prefix=' . ($ctxAfterPreSc['prefix'] ?? 'NULL'));

// Simulate issuing a V2 Security Control under this Team -> now Prefix MUST lock immutable
$db = db_open();
try {
    $db->prepare("INSERT INTO cm_issued_code_registry (code, entity_type, team_id, issued_by) VALUES ('TPCLD-SC-001', 'SECURITY_CONTROL', ?, 9)")->execute([$teamId]);
} finally {
    db_close($db);
}
$auditCountBefore = count(p1_audit_rows($teamId));
$resChangePostSc = team_integrity_update_team($teamId, 'Phase1 Cloud Team Renamed', $centerB, 'TPNEW', true);
$resClearPostSc = team_integrity_update_team($teamId, 'Phase1 Cloud Team Renamed', $centerB, '', true);
$ctxAfterLock = team_integrity_team_context($teamId);
$auditCountAfter = count(p1_audit_rows($teamId));
p1_check('T07c', 'Post-SC Prefix change & clear are rejected (locked immutable)',
    empty($resChangePostSc['success']) && empty($resClearPostSc['success']) && ($ctxAfterLock['prefix'] ?? '') === 'TPCLD' && $auditCountAfter === $auditCountBefore,
    (string) ($resChangePostSc['message'] ?? ''));

// Controlled transition: legacy Team (prefix = NULL) can be renamed without prefix, then assigned once
$db = db_open();
try {
    $db->prepare('INSERT INTO team (name, prefix, center_id) VALUES (?, NULL, ?)')->execute(['Phase1 Legacy Team', $centerA]);
    $legacyId = (int) $db->lastInsertId();
} finally {
    db_close($db);
}
$resLegRename = team_integrity_update_team($legacyId, 'Phase1 Legacy Team Renamed', $centerA, '', true);
$resLegAssign = team_integrity_update_team($legacyId, 'Phase1 Legacy Team Renamed', $centerA, 'TPLEGACY', true);
$ctxLeg = team_integrity_team_context($legacyId);
p1_check('T07d', 'Legacy NULL-prefix Team supports transition rename -> first-time Prefix assignment',
    !empty($resLegRename['success']) && !empty($resLegAssign['success']) && ($ctxLeg['prefix'] ?? '') === 'TPLEGACY');

// ── T08: Verify both Team CRUD flows enforce the same rules ────────────────
$addRemoveSrc = (string) file_get_contents(dirname(__DIR__) . '/admin/add_remove_values.php');
$centersSrc = (string) file_get_contents(dirname(__DIR__) . '/admin/centers.php');
$teamInTableConfig = (bool) preg_match("/['\"]team['\"]\s*=>\s*array\(/", $addRemoveSrc);
$legacyAddFailsClosed = strpos($addRemoveSrc, 'add_name("team"') === false && strpos($addRemoveSrc, 'Team Prefix is required') !== false;
$centersHasTeamPrefix = strpos($centersSrc, 'id="teamPrefix"') !== false && strpos($centersSrc, 'validate_team_prefix.php') !== false;
p1_check('T08a', 'Legacy add_remove_values.php excludes team from $tableConfig and fails closed', !$teamInTableConfig && $legacyAddFailsClosed);
p1_check('T08b', 'Primary admin/centers.php includes #teamPrefix and live validate_team_prefix.php', $centersHasTeamPrefix);

// ── T09: Verify RBAC gates on Team Prefix APIs ─────────────────────────────
$saveTeamSrc = (string) file_get_contents(dirname(__DIR__) . '/api/save_team.php');
$valPrefixSrc = (string) file_get_contents(dirname(__DIR__) . '/api/validate_team_prefix.php');
p1_check('T09', 'save_team.php and validate_team_prefix.php enforce System Admin RBAC',
    strpos($saveTeamSrc, 'api_require_admin_actor(true)') !== false && strpos($valPrefixSrc, 'api_require_admin_actor(false)') !== false);

// ── T10: Verify Audit Log captures Prefix ──────────────────────────────────
$rows = p1_audit_rows($teamId);
$createSnap = json_decode((string) ($rows[0]['after_json'] ?? ''), true) ?: [];
$moveSnap = json_decode((string) ($rows[2]['after_json'] ?? ''), true) ?: [];
$legRows = p1_audit_rows($legacyId);
$legAssignBefore = json_decode((string) ($legRows[1]['before_json'] ?? ''), true) ?: [];
$legAssignAfter = json_decode((string) ($legRows[1]['after_json'] ?? ''), true) ?: [];
p1_check('T10a', 'team_audit_log CREATE and MOVE snapshots capture prefix',
    ($createSnap['team']['prefix'] ?? '') === 'TPCLOUD' && ($moveSnap['team']['prefix'] ?? '') === 'TPCLOUD');
p1_check('T10b', 'team_audit_log captures first-time Prefix assignment on legacy Team',
    ($legAssignBefore['team']['prefix'] ?? null) === null && ($legAssignAfter['team']['prefix'] ?? '') === 'TPLEGACY');

// ── T11: Verify User-to-Team & Role Scopes unaffected ──────────────────────
$db = db_open();
try {
    $uttCnt = (int) $db->query("SELECT COUNT(*) FROM user_to_team WHERE user_id = 9 AND team_id = {$teamId}")->fetchColumn();
    $rsCnt = (int) $db->query("SELECT COUNT(*) FROM role_scopes WHERE user_id = 9 AND team_id = {$teamId} AND scope_type = 'TEAM'")->fetchColumn();
} finally {
    db_close($db);
}
p1_check('T11', 'user_to_team and role_scopes remain intact after Team Prefix operations', $uttCnt === 1 && $rsCnt === 1, "utt={$uttCnt}, rs={$rsCnt}");

// ── T12: Verify Risk Management Isolation ──────────────────────────────────
$riskId = test_db_insert_risk($teamId, $centerB, 'Phase1 Isolation Risk');
$generatedCode = generate_risk_code($riskId);
$expectedCode = 'P1CB-' . $riskId;
$funcSrc = (string) file_get_contents(dirname(__DIR__) . '/includes/functions.php');
$importSrc = (string) file_get_contents(dirname(__DIR__) . '/includes/import/ImportService.php');
$noTeamPrefixInRisk = strpos($funcSrc, 'team.prefix') === false && strpos($importSrc, 'team.prefix') === false;
p1_check('T12a', 'generate_risk_code uses Center Prefix ONLY (never Team Prefix)', $generatedCode === $expectedCode, "got={$generatedCode}, expected={$expectedCode}");
p1_check('T12b', 'Risk functions & ImportService contain zero references to team.prefix', $noTeamPrefixInRisk);

// Cleanup synthetic test fixtures in mbrisk_test123
$dbClean = db_open();
try {
    if (team_integrity_prefix_registry_exists($dbClean)) {
        $dbClean->exec("DELETE FROM team_prefix_registry WHERE prefix LIKE 'TP%'");
    }
    $dbClean->exec("DELETE FROM cm_issued_code_registry WHERE code LIKE 'TP%'");
} finally {
    db_close($dbClean);
}
test_db_reset();

echo "\nSUMMARY: " . ($checks - $failures) . "/{$checks} PASSED, {$failures} FAILED\n";
exit($failures === 0 ? 0 : 1);
