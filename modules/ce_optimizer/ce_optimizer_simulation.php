<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_optimizer_core.php';

/**
 * Phase 3 — What-if simulation engine.
 *
 * All scenarios use engine recompute (ce_recompute_from_controls) so simulated
 * scores match the live scoring pipeline (Validation Test 1).
 */

/**
 * @param array<string, mixed> $ctx
 * @return array<string, mixed>
 */
function ce_optimizer_simulate_result(array $ctx, array $controls, string $scenario): array
{
    $classic_l = (int) $ctx['classic_l'];
    $classic_i = (int) $ctx['classic_i'];
    $baseline = (float) $ctx['current_score'];
    $new_score = ce_optimizer_score_controls($classic_l, $classic_i, $controls);
    $delta = round($baseline - $new_score, 4);

    if (!function_exists('ce_recompute_from_controls')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_analysis.php';
    }
    $legs = ce_recompute_from_controls($classic_l, $classic_i, $controls, []);

    return [
        'scenario' => $scenario,
        'baseline_score' => round($baseline, 2),
        'new_score' => round($new_score, 2),
        'delta' => $delta,
        'delta_pct' => $baseline > CE_OPTIMIZER_EPS
            ? round(($delta / $baseline) * 100.0, 2)
            : 0.0,
        'L' => (int) ($legs['current']['L'] ?? 0),
        'I' => (int) ($legs['current']['I'] ?? 0),
        'ce_l' => round(ce_opt_math_aggregate_ce($controls, 'likelihood'), 4),
        'ce_i' => round(ce_opt_math_aggregate_ce($controls, 'impact'), 4),
        'control_count' => count($controls),
    ];
}

/**
 * Scenario 1 — Add control(s).
 *
 * @param array<string, mixed> $ctx
 * @param array<int, array<string, mixed>> $add_rows canonical control rows
 */
function ce_optimizer_simulate_add(array $ctx, array $add_rows): array
{
    if (!function_exists('ce_optimization_merge_control_sets')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }
    $merged = ce_optimization_merge_control_sets((array) $ctx['control_rows'], $add_rows);

    return ce_optimizer_simulate_result($ctx, $merged, 'add');
}

/**
 * Scenario 2 — Remove control(s).
 *
 * @param int[] $remove_ids
 */
function ce_optimizer_simulate_remove(array $ctx, array $remove_ids): array
{
    $controls = (array) $ctx['control_rows'];
    foreach ($remove_ids as $cid) {
        $controls = ce_optimizer_controls_without($controls, (int) $cid);
    }

    return ce_optimizer_simulate_result($ctx, $controls, 'remove');
}

/**
 * Scenario 3 — Replace control A with B.
 */
function ce_optimizer_simulate_replace(array $ctx, int $remove_id, array $add_row): array
{
    $controls = ce_optimizer_controls_without((array) $ctx['control_rows'], $remove_id);
    if (!function_exists('ce_optimization_merge_control_sets')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }
    $merged = ce_optimization_merge_control_sets($controls, [$add_row]);

    return ce_optimizer_simulate_result($ctx, $merged, 'replace');
}

/**
 * Scenario 4 — Full portfolio replacement.
 *
 * @param array<int, array<string, mixed>> $new_controls complete new set
 */
function ce_optimizer_simulate_portfolio(array $ctx, array $new_controls): array
{
    return ce_optimizer_simulate_result($ctx, $new_controls, 'portfolio');
}

/**
 * Run a flexible what-if from API payload.
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>|false
 */
function ce_optimizer_run_simulation(int $risk_id, array $params)
{
    $ctx = ce_optimizer_load_context($risk_id);
    if ($ctx === false) {
        return false;
    }

    if (!function_exists('ce_optimization_candidate_to_row')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }

    $add_ids = array_map('intval', (array) ($params['add_controls'] ?? []));
    $remove_ids = array_map('intval', (array) ($params['remove_controls'] ?? []));
    $add_rows = (array) ($params['add_rows'] ?? []);
    $replace = $params['replace'] ?? null;

    // Build add rows from candidate payloads or existing control definitions
    $rows_to_add = [];
    foreach ($add_rows as $row) {
        if (is_array($row)) {
            $rows_to_add[] = ce_optimization_candidate_to_row($row);
        }
    }
    foreach ($add_ids as $cid) {
        if ($cid <= 0) {
            continue;
        }
        foreach ((array) $ctx['controls'] as $c) {
            if ((int) ($c['control_id'] ?? 0) === $cid) {
                $rows_to_add[] = (array) ($c['row'] ?? []);
                break;
            }
        }
    }

    if (is_array($replace) && isset($replace['remove'], $replace['add'])) {
        $add_row = is_array($replace['add'])
            ? ce_optimization_candidate_to_row($replace['add'])
            : [];
        $result = ce_optimizer_simulate_replace($ctx, (int) $replace['remove'], $add_row);
    } elseif ($rows_to_add !== [] && $remove_ids !== []) {
        $after_remove = (array) $ctx['control_rows'];
        foreach ($remove_ids as $cid) {
            $after_remove = ce_optimizer_controls_without($after_remove, $cid);
        }
        if (!function_exists('ce_optimization_merge_control_sets')) {
            require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
        }
        $merged = ce_optimization_merge_control_sets($after_remove, $rows_to_add);
        $result = ce_optimizer_simulate_result($ctx, $merged, 'add_remove');
    } elseif ($rows_to_add !== []) {
        $result = ce_optimizer_simulate_add($ctx, $rows_to_add);
    } elseif ($remove_ids !== []) {
        $result = ce_optimizer_simulate_remove($ctx, $remove_ids);
    } elseif (isset($params['portfolio']) && is_array($params['portfolio'])) {
        $portfolio = [];
        foreach ($params['portfolio'] as $row) {
            if (is_array($row)) {
                $portfolio[] = ce_optimization_candidate_to_row($row);
            }
        }
        $result = ce_optimizer_simulate_portfolio($ctx, $portfolio);
    } else {
        return ['error' => 'no_scenario'];
    }

    return array_merge(['risk_id' => $risk_id], $result);
}
