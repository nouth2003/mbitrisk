<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
require_once dirname(__DIR__) . '/includes/ce_risk_calculation_flow.php';
require_once dirname(__DIR__) . '/includes/ce_risk_trace.php';
require_once dirname(__DIR__) . '/includes/ce_target_policy.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_near(float $a, float $b, string $label, float $eps = 0.001): void
{
    if (abs($a - $b) > $eps) {
        fwrite(STDERR, "FAIL {$label} (got {$a}, expected {$b})\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

ce_target_degradation_test_override(false);

$l0 = 4;
$i0 = 5;
$inherent = ce_build_leg($l0, $i0, 0.0, 0.0, false);

// CASE 1: No controls → current = inherent
$current_1 = ce_build_leg($l0, $i0, 0.0, 0.0, false);
assert_near($current_1['score'], $inherent['score'], 'CASE 1: no controls → current = inherent');

$target_1 = ce_build_target_leg_layered_on_current($l0, $i0, $current_1, 0.0, 0.0, 0.0, 0.0, false);
assert_near($target_1['score'], $current_1['score'], 'CASE 1: no planned → target = current');

// CASE 2: Only current controls → target = current (no planned rows)
$ce_cur = 0.4;
$current_2 = ce_build_leg($l0, $i0, $ce_cur, $ce_cur, true);
$target_2 = ce_build_target_leg_layered_on_current($l0, $i0, $current_2, $ce_cur, $ce_cur, 0.0, 0.0, false);
assert_near($target_2['score'], $current_2['score'], 'CASE 2: only current → target = current');

// CASE 3: Add target control → target < current
$inc_3 = 0.25;
$target_3 = ce_build_target_leg_layered_on_current($l0, $i0, $current_2, $ce_cur, $ce_cur, $inc_3, 0.0, true);
assert_true($target_3['score'] < $current_2['score'], 'CASE 3: planned control lowers target score');
assert_true($target_3['source'] === 'layered_lifecycle_on_current', 'CASE 3: layered lifecycle source');

// CASE 4: Layered stack uses L_current as base (continuous)
$cur_cont = (float) $current_2['continuous_L'];
$expected_cont = $cur_cont * (1.0 - $inc_3);
assert_near((float) $target_3['continuous_L'], $expected_cont, 'CASE 4: L_target = L_current × (1 − CE_incr)');

// CASE 5: risk_trace structure for explain engine
$trace = ce_build_risk_trace(
    $inherent,
    [['control_id' => 1, 'effectiveness_likelihood' => 40, 'effectiveness_impact' => 40, 'control_name' => 'C1']],
    [['control_id' => 2, 'effectiveness_likelihood' => 20, 'effectiveness_impact' => 20, 'control_name' => 'T1']],
    $current_2,
    $target_3,
    ['CE_current_L' => $ce_cur, 'CE_current_I' => $ce_cur, 'CE_incremental_L' => $inc_3, 'CE_incremental_I' => 0.0]
);
assert_true(isset($trace['inherent']['L']), 'CASE 5: risk_trace inherent');
assert_true(isset($trace['current']['controls']) && $trace['current']['controls'] !== [], 'CASE 5: risk_trace current controls');
assert_true(isset($trace['target']['controls']) && $trace['target']['controls'] !== [], 'CASE 5: risk_trace target controls');
assert_true(($trace['model'] ?? '') === 'layered_3d_lifecycle', 'CASE 5: risk_trace model');

// CASE 6: Multiple controls — multiplicative complementary aggregate
$multi_cur = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.4, 'effectiveness_impact' => 0.0],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.3, 'effectiveness_impact' => 0.0],
];
$multi_plan = [
    ['control_id' => 3, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.0],
];
$agg_cur = ce_compute_aggregate_from_controls($multi_cur, 'likelihood');
$current_6 = ce_build_leg($l0, $i0, $agg_cur, 0.0, true);
$inc_6 = ce_compute_incremental_planned_aggregate($multi_cur, $multi_plan, 'likelihood');
$target_6 = ce_build_target_leg_layered_on_current($l0, $i0, $current_6, $agg_cur, 0.0, $inc_6, 0.0, true);
assert_true($target_6['score'] <= $current_6['score'], 'CASE 6: multi-control stacking improves or matches');

// applyControls helper
$applied = ce_risk_calc_apply_controls_to_level((float) $l0, $multi_cur, 'likelihood', 'current');
assert_near($applied, (float) $current_6['continuous_L'], 'CASE 6: applyControls matches current continuous L');

echo "All ce_risk_lifecycle_test checks passed.\n";
