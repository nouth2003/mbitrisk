<?php

declare(strict_types=1);

/**
 * SSOT ΔR / ROI validation tests.
 *
 * Run: php tests/ce_delta_roi_test.php
 */

require_once dirname(__DIR__) . '/includes/ce_delta_roi.php';

function dr_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function dr_near(float $a, float $b, string $label, float $eps = 1e-6): void
{
    dr_assert(abs($a - $b) <= $eps, $label . " (got {$a}, expected {$b})");
}

// Single control — portfolio ΔR
$block = ce_delta_roi_from_legs(20.0, 6.0, 4.0, [
    'cost_current' => 10000.0,
    'cost_target' => 15000.0,
    'cost_planned' => 5000.0,
]);
dr_near((float) $block['delta_r_current'], 14.0, 'ΔR_current = inherent − current');
dr_near((float) $block['delta_r_target'], 16.0, 'ΔR_target = inherent − target');
dr_near((float) $block['delta_r_planned'], 2.0, 'ΔR_planned = current − target');
dr_assert((int) $block['current_vs_inherent'] === -14, 'legacy signed current_vs_inherent');
dr_near((float) $block['roi_current'], 14.0 / 10000.0, 'ROI_current = ΔR/cost');
dr_near((float) $block['roi_target'], 16.0 / 15000.0, 'ROI_target = ΔR/cost');

// Multiple / overlapping — snaps must be consistent inputs (caller snaps first)
$agg = ce_delta_roi_from_scores([
    'inherent' => ['score_display' => 25, 'score' => 25],
    'current' => ['score_display' => 12, 'score' => 12],
    'target' => ['score_display' => 6, 'score' => 6],
]);
dr_near((float) $agg['delta_r_current'], 13.0, 'multi: ΔR_current from score_display');
dr_near((float) $agg['delta_r_planned'], 6.0, 'multi: ΔR_planned');

// Zero cost
dr_assert(ce_delta_roi(5.0, 0.0) === INF, 'zero cost + positive ΔR → INF');
dr_assert(ce_delta_roi(0.0, 0.0) === 0.0, 'zero cost + zero ΔR → 0');
dr_near(ce_delta_roi(4.0, 2.0), 2.0, 'finite ROI');

// Marginal helpers
dr_near(ce_delta_r_marginal_existing(16.0, 12.0), 4.0, 'leave-one-out ΔR');
dr_near(ce_delta_r_marginal_add(12.0, 9.0), 3.0, 'add-candidate ΔR');

$row = ce_delta_roi_impact_row(4.0, 0.0, 'heuristic');
dr_assert($row['cost_heuristic'] === true, 'heuristic cost flagged');
dr_assert($row['roi'] === INF, 'heuristic zero cost ROI INF');

// Continuous + portfolio attribution (snap-mask scenario)
$shares = ce_delta_r_attribute_portfolio(9.0, [1992 => 5.0738, 1993 => 4.3073]);
dr_near(array_sum($shares), 9.0, 'attributed shares sum to portfolio ΔR', 1e-4);
dr_assert($shares[1992] > $shares[1993], 'larger continuous marginal gets larger share');
dr_near(ce_delta_leg_score_continuous(['continuous_L' => 3.75, 'continuous_I' => 3.75]), 14.0625, 'continuous score L×I');

echo "All ce_delta_roi tests passed.\n";
