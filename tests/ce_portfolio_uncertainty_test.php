<?php

declare(strict_types=1);

/**
 * Portfolio CE Uncertainty Engine — unit tests (no DB).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_portfolio_uncertainty_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_portfolio_uncertainty_engine.php';
require_once $root . '/includes/ce_monte_carlo_engine.php';

$failures = 0;

function pu_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

// --- Flag rules (pure) ---

$flags_ok = ce_portfolio_uncertainty_analyze_flags('on_track', 0.45, 0.10, 0.05);
pu_assert(!empty($flags_ok['false_confidence']), 'false confidence when deterministic OK and prob < 0.7');
pu_assert(($flags_ok['confidence_level'] ?? '') === 'low', 'confidence level low for 45%');

$flags_critical = ce_portfolio_uncertainty_analyze_flags('at_risk', 0.40, 0.20, 0.05);
pu_assert(!empty($flags_critical['critical_uncertainty']), 'critical uncertainty when prob < 0.5');

$flags_tail = ce_portfolio_uncertainty_analyze_flags('on_track', 0.85, 0.20, 0.05);
pu_assert(($flags_tail['tail_risk_level'] ?? '') === 'high', 'high tail when P95/target > 3');

$flags_no_false = ce_portfolio_uncertainty_analyze_flags('critical_gap', 0.30, 0.10, 0.05);
pu_assert(empty($flags_no_false['false_confidence']), 'no false confidence when deterministic is critical_gap');

// --- Scenario 1: good controls → high probability ---
$good_specs = [
    ['mean_l' => 0.85, 'mean_i' => 0.85, 'confidence' => 0.9],
    ['mean_l' => 0.80, 'mean_i' => 0.75, 'confidence' => 0.9],
];
$res_target_good = (1.0 - 0.90) * (1.0 - 0.90);
$sim_good = ce_monte_carlo_run_simulation($good_specs, $res_target_good, 0.85, 0.85, [
    'iterations' => 500,
    'seed' => 101,
    'uncertainty_factor' => 0.08,
]);
pu_assert((float) $sim_good['probability_meeting_target'] > 0.7, 'good controls → high meeting probability');

$row_good = ce_portfolio_uncertainty_shape_risk_row(
    array_merge($sim_good, [
        'risk_id' => 9001,
        'internal_id' => 9001,
        'deterministic_gap' => ['status' => 'on_track', 'gap_total' => 0.01, 'gap_total_pct' => 2.0],
        'current_deterministic' => ['residual' => 0.02],
        'target' => ['residual' => $res_target_good],
    ]),
    [
        'status' => 'on_track',
        'gap' => ['total' => 0.01, 'total_pct' => 2.0],
        'residual' => ['current' => 0.02, 'target' => $res_target_good],
    ]
);
pu_assert(($row_good['analysis']['confidence_level'] ?? '') !== 'low', 'good controls row not low confidence');

// --- Scenario 2: no / weak controls → low probability ---
$weak_specs = [
    ['mean_l' => 0.05, 'mean_i' => 0.05, 'confidence' => 0.5],
];
$res_target_weak = (1.0 - 0.70) * (1.0 - 0.70);
$sim_weak = ce_monte_carlo_run_simulation($weak_specs, $res_target_weak, 0.05, 0.05, [
    'iterations' => 500,
    'seed' => 202,
    'uncertainty_factor' => 0.15,
]);
pu_assert((float) $sim_weak['probability_meeting_target'] < 0.5, 'weak controls → low meeting probability');

// --- Scenario 3: target already achieved → high confidence ---
$res_high_target = 0.35;
$sim_achieved = ce_monte_carlo_run_simulation(
    [['mean_l' => 0.75, 'mean_i' => 0.75, 'confidence' => 0.95]],
    $res_high_target,
    0.75,
    0.75,
    ['iterations' => 400, 'seed' => 303, 'uncertainty_factor' => 0.05]
);
pu_assert((float) $sim_achieved['probability_meeting_target'] > 0.85, 'target already achieved → high confidence');

// --- Summary + insights ---
$sample_risks = [
    $row_good,
    ce_portfolio_uncertainty_shape_risk_row(
        array_merge($sim_weak, [
            'risk_id' => 9002,
            'deterministic_gap' => ['status' => 'on_track', 'gap_total' => 0.0, 'gap_total_pct' => 0],
            'current_deterministic' => ['residual' => 0.9],
            'target' => ['residual' => $res_target_weak],
        ]),
        ['status' => 'on_track', 'gap' => ['total' => 0, 'total_pct' => 0], 'residual' => ['current' => 0.9, 'target' => $res_target_weak]]
    ),
];

$summary = ce_portfolio_uncertainty_build_summary($sample_risks);
pu_assert((int) ($summary['total_risks'] ?? 0) === 2, 'summary counts risks');
pu_assert(isset($summary['probability_distribution']['high_confidence']), 'summary has probability distribution');

$insights = ce_portfolio_uncertainty_build_insights($sample_risks);
pu_assert($insights !== [], 'insights generated for sample portfolio');

$rankings = ce_portfolio_uncertainty_build_rankings($sample_risks, 5);
pu_assert(count($rankings) >= 1, 'top uncertain rankings produced');
pu_assert(isset($rankings[0]['reason']), 'ranking includes reason');

pu_assert(function_exists('get_portfolio_ce_uncertainty'), 'engine entry point exists');
pu_assert(CE_PORTFOLIO_UNCERTAINTY_ENGINE_VERSION === 'ce_uncertainty_portfolio_v1', 'engine version constant');

echo $failures === 0 ? "\nAll portfolio uncertainty tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures > 0 ? 1 : 0);
