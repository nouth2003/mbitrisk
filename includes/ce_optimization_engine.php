<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_compute_ce.php';
require_once __DIR__ . '/ce_optimization.php';

const CE_OPT_ENGINE_SATURATION_THRESHOLD = 0.85;
const CE_OPT_ENGINE_KNAPSACK_EXACT_MAX = 50;
const CE_OPT_ENGINE_EPS = 1e-6;

/**
 * Raw product CE (no policy clamp) — optimization decisions use this.
 */
function ce_opt_engine_axis_ce_raw(array $controls, string $dimension): float
{
    if ($controls === []) {
        return 0.0;
    }
    $dim = ce_compute_ce_normalize_dimension($dimension);
    $raw = ce_compute_ce_route($controls, $dim, CE_COMPUTE_MODE_PRODUCT, []);

    return round(max(0.0, min(1.0, $raw)), 6);
}

/**
 * Combined L/I product metric: 1 − (1−CE_L)(1−CE_I).
 */
function ce_opt_engine_combined_ce_raw(array $controls): float
{
    $el = ce_opt_engine_axis_ce_raw($controls, 'likelihood');
    $ei = ce_opt_engine_axis_ce_raw($controls, 'impact');

    return round(1.0 - (1.0 - $el) * (1.0 - $ei), 6);
}

/**
 * Policy-clamped CE for UI display.
 */
function ce_opt_engine_combined_ce_clamped(array $controls): float
{
    $el = (float) ce_compute_ce($controls, 'likelihood', ['mode' => CE_COMPUTE_MODE_PRODUCT]);
    $ei = (float) ce_compute_ce($controls, 'impact', ['mode' => CE_COMPUTE_MODE_PRODUCT]);

    return round(1.0 - (1.0 - $el) * (1.0 - $ei), 4);
}

/**
 * @param array<string, mixed> $candidate
 * @return array<string, mixed>
 */
function ce_opt_engine_candidate_to_row(array $candidate): array
{
    if (isset($candidate['ce']) && !isset($candidate['effectiveness_likelihood']) && !isset($candidate['effectiveness_impact'])) {
        $ce = max(0.0, min(1.0, (float) $candidate['ce']));
        $applies = strtolower((string) ($candidate['applies_to'] ?? 'both'));
        $row = [
            'control_id' => (int) ($candidate['control_id'] ?? 0),
            'effectiveness_likelihood' => 0.0,
            'effectiveness_impact' => 0.0,
        ];
        if ($applies === 'l' || $applies === 'likelihood') {
            $row['effectiveness_likelihood'] = $ce;
        } elseif ($applies === 'i' || $applies === 'impact') {
            $row['effectiveness_impact'] = $ce;
        } else {
            $row['effectiveness_likelihood'] = $ce;
            $row['effectiveness_impact'] = $ce;
        }

        return $row;
    }

    return ce_optimization_candidate_to_row($candidate);
}

/**
 * Unique key for duplicate / overlap prevention.
 */
function ce_opt_engine_candidate_key(array $candidate): string
{
    $cid = (int) ($candidate['control_id'] ?? 0);
    if ($cid > 0) {
        return 'id:' . $cid;
    }
    $map = (string) ($candidate['mapping_key'] ?? $candidate['iso_ref'] ?? $candidate['pattern_id'] ?? '');

    return $map !== '' ? 'map:' . $map : 'idx:' . spl_object_hash((object) $candidate);
}

/**
 * Marginal ΔCE for one candidate on top of current baseline (product model).
 *
 * Uses ce_compute_ce_incremental_detail() for per-axis explain; ΔCE from raw CE totals.
 *
 * @return array{
 *   control_id: int,
 *   delta_ce: float,
 *   delta_ce_raw: float,
 *   is_degrading: bool,
 *   cost: float,
 *   efficiency: float,
 *   detail_L?: array,
 *   detail_I?: array
 * }
 */
function ce_opt_engine_marginal_gain(
    array $current_controls,
    array $candidate,
    array $options = []
): array {
    $metric = strtolower((string) ($options['metric'] ?? 'combined'));
    $allow_degrading = !empty($options['allow_degrading']);
    $explain = !empty($options['explain']);
    $cid = (int) ($candidate['control_id'] ?? 0);
    $cost = max(0.0, (float) ($candidate['cost'] ?? 0));
    $row = ce_opt_engine_candidate_to_row($candidate);

    if ($metric === 'likelihood' || $metric === 'impact') {
        $baseline = ce_opt_engine_axis_ce_raw($current_controls, $metric);
        $detail = ce_compute_ce_incremental_detail($current_controls, [$row], $metric, $allow_degrading);
        $merge = ce_incremental_merge_planned_controls(
            $current_controls,
            [$row],
            $metric,
            $allow_degrading
        );
        $after = ce_opt_engine_axis_ce_raw($merge['merged_controls'], $metric);
        $delta = round($after - $baseline, 6);
        $out = [
            'control_id' => $cid,
            'delta_ce' => $delta,
            'delta_ce_raw' => $delta,
            'is_degrading' => $delta < -CE_OPT_ENGINE_EPS,
            'cost' => $cost,
            'efficiency' => $cost > CE_OPT_ENGINE_EPS ? round($delta / $cost, 6) : ($delta > 0 ? INF : 0.0),
        ];
        if ($explain) {
            $out['detail_' . ($metric === 'impact' ? 'I' : 'L')] = $detail;
            $out['baseline_ce_raw'] = $baseline;
            $out['after_ce_raw'] = $after;
        }

        return $out;
    }

    $baseline = ce_opt_engine_combined_ce_raw($current_controls);
    $merged = ce_optimization_merge_control_sets($current_controls, [$row]);
    $after = ce_opt_engine_combined_ce_raw($merged);
    $delta = round($after - $baseline, 6);
    $out = [
        'control_id' => $cid,
        'delta_ce' => $delta,
        'delta_ce_raw' => $delta,
        'is_degrading' => $delta < -CE_OPT_ENGINE_EPS,
        'cost' => $cost,
        'efficiency' => $cost > CE_OPT_ENGINE_EPS ? round($delta / $cost, 6) : ($delta > 0 ? INF : 0.0),
    ];
    if ($explain) {
        $out['detail_L'] = ce_compute_ce_incremental_detail($current_controls, [$row], 'likelihood', $allow_degrading);
        $out['detail_I'] = ce_compute_ce_incremental_detail($current_controls, [$row], 'impact', $allow_degrading);
        $out['baseline_ce_raw'] = $baseline;
        $out['after_ce_raw'] = $after;
    }

    return $out;
}

/**
 * @param array<int, array<string, mixed>> $candidates
 * @return array<int, array<string, mixed>>
 */
function ce_opt_engine_normalize_candidates(array $candidates): array
{
    $indexed = [];
    foreach ($candidates as $candidate) {
        if (!is_array($candidate)) {
            continue;
        }
        $cid = (int) ($candidate['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $indexed[$cid] = $candidate;
    }
    ksort($indexed, SORT_NUMERIC);

    return $indexed;
}

/**
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $candidate_index
 * @param array<string, mixed> $options
 * @return array{scored: array<int, array<string, mixed>>, excluded: array<int, array<string, mixed>>}
 */
function ce_opt_engine_build_candidate_scores(
    array $current_controls,
    array $candidate_index,
    array $options = []
): array {
    $allow_degrading = !empty($options['allow_degrading']);
    $forbidden = array_flip(array_map('intval', (array) ($options['forbidden_controls'] ?? [])));

    $seen_candidate_keys = [];
    $scored = [];
    $excluded = [];

    foreach ($candidate_index as $cid => $candidate) {
        if (isset($forbidden[$cid])) {
            $excluded[] = ['control_id' => $cid, 'reason' => 'constraint'];
            continue;
        }

        $key = ce_opt_engine_candidate_key($candidate);
        if (isset($seen_candidate_keys[$key])) {
            $excluded[] = ['control_id' => $cid, 'reason' => 'duplicate'];
            continue;
        }
        $seen_candidate_keys[$key] = true;

        $gain = ce_opt_engine_marginal_gain($current_controls, $candidate, $options);
        if ($gain['is_degrading'] && !$allow_degrading) {
            $excluded[] = ['control_id' => $cid, 'reason' => 'degrading'];
            continue;
        }

        $scored[$cid] = array_merge($candidate, $gain);
    }

    return ['scored' => $scored, 'excluded' => $excluded];
}

/**
 * @param array<int, array<string, mixed>> $scored
 */
function ce_opt_engine_sort_by_efficiency(array $scored): array
{
    $list = array_values($scored);
    usort($list, static function (array $a, array $b): int {
        $ea = (float) ($a['efficiency'] ?? 0);
        $eb = (float) ($b['efficiency'] ?? 0);
        if (abs($ea - $eb) > CE_OPT_ENGINE_EPS) {
            return $eb <=> $ea;
        }
        $da = (float) ($a['delta_ce'] ?? 0);
        $db = (float) ($b['delta_ce'] ?? 0);
        if (abs($da - $db) > CE_OPT_ENGINE_EPS) {
            return $db <=> $da;
        }

        return (int) ($a['control_id'] ?? 0) <=> (int) ($b['control_id'] ?? 0);
    });

    return $list;
}

/**
 * @param int[] $selected_ids
 * @param array<int, array<string, mixed>> $candidate_index
 * @param array<string, mixed> $constraints
 */
function ce_opt_engine_category_ok(array $selected_ids, array $candidate_index, array $constraints): bool
{
    $required = array_map('strtolower', (array) ($constraints['required_categories'] ?? []));
    if ($required === []) {
        return true;
    }
    $found = [];
    foreach ($selected_ids as $cid) {
        $cat = strtolower((string) ($candidate_index[$cid]['category'] ?? $candidate_index[$cid]['type'] ?? ''));
        if ($cat !== '') {
            $found[$cat] = true;
        }
    }
    foreach ($required as $req) {
        if (empty($found[$req])) {
            return false;
        }
    }

    return true;
}

/**
 * Iterative greedy selection (recomputes ΔCE after each pick — combination-aware).
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $candidate_index
 * @return array{selected: array<int, array<string, mixed>>, excluded: array<int, array<string, mixed>>}
 */
function ce_opt_engine_greedy_select(
    array $current_controls,
    array $candidate_index,
    array $options
): array {
    $mode = (string) ($options['mode'] ?? 'budget');
    $budget = isset($options['budget']) ? (float) $options['budget'] : INF;
    $target_ce = isset($options['target_ce']) ? (float) $options['target_ce'] : null;
    $constraints = (array) ($options['constraints'] ?? []);
    $max_controls = isset($constraints['max_controls']) ? (int) $constraints['max_controls'] : PHP_INT_MAX;
    $allow_degrading = !empty($options['allow_degrading']);

    $working = $current_controls;
    $selected_ids = [];
    $selected_out = [];
    $excluded = (array) ($options['initial_excluded'] ?? []);
    $total_cost = 0.0;
    $rank = 0;

    $baseline_ce = ce_opt_engine_combined_ce_raw($working);

    while (count($selected_ids) < $max_controls) {
        $remaining_ids = array_diff(array_keys($candidate_index), $selected_ids);
        if ($remaining_ids === []) {
            break;
        }

        $remaining_index = [];
        foreach ($remaining_ids as $cid) {
            $remaining_index[$cid] = $candidate_index[$cid];
        }

        $score_pack = ce_opt_engine_build_candidate_scores($working, $remaining_index, $options);
        $excluded = array_merge($excluded, $score_pack['excluded']);
        $sorted = ce_opt_engine_sort_by_efficiency($score_pack['scored']);

        $picked = null;
        foreach ($sorted as $item) {
            $cid = (int) ($item['control_id'] ?? 0);
            $cost = (float) ($item['cost'] ?? 0);
            if ($mode === 'budget' && $total_cost + $cost > $budget + CE_OPT_ENGINE_EPS) {
                continue;
            }
            if ((float) ($item['delta_ce'] ?? 0) <= CE_OPT_ENGINE_EPS && !$allow_degrading) {
                continue;
            }
            $trial_ids = array_merge($selected_ids, [$cid]);
            if (!ce_opt_engine_category_ok($trial_ids, $candidate_index, $constraints)) {
                continue;
            }
            $picked = $item;
            break;
        }

        if ($picked === null) {
            foreach ($sorted as $item) {
                $cid = (int) ($item['control_id'] ?? 0);
                $cost = (float) ($item['cost'] ?? 0);
                if ($mode === 'budget' && $total_cost + $cost > $budget + CE_OPT_ENGINE_EPS) {
                    $excluded[] = ['control_id' => $cid, 'reason' => 'over_budget'];
                }
            }
            break;
        }

        $cid = (int) $picked['control_id'];
        $row = ce_opt_engine_candidate_to_row($candidate_index[$cid]);
        $working = ce_optimization_merge_control_sets($working, [$row]);
        $cumulative_ce = ce_opt_engine_combined_ce_raw($working);
        $rank++;
        $total_cost += (float) ($picked['cost'] ?? 0);
        $selected_ids[] = $cid;
        $selected_out[] = [
            'control_id' => $cid,
            'cost' => round((float) ($picked['cost'] ?? 0), 4),
            'delta_ce' => round((float) ($picked['delta_ce'] ?? 0), 6),
            'efficiency' => round((float) ($picked['efficiency'] ?? 0), 6),
            'cumulative_ce' => $cumulative_ce,
            'rank' => $rank,
        ];

        if ($mode === 'target' && $target_ce !== null && $cumulative_ce >= $target_ce - CE_OPT_ENGINE_EPS) {
            break;
        }

        if ($mode === 'budget' && $total_cost >= $budget - CE_OPT_ENGINE_EPS) {
            break;
        }
    }

    if ($mode === 'target' && $target_ce !== null) {
        $final_ce = ce_opt_engine_combined_ce_raw($working);
        if ($final_ce < $target_ce - CE_OPT_ENGINE_EPS && count($candidate_index) <= CE_OPT_ENGINE_KNAPSACK_EXACT_MAX) {
            $exact = ce_opt_engine_exact_subset_search($current_controls, $candidate_index, $options);
            if ($exact !== null && (float) $exact['optimized_ce_raw'] >= $target_ce - CE_OPT_ENGINE_EPS) {
                return $exact;
            }
        }
    }

    return [
        'selected' => $selected_out,
        'excluded' => $excluded,
        'working_controls' => $working,
        'baseline_ce' => $baseline_ce,
        'total_cost' => $total_cost,
    ];
}

/**
 * Exact subset search (n ≤ 50): minimize cost subject to CE ≥ target, else maximize CE under budget.
 *
 * @return array<string, mixed>|null
 */
function ce_opt_engine_exact_subset_search(
    array $current_controls,
    array $candidate_index,
    array $options
): ?array {
    $n = count($candidate_index);
    if ($n > CE_OPT_ENGINE_KNAPSACK_EXACT_MAX) {
        return null;
    }

    $ids = array_keys($candidate_index);
    sort($ids, SORT_NUMERIC);
    $mode = (string) ($options['mode'] ?? 'budget');
    $budget = isset($options['budget']) ? (float) $options['budget'] : INF;
    $target_ce = isset($options['target_ce']) ? (float) $options['target_ce'] : null;
    $constraints = (array) ($options['constraints'] ?? []);
    $max_controls = isset($constraints['max_controls']) ? (int) $constraints['max_controls'] : PHP_INT_MAX;

    $best = null;
    $total_masks = 1 << $n;

    for ($mask = 0; $mask < $total_masks; $mask++) {
        $pick_ids = [];
        $rows = [];
        $cost = 0.0;
        for ($i = 0; $i < $n; $i++) {
            if (($mask & (1 << $i)) === 0) {
                continue;
            }
            $cid = (int) $ids[$i];
            if (count($pick_ids) >= $max_controls) {
                $pick_ids = [];
                break;
            }
            $pick_ids[] = $cid;
            $rows[] = ce_opt_engine_candidate_to_row($candidate_index[$cid]);
            $cost += (float) ($candidate_index[$cid]['cost'] ?? 0);
        }
        if ($pick_ids === [] && $mask !== 0) {
            continue;
        }
        if ($cost > $budget + CE_OPT_ENGINE_EPS) {
            continue;
        }
        if (!ce_opt_engine_category_ok($pick_ids, $candidate_index, $constraints)) {
            continue;
        }

        $merged = ce_optimization_merge_control_sets($current_controls, $rows);
        $ce_raw = ce_opt_engine_combined_ce_raw($merged);

        if ($mode === 'target' && $target_ce !== null) {
            if ($ce_raw < $target_ce - CE_OPT_ENGINE_EPS) {
                continue;
            }
            $score = [-$cost, -count($pick_ids)];
        } else {
            $score = [$ce_raw, -$cost];
        }

        if ($best === null || $score > $best['score']) {
            $best = [
                'score' => $score,
                'pick_ids' => $pick_ids,
                'merged' => $merged,
                'cost' => $cost,
                'ce_raw' => $ce_raw,
            ];
        }
    }

    if ($best === null) {
        return null;
    }

    $selected_out = [];
    $rank = 0;
    $running = $current_controls;
    foreach ($best['pick_ids'] as $cid) {
        $rank++;
        $gain = ce_opt_engine_marginal_gain($running, $candidate_index[$cid], $options);
        $running = ce_optimization_merge_control_sets($running, [ce_opt_engine_candidate_to_row($candidate_index[$cid])]);
        $selected_out[] = [
            'control_id' => $cid,
            'cost' => round((float) ($candidate_index[$cid]['cost'] ?? 0), 4),
            'delta_ce' => round((float) $gain['delta_ce'], 6),
            'efficiency' => round((float) $gain['efficiency'], 6),
            'cumulative_ce' => ce_opt_engine_combined_ce_raw($running),
            'rank' => $rank,
        ];
    }

    return [
        'selected' => $selected_out,
        'excluded' => [],
        'working_controls' => $best['merged'],
        'baseline_ce' => ce_opt_engine_combined_ce_raw($current_controls),
        'total_cost' => $best['cost'],
        'optimized_ce_raw' => $best['ce_raw'],
    ];
}

/**
 * P6.2c — incremental CE optimization (single source: ce_compute_ce / incremental_detail).
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function ce_optimize_controls_incremental(array $params): array
{
    $current = (array) ($params['current_controls'] ?? []);
    $candidates = (array) ($params['candidate_controls'] ?? []);
    $mode = strtolower((string) ($params['mode'] ?? 'ranking'));
    if (!in_array($mode, ['budget', 'target', 'ranking'], true)) {
        $mode = 'ranking';
    }

    $constraints = (array) ($params['constraints'] ?? []);
    if (isset($params['budget'])) {
        $constraints['budget_max'] = (float) $params['budget'];
    }
    if (!empty($constraints['forbidden_controls'])) {
        $constraints['must_exclude'] = array_merge(
            (array) ($constraints['must_exclude'] ?? []),
            (array) $constraints['forbidden_controls']
        );
    }

    $options = [
        'mode' => $mode,
        'budget' => isset($params['budget']) ? (float) $params['budget'] : ($constraints['budget_max'] ?? INF),
        'target_ce' => isset($params['target_ce']) ? (float) $params['target_ce'] : null,
        'constraints' => $constraints,
        'metric' => (string) ($params['metric'] ?? 'combined'),
        'allow_degrading' => !empty($params['allow_degrading']),
        'explain' => !empty($params['explain']),
    ];

    $candidate_index = ce_opt_engine_normalize_candidates($candidates);
    $baseline_raw = ce_opt_engine_combined_ce_raw($current);
    $baseline_clamped = ce_opt_engine_combined_ce_clamped($current);
    $saturated = $baseline_raw > CE_OPT_ENGINE_SATURATION_THRESHOLD;

    $score_pack = ce_opt_engine_build_candidate_scores($current, $candidate_index, $options);
    $ranked = ce_opt_engine_sort_by_efficiency($score_pack['scored']);

    if ($mode === 'ranking') {
        $rank_out = [];
        $r = 0;
        foreach ($ranked as $item) {
            $r++;
            $rank_out[] = [
                'control_id' => (int) ($item['control_id'] ?? 0),
                'cost' => round((float) ($item['cost'] ?? 0), 4),
                'delta_ce' => round((float) ($item['delta_ce'] ?? 0), 6),
                'efficiency' => round((float) ($item['efficiency'] ?? 0), 6),
                'cumulative_ce' => round($baseline_raw + (float) ($item['delta_ce'] ?? 0), 6),
                'rank' => $r,
            ];
        }

        return ce_opt_engine_format_result(
            $mode,
            $baseline_raw,
            $baseline_clamped,
            $baseline_raw,
            $baseline_clamped,
            0.0,
            $rank_out,
            $score_pack['excluded'],
            $saturated,
            $options
        );
    }

    $options['initial_excluded'] = $score_pack['excluded'];

    if ($mode === 'target' && count($candidate_index) <= CE_OPT_ENGINE_KNAPSACK_EXACT_MAX) {
        $exact = ce_opt_engine_exact_subset_search($current, $candidate_index, $options);
        if ($exact !== null) {
            $selection = $exact;
        } else {
            $selection = ce_opt_engine_greedy_select($current, $candidate_index, $options);
        }
    } else {
        $selection = ce_opt_engine_greedy_select($current, $candidate_index, $options);
    }
    $working = (array) ($selection['working_controls'] ?? $current);
    $optimized_raw = ce_opt_engine_combined_ce_raw($working);
    $optimized_clamped = ce_opt_engine_combined_ce_clamped($working);
    $total_cost = (float) ($selection['total_cost'] ?? 0.0);
    $excluded = (array) ($selection['excluded'] ?? []);

    return ce_opt_engine_format_result(
        $mode,
        $baseline_raw,
        $baseline_clamped,
        $optimized_raw,
        $optimized_clamped,
        $total_cost,
        (array) ($selection['selected'] ?? []),
        $excluded,
        $saturated,
        $options
    );
}

/**
 * Load current controls from risk and run P6.2c optimizer.
 *
 * @param array<int, array<string, mixed>> $candidate_controls
 * @return array<string, mixed>
 */
function ce_optimize_controls_for_risk(int $risk_id, array $candidate_controls, array $params = []): array
{
    if (!function_exists('ce_analysis_load_base')) {
        require_once __DIR__ . '/ce_analysis.php';
    }
    $base = ce_analysis_load_base($risk_id);
    if ($base === false) {
        return ['error' => 'risk_not_found'];
    }

    $params['current_controls'] = $base['current_controls'];
    $params['candidate_controls'] = $candidate_controls;

    $result = ce_optimize_controls_incremental($params);
    $result['risk_id'] = $risk_id;

    return $result;
}

/**
 * @param array<int, array<string, mixed>> $selected
 * @param array<int, array<string, mixed>> $excluded
 */
function ce_opt_engine_format_result(
    string $mode,
    float $baseline_raw,
    float $baseline_clamped,
    float $optimized_raw,
    float $optimized_clamped,
    float $total_cost,
    array $selected,
    array $excluded,
    bool $saturated,
    array $options
): array {
    $budget = (float) ($options['budget'] ?? 0.0);
    $budget_pct = $budget > CE_OPT_ENGINE_EPS ? round(($total_cost / $budget) * 100.0, 2) : 0.0;

    $out = [
        'mode' => $mode,
        'baseline_ce' => round($baseline_clamped, 4),
        'baseline_ce_raw' => round($baseline_raw, 6),
        'optimized_ce' => round($optimized_clamped, 4),
        'optimized_ce_raw' => round($optimized_raw, 6),
        'total_cost' => round($total_cost, 4),
        'selected_controls' => $selected,
        'excluded_controls' => array_values($excluded),
        'meta' => [
            'saturated' => $saturated,
            'budget_used_pct' => $budget_pct,
        ],
    ];

    if (!empty($options['explain'])) {
        $out['explain'] = [
            'metric' => (string) ($options['metric'] ?? 'combined'),
            'algorithm' => $mode === 'ranking' ? 'marginal_rank' : 'iterative_greedy',
            'note' => 'Optimization uses raw CE for decisions; baseline_ce/optimized_ce are clamped for UI.',
        ];
    }

    return $out;
}

/**
 * Performance benchmark helper (returns timing ms).
 *
 * @return array{result: array<string, mixed>, elapsed_ms: float}
 */
function ce_optimize_controls_incremental_benchmark(array $params, int $iterations = 100): array
{
    $iterations = max(1, $iterations);
    $start = microtime(true);
    $result = null;
    for ($i = 0; $i < $iterations; $i++) {
        $result = ce_optimize_controls_incremental($params);
    }
    $elapsed = (microtime(true) - $start) * 1000.0;

    return [
        'result' => $result ?? [],
        'elapsed_ms' => round($elapsed, 3),
        'per_run_ms' => round($elapsed / $iterations, 3),
        'iterations' => $iterations,
    ];
}
