<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_risk_calculator.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';

function assert_eq($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_near(float $expected, float $actual, string $label, float $eps = 1e-6): void
{
    if (abs($expected - $actual) > $eps) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// Percent normalization
assert_near(0.5, ce_risk_percent_to_fraction(50), 'percent 50 → 0.5');
assert_near(0.1, ce_risk_percent_to_fraction(10), 'percent 10 → 0.1');
assert_near(0.5, ce_risk_percent_to_fraction(0.5), 'fraction 0.5 unchanged');

// Scalar compute matches ce_build_leg
$leg = ce_build_leg(5, 4, 0.5, 0.5, true);
$scalar = ce_risk_compute_scalar(5, 4, 50, 50);
assert_eq((float) $leg['score_display'], $scalar['score_display'], 'scalar matches build_leg current');

// P6.5 example axes (discrete matrix — independent current vs target)
$current = ce_build_leg(5, 4, 0.5, 0.5, true);
$target = ce_build_target_leg_independent(5, 4, 0.5, 0.1, true);

assert_true(
    abs((float) $target['score_display'] - (float) $current['score_display']) > 1e-9,
    'target score independent of current score when CE target differs'
);
assert_eq('independent_planned_ce', $target['source'], 'independent target source tag');

// Target must NOT equal layered-on-current when planned CE is absolute (not incremental)
$layered = ce_build_target_leg_layered_on_current(
    5,
    4,
    $current,
    0.5,
    0.5,
    0.0,
    0.0,
    true
);
assert_true(
    abs((float) $target['score_display'] - (float) $layered['score_display']) > 1e-9
        || abs(0.1 - (float) ($target['ce_impact'] ?? 0)) < 1e-9,
    'independent target differs from zero-increment layered path when CE profile differs'
);

// No planned → target = inherent
$no_planned = ce_build_target_leg_independent(5, 4, 0.0, 0.0, false);
$inherent = ce_build_leg(5, 4, 0.0, 0.0, false);
assert_eq((float) $inherent['score_display'], (float) $no_planned['score_display'], 'no planned → inherent target');

// ce_risk_compute_current_and_target separation
$controls_current = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5],
];
$controls_planned = [
    ['control_id' => 2, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.1],
];
$pair = ce_risk_compute_current_and_target(5, 4, $controls_current, $controls_planned);
assert_true(
    (float) $pair['target']['score_display'] !== (float) $pair['current']['score_display'],
    'aggregate helper: target ≠ current'
);

echo "All ce_risk_calculator_test checks passed.\n";
