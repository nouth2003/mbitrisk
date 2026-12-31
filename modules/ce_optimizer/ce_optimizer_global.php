<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_optimizer_frontier.php';

/**
 * Phase 3.3 — Cross-risk portfolio optimization (ΔR-based global knapsack).
 */

const CE_OPTIMIZER_GLOBAL_EXACT_MAX = 40;

/**
 * Build global candidate pool: (risk_id, control_id) → cost, delta_r.
 *
 * @param int[] $risk_ids
 * @return array{pool: array<int, array>, risks: array<int, array>, skipped: array<int, string>}
 */
function ce_optimizer_global_build_pool(array $risk_ids, array $options = []): array
{
    $pool = [];
    $risks = [];
    $skipped = [];
    $idx = 0;

    foreach ($risk_ids as $risk_id) {
        $risk_id = (int) $risk_id;
        if ($risk_id <= 0) {
            continue;
        }

        $prepared = ce_optimizer_prepare_candidates($risk_id, $options);
        if ($prepared === false) {
            $skipped[$risk_id] = 'risk_not_found';
            continue;
        }

        $ctx = $prepared['ctx'];
        $candidates = $prepared['candidates'];
        $risks[$risk_id] = [
            'ctx' => $ctx,
            'candidates' => $candidates,
            'constraints' => $prepared['constraints'],
            'baseline_score' => (float) $ctx['current_score'],
        ];

        if ($candidates === []) {
            $skipped[$risk_id] = 'no_candidates';
            continue;
        }

        foreach ($candidates as $cid => $candidate) {
            $impact = ce_optimizer_marginal_impact_candidate($ctx, $candidate);
            if ((float) ($impact['delta_r'] ?? 0) <= CE_OPTIMIZER_EPS) {
                continue;
            }
            $pool[$idx] = [
                'pool_id' => $idx,
                'risk_id' => $risk_id,
                'control_id' => (int) $cid,
                'name' => (string) ($impact['name'] ?? ''),
                'cost' => (float) ($impact['cost'] ?? 0),
                'delta_r' => (float) ($impact['delta_r'] ?? 0),
                'roi' => (float) ($impact['roi'] ?? 0),
                'candidate' => $candidate,
            ];
            $idx++;
        }
    }

    return ['pool' => $pool, 'risks' => $risks, 'skipped' => $skipped];
}

/**
 * Greedy global knapsack on flattened pool.
 *
 * @param array<int, array<string, mixed>> $pool
 */
function ce_optimizer_global_greedy(array $pool, float $budget, array $constraints): array
{
    $max_per_risk = isset($constraints['max_controls_per_risk'])
        ? (int) $constraints['max_controls_per_risk']
        : PHP_INT_MAX;

    usort($pool, static fn ($a, $b) => ($b['roi'] ?? 0) <=> ($a['roi'] ?? 0)
        ?: ($b['delta_r'] ?? 0) <=> ($a['delta_r'] ?? 0));

    $picked = [];
    $picked_ids = [];
    $risk_counts = [];
    $total_cost = 0.0;
    $total_delta_r = 0.0;

    foreach ($pool as $item) {
        $pid = (int) ($item['pool_id'] ?? 0);
        if (in_array($pid, $picked_ids, true)) {
            continue;
        }
        $rid = (int) ($item['risk_id'] ?? 0);
        $cost = (float) ($item['cost'] ?? 0);
        if ($total_cost + $cost > $budget + CE_OPTIMIZER_EPS) {
            continue;
        }
        if (($risk_counts[$rid] ?? 0) >= $max_per_risk) {
            continue;
        }

        $picked_ids[] = $pid;
        $picked[] = $item;
        $risk_counts[$rid] = ($risk_counts[$rid] ?? 0) + 1;
        $total_cost += $cost;
        $total_delta_r += (float) ($item['delta_r'] ?? 0);
    }

    return [
        'picked' => $picked,
        'total_cost' => round($total_cost, 2),
        'total_delta_r' => round($total_delta_r, 4),
        'algorithm' => 'global_greedy',
    ];
}

/**
 * Exact global knapsack (small pool only).
 *
 * @param array<int, array<string, mixed>> $pool
 */
function ce_optimizer_global_exact(array $pool, float $budget, array $constraints): ?array
{
    $n = count($pool);
    if ($n === 0 || $n > CE_OPTIMIZER_GLOBAL_EXACT_MAX) {
        return null;
    }

    $max_per_risk = isset($constraints['max_controls_per_risk'])
        ? (int) $constraints['max_controls_per_risk']
        : PHP_INT_MAX;

    $indexed = array_values($pool);
    $best = null;
    $masks = 1 << $n;

    for ($mask = 0; $mask < $masks; $mask++) {
        $picked = [];
        $cost = 0.0;
        $delta_r = 0.0;
        $risk_counts = [];

        for ($i = 0; $i < $n; $i++) {
            if (($mask & (1 << $i)) === 0) {
                continue;
            }
            $item = $indexed[$i];
            $rid = (int) ($item['risk_id'] ?? 0);
            $risk_counts[$rid] = ($risk_counts[$rid] ?? 0) + 1;
            if ($risk_counts[$rid] > $max_per_risk) {
                $cost = INF;
                break;
            }
            $cost += (float) ($item['cost'] ?? 0);
            $delta_r += (float) ($item['delta_r'] ?? 0);
            $picked[] = $item;
        }

        if ($cost > $budget + CE_OPTIMIZER_EPS) {
            continue;
        }

        $score_key = [$delta_r, -$cost];
        if ($best === null || $score_key > $best['score_key']) {
            $best = [
                'score_key' => $score_key,
                'picked' => $picked,
                'total_cost' => $cost,
                'total_delta_r' => $delta_r,
            ];
        }
    }

    if ($best === null) {
        return null;
    }

    return [
        'picked' => $best['picked'],
        'total_cost' => round((float) $best['total_cost'], 2),
        'total_delta_r' => round((float) $best['total_delta_r'], 4),
        'algorithm' => 'global_exact',
    ];
}

/**
 * Group picked items by risk and verify ΔR via engine recompute.
 *
 * @param array<int, array<string, mixed>> $picked
 * @param array<int, array<string, mixed>> $risks
 * @return array<int, array<string, mixed>>
 */
function ce_optimizer_global_verify_and_group(array $picked, array $risks): array
{
    if (!function_exists('ce_optimization_candidate_to_row')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }
    if (!function_exists('ce_optimization_merge_control_sets')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }

    $by_risk = [];
    foreach ($picked as $item) {
        $rid = (int) ($item['risk_id'] ?? 0);
        $by_risk[$rid][] = $item;
    }

    $portfolio = [];
    $verified_delta_r = 0.0;

    foreach ($by_risk as $risk_id => $items) {
        if (!isset($risks[$risk_id])) {
            continue;
        }
        $ctx = $risks[$risk_id]['ctx'];
        $candidates = $risks[$risk_id]['candidates'];
        $baseline = (float) $ctx['current_score'];
        $pick_ids = array_map(static fn ($i) => (int) ($i['control_id'] ?? 0), $items);
        $scored = ce_optimizer_score_portfolio($ctx, $candidates, $pick_ids);

        $portfolio[] = [
            'risk_id' => $risk_id,
            'controls' => $scored['controls'],
            'control_details' => $scored['selected_controls'],
            'cost' => $scored['cost'],
            'delta_r' => $scored['delta_r'],
            'baseline_score' => $scored['baseline_score'],
            'optimized_score' => $scored['optimized_score'],
        ];
        $verified_delta_r += $scored['delta_r'];
    }

    usort($portfolio, static fn ($a, $b) => ($b['delta_r'] ?? 0) <=> ($a['delta_r'] ?? 0));

    return [
        'portfolio' => $portfolio,
        'total_delta_r' => round($verified_delta_r, 4),
    ];
}

/**
 * Optimize global budget across multiple risks.
 *
 * @param int[] $risk_ids
 * @param array<string, mixed> $options budget, constraints
 * @return array<string, mixed>
 */
function ce_optimizer_optimize_global(array $risk_ids, array $options = []): array
{
    $risk_ids = array_values(array_unique(array_filter(array_map('intval', $risk_ids))));
    $budget = max(0.0, (float) ($options['budget'] ?? 0));
    $constraints = (array) ($options['constraints'] ?? []);

    if ($risk_ids === []) {
        return ['error' => 'no_risks'];
    }
    if ($budget <= 0) {
        return ['error' => 'budget_required'];
    }

    $built = ce_optimizer_global_build_pool($risk_ids, $options);
    $pool = $built['pool'];
    $risks = $built['risks'];

    if ($pool === []) {
        return [
            'error' => 'no_candidates',
            'skipped_risks' => $built['skipped'],
            'risk_ids' => $risk_ids,
        ];
    }

    $solver = strtolower((string) ($options['solver'] ?? 'auto'));
    $solve = null;
    if ($solver === 'exact' || ($solver === 'auto' && count($pool) <= CE_OPTIMIZER_GLOBAL_EXACT_MAX)) {
        $solve = ce_optimizer_global_exact($pool, $budget, $constraints);
    }
    if ($solve === null) {
        $solve = ce_optimizer_global_greedy($pool, $budget, $constraints);
    }

    $grouped = ce_optimizer_global_verify_and_group($solve['picked'], $risks);

    return [
        'risk_ids' => $risk_ids,
        'portfolio' => $grouped['portfolio'],
        'total_cost' => (float) $solve['total_cost'],
        'total_delta_r' => $grouped['total_delta_r'],
        'marginal_delta_r' => (float) $solve['total_delta_r'],
        'budget' => round($budget, 2),
        'budget_used_pct' => $budget > CE_OPTIMIZER_EPS
            ? round(((float) $solve['total_cost'] / $budget) * 100.0, 2)
            : 0.0,
        'algorithm' => (string) ($solve['algorithm'] ?? 'global_greedy'),
        'skipped_risks' => $built['skipped'],
        'pool_size' => count($pool),
    ];
}
