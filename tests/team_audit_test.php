<?php
/**
 * Phase 3 isolated Team CRUD audit test.
 *
 * Runs ONLY against mbrisk_test123. Uses synthetic Block/Center/Team/Risk
 * fixtures and resets the isolated DB at the end. No real Team is changed.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/team_integrity.php');
require_once realpath(__DIR__ . '/../includes/team_audit.php');

test_db_guard();
test_db_reset();

$_SESSION['uid'] = 9;
$_SESSION['user'] = 'phase0_test_admin';
$_SESSION['admin'] = 1;

$failures = 0;
$checks = 0;

function ta_check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "PASS: {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL: {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

function ta_rows(int $teamId): array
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

function ta_snapshot(array $row, string $key): array
{
    $decoded = json_decode((string) ($row[$key] ?? ''), true);
    return is_array($decoded) ? $decoded : [];
}

// ── Fixtures ───────────────────────────────────────────────────────────────
$block = test_db_insert_block(900001, 'PHASE3 BLOCK', 'P3BLK');
$centerA = test_db_insert_center(900002, $block, 'PHASE3 CENTER A', 'P3CA');
$centerB = test_db_insert_center(900003, $block, 'PHASE3 CENTER B', 'P3CB');
$centerC = test_db_insert_center(900004, $block, 'PHASE3 CENTER C', 'P3CC');

$db = db_open();
try {
    $roleId = (int) $db->query('SELECT id FROM roles ORDER BY id ASC LIMIT 1')->fetchColumn();
} finally {
    db_close($db);
}

// ── CREATE audit ───────────────────────────────────────────────────────────
$create = team_integrity_update_team(0, 'PHASE3 AUDIT TEAM', $centerA);
ta_check('Team create succeeds', !empty($create['success']), (string) ($create['message'] ?? ''));
$teamId = (int) ($create['team_id'] ?? 0);
ta_check('Team create returns an ID', $teamId > 0);

$rows = ta_rows($teamId);
ta_check('Create writes exactly one audit event', count($rows) === 1, 'rows=' . count($rows));
$createRow = $rows[0] ?? [];
ta_check('Create action is CREATE', ($createRow['action'] ?? '') === 'CREATE');
ta_check('Create actor is 9', (int) ($createRow['actor_user_id'] ?? 0) === 9);
ta_check('Create has no before snapshot', ($createRow['before_json'] ?? null) === null);
$createAfter = ta_snapshot($createRow, 'after_json');
ta_check(
    'Create after snapshot records name and center',
    ($createAfter['team']['name'] ?? '') === 'PHASE3 AUDIT TEAM'
        && (int) ($createAfter['team']['center_id'] ?? 0) === $centerA
);
ta_check('Create operation ID is present', (string) ($createRow['operation_id'] ?? '') !== '');

// Add membership and role scope so the delete snapshot is meaningful.
$db = db_open();
try {
    $db->prepare('INSERT INTO user_to_team (user_id, team_id) VALUES (9, ?)')->execute([$teamId]);
    $db->prepare("
        INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id, created_at, updated_at, created_by)
        VALUES (9, ?, 'TEAM', ?, ?, NOW(), NOW(), 9)
    ")->execute([$roleId, $centerA, $teamId]);
} finally {
    db_close($db);
}

// ── UPDATE audit (rename) ──────────────────────────────────────────────────
$rename = team_integrity_update_team($teamId, 'PHASE3 AUDIT TEAM RENAMED', $centerA);
ta_check('Team rename succeeds', !empty($rename['success']), (string) ($rename['message'] ?? ''));
$rows = ta_rows($teamId);
$renameRow = $rows[1] ?? [];
ta_check('Rename writes an UPDATE audit event', ($renameRow['action'] ?? '') === 'UPDATE');
$renameBefore = ta_snapshot($renameRow, 'before_json');
$renameAfter = ta_snapshot($renameRow, 'after_json');
ta_check(
    'Rename before/after snapshots capture the name change',
    ($renameBefore['team']['name'] ?? '') === 'PHASE3 AUDIT TEAM'
        && ($renameAfter['team']['name'] ?? '') === 'PHASE3 AUDIT TEAM RENAMED'
);
ta_check(
    'Rename snapshot preserves membership and role-scope counts',
    (int) ($renameBefore['counts']['memberships'] ?? 0) === 1
        && (int) ($renameBefore['counts']['role_scopes'] ?? 0) === 1
);

// ── MOVE audit ─────────────────────────────────────────────────────────────
$move = team_integrity_update_team($teamId, 'PHASE3 AUDIT TEAM RENAMED', $centerB);
ta_check('Team move succeeds', !empty($move['success']), (string) ($move['message'] ?? ''));
$rows = ta_rows($teamId);
$moveRow = $rows[2] ?? [];
ta_check('Move writes a MOVE audit event', ($moveRow['action'] ?? '') === 'MOVE');
$moveBefore = ta_snapshot($moveRow, 'before_json');
$moveAfter = ta_snapshot($moveRow, 'after_json');
ta_check(
    'Move before/after snapshots capture the center change',
    (int) ($moveBefore['team']['center_id'] ?? 0) === $centerA
        && (int) ($moveAfter['team']['center_id'] ?? 0) === $centerB
);

// ── Rejected move must not write audit ─────────────────────────────────────
$riskId = test_db_insert_risk($teamId, $centerB, 'PHASE3 AUDIT RISK');
$beforeRejectedMove = count(ta_rows($teamId));
$rejectedMove = team_integrity_update_team($teamId, 'PHASE3 AUDIT TEAM RENAMED', $centerA);
$afterRejectedMove = count(ta_rows($teamId));
ta_check('Risk-owning Team move is rejected', empty($rejectedMove['success']));
ta_check('Rejected move writes no audit event', $afterRejectedMove === $beforeRejectedMove);

// ── CENTER_CHANGE audit (save_center path) ─────────────────────────────────
$freeCreate = team_integrity_update_team(0, 'PHASE3 CENTER CHANGE TEAM', $centerA);
ta_check('Centered free Team create succeeds', !empty($freeCreate['success']));
$freeTeamId = (int) ($freeCreate['team_id'] ?? 0);

$db = db_open();
try {
    $db->beginTransaction();
    $validation = team_integrity_apply_center_team_changes($db, $centerC, [$freeTeamId]);
    ta_check('Center change validation allows a risk-free move', !empty($validation['valid']), (string) ($validation['error'] ?? ''));

    $beforeSnapshots = team_audit_snapshots($db, $validation['locked_team_ids'] ?? []);
    $stmt = $db->prepare('UPDATE team SET center_id = ? WHERE value = ?');
    $stmt->execute([$centerC, $freeTeamId]);

    team_audit_center_changes($db, $beforeSnapshots, team_audit_operation_id(), 'PHASE3 test center change');
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    db_close($db);
    throw $e;
}
db_close($db);

$freeRows = ta_rows($freeTeamId);
$centerRow = null;
foreach ($freeRows as $row) {
    if (($row['action'] ?? '') === 'CENTER_CHANGE') {
        $centerRow = $row;
    }
}
ta_check('Center change writes a CENTER_CHANGE audit event', $centerRow !== null);
if ($centerRow !== null) {
    $centerBefore = ta_snapshot($centerRow, 'before_json');
    $centerAfter = ta_snapshot($centerRow, 'after_json');
    ta_check(
        'Center change before/after snapshots capture the center change',
        (int) ($centerBefore['team']['center_id'] ?? 0) === $centerA
            && (int) ($centerAfter['team']['center_id'] ?? 0) === $centerC
    );
}

// ── DELETE audit survives the Team row ─────────────────────────────────────
$beforeRejectedDelete = count(ta_rows($teamId));
$rejectedDelete = team_integrity_delete_team($teamId);
$afterRejectedDelete = count(ta_rows($teamId));
ta_check('Risk-owning Team delete is rejected', empty($rejectedDelete['success']));
ta_check('Rejected delete writes no audit event', $afterRejectedDelete === $beforeRejectedDelete);

$delete = team_integrity_delete_team($freeTeamId);
ta_check('Risk-free Team delete succeeds', !empty($delete['success']), (string) ($delete['message'] ?? ''));

$db = db_open();
try {
    $stmt = $db->prepare('SELECT COUNT(*) FROM team WHERE value = ?');
    $stmt->execute([$freeTeamId]);
    $teamStillExists = (int) $stmt->fetchColumn();
} finally {
    db_close($db);
}
ta_check('Deleted Team row is gone', $teamStillExists === 0);

$freeRows = ta_rows($freeTeamId);
$deleteRow = null;
foreach ($freeRows as $row) {
    if (($row['action'] ?? '') === 'DELETE') {
        $deleteRow = $row;
    }
}
ta_check('Delete audit event survives the Team row', $deleteRow !== null);
if ($deleteRow !== null) {
    $deleteBefore = ta_snapshot($deleteRow, 'before_json');
    ta_check(
        'Delete before snapshot captures Team name and center',
        ($deleteBefore['team']['name'] ?? '') === 'PHASE3 CENTER CHANGE TEAM'
            && (int) ($deleteBefore['team']['center_id'] ?? 0) === $centerC
    );
    ta_check('Delete after snapshot is empty', ($deleteRow['after_json'] ?? null) === null);
}

// ── Audit write is transactional ───────────────────────────────────────────
$beforeRollback = count(ta_rows($freeTeamId));
$db = db_open();
try {
    $db->beginTransaction();
    team_audit_write($db, $freeTeamId, 'UPDATE', ['test' => 'before'], ['test' => 'after'], 'rollback test', 'PHASE3-ROLLBACK');
    $db->rollBack();
} finally {
    db_close($db);
}
ta_check('Rolled-back audit write leaves no row', count(ta_rows($freeTeamId)) === $beforeRollback);

// ── Schema/audit availability guard ────────────────────────────────────────
$db = db_open();
try {
    $tableExists = team_audit_table_exists($db);
} finally {
    db_close($db);
}
ta_check('team_audit_log table is available', $tableExists === true);

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
