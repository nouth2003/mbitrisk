<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.3.2C — Product-model incremental CE state updates (O(1) per control event).
 *
 * CE_axis_new = 1 − (1 − CE_axis_old)(1 − CE_control)  [add]
 * Reverse remove when control leaves the active set.
 */

const CE_EVENT_EPS = 1e-9;

/**
 * Apply product-model add on one axis.
 */
function ce_product_axis_add(float $ce_old, float $ce_control): float
{
    $ce_old = max(0.0, min(1.0, $ce_old));
    $ce_control = max(0.0, min(1.0, $ce_control));

    return round(1.0 - (1.0 - $ce_old) * (1.0 - $ce_control), 6);
}

/**
 * Reverse product-model remove on one axis.
 */
function ce_product_axis_remove(float $ce_old, float $ce_control): float
{
    $ce_old = max(0.0, min(1.0, $ce_old));
    $ce_control = max(0.0, min(1.0, $ce_control));
    $survival_old = 1.0 - $ce_old;
    $survival_control = 1.0 - $ce_control;

    if ($survival_control <= CE_EVENT_EPS) {
        return $ce_old;
    }

    $survival_new = $survival_old / $survival_control;

    return round(max(0.0, min(1.0, 1.0 - $survival_new)), 6);
}

/**
 * Replace one control contribution: remove old then add new on axis.
 */
function ce_product_axis_replace(float $ce_aggregate, float $ce_old_control, float $ce_new_control): float
{
    $without = ce_product_axis_remove($ce_aggregate, $ce_old_control);

    return ce_product_axis_add($without, $ce_new_control);
}

/**
 * @param array<string, mixed> $event
 * @param array<string, mixed> $state keys: ce_current_l, ce_current_i, ce_target_l, ce_target_i
 * @return array<string, mixed>
 */
function ce_apply_control_delta_event(array $event, array $state): array
{
    if (!function_exists('ce_profiler_start')) {
        require_once realpath(__DIR__ . '/ce_profiler.php');
    }
    ce_profiler_start('ce_apply_control_delta_event', CE_PROFILER_TAG_CE_CORE, [
        'event_type' => (string) ($event['type'] ?? $event['event_type'] ?? ''),
    ]);
    try {
    $type = (string) ($event['type'] ?? $event['event_type'] ?? '');
    $axis = strtolower((string) ($event['axis'] ?? 'both'));
    $status = strtolower((string) ($event['status'] ?? ($event['context']['status'] ?? 'current')));
    $ce_l = (float) ($event['ce_l'] ?? $event['ce_value'] ?? 0);
    $ce_i = (float) ($event['ce_i'] ?? $event['ce_value'] ?? 0);
    if (isset($event['ce_likelihood'])) {
        $ce_l = (float) $event['ce_likelihood'];
    }
    if (isset($event['ce_impact'])) {
        $ce_i = (float) $event['ce_impact'];
    }
    $old_l = (float) ($event['old_ce_l'] ?? $event['context']['old_ce_l'] ?? $ce_l);
    $old_i = (float) ($event['old_ce_i'] ?? $event['context']['old_ce_i'] ?? $ce_i);

    $prefix = $status === 'planned' ? 'ce_target' : 'ce_current';
    $cur_l = (float) ($state[$prefix . '_l'] ?? $state['ce_current_l'] ?? 0);
    $cur_i = (float) ($state[$prefix . '_i'] ?? $state['ce_current_i'] ?? 0);
    if ($status === 'planned') {
        $cur_l = (float) ($state['ce_target_l'] ?? $cur_l);
        $cur_i = (float) ($state['ce_target_i'] ?? $cur_i);
    }

    $apply_l = $axis === 'likelihood' || $axis === 'both' || $axis === 'l';
    $apply_i = $axis === 'impact' || $axis === 'both' || $axis === 'i';

    if ($type === 'ce.control.deleted' || $type === 'control.deleted') {
        if ($apply_l) {
            $cur_l = ce_product_axis_remove($cur_l, $old_l);
        }
        if ($apply_i) {
            $cur_i = ce_product_axis_remove($cur_i, $old_i);
        }
    } elseif ($type === 'ce.control.updated' || $type === 'control.updated') {
        if ($apply_l) {
            $cur_l = ce_product_axis_replace($cur_l, $old_l, $ce_l);
        }
        if ($apply_i) {
            $cur_i = ce_product_axis_replace($cur_i, $old_i, $ce_i);
        }
    } else {
        // created / promoted / default add
        if ($apply_l) {
            $cur_l = ce_product_axis_add($cur_l, $ce_l);
        }
        if ($apply_i) {
            $cur_i = ce_product_axis_add($cur_i, $ce_i);
        }
    }

    if ($status === 'planned') {
        $state['ce_target_l'] = $cur_l;
        $state['ce_target_i'] = $cur_i;
    } else {
        $state['ce_current_l'] = $cur_l;
        $state['ce_current_i'] = $cur_i;
    }

    $state['dirty_flag'] = 0;
    $state['last_event_type'] = $type;

    return $state;
    } finally {
        ce_profiler_end('ce_apply_control_delta_event');
    }
}

/**
 * Pure projection for P7 ghost simulation (no DB / no get_risk_scores).
 *
 * @param array<string, mixed> $baseline state with ce_current_* / ce_target_*
 * @param array<int, array<string, mixed>> $ghost_rows
 * @return array<string, mixed>
 */
function ce_simulate_event_projection(array $baseline, array $ghost_rows): array
{
    $state = [
        'ce_current_l' => (float) ($baseline['ce_current_l'] ?? 0),
        'ce_current_i' => (float) ($baseline['ce_current_i'] ?? 0),
        'ce_target_l' => (float) ($baseline['ce_target_l'] ?? $baseline['ce_current_l'] ?? 0),
        'ce_target_i' => (float) ($baseline['ce_target_i'] ?? $baseline['ce_current_i'] ?? 0),
    ];

    foreach ($ghost_rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $state = ce_apply_control_delta_event([
            'type' => 'ce.control.created',
            'axis' => 'both',
            'status' => 'planned',
            'ce_l' => (float) ($row['effectiveness_likelihood'] ?? $row['ce_l'] ?? 0),
            'ce_i' => (float) ($row['effectiveness_impact'] ?? $row['ce_i'] ?? 0),
        ], $state);
    }

    return [
        'baseline_target_l' => (float) ($baseline['ce_target_l'] ?? 0),
        'baseline_target_i' => (float) ($baseline['ce_target_i'] ?? 0),
        'projected_target_l' => (float) ($state['ce_target_l'] ?? 0),
        'projected_target_i' => (float) ($state['ce_target_i'] ?? 0),
        'delta_target_l' => round((float) ($state['ce_target_l'] ?? 0) - (float) ($baseline['ce_target_l'] ?? 0), 6),
        'delta_target_i' => round((float) ($state['ce_target_i'] ?? 0) - (float) ($baseline['ce_target_i'] ?? 0), 6),
    ];
}
