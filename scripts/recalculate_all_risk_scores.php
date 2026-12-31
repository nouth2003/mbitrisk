<?php

declare(strict_types=1);

/**
 * Bulk recalculate denormalized risk scores for reporting.
 *
 * Usage:
 *   php scripts/recalculate_all_risk_scores.php
 *   php scripts/recalculate_all_risk_scores.php --include-closed
 *   php scripts/recalculate_all_risk_scores.php --risk-id=1234
 *
 * Delegates to computeAndStoreRiskScore() → existing SSOT/CE pipeline.
 * Does NOT change CE formula logic.
 */

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_risk_scoring.php';
require_once $root . '/includes/services/RiskScoreService.php';
require_once $root . '/includes/cache/RiskReportCache.php';

$include_closed = in_array('--include-closed', $argv ?? [], true);
$single_id = null;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--risk-id=')) {
        $single_id = (int) substr($arg, strlen('--risk-id='));
    }
}

$started = microtime(true);

if ($single_id !== null && $single_id > 0) {
    $result = computeAndStoreRiskScore($single_id, true);
    if (is_array($result)) {
        echo "OK: recomputed risk_id={$single_id}\n";
        exit(0);
    }
    fwrite(STDERR, "FAIL: could not recompute risk_id={$single_id}\n");
    exit(1);
}

$summary = risk_score_service_recalc_all($include_closed);
$elapsed = round(microtime(true) - $started, 2);

echo "Recalculated {$summary['ok']}/{$summary['total']} risks";
if ($summary['fail'] > 0) {
    echo " ({$summary['fail']} failed)";
}
echo " in {$elapsed}s.\n";

if (function_exists('risk_report_cache_invalidate_all')) {
    risk_report_cache_invalidate_all();
    echo "Cleared risk_report_cache.\n";
}

exit($summary['fail'] > 0 ? 1 : 0);
