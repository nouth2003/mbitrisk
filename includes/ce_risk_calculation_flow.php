<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/risk_calculation.php';
require_once __DIR__ . '/ce_de_ce_relationship.php';

/**
 * Canonical risk calculation: Inherent → Current → Target (Phase 3).
 *
 * Stages:
 * 1. Per control: scoring CE = OCE (Design Effectiveness is informational only).
 * 2. Aggregate: Total_CE = 1 − Π(1 − CE_i) per axis (complementary / independent controls).
 * 3. Current: L = L₀×(1−CE_L_current), I = I₀×(1−CE_I_current) on continuous 1–5 scale.
 * 4. Target (independent / planned-only): L = L₀×(1−CE_L_target), I = I₀×(1−CE_I_target)
 *    where CE_*_target = aggregate(planned OCE). No Current mix. No DE.
 * 5. Score: L×I (discrete legs after optional bucket map in ce_risk_scoring.php).
 *
 * @see docs/risk-management/CE_RISK_CALCULATION_FLOW.md
 */

/**
 * Per-control effective fraction for one dimension (DE, CE as 0–1 fractions).
 */
function ce_risk_calc_per_control_effect(float $de_fraction, float $ce_fraction): float
{
    return ce_risk_calculate_effectiveness_fraction($de_fraction, $ce_fraction);
}

/**
 * Per-control effect from stored percents (0–100 or 0–1).
 *
 * @param mixed $de_percent
 * @param mixed $ce_percent
 */
function ce_risk_calc_per_control_effect_from_percent($de_percent, $ce_percent): float
{
    $de = ce_risk_calc_percent_to_fraction($de_percent);
    $ce = ce_risk_calc_percent_to_fraction($ce_percent);

    return ce_risk_calc_per_control_effect($de, $ce);
}

/**
 * @param mixed $value
 */
function ce_risk_calc_percent_to_fraction($value): float
{
    if ($value === null || $value === '') {
        return 0.0;
    }
    $v = (float) $value;
    if ($v > 1.0) {
        return max(0.0, min(1.0, $v / 100.0));
    }

    return max(0.0, min(1.0, $v));
}

/**
 * Complementary aggregation: Total_Eff = 1 − Π(1 − Eff_i), capped at 1.
 *
 * @param array<int, float> $per_control_effects Fractions 0–1
 */
function ce_risk_calc_complementary_aggregate(array $per_control_effects): float
{
    if ($per_control_effects === []) {
        return 0.0;
    }

    $product = 1.0;
    foreach ($per_control_effects as $eff) {
        $eff = max(0.0, min(1.0, (float) $eff));
        $product *= (1.0 - $eff);
    }

    return max(0.0, min(1.0, 1.0 - $product));
}

/**
 * Apply total effectiveness to inherent continuous level: L = L₀×(1 − Total_Eff).
 */
function ce_risk_calc_adjusted_continuous_level(float $inherent_level, float $total_effectiveness): float
{
    $inherent_level = max(0.0, $inherent_level);
    $total_effectiveness = max(0.0, min(1.0, $total_effectiveness));

    return max(0.0, $inherent_level * (1.0 - $total_effectiveness));
}

/**
 * Layered defense: apply per-control effectiveness multiplicatively on a continuous base.
 *
 * result = base × Π(1 − effectiveness_i)
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_risk_calc_apply_controls_to_level(float $base, array $controls, string $dimension, string $status = 'current'): float
{
    $base = max(0.0, $base);
    if ($controls === []) {
        return $base;
    }

    $effects = ce_risk_calc_per_control_effects_from_rows($controls, $dimension, $status);
    if ($effects === []) {
        return $base;
    }

    $aggregate = ce_risk_calc_complementary_aggregate($effects);

    return ce_risk_calc_adjusted_continuous_level($base, $aggregate);
}

/**
 * Target continuous level stacked on current (layered 3D lifecycle).
 *
 * Positive planned CE: L_target = L_current × (1 − CE_incremental).
 * Degradation (negative incremental): L_target = L₀ × (1 − CE_resolved) to preserve monotonic semantics.
 *
 * @return array{continuous: float, incremental_ce: float, used_layered_stack: bool}
 */
function ce_risk_calc_target_continuous_from_current(
    float $l0,
    float $current_continuous,
    float $ce_current,
    float $incremental_ce,
    bool $has_planned,
    ?bool $allow_degradation = null
): array {
    $l0 = max(1.0, min(5.0, $l0));
    $current_continuous = max(0.0, $current_continuous);
    $ce_current = max(0.0, min(1.0, $ce_current));
    $incremental_ce = max(-1.0, min(1.0, $incremental_ce));

    if (!$has_planned || abs($incremental_ce) < 1e-9) {
        return [
            'continuous' => $current_continuous,
            'incremental_ce' => 0.0,
            'used_layered_stack' => false,
        ];
    }

    $allow_degradation = $allow_degradation ?? ce_target_degradation_allowed();

    if ($incremental_ce < -1e-9 && $allow_degradation) {
        $ce_resolved = ce_resolve_target_axis_effectiveness($ce_current, $incremental_ce, true, true);

        return [
            'continuous' => ce_risk_calc_adjusted_continuous_level($l0, $ce_resolved),
            'incremental_ce' => $incremental_ce,
            'used_layered_stack' => false,
        ];
    }

    $incr = max(0.0, min(1.0, $incremental_ce));

    return [
        'continuous' => $current_continuous * (1.0 - $incr),
        'incremental_ce' => $incr,
        'used_layered_stack' => true,
    ];
}

/**
 * Stack additional control effects on top of current total effectiveness.
 *
 * Total_Eff_residual = 1 − (1 − Total_Eff_current) × Π(1 − Eff_new_i)
 *
 * @param array<int, float> $additional_per_control_effects
 */
function ce_risk_calc_stack_effectiveness(float $current_total_effectiveness, array $additional_per_control_effects): float
{
    $remaining = 1.0 - max(0.0, min(1.0, $current_total_effectiveness));
    foreach ($additional_per_control_effects as $eff) {
        $remaining *= (1.0 - max(0.0, min(1.0, (float) $eff)));
    }

    return max(0.0, min(1.0, 1.0 - $remaining));
}

/**
 * Accumulate incremental planned CE onto current axis total (complementary model).
 *
 * CE_target = 1 − (1 − CE_current) × (1 − CE_incremental_planned)
 */
function ce_accumulate_axis_effectiveness(float $current_ce, float $incremental_ce): float
{
    return ce_risk_calc_stack_effectiveness(
        max(0.0, min(1.0, $current_ce)),
        [max(0.0, min(1.0, $incremental_ce))]
    );
}

/**
 * Target-axis CE: no planned rows → current only; else accumulate incremental (or additive degradation).
 */
function ce_resolve_target_axis_effectiveness(
    float $current_ce,
    float $incremental_planned_ce,
    bool $has_planned,
    ?bool $allow_degradation = null
): float {
    $current_ce = max(0.0, min(1.0, $current_ce));
    if (!$has_planned) {
        return $current_ce;
    }

    $incremental_planned_ce = max(-1.0, min(1.0, $incremental_planned_ce));

    if ($incremental_planned_ce < -1e-9) {
        return max(0.0, min(1.0, $current_ce + $incremental_planned_ce));
    }

    if ($incremental_planned_ce <= 1e-9) {
        return $current_ce;
    }

    return ce_accumulate_axis_effectiveness($current_ce, $incremental_planned_ce);
}

/**
 * Per-axis incremental planned CE detail (improvements, new controls; optional degradation).
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array{incremental: float, ignored_weaker: bool, raw_signed_sum: float, positive_complementary: float}
 */
function ce_risk_calc_incremental_axis_detail(
    array $current_controls,
    array $planned_controls,
    string $dimension,
    ?bool $allow_degradation = null
): array {
    if (!function_exists('ce_target_degradation_allowed')) {
        require_once __DIR__ . '/ce_target_policy.php';
    }
    $allow_degradation = $allow_degradation ?? ce_target_degradation_allowed();

    $current_by_id = [];
    foreach ($current_controls as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $current_by_id[$cid] = $row;
        }
    }

    $deltas = [];
    $positive_effects = [];
    $ignored_weaker = false;

    foreach ($planned_controls as $planned) {
        $cid = (int) ($planned['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $planned_effs = ce_risk_calc_per_control_effects_from_rows([$planned], $dimension, 'planned');
        $planned_eff = (float) ($planned_effs[0] ?? 0.0);
        if (isset($current_by_id[$cid])) {
            $cur_effs = ce_risk_calc_per_control_effects_from_rows([$current_by_id[$cid]], $dimension, 'current');
            $cur_eff = (float) ($cur_effs[0] ?? 0.0);
            $delta = $planned_eff - $cur_eff;
            if ($delta < -1e-9 && !$allow_degradation) {
                $ignored_weaker = true;
                $delta = 0.0;
            }
        } else {
            $delta = $planned_eff;
        }
        $deltas[] = $delta;
        if ($delta > 1e-9) {
            $positive_effects[] = $delta;
        }
    }

    $positive_complementary = ce_risk_calc_complementary_aggregate($positive_effects);
    $raw_signed_sum = max(-1.0, min(1.0, array_sum($deltas)));

    if ($allow_degradation && $raw_signed_sum < -1e-9) {
        $incremental = $raw_signed_sum;
    } else {
        $incremental = $positive_complementary;
    }

    return [
        'incremental' => $incremental,
        'ignored_weaker' => $ignored_weaker,
        'raw_signed_sum' => $raw_signed_sum,
        'positive_complementary' => $positive_complementary,
    ];
}

/**
 * Incremental planned effectiveness per axis (scalar for target accumulation).
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 */
function ce_risk_calc_incremental_planned_aggregate(
    array $current_controls,
    array $planned_controls,
    string $dimension,
    ?bool $allow_degradation = null
): float {
    return ce_risk_calc_incremental_axis_detail($current_controls, $planned_controls, $dimension, $allow_degradation)['incremental'];
}

/**
 * Risk score from discrete likelihood and impact (L × I, 1–25 on 5×5 grid).
 */
function ce_risk_calc_score_from_discrete(int $likelihood, int $impact): float
{
    return calculateRisk($likelihood, $impact);
}

/**
 * Collect per-control effective fractions from scoring control rows (uses DE×CE rules).
 *
 * @param array<int, array<string, mixed>> $controls
 * @return array<int, float>
 */
function ce_risk_calc_per_control_effects_from_rows(array $controls, string $dimension, string $status = 'current'): array
{
    if (!function_exists('ce_de_ce_row_effective_for_scoring')) {
        require_once __DIR__ . '/ce_de_ce_relationship.php';
    }

    $out = [];
    foreach ($controls as $control) {
        if (empty($control['control_id']) || (int) $control['control_id'] <= 0) {
            continue;
        }
        $row = $control;
        if (!isset($row['status'])) {
            $row['status'] = $status;
        }
        $out[] = ce_de_ce_row_effective_for_scoring($row, $dimension, $status);
    }

    return $out;
}

/**
 * Total_Eff for a set of controls on one axis (complementary product model).
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_risk_calc_total_effectiveness_from_controls(array $controls, string $dimension, string $status = 'current'): float
{
    $effects = ce_risk_calc_per_control_effects_from_rows($controls, $dimension, $status);

    return ce_risk_calc_complementary_aggregate($effects);
}

/**
 * Full continuous legs: inherent L₀/I₀, Current (current OCE), Target (planned OCE only).
 *
 * Phase 3: Target does not stack incremental planned on Current.
 * Empty planned → residual mirrors Current.
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array{
 *   inherent_L: float,
 *   inherent_I: float,
 *   total_eff_l_current: float,
 *   total_eff_i_current: float,
 *   current_L: float,
 *   current_I: float,
 *   total_eff_l_residual: float,
 *   total_eff_i_residual: float,
 *   residual_L: float,
 *   residual_I: float,
 *   target_stack_l: array{continuous: float, incremental_ce: float, used_layered_stack: bool},
 *   target_stack_i: array{continuous: float, incremental_ce: float, used_layered_stack: bool}
 * }
 */
function ce_risk_calc_continuous_stages(
    float $inherent_likelihood,
    float $inherent_impact,
    array $current_controls = [],
    array $planned_controls = []
): array {
    $l0 = max(1.0, min(5.0, $inherent_likelihood));
    $i0 = max(1.0, min(5.0, $inherent_impact));

    $eff_l_cur = ce_risk_calc_total_effectiveness_from_controls($current_controls, 'likelihood', 'current');
    $eff_i_cur = ce_risk_calc_total_effectiveness_from_controls($current_controls, 'impact', 'current');

    $l_current = ce_risk_calc_adjusted_continuous_level($l0, $eff_l_cur);
    $i_current = ce_risk_calc_adjusted_continuous_level($i0, $eff_i_cur);

    $has_planned = $planned_controls !== [];
    $eff_l_tgt = $has_planned
        ? ce_risk_calc_total_effectiveness_from_controls($planned_controls, 'likelihood', 'planned')
        : $eff_l_cur;
    $eff_i_tgt = $has_planned
        ? ce_risk_calc_total_effectiveness_from_controls($planned_controls, 'impact', 'planned')
        : $eff_i_cur;

    $l_target = $has_planned
        ? ce_risk_calc_adjusted_continuous_level($l0, $eff_l_tgt)
        : $l_current;
    $i_target = $has_planned
        ? ce_risk_calc_adjusted_continuous_level($i0, $eff_i_tgt)
        : $i_current;

    return [
        'inherent_L' => $l0,
        'inherent_I' => $i0,
        'total_eff_l_current' => $eff_l_cur,
        'total_eff_i_current' => $eff_i_cur,
        'current_L' => $l_current,
        'current_I' => $i_current,
        'total_eff_l_residual' => $eff_l_tgt,
        'total_eff_i_residual' => $eff_i_tgt,
        'residual_L' => $l_target,
        'residual_I' => $i_target,
        'target_stack_l' => [
            'continuous' => $l_target,
            'incremental_ce' => 0.0,
            'used_layered_stack' => false,
        ],
        'target_stack_i' => [
            'continuous' => $i_target,
            'incremental_ce' => 0.0,
            'used_layered_stack' => false,
        ],
    ];
}
