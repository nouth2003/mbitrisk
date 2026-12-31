<?php
/**
 * Phase 6 isolated RBAC scope audit test.
 *
 * Runs ONLY against mbrisk_test123. Simulates the User Scope Management API
 * transaction pattern: role_scopes change + structured audit in one transaction.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/rbac_unified_store.php');
require_once realpath(__DIR__ . '/../includes/rbac_scope_audit.php');

test_db_guard();
test_db_reset();

$_SESSION['uid'] = 9;
$_SESSION['user'] = 'phase0_test_admin';

$failures = 0;
$checks = 0;

function p6a_check(string $name, bool $ok, string $detail = ''): void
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

$block = test_db_insert_block(900001, 'PHASE6 BLOCK', 'P6BLK');
$centerA = test_db_insert_center(900002, $block, 'PHASE6 CENTER A', 'P6CA');
$centerB = test_db_insert_center(900003, $block, 'PHASE6 CENTER B', 'P6CB');
$teamA = test_db_insert_team(900004, $centerA, 'PHASE6 TEAM A');
$teamB = test_db_insert_team(900005, $centerB, 'PHASE6 TEAM B');
$targetUserId = 900500;

$db = db_open();
try {
    $roleId = (int) $db->query("SELECT id FROM roles WHERE slug = 'TEAM_LEAD' LIMIT 1")->fetchColumn();
    $stmt = $db->prepare("
        INSERT INTO `user`
            (`value`, `enabled`, `lockout`, `type`, `username`, `name`, `email`,
             `salt`, `password`, `role_id`, `admin`, `multi_factor`, `change_password`)
        VALUES
            (:id, 1, 0, 'simplerisk', 'phase6_rbac_user', 'Phase 6 RBAC User',
             'phase6-rbac@example.invalid', NULL, REPEAT('x', 60), :role_id, 0, 0, 0)
    ");
    $stmt->execute([':id' => $targetUserId, ':role_id' => $roleId]);
} finally {
    db_close($db);
}

$db = db_open();
try {
    $resolvedRoleId = rbac_store_resolve_role_id_by_slug('TEAM_LEAD');
    p6a_check('TEAM_LEAD role resolves', $resolvedRoleId !== null, 'role_id=' . var_export($resolvedRoleId, true));

    // ── GRANT ─────────────────────────────────────────────────────────────
    $db->beginTransaction();
    $before = rbac_scope_audit_snapshot_by_values($db, $targetUserId, (int) $resolvedRoleId, 'TEAM', $centerA, $teamA);
    $grant = rbac_store_save_scope($targetUserId, 'TEAM_LEAD', 'TEAM', $centerA, $teamA, 9);
    if (empty($grant['success'])) {
        throw new RuntimeException('Grant failed: ' . ($grant['error'] ?? 'unknown'));
    }
    $grantId = (int) $grant['id'];
    $after = rbac_scope_audit_snapshot($db, $grantId);
    rbac_scope_audit_write($db, 'GRANT', $before, $after, 9, 'phase6-grant');
    $db->commit();

    // ── UPDATE (replace the assignment scope) ─────────────────────────────
    $db->beginTransaction();
    $beforeUpdate = rbac_scope_audit_snapshot($db, $grantId);
    $update = rbac_store_save_scope($targetUserId, 'TEAM_LEAD', 'TEAM', $centerB, $teamB, 9, $grantId);
    if (empty($update['success'])) {
        throw new RuntimeException('Update failed: ' . ($update['error'] ?? 'unknown'));
    }
    $updateId = (int) $update['id'];
    $afterUpdate = rbac_scope_audit_snapshot($db, $updateId);
    rbac_scope_audit_write($db, 'UPDATE', $beforeUpdate, $afterUpdate, 9, 'phase6-update');
    $db->commit();

    // ── REVOKE ────────────────────────────────────────────────────────────
    $db->beginTransaction();
    $beforeRevoke = rbac_scope_audit_snapshot($db, $updateId);
    $delete = rbac_store_delete_scope($updateId);
    if (empty($delete['success'])) {
        throw new RuntimeException('Revoke failed: ' . ($delete['error'] ?? 'unknown'));
    }
    rbac_scope_audit_write($db, 'REVOKE', $beforeRevoke, null, 9, 'phase6-revoke');
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    db_close($db);
    throw $e;
}

$db = db_open();
try {
    $auditRows = $db->query("SELECT * FROM rbac_scope_audit WHERE target_user_id = " . (int) $targetUserId . " ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $scopeCount = (int) $db->query('SELECT COUNT(*) FROM role_scopes WHERE user_id = ' . (int) $targetUserId)->fetchColumn();
    $tableExists = rbac_scope_audit_table_exists($db);
} finally {
    db_close($db);
}

p6a_check('rbac_scope_audit table exists', $tableExists === true);
p6a_check('Grant, update, and revoke write three audit events', count($auditRows) === 3, 'rows=' . count($auditRows));
p6a_check('Assignment is revoked from role_scopes', $scopeCount === 0);

$grantRow = $auditRows[0] ?? [];
$updateRow = $auditRows[1] ?? [];
$revokeRow = $auditRows[2] ?? [];

p6a_check('Grant action is GRANT', ($grantRow['action'] ?? '') === 'GRANT');
p6a_check('Grant actor is 9', (int) ($grantRow['actor_user_id'] ?? 0) === 9);
p6a_check('Grant has no before snapshot', ($grantRow['before_json'] ?? null) === null);
$grantAfter = json_decode((string) ($grantRow['after_json'] ?? ''), true) ?: [];
p6a_check(
    'Grant after snapshot records the original scope',
    (int) ($grantAfter['center_id'] ?? 0) === $centerA && (int) ($grantAfter['team_id'] ?? 0) === $teamA
);

p6a_check('Update action is UPDATE', ($updateRow['action'] ?? '') === 'UPDATE');
$updateBefore = json_decode((string) ($updateRow['before_json'] ?? ''), true) ?: [];
$updateAfter = json_decode((string) ($updateRow['after_json'] ?? ''), true) ?: [];
p6a_check(
    'Update before/after snapshots capture the scope change',
    (int) ($updateBefore['center_id'] ?? 0) === $centerA
        && (int) ($updateAfter['center_id'] ?? 0) === $centerB
        && (int) ($updateAfter['team_id'] ?? 0) === $teamB
);

p6a_check('Revoke action is REVOKE', ($revokeRow['action'] ?? '') === 'REVOKE');
$revokeBefore = json_decode((string) ($revokeRow['before_json'] ?? ''), true) ?: [];
p6a_check(
    'Revoke before snapshot survives assignment deletion',
    (int) ($revokeBefore['center_id'] ?? 0) === $centerB && (int) ($revokeBefore['team_id'] ?? 0) === $teamB
);
p6a_check('Revoke has no after snapshot', ($revokeRow['after_json'] ?? null) === null);
p6a_check('Grant operation ID is present', (string) ($grantRow['operation_id'] ?? '') === 'phase6-grant');
p6a_check('Update operation ID is present', (string) ($updateRow['operation_id'] ?? '') === 'phase6-update');
p6a_check('Revoke operation ID is present', (string) ($revokeRow['operation_id'] ?? '') === 'phase6-revoke');

// ── Audit write is transactional ───────────────────────────────────────────
$beforeRollback = count($auditRows);
$db = db_open();
try {
    $db->beginTransaction();
    rbac_scope_audit_write(
        $db,
        'UPDATE',
        [
            'id' => 999999,
            'user_id' => $targetUserId,
            'role_id' => (int) $resolvedRoleId,
            'role' => 'TEAM_LEAD',
            'scope_type' => 'TEAM',
            'center_id' => $centerA,
            'team_id' => $teamA,
        ],
        [
            'id' => 999999,
            'user_id' => $targetUserId,
            'role_id' => (int) $resolvedRoleId,
            'role' => 'TEAM_LEAD',
            'scope_type' => 'TEAM',
            'center_id' => $centerB,
            'team_id' => $teamB,
        ],
        9,
        'phase6-rollback'
    );
    $db->rollBack();
} finally {
    db_close($db);
}
$db = db_open();
try {
    $afterRollback = (int) $db->query("SELECT COUNT(*) FROM rbac_scope_audit WHERE target_user_id = " . (int) $targetUserId)->fetchColumn();
} finally {
    db_close($db);
}
p6a_check('Rolled-back audit write leaves no row', $afterRollback === $beforeRollback);

$userScopePage = (string) file_get_contents(realpath(__DIR__ . '/../admin/user_scope_management.php'));
p6a_check(
    'User Scope Management uses a PHP badge-color helper',
    strpos($userScopePage, '$roleBadgeColor') !== false && strpos($userScopePage, '<?= getRoleBadgeColor(') === false
);
p6a_check(
    'User Scope Management avoids undefined escapeJavaScript()',
    strpos($userScopePage, 'escapeJavaScript') === false
);

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
