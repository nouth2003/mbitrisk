<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_analysis.php';

/** Max candidates for exhaustive subset search. */
const CE_OPTIMIZE_KNAPSACK_MAX = 20;

/** Max optional controls for brute-force combinations. */
const CE_OPTIMIZE_BRUTEFORCE_MAX = 20;

/**
 * @param array<string, mixed> $candidate
 * @return array<string, mixed>
 */
function ce_optimization_candidate_to_row(array $candidate): array
{
    $el = (float) ($candidate['effectiveness_likelihood'] ?? 0);
    $ei = (float) ($candidate['effectiveness_impact'] ?? 0);
    $applies = strtolower((string) ($candidate['applies_to'] ?? 'both'));

    if ($applies === 'l') {
        $ei = 0.0;
    } elseif ($applies === 'i') {
        $el = 0.0;
    }

    return [
        'control_id' => (int) ($candidate['control_id']),
        'effectiveness_likelihood' => max(0.0, min(1.0, $el)),
        'effectiveness_impact' => max(0.0, min(1.0, $ei)),
        'status' => 'current',
    ];
}

/**
 * @param array<int, array<string, mixed>> $existing
 * @param array<int, array<string, mixed>> $selected_rows
 * @return array<int, array<string, mixed>>
 */
function ce_optimization_merge_control_sets(array $existing, array $selected_rows): array
{
    $indexed = [];
    foreach ($existing as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $indexed[$cid] = $row;
        }
    }
    foreach ($selected_rows as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $indexed[$cid] = $row;
        }
    }

    return array_values($indexed);
}

/**
 * @param array<int, array<string, mixed>> $candidates
 * @return array<int, array<string, mixed>>
 */
function ce_optimization_index_candidates(array $candidates): array
{
    $indexed = [];
    foreach ($candidates as $c) {
        if (!is_array($c)) {
            continue;
        }
        $id = (int) ($c['control_id'] ?? 0);
        if ($id > 0) {
            $indexed[$id] = $c;
        }
    }

    return $indexed;
}

/**
 * @param int[] $selected_ids
 * @param array<int, array<string, mixed>> $candidate_index
 * @return array{ok: bool, total_cost: float, total_time: int, reason?: string}
 */
function ce_optimization_check_constraints(
    array $selected_ids,
    array $candidate_index,
    array $constraints
): array {
    $must_include = array_map('intval', $constraints['must_include'] ?? []);
    $must_exclude = array_flip(array_map('intval', $constraints['must_exclude'] ?? []));
    $budget_max = isset($constraints['budget_max']) ? (float) $constraints['budget_max'] : INF;
    $max_controls = isset($constraints['max_controls']) ? (int) $constraints['max_controls'] : PHP_INT_MAX;
    $time_max = isset($constraints['time_max']) ? (int) $constraints['time_max'] : PHP_INT_MAX;

    $selected_set = array_flip($selected_ids);

    foreach ($must_include as $mid) {
        if ($mid > 0 && !isset($selected_set[$mid])) {
            return ['ok' => false, 'total_cost' => 0.0, 'total_time' => 0, 'reason' => 'must_include'];
        }
    }

    $total_cost = 0.0;
    $total_time = 0;
    $count = 0;

    foreach ($selected_ids as $cid) {
        if ($cid <= 0 || isset($must_exclude[$cid])) {
            return ['ok' => false, 'total_cost' => 0.0, 'total_time' => 0, 'reason' => 'must_exclude'];
        }
        if (!isset($candidate_index[$cid])) {
            continue;
        }
        $c = $candidate_index[$cid];
        $total_cost += (float) ($c['cost'] ?? 0);
        $total_time += (int) ($c['implementation_time'] ?? 0);
        $count++;
    }

    if ($total_cost > $budget_max + 1e-9) {
        return ['ok' => false, 'total_cost' => $total_cost, 'total_time' => $total_time, 'reason' => 'budget'];
    }
    if ($count > $max_controls) {
        return ['ok' => false, 'total_cost' => $total_cost, 'total_time' => $total_time, 'reason' => 'max_controls'];
    }
    if ($total_time > $time_max) {
        return ['ok' => false, 'total_cost' => $total_cost, 'total_time' => $total_time, 'reason' => 'time'];
    }

    return ['ok' => true, 'total_cost' => $total_cost, 'total_time' => $total_time];
}

/**
 * Evaluate merged control set (recomputes CE; does not use stored scores).
 *
 * @param array<string, mixed> $context from ce_optimization_load_context
 * @param int[] $selected_candidate_ids
 * @return array<string, mixed>|false
 */
function ce_evaluate_control_set(array $context, array $selected_candidate_ids)
{
    $candidate_index = $context['candidate_index'];
    $rows = [];
    foreach ($selected_candidate_ids as $cid) {
        $cid = (int) $cid;
        if ($cid <= 0 || !isset($candidate_index[$cid])) {
            continue;
        }
        $rows[] = ce_optimization_candidate_to_row($candidate_index[$cid]);
    }

    $merged = ce_optimization_merge_control_sets($context['existing_current'], $rows);
    $pipeline = ce_recompute_from_controls(
        (int) $context['classicL'],
        (int) $context['classicI'],
        $merged,
        $context['existing_planned']
    );

    $risk_score = (float) $pipeline['current']['score'];
    $baseline_score = (float) $context['baseline_score'];
    $risk_reduction = round($baseline_score - $risk_score, 6);

    $check = ce_optimization_check_constraints($selected_candidate_ids, $candidate_index, $context['constraints']);
    $total_cost = $check['total_cost'];
    $total_time = $check['total_time'];
    $efficiency = $total_cost > 1e-9 ? round($risk_reduction / $total_cost, 6) : ($risk_reduction > 0 ? INF : 0.0);

    $target_risk = isset($context['constraints']['target_risk_score'])
        ? (float) $context['constraints']['target_risk_score']
        : null;
    $meets_target = $target_risk === null ? null : ($risk_score <= $target_risk + 1e-9);

    return [
        'controls' => array_values(array_map('intval', $selected_candidate_ids)),
        'total_cost' => $total_cost,
        'total_time' => $total_time,
        'risk_score' => $risk_score,
        'risk_reduction' => $risk_reduction,
        'efficiency' => is_finite($efficiency) ? $efficiency : PHP_FLOAT_MAX,
        'meets_target' => $meets_target,
        'feasible' => $check['ok'],
        'CE_L' => (float) ce_compute_ce($merged, 'likelihood', ['mode' => CE_COMPUTE_MODE_PRODUCT]),
        'CE_I' => (float) ce_compute_ce($merged, 'impact', ['mode' => CE_COMPUTE_MODE_PRODUCT]),
    ];
}

/**
 * @return array<string, mixed>|false
 */
function ce_optimization_load_context(int $risk_id, array $candidate_controls, array $constraints)
{
    $base = ce_analysis_load_base($risk_id);
    if ($base === false) {
        return false;
    }

    $scores = get_risk_scores($risk_id);
    if ($scores === false) {
        return false;
    }

    return [
        'risk_id' => (int) $scores['risk_id'],
        'classicL' => (int) $base['classicL'],
        'classicI' => (int) $base['classicI'],
        'existing_current' => $base['current_controls'],
        'existing_planned' => $base['planned_controls'],
        'baseline_score' => (float) $scores['current']['score'],
        'candidate_index' => ce_optimization_index_candidates($candidate_controls),
        'constraints' => $constraints,
    ];
}

/**
 * Generate subset indices 0..n-1 (each subset respects max size).
 *
 * @return array<int, array<int, int>>
 */
function ce_generate_combinations(int $n, int $max_size): array
{
    if ($n <= 0) {
        return [[]];
    }
    $max_size = min($max_size, $n);
    $subsets = [];
    $total = 1 << $n;
    for ($mask = 0; $mask < $total; $mask++) {
        $subset = [];
        for ($i = 0; $i < $n; $i++) {
            if (($mask & (1 << $i)) !== 0) {
                $subset[] = $i;
            }
        }
        if (count($subset) <= $max_size) {
            $subsets[] = $subset;
        }
    }

    return $subsets;
}

/**
 * @param array<string, mixed> $context
 * @param int[] $optional_ids
 * @return array<string, mixed>|false
 */
function ce_greedy_select(array $context, array $optional_ids)
{
    $must_include = array_map('intval', $context['constraints']['must_include'] ?? []);
    $selected = array_values(array_unique(array_merge($must_include, [])));
    $selected = array_values(array_filter($selected, static function ($id) use ($context) {
        return $id > 0 && isset($context['candidate_index'][$id]);
    }));

    $target_risk = isset($context['constraints']['target_risk_score'])
        ? (float) $context['constraints']['target_risk_score']
        : null;

    $improved = true;
    while ($improved) {
        $improved = false;
        $best_id = 0;
        $best_efficiency = -1.0;
        $current_eval = ce_evaluate_control_set($context, $selected);
        $current_reduction = $current_eval ? (float) $current_eval['risk_reduction'] : 0.0;

        foreach ($optional_ids as $cid) {
            $cid = (int) $cid;
            if (in_array($cid, $selected, true)) {
                continue;
            }
            $trial = $selected;
            $trial[] = $cid;
            $check = ce_optimization_check_constraints($trial, $context['candidate_index'], $context['constraints']);
            if (!$check['ok']) {
                continue;
            }
            $eval = ce_evaluate_control_set($context, $trial);
            if ($eval === false || !$eval['feasible']) {
                continue;
            }
            $marginal_reduction = (float) $eval['risk_reduction'] - $current_reduction;
            $cost = (float) ($context['candidate_index'][$cid]['cost'] ?? 0);
            $marginal_eff = $cost > 1e-9 ? $marginal_reduction / $cost : $marginal_reduction;
            if ($marginal_eff > $best_efficiency) {
                $best_efficiency = $marginal_eff;
                $best_id = $cid;
            }
        }

        if ($best_id > 0 && $best_efficiency > 0) {
            $selected[] = $best_id;
            $improved = true;
            if ($target_risk !== null) {
                $eval = ce_evaluate_control_set($context, $selected);
                if ($eval && $eval['meets_target']) {
                    break;
                }
            }
        }
    }

    return ce_evaluate_control_set($context, $selected);
}

/**
 * @param array<string, mixed> $context
 * @param array<string, mixed> $solution
 * @return array<string, mixed>|false
 */
function ce_local_search_improvement(array $context, array $solution)
{
    if (empty($solution['controls'])) {
        return $solution;
    }

    $selected = $solution['controls'];
    $best = $solution;
    $all_ids = array_keys($context['candidate_index']);
    $must_include = array_flip(array_map('intval', $context['constraints']['must_include'] ?? []));
    $improved = true;
    $iterations = 0;

    while ($improved && $iterations < 50) {
        $improved = false;
        $iterations++;

        foreach ($selected as $cid) {
            if (isset($must_include[$cid])) {
                continue;
            }
            $trial = array_values(array_filter($selected, static function ($x) use ($cid) {
                return (int) $x !== (int) $cid;
            }));
            $check = ce_optimization_check_constraints($trial, $context['candidate_index'], $context['constraints']);
            if (!$check['ok']) {
                continue;
            }
            $eval = ce_evaluate_control_set($context, $trial);
            if ($eval && $eval['feasible'] && (float) $eval['efficiency'] >= (float) $best['efficiency']) {
                $best = $eval;
                $selected = $trial;
                $improved = true;
            }
        }

        foreach ($all_ids as $add_id) {
            $add_id = (int) $add_id;
            if (in_array($add_id, $selected, true)) {
                continue;
            }
            foreach ($selected as $remove_id) {
                if (isset($must_include[$remove_id])) {
                    continue;
                }
                $trial = array_values(array_filter($selected, static function ($x) use ($remove_id) {
                    return (int) $x !== (int) $remove_id;
                }));
                $trial[] = $add_id;
                $check = ce_optimization_check_constraints($trial, $context['candidate_index'], $context['constraints']);
                if (!$check['ok']) {
                    continue;
                }
                $eval = ce_evaluate_control_set($context, $trial);
                if ($eval && $eval['feasible'] && (float) $eval['efficiency'] > (float) $best['efficiency']) {
                    $best = $eval;
                    $selected = $trial;
                    $improved = true;
                }
            }
        }
    }

    return $best;
}

/**
 * @param array<string, mixed> $eval
 * @param array<string, mixed> $context
 * @return array<int, array<string, string>>
 */
function ce_optimization_explain_selection(array $eval, array $context): array
{
    $why = [];
    $selected = $eval['controls'] ?? [];
    $baseline = (float) $context['baseline_score'];

    foreach ($selected as $cid) {
        $cid = (int) $cid;
        if ($cid <= 0 || !isset($context['candidate_index'][$cid])) {
            continue;
        }
        $without = array_values(array_filter($selected, static function ($x) use ($cid) {
            return (int) $x !== $cid;
        }));
        $eval_without = ce_evaluate_control_set($context, $without);
        $score_without = $eval_without ? (float) $eval_without['risk_score'] : $baseline;
        $delta = round($score_without - (float) $eval['risk_score'], 4);
        $c = $context['candidate_index'][$cid];
        $applies = (string) ($c['applies_to'] ?? 'both');
        $type = (string) ($c['type'] ?? 'control');
        $why[] = [
            'control_id' => (string) $cid,
            'reason' => "Removing control raises raw score by {$delta}; applies_to={$applies}, type={$type}",
        ];
    }

    return $why;
}

/**
 * @param array<string, mixed> $a
 * @param array<string, mixed> $b
 */
function ce_optimization_solution_key(array $a, array $b): bool
{
    $ca = $a['controls'] ?? [];
    $cb = $b['controls'] ?? [];
    sort($ca);
    sort($cb);

    return $ca === $cb;
}

/**
 * @param array<int, array<string, mixed>> $pool
 */
function ce_optimization_push_solution(array &$pool, ?array $solution, array $context): void
{
    if ($solution === false || $solution === null || empty($solution['feasible'])) {
        return;
    }
    foreach ($pool as $existing) {
        if (ce_optimization_solution_key($existing, $solution)) {
            return;
        }
    }
    $pool[] = [
        'controls' => $solution['controls'],
        'total_cost' => $solution['total_cost'],
        'total_time' => $solution['total_time'],
        'risk_score' => $solution['risk_score'],
        'risk_reduction' => $solution['risk_reduction'],
        'efficiency' => $solution['efficiency'],
        'meets_target' => $solution['meets_target'],
        'why_selected' => ce_optimization_explain_selection($solution, $context),
    ];
}

/**
 * Recommend optimal control subset under constraints.
 *
 * @param array<int, array<string, mixed>> $candidate_controls
 * @return array<string, mixed>
 */
function ce_optimize_controls(int $risk_id, array $candidate_controls, array $constraints): array
{
    $context = ce_optimization_load_context($risk_id, $candidate_controls, $constraints);
    if ($context === false) {
        return ['error' => 'risk_not_found', 'solutions' => []];
    }

    $candidate_index = $context['candidate_index'];
    $must_include = array_map('intval', $constraints['must_include'] ?? []);
    $must_exclude = array_flip(array_map('intval', $constraints['must_exclude'] ?? []));
    $max_controls = isset($constraints['max_controls']) ? (int) $constraints['max_controls'] : PHP_INT_MAX;

    $optional_ids = [];
    foreach (array_keys($candidate_index) as $cid) {
        if (isset($must_exclude[$cid])) {
            continue;
        }
        if (!in_array($cid, $must_include, true)) {
            $optional_ids[] = $cid;
        }
    }

    $pool = [];
    $n = count($candidate_index);
    $strategy = strtolower((string) ($constraints['strategy'] ?? 'auto'));
    if (!in_array($strategy, ['auto', 'greedy', 'optimal'], true)) {
        $strategy = 'auto';
    }

    $run_bruteforce = ($strategy === 'auto' || $strategy === 'optimal')
        && $n <= CE_OPTIMIZE_KNAPSACK_MAX;
    $run_greedy = ($strategy === 'auto' || $strategy === 'greedy')
        || ($strategy === 'optimal' && !$run_bruteforce);

    if ($run_bruteforce) {
        $optional_for_bf = $optional_ids;
        if (count($optional_for_bf) > CE_OPTIMIZE_BRUTEFORCE_MAX) {
            $optional_for_bf = array_slice($optional_for_bf, 0, CE_OPTIMIZE_BRUTEFORCE_MAX);
        }
        $index_map = array_values($optional_for_bf);
        $subsets = ce_generate_combinations(count($index_map), max(0, $max_controls - count($must_include)));

        foreach ($subsets as $subset) {
            $selected = $must_include;
            foreach ($subset as $idx) {
                $selected[] = $index_map[$idx];
            }
            $selected = array_values(array_unique($selected));
            $eval = ce_evaluate_control_set($context, $selected);
            ce_optimization_push_solution($pool, $eval ?: null, $context);
        }
    }

    if ($run_greedy) {
        $greedy = ce_greedy_select($context, $optional_ids);
        if ($greedy) {
            $improved = ce_local_search_improvement($context, $greedy);
            ce_optimization_push_solution($pool, $improved ?: $greedy, $context);
        }
        if ($strategy === 'auto' && $n > CE_OPTIMIZE_KNAPSACK_MAX) {
            $greedy2 = ce_greedy_select($context, $optional_ids);
            if ($greedy2) {
                $improved2 = ce_local_search_improvement($context, $greedy2);
                ce_optimization_push_solution($pool, $improved2 ?: $greedy2, $context);
            }
        }
    }

    usort($pool, static function ($a, $b) {
        $ea = (float) $a['efficiency'];
        $eb = (float) $b['efficiency'];
        if ($ea !== $eb) {
            return $eb <=> $ea;
        }

        return (float) $b['risk_reduction'] <=> (float) $a['risk_reduction'];
    });

    $solutions = array_slice($pool, 0, 3);

    $strategy_used = $strategy;
    if ($strategy === 'auto') {
        $strategy_used = $n <= CE_OPTIMIZE_KNAPSACK_MAX ? 'knapsack+greedy' : 'greedy+local_search';
    }

    $response = [
        'risk_id' => $context['risk_id'],
        'baseline_score' => $context['baseline_score'],
        'strategy' => $strategy_used,
        'solutions' => $solutions,
    ];

    if (!empty($constraints['simulate'])) {
        $all_ids = array_keys($candidate_index);
        $none_eval = ce_evaluate_control_set($context, $must_include);
        $all_eval = ce_evaluate_control_set($context, $all_ids);
        $response['what_if'] = [
            'no_new_controls' => [
                'controls' => $must_include,
                'risk_score' => $none_eval['risk_score'] ?? $context['baseline_score'],
                'risk_reduction' => $none_eval['risk_reduction'] ?? 0.0,
            ],
            'all_candidates' => [
                'controls' => $all_ids,
                'risk_score' => $all_eval['risk_score'] ?? null,
                'risk_reduction' => $all_eval['risk_reduction'] ?? null,
            ],
        ];
    }

    return $response;
}
