<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Single source of truth for ΔR (risk reduction) and ROI.
 *
 * Conventions (Phase 3 / audit SSOT):
 *   ΔR = Risk_before − Risk_after   (positive = risk reduced)
 *   ROI = ΔR / Cost                 (INF when cost≈0 and ΔR>0; 0 when both ≈0)
 *
 * Risk scores MUST be snapped L×I display scores from the engine
 * (score_display / score after ce_build_leg / get_risk_scores), never raw CE fractions.
 *
 * Signed score movement (after − before) is retained only for UI colouring via
 * ce_delta_score_change(); do not use it as ROI numerator.
 */

const CE_DELTA_ROI_EPS = 1e-9;

/**
 * Extract a snapped risk score from a leg or scalar.
 *
 * @param array<string, mixed>|float|int|null $leg
 */
function ce_delta_leg_score($leg): float
{
    if (is_array($leg)) {
        return (float) ($leg['score_display'] ?? $leg['score'] ?? 0);
    }
    if ($leg === null) {
        return 0.0;
    }

    return (float) $leg;
}

/**
 * Pre-snap continuous score = continuous_L × continuous_I (falls back to snapped).
 *
 * @param array<string, mixed>|float|int|null $leg
 */
function ce_delta_leg_score_continuous($leg): float
{
    if (!is_array($leg)) {
        return ce_delta_leg_score($leg);
    }
    if (isset($leg['continuous_L'], $leg['continuous_I'])) {
        return round((float) $leg['continuous_L'] * (float) $leg['continuous_I'], 6);
    }
    if (isset($leg['L1_raw'], $leg['I1_raw'])) {
        return round((float) $leg['L1_raw'] * (float) $leg['I1_raw'], 6);
    }

    return ce_delta_leg_score($leg);
}

/**
 * Proportionally attribute portfolio ΔR by continuous marginal shares.
 * Sum of returned shares equals $portfolio_delta_r (within rounding).
 *
 * @param array<int, float> $continuous_marginals control_id => continuous ΔR (≥0)
 * @return array<int, float> control_id => attributed snapped portfolio ΔR
 */
function ce_delta_r_attribute_portfolio(float $portfolio_delta_r, array $continuous_marginals): array
{
    $portfolio_delta_r = round($portfolio_delta_r, 4);
    $positive = [];
    $sum = 0.0;
    foreach ($continuous_marginals as $cid => $v) {
        $v = max(0.0, (float) $v);
        if ($v <= CE_DELTA_ROI_EPS) {
            $positive[(int) $cid] = 0.0;
            continue;
        }
        $positive[(int) $cid] = $v;
        $sum += $v;
    }
    if ($sum <= CE_DELTA_ROI_EPS || $portfolio_delta_r <= CE_DELTA_ROI_EPS) {
        $out = [];
        foreach ($positive as $cid => $_) {
            $out[$cid] = 0.0;
        }

        return $out;
    }

    $out = [];
    $assigned = 0.0;
    $ids = array_keys($positive);
    $last = count($ids) - 1;
    foreach ($ids as $i => $cid) {
        if ($i === $last) {
            $out[$cid] = round($portfolio_delta_r - $assigned, 4);
        } else {
            $share = round($portfolio_delta_r * ($positive[$cid] / $sum), 4);
            $out[$cid] = $share;
            $assigned += $share;
        }
    }

    return $out;
}

/**
 * Canonical ΔR: Risk_before − Risk_after (positive = reduction).
 */
function ce_delta_r(float $risk_before, float $risk_after): float
{
    return round($risk_before - $risk_after, 4);
}

/**
 * Signed score change for UI (after − before). Negative means risk went down.
 */
function ce_delta_score_change(float $risk_before, float $risk_after): float
{
    return round($risk_after - $risk_before, 4);
}

/**
 * ROI = ΔR / cost.
 * Returns INF when cost ≈ 0 and ΔR > 0; 0 when cost ≈ 0 and ΔR ≤ 0.
 */
function ce_delta_roi(float $delta_r, float $cost): float
{
    $cost = max(0.0, $cost);
    if ($cost <= CE_DELTA_ROI_EPS) {
        return $delta_r > CE_DELTA_ROI_EPS ? INF : 0.0;
    }

    return $delta_r / $cost;
}

/**
 * Portfolio ΔR / ROI block from inherent / current / target legs.
 *
 * @param array<string, mixed>|float|int $inherent
 * @param array<string, mixed>|float|int $current
 * @param array<string, mixed>|float|int $target
 * @param array{
 *   cost_current?: float|null,
 *   cost_target?: float|null,
 *   cost_planned?: float|null
 * } $costs Optional aggregated costs (same currency unit).
 * @return array<string, mixed>
 */
function ce_delta_roi_from_legs($inherent, $current, $target, array $costs = []): array
{
    $inh = ce_delta_leg_score($inherent);
    $cur = ce_delta_leg_score($current);
    $tgt = ce_delta_leg_score($target);

    $delta_r_current = ce_delta_r($inh, $cur);
    $delta_r_target = ce_delta_r($inh, $tgt);
    $delta_r_planned = ce_delta_r($cur, $tgt);

    $cost_current = isset($costs['cost_current']) && $costs['cost_current'] !== null
        ? max(0.0, (float) $costs['cost_current'])
        : null;
    $cost_target = isset($costs['cost_target']) && $costs['cost_target'] !== null
        ? max(0.0, (float) $costs['cost_target'])
        : null;
    $cost_planned = isset($costs['cost_planned']) && $costs['cost_planned'] !== null
        ? max(0.0, (float) $costs['cost_planned'])
        : null;

    $out = [
        'formula' => 'ΔR = Risk_before − Risk_after (snapped score_display)',
        'score_unit' => 'snapped_lxi_1_25',
        'inherent_score' => round($inh, 4),
        'current_score' => round($cur, 4),
        'target_score' => round($tgt, 4),
        // Canonical reduction (positive = better)
        'delta_r_current' => $delta_r_current,
        'delta_r_target' => $delta_r_target,
        'delta_r_planned' => $delta_r_planned,
        // Legacy signed movement (after − before) for UI badges
        'current_vs_inherent' => (int) round(ce_delta_score_change($inh, $cur)),
        'target_vs_current' => (int) round(ce_delta_score_change($cur, $tgt)),
        'target_vs_inherent' => (int) round(ce_delta_score_change($inh, $tgt)),
    ];

    if ($cost_current !== null) {
        $out['cost_current'] = round($cost_current, 2);
        $out['roi_current'] = ce_delta_roi($delta_r_current, $cost_current);
        $out['roi_current_finite'] = is_finite((float) $out['roi_current'])
            ? round((float) $out['roi_current'], 6)
            : null;
    }
    if ($cost_target !== null) {
        $out['cost_target'] = round($cost_target, 2);
        $out['roi_target'] = ce_delta_roi($delta_r_target, $cost_target);
        $out['roi_target_finite'] = is_finite((float) $out['roi_target'])
            ? round((float) $out['roi_target'], 6)
            : null;
    }
    if ($cost_planned !== null) {
        $out['cost_planned'] = round($cost_planned, 2);
        $out['roi_planned'] = ce_delta_roi($delta_r_planned, $cost_planned);
        $out['roi_planned_finite'] = is_finite((float) $out['roi_planned'])
            ? round((float) $out['roi_planned'], 6)
            : null;
    }

    return $out;
}

/**
 * Build portfolio ΔR/ROI from a get_risk_scores() payload.
 *
 * @param array<string, mixed> $scores
 * @param array<string, float|null> $costs
 * @return array<string, mixed>
 */
function ce_delta_roi_from_scores(array $scores, array $costs = []): array
{
    return ce_delta_roi_from_legs(
        $scores['inherent'] ?? 0,
        $scores['current'] ?? 0,
        $scores['target'] ?? 0,
        $costs
    );
}

/**
 * Marginal ΔR of an existing control via leave-one-out:
 * ΔR_i = R(S \\ {i}) − R(S).
 */
function ce_delta_r_marginal_existing(float $r_without, float $r_with): float
{
    return ce_delta_r($r_without, $r_with);
}

/**
 * Marginal ΔR of adding a candidate:
 * ΔR = R_current − R_with_new.
 */
function ce_delta_r_marginal_add(float $r_current, float $r_with_new): float
{
    return ce_delta_r($r_current, $r_with_new);
}

/**
 * @return array{delta_r: float, cost: float, roi: float, cost_source: string, cost_heuristic: bool}
 */
function ce_delta_roi_impact_row(float $delta_r, float $cost, string $cost_source = 'explicit'): array
{
    $cost = max(0.0, $cost);
    $heuristic = $cost_source === 'heuristic';

    return [
        'delta_r' => round($delta_r, 4),
        'cost' => round($cost, 2),
        'roi' => ce_delta_roi($delta_r, $cost),
        'cost_source' => $cost_source,
        'cost_heuristic' => $heuristic,
    ];
}
