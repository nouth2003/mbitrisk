<?php

declare(strict_types=1);

/**
 * Monte Carlo CE engine — unit tests (no DB).
 *
 * Run: php tests/ce_monte_carlo_engine_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_monte_carlo_engine.php';

$failures = 0;

function mc_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

function mc_assert_near(float $a, float $b, string $label, float $eps = 0.05): void
{
    mc_assert(abs($a - $b) <= $eps, $label);
}

// Samples in [0, 1]
for ($i = 0; $i < 200; $i++) {
    $s = sample_effectiveness(0.5, 0.1);
    if ($s < 0.0 || $s > 1.0) {
        mc_assert(false, 'sample_effectiveness clamped [0,1]');
        break;
    }
}
mc_assert(true, 'sample_effectiveness clamped [0,1]');

// More controls → higher CE (monotonicity sanity)
$low = compute_ce_from_samples(['likelihood' => [0.3], 'impact' => [0.3]]);
$high = compute_ce_from_samples(['likelihood' => [0.3, 0.4], 'impact' => [0.3, 0.4]]);
mc_assert($high['CE_L'] >= $low['CE_L'] - 1e-9, 'more controls increase CE_L');
mc_assert($high['residual'] <= $low['residual'] + 1e-9, 'higher CE lowers residual');

// Distribution summary
$dist = summarize_distribution([0.1, 0.2, 0.3, 0.4, 0.5, 0.6, 0.7, 0.8, 0.9, 1.0]);
mc_assert_near(0.55, (float) $dist['mean'], 'distribution mean');
mc_assert($dist['p50'] >= 0.45 && $dist['p50'] <= 0.65, 'distribution p50');

// Case: CE_current=0.5, CE_target=0.8 → significant gap, simulation should show material prob
$specs = [
    ['mean_l' => 0.5, 'mean_i' => 0.5, 'confidence' => 1.0],
];
$res_target = (1.0 - 0.8) * (1.0 - 0.8); // 0.04
$sim1 = ce_monte_carlo_run_simulation($specs, $res_target, 0.5, 0.5, [
    'iterations' => 800,
    'seed' => 42,
    'uncertainty_factor' => 0.2,
]);
mc_assert((float) $sim1['probability_meeting_target'] < 0.95, 'case1: not trivially 100% prob with uncertainty');
mc_assert((float) $sim1['residual_distribution']['mean'] > $res_target, 'case1: mean residual above target');

// Case 2: equal current and target → prob ≈ 1
$sim2 = ce_monte_carlo_run_simulation($specs, 0.25, 0.5, 0.5, [
    'iterations' => 500,
    'seed' => 99,
    'uncertainty_factor' => 0.05,
]);
mc_assert((float) $sim2['probability_meeting_target'] > 0.7, 'case2: equal target → high meeting prob');

// Case 3: current better than target → prob high, gap clamped
$res_high_target = 0.5;
$sim3 = ce_monte_carlo_run_simulation($specs, $res_high_target, 0.9, 0.9, [
    'iterations' => 400,
    'seed' => 7,
    'uncertainty_factor' => 0.1,
]);
mc_assert((float) $sim3['probability_meeting_target'] > 0.85, 'case3: current exceeds target → high prob');

// Deterministic ≈ simulated mean (low uncertainty)
$sim4 = ce_monte_carlo_run_simulation($specs, 0.25, 0.5, 0.5, [
    'iterations' => 1000,
    'seed' => 123,
    'uncertainty_factor' => 0.05,
]);
mc_assert_near(
    (float) $sim4['validation']['deterministic_ce_L'],
    (float) $sim4['validation']['simulated_ce_L_mean'],
    'sanity: deterministic CE_L ≈ simulated mean',
    0.08
);

echo $failures === 0 ? "\nAll Monte Carlo engine tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures > 0 ? 1 : 0);
