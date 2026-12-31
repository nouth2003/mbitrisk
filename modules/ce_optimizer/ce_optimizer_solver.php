<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_optimizer_core.php';

/**
 * Phase 3 — Portfolio optimization solvers (greedy + exact DP).
 */

const CE_OPTIMIZER_EXACT_MAX = 20;

/**
 * Check dependency / exclusion constraints.
 *
 * @param int[] $selected_ids
 * @param array<int, array<string, mixed>> $candidates keyed by control_id
 */
function ce_optimizer_constraints_ok(array $selected_ids, array $candidates, array $constraints): bool
{
    $must_include = array_flip(array_map('intval', (array) ($constraints['must_include'] ?? [])));
    foreach ($must_include as $req => $_) {
        if (!in_array($req, $selected_ids, true)) {
            return false;
        }
    }

    $must_exclude = array_flip(array_map('intval', (array) ($constraints['must_exclude'] ?? [])));
    foreach ($selected_ids as $cid) {
        if (isset($must_exclude[$cid])) {
            return false;
        }
    }

    $mutex = (array) ($constraints['mutual_exclusion'] ?? []);
    foreach ($mutex as $group) {
        if (!is_array($group)) {
            continue;
        }
        $hits = 0;
        foreach ($group as $cid) {
            if (in_array((int) $cid, $selected_ids, true)) {
                $hits++;
            }
        }
        if ($hits > 1) {
            return false;
        }
    }

    $deps = (array) ($constraints['dependencies'] ?? []);
    foreach ($selected_ids as $cid) {
        $dep = $deps[$cid] ?? $deps[(string) $cid] ?? null;
        if ($dep === null) {
            continue;
        }
        $dep_ids = is_array($dep) ? array_map('intval', $dep) : [(int) $dep];
        foreach ($dep_ids as $required) {
            if ($required > 0 && !in_array($required, $selected_ids, true)) {
                return false;
            }
        }
    }

    $max_controls = isset($constraints['max_controls']) ? (int) $constraints['max_controls'] : PHP_INT_MAX;

    return count($selected_ids) <= $max_controls;
}

/**
 * Greedy knapsack: pick controls by ROI (ΔR/cost) DESC until budget exhausted.
 * Recomputes marginal ΔR after each pick (combination-aware).
 *
 * @param array<string, mixed> $ctx
 * @param array<int, array<string, mixed>> $candidates keyed by control_id
 * @return array<string, mixed>
 */
function ce_optimizer_greedy_solve(array $ctx, array $candidates, array $options): array
{
    $budget = max(0.0, (float) ($options['budget'] ?? INF));
    $constraints = (array) ($options['constraints'] ?? []);
    $working_ctx = $ctx;
    $selected = [];
    $selected_ids = [];
    $total_cost = 0.0;
    $total_delta_r = 0.0;
    $rank = 0;

    while (true) {
        $best = null;
        $best_roi = -INF;

        foreach ($candidates as $cid => $candidate) {
            if (in_array((int) $cid, $selected_ids, true)) {
                continue;
            }
            $cost = ce_optimizer_resolve_cost($candidate);
            if ($total_cost + $cost > $budget + CE_OPTIMIZER_EPS) {
                continue;
            }
            $trial_ids = array_merge($selected_ids, [(int) $cid]);
            if (!ce_optimizer_constraints_ok($trial_ids, $candidates, $constraints)) {
                continue;
            }

            $impact = ce_optimizer_marginal_impact_candidate($working_ctx, $candidate);
            $roi = (float) ($impact['roi'] ?? 0);
            if ($roi > $best_roi || ($roi === $best_roi && ($impact['delta_r'] ?? 0) > ($best['delta_r'] ?? 0))) {
                $best = $impact;
                $best_roi = $roi;
            }
        }

        if ($best === null || ((float) ($best['delta_r'] ?? 0) <= CE_OPTIMIZER_EPS && $best_roi <= CE_OPTIMIZER_EPS)) {
            break;
        }

        $cid = (int) $best['control_id'];
        $cost = (float) ($best['cost'] ?? 0);
        $rank++;
        $selected_ids[] = $cid;
        $selected[] = array_merge($best, ['rank' => $rank]);
        $total_cost += $cost;
        $total_delta_r += (float) $best['delta_r'];

        // Advance working context so next marginal is combination-aware
        if (!function_exists('ce_optimization_merge_control_sets')) {
            require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
        }
        if (!function_exists('ce_optimization_candidate_to_row')) {
            require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
        }
        $new_row = ce_optimization_candidate_to_row($candidates[$cid]);
        $merged = ce_optimization_merge_control_sets((array) $working_ctx['control_rows'], [$new_row]);
        $working_ctx['control_rows'] = $merged;
        $working_ctx['current_score'] = ce_optimizer_score_controls(
            (int) $working_ctx['classic_l'],
            (int) $working_ctx['classic_i'],
            $merged
        );
    }

    $final_score = (float) $working_ctx['current_score'];

    return [
        'algorithm' => 'greedy',
        'selected_controls' => $selected,
        'total_cost' => round($total_cost, 2),
        'total_risk_reduction' => round($total_delta_r, 4),
        'baseline_score' => round((float) $ctx['current_score'], 2),
        'optimized_score' => round($final_score, 2),
        'budget' => is_finite($budget) ? round($budget, 2) : null,
        'budget_used_pct' => is_finite($budget) && $budget > CE_OPTIMIZER_EPS
            ? round(($total_cost / $budget) * 100.0, 2)
            : 0.0,
    ];
}

/**
 * Exact subset search (n ≤ CE_OPTIMIZER_EXACT_MAX): maximize Σ ΔR under budget.
 *
 * @param array<int, array<string, mixed>> $candidates keyed by control_id
 */
function ce_optimizer_exact_solve(array $ctx, array $candidates, array $options): ?array
{
    $ids = array_keys($candidates);
    sort($ids, SORT_NUMERIC);
    $n = count($ids);
    if ($n === 0 || $n > CE_OPTIMIZER_EXACT_MAX) {
        return null;
    }

    $budget = max(0.0, (float) ($options['budget'] ?? INF));
    $constraints = (array) ($options['constraints'] ?? []);
    $baseline = (float) $ctx['current_score'];
    $classic_l = (int) $ctx['classic_l'];
    $classic_i = (int) $ctx['classic_i'];

    if (!function_exists('ce_optimization_candidate_to_row')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }
    if (!function_exists('ce_optimization_merge_control_sets')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }

    $best = null;
    $masks = 1 << $n;

    for ($mask = 0; $mask < $masks; $mask++) {
        $pick_ids = [];
        $rows = [];
        $cost = 0.0;
        for ($i = 0; $i < $n; $i++) {
            if (($mask & (1 << $i)) === 0) {
                continue;
            }
            $cid = (int) $ids[$i];
            $pick_ids[] = $cid;
            $rows[] = ce_optimization_candidate_to_row($candidates[$cid]);
            $cost += ce_optimizer_resolve_cost($candidates[$cid]);
        }

        if ($cost > $budget + CE_OPTIMIZER_EPS) {
            continue;
        }
        if (!ce_optimizer_constraints_ok($pick_ids, $candidates, $constraints)) {
            continue;
        }

        $merged = ce_optimization_merge_control_sets((array) $ctx['control_rows'], $rows);
        $score = ce_optimizer_score_controls($classic_l, $classic_i, $merged);
        $delta_r = $baseline - $score;
        $score_key = [$delta_r, -$cost];

        if ($best === null || $score_key > $best['score_key']) {
            $best = [
                'score_key' => $score_key,
                'pick_ids' => $pick_ids,
                'cost' => $cost,
                'score' => $score,
                'delta_r' => $delta_r,
            ];
        }
    }

    if ($best === null) {
        return null;
    }

    $selected = [];
    $rank = 0;
    $working_ctx = $ctx;
    foreach ($best['pick_ids'] as $cid) {
        $rank++;
        $impact = ce_optimizer_marginal_impact_candidate($working_ctx, $candidates[$cid]);
        $selected[] = array_merge($impact, ['rank' => $rank]);
        $new_row = ce_optimization_candidate_to_row($candidates[$cid]);
        $merged = ce_optimization_merge_control_sets((array) $working_ctx['control_rows'], [$new_row]);
        $working_ctx['control_rows'] = $merged;
        $working_ctx['current_score'] = ce_optimizer_score_controls($classic_l, $classic_i, $merged);
    }

    return [
        'algorithm' => 'exact',
        'selected_controls' => $selected,
        'total_cost' => round((float) $best['cost'], 2),
        'total_risk_reduction' => round((float) $best['delta_r'], 4),
        'baseline_score' => round($baseline, 2),
        'optimized_score' => round((float) $best['score'], 2),
        'budget' => is_finite($budget) ? round($budget, 2) : null,
        'budget_used_pct' => is_finite($budget) && $budget > CE_OPTIMIZER_EPS
            ? round(((float) $best['cost'] / $budget) * 100.0, 2)
            : 0.0,
    ];
}

/**
 * Optimize portfolio for a risk under budget.
 *
 * @param array<string, mixed> $options budget, constraints, candidate_controls
 * @return array<string, mixed>|false
 */
function ce_optimizer_optimize(int $risk_id, array $options)
{
    require_once __DIR__ . '/ce_optimizer_constraints.php';

    $ctx = ce_optimizer_load_context($risk_id);
    if ($ctx === false) {
        return false;
    }

    $candidates = [];
    $raw = (array) ($options['candidate_controls'] ?? []);
    if ($raw === []) {
        if (!function_exists('ce_optimization_build_candidates')) {
            require_once dirname(__DIR__, 2) . '/includes/ce_optimization_ui.php';
        }
        $mitigation = get_mitigation_by_id($risk_id);
        $mitigation_controls = is_array($mitigation) ? ($mitigation[0]['mitigation_controls'] ?? '') : '';
        $mitigation_id = is_array($mitigation) && isset($mitigation[0])
            ? (int) ($mitigation[0]['mitigation_id'] ?? $mitigation[0]['id'] ?? 0)
            : 0;
        $raw = ce_optimization_build_candidates($risk_id, $mitigation_controls, $mitigation_id);
    }

    $existing = array_flip(array_map(static fn ($c) => (int) ($c['control_id'] ?? 0), (array) $ctx['controls']));
    foreach ($raw as $candidate) {
        if (!is_array($candidate)) {
            continue;
        }
        $cid = (int) ($candidate['control_id'] ?? 0);
        if ($cid <= 0 || isset($existing[$cid])) {
            continue;
        }
        $candidates[$cid] = $candidate;
    }

    if ($candidates === []) {
        return ['error' => 'no_candidates', 'risk_id' => $risk_id];
    }

    $options['constraints'] = ce_opt_constraints_build(
        $candidates,
        (array) $ctx['controls'],
        (array) ($options['constraints'] ?? [])
    );

    $use_interactions = !empty($options['use_interactions']);
    $solver = strtolower((string) ($options['solver'] ?? 'auto'));
    $result = null;

    if ($use_interactions) {
        if ($solver === 'qkp' || ($solver === 'auto' && count($candidates) <= CE_OPTIMIZER_EXACT_MAX)) {
            $result = ce_optimizer_qkp_solve($ctx, $candidates, $options);
        }
        if ($result === null) {
            $result = ce_optimizer_greedy_solve_interaction($ctx, $candidates, $options);
        }
    } elseif ($solver === 'exact' || ($solver === 'auto' && count($candidates) <= CE_OPTIMIZER_EXACT_MAX)) {
        $result = ce_optimizer_exact_solve($ctx, $candidates, $options);
    }
    if ($result === null) {
        $result = ce_optimizer_greedy_solve($ctx, $candidates, $options);
    }

    return array_merge(['risk_id' => $risk_id], $result);
}

/**
 * Interaction-aware greedy: rank by ΔR_adj(i|S), verify each pick via engine recompute.
 *
 * @param array<int, array<string, mixed>> $candidates
 * @return array<string, mixed>
 */
function ce_optimizer_greedy_solve_interaction(array $ctx, array $candidates, array $options): array
{
    require_once __DIR__ . '/ce_optimizer_interaction.php';
    require_once __DIR__ . '/ce_optimizer_constraints.php';

    $budget = max(0.0, (float) ($options['budget'] ?? INF));
    $constraints = (array) ($options['constraints'] ?? []);
    $top_k = (int) ($options['interaction_top_k'] ?? CE_OPT_INTERACTION_TOP_K_DEFAULT);

    if (!empty($options['precompute_interactions'])) {
        ce_opt_interaction_precompute_matrix($ctx, $candidates, $top_k, true);
    }

    $working_ctx = $ctx;
    $selected = [];
    $selected_ids = [];
    $total_cost = 0.0;
    $total_delta_r = 0.0;
    $rank = 0;
    $interaction_cache = [];

    while (true) {
        $best = null;
        $best_roi = -INF;

        foreach ($candidates as $cid => $candidate) {
            if (in_array((int) $cid, $selected_ids, true)) {
                continue;
            }

            $trial = ce_opt_constraints_expand_dependencies(
                array_merge($selected_ids, [(int) $cid]),
                $candidates,
                $constraints
            );
            $trial_cost = $total_cost + ce_optimizer_resolve_cost($candidate);
            foreach ($trial['added'] as $aid) {
                if (!in_array($aid, $selected_ids, true) && isset($candidates[$aid])) {
                    $trial_cost += ce_optimizer_resolve_cost($candidates[$aid]);
                }
            }
            if ($trial_cost > $budget + CE_OPTIMIZER_EPS) {
                continue;
            }
            if (!ce_opt_constraints_selection_valid($trial['ids'], $candidates, $constraints)) {
                continue;
            }
            if (!ce_opt_constraints_group_ok($trial['ids'], $candidates, $constraints)) {
                continue;
            }

            $adj = ce_opt_interaction_adjusted_marginal(
                $working_ctx,
                (array) $working_ctx['control_rows'],
                $candidate,
                $selected_ids,
                $candidates,
                $interaction_cache
            );

            // Authoritative marginal for this pick (engine truth)
            $verified = ce_optimizer_marginal_impact_candidate($working_ctx, $candidate);
            $roi = (float) ($adj['roi'] ?? 0);

            if ($roi > $best_roi || ($roi === $best_roi && ($verified['delta_r'] ?? 0) > ($best['delta_r'] ?? 0))) {
                $best = array_merge($verified, [
                    'delta_r_base' => $adj['delta_r_base'],
                    'interaction_adjustment' => $adj['interaction_adjustment'],
                    'overlap_with' => $adj['overlap_with'],
                    'synergy_with' => $adj['synergy_with'],
                    'dependencies_added' => $trial['added'],
                ]);
                $best_roi = $roi;
            }
        }

        if ($best === null || ((float) ($best['delta_r'] ?? 0) <= CE_OPTIMIZER_EPS && $best_roi <= CE_OPTIMIZER_EPS)) {
            break;
        }

        $cid = (int) $best['control_id'];
        $to_add = array_merge([$cid], array_diff((array) ($best['dependencies_added'] ?? []), $selected_ids));

        foreach ($to_add as $add_id) {
            if (in_array($add_id, $selected_ids, true) || !isset($candidates[$add_id])) {
                continue;
            }
            $add_cand = $candidates[$add_id];
            $add_impact = ($add_id === $cid)
                ? $best
                : ce_optimizer_marginal_impact_candidate($working_ctx, $add_cand);

            $cost = (float) ($add_impact['cost'] ?? 0);
            $rank++;
            $selected_ids[] = $add_id;
            $selected[] = array_merge($add_impact, [
                'rank' => $rank,
                'added_as_dependency' => $add_id !== $cid,
            ]);
            $total_cost += $cost;
            $total_delta_r += (float) ($add_impact['delta_r'] ?? 0);

            if (!function_exists('ce_optimization_candidate_to_row')) {
                require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
            }
            if (!function_exists('ce_optimization_merge_control_sets')) {
                require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
            }
            $new_row = ce_optimization_candidate_to_row($candidates[$add_id]);
            $merged = ce_optimization_merge_control_sets((array) $working_ctx['control_rows'], [$new_row]);
            $working_ctx['control_rows'] = $merged;
            $working_ctx['current_score'] = ce_optimizer_score_controls(
                (int) $working_ctx['classic_l'],
                (int) $working_ctx['classic_i'],
                $merged
            );
        }
    }

    $final_score = (float) $working_ctx['current_score'];

    return [
        'algorithm' => 'greedy_interaction',
        'selected_controls' => $selected,
        'total_cost' => round($total_cost, 2),
        'total_risk_reduction' => round($total_delta_r, 4),
        'baseline_score' => round((float) $ctx['current_score'], 2),
        'optimized_score' => round($final_score, 2),
        'budget' => is_finite($budget) ? round($budget, 2) : null,
        'budget_used_pct' => is_finite($budget) && $budget > CE_OPTIMIZER_EPS
            ? round(($total_cost / $budget) * 100.0, 2)
            : 0.0,
        'interaction_aware' => true,
    ];
}

/**
 * Quadratic knapsack (branch & bound, n≤20): max Σ ΔR_i x_i + Σ I_ij x_i x_j under budget.
 * Final score always recompute-verified.
 *
 * @param array<int, array<string, mixed>> $candidates
 */
function ce_optimizer_qkp_solve(array $ctx, array $candidates, array $options): ?array
{
    require_once __DIR__ . '/ce_optimizer_interaction.php';
    require_once __DIR__ . '/ce_optimizer_constraints.php';

    $ids = array_keys($candidates);
    sort($ids, SORT_NUMERIC);
    $n = count($ids);
    if ($n === 0 || $n > CE_OPTIMIZER_EXACT_MAX) {
        return null;
    }

    $budget = max(0.0, (float) ($options['budget'] ?? INF));
    $constraints = (array) ($options['constraints'] ?? []);
    $base_rows = (array) $ctx['control_rows'];
    $classic_l = (int) $ctx['classic_l'];
    $classic_i = (int) $ctx['classic_i'];
    $baseline = (float) $ctx['current_score'];

    $linear = [];
    $interaction_cache = [];
    foreach ($ids as $idx => $cid) {
        $linear[$idx] = ce_opt_interaction_marginal_add($ctx, $base_rows, $candidates[$cid]);
    }

    $quad = [];
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            $pair = ce_opt_interaction_get(
                $ctx,
                $candidates[$ids[$i]],
                $candidates[$ids[$j]],
                $base_rows,
                $interaction_cache,
                false
            );
            $quad[$i][$j] = (float) ($pair['interaction'] ?? 0);
        }
    }

    $best = null;
    $masks = 1 << $n;
    for ($mask = 0; $mask < $masks; $mask++) {
        $pick_idxs = [];
        $pick_ids = [];
        $cost = 0.0;
        for ($i = 0; $i < $n; $i++) {
            if (($mask & (1 << $i)) === 0) {
                continue;
            }
            $pick_idxs[] = $i;
            $cid = (int) $ids[$i];
            $pick_ids[] = $cid;
            $cost += ce_optimizer_resolve_cost($candidates[$cid]);
        }

        $expanded = ce_opt_constraints_expand_dependencies($pick_ids, $candidates, $constraints);
        $expanded_cost = 0.0;
        foreach ($expanded['ids'] as $eid) {
            if (isset($candidates[$eid])) {
                $expanded_cost += ce_optimizer_resolve_cost($candidates[$eid]);
            }
        }
        if ($expanded_cost > $budget + CE_OPTIMIZER_EPS) {
            continue;
        }
        if (!ce_opt_constraints_selection_valid($expanded['ids'], $candidates, $constraints)) {
            continue;
        }
        if (!ce_opt_constraints_group_ok($expanded['ids'], $candidates, $constraints)) {
            continue;
        }

        $obj = 0.0;
        foreach ($pick_idxs as $i) {
            $obj += $linear[$i];
        }
        $m = count($pick_idxs);
        for ($a = 0; $a < $m; $a++) {
            for ($b = $a + 1; $b < $m; $b++) {
                $i = $pick_idxs[$a];
                $j = $pick_idxs[$b];
                $lo = min($i, $j);
                $hi = max($i, $j);
                $obj += (float) ($quad[$lo][$hi] ?? 0);
            }
        }

        $score_key = [$obj, -$expanded_cost];
        if ($best === null || $score_key > $best['score_key']) {
            $best = ['score_key' => $score_key, 'pick_ids' => $expanded['ids'], 'objective' => $obj];
        }
    }

    if ($best === null) {
        return null;
    }

    if (!function_exists('ce_optimization_candidate_to_row')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }
    if (!function_exists('ce_optimization_merge_control_sets')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }

    $rows = [];
    foreach ($best['pick_ids'] as $cid) {
        if (isset($candidates[$cid])) {
            $rows[] = ce_optimization_candidate_to_row($candidates[$cid]);
        }
    }
    $merged = ce_optimization_merge_control_sets($base_rows, $rows);
    $score = ce_optimizer_score_controls($classic_l, $classic_i, $merged);
    $delta_r = $baseline - $score;

    $selected = [];
    $rank = 0;
    $working_ctx = $ctx;
    foreach ($best['pick_ids'] as $cid) {
        if (!isset($candidates[$cid])) {
            continue;
        }
        $rank++;
        $impact = ce_optimizer_marginal_impact_candidate($working_ctx, $candidates[$cid]);
        $selected[] = array_merge($impact, ['rank' => $rank]);
        $new_row = ce_optimization_candidate_to_row($candidates[$cid]);
        $merged_step = ce_optimization_merge_control_sets((array) $working_ctx['control_rows'], [$new_row]);
        $working_ctx['control_rows'] = $merged_step;
        $working_ctx['current_score'] = ce_optimizer_score_controls($classic_l, $classic_i, $merged_step);
    }

    $total_cost = 0.0;
    foreach ($best['pick_ids'] as $cid) {
        if (isset($candidates[$cid])) {
            $total_cost += ce_optimizer_resolve_cost($candidates[$cid]);
        }
    }

    return [
        'algorithm' => 'qkp',
        'selected_controls' => $selected,
        'total_cost' => round($total_cost, 2),
        'total_risk_reduction' => round($delta_r, 4),
        'qkp_objective' => round((float) $best['objective'], 4),
        'baseline_score' => round($baseline, 2),
        'optimized_score' => round($score, 2),
        'budget' => is_finite($budget) ? round($budget, 2) : null,
        'budget_used_pct' => is_finite($budget) && $budget > CE_OPTIMIZER_EPS
            ? round(($total_cost / $budget) * 100.0, 2)
            : 0.0,
        'interaction_aware' => true,
    ];
}
