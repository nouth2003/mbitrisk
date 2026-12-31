<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_optimizer_interaction.php';

/**
 * Phase 3.2 — Explainable Optimization Layer.
 * Transforms raw optimizer output into human-readable reasoning.
 */

function ce_optimizer_explain_enabled(): bool
{
    if (!function_exists('ce_ui_is_active')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_risk_scoring_ui.php';
    }

    return function_exists('ce_ui_is_active') && ce_ui_is_active();
}

/**
 * Build per-control explanation from impact row + interactions.
 *
 * @param array<string, mixed> $impact
 * @return array<string, mixed>
 */
function ce_optimizer_explain_control(array $impact): array
{
    $base = (float) ($impact['delta_r'] ?? 0);
    $adjustment = 0.0;
    $drivers = [];

    foreach ((array) ($impact['interactions'] ?? []) as $ix) {
        if (!is_array($ix)) {
            continue;
        }
        $val = (float) ($ix['interaction'] ?? 0);
        if (abs($val) <= CE_OPT_INTERACTION_EPS) {
            continue;
        }
        $type = (string) ($ix['type'] ?? 'independent');
        $drivers[] = [
            'type' => $type,
            'with' => (int) ($ix['control_id'] ?? 0),
            'with_name' => (string) ($ix['name'] ?? ''),
            'impact' => round($val, 4),
            'label' => ce_optimizer_explain_driver_label($type, (string) ($ix['name'] ?? '')),
        ];
        $adjustment += $val;
    }

    usort($drivers, static fn ($a, $b) => abs($b['impact'] ?? 0) <=> abs($a['impact'] ?? 0));
    $drivers = array_slice($drivers, 0, 2);

    // Leave-one-out ΔR already embeds interactions with the rest of S.
    // Pairwise I(i,j) is diagnostic / ranking overlay — do NOT add onto base.
    $final = round($base, 4);

    return [
        'control_id' => (int) ($impact['control_id'] ?? 0),
        'name' => (string) ($impact['name'] ?? ''),
        'base_delta_r' => round($base, 4),
        'interaction_adjustment' => round($adjustment, 4),
        'final_delta_r' => $final,
        'interaction_additive' => false,
        'cost' => (float) ($impact['cost'] ?? 0),
        'roi' => (float) ($impact['roi'] ?? 0),
        'drivers' => $drivers,
        'interaction_summary' => $impact['interaction_summary'] ?? null,
        'tooltip' => ce_optimizer_explain_control_tooltip($base, $adjustment, $final, $drivers),
    ];
}

function ce_optimizer_explain_driver_label(string $type, string $name): string
{
    $name = $name !== '' ? $name : 'another control';
    if ($type === 'overlap') {
        return 'Overlaps with ' . $name . ' — combined benefit is lower';
    }
    if ($type === 'synergy') {
        return 'Synergy with ' . $name . ' — combined benefit is higher';
    }

    return 'Independent of ' . $name;
}

/**
 * @param array<int, array<string, mixed>> $drivers
 */
function ce_optimizer_explain_control_tooltip(float $base, float $adj, float $final, array $drivers): string
{
    $lines = [
        'Authoritative ΔR (leave-one-out): ' . number_format($base, 2),
        'Pairwise interaction (diagnostic, not added): ' . ($adj >= 0 ? '+' : '') . number_format($adj, 2),
        'Displayed ΔR: ' . number_format($final, 2),
    ];
    foreach ($drivers as $d) {
        $lines[] = (string) ($d['label'] ?? '');
    }

    return implode("\n", $lines);
}

/**
 * Explain why a control was selected in optimization output.
 *
 * @param array<string, mixed> $selected row from optimizer selected_controls
 */
function ce_optimizer_explain_selection(array $selected, array $ctx = []): array
{
    $base = (float) ($selected['delta_r_base'] ?? $selected['delta_r'] ?? 0);
    $adj = (float) ($selected['interaction_adjustment'] ?? 0);
    $roi = (float) ($selected['roi'] ?? 0);
    $reasons = [];

    if ($roi > 0.001) {
        $reasons[] = 'Strong return on investment';
    } elseif ($base > 0) {
        $reasons[] = 'Meaningful risk reduction';
    }
    if (!empty($selected['synergy_with'])) {
        $reasons[] = 'Synergy with other selected controls';
    }
    if (!empty($selected['overlap_with'])) {
        $reasons[] = 'Note: partial overlap with existing controls';
    }
    if (!empty($selected['added_as_dependency'])) {
        $reasons[] = 'Required dependency for another selected control';
    }
    if ($reasons === []) {
        $reasons[] = 'Fits within budget and constraints';
    }

    $drivers = [];
    foreach ((array) ($selected['overlap_with'] ?? []) as $oid) {
        $drivers[] = ['type' => 'overlap', 'with' => (int) $oid, 'impact' => $adj];
    }
    foreach ((array) ($selected['synergy_with'] ?? []) as $oid) {
        $drivers[] = ['type' => 'synergy', 'with' => (int) $oid, 'impact' => $adj];
    }

    return [
        'control_id' => (int) ($selected['control_id'] ?? 0),
        'name' => (string) ($selected['name'] ?? ''),
        'base_delta_r' => round($base, 4),
        'interaction_adjustment' => round($adj, 4),
        'final_delta_r' => round((float) ($selected['delta_r'] ?? $base), 4),
        'drivers' => array_slice($drivers, 0, 2),
        'reasons' => $reasons,
        'summary' => implode('. ', $reasons) . '.',
    ];
}

/**
 * Portfolio-level explanation summary.
 *
 * @param array<string, mixed> $optimize_result
 * @return array<string, mixed>
 */
function ce_optimizer_explain_portfolio(array $optimize_result): array
{
    $selected = (array) ($optimize_result['selected_controls'] ?? []);
    $total_base = 0.0;
    $total_adj = 0.0;
    $per_control = [];

    foreach ($selected as $row) {
        if (!is_array($row)) {
            continue;
        }
        $exp = ce_optimizer_explain_selection($row);
        $per_control[] = $exp;
        $total_base += (float) ($exp['base_delta_r'] ?? 0);
        $total_adj += (float) ($exp['interaction_adjustment'] ?? 0);
    }

    $baseline = (float) ($optimize_result['baseline_score'] ?? 0);
    $optimized = (float) ($optimize_result['optimized_score'] ?? 0);
    $net = round($baseline - $optimized, 4);

    return [
        'total_base_reduction' => round($total_base, 4),
        'total_interaction_adjustment' => round($total_adj, 4),
        'net_reduction' => $net,
        'net_reduction_pct' => $baseline > CE_OPTIMIZER_EPS
            ? round(($net / $baseline) * 100.0, 1)
            : 0.0,
        'baseline_score' => round($baseline, 2),
        'optimized_score' => round($optimized, 2),
        'algorithm' => (string) ($optimize_result['algorithm'] ?? ''),
        'controls' => $per_control,
        'headline' => ce_optimizer_explain_headline($net, count($selected), $optimize_result),
    ];
}

/**
 * @param array<string, mixed> $result
 */
function ce_optimizer_explain_headline(float $net_reduction, int $count, array $result): string
{
    if ($count === 0) {
        return 'No controls met the budget and constraint criteria.';
    }
    $cost = (float) ($result['total_cost'] ?? 0);

    return sprintf(
        '%d control%s recommended — reduces risk by %.1f points for %s',
        $count,
        $count === 1 ? '' : 's',
        $net_reduction,
        '$' . number_format($cost, 0)
    );
}

/**
 * Attach explanations to impact API payload.
 *
 * @param array<string, mixed> $impact_payload
 * @return array<string, mixed>
 */
function ce_optimizer_explain_impact_payload(array $impact_payload): array
{
    $explained = [];
    foreach ((array) ($impact_payload['controls'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $explained[] = array_merge($row, [
            'explain' => ce_optimizer_explain_control($row),
        ]);
    }
    $impact_payload['controls'] = $explained;

    return $impact_payload;
}

/**
 * Attach explanations to optimize API payload.
 *
 * @param array<string, mixed> $result
 */
function ce_optimizer_explain_optimize_payload(array $result): array
{
    $result['explanation'] = ce_optimizer_explain_portfolio($result);

    return $result;
}

/**
 * Explain a Pareto frontier point vs the previous point on the curve.
 *
 * @param array<string, mixed> $point
 * @param array<string, mixed>|null $previous
 * @return array<string, mixed>
 */
function ce_optimizer_explain_frontier_point(array $point, ?array $previous = null): array
{
    $drivers = [];
    foreach (array_slice((array) ($point['selected_controls'] ?? []), 0, 2) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $drivers[] = [
            'control_id' => (int) ($row['control_id'] ?? 0),
            'name' => (string) ($row['name'] ?? ''),
            'delta_r' => round((float) ($row['delta_r'] ?? 0), 4),
        ];
    }

    $marginal_dr = null;
    $marginal_cost = null;
    if ($previous !== null) {
        $marginal_dr = round((float) ($point['delta_r'] ?? 0) - (float) ($previous['delta_r'] ?? 0), 4);
        $marginal_cost = round((float) ($point['cost'] ?? 0) - (float) ($previous['cost'] ?? 0), 2);
    }

    $summary = sprintf(
        'Cost %s → ΔR %.1f',
        '$' . number_format((float) ($point['cost'] ?? 0), 0),
        (float) ($point['delta_r'] ?? 0)
    );
    if ($marginal_dr !== null && $marginal_cost !== null && $marginal_cost > 0) {
        $summary .= sprintf(' (+%.1f ΔR for +$%s vs prior option)', $marginal_dr, number_format($marginal_cost, 0));
    }

    return [
        'cost' => (float) ($point['cost'] ?? 0),
        'delta_r' => (float) ($point['delta_r'] ?? 0),
        'controls' => (array) ($point['controls'] ?? []),
        'marginal_delta_r' => $marginal_dr,
        'marginal_cost' => $marginal_cost,
        'drivers' => $drivers,
        'summary' => $summary,
    ];
}

/**
 * Attach explanations to frontier API payload.
 *
 * @param array<string, mixed> $payload
 */
function ce_optimizer_explain_frontier_payload(array $payload): array
{
    $explained = [];
    $prev = null;
    foreach ((array) ($payload['frontier'] ?? []) as $point) {
        if (!is_array($point)) {
            continue;
        }
        $explained[] = array_merge($point, [
            'explain' => ce_optimizer_explain_frontier_point($point, $prev),
        ]);
        $prev = $point;
    }
    $payload['frontier'] = $explained;
    $payload['headline'] = count($explained) > 0
        ? count($explained) . ' Pareto-efficient trade-off' . (count($explained) === 1 ? '' : 's') . ' found'
        : 'No efficient trade-offs within budget';

    return $payload;
}

/**
 * Explain global portfolio optimization result.
 *
 * @param array<string, mixed> $result
 */
function ce_optimizer_explain_global_payload(array $result): array
{
    $per_risk = [];
    $top_drivers = [];

    foreach ((array) ($result['portfolio'] ?? []) as $segment) {
        if (!is_array($segment)) {
            continue;
        }
        $rid = (int) ($segment['risk_id'] ?? 0);
        $dr = (float) ($segment['delta_r'] ?? 0);
        $cost = (float) ($segment['cost'] ?? 0);
        $per_risk[] = [
            'risk_id' => $rid,
            'delta_r' => $dr,
            'cost' => $cost,
            'control_count' => count((array) ($segment['controls'] ?? [])),
            'summary' => sprintf('Risk %d — %.1f ΔR for $%s', $rid, $dr, number_format($cost, 0)),
        ];
        foreach ((array) ($segment['control_details'] ?? []) as $ctrl) {
            if (!is_array($ctrl)) {
                continue;
            }
            $top_drivers[] = [
                'risk_id' => $rid,
                'control_id' => (int) ($ctrl['control_id'] ?? 0),
                'name' => (string) ($ctrl['name'] ?? ''),
                'delta_r' => (float) ($ctrl['delta_r'] ?? 0),
                'cost' => (float) ($ctrl['cost'] ?? 0),
            ];
        }
    }

    usort($top_drivers, static fn ($a, $b) => ($b['delta_r'] ?? 0) <=> ($a['delta_r'] ?? 0));
    $top_drivers = array_slice($top_drivers, 0, 5);

    $total_dr = (float) ($result['total_delta_r'] ?? 0);
    $total_cost = (float) ($result['total_cost'] ?? 0);
    $budget = (float) ($result['budget'] ?? 0);

    $result['explanation'] = [
        'headline' => sprintf(
            '%d risk%s — %.1f total ΔR for $%s (%.0f%% of budget)',
            count($per_risk),
            count($per_risk) === 1 ? '' : 's',
            $total_dr,
            number_format($total_cost, 0),
            $budget > 0 ? ((float) ($result['budget_used_pct'] ?? 0)) : 0
        ),
        'per_risk' => $per_risk,
        'top_drivers' => $top_drivers,
        'tradeoffs' => $total_cost < $budget - CE_OPTIMIZER_EPS
            ? ['Budget headroom of $' . number_format($budget - $total_cost, 0) . ' remains']
            : ['Budget fully utilized'],
    ];

    return $result;
}
