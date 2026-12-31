<?php

declare(strict_types=1);

/**
 * P6.5b — risk recalc from controls tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_recalc_test.php
 */

require_once dirname(__DIR__) . '/includes/ce_risk_calculator.php';
require_once dirname(__DIR__) . '/includes/ce_compute_ce.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';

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

assert_true(function_exists('ce_recalculate_risk_from_controls'), 'ce_recalculate_risk_from_controls exists');
assert_true(function_exists('ce_risk_load_controls_for_scoring'), 'ce_risk_load_controls_for_scoring exists');

$one = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5],
];
$agg_one = ce_risk_aggregate_controls($one);
assert_near(0.5, $agg_one['l'], 'single control CE L');
assert_near(0.5, $agg_one['i'], 'single control CE I');

$two = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0],
];
$agg_two = ce_risk_aggregate_controls($two);
assert_near(0.75, $agg_two['l'], 'two 50% controls aggregate L');

$empty = ce_recalculate_risk_from_controls(0);
assert_true(empty($empty['ok']), 'invalid internal id rejected');

$leg = ce_build_leg(5, 4, 0.5, 0.5, true);
$scalar = ce_risk_compute_scalar(5, 4, 50, 50);
assert_true((float) $leg['score_display'] === $scalar['score_display'], 'scalar risk matches build_leg after CE');

echo "All ce_risk_recalc_test checks passed.\n";
