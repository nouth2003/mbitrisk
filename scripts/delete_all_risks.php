<?php
/**
 * Delete every row in `risks` and related data (CLI only).
 *
 * Usage:
 *   php scripts/delete_all_risks.php --confirm
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/delete_all_risks.php --confirm
 */
declare(strict_types=1);

if (!in_array('--confirm', $argv ?? [], true)) {
    fwrite(STDERR, "Refusing to run without --confirm (destructive: deletes ALL risks).\n");
    exit(1);
}

define('IN_SIMPLERISK', true);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/review_cycle_retention.php';

if (DB_DATABASE !== 'mbrisk_test123') {
    fwrite(STDERR, "Refusing to run outside mbrisk_test123 (current: " . DB_DATABASE . ").\n");
    exit(1);
}

$_SESSION['uid'] = 1;
$_SESSION['user'] = 'cli-delete-all-risks';

$db = db_open();
try {
    rc_retention_archive_all_cycles($db, 1, 'cli_delete_all_risks');
} catch (Throwable $e) {
    fwrite(STDERR, "Refusing to continue: review-cycle evidence archive failed: " . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

$count = (int) $db->query('SELECT COUNT(*) FROM risks')->fetchColumn();
fwrite(STDOUT, "Risks to delete: {$count}\n");

$relatedDeletes = [
    'review_cycle_risk_approvals',
    'review_cycle_risks',
];

foreach ($relatedDeletes as $table) {
    if (!table_exists($table)) {
        continue;
    }
    $deleted = $db->exec("DELETE FROM `{$table}`");
    fwrite(STDOUT, "Cleared {$table}: " . ($deleted === false ? '0' : (string) $deleted) . " row(s)\n");
}

$ids = $count > 0
    ? $db->query('SELECT id FROM risks ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
    : [];
db_close($db);

$ok = 0;
$fail = 0;

foreach ($ids as $id) {
    $id = (int) $id;
    if ($id <= 0) {
        continue;
    }
    if (delete_risk($id)) {
        $ok++;
    } else {
        $fail++;
        fwrite(STDERR, "Failed to delete risk id={$id}\n");
    }
}

$db = db_open();

$orphanCleanup = [
    'mitigation_to_controls' => 'DELETE t1 FROM mitigation_to_controls t1 LEFT JOIN mitigations t2 ON t1.mitigation_id = t2.id WHERE t2.id IS NULL',
    'mitigation_to_team' => 'DELETE t1 FROM mitigation_to_team t1 LEFT JOIN mitigations t2 ON t1.mitigation_id = t2.id WHERE t2.id IS NULL',
    'mitigations' => 'DELETE t1 FROM mitigations t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
    'closures' => 'DELETE t1 FROM closures t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
    'comments' => 'DELETE t1 FROM comments t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
    'files' => 'DELETE t1 FROM files t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
    'mgmt_reviews' => 'DELETE t1 FROM mgmt_reviews t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
    'risk_scoring' => 'DELETE t1 FROM risk_scoring t1 LEFT JOIN risks t2 ON t1.id = t2.id WHERE t2.id IS NULL',
    'risk_scoring_history' => 'DELETE t1 FROM risk_scoring_history t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
    'residual_risk_scoring_history' => 'DELETE t1 FROM residual_risk_scoring_history t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
    'risk_to_location' => 'DELETE t1 FROM risk_to_location t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
    'risk_to_team' => 'DELETE t1 FROM risk_to_team t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
    'risk_to_technology' => 'DELETE t1 FROM risk_to_technology t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
    'risk_to_additional_stakeholder' => 'DELETE t1 FROM risk_to_additional_stakeholder t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
    'risks_to_assets' => 'DELETE t1 FROM risks_to_assets t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
    'risks_to_asset_groups' => 'DELETE t1 FROM risks_to_asset_groups t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
    'risk_versions' => 'DELETE t1 FROM risk_versions t1 LEFT JOIN risks t2 ON t1.risk_id = t2.id WHERE t2.id IS NULL',
];

foreach ($orphanCleanup as $label => $sql) {
    $table = explode(' ', $label)[0];
    if (!table_exists($table)) {
        continue;
    }
    $n = $db->exec($sql);
    if ($n !== false && $n > 0) {
        fwrite(STDOUT, "Orphan cleanup {$label}: {$n} row(s)\n");
    }
}

if (table_exists('risk_control_snapshot')) {
    $n = $db->exec('DELETE FROM risk_control_snapshot');
    if ($n !== false && $n > 0) {
        fwrite(STDOUT, "Cleared risk_control_snapshot: {$n} row(s)\n");
    }
}

$remaining = (int) $db->query('SELECT COUNT(*) FROM risks')->fetchColumn();
$remainingMitigations = (int) $db->query('SELECT COUNT(*) FROM mitigations')->fetchColumn();
db_close($db);

fwrite(STDOUT, "Deleted: {$ok}, failed: {$fail}, remaining risks: {$remaining}, remaining mitigations: {$remainingMitigations}\n");

exit($fail > 0 || $remaining > 0 || $remainingMitigations > 0 ? 1 : 0);
