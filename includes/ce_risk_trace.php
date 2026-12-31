<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_likelihood_impact.php';
require_once __DIR__ . '/ce_risk_calculation_flow.php';

/**
 * Trace a single control row for AI explain / audit (P4-ready).
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function ce_risk_trace_control_row(array $row, string $status, string $dimension): array
{
    $cid = (int) ($row['control_id'] ?? 0);
    $label = trim((string) ($row['control_number'] ?? '') . ' ' . (string) ($row['control_name'] ?? ''));
    if ($label === '') {
        $label = '#' . $cid;
    }

    $effects = ce_risk_calc_per_control_effects_from_rows([$row], $dimension, $status);
    $eff = (float) ($effects[0] ?? 0.0);
    $row = ce_row_apply_legacy_operating_ce($row);
    $ce_l = ce_row_operating_ce_likelihood($row);
    $ce_i = ce_row_operating_ce_impact($row);

    return [
        'control_id' => $cid,
        'name' => $label,
        'status' => $status,
        'CE_L' => round($ce_l, 4),
        'CE_I' => round($ce_i, 4),
        'effectiveness_L' => round(ce_row_operating_ce_likelihood($row), 4),
        'effectiveness_I' => round(ce_row_operating_ce_impact($row), 4),
        'effective_' . $dimension => round($eff, 4),
    ];
}

/**
 * Build structured risk_trace for explain engine (P4).
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @param array<string, mixed> $inherent
 * @param array<string, mixed> $current
 * @param array<string, mixed> $target
 * @param array<string, mixed> $audit
 * @return array<string, mixed>
 */
function ce_build_risk_trace(
    array $inherent,
    array $current_controls,
    array $planned_controls,
    array $current,
    array $target,
    array $audit = []
): array {
    $l0 = (float) ($inherent['L0'] ?? $inherent['L'] ?? 0);
    $i0 = (float) ($inherent['I0'] ?? $inherent['I'] ?? 0);
    if ($l0 <= 0) {
        $l0 = (float) max(1, (int) ($inherent['L'] ?? 1));
    }
    if ($i0 <= 0) {
        $i0 = (float) max(1, (int) ($inherent['I'] ?? 1));
    }

    $current_trace_controls = [];
    foreach ($current_controls as $row) {
        if ((int) ($row['control_id'] ?? 0) <= 0) {
            continue;
        }
        $current_trace_controls[] = ce_risk_trace_control_row($row, 'current', 'likelihood');
        $current_trace_controls[count($current_trace_controls) - 1]['CE_I'] = round(
            ce_row_operating_ce_impact(ce_row_apply_legacy_operating_ce($row)),
            4
        );
    }

    $target_trace_controls = [];
    foreach ($planned_controls as $row) {
        if ((int) ($row['control_id'] ?? 0) <= 0) {
            continue;
        }
        $target_trace_controls[] = ce_risk_trace_control_row($row, 'planned', 'likelihood');
        $target_trace_controls[count($target_trace_controls) - 1]['CE_I'] = round(
            ce_row_operating_ce_impact(ce_row_apply_legacy_operating_ce($row)),
            4
        );
    }

    return [
        'model' => 'layered_3d_lifecycle',
        'formula' => [
            'current' => 'L_current = L0 × Π(1 − CE_L_current); I_current = I0 × Π(1 − CE_I_current)',
            'target' => 'L_target = L_current × (1 − CE_incremental_planned_L); same for I',
            'score' => 'Risk = L × I (1–25)',
        ],
        'inherent' => [
            'L' => $l0,
            'I' => $i0,
            'score' => (float) ($inherent['score_display'] ?? $inherent['score'] ?? 0),
        ],
        'current' => [
            'controls' => $current_trace_controls,
            'CE_L' => (float) ($audit['CE_current_L'] ?? $current['CE_L'] ?? 0),
            'CE_I' => (float) ($audit['CE_current_I'] ?? $current['CE_I'] ?? 0),
            'result' => [
                'L' => (int) ($current['L'] ?? 0),
                'I' => (int) ($current['I'] ?? 0),
                'continuous_L' => (float) ($current['continuous_L'] ?? 0),
                'continuous_I' => (float) ($current['continuous_I'] ?? 0),
                'score' => (float) ($current['score_display'] ?? $current['score'] ?? 0),
            ],
        ],
        'target' => [
            'controls' => $target_trace_controls,
            'CE_incremental_L' => (float) ($audit['CE_incremental_L'] ?? $target['CE_incremental_L'] ?? 0),
            'CE_incremental_I' => (float) ($audit['CE_incremental_I'] ?? $target['CE_incremental_I'] ?? 0),
            'CE_total_L' => (float) ($target['CE_total_L'] ?? $target['CE_L'] ?? $audit['CE_target_L'] ?? 0),
            'CE_total_I' => (float) ($target['CE_total_I'] ?? $target['CE_I'] ?? $audit['CE_target_I'] ?? 0),
            'result' => [
                'L' => (int) ($target['L'] ?? 0),
                'I' => (int) ($target['I'] ?? 0),
                'continuous_L' => (float) ($target['continuous_L'] ?? 0),
                'continuous_I' => (float) ($target['continuous_I'] ?? 0),
                'score' => (float) ($target['score_display'] ?? $target['score'] ?? 0),
            ],
        ],
    ];
}
