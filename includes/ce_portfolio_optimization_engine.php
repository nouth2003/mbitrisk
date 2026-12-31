<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.2d — Multi-risk portfolio optimization (P-Core product CE + P6.2c marginal gain).
 */

require_once __DIR__ . '/ce_optimization_engine.php';

const CE_PORTFOLIO_BEAM_WIDTH = 5;
const CE_PORTFOLIO_SATURATION_THRESHOLD = 0.85;

/**
 * Global control key (numeric id or ISO ref e.g. A.8.16).
 *
 * @param array<string, mixed> $candidate
 */
function ce_portfolio_control_key(array $candidate): string
{
    $raw = $candidate['control_id'] ?? '';
    if (is_string($raw) && trim($raw) !== '' && !is_numeric($raw)) {
        return 'map:' . strtolower(trim($raw));
    }
    $cid = (int) $raw;
    if ($cid > 0) {
        return 'id:' . $cid;
    }
    $map = (string) ($candidate['mapping_key'] ?? $candidate['iso_ref'] ?? $candidate['pattern_id'] ?? '');
    if ($map !== '') {
        return 'map:' . strtolower($map);
    }

    return 'hash:' . md5(json_encode($candidate));
}

/**
 * @return int|string
 */
function ce_portfolio_display_control_id(array $candidate)
{
    $raw = $candidate['control_id'] ?? 0;
    if (is_string($raw) && trim($raw) !== '') {
        return $raw;
    }

    return (int) $raw;
}

/**
 * @param array<string, mixed> $candidate
 * @return array<string, mixed>
 */
function ce_portfolio_candidate_to_row(array $candidate): array
{
    $row = ce_opt_engine_candidate_to_row($candidate);
    $raw = $candidate['control_id'] ?? 0;
    if (is_string($raw) && trim($raw) !== '' && !is_numeric($raw)) {
        $row['control_id'] = abs(crc32(strtolower(trim($raw)))) ?: 1;
        $row['iso_ref'] = trim($raw);
        $row['mapping_key'] = trim($raw);
    } elseif ((int) ($row['control_id'] ?? 0) <= 0) {
        $row['control_id'] = abs(crc32(ce_portfolio_control_key($candidate))) ?: 1;
    }

    return $row;
}

/**
 * Portfolio CE via P-Core ce_compute_ce() — product model on L/I combined metric.
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_portfolio_risk_ce(array $controls, bool $raw = false): float
{
    if ($controls === []) {
        return 0.0;
    }
    if ($raw) {
        return ce_opt_engine_combined_ce_raw($controls);
    }
    $el = (float) ce_compute_ce($controls, 'likelihood', ['mode' => CE_COMPUTE_MODE_PRODUCT]);
    $ei = (float) ce_compute_ce($controls, 'impact', ['mode' => CE_COMPUTE_MODE_PRODUCT]);

    return round(1.0 - (1.0 - $el) * (1.0 - $ei), 4);
}

/**
 * @param array<int, array<string, mixed>> $risks_input
 * @return array<string, mixed>
 */
function ce_portfolio_init_state(array $risks_input, array $params): array
{
    $constraints = (array) ($params['constraints'] ?? []);
    $budget = max(0.0, (float) ($params['budget'] ?? 0));

    $forbidden_keys = [];
    foreach ((array) ($constraints['forbidden_controls'] ?? []) as $fc) {
        if (is_array($fc)) {
            $forbidden_keys[ce_portfolio_control_key($fc)] = true;
        } elseif (is_string($fc) && trim($fc) !== '') {
            $forbidden_keys['map:' . strtolower(trim($fc))] = true;
            if (is_numeric($fc)) {
                $forbidden_keys['id:' . (int) $fc] = true;
            }
        } elseif (is_numeric($fc)) {
            $forbidden_keys['id:' . (int) $fc] = true;
        }
    }

    $risks = [];
    foreach ($risks_input as $risk_row) {
        if (!is_array($risk_row)) {
            continue;
        }
        $risk_id = (int) ($risk_row['risk_id'] ?? 0);
        if ($risk_id <= 0) {
            continue;
        }
        $current = (array) ($risk_row['current_controls'] ?? []);
        $candidate_map = [];
        foreach ((array) ($risk_row['candidate_controls'] ?? []) as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $candidate_map[ce_portfolio_control_key($candidate)] = $candidate;
        }
        ksort($candidate_map);

        $baseline_raw = isset($risk_row['current_ce']) && is_numeric($risk_row['current_ce'])
            ? (float) $risk_row['current_ce']
            : ce_portfolio_risk_ce($current, true);

        $risks[$risk_id] = [
            'risk_id' => $risk_id,
            'current_controls' => $current,
            'candidates' => $candidate_map,
            'baseline_ce_raw' => round($baseline_raw, 6),
            'baseline_ce' => ce_portfolio_risk_ce($current, false),
            'risk_weight' => max(0.0, (float) ($risk_row['risk_weight'] ?? 1.0)),
            'asset_weight' => max(0.0, (float) ($risk_row['asset_weight'] ?? 1.0)),
            'inherent_risk_score' => (float) ($risk_row['inherent_risk_score'] ?? 0),
            'selected_count' => 0,
            'portfolio_gain' => 0.0,
        ];
    }
    ksort($risks, SORT_NUMERIC);

    return [
        'risks' => $risks,
        'budget' => $budget,
        'budget_remaining' => $budget,
        'total_cost' => 0.0,
        'total_portfolio_gain' => 0.0,
        'global_selected_keys' => [],
        'global_rows' => [],
        'selected_controls' => [],
        'excluded_controls' => [],
        'forbidden_keys' => $forbidden_keys,
        'constraints' => $constraints,
        'metric' => (string) ($params['metric'] ?? 'combined'),
        'allow_degrading' => !empty($params['allow_degrading']),
        'max_controls_per_risk' => isset($constraints['max_controls_per_risk'])
            ? (int) $constraints['max_controls_per_risk']
            : PHP_INT_MAX,
        'priority_risks' => array_map('intval', (array) ($constraints['priority_risks'] ?? [])),
        'min_risk_coverage' => (float) ($constraints['min_risk_coverage'] ?? 0.0),
        'explain' => !empty($params['explain']),
        'explain_trace' => [],
    ];
}

/**
 * Record exclusion (explain + excluded_controls).
 *
 * @param array<string, mixed> $state
 */
function ce_portfolio_record_exclusion(array &$state, $control_id, int $risk_id, string $reason): void
{
    $state['excluded_controls'][] = [
        'control_id' => $control_id,
        'risk_id' => $risk_id,
        'reason' => $reason,
    ];
    if (!empty($state['explain'])) {
        $state['explain_trace'][] = [
            'type' => 'rejection',
            'control_id' => $control_id,
            'risk_id' => $risk_id,
            'reason' => $reason,
        ];
    }
}

/**
 * Marginal ΔCE for portfolio pair — delegates to P6.2c ce_opt_engine_marginal_gain().
 *
 * @return array<string, mixed>
 */
function ce_portfolio_marginal_gain(array $current_controls, array $candidate, array $options = []): array
{
    $prepared = $candidate;
    $prepared['control_id'] = ce_portfolio_candidate_to_row($candidate)['control_id'];

    return ce_opt_engine_marginal_gain($current_controls, $prepared, $options);
}

/**
 * Flatten risk×control pairs with weighted marginal scores.
 *
 * @return array<int, array<string, mixed>>
 */
function ce_portfolio_flatten_pairs(array &$state, ?array $risk_filter = null, ?int $iteration = null): array
{
    $pairs = [];
    $opt = [
        'metric' => (string) ($state['metric'] ?? 'combined'),
        'allow_degrading' => !empty($state['allow_degrading']),
    ];

    foreach ($state['risks'] as $risk_id => $risk) {
        if ($risk_filter !== null && !in_array((int) $risk_id, $risk_filter, true)) {
            continue;
        }
        if ((int) ($risk['selected_count'] ?? 0) >= (int) $state['max_controls_per_risk']) {
            continue;
        }

        foreach ((array) ($risk['candidates'] ?? []) as $key => $candidate) {
            $display_id = ce_portfolio_display_control_id($candidate);
            $rid = (int) $risk_id;

            if (isset($state['global_selected_keys'][$key])) {
                if (!empty($state['explain']) && $iteration !== null) {
                    ce_portfolio_record_exclusion($state, $display_id, $rid, 'duplicate');
                }
                continue;
            }
            if (!empty($state['forbidden_keys'][$key])) {
                ce_portfolio_record_exclusion($state, $display_id, $rid, 'forbidden');
                continue;
            }

            $gain = ce_portfolio_marginal_gain((array) $risk['current_controls'], $candidate, $opt);

            if ($gain['is_degrading'] && empty($state['allow_degrading'])) {
                ce_portfolio_record_exclusion($state, $display_id, $rid, 'degrading');
                continue;
            }
            if ((float) ($gain['delta_ce'] ?? 0) <= CE_OPT_ENGINE_EPS && empty($state['allow_degrading'])) {
                ce_portfolio_record_exclusion($state, $display_id, $rid, 'low_efficiency');
                continue;
            }

            $rw = (float) ($risk['risk_weight'] ?? 1.0);
            $aw = (float) ($risk['asset_weight'] ?? 1.0);
            $delta = (float) ($gain['delta_ce'] ?? 0);
            $weighted = round($delta * $rw * $aw, 6);
            $cost = max(0.0, (float) ($candidate['cost'] ?? 0));
            $efficiency = $cost > CE_OPT_ENGINE_EPS ? $weighted / $cost : ($weighted > 0 ? INF : 0.0);

            $pairs[] = [
                'risk_id' => $rid,
                'control_key' => $key,
                'control_id' => $display_id,
                'candidate' => $candidate,
                'delta_ce' => $delta,
                'weighted_delta' => $weighted,
                'cost' => $cost,
                'efficiency' => round((float) $efficiency, 8),
                'weighted_score' => round((float) $efficiency, 8),
            ];
        }
    }

    return ce_portfolio_sort_pairs($pairs);
}

/**
 * Deterministic sort: efficiency DESC, control_id ASC, risk_id ASC.
 *
 * @param array<int, array<string, mixed>> $pairs
 * @return array<int, array<string, mixed>>
 */
function ce_portfolio_sort_pairs(array $pairs): array
{
    usort($pairs, static function (array $a, array $b): int {
        $ea = (float) ($a['efficiency'] ?? 0);
        $eb = (float) ($b['efficiency'] ?? 0);
        if (abs($ea - $eb) > CE_OPT_ENGINE_EPS) {
            return $eb <=> $ea;
        }
        $ca = (string) ($a['control_id'] ?? '');
        $cb = (string) ($b['control_id'] ?? '');
        $cmp = strcmp($ca, $cb);
        if ($cmp !== 0) {
            return $cmp;
        }

        return (int) ($a['risk_id'] ?? 0) <=> (int) ($b['risk_id'] ?? 0);
    });

    return $pairs;
}

/**
 * Apply control globally — cost once, CE propagates to all affected risks.
 *
 * @return array<string, mixed>|null
 */
function ce_portfolio_apply_selection(array &$state, array $pair, int $rank): ?array
{
    $key = (string) ($pair['control_key'] ?? '');
    if ($key === '' || isset($state['global_selected_keys'][$key])) {
        return null;
    }

    $cost = (float) ($pair['cost'] ?? 0);
    if ($cost > (float) $state['budget_remaining'] + CE_OPT_ENGINE_EPS) {
        ce_portfolio_record_exclusion(
            $state,
            $pair['control_id'] ?? 0,
            (int) ($pair['risk_id'] ?? 0),
            'over_budget'
        );

        return null;
    }

    $row = ce_portfolio_candidate_to_row((array) ($pair['candidate'] ?? []));
    $state['global_selected_keys'][$key] = true;
    $state['global_rows'][$key] = $row;
    $state['budget_remaining'] -= $cost;
    $state['total_cost'] += $cost;

    $global_delta_ce = 0.0;
    $total_weighted_delta = 0.0;
    $per_risk_impacts = [];
    $primary_risk_id = (int) ($pair['risk_id'] ?? 0);

    foreach ($state['risks'] as $risk_id => &$risk) {
        if (!isset($risk['candidates'][$key])) {
            continue;
        }
        if ((int) ($risk['selected_count'] ?? 0) >= (int) $state['max_controls_per_risk']) {
            continue;
        }

        $before = ce_portfolio_risk_ce((array) $risk['current_controls'], true);
        $risk['current_controls'] = ce_optimization_merge_control_sets(
            (array) $risk['current_controls'],
            [$row]
        );
        $after = ce_portfolio_risk_ce((array) $risk['current_controls'], true);
        $delta = round($after - $before, 6);

        if ($delta <= CE_OPT_ENGINE_EPS && empty($state['allow_degrading'])) {
            continue;
        }

        $rw = (float) ($risk['risk_weight'] ?? 1.0);
        $aw = (float) ($risk['asset_weight'] ?? 1.0);
        $weighted = round($delta * $rw * $aw, 6);
        $global_delta_ce += $delta;
        $total_weighted_delta += $weighted;
        $risk['portfolio_gain'] = round((float) ($risk['portfolio_gain'] ?? 0) + $weighted, 6);
        $risk['selected_count'] = (int) ($risk['selected_count'] ?? 0) + 1;
        $per_risk_impacts[] = [
            'risk_id' => (int) $risk_id,
            'delta_ce' => $delta,
            'weighted_delta' => $weighted,
            'ce_after' => round($after, 6),
        ];
        unset($risk['candidates'][$key]);
    }
    unset($risk);

    if ($per_risk_impacts === []) {
        unset($state['global_selected_keys'][$key]);
        unset($state['global_rows'][$key]);
        $state['budget_remaining'] += $cost;
        $state['total_cost'] -= $cost;

        return null;
    }

    $state['total_portfolio_gain'] = round((float) $state['total_portfolio_gain'] + $total_weighted_delta, 6);

    $record = [
        'risk_id' => $primary_risk_id,
        'control_id' => $pair['control_id'] ?? 0,
        'control_key' => $key,
        'delta_ce' => round((float) ($pair['delta_ce'] ?? 0), 6),
        'global_delta_ce' => round($global_delta_ce, 6),
        'weighted_delta' => round($total_weighted_delta, 6),
        'per_risk_impacts' => $per_risk_impacts,
        'cost' => round($cost, 4),
        'efficiency' => round((float) ($pair['efficiency'] ?? 0), 6),
        'rank' => $rank,
    ];
    $state['selected_controls'][] = $record;

    if (!empty($state['explain'])) {
        $state['explain_trace'][] = [
            'type' => 'selection',
            'rank' => $rank,
            'control_id' => $pair['control_id'] ?? 0,
            'risk_id' => $primary_risk_id,
            'global_delta_ce' => $record['global_delta_ce'],
            'weighted_delta' => $record['weighted_delta'],
            'cost' => $record['cost'],
            'per_risk_impacts' => $per_risk_impacts,
        ];
    }

    return $record;
}

/**
 * Global greedy — recompute marginals after every selection.
 */
function ce_portfolio_allocate_greedy(array &$state): void
{
    $rank = count($state['selected_controls']);
    $iter = 0;
    $max_iter = 10000;

    while ((float) $state['budget_remaining'] > CE_OPT_ENGINE_EPS && $iter < $max_iter) {
        $iter++;
        $pairs = ce_portfolio_flatten_pairs($state, null, $iter);
        if ($pairs === []) {
            break;
        }

        if (!empty($state['explain'])) {
            $state['explain_trace'][] = [
                'type' => 'iteration',
                'iteration' => $iter,
                'marginal_candidates' => array_map(static function (array $p): array {
                    return [
                        'risk_id' => $p['risk_id'],
                        'control_id' => $p['control_id'],
                        'delta_ce' => $p['delta_ce'],
                        'weighted_delta' => $p['weighted_delta'],
                        'cost' => $p['cost'],
                        'efficiency' => $p['efficiency'],
                    ];
                }, array_slice($pairs, 0, 20)),
            ];
        }

        $picked = null;
        foreach ($pairs as $pair) {
            if ((float) ($pair['cost'] ?? 0) <= (float) $state['budget_remaining'] + CE_OPT_ENGINE_EPS) {
                $picked = $pair;
                break;
            }
        }
        if ($picked === null) {
            break;
        }

        $rank++;
        if (ce_portfolio_apply_selection($state, $picked, $rank) === null) {
            break;
        }
    }
}

/**
 * Priority risks first, then all risks.
 */
function ce_portfolio_allocate_priority(array &$state): void
{
    $priority = array_values(array_filter((array) ($state['priority_risks'] ?? []), static fn ($id) => $id > 0));
    if ($priority === []) {
        ce_portfolio_allocate_greedy($state);

        return;
    }

    $rank = count($state['selected_controls']);
    $iter = 0;
    $max_iter = 10000;
    $use_priority = true;

    while ((float) $state['budget_remaining'] > CE_OPT_ENGINE_EPS && $iter < $max_iter) {
        $iter++;
        $filter = $use_priority ? $priority : null;
        $pairs = ce_portfolio_flatten_pairs($state, $filter, $iter);
        if ($pairs === [] && $use_priority) {
            $use_priority = false;
            continue;
        }
        if ($pairs === []) {
            break;
        }

        $picked = null;
        foreach ($pairs as $pair) {
            if ((float) ($pair['cost'] ?? 0) <= (float) $state['budget_remaining'] + CE_OPT_ENGINE_EPS) {
                $picked = $pair;
                break;
            }
        }
        if ($picked === null) {
            if ($use_priority) {
                $use_priority = false;
                continue;
            }
            break;
        }

        $rank++;
        ce_portfolio_apply_selection($state, $picked, $rank);
    }
}

/**
 * Split budget by risk_weight, run P6.2c per risk, then global greedy on remainder.
 */
function ce_portfolio_allocate_balanced(array &$state): void
{
    $risk_ids = array_keys($state['risks']);
    if ($risk_ids === []) {
        return;
    }

    $weight_sum = 0.0;
    foreach ($state['risks'] as $risk) {
        $weight_sum += max(0.0, (float) ($risk['risk_weight'] ?? 1.0));
    }
    if ($weight_sum <= CE_OPT_ENGINE_EPS) {
        $weight_sum = (float) count($risk_ids);
    }

    foreach ($risk_ids as $risk_id) {
        if ((float) $state['budget_remaining'] <= CE_OPT_ENGINE_EPS) {
            break;
        }
        $risk = $state['risks'][$risk_id];
        $w = max(0.0, (float) ($risk['risk_weight'] ?? 1.0));
        $share = (float) $state['budget'] * ($w / $weight_sum);
        $sub_budget = min($share, (float) $state['budget_remaining']);

        $local = ce_optimize_controls_incremental([
            'mode' => 'budget',
            'budget' => $sub_budget,
            'current_controls' => (array) ($risk['current_controls'] ?? []),
            'candidate_controls' => array_values((array) ($risk['candidates'] ?? [])),
            'constraints' => ['max_controls' => (int) $state['max_controls_per_risk']],
            'metric' => (string) ($state['metric'] ?? 'combined'),
            'allow_degrading' => !empty($state['allow_degrading']),
        ]);

        foreach ((array) ($local['selected_controls'] ?? []) as $sel) {
            $sel_cid = (string) ($sel['control_id'] ?? '');
            $match_key = null;
            foreach ((array) ($risk['candidates'] ?? []) as $k => $cand) {
                if ((string) ce_portfolio_display_control_id($cand) === $sel_cid
                    || (int) ($cand['control_id'] ?? 0) === (int) $sel['control_id']
                ) {
                    $match_key = $k;
                    break;
                }
            }
            if ($match_key === null) {
                continue;
            }
            $pairs = ce_portfolio_flatten_pairs($state, [(int) $risk_id]);
            foreach ($pairs as $p) {
                if (($p['control_key'] ?? '') === $match_key) {
                    ce_portfolio_apply_selection($state, $p, count($state['selected_controls']) + 1);
                    break;
                }
            }
        }
    }

    ce_portfolio_allocate_greedy($state);
}

/**
 * Min risk coverage — allocate at least one control per uncovered risk when possible.
 */
function ce_portfolio_ensure_coverage(array &$state): void
{
    if ((float) ($state['min_risk_coverage'] ?? 0) <= 0) {
        return;
    }

    foreach ($state['risks'] as $risk_id => $risk) {
        if ((int) ($risk['selected_count'] ?? 0) > 0) {
            continue;
        }
        $pairs = ce_portfolio_flatten_pairs($state, [(int) $risk_id]);
        if ($pairs === []) {
            continue;
        }
        $best = $pairs[0];
        if ((float) ($best['cost'] ?? 0) <= (float) $state['budget_remaining'] + CE_OPT_ENGINE_EPS) {
            ce_portfolio_apply_selection($state, $best, count($state['selected_controls']) + 1);
        }
    }
}

/**
 * Optional beam search over portfolio states.
 */
function ce_portfolio_allocate_beam(array &$state, int $width = 5): void
{
    $width = max(1, min(20, $width));
    $beam = [$state];
    $max_steps = 200;

    for ($step = 0; $step < $max_steps; $step++) {
        $candidates = [];
        foreach ($beam as $snapshot) {
            $pairs = ce_portfolio_flatten_pairs($snapshot);
            if ($pairs === []) {
                $candidates[] = ['score' => (float) $snapshot['total_portfolio_gain'], 'state' => $snapshot];
                continue;
            }
            foreach (array_slice($pairs, 0, min(8, count($pairs))) as $pair) {
                if ((float) ($pair['cost'] ?? 0) > (float) $snapshot['budget_remaining'] + CE_OPT_ENGINE_EPS) {
                    continue;
                }
                $next = unserialize(serialize($snapshot), ['allowed_classes' => false]);
                ce_portfolio_apply_selection($next, $pair, count($next['selected_controls']) + 1);
                $candidates[] = [
                    'score' => (float) $next['total_portfolio_gain'],
                    'state' => $next,
                ];
            }
        }
        if ($candidates === []) {
            break;
        }
        usort($candidates, static fn ($a, $b) => $b['score'] <=> $a['score']);
        $beam = array_slice(array_column($candidates, 'state'), 0, $width);
        if (ce_portfolio_flatten_pairs($beam[0]) === []) {
            $state = $beam[0];
            break;
        }
        if ($step === $max_steps - 1) {
            $state = $beam[0];
        }
    }

    if (isset($beam[0])) {
        $state = $beam[0];
    }
}

/**
 * @return array<string, mixed>
 */
function ce_portfolio_build_result(array $state, array $params): array
{
    $per_risk = [];
    $saturated = [];
    $baseline_weighted = 0.0;
    $portfolio_weighted = 0.0;
    $weight_sum = 0.0;
    $priority_gain = 0.0;
    $priority_ids = array_flip((array) ($state['priority_risks'] ?? []));

    foreach ($state['risks'] as $risk_id => $risk) {
        $controls = (array) $risk['current_controls'];
        $optimized_raw = ce_portfolio_risk_ce($controls, true);
        $optimized = ce_portfolio_risk_ce($controls, false);
        $baseline_raw = (float) ($risk['baseline_ce_raw'] ?? 0);
        $baseline = (float) ($risk['baseline_ce'] ?? ce_portfolio_risk_ce((array) [], false));
        $w = max(0.0, (float) ($risk['risk_weight'] ?? 1.0)) * max(0.0, (float) ($risk['asset_weight'] ?? 1.0));
        $weight_sum += $w;
        $baseline_weighted += $baseline_raw * $w;
        $portfolio_weighted += $optimized_raw * $w;

        if ($baseline_raw > CE_PORTFOLIO_SATURATION_THRESHOLD) {
            $saturated[] = (int) $risk_id;
        }

        $contribution = round((float) ($risk['portfolio_gain'] ?? 0), 6);
        $per_risk[] = [
            'risk_id' => (int) $risk_id,
            'baseline_ce' => round($baseline, 4),
            'baseline_ce_raw' => round($baseline_raw, 6),
            'optimized_ce' => round($optimized, 4),
            'portfolio_ce' => round($optimized, 4),
            'optimized_ce_raw' => round($optimized_raw, 6),
            'risk_contribution' => $contribution,
            'ce_gain_raw' => round($optimized_raw - $baseline_raw, 6),
        ];

        if (isset($priority_ids[(int) $risk_id])) {
            $priority_gain += $contribution;
        }
    }

    $budget = (float) ($state['budget'] ?? 0);
    $total_cost = (float) ($state['total_cost'] ?? 0);
    $util = $budget > CE_OPT_ENGINE_EPS ? round(($total_cost / $budget) * 100.0, 2) : 0.0;
    $global_eff = $total_cost > CE_OPT_ENGINE_EPS
        ? round((float) $state['total_portfolio_gain'] / $total_cost, 6)
        : 0.0;

    if ($weight_sum <= CE_OPT_ENGINE_EPS) {
        $weight_sum = 1.0;
    }

    $out = [
        'mode' => (string) ($params['allocation_mode'] ?? 'global_greedy'),
        'baseline_ce' => round($baseline_weighted / $weight_sum, 4),
        'portfolio_ce' => round($portfolio_weighted / $weight_sum, 4),
        'total_portfolio_gain' => round((float) $state['total_portfolio_gain'], 6),
        'total_cost' => round($total_cost, 4),
        'budget_utilization_pct' => $util,
        'selected_controls' => array_values($state['selected_controls']),
        'per_risk_summary' => $per_risk,
        'excluded_controls' => array_values($state['excluded_controls']),
        'meta' => [
            'deterministic' => true,
            'saturated_risks' => $saturated,
            'saturated' => $saturated !== [],
            'priority_coverage' => isset($priority_ids) && $priority_ids !== []
                ? ($priority_gain > 0 ? 1.0 : 0.0)
                : 1.0,
            'global_efficiency' => $global_eff,
        ],
    ];

    if (!empty($params['explain'])) {
        $out['explain'] = [
            'algorithm' => (string) ($params['allocation_mode'] ?? 'global_greedy'),
            'ce_model' => 'product via ce_compute_ce()',
            'marginal_engine' => 'ce_opt_engine_marginal_gain (P6.2c)',
            'global_controls' => count($state['global_selected_keys'] ?? []),
            'iteration_trace' => array_values($state['explain_trace'] ?? []),
            'note' => 'ΔCE = CE(current∪candidate)−CE(current); cost charged once per control_key.',
        ];
    }

    return $out;
}

/**
 * P6.2d — optimize control portfolio across multiple risks.
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function ce_optimize_portfolio_controls(array $params): array
{
    $risks_in = (array) ($params['risks'] ?? []);
    if ($risks_in === []) {
        return ['error' => 'no_risks'];
    }

    $allocation = strtolower((string) ($params['allocation_mode'] ?? 'global_greedy'));
    if (!in_array($allocation, ['global_greedy', 'risk_balanced', 'priority_first', 'beam'], true)) {
        $allocation = 'global_greedy';
    }
    $params['allocation_mode'] = $allocation;

    $state = ce_portfolio_init_state($risks_in, $params);

    if ($allocation === 'risk_balanced') {
        ce_portfolio_ensure_coverage($state);
        ce_portfolio_allocate_balanced($state);
    } elseif ($allocation === 'priority_first') {
        ce_portfolio_ensure_coverage($state);
        ce_portfolio_allocate_priority($state);
    } elseif ($allocation === 'beam') {
        ce_portfolio_ensure_coverage($state);
        ce_portfolio_allocate_beam($state, CE_PORTFOLIO_BEAM_WIDTH);
    } else {
        ce_portfolio_ensure_coverage($state);
        ce_portfolio_allocate_greedy($state);
    }

    return ce_portfolio_build_result($state, $params);
}

/**
 * Load risks from DB and optimize portfolio.
 *
 * @param array<int, array<string, mixed>> $risk_specs
 * @return array<string, mixed>
 */
function ce_optimize_portfolio_for_risks(array $risk_specs, array $params = []): array
{
    if (!function_exists('ce_analysis_load_base')) {
        require_once __DIR__ . '/ce_analysis.php';
    }

    $risks = [];
    foreach ($risk_specs as $spec) {
        if (!is_array($spec)) {
            continue;
        }
        $risk_id = (int) ($spec['risk_id'] ?? 0);
        if ($risk_id <= 0) {
            continue;
        }
        $base = ce_analysis_load_base($risk_id);
        if ($base === false) {
            continue;
        }
        $scores = get_risk_scores($risk_id);
        $risks[] = [
            'risk_id' => $risk_id,
            'current_controls' => $base['current_controls'],
            'candidate_controls' => (array) ($spec['candidate_controls'] ?? []),
            'risk_weight' => (float) ($spec['risk_weight'] ?? 1.0),
            'asset_weight' => (float) ($spec['asset_weight'] ?? 1.0),
            'inherent_risk_score' => $scores !== false ? (float) ($scores['inherent']['score'] ?? 0) : 0,
        ];
    }

    if ($risks === []) {
        return ['error' => 'no_valid_risks'];
    }

    $params['risks'] = $risks;

    return ce_optimize_portfolio_controls($params);
}

/**
 * @return array{result: array<string, mixed>, elapsed_ms: float, per_run_ms: float, iterations: int}
 */
function ce_optimize_portfolio_benchmark(array $params, int $iterations = 50): array
{
    $iterations = max(1, $iterations);
    $start = microtime(true);
    $result = null;
    for ($i = 0; $i < $iterations; $i++) {
        $result = ce_optimize_portfolio_controls($params);
    }
    $elapsed = (microtime(true) - $start) * 1000.0;

    return [
        'result' => $result ?? [],
        'elapsed_ms' => round($elapsed, 3),
        'per_run_ms' => round($elapsed / $iterations, 3),
        'iterations' => $iterations,
    ];
}
