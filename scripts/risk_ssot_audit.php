<?php

declare(strict_types=1);

/**
 * CLI audit: compare stored risk_scoring columns with SSOT (get_risk_scores).
 *
 * Usage: php scripts/risk_ssot_audit.php [--limit=N]
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

ini_set('memory_limit', '512M');

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/risk_calculation.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';

if (file_exists(dirname(__DIR__) . '/includes/ce_compute_deferral.php')) {
    require_once dirname(__DIR__) . '/includes/ce_compute_deferral.php';
}

$limit = 0;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = (int) $m[1];
    }
}

$db = db_open();
$sql = 'SELECT r.id, rs.calculated_risk, rs.current_risk, rs.residual_risk_new';
if (field_exists_in_table('target_risk', 'risk_scoring')) {
    $sql .= ', rs.target_risk';
}
$sql .= ' FROM risks r INNER JOIN risk_scoring rs ON rs.id = r.id ORDER BY r.id ASC';
if ($limit > 0) {
    $sql .= ' LIMIT ' . $limit;
}
$rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

$display_ids = [];
$row_by_display = [];
foreach ($rows as $row) {
    $internal_id = (int) ($row['id'] ?? 0);
    if ($internal_id <= 0) {
        continue;
    }
    $display_id = risk_get_display_id((int) $internal_id);
    $display_ids[] = $display_id;
    $row_by_display[$display_id] = $row;
}

$bulk = risk_calculation_get_scores_bulk($display_ids);

$mismatch_count = 0;
$checked = 0;

foreach ($row_by_display as $display_id => $row) {
    $legs = risk_calculation_ssot_leg_scores($display_id, $bulk);
    $check = compare_scores_consistency($display_id, [
        'inherent' => $row['calculated_risk'] ?? null,
        'current' => $row['current_risk'] ?? null,
        'target' => $row['residual_risk_new'] ?? ($row['target_risk'] ?? null),
    ]);

    $checked++;
    if (!$check['ok']) {
        $mismatch_count++;
        fwrite(STDERR, "MISMATCH risk {$display_id}: " . json_encode($check['mismatches'], JSON_UNESCAPED_UNICODE) . "\n");
    }
    unset($row_by_display[$display_id]);
}

echo "SSOT audit complete: checked={$checked} mismatches={$mismatch_count}\n";
exit($mismatch_count > 0 ? 1 : 0);
