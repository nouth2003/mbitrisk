<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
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
$ce_cur_l = 0.5;
$ce_cur_i = 0.5;
$current = ce_build_leg($l0, $i0, $ce_cur_l, $ce_cur_i, true);

// A. No planned controls → target = current
$target_a = ce_build_target_leg_accumulated($l0, $i0, $ce_cur_l, $ce_cur_i, 0.0, 0.0, false);
assert_near($target_a['score'], $current['score'], 'A: no planned → target score = current');
assert_near($target_a['L'], $current['L'], 'A: no planned → target L = current');
assert_near($target_a['CE_total_L'], $ce_cur_l, 'A: CE_total_L = current');

// B. Planned stronger → target < current (increment large enough to snap L down)
$inc_b = 0.5;
$target_b = ce_build_target_leg_accumulated($l0, $i0, $ce_cur_l, $ce_cur_i, $inc_b, 0.0, true);
assert_true($target_b['score'] < $current['score'], 'B: stronger planned lowers target score');
assert_near($target_b['CE_total_L'], ce_resolve_target_axis_effectiveness($ce_cur_l, $inc_b, true), 'B: CE_total_L accumulated');

// C. Planned weaker (default) → target = current
$cur_rows = [['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5]];
$weak_rows = [['control_id' => 1, 'effectiveness_likelihood' => 0.3, 'effectiveness_impact' => 0.5]];
$inc_weak = ce_compute_incremental_axis_detail($cur_rows, $weak_rows, 'likelihood', false);
assert_near($inc_weak['incremental'], 0.0, 'C: weaker planned incremental L = 0');
assert_true($inc_weak['ignored_weaker'], 'C: weaker planned flagged ignored');
$target_c = ce_build_target_leg_accumulated(
    $l0,
    $i0,
    $ce_cur_l,
    $ce_cur_i,
    $inc_weak['incremental'],
    0.0,
    true,
    $inc_weak['ignored_weaker'],
    false
);
assert_near($target_c['score'], $current['score'], 'C: weaker planned → target = current');

// D. Planned weaker (degradation enabled) → target > current
ce_target_degradation_test_override(true);
$inc_deg = ce_compute_incremental_axis_detail($cur_rows, $weak_rows, 'likelihood', true);
assert_true($inc_deg['incremental'] < 0, 'D: negative incremental when degradation on');
$target_d = ce_build_target_leg_accumulated(
    $l0,
    $i0,
    $ce_cur_l,
    $ce_cur_i,
    $inc_deg['incremental'],
    0.0,
    true,
    false,
    false,
    true
);
assert_true($target_d['score'] > $current['score'], 'D: degradation raises target score');
assert_near($target_d['CE_total_L'], max(0.0, $ce_cur_l + $inc_deg['incremental']), 'D: additive CE_total_L');
ce_target_degradation_test_override(false);

// E. Multiple control stacking
$multi_cur = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.4, 'effectiveness_impact' => 0.0],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.3, 'effectiveness_impact' => 0.0],
];
$multi_plan = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.6, 'effectiveness_impact' => 0.0],
    ['control_id' => 3, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.0],
];
$agg_cur = ce_compute_aggregate_from_controls($multi_cur, 'likelihood');
$inc_multi = ce_compute_incremental_planned_aggregate($multi_cur, $multi_plan, 'likelihood');
$target_e = ce_build_target_leg_accumulated($l0, $i0, $agg_cur, 0.0, $inc_multi, 0.0, true);
$expected_ce = ce_resolve_target_axis_effectiveness($agg_cur, $inc_multi, true);
assert_near($target_e['CE_total_L'], $expected_ce, 'E: multi-control CE_total_L');
assert_true($target_e['score'] <= $current['score'] || $agg_cur < $ce_cur_l, 'E: stacking improves or matches');

// F. CE bounds (0–100%)
$target_f_high = ce_build_target_leg_accumulated($l0, $i0, 0.9, 0.9, 0.5, 0.5, true);
assert_true($target_f_high['CE_total_L'] <= 1.0 && $target_f_high['CE_total_L'] >= 0.0, 'F: CE_total_L in [0,1]');
assert_true($target_f_high['CE_total_I'] <= 1.0 && $target_f_high['CE_total_I'] >= 0.0, 'F: CE_total_I in [0,1]');
ce_target_degradation_test_override(true);
$target_f_low = ce_build_target_leg_accumulated($l0, $i0, 0.1, 0.1, -0.5, -0.5, true, false, false, true);
assert_true($target_f_low['CE_total_L'] >= 0.0, 'F: degraded CE_total_L clamped ≥ 0');
assert_true($target_f_low['CE_total_I'] >= 0.0, 'F: degraded CE_total_I clamped ≥ 0');
ce_target_degradation_test_override(null);

// Explain payload structure
$scores_stub = [
    'risk_id' => 1,
    'inherent' => ['L' => 4, 'I' => 5, 'score' => 20, 'score_display' => 20],
    'current' => ['L' => 2, 'I' => 3, 'score' => 6, 'score_display' => 6, 'CE_L' => 0.5, 'CE_I' => 0.5],
    'target' => [
        'L' => 2, 'I' => 3, 'score' => 6, 'score_display' => 6,
        'CE_total_L' => 0.5, 'CE_total_I' => 0.5,
        'CE_incremental_L' => 0.0, 'CE_incremental_I' => 0.0,
    ],
    'audit' => ['CE_current_L' => 0.5, 'CE_current_I' => 0.5, 'CE_incremental_L' => 0.0, 'CE_incremental_I' => 0.0],
];
$explain = ce_build_risk_calculation_explain($scores_stub);
assert_true(isset($explain['inherent']['summary']), 'Explain: inherent summary');
assert_true(isset($explain['planned']['delta_display']), 'Explain: planned delta');

echo "All target accumulation tests passed.\n";
