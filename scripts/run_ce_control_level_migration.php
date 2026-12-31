<?php

declare(strict_types=1);

/**
 * CLI: purge aggregate CE rows and enforce control_id NOT NULL.
 * Usage: php scripts/run_ce_control_level_migration.php
 */

require_once dirname(__DIR__) . '/includes/authenticate.php';

if (!table_exists('risk_control_effectiveness')) {
    echo "Table risk_control_effectiveness does not exist.\n";
    exit(1);
}

require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';

$db = db_open();

$affected_risk_ids = $db->query(
    'SELECT DISTINCT risk_id FROM risk_control_effectiveness WHERE control_id IS NULL OR control_id <= 0'
)->fetchAll(PDO::FETCH_COLUMN);

$deleted = $db->exec('DELETE FROM risk_control_effectiveness WHERE control_id IS NULL OR control_id <= 0');
echo 'Deleted aggregate/invalid rows: ' . (int) $deleted . "\n";
if (count($affected_risk_ids) > 0) {
    echo 'Risks that had aggregate-only CE (re-enter per-control CE in UI): ' . implode(', ', array_map('intval', $affected_risk_ids)) . "\n";
}

try {
    $db->exec('ALTER TABLE risk_control_effectiveness MODIFY control_id INT NOT NULL');
    echo "control_id set to NOT NULL.\n";
} catch (Throwable $e) {
    echo 'ALTER control_id NOT NULL skipped or failed: ' . $e->getMessage() . "\n";
}

$remaining_ce_rows = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
echo "Remaining control-level CE rows: {$remaining_ce_rows}\n";

$all_scoring_ids = $db->query('SELECT id FROM risk_scoring ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
db_close($db);

$count = 0;
foreach ($all_scoring_ids as $internal) {
    persist_risk_scores_from_ce(get_display_risk_id((int) $internal));
    $count++;
}
echo "Recalculated current/target scores for {$count} risk(s) in risk_scoring.\n";

if ($remaining_ce_rows === 0) {
    echo "Note: Add mitigation controls on the Mitigation tab to enter control effectiveness values.\n";
    echo "      (Thêm kiểm soát giảm thiểu ở tab Giảm thiểu để nhập hiệu quả kiểm soát.)\n";
}

echo "Done.\n";
