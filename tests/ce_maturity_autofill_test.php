<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/functions_control_maturity.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';

function assert_eq($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_float_eq(float $expected, float $actual, string $label, float $epsilon = 0.0001): void
{
    if (abs($expected - $actual) > $epsilon) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// Maturity normalization scale (0–5 → 0–1)
assert_float_eq(0.0, normalize_control_maturity(0), 'maturity 0');
assert_float_eq(0.2, normalize_control_maturity(1), 'maturity 1');
assert_float_eq(0.4, normalize_control_maturity(2), 'maturity 2');
assert_float_eq(0.6, normalize_control_maturity(3), 'maturity 3');
assert_float_eq(0.8, normalize_control_maturity(4), 'maturity 4');
assert_float_eq(1.0, normalize_control_maturity(5), 'maturity 5');
assert_float_eq(0.0, normalize_control_maturity(99), 'maturity unknown');

// Aggregation unchanged with maturity-derived CE values
$controls = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.6, 'effectiveness_impact' => 0.6],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.4, 'effectiveness_impact' => 0.4],
];
$agg_l = ce_compute_aggregate_from_controls($controls, 'likelihood');
$expected_l = 1.0 - ((1.0 - 0.6) * (1.0 - 0.4));
assert_float_eq($expected_l, $agg_l, 'aggregate maturity-derived controls L');

// Target chain still uses continuous base
$current_leg = ce_build_leg(5, 5, $agg_l, 0.0, true);
$target_leg = ce_finalize_leg_from_continuous(
    (float) $current_leg['continuous_L'],
    (float) $current_leg['continuous_I'],
    0.8,
    0.0,
    true
);
assert_eq(true, $target_leg['continuous_L'] < $current_leg['continuous_L'], 'planned CE reduces continuous L');

echo "All CE maturity autofill logic tests passed.\n";
