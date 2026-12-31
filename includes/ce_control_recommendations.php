<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/ce_analysis.php');
require_once realpath(__DIR__ . '/functions_control_maturity.php');

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function ce_recommendations_clone_control_rows(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cloned = [
            'control_id' => (int) ($row['control_id'] ?? 0),
            'effectiveness_likelihood' => (float) ($row['effectiveness_likelihood'] ?? 0),
            'effectiveness_impact' => (float) ($row['effectiveness_impact'] ?? 0),
            'status' => isset($row['status']) ? (string) $row['status'] : 'current',
        ];
        if (isset($row['ce_confidence'])) {
            $cloned['ce_confidence'] = (float) $row['ce_confidence'];
        }
        if (isset($row['ce_source'])) {
            $cloned['ce_source'] = (string) $row['ce_source'];
        }
        if (isset($row['inferred_from_maturity'])) {
            $cloned['inferred_from_maturity'] = (int) $row['inferred_from_maturity'];
        }
        $out[] = $cloned;
    }

    return $out;
}

function ce_recommendations_is_manual_ce(array $row): bool
{
    return (string) ($row['ce_source'] ?? '') === 'manual';
}

/**
 * @return array<string, mixed>|false
 */
function ce_recommendations_load_context(int $risk_id)
{
    $scores = get_risk_scores($risk_id);
    if ($scores === false && $risk_id > 0) {
        $scores = get_risk_scores(get_display_risk_id($risk_id));
    }

    if ($scores === false) {
        return false;
    }

    $display_risk_id = (int) ($scores['risk_id'] ?? $risk_id);

    $internal_id = (int) ($scores['internal_id'] ?? 0);
    if ($internal_id <= 0) {
        return false;
    }

    if (!function_exists('ce_autofill_get_control_ids_for_risk')) {
        require_once realpath(__DIR__ . '/ce_autofill.php');
    }
    if (!function_exists('ce_hybrid_resolve_controls_for_scoring')) {
        require_once realpath(__DIR__ . '/ce_hybrid_scoring.php');
    }

    $control_ids = ce_autofill_get_control_ids_for_risk($internal_id);
    $resolved = ce_hybrid_resolve_controls_for_scoring($internal_id);
    $current_controls = ce_recommendations_clone_control_rows($resolved['current']);
    $planned_controls = ce_recommendations_clone_control_rows($resolved['planned']);

    $classicL = (int) ($scores['inherent']['L'] ?? 1);
    $classicI = (int) ($scores['inherent']['I'] ?? 1);
    $baseline = ce_recompute_from_controls($classicL, $classicI, $current_controls, $planned_controls);

    return [
        'display_risk_id' => $display_risk_id,
        'internal_risk_id' => $internal_id,
        'classicL' => $classicL,
        'classicI' => $classicI,
        'current_controls' => $current_controls,
        'planned_controls' => $planned_controls,
        'control_ids' => $control_ids,
        'current_risk_raw' => (float) ($baseline['current']['score'] ?? 0),
        'current_risk_display' => (float) ($baseline['current']['score_display'] ?? 0),
        'target_risk_display' => (float) ($baseline['target']['score_display'] ?? 0),
    ];
}

/**
 * @return array<string, mixed>|null
 */
function ce_recommendations_find_control_row(array $controls, int $control_id): ?array
{
    foreach ($controls as $row) {
        if ((int) ($row['control_id'] ?? 0) === $control_id) {
            return $row;
        }
    }

    return null;
}

/**
 * @param array<int, array<string, mixed>> $controls
 * @return array<int, array<string, mixed>>
 */
function ce_recommendations_replace_control_ce(
    array $controls,
    int $control_id,
    float $el,
    float $ei
): array {
    $out = [];
    $found = false;

    foreach ($controls as $row) {
        if ((int) ($row['control_id'] ?? 0) === $control_id) {
            $row['effectiveness_likelihood'] = $el;
            $row['effectiveness_impact'] = $ei;
            $found = true;
        }
        $out[] = $row;
    }

    if (!$found) {
        $out[] = [
            'control_id' => $control_id,
            'effectiveness_likelihood' => $el,
            'effectiveness_impact' => $ei,
            'status' => 'current',
        ];
    }

    return $out;
}

function ce_recommendations_get_planned_row(array $ctx, int $control_id): ?array
{
    foreach ($ctx['planned_controls'] as $row) {
        if ((int) ($row['control_id'] ?? 0) === $control_id) {
            return $row;
        }
    }

    return null;
}

function ce_recommendations_ce_differs(array $current, array $planned, float $epsilon = 0.0001): bool
{
    $el_diff = abs((float) ($current['effectiveness_likelihood'] ?? 0) - (float) ($planned['effectiveness_likelihood'] ?? 0));
    $ei_diff = abs((float) ($current['effectiveness_impact'] ?? 0) - (float) ($planned['effectiveness_impact'] ?? 0));

    return ($el_diff > $epsilon) || ($ei_diff > $epsilon);
}

function ce_recommendations_has_positive_impact(array $row): bool
{
    return ((float) ($row['delta_risk'] ?? 0) > 0.000001)
        || ((float) ($row['delta_risk_display'] ?? 0) > 0.0001);
}

/**
 * @param array<string, mixed> $base
 * @return array<string, mixed>
 */
function ce_recommendations_compute_impact(
    array $ctx,
    int $control_id,
    float $simulate_el,
    float $simulate_ei,
    array $base,
    string $simulation_mode,
    ?float $efficiency_divisor = null
): array {
    $simulated_controls = ce_recommendations_replace_control_ce(
        $ctx['current_controls'],
        $control_id,
        $simulate_el,
        $simulate_ei
    );

    $before = ce_recompute_from_controls(
        (int) $ctx['classicL'],
        (int) $ctx['classicI'],
        $ctx['current_controls'],
        $ctx['planned_controls']
    );
    $after = ce_recompute_from_controls(
        (int) $ctx['classicL'],
        (int) $ctx['classicI'],
        $simulated_controls,
        $ctx['planned_controls']
    );

    $delta_risk = round((float) $before['current']['score'] - (float) $after['current']['score'], 6);
    $delta_risk_display = round(
        (float) $before['current']['score_display'] - (float) $after['current']['score_display'],
        4
    );
    $delta_L = (int) $before['current']['L'] - (int) $after['current']['L'];
    $delta_I = (int) $before['current']['I'] - (int) $after['current']['I'];

    if ($efficiency_divisor !== null && $efficiency_divisor > 0) {
        $efficiency_score = round($delta_risk / $efficiency_divisor, 6);
    } else {
        $efficiency_score = $delta_risk;
    }

    return array_merge($base, [
        'simulation_mode' => $simulation_mode,
        'simulate_el' => $simulate_el,
        'simulate_ei' => $simulate_ei,
        'delta_risk' => $delta_risk,
        'delta_risk_display' => $delta_risk_display,
        'delta_L' => $delta_L,
        'delta_I' => $delta_I,
        'efficiency_score' => $efficiency_score,
        'simulated_risk' => (float) $after['current']['score'],
        'simulated_risk_display' => (float) $after['current']['score_display'],
        'current_risk' => (float) $before['current']['score'],
        'current_risk_display' => (float) $before['current']['score_display'],
        'applicable' => ce_recommendations_has_positive_impact([
            'delta_risk' => $delta_risk,
            'delta_risk_display' => $delta_risk_display,
        ]),
    ]);
}

/**
 * Simulate promoting one control's catalog maturity to desired_maturity (no DB writes).
 *
 * Falls back to planned CE on the current leg when catalog has no maturity headroom
 * but planned CE differs from current (matches Hybrid D target risk model).
 *
 * @return array<string, mixed>|false
 */
function simulate_control_impact(int $risk_id, int $control_id)
{
    $ctx = ce_recommendations_load_context($risk_id);
    if ($ctx === false || $control_id <= 0) {
        return false;
    }

    if (!in_array($control_id, $ctx['control_ids'], true)) {
        return false;
    }

    $catalog = get_framework_control_by_id($control_id);
    if ($catalog === []) {
        return false;
    }

    $current_maturity = (int) ($catalog['control_maturity'] ?? 0);
    $desired_maturity = (int) ($catalog['desired_maturity'] ?? 0);
    $maturity_gap = $desired_maturity - $current_maturity;

    $label = trim((string) ($catalog['control_number'] ?? '') . ' ' . (string) ($catalog['short_name'] ?? ''));
    if ($label === '') {
        $label = '#' . $control_id;
    }

    $current_row = ce_recommendations_find_control_row($ctx['current_controls'], $control_id);
    $planned_row = ce_recommendations_get_planned_row($ctx, $control_id);
    $is_manual = $current_row !== null && ce_recommendations_is_manual_ce($current_row);

    $base = [
        'control_id' => $control_id,
        'control_number' => (string) ($catalog['control_number'] ?? ''),
        'control_name' => (string) ($catalog['short_name'] ?? ''),
        'control_label' => $label,
        'current_maturity' => $current_maturity,
        'target_maturity' => $desired_maturity,
        'maturity_gap' => $maturity_gap,
        'manual_ce' => $is_manual,
        'applicable' => false,
    ];

    $candidates = [];

    if ($desired_maturity > 0 && $maturity_gap > 0 && !$is_manual) {
        $target_ce = get_default_ce_li_from_control($control_id, 'target');
        $maturity_impact = ce_recommendations_compute_impact(
            $ctx,
            $control_id,
            (float) ($target_ce['el'] ?? 0),
            (float) ($target_ce['ei'] ?? 0),
            array_merge($base, ['skip_reason' => null]),
            'maturity',
            (float) $maturity_gap
        );
        if (!empty($maturity_impact['applicable'])) {
            $candidates[] = $maturity_impact;
        }
    }

    if ($planned_row !== null && $current_row !== null
        && ce_recommendations_ce_differs($current_row, $planned_row)) {
        $planned_impact = ce_recommendations_compute_impact(
            $ctx,
            $control_id,
            (float) ($planned_row['effectiveness_likelihood'] ?? 0),
            (float) ($planned_row['effectiveness_impact'] ?? 0),
            array_merge($base, [
                'target_maturity' => $desired_maturity > 0 ? $desired_maturity : $current_maturity,
                'maturity_gap' => max(1, abs($maturity_gap)),
            ]),
            'planned_ce',
            null
        );
        if (!empty($planned_impact['applicable'])) {
            $candidates[] = $planned_impact;
        }
    }

    if ($candidates === []) {
        $reason = 'no_impact';
        if ($desired_maturity <= 0 && ($planned_row === null || $current_row === null)) {
            $reason = 'no_target_maturity';
        } elseif ($maturity_gap <= 0 && ($planned_row === null || !ce_recommendations_ce_differs($current_row ?? [], $planned_row ?? []))) {
            $reason = 'already_at_target';
        } elseif ($is_manual && ($planned_row === null || !ce_recommendations_ce_differs($current_row, $planned_row))) {
            $reason = 'manual_ce';
        }

        return array_merge($base, [
            'delta_risk' => 0.0,
            'delta_risk_display' => 0.0,
            'delta_L' => 0,
            'delta_I' => 0,
            'efficiency_score' => 0.0,
            'simulation_mode' => '',
            'simulate_el' => 0.0,
            'simulate_ei' => 0.0,
            'simulated_risk' => $ctx['current_risk_raw'],
            'simulated_risk_display' => $ctx['current_risk_display'],
            'skip_reason' => $reason,
        ]);
    }

    usort($candidates, static function (array $a, array $b): int {
        $delta_cmp = ((float) ($b['delta_risk'] ?? 0)) <=> ((float) ($a['delta_risk'] ?? 0));
        if ($delta_cmp !== 0) {
            return $delta_cmp;
        }

        return ((float) ($b['efficiency_score'] ?? 0)) <=> ((float) ($a['efficiency_score'] ?? 0));
    });

    return $candidates[0];
}

/**
 * @return array<int, array<string, mixed>>
 */
function rank_controls_by_impact(int $risk_id): array
{
    $ctx = ce_recommendations_load_context($risk_id);
    if ($ctx === false) {
        return [];
    }

    $ranked = [];
    foreach ($ctx['control_ids'] as $control_id) {
        $impact = simulate_control_impact($risk_id, (int) $control_id);
        if ($impact === false) {
            continue;
        }
        $ranked[] = $impact;
    }

    usort($ranked, static function (array $a, array $b): int {
        $delta_cmp = ((float) ($b['delta_risk'] ?? 0)) <=> ((float) ($a['delta_risk'] ?? 0));
        if ($delta_cmp !== 0) {
            return $delta_cmp;
        }

        return ((float) ($b['efficiency_score'] ?? 0)) <=> ((float) ($a['efficiency_score'] ?? 0));
    });

    $rank = 1;
    foreach ($ranked as &$row) {
        $row['rank'] = $rank++;
    }
    unset($row);

    return $ranked;
}

/**
 * Greedy recommendation: cumulatively simulate maturity promotion until target risk is reached.
 *
 * @return array<string, mixed>|false
 */
function recommend_controls_for_target(int $risk_id, ?float $target_risk = null)
{
    $ctx = ce_recommendations_load_context($risk_id);
    if ($ctx === false) {
        return false;
    }

    if ($target_risk === null) {
        $target_risk = (float) ($ctx['target_risk_display'] ?? 0);
    }

    $target_risk = max(0.0, (float) $target_risk);
    $ranked = rank_controls_by_impact($risk_id);

    $working_controls = ce_recommendations_clone_control_rows($ctx['current_controls']);
    $recommended = [];
    $applied_ids = [];

    foreach ($ranked as $item) {
        if (empty($item['applicable']) || !ce_recommendations_has_positive_impact($item)) {
            continue;
        }

        $control_id = (int) ($item['control_id'] ?? 0);
        if ($control_id <= 0 || in_array($control_id, $applied_ids, true)) {
            continue;
        }

        $working_controls = ce_recommendations_replace_control_ce(
            $working_controls,
            $control_id,
            (float) ($item['simulate_el'] ?? 0),
            (float) ($item['simulate_ei'] ?? 0)
        );

        $pipeline = ce_recompute_from_controls(
            (int) $ctx['classicL'],
            (int) $ctx['classicI'],
            $working_controls,
            $ctx['planned_controls']
        );

        $recommended[] = array_merge($item, [
            'cumulative_risk_display' => (float) ($pipeline['current']['score_display'] ?? 0),
        ]);
        $applied_ids[] = $control_id;

        if ((float) ($pipeline['current']['score_display'] ?? INF) <= $target_risk + 1e-9) {
            break;
        }
    }

    $final = ce_recompute_from_controls(
        (int) $ctx['classicL'],
        (int) $ctx['classicI'],
        $working_controls,
        $ctx['planned_controls']
    );

    $expected_display = (float) ($final['current']['score_display'] ?? 0);
    $total_delta_display = round((float) $ctx['current_risk_display'] - $expected_display, 4);

    return [
        'risk_id' => (int) $ctx['display_risk_id'],
        'target_risk' => $target_risk,
        'current_risk' => (float) $ctx['current_risk_display'],
        'expected_risk' => $expected_display,
        'expected_risk_display' => $expected_display,
        'total_delta' => $total_delta_display,
        'total_delta_display' => $total_delta_display,
        'recommended_controls' => $recommended,
        'recommended_control_ids' => array_values(array_map(static function (array $row): int {
            return (int) ($row['control_id'] ?? 0);
        }, $recommended)),
        'meets_target' => $expected_display <= $target_risk + 1e-9,
    ];
}

/**
 * @return array<string, mixed>|false
 */
function ce_get_control_recommendations(int $risk_id, ?float $target_risk = null)
{
    $ctx = ce_recommendations_load_context($risk_id);
    if ($ctx === false) {
        return false;
    }

    $ranked = rank_controls_by_impact($risk_id);
    $recommendation = recommend_controls_for_target($risk_id, $target_risk);
    if ($recommendation === false) {
        return false;
    }

    return [
        'risk_id' => (int) $ctx['display_risk_id'],
        'current_risk' => (float) $ctx['current_risk_display'],
        'target_risk' => $target_risk !== null
            ? (float) $target_risk
            : (float) ($ctx['target_risk_display'] ?? 0),
        'ranked_controls' => $ranked,
        'recommendation' => $recommendation,
    ];
}

/**
 * Apply hybrid planned CE values to current CE for one control on one risk (explicit user action).
 *
 * @return array{ok:bool, reason?:string}
 */
function ce_apply_planned_ce_on_risk(int $internal_risk_id, int $control_id): array
{
    if ($internal_risk_id <= 0 || $control_id <= 0) {
        return ['ok' => false, 'reason' => 'invalid'];
    }

    if (!function_exists('ce_hybrid_resolve_controls_for_scoring')) {
        require_once realpath(__DIR__ . '/ce_hybrid_scoring.php');
    }
    if (!function_exists('ce_autofill_mark_manual')) {
        require_once realpath(__DIR__ . '/ce_autofill.php');
    }

    $resolved = ce_hybrid_resolve_controls_for_scoring($internal_risk_id);
    $current_row = null;
    $planned_row = null;
    foreach ($resolved['current'] as $row) {
        if ((int) ($row['control_id'] ?? 0) === $control_id) {
            $current_row = $row;
            break;
        }
    }
    foreach ($resolved['planned'] as $row) {
        if ((int) ($row['control_id'] ?? 0) === $control_id) {
            $planned_row = $row;
            break;
        }
    }

    if ($current_row === null || $planned_row === null) {
        return ['ok' => false, 'reason' => 'missing_ce_rows'];
    }

    if (!ce_recommendations_ce_differs($current_row, $planned_row)) {
        return ['ok' => false, 'reason' => 'no_planned_delta'];
    }

    $el = (float) ($planned_row['effectiveness_likelihood'] ?? 0);
    $ei = (float) ($planned_row['effectiveness_impact'] ?? 0);
    $seen = [];
    $ok = ce_upsert_control_effectiveness($internal_risk_id, $control_id, $el, $ei, 'current', $seen);
    if (!$ok) {
        return ['ok' => false, 'reason' => 'upsert_failed'];
    }

    ce_autofill_mark_manual($internal_risk_id, [$control_id], 'current');

    if (function_exists('write_log')) {
        $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
        $user = isset($_SESSION['user']) ? (string) $_SESSION['user'] : '';
        $display_risk_id = get_display_risk_id($internal_risk_id);
        $catalog = get_framework_control_by_id($control_id);
        $label = trim((string) ($catalog['control_number'] ?? '') . ' ' . (string) ($catalog['short_name'] ?? ''));
        if ($label === '') {
            $label = '#' . $control_id;
        }
        $message = sprintf(
            'Control "%s" (ID %d) current CE set from planned values (%.1f%% / %.1f%%) on risk %d by user "%s".',
            $label,
            $control_id,
            $el * 100.0,
            $ei * 100.0,
            $display_risk_id,
            $user
        );
        write_log($display_risk_id, $uid, $message, 'risk');
        write_log($control_id + 1000, $uid, $message, 'control');
    }

    return ['ok' => true];
}
