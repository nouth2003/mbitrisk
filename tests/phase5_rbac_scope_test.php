<?php
/**
 * Phase 5 isolated RBAC scope revalidation test (V-05).
 *
 * Runs ONLY against mbrisk_test123. Uses synthetic users/scopes/Teams/Risks.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/risk_delete_integrity.php');
require_once realpath(__DIR__ . '/../includes/permissions.php');

test_db_guard();
test_db_reset();

$failures = 0;
$checks = 0;

function p5_check(string $name, bool $ok, string $detail = ''): void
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

function p5_connection(): PDO
{
    test_db_guard();
    $pdo = new PDO(
        'mysql:charset=UTF8;dbname=' . DB_DATABASE . ';host=' . DB_HOSTNAME . ';port=' . DB_PORT,
        DB_USERNAME,
        DB_PASSWORD,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
        ]
    );
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    return $pdo;
}

// ── Fixtures ───────────────────────────────────────────────────────────────
$block = test_db_insert_block(900001, 'PHASE5 BLOCK', 'P5BLK');
$center = test_db_insert_center(900002, $block, 'PHASE5 CENTER', 'P5CTR');
$team = test_db_insert_team(900003, $center, 'PHASE5 TEAM');
$scopeUserId = 900500;

$db = db_open();
try {
    $roleId = (int) $db->query("SELECT id FROM roles WHERE slug = 'TEAM_LEAD' LIMIT 1")->fetchColumn();
    if ($roleId <= 0) {
        $roleId = (int) $db->query('SELECT id FROM roles ORDER BY id ASC LIMIT 1')->fetchColumn();
    }

    $stmt = $db->prepare("
        INSERT INTO `user`
            (`value`, `enabled`, `lockout`, `type`, `username`, `name`, `email`,
             `salt`, `password`, `role_id`, `admin`, `multi_factor`, `change_password`)
        VALUES
            (:id, 1, 0, 'simplerisk', 'phase5_scope_user', 'Phase 5 Scope User',
             'phase5-scope@example.invalid', NULL, REPEAT('x', 60), :role_id, 0, 0, 0)
    ");
    $stmt->execute([':id' => $scopeUserId, ':role_id' => $roleId]);

    $stmt = $db->prepare("
        INSERT INTO role_scopes
            (user_id, role_id, scope_type, center_id, team_id, created_at, updated_at, created_by)
        VALUES
            (:uid, :role_id, 'TEAM', :center_id, :team_id, NOW(), NOW(), 9)
    ");
    $stmt->execute([
        ':uid' => $scopeUserId,
        ':role_id' => $roleId,
        ':center_id' => $center,
        ':team_id' => $team,
    ]);
} finally {
    db_close($db);
}

$_SESSION['uid'] = $scopeUserId;
$_SESSION['user'] = 'phase5_scope_user';
$_SESSION['admin'] = 0;

$riskId = test_db_insert_risk($team, $center, 'PHASE5 SCOPED RISK');

// ── Scope lock blocks a concurrent role-scope change ───────────────────────
$connA = p5_connection();
$connA->beginTransaction();
risk_delete_lock_user_scope($connA, $scopeUserId);

$connB = p5_connection();
$connB->beginTransaction();
$blocked = false;
try {
    $stmt = $connB->prepare('DELETE FROM role_scopes WHERE user_id = :uid');
    $stmt->execute([':uid' => $scopeUserId]);
    $connB->commit();
} catch (PDOException $e) {
    $blocked = true;
    if ($connB->inTransaction()) {
        $connB->rollBack();
    }
}
p5_check('Role-scope lock blocks a concurrent scope revocation', $blocked === true);
$connA->rollBack();

// ── Revalidation sees the current scope ───────────────────────────────────
$connA = p5_connection();
$connA->beginTransaction();
risk_delete_lock_user_scope($connA, $scopeUserId);
$validScope = risk_delete_revalidate_rbac_scope($connA, $scopeUserId, [$riskId]);
$connA->rollBack();
p5_check('Scoped Risk revalidates as authorized', $validScope['valid'] === true, 'out=' . implode(',', $validScope['out_of_scope']));

// Revoke the scope and revalidate again.
$db = db_open();
try {
    $db->prepare('DELETE FROM role_scopes WHERE user_id = :uid')->execute([':uid' => $scopeUserId]);
} finally {
    db_close($db);
}

$connB = p5_connection();
$connB->beginTransaction();
risk_delete_lock_user_scope($connB, $scopeUserId);
$revokedScope = risk_delete_revalidate_rbac_scope($connB, $scopeUserId, [$riskId]);
$connB->rollBack();
p5_check('Revoked scope fails revalidation', $revokedScope['valid'] === false);
p5_check('Revoked scope reports the affected Risk', in_array($riskId, $revokedScope['out_of_scope'], true));

// ── Full deletion path rejects the revoked scope ──────────────────────────
$result = delete_risks_transactional_result([$riskId], [], $scopeUserId);
p5_check('Revoked scope is rejected by the deletion path', ($result['status'] ?? '') === 'REJECTED_SCOPE', (string) ($result['status'] ?? ''));
$db = db_open();
try {
    $riskStillExists = (int) $db->query('SELECT COUNT(*) FROM risks WHERE id = ' . (int) $riskId)->fetchColumn();
} finally {
    db_close($db);
}
p5_check('Revoked-scope Risk is not deleted', $riskStillExists === 1);

// ── No authenticated actor fails closed ───────────────────────────────────
$noActor = delete_risks_transactional_result([$riskId], [], 0);
p5_check('Deletion without an authenticated actor is rejected', ($noActor['status'] ?? '') === 'REJECTED_SCOPE', (string) ($noActor['status'] ?? ''));

// ── Restore scope and complete the deletion ───────────────────────────────
$db = db_open();
try {
    $stmt = $db->prepare("
        INSERT INTO role_scopes
            (user_id, role_id, scope_type, center_id, team_id, created_at, updated_at, created_by)
        VALUES
            (:uid, :role_id, 'TEAM', :center_id, :team_id, NOW(), NOW(), 9)
    ");
    $stmt->execute([
        ':uid' => $scopeUserId,
        ':role_id' => $roleId,
        ':center_id' => $center,
        ':team_id' => $team,
    ]);
} finally {
    db_close($db);
}

$allowed = delete_risks_transactional_result([$riskId], [], $scopeUserId);
p5_check(
    'Authorized scope completes the deletion',
    in_array(($allowed['status'] ?? ''), ['COMPLETED', 'DELETED_AUDIT_PENDING', 'DELETED_CLEANUP_PENDING'], true),
    (string) ($allowed['status'] ?? '') . ' ' . implode(';', $allowed['errors'] ?? [])
);

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
