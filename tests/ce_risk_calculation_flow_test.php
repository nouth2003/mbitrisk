<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_risk_calculation_flow.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_near(float $a, float $b, string $label, float $eps = 0.01): void
{
    if (abs($a - $b) > $eps) {
        fwrite(STDERR, "FAIL {$label} (got {$a}, expected {$b})\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

require_once dirname(__DIR__) . '/includes/ce_risk_mode.php';
ce_risk_mode_test_override(CE_RISK_MODE_DE_CE);

// Per-control from spec (percent inputs) — DE_CE mode
assert_near(ce_risk_calc_per_control_effect_from_percent(50, 60), 0.30, 'Control A Eff_L');
assert_near(ce_risk_calc_per_control_effect_from_percent(70, 40), 0.28, 'Control A Eff_I');
assert_near(ce_risk_calc_per_control_effect_from_percent(40, 50), 0.20, 'Control B Eff_L');
assert_near(ce_risk_calc_per_control_effect_from_percent(60, 50), 0.30, 'Control B Eff_I');

$total_l = ce_risk_calc_complementary_aggregate([0.30, 0.20]);
$total_i = ce_risk_calc_complementary_aggregate([0.28, 0.30]);
assert_near($total_l, 0.44, 'Total_Eff_L');
assert_near($total_i, 0.496, 'Total_Eff_I');

assert_near(ce_risk_calc_adjusted_continuous_level(4.0, $total_l), 2.24, 'L_current');
assert_near(ce_risk_calc_adjusted_continuous_level(4.0, $total_i), 2.016, 'I_current');

ce_risk_mode_test_override(CE_RISK_MODE_CE_ONLY);
assert_near(ce_risk_calc_per_control_effect_from_percent(50, 60), 0.6, 'CE_ONLY Control A Eff_L');

// DE=0 → Eff = CE
assert_near(ce_risk_calc_per_control_effect(0.0, 0.75), 0.75, 'DE zero passthrough');
assert_near(ce_risk_calc_complementary_aggregate([0.75]), 0.75, 'single control aggregate');

// Stacking: current 44% + new 10% effective control
$stacked = ce_risk_calc_stack_effectiveness(0.44, [0.10]);
assert_near($stacked, 1.0 - (1.0 - 0.44) * (1.0 - 0.10), 'residual Total_Eff stack');

// Aggregate accumulation alias
assert_near(ce_accumulate_axis_effectiveness(0.5, 0.2), 0.6, 'accumulate_axis 50%+20%');

// Incremental planned: same CE as current → zero increment
$cur_rows = [['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5, 'status' => 'current']];
$plan_rows = [['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5, 'status' => 'planned']];
assert_near(ce_risk_calc_incremental_planned_aggregate($cur_rows, $plan_rows, 'likelihood'), 0.0, 'incremental L zero when planned equals current');

// Full stages without DB rows (manual effects)
$stages = ce_risk_calc_continuous_stages(4.0, 4.0, [], []);
assert_near($stages['current_L'], 4.0, 'no controls → current L = inherent');
assert_near($stages['residual_L'], 4.0, 'no planned → residual L = inherent');

echo "All risk calculation flow tests passed.\n";
