<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_optimizer_solver.php';
require_once __DIR__ . '/ce_optimizer_constraints.php';

/**
 * Phase 3.3 — Pareto frontier (cost vs ΔR trade-offs).
 */

const CE_OPTIMIZER_FRONTIER_MAX_POINTS = 20;
const CE_OPTIMIZER_FRONTIER_SAMPLE_BUDGETS = 12;

/**
 * Load solver context + candidate pool for a risk.
 *
 * @return array{ctx: array, candidates: array<int, array>, constraints: array}|false
 */
function ce_optimizer_prepare_candidates(int $risk_id, array $options = [])
{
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

    $constraints = ce_opt_constraints_build(
        $candidates,
        (array) $ctx['controls'],
        (array) ($options['constraints'] ?? [])
    );

    return [
        'ctx' => $ctx,
        'candidates' => $candidates,
        'constraints' => $constraints,
    ];
}

/**
 * Score a candidate portfolio via engine recompute.
 *
 * @param int[] $pick_ids
 * @return array{cost: float, delta_r: float, optimized_score: float, controls: int[], selected_controls: array}
 */
function ce_optimizer_score_portfolio(array $ctx, array $candidates, array $pick_ids): array
{
    if (!function_exists('ce_optimization_candidate_to_row')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }
    if (!function_exists('ce_optimization_merge_control_sets')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }

    $classic_l = (int) $ctx['classic_l'];
    $classic_i = (int) $ctx['classic_i'];
    $baseline = (float) $ctx['current_score'];
    $rows = [];
    $cost = 0.0;
    $selected_controls = [];
    $working_ctx = $ctx;

    foreach ($pick_ids as $cid) {
        $cid = (int) $cid;
        if (!isset($candidates[$cid])) {
            continue;
        }
        $impact = ce_optimizer_marginal_impact_candidate($working_ctx, $candidates[$cid]);
        $selected_controls[] = $impact;
        $new_row = ce_optimization_candidate_to_row($candidates[$cid]);
        $rows[] = $new_row;
        $cost += ce_optimizer_resolve_cost($candidates[$cid]);
        $merged = ce_optimization_merge_control_sets((array) $working_ctx['control_rows'], [$new_row]);
        $working_ctx['control_rows'] = $merged;
        $working_ctx['current_score'] = ce_optimizer_score_controls($classic_l, $classic_i, $merged);
    }

    $merged_all = ce_optimization_merge_control_sets((array) $ctx['control_rows'], $rows);
    $optimized_score = ce_optimizer_score_controls($classic_l, $classic_i, $merged_all);
    $delta_r = round($baseline - $optimized_score, 4);

    return [
        'cost' => round($cost, 2),
        'delta_r' => $delta_r,
        'optimized_score' => round($optimized_score, 2),
        'baseline_score' => round($baseline, 2),
        'controls' => array_values(array_map('intval', $pick_ids)),
        'selected_controls' => $selected_controls,
    ];
}

/**
 * Enumerate valid portfolios (exact, n ≤ CE_OPTIMIZER_EXACT_MAX).
 *
 * @param array<int, array<string, mixed>> $candidates
 * @return array<int, array<string, mixed>>
 */
function ce_optimizer_frontier_enumerate(array $ctx, array $candidates, array $constraints, float $max_budget): array
{
    $ids = array_keys($candidates);
    sort($ids, SORT_NUMERIC);
    $n = count($ids);
    if ($n === 0) {
        return [ce_optimizer_score_portfolio($ctx, $candidates, [])];
    }

    $portfolios = [];
    $seen = [];
    $masks = 1 << $n;

    for ($mask = 0; $mask < $masks; $mask++) {
        $pick_ids = [];
        $cost = 0.0;
        for ($i = 0; $i < $n; $i++) {
            if (($mask & (1 << $i)) === 0) {
                continue;
            }
            $cid = (int) $ids[$i];
            $pick_ids[] = $cid;
            $cost += ce_optimizer_resolve_cost($candidates[$cid]);
        }
        if ($cost > $max_budget + CE_OPTIMIZER_EPS) {
            continue;
        }
        if (!ce_optimizer_constraints_ok($pick_ids, $candidates, $constraints)) {
            continue;
        }

        $key = implode(',', $pick_ids);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $portfolios[] = ce_optimizer_score_portfolio($ctx, $candidates, $pick_ids);
    }

    return $portfolios;
}

/**
 * Sample portfolios via greedy at multiple budget tiers.
 *
 * @param array<int, array<string, mixed>> $candidates
 * @return array<int, array<string, mixed>>
 */
function ce_optimizer_frontier_sample(array $ctx, array $candidates, array $constraints, float $max_budget): array
{
    $portfolios = [];
    $seen = [];
    $tiers = CE_OPTIMIZER_FRONTIER_SAMPLE_BUDGETS;

    $portfolios[] = ce_optimizer_score_portfolio($ctx, $candidates, []);
    $seen[''] = true;

    for ($t = 1; $t <= $tiers; $t++) {
        $budget = ($max_budget * $t) / $tiers;
        $result = ce_optimizer_greedy_solve($ctx, $candidates, [
            'budget' => $budget,
            'constraints' => $constraints,
        ]);
        $ids = array_map(static fn ($c) => (int) ($c['control_id'] ?? 0), (array) ($result['selected_controls'] ?? []));
        sort($ids, SORT_NUMERIC);
        $key = implode(',', $ids);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $portfolios[] = [
            'cost' => (float) ($result['total_cost'] ?? 0),
            'delta_r' => (float) ($result['total_risk_reduction'] ?? 0),
            'optimized_score' => (float) ($result['optimized_score'] ?? 0),
            'baseline_score' => (float) ($result['baseline_score'] ?? 0),
            'controls' => $ids,
            'selected_controls' => (array) ($result['selected_controls'] ?? []),
            'algorithm' => 'greedy_sample',
        ];
    }

    return $portfolios;
}

/**
 * Filter to Pareto-efficient points, sort by cost ASC, keep strictly increasing ΔR.
 *
 * @param array<int, array<string, mixed>> $portfolios
 * @return array<int, array<string, mixed>>
 */
function ce_optimizer_pareto_filter(array $portfolios): array
{
    if ($portfolios === []) {
        return [];
    }

    // Deduplicate by (cost, delta_r)
    $unique = [];
    foreach ($portfolios as $p) {
        $ck = round((float) ($p['cost'] ?? 0), 2) . ':' . round((float) ($p['delta_r'] ?? 0), 4);
        if (!isset($unique[$ck])) {
            $unique[$ck] = $p;
        }
    }
    $portfolios = array_values($unique);

    // Standard Pareto: maximize delta_r, minimize cost
    $efficient = [];
    $count = count($portfolios);
    for ($i = 0; $i < $count; $i++) {
        $a = $portfolios[$i];
        $dominated = false;
        $a_dr = (float) ($a['delta_r'] ?? 0);
        $a_cost = (float) ($a['cost'] ?? 0);
        for ($j = 0; $j < $count; $j++) {
            if ($i === $j) {
                continue;
            }
            $b = $portfolios[$j];
            $b_dr = (float) ($b['delta_r'] ?? 0);
            $b_cost = (float) ($b['cost'] ?? 0);
            if ($b_dr >= $a_dr - CE_OPTIMIZER_EPS && $b_cost <= $a_cost + CE_OPTIMIZER_EPS
                && ($b_dr > $a_dr + CE_OPTIMIZER_EPS || $b_cost < $a_cost - CE_OPTIMIZER_EPS)) {
                $dominated = true;
                break;
            }
        }
        if (!$dominated) {
            $efficient[] = $a;
        }
    }

    usort($efficient, static fn ($a, $b) => ((float) ($a['cost'] ?? 0)) <=> ((float) ($b['cost'] ?? 0)));

    // Keep chain where ΔR strictly increases with cost
    $chain = [];
    $prev_dr = -INF;
    foreach ($efficient as $p) {
        $dr = (float) ($p['delta_r'] ?? 0);
        if ($dr > $prev_dr + CE_OPTIMIZER_EPS || $chain === []) {
            $chain[] = $p;
            $prev_dr = $dr;
        }
    }

    return array_slice($chain, 0, CE_OPTIMIZER_FRONTIER_MAX_POINTS);
}

/**
 * Build Pareto frontier for a risk.
 *
 * @param array<string, mixed> $options budget, constraints, candidate_controls
 * @return array<string, mixed>|false
 */
function ce_optimizer_build_frontier(int $risk_id, array $options = [])
{
    $prepared = ce_optimizer_prepare_candidates($risk_id, $options);
    if ($prepared === false) {
        return false;
    }

    $ctx = $prepared['ctx'];
    $candidates = $prepared['candidates'];
    $constraints = $prepared['constraints'];

    if ($candidates === []) {
        return [
            'risk_id' => $risk_id,
            'error' => 'no_candidates',
            'frontier' => [],
            'baseline_score' => round((float) $ctx['current_score'], 2),
        ];
    }

    $max_budget = (float) ($options['budget'] ?? 0);
    if ($max_budget <= 0) {
        foreach ($candidates as $c) {
            $max_budget += ce_optimizer_resolve_cost($c);
        }
        $max_budget = max($max_budget, 10000.0);
    }

    $n = count($candidates);
    if ($n <= CE_OPTIMIZER_EXACT_MAX) {
        $portfolios = ce_optimizer_frontier_enumerate($ctx, $candidates, $constraints, $max_budget);
        $method = 'exact_enumeration';
    } else {
        $portfolios = ce_optimizer_frontier_sample($ctx, $candidates, $constraints, $max_budget);
        $method = 'greedy_sampling';
    }

    $frontier = ce_optimizer_pareto_filter($portfolios);

    return [
        'risk_id' => $risk_id,
        'baseline_score' => round((float) $ctx['current_score'], 2),
        'max_budget' => round($max_budget, 2),
        'candidate_count' => $n,
        'method' => $method,
        'frontier' => $frontier,
    ];
}
