<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';

function assert_eq($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// Bucket mapping
assert_eq(1, ce_map_continuous_to_discrete(1.0), 'bucket 1.0');
assert_eq(2, ce_map_continuous_to_discrete(2.0), 'bucket 2.0');
assert_eq(5, ce_map_continuous_to_discrete(5.0), 'bucket 5.0');

// No controls: current = inherent
$inherent = ce_build_leg(4, 5, 0, 0, false);
$current = ce_build_leg(4, 5, 0, 0, true);
assert_eq($inherent['L'], $current['L'], 'no CE current L');
assert_eq($inherent['I'], $current['I'], 'no CE current I');

// 100% effective on L only
$fullL = ce_build_leg(5, 5, 1.0, 0.0, true);
assert_eq(1, $fullL['L'], '100% CE L maps to 1');

// Aggregation: two 50% -> 75% total (control-level rows only)
$controls = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0],
];
assert_eq(0.75, ce_compute_aggregate_from_controls($controls, 'likelihood'), 'aggregate two 50%');
assert_eq(0.75, ce_aggregate_effectiveness($controls, 'likelihood'), 'aggregate alias');

// Control model (Option 2): CE = 1 - (1 - DE) * (1 - OCE)
$ce = ce_compute_control_effectiveness(0.0, 0.2, 0.3);
assert_eq(0.2, $ce['likelihood'], 'DE=0 => CE_L=OCE_L');
assert_eq(0.3, $ce['impact'], 'DE=0 => CE_I=OCE_I');
$ce = ce_compute_control_effectiveness(0.4, 0.0, 0.0);
assert_eq(0.4, $ce['likelihood'], 'OCE=0 => CE_L=DE');
assert_eq(0.4, $ce['impact'], 'OCE=0 => CE_I=DE');
$ce = ce_compute_control_effectiveness(1.0, 1.0, 1.0);
assert_eq(1.0, $ce['likelihood'], 'DE=1 and OCE=1 => CE_L=1');
assert_eq(1.0, $ce['impact'], 'DE=1 and OCE=1 => CE_I=1');

// Aggregation still uses CE only; DE affects CE at input-layer only.
$controls_de = [
    ['control_id' => 1, 'design_effectiveness' => 0.5, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0],
    ['control_id' => 2, 'design_effectiveness' => 0.5, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0],
];
assert_eq(0.9375, ce_compute_aggregate_from_controls($controls_de, 'likelihood'), 'aggregate computed CE with DE+OCE');

// ID mapping (Phase 5: identity only)
assert_eq(718, get_internal_risk_id(718), 'display id unchanged');
assert_eq(1718, get_internal_risk_id(1718), 'no legacy offset subtraction');
assert_eq(718, get_display_risk_id(718), 'internal to display');

// Rows without control_id are ignored
$invalid = [
    ['control_id' => null, 'effectiveness_likelihood' => 1.0, 'effectiveness_impact' => 1.0],
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0],
];
assert_eq(0.5, ce_compute_aggregate_from_controls($invalid, 'likelihood'), 'ignore null control_id row');

// One control 50% -> CE_total = 0.5
$one = [['control_id' => 10, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5]];
assert_eq(0.5, ce_compute_aggregate_from_controls($one, 'likelihood'), 'single control 50% L');

// Clamp
$clamped = ce_clamp_effectiveness_values(1.5, -0.2);
assert_eq(1.0, $clamped['el'], 'clamp el max');
assert_eq(0.0, $clamped['ei'], 'clamp ei min');

// Score = L * I
assert_eq(20.0, ce_score_from_discrete(4, 5), 'raw score 4x5');

// L0=4, I0=5, CE=0.3 → L=3, I=4, score=12, level=Cao
$ce30 = ce_build_leg(4, 5, 0.3, 0.3, true);
assert_eq(3, $ce30['L'], 'CE 0.3 current L');
assert_eq(4, $ce30['I'], 'CE 0.3 current I');
assert_eq(12.0, $ce30['score'], 'CE 0.3 current score');
if (!function_exists('riskLevel')) {
    require_once dirname(__DIR__) . '/includes/risk_calculation.php';
}
assert_eq('Cao', riskLevel(12.0), 'CE 0.3 level Cao');

// CE accumulation: 0.5 + 0.1 incremental → 0.55
assert_eq(0.55, ce_accumulate_axis_effectiveness(0.5, 0.1), 'accumulate 50% + 10% incremental');
assert_eq(0.5, ce_resolve_target_axis_effectiveness(0.5, 0.0, false), 'no planned → current CE');

// No planned increment → target matches current (L0=4, I0=5, CE 50%/50%)
$current_50 = ce_build_leg(4, 5, 0.5, 0.5, true);
$target_no_incr = ce_build_target_leg_accumulated(4, 5, 0.5, 0.5, 0.0, 0.0, true);
assert_eq($current_50['L'], $target_no_incr['L'], 'target L equals current when no increment');
assert_eq($current_50['I'], $target_no_incr['I'], 'target I equals current when no increment');
assert_eq($current_50['score'], $target_no_incr['score'], 'target score equals current when no increment');

// Incremental planned improves mitigation → lower target score (large enough to snap L down)
$target_improved = ce_build_target_leg_accumulated(4, 5, 0.5, 0.5, 0.5, 0.0, true);
assert_eq(true, $target_improved['score'] < $current_50['score'], 'incremental CE lowers target score');
assert_eq(0.75, $target_improved['CE_total_L'], 'CE_total_L = accumulate(0.5, 0.5)');
assert_eq(1, $target_improved['L'], 'incremental CE snaps L to 1');

try {
    ce_target_risk_column();
    echo "OK ce_target_risk_column (target_risk exists)\n";
} catch (RuntimeException $e) {
    fwrite(STDERR, "SKIP/WARN ce_target_risk_column: " . $e->getMessage() . "\n");
}

echo "All CE logic tests passed.\n";
