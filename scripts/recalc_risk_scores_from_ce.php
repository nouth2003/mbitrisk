<?php

declare(strict_types=1);

/**
 * Bulk recalculate current/target risk scores from CE after model or policy changes.
 *
 * Usage: php scripts/recalc_risk_scores_from_ce.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_risk_scoring.php';
require_once $root . '/includes/risk_scoring_router.php';
require_once $root . '/includes/ce_risk_scoring_v2.php';

$db = db_open();
$stmt = $db->query('SELECT id FROM risks ORDER BY id ASC');
$ids = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
db_close($db);

$ok = 0;
$fail = 0;

foreach ($ids as $internal_id) {
    $display_id = get_display_risk_id((int) $internal_id);
    $persisted = false;
    if (risk_scoring_is_v2((int) $internal_id)) {
        $persisted = persist_risk_scores_v2($display_id);
    } elseif (function_exists('persist_risk_scores_from_ce_impl')) {
        $persisted = persist_risk_scores_from_ce_impl($display_id);
    } else {
        $persisted = persist_risk_scores_from_ce($display_id);
    }
    if ($persisted) {
        $ok++;
    } else {
        $fail++;
        fwrite(STDERR, "WARN: persist failed for risk display id {$display_id}\n");
    }
}

echo "Recalculated {$ok} risks";
if ($fail > 0) {
    echo ", {$fail} failed";
}
echo ".\n";
