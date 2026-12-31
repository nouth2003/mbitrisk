<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_optimizer_math.php';

/**
 * Phase 3 — Control Optimization Engine: context loading and impact computation.
 */

/**
 * Resolve control cost (explicit column → heuristic fallback).
 *
 * @param array<string, mixed> $control framework_controls row or candidate row
 * @return array{cost: float, cost_source: string}
 */
function ce_optimizer_resolve_cost_detail(array $control): array
{
    if (isset($control['cost_estimate']) && $control['cost_estimate'] !== null && $control['cost_estimate'] !== '') {
        return ['cost' => max(0.0, (float) $control['cost_estimate']), 'cost_source' => 'explicit'];
    }
    if (isset($control['cost']) && $control['cost'] !== null && $control['cost'] !== '') {
        return ['cost' => max(0.0, (float) $control['cost']), 'cost_source' => 'explicit'];
    }
    if (!function_exists('ce_optimization_heuristic_cost')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization_ui.php';
    }

    return ['cost' => ce_optimization_heuristic_cost($control), 'cost_source' => 'heuristic'];
}

/**
 * Resolve control cost (explicit column → heuristic fallback).
 *
 * @param array<string, mixed> $control framework_controls row or candidate row
 */
function ce_optimizer_resolve_cost(array $control): float
{
    return ce_optimizer_resolve_cost_detail($control)['cost'];
}

/**
 * Resolve implementation time in days.
 *
 * @param array<string, mixed> $control
 */
function ce_optimizer_resolve_time(array $control): int
{
    if (isset($control['implementation_time_days']) && $control['implementation_time_days'] !== null) {
        return max(0, (int) $control['implementation_time_days']);
    }
    if (isset($control['implementation_time']) && $control['implementation_time'] !== null) {
        return max(0, (int) $control['implementation_time']);
    }
    if (!function_exists('ce_optimization_heuristic_time')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization_ui.php';
    }

    return ce_optimization_heuristic_time($control);
}

/**
 * Extract risk score from a ce_recompute_from_controls leg.
 *
 * @param array<string, mixed> $leg
 */
function ce_optimizer_leg_score(array $leg): float
{
    if (!function_exists('ce_delta_leg_score')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_delta_roi.php';
    }

    return ce_delta_leg_score($leg);
}

/**
 * Engine-authoritative risk score for a control set.
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_optimizer_score_controls(int $classic_l, int $classic_i, array $controls): float
{
    return (float) (ce_optimizer_score_legs($classic_l, $classic_i, $controls)['snapped']);
}

/**
 * Snapped + continuous scores from one engine recompute.
 *
 * @param array<int, array<string, mixed>> $controls
 * @return array{snapped: float, continuous: float, leg: array<string, mixed>}
 */
function ce_optimizer_score_legs(int $classic_l, int $classic_i, array $controls): array
{
    if (!function_exists('ce_recompute_from_controls')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_analysis.php';
    }
    if (!function_exists('ce_delta_leg_score_continuous')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_delta_roi.php';
    }
    $result = ce_recompute_from_controls($classic_l, $classic_i, $controls, []);
    $leg = (array) ($result['current'] ?? []);

    return [
        'snapped' => ce_optimizer_leg_score($leg),
        'continuous' => ce_delta_leg_score_continuous($leg),
        'leg' => $leg,
    ];
}

/**
 * Load full optimization context for a risk.
 *
 * @return array<string, mixed>|false
 */
function ce_optimizer_load_context(int $risk_id)
{
    if (!function_exists('ce_analysis_load_base')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_analysis.php';
    }
    $base = ce_analysis_load_base($risk_id);
    if ($base === false) {
        return false;
    }

    $classic_l = (int) $base['classicL'];
    $classic_i = (int) $base['classicI'];
    $controls = (array) $base['current_controls'];
    $inherent_score = ce_optimizer_leg_score($base['baseline']['inherent']);
    $current_score = ce_optimizer_leg_score($base['baseline']['current']);

    if (!function_exists('get_framework_control')) {
        require_once dirname(__DIR__, 2) . '/includes/governance.php';
    }

    $enriched = [];
    foreach ($controls as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $fc = get_framework_control($cid);
        if (!is_array($fc)) {
            $fc = [];
        }
        $merged = array_merge($fc, $row);
        $ce_l = ce_opt_math_control_ce($row, 'likelihood');
        $ce_i = ce_opt_math_control_ce($row, 'impact');
        $cost_detail = ce_optimizer_resolve_cost_detail($merged);
        $enriched[] = [
            'control_id' => $cid,
            'name' => (string) ($row['short_name'] ?? $fc['short_name'] ?? ('Control #' . $cid)),
            'control_number' => (string) ($row['control_number'] ?? $fc['control_number'] ?? ''),
            'effectiveness_likelihood' => $ce_l,
            'effectiveness_impact' => $ce_i,
            'ce_l' => $ce_l,
            'ce_i' => $ce_i,
            'ce_scalar' => ce_opt_math_scalar_ce($row),
            'cost' => $cost_detail['cost'],
            'cost_source' => $cost_detail['cost_source'],
            'implementation_time' => ce_optimizer_resolve_time($merged),
            'category' => (string) ($fc['control_category'] ?? $fc['control_class_name'] ?? ''),
            'dependency_group' => (string) ($fc['dependency_group'] ?? ''),
            'requires_control_id' => isset($fc['requires_control_id']) ? (int) $fc['requires_control_id'] : null,
            'excludes_control_id' => isset($fc['excludes_control_id']) ? (int) $fc['excludes_control_id'] : null,
            'row' => $row,
        ];
    }

    if (!function_exists('ce_delta_roi_from_legs')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_delta_roi.php';
    }
    $portfolio_delta = ce_delta_roi_from_legs($inherent_score, $current_score, $current_score);

    return [
        'risk_id' => $risk_id,
        'classic_l' => $classic_l,
        'classic_i' => $classic_i,
        'inherent_score' => $inherent_score,
        'current_score' => $current_score,
        'delta_r_current' => (float) ($portfolio_delta['delta_r_current'] ?? 0),
        'controls' => $enriched,
        'control_rows' => $controls,
        'aggregate_ce_l' => ce_opt_math_aggregate_ce($controls, 'likelihood'),
        'aggregate_ce_i' => ce_opt_math_aggregate_ce($controls, 'impact'),
        'combined_ce' => ce_opt_math_combined_ce($controls),
    ];
}

/**
 * Remove one control from a cloned set.
 *
 * @param array<int, array<string, mixed>> $controls
 * @return array<int, array<string, mixed>>
 */
function ce_optimizer_controls_without(array $controls, int $control_id): array
{
    return array_values(array_filter($controls, static function ($row) use ($control_id) {
        return (int) ($row['control_id'] ?? 0) !== $control_id;
    }));
}

/**
 * Marginal risk contribution of one EXISTING control (engine recompute).
 * ΔR_i = R_without_i − R_with_i  (positive = control reduces risk).
 *
 * @param array<string, mixed> $ctx from ce_optimizer_load_context
 * @return array<string, mixed>
 */
function ce_optimizer_marginal_impact_existing(array $ctx, array $control): array
{
    $cid = (int) ($control['control_id'] ?? 0);
    $classic_l = (int) $ctx['classic_l'];
    $classic_i = (int) $ctx['classic_i'];
    $rows = (array) $ctx['control_rows'];
    $without = ce_optimizer_controls_without($rows, $cid);
    $with_legs = ce_optimizer_score_legs($classic_l, $classic_i, $rows);
    $without_legs = ce_optimizer_score_legs($classic_l, $classic_i, $without);

    if (!function_exists('ce_delta_r_marginal_existing')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_delta_roi.php';
    }
    $delta_r = ce_delta_r_marginal_existing($without_legs['snapped'], $with_legs['snapped']);
    $delta_r_continuous = ce_delta_r_marginal_existing($without_legs['continuous'], $with_legs['continuous']);
    $snap_masked = abs($delta_r) <= CE_DELTA_ROI_EPS && $delta_r_continuous > CE_DELTA_ROI_EPS;

    $ce_scalar = (float) ($control['ce_scalar'] ?? ce_opt_math_scalar_ce((array) ($control['row'] ?? $control)));
    $cost = (float) ($control['cost'] ?? 0);
    $cost_source = (string) ($control['cost_source'] ?? 'explicit');
    $estimate = ce_opt_math_estimate_delta_r((float) $with_legs['snapped'], $ce_scalar);
    $roi_row = ce_delta_roi_impact_row($delta_r, $cost, $cost_source);
    $roi_continuous = ce_delta_roi($delta_r_continuous, $cost);

    $with_leg = (array) ($with_legs['leg'] ?? []);
    $without_leg = (array) ($without_legs['leg'] ?? []);

    return [
        'control_id' => $cid,
        'name' => (string) ($control['name'] ?? ''),
        'ce_l' => round((float) ($control['ce_l'] ?? 0), 4),
        'ce_i' => round((float) ($control['ce_i'] ?? 0), 4),
        'ce_scalar' => round($ce_scalar, 4),
        'ce_percent' => round($ce_scalar * 100.0, 1),
        'delta_r' => $roi_row['delta_r'],
        'delta_r_snapped' => $roi_row['delta_r'],
        'delta_r_continuous' => round($delta_r_continuous, 4),
        'delta_r_estimate' => round($estimate, 4),
        'snap_masked' => $snap_masked,
        'status' => $snap_masked ? 'snap_masked' : 'active',
        'cost' => $roi_row['cost'],
        'cost_source' => $roi_row['cost_source'],
        'cost_heuristic' => $roi_row['cost_heuristic'],
        'roi' => is_finite($roi_row['roi']) ? round($roi_row['roi'], 6) : $roi_row['roi'],
        'roi_continuous' => is_finite($roi_continuous) ? round($roi_continuous, 6) : $roi_continuous,
        'implementation_time' => (int) ($control['implementation_time'] ?? 0),
        'category' => (string) ($control['category'] ?? ''),
        'detail' => [
            'with' => [
                'continuous_L' => round((float) ($with_leg['continuous_L'] ?? $with_leg['L'] ?? 0), 4),
                'continuous_I' => round((float) ($with_leg['continuous_I'] ?? $with_leg['I'] ?? 0), 4),
                'L' => (int) ($with_leg['L'] ?? 0),
                'I' => (int) ($with_leg['I'] ?? 0),
                'score' => round((float) $with_legs['snapped'], 2),
                'continuous_score' => round((float) $with_legs['continuous'], 4),
            ],
            'without' => [
                'continuous_L' => round((float) ($without_leg['continuous_L'] ?? $without_leg['L'] ?? 0), 4),
                'continuous_I' => round((float) ($without_leg['continuous_I'] ?? $without_leg['I'] ?? 0), 4),
                'L' => (int) ($without_leg['L'] ?? 0),
                'I' => (int) ($without_leg['I'] ?? 0),
                'score' => round((float) $without_legs['snapped'], 2),
                'continuous_score' => round((float) $without_legs['continuous'], 4),
            ],
        ],
    ];
}

/**
 * Marginal risk reduction from ADDING a candidate control.
 * ΔR = R_current − R_with_new.
 *
 * @param array<string, mixed> $ctx
 * @param array<string, mixed> $candidate must include control_id + effectiveness_*
 * @return array<string, mixed>
 */
function ce_optimizer_marginal_impact_candidate(array $ctx, array $candidate): array
{
    if (!function_exists('ce_optimization_merge_control_sets')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }
    if (!function_exists('ce_optimization_candidate_to_row')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }

    $cid = (int) ($candidate['control_id'] ?? 0);
    $classic_l = (int) $ctx['classic_l'];
    $classic_i = (int) $ctx['classic_i'];
    $rows = (array) $ctx['control_rows'];
    $r_current = (float) $ctx['current_score'];
    $new_row = ce_optimization_candidate_to_row($candidate);
    $merged = ce_optimization_merge_control_sets($rows, [$new_row]);
    $r_with = ce_optimizer_score_controls($classic_l, $classic_i, $merged);

    if (!function_exists('ce_delta_r_marginal_add')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_delta_roi.php';
    }
    $delta_r = ce_delta_r_marginal_add($r_current, $r_with);
    $ce_scalar = ce_opt_math_scalar_ce($new_row);
    $cost_detail = ce_optimizer_resolve_cost_detail($candidate);
    $roi_row = ce_delta_roi_impact_row($delta_r, $cost_detail['cost'], $cost_detail['cost_source']);

    return [
        'control_id' => $cid,
        'name' => (string) ($candidate['control_name'] ?? $candidate['name'] ?? ('Control #' . $cid)),
        'ce_l' => round((float) ($new_row['effectiveness_likelihood'] ?? 0), 4),
        'ce_i' => round((float) ($new_row['effectiveness_impact'] ?? 0), 4),
        'ce_scalar' => round($ce_scalar, 4),
        'delta_r' => $roi_row['delta_r'],
        'delta_r_estimate' => round(ce_opt_math_estimate_delta_r($r_current, $ce_scalar), 4),
        'cost' => $roi_row['cost'],
        'cost_source' => $roi_row['cost_source'],
        'cost_heuristic' => $roi_row['cost_heuristic'],
        'roi' => is_finite($roi_row['roi']) ? round($roi_row['roi'], 6) : $roi_row['roi'],
        'implementation_time' => ce_optimizer_resolve_time($candidate),
        'category' => (string) ($candidate['category'] ?? $candidate['type'] ?? ''),
    ];
}

/**
 * Compute impact table for all current controls on a risk.
 *
 * @param array<string, mixed> $options include_interactions (bool)
 * @return array<string, mixed>|false
 */
function ce_optimizer_compute_impacts(int $risk_id, array $options = [])
{
    $ctx = ce_optimizer_load_context($risk_id);
    if ($ctx === false) {
        return false;
    }

    $include_interactions = !array_key_exists('include_interactions', $options)
        || !empty($options['include_interactions']);
    $multi = count((array) $ctx['controls']) > 1;

    if ($include_interactions && $multi) {
        require_once __DIR__ . '/ce_optimizer_interaction.php';
    }

    $impacts = [];
    foreach ((array) $ctx['controls'] as $control) {
        $row = ce_optimizer_marginal_impact_existing($ctx, $control);
        if ($include_interactions && $multi) {
            $row['interactions'] = ce_opt_interaction_flags_for_control($ctx, $control);
            $overlap = array_values(array_filter($row['interactions'], static fn ($f) => ($f['type'] ?? '') === 'overlap'));
            $synergy = array_values(array_filter($row['interactions'], static fn ($f) => ($f['type'] ?? '') === 'synergy'));
            $row['interaction_summary'] = [
                'overlap_count' => count($overlap),
                'synergy_count' => count($synergy),
                'overlap_with' => array_map(static fn ($f) => $f['name'] ?? $f['control_id'], $overlap),
                'synergy_with' => array_map(static fn ($f) => $f['name'] ?? $f['control_id'], $synergy),
            ];
        }
        $impacts[] = $row;
    }

    if (!function_exists('ce_delta_r_attribute_portfolio')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_delta_roi.php';
    }
    $portfolio_delta = (float) ($ctx['delta_r_current'] ?? 0);
    $cont_map = [];
    foreach ($impacts as $row) {
        $cont_map[(int) $row['control_id']] = (float) ($row['delta_r_continuous'] ?? 0);
    }
    $attributed = ce_delta_r_attribute_portfolio($portfolio_delta, $cont_map);
    foreach ($impacts as &$row) {
        $cid = (int) $row['control_id'];
        $share = (float) ($attributed[$cid] ?? 0);
        $row['delta_r_portfolio_share'] = $share;
        $cost = (float) ($row['cost'] ?? 0);
        $row['roi_portfolio_share'] = is_finite(ce_delta_roi($share, $cost))
            ? round(ce_delta_roi($share, $cost), 6)
            : ce_delta_roi($share, $cost);
    }
    unset($row);

    usort($impacts, static function ($a, $b) {
        $a_key = max((float) ($a['delta_r'] ?? 0), (float) ($a['delta_r_continuous'] ?? 0));
        $b_key = max((float) ($b['delta_r'] ?? 0), (float) ($b['delta_r_continuous'] ?? 0));

        return $b_key <=> $a_key;
    });

    $rank = 0;
    foreach ($impacts as &$row) {
        $rank++;
        $row['rank'] = $rank;
    }
    unset($row);

    return [
        'risk_id' => $risk_id,
        'inherent_score' => round((float) $ctx['inherent_score'], 2),
        'current_score' => round((float) $ctx['current_score'], 2),
        'delta_r_portfolio' => round($portfolio_delta, 4),
        'delta_r_current' => round($portfolio_delta, 4),
        'aggregate_ce_l' => round((float) $ctx['aggregate_ce_l'], 4),
        'aggregate_ce_i' => round((float) $ctx['aggregate_ce_i'], 4),
        'combined_ce' => round((float) $ctx['combined_ce'], 4),
        'view_mode' => 'snapped',
        'controls' => $impacts,
    ];
}
