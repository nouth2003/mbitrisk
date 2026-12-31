<?php

declare(strict_types=1);

/**
 * Portfolio Risk Strategy — aggregation unit tests (no DB).
 *
 * Run: php tests/ce_portfolio_risk_strategy_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_portfolio_risk_strategy.php';

$failures = 0;

function prs_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

$rows = [
    ['dominant_axis' => 'likelihood', 'gap_total' => 0.2, 'controls_used' => 0, 'unrealistic_target' => false, 'status' => 'critical_gap', 'gap_total_pct' => 0.8, 'risk_id' => 1],
    ['dominant_axis' => 'likelihood', 'gap_total' => 0.15, 'controls_used' => 1, 'unrealistic_target' => true, 'status' => 'at_risk', 'gap_total_pct' => 0.6, 'risk_id' => 2],
    ['dominant_axis' => 'impact', 'gap_total' => 0.05, 'controls_used' => 4, 'unrealistic_target' => false, 'status' => 'under_control', 'gap_total_pct' => 0.2, 'risk_id' => 3],
    ['dominant_axis' => 'balanced', 'gap_total' => 0.0, 'controls_used' => 3, 'unrealistic_target' => false, 'status' => 'on_track', 'gap_total_pct' => 0.0, 'risk_id' => 4],
];

$insights = ce_portfolio_strategy_systemic_insights($rows);
prs_assert($insights !== [], 'systemic insights generated');
$has_axis = false;
foreach ($insights as $ins) {
    if (($ins['type'] ?? '') === 'axis_dominance') {
        $has_axis = true;
        prs_assert(str_contains((string) ($ins['message'] ?? ''), 'Likelihood'), 'likelihood dominance detected');
    }
}
prs_assert($has_axis, 'axis dominance insight present');

$summary = ['total_risks' => 4, 'critical_count' => 1, 'pct_on_track' => 25.0];
$recs = ce_portfolio_strategy_recommendations($rows, $summary, $insights);
prs_assert($recs !== [], 'recommendations generated');
prs_assert(($recs[0]['category'] ?? '') === 'prioritization', 'prioritization recommendation first');

echo $failures === 0 ? "\nAll portfolio strategy tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures > 0 ? 1 : 0);
