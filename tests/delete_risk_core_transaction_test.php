<?php
/**
 * Phase 0 isolated transactional delete-core test.
 *
 * Runs ONLY against mbrisk_test123. Uses synthetic Team/Center IDs and a
 * rollback transaction; no real Risk is touched.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');

test_db_guard();
test_db_reset();

$failures = 0;
$blockId = test_db_insert_block(900001);
$centerId = test_db_insert_center(900002, $blockId, 'PHASE0 CORE CENTER', 'P0COR');
$teamId = test_db_insert_team(900004, $centerId, 'PHASE0 CORE TEAM');

$db = db_open();
$riskId = 0;

try {
    $db->beginTransaction();

    $stmt = $db->prepare("
        INSERT INTO risks
            (status, subject, source, category, owner, assessment, notes,
             team_id, center_id, calculation_method, submitted_by,
             submission_date, last_update, risk_catalog_mapping, threat_catalog_mapping)
        VALUES
            (:status, :subject, 1, 1, 9, :assessment, :notes,
             :team_id, :center_id, :calculation_method, 9,
             NOW(), NOW(), '', '')
    ");
    $stmt->execute([
        ':status' => 'New',
        ':subject' => 'PHASE0 ROLLBACK TEST - synthetic risk, never persisted',
        ':assessment' => '',
        ':notes' => '',
        ':team_id' => $teamId,
        ':center_id' => $centerId,
        ':calculation_method' => 'LI_BASED',
    ]);
    $riskId = (int)$db->lastInsertId();

    $before = (int)$db->query("SELECT COUNT(*) FROM risks WHERE id = {$riskId}")->fetchColumn();
    $deleted = delete_risk_core($db, $riskId);
    $after = (int)$db->query("SELECT COUNT(*) FROM risks WHERE id = {$riskId}")->fetchColumn();

    if ($before === 1 && $deleted && $after === 0) {
        echo "PASS: delete_risk_core removed the synthetic Risk inside the transaction\n";
    } else {
        $failures++;
        echo "FAIL: before={$before}, deleted=" . ($deleted ? 'true' : 'false') . ", after={$after}\n";
    }

    $db->rollBack();
    $persisted = (int)$db->query("SELECT COUNT(*) FROM risks WHERE id = {$riskId}")->fetchColumn();
    if ($persisted === 0) {
        echo "PASS: rollback left no synthetic Risk\n";
    } else {
        $failures++;
        echo "FAIL: synthetic Risk persisted after rollback\n";
    }
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $failures++;
    echo "FAIL: transaction test threw " . $e->getMessage() . "\n";
} finally {
    db_close($db);
    test_db_reset();
}

echo $failures === 0 ? "PASS\n" : "FAIL\n";
exit($failures === 0 ? 0 : 1);
