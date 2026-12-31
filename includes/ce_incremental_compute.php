<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.5 — incremental risk compute (delta engine).
 *
 * Recomputes only affected dimensions from a minimal in-memory risk state.
 * No ce_control_graph_preload(), no ce_risk_batch_preload_for_risks(), no schema introspection.
 */

function ce_incremental_compute_enabled(): bool
{
    if (!empty($GLOBALS['ce_incremental_compute_force'])) {
        return true;
    }
    if (!empty($GLOBALS['ce_settings_snapshot_loaded']) && is_array($GLOBALS['ce_settings_snapshot'] ?? null)) {
        return ($GLOBALS['ce_settings_snapshot']['ce_incremental_compute_enabled'] ?? '1') !== '0';
    }
    if (isset($GLOBALS['setting_ce_incremental_compute_enabled'])) {
        return $GLOBALS['setting_ce_incremental_compute_enabled'] !== '0';
    }

    return true;
}

function ce_incremental_stats_reset(): void
{
    $GLOBALS['ce_incremental_stats'] = [
        'delta_compute_calls' => 0,
        'delta_compute_time_ms' => 0.0,
        'fallback_calls' => 0,
    ];
    $GLOBALS['ce_incremental_state_cache'] = [];
}

/**
 * @return array<string, mixed>
 */
function ce_incremental_stats(): array
{
    if (!isset($GLOBALS['ce_incremental_stats']) || !is_array($GLOBALS['ce_incremental_stats'])) {
        ce_incremental_stats_reset();
    }

    return $GLOBALS['ce_incremental_stats'];
}

/**
 * @return array<string, mixed>
 */
function ce_incremental_merge_profiler_report(array $report): array
{
    if (!ce_incremental_compute_enabled()) {
        return $report;
    }

    $stats = ce_incremental_stats();
    $report['incremental_compute'] = [
        'delta_compute_calls' => (int) ($stats['delta_compute_calls'] ?? 0),
        'delta_compute_time_ms' => round((float) ($stats['delta_compute_time_ms'] ?? 0.0), 2),
        'fallback_calls' => (int) ($stats['fallback_calls'] ?? 0),
    ];

    return $report;
}

/**
 * Request-scoped dependency map from an already-loaded control graph (optional).
 *
 * @return array<int, array{affects: array<int, string>, risks: array<int, int>}>
 */
function ce_incremental_dependency_map(): array
{
    if (!empty($GLOBALS['ce_incremental_dependency_map']) && is_array($GLOBALS['ce_incremental_dependency_map'])) {
        return $GLOBALS['ce_incremental_dependency_map'];
    }

    $map = [];
    if (!function_exists('ce_control_graph_is_loaded') || !ce_control_graph_is_loaded()) {
        $GLOBALS['ce_incremental_dependency_map'] = $map;

        return $map;
    }

    if (!function_exists('ce_control_graph_get_edges')) {
        require_once realpath(__DIR__ . '/ce_control_graph_cache.php');
    }
    if (!function_exists('ce_control_graph_get_edges')) {
        $GLOBALS['ce_incremental_dependency_map'] = $map;

        return $map;
    }

    foreach (ce_control_graph_get_edges() as $edge) {
        if (!is_array($edge)) {
            continue;
        }
        $control_id = (int) ($edge['control_id'] ?? 0);
        $risk_id = (int) ($edge['risk_id'] ?? 0);
        if ($control_id <= 0 || $risk_id <= 0) {
            continue;
        }
        if (!isset($map[$control_id])) {
            $map[$control_id] = ['affects' => ['likelihood', 'impact'], 'risks' => []];
        }
        $map[$control_id]['risks'][$risk_id] = $risk_id;
    }

    $GLOBALS['ce_incremental_dependency_map'] = $map;

    return $map;
}

/**
 * @return array<string, mixed>|false
 */
function ce_incremental_load_base(int $internal_id)
{
    if ($internal_id <= 0 || !function_exists('db_open')) {
        return false;
    }

    $db = db_open();
    $extra = '';
    if (function_exists('field_exists_in_table') && field_exists_in_table('manual_override_current', 'risk_scoring')) {
        $extra .= ', rs.manual_override_current';
    }
    if (function_exists('field_exists_in_table') && field_exists_in_table('manual_override_target', 'risk_scoring')) {
        $extra .= ', rs.manual_override_target';
    }
    $stmt = $db->prepare("
        SELECT
            rs.calculated_risk,
            rs.CLASSIC_likelihood,
            rs.CLASSIC_impact,
            rs.current_likelihood,
            rs.current_impact,
            rs.target_likelihood,
            rs.target_impact
            {$extra}
        FROM risk_scoring rs
        WHERE rs.id = :id
        LIMIT 1
    ");
    $stmt->bindParam(':id', $internal_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$row) {
        return false;
    }

    $classicL = max(1, (int) ($row['CLASSIC_likelihood'] ?? 1));
    $classicI = max(1, (int) ($row['CLASSIC_impact'] ?? 1));

    return [
        'classic_l' => $classicL,
        'classic_i' => $classicI,
        'calculated_risk' => isset($row['calculated_risk']) ? (float) $row['calculated_risk'] : 0.0,
        'current_likelihood' => $row['current_likelihood'] ?? null,
        'current_impact' => $row['current_impact'] ?? null,
        'target_likelihood' => $row['target_likelihood'] ?? null,
        'target_impact' => $row['target_impact'] ?? null,
        'manual_override_current' => !empty($row['manual_override_current']),
        'manual_override_target' => !empty($row['manual_override_target']),
    ];
}

/**
 * Minimal per-risk state (request-scoped cache).
 *
 * @return array<string, mixed>|false
 */
function ce_get_cached_risk_state(int $display_risk_id)
{
    if ($display_risk_id <= 0) {
        return false;
    }

    if (!isset($GLOBALS['ce_incremental_state_cache']) || !is_array($GLOBALS['ce_incremental_state_cache'])) {
        ce_incremental_stats_reset();
    }

    if (isset($GLOBALS['ce_incremental_state_cache'][$display_risk_id])) {
        return $GLOBALS['ce_incremental_state_cache'][$display_risk_id];
    }

    $internal_id = get_internal_risk_id($display_risk_id);
    if ($internal_id <= 0) {
        return false;
    }

    $base = ce_incremental_load_base($internal_id);
    if ($base === false) {
        return false;
    }

    if (!function_exists('ce_load_control_effectiveness_compute')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }
    if (!function_exists('ce_ui_index_by_control_id')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
    }

    $loaded = ce_load_control_effectiveness_compute($internal_id);

    $state = [
        'display_id' => $display_risk_id,
        'internal_id' => $internal_id,
        'base' => $base,
        'controls' => [
            'current' => ce_ui_index_by_control_id($loaded['current']),
            'planned' => ce_ui_index_by_control_id($loaded['planned']),
        ],
    ];

    $GLOBALS['ce_incremental_state_cache'][$display_risk_id] = $state;

    return $state;
}

/**
 * @param array<string, mixed> $state
 * @param array<string, mixed> $changes
 * @return array<string, mixed>
 */
function ce_apply_changes(array $state, array $changes): array
{
    $status = ($changes['ce_status'] ?? $changes['status'] ?? 'current') === 'planned' ? 'planned' : 'current';
    $bucket = &$state['controls'][$status];

    if (!empty($changes['control_ids_removed']) && is_array($changes['control_ids_removed'])) {
        foreach ($changes['control_ids_removed'] as $cid) {
            unset($bucket[(int) $cid]);
        }
    }

    $control_updates = [];
    if (!empty($changes['controls']) && is_array($changes['controls'])) {
        foreach ($changes['controls'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cid = (int) ($row['control_id'] ?? 0);
            if ($cid > 0) {
                $control_updates[$cid] = $row;
            }
        }
    }

    if (isset($changes['control_id'])) {
        $cid = (int) $changes['control_id'];
        if ($cid > 0) {
            $control_updates[$cid] = array_merge($control_updates[$cid] ?? [], $changes);
        }
    }

    foreach ($control_updates as $cid => $row) {
        $existing = $bucket[$cid] ?? [
            'control_id' => $cid,
            'status' => $status,
            'effectiveness_likelihood' => 0.0,
            'effectiveness_impact' => 0.0,
        ];

        $eff_l = ce_incremental_resolve_effectiveness(
            $row['eff_l'] ?? $row['effective_l'] ?? null,
            $existing['effectiveness_likelihood'] ?? 0.0
        );
        $eff_i = ce_incremental_resolve_effectiveness(
            $row['eff_i'] ?? $row['effective_i'] ?? null,
            $existing['effectiveness_impact'] ?? 0.0
        );

        if (isset($row['ce_l']) || isset($row['ce_likelihood']) || isset($row['ce_i']) || isset($row['ce_impact'])) {
            $ce_l = ce_incremental_resolve_effectiveness($row['ce_l'] ?? $row['ce_likelihood'] ?? null, null);
            $ce_i = ce_incremental_resolve_effectiveness($row['ce_i'] ?? $row['ce_impact'] ?? null, null);
            if ($ce_l !== null) {
                $existing['ce_likelihood'] = $ce_l;
            }
            if ($ce_i !== null) {
                $existing['ce_impact'] = $ce_i;
            }
        }

        if ($eff_l !== null) {
            $existing['effectiveness_likelihood'] = $eff_l;
        }
        if ($eff_i !== null) {
            $existing['effectiveness_impact'] = $eff_i;
        }

        $existing['control_id'] = $cid;
        $existing['status'] = $status;
        $bucket[$cid] = $existing;
    }

    if (!empty($changes['control_ids_added']) && is_array($changes['control_ids_added'])) {
        foreach ($changes['control_ids_added'] as $cid) {
            $cid = (int) $cid;
            if ($cid <= 0) {
                continue;
            }
            if (!isset($bucket[$cid])) {
                $bucket[$cid] = [
                    'control_id' => $cid,
                    'status' => $status,
                    'effectiveness_likelihood' => 0.0,
                    'effectiveness_impact' => 0.0,
                ];
            }
        }
    }

    if (isset($changes['ce_likelihood']) || isset($changes['ce_impact'])) {
        $state['aggregate_override'] = [
            'ce_likelihood' => isset($changes['ce_likelihood']) ? (float) $changes['ce_likelihood'] : null,
            'ce_impact' => isset($changes['ce_impact']) ? (float) $changes['ce_impact'] : null,
        ];
    }

    return $state;
}

/**
 * Normalize client or DB effectiveness to 0–1 fraction (matches risk_control_effectiveness storage).
 *
 * @param mixed $value
 */
function ce_incremental_resolve_effectiveness($value, $fallback): ?float
{
    if ($value === null || $value === '') {
        return $fallback !== null ? max(0.0, min(1.0, (float) $fallback)) : null;
    }
    $v = (float) $value;
    if ($v > 1.0) {
        return max(0.0, min(1.0, $v / 100.0));
    }

    return max(0.0, min(1.0, $v));
}

/**
 * @param array<string, mixed> $changes
 * @return array<int, string>
 */
function ce_incremental_detect_affected_dimensions(array $changes): array
{
    $affected = [];

    $control_touched = !empty($changes['controls'])
        || !empty($changes['control_ids_added'])
        || !empty($changes['control_ids_removed'])
        || isset($changes['control_id']);

    if ($control_touched) {
        return ['likelihood', 'impact'];
    }

    if (isset($changes['ce_likelihood']) || isset($changes['ce_l']) || isset($changes['ce_l_percent'])) {
        $affected[] = 'likelihood';
    }
    if (isset($changes['ce_impact']) || isset($changes['ce_i']) || isset($changes['ce_i_percent'])) {
        $affected[] = 'impact';
    }

    if ($affected === [] && (isset($changes['control_id']) || !empty($changes['controls']))) {
        return ['likelihood', 'impact'];
    }

    return array_values(array_unique($affected));
}

/**
 * @param array<int, array<string, mixed>> $indexed
 * @return array<int, array<string, mixed>>
 */
function ce_incremental_rows_to_compute(array $indexed, string $status): array
{
    $rows = [];
    foreach ($indexed as $cid => $row) {
        $cid = (int) $cid;
        if ($cid <= 0 || !is_array($row)) {
            continue;
        }
        $rows[] = [
            'control_id' => $cid,
            'effectiveness_likelihood' => (float) ($row['effectiveness_likelihood'] ?? 0),
            'effectiveness_impact' => (float) ($row['effectiveness_impact'] ?? 0),
            'status' => $status,
        ];
    }

    return $rows;
}

/**
 * Overlay in-memory CE edits onto hybrid-resolved control rows (matches get_risk_scores).
 *
 * @param array<int, array<string, mixed>> $base_rows
 * @param array<int, array<string, mixed>> $overrides_by_id
 * @return array<int, array<string, mixed>>
 */
function ce_incremental_overlay_controls(array $base_rows, array $overrides_by_id, string $status): array
{
    $indexed = [];
    foreach ($base_rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $indexed[$cid] = $row;
        }
    }

    foreach ($overrides_by_id as $cid => $ov) {
        $cid = (int) $cid;
        if ($cid <= 0 || !is_array($ov)) {
            continue;
        }
        $existing = $indexed[$cid] ?? [
            'control_id' => $cid,
            'status' => $status,
            'effectiveness_likelihood' => 0.0,
            'effectiveness_impact' => 0.0,
        ];
        if (isset($ov['effectiveness_likelihood'])) {
            $existing['effectiveness_likelihood'] = (float) $ov['effectiveness_likelihood'];
        }
        if (isset($ov['effectiveness_impact'])) {
            $existing['effectiveness_impact'] = (float) $ov['effectiveness_impact'];
        }
        $indexed[$cid] = $existing;
    }

    $rows = [];
    foreach ($indexed as $row) {
        $rows[] = [
            'control_id' => (int) ($row['control_id'] ?? 0),
            'effectiveness_likelihood' => (float) ($row['effectiveness_likelihood'] ?? 0),
            'effectiveness_impact' => (float) ($row['effectiveness_impact'] ?? 0),
            'status' => $status,
        ];
    }

    return $rows;
}

/**
 * @param array<string, mixed> $state
 * @return array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>}
 */
function ce_incremental_effective_control_sets(array $state): array
{
    $internal_id = (int) ($state['internal_id'] ?? 0);
    $overrides_current = is_array($state['controls']['current'] ?? null) ? $state['controls']['current'] : [];
    $overrides_planned = is_array($state['controls']['planned'] ?? null) ? $state['controls']['planned'] : [];

    if (!function_exists('ce_hybrid_resolve_controls_for_scoring')) {
        require_once realpath(__DIR__ . '/ce_hybrid_scoring.php');
    }

    $prev_deferral = $GLOBALS['ce_deferral_force_compute'] ?? false;
    $GLOBALS['ce_deferral_force_compute'] = true;
    $resolved = ce_hybrid_resolve_controls_for_scoring($internal_id);
    $GLOBALS['ce_deferral_force_compute'] = $prev_deferral;

    $use_resolved = !empty($resolved['current']) || !empty($resolved['planned']);
    if ($use_resolved) {
        return [
            'current' => ce_incremental_overlay_controls($resolved['current'], $overrides_current, 'current'),
            'planned' => ce_incremental_overlay_controls($resolved['planned'], $overrides_planned, 'planned'),
        ];
    }

    return [
        'current' => ce_incremental_rows_to_compute($overrides_current, 'current'),
        'planned' => ce_incremental_rows_to_compute($overrides_planned, 'planned'),
    ];
}

/**
 * @param array<string, mixed> $state
 * @param array<string, mixed> $base
 * @return array<string, mixed>
 */
function ce_incremental_compute_legs(array $state, array $base): array
{
    if (!function_exists('compute_ce_pipeline_stages')) {
        require_once realpath(__DIR__ . '/ce_pipeline.php');
    }
    if (!function_exists('ce_build_leg')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }
    if (!function_exists('ce_target_degradation_allowed')) {
        require_once realpath(__DIR__ . '/ce_target_policy.php');
    }

    $classicL = (int) ($base['classic_l'] ?? 1);
    $classicI = (int) ($base['classic_i'] ?? 1);
    $sets = ce_incremental_effective_control_sets($state);
    $current_rows = $sets['current'];
    $planned_rows = $sets['planned'];

    $ce_stages = compute_ce_pipeline_stages($current_rows, $planned_rows);
    $ceLc = (float) $ce_stages['CE_L_current'];
    $ceIc = (float) $ce_stages['CE_I_current'];

    $allow_degradation = ce_target_degradation_allowed();
    $has_planned = $planned_rows !== [];
    $has_current = $current_rows !== [];

    $incrL_detail = ce_incremental_axis_detail_empty();
    $incrI_detail = ce_incremental_axis_detail_empty();
    $ceLpIncremental = 0.0;
    $ceIpIncremental = 0.0;
    $ceLpOperating = (float) $ce_stages['CE_L_target'];
    $ceIpOperating = (float) $ce_stages['CE_I_target'];

    $use_norm = function_exists('ce_normalized_linear_enabled') && ce_normalized_linear_enabled();
    if ($use_norm) {
        $inherent = ce_norm_build_leg($classicL, $classicI, 0.0, 0.0, false);
    } else {
        $inherent = ce_build_leg($classicL, $classicI, 0.0, 0.0, false);
    }
    $stored_inherent = (float) ($base['calculated_risk'] ?? 0);
    if ($stored_inherent > 0 && !$use_norm) {
        $inherent['score_display'] = $stored_inherent;
    }

    if (!$has_current) {
        $current = array_merge($inherent, ['source' => 'inherent_no_controls']);
    } elseif ($use_norm) {
        $current = ce_norm_build_leg($classicL, $classicI, $ceLc, $ceIc, true);
        $current['source'] = 'normalized_linear';
    } else {
        $current = ce_build_leg($classicL, $classicI, $ceLc, $ceIc, true);
        $current['source'] = 'layered_3d_matrix';
    }

    // Phase 3: Target always independent (planned OCE on L₀/I₀).
    ce_p5_target_calculation_mode();
    $target = ce_build_target_leg_independent(
        $classicL,
        $classicI,
        $ceLpOperating,
        $ceIpOperating,
        $has_planned,
        $current
    );

    return [
        'inherent' => $inherent,
        'current' => $current,
        'target' => $target,
        'rows' => [
            'current' => $current_rows,
            'planned' => $planned_rows,
        ],
        'mitigation' => [
            'current' => [
                'l' => (float) ce_compute_ce($current_rows, 'likelihood', ['mode' => CE_COMPUTE_MODE_PRODUCT]),
                'i' => (float) ce_compute_ce($current_rows, 'impact', ['mode' => CE_COMPUTE_MODE_PRODUCT]),
            ],
            'planned' => [
                'l' => (float) ce_compute_ce($planned_rows, 'likelihood', ['mode' => CE_COMPUTE_MODE_PRODUCT]),
                'i' => (float) ce_compute_ce($planned_rows, 'impact', ['mode' => CE_COMPUTE_MODE_PRODUCT]),
            ],
        ],
    ];
}

/**
 * @param array<string, mixed> $legs
 * @param array<string, mixed> $state
 * @return array<string, mixed>
 */
function ce_incremental_build_summary(array $legs, array $state, string $status): array
{
    $status = ($status === 'planned') ? 'planned' : 'current';
    $leg_key = $status === 'planned' ? 'target' : 'current';
    $leg = $legs[$leg_key] ?? [];
    $inh = $legs['inherent'] ?? [];

    $mit = $legs['mitigation'][$status] ?? ['l' => 0.0, 'i' => 0.0];
    $mit_l = (float) ($mit['l'] ?? 0);
    $mit_i = (float) ($mit['i'] ?? 0);
    $total_mitigation = max($mit_l, $mit_i);

    $residual_score = (float) ($leg['score_display'] ?? $leg['score'] ?? 0);
    $likelihood = (int) ($leg['L'] ?? 0);
    $impact = (int) ($leg['I'] ?? 0);

    $row_count = count($state['controls'][$status] ?? []);

    $summary = [
        'control_count' => $row_count,
        'total_mitigation_percent' => $total_mitigation,
        'total_mitigation_l' => $mit_l,
        'total_mitigation_i' => $mit_i,
        'inherent_score' => (float) ($inh['score_display'] ?? $inh['score'] ?? 0),
        'residual_score' => $residual_score,
        'likelihood' => $likelihood,
        'impact' => $impact,
        'risk_score' => $residual_score,
    ];

    if (!function_exists('ce_summary_axis_indicator_color')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    if (!function_exists('riskLevel')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }

    $summary['risk_level'] = (string) ($leg['risk_level_label'] ?? riskLevel($residual_score));
    $summary['color_l'] = ce_summary_axis_indicator_color($likelihood, 'likelihood');
    $summary['color_i'] = ce_summary_axis_indicator_color($impact, 'impact');
    $summary['color_score'] = ce_summary_score_indicator_color($likelihood, $impact, $residual_score);
    $summary['color_level'] = $summary['color_score'];

    if (!function_exists('ce_layered_format_ordinal_display')) {
        require_once realpath(__DIR__ . '/ce_layered_3d_matrix.php');
    }
    $summary['l_display'] = $likelihood > 0
        ? ce_layered_format_ordinal_display($likelihood, 'likelihood')
        : '—';
    $summary['i_display'] = $impact > 0
        ? ce_layered_format_ordinal_display($impact, 'impact')
        : '—';

    if (!function_exists('ce_delta_roi_from_legs')) {
        require_once realpath(__DIR__ . '/ce_delta_roi.php');
    }
    $from_leg = $status === 'planned' ? ($legs['current'] ?? []) : ($legs['inherent'] ?? []);
    $delta_block = ce_delta_roi_from_legs($legs['inherent'] ?? [], $legs['current'] ?? [], $legs['target'] ?? []);
    $summary['from_score'] = (float) ce_delta_leg_score($from_leg);
    $summary['delta_r'] = $status === 'planned'
        ? (float) ($delta_block['delta_r_planned'] ?? 0)
        : (float) ($delta_block['delta_r_current'] ?? 0);
    $summary['delta_r_current'] = (float) ($delta_block['delta_r_current'] ?? 0);
    $summary['delta_r_target'] = (float) ($delta_block['delta_r_target'] ?? 0);
    $summary['delta_r_planned'] = (float) ($delta_block['delta_r_planned'] ?? 0);
    // Signed UI movement (after − before) — derived from SSOT
    $summary['delta_score'] = (int) round(ce_delta_score_change(
        (float) $summary['from_score'],
        $residual_score
    ));

    return $summary;
}

/**
 * @param array<string, mixed> $base
 */
function ce_incremental_needs_full_compute(array $base): bool
{
    if (!empty($GLOBALS['ce_incremental_force_path'])) {
        return false;
    }
    if (function_exists('ce_p5_risk_intelligence_enabled') && ce_p5_risk_intelligence_enabled()) {
        return true;
    }
    if (!empty($base['manual_override_current']) || !empty($base['manual_override_target'])) {
        return true;
    }

    return false;
}

/**
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_compute_delta(int $display_risk_id, array $changes, array $options = []): array
{
    $t0 = microtime(true);
    ce_incremental_stats();
    $GLOBALS['ce_incremental_stats']['delta_compute_calls'] = (int) ($GLOBALS['ce_incremental_stats']['delta_compute_calls'] ?? 0) + 1;
    $GLOBALS['ce_incremental_compute_active'] = true;
    $GLOBALS['ce_incremental_use_direct_ce_load'] = true;

    if (!function_exists('ce_profiler_start')) {
        require_once realpath(__DIR__ . '/ce_profiler.php');
    }
    ce_profiler_start('ce_compute_delta', CE_PROFILER_TAG_CE_CORE, ['risk_id' => $display_risk_id]);

    try {
        if (!ce_incremental_compute_enabled() && empty($options['force'])) {
            return ['ok' => false, 'fallback' => true, 'reason' => 'disabled'];
        }

        $status = ($changes['ce_status'] ?? $changes['status'] ?? 'current') === 'planned' ? 'planned' : 'current';
        $state = ce_get_cached_risk_state($display_risk_id);
        if ($state === false) {
            return ['ok' => false, 'fallback' => true, 'reason' => 'risk_not_found'];
        }

        if (ce_incremental_needs_full_compute($state['base'])) {
            $GLOBALS['ce_incremental_stats']['fallback_calls'] = (int) ($GLOBALS['ce_incremental_stats']['fallback_calls'] ?? 0) + 1;
            $fallback = ce_incremental_fallback_full_compute($display_risk_id, $status);
            if ($fallback !== false) {
                return $fallback;
            }

            return ['ok' => false, 'fallback' => true, 'reason' => 'complex_scoring_mode'];
        }

        $state = ce_apply_changes($state, $changes);
        $GLOBALS['ce_incremental_state_cache'][$display_risk_id] = $state;

        $affected = ce_incremental_detect_affected_dimensions($changes);
        $legs = ce_incremental_compute_legs($state, $state['base']);

        $leg_key = $status === 'planned' ? 'target' : 'current';
        $leg = $legs[$leg_key] ?? [];
        $summary = ce_incremental_build_summary($legs, $state, $status);

        $elapsed_ms = (microtime(true) - $t0) * 1000.0;
        $GLOBALS['ce_incremental_stats']['delta_compute_time_ms'] = (float) ($GLOBALS['ce_incremental_stats']['delta_compute_time_ms'] ?? 0.0) + $elapsed_ms;

        return [
            'ok' => true,
            'fallback' => false,
            'affected' => $affected,
            'delta' => [
                'likelihood' => (int) ($leg['L'] ?? 0),
                'impact' => (int) ($leg['I'] ?? 0),
                'risk_score' => (float) ($leg['score_display'] ?? $leg['score'] ?? 0),
            ],
            'summary' => $summary,
            'elapsed_ms' => round($elapsed_ms, 2),
        ];
    } catch (Throwable $e) {
        $GLOBALS['ce_incremental_stats']['fallback_calls'] = (int) ($GLOBALS['ce_incremental_stats']['fallback_calls'] ?? 0) + 1;
        $fallback = ce_incremental_fallback_full_compute($display_risk_id, (string) ($changes['status'] ?? 'current'));
        if ($fallback !== false) {
            $fallback['error'] = $e->getMessage();

            return $fallback;
        }

        return ['ok' => false, 'fallback' => true, 'reason' => 'exception', 'error' => $e->getMessage()];
    } finally {
        unset($GLOBALS['ce_incremental_compute_active'], $GLOBALS['ce_incremental_use_direct_ce_load']);
        ce_profiler_end('ce_compute_delta');
    }
}

/**
 * @return array<string, mixed>|false
 */
function ce_incremental_fallback_full_compute(int $display_risk_id, string $status = 'current')
{
    if (!function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $GLOBALS['ce_deferral_force_compute'] = true;
    $scores = get_risk_scores($display_risk_id);
    if ($scores === false) {
        return false;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    $leg_key = $status === 'planned' ? 'target' : 'current';
    $leg = $scores[$leg_key] ?? [];

    $summary = [
        'likelihood' => (int) ($leg['L'] ?? 0),
        'impact' => (int) ($leg['I'] ?? 0),
        'residual_score' => (float) ($leg['score_display'] ?? $leg['score'] ?? 0),
        'risk_score' => (float) ($leg['score_display'] ?? $leg['score'] ?? 0),
    ];

    if (function_exists('ce_mitigation_compute_summary')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
        $internal_id = get_internal_risk_id($display_risk_id);
        $mitigation_id = (int) get_mitigation_id($internal_id);
        $mitigation_controls = '';
        $rows = ce_mitigation_build_rows($internal_id, $mitigation_controls, $mitigation_id, $status);
        $summary = ce_mitigation_compute_summary($internal_id, $rows, $status);
    }

    return [
        'ok' => true,
        'fallback' => true,
        'delta' => [
            'likelihood' => (int) ($leg['L'] ?? 0),
            'impact' => (int) ($leg['I'] ?? 0),
            'risk_score' => (float) ($leg['score_display'] ?? $leg['score'] ?? 0),
        ],
        'summary' => $summary,
    ];
}

/**
 * Compare delta path with full compute (tests).
 *
 * @return array<string, mixed>
 */
function ce_incremental_compare_with_full(int $display_risk_id, array $changes): array
{
    $GLOBALS['ce_incremental_force_path'] = true;
    $delta = ce_compute_delta($display_risk_id, $changes, ['force' => true]);
    unset($GLOBALS['ce_incremental_force_path']);

    $status = ($changes['ce_status'] ?? $changes['status'] ?? 'current') === 'planned' ? 'planned' : 'current';
    $full = ce_incremental_fallback_full_compute($display_risk_id, $status);
    if ($full === false || empty($delta['ok'])) {
        return ['match' => false, 'delta' => $delta, 'full' => $full];
    }

    $d = $delta['delta'] ?? [];
    $f = $full['delta'] ?? [];
    $match = (int) ($d['likelihood'] ?? -1) === (int) ($f['likelihood'] ?? -2)
        && (int) ($d['impact'] ?? -1) === (int) ($f['impact'] ?? -2)
        && abs((float) ($d['risk_score'] ?? 0) - (float) ($f['risk_score'] ?? 0)) < 0.01;

    return ['match' => $match, 'delta' => $delta, 'full' => $full];
}

/**
 * POST /api/management/risk/ce/delta-compute
 */
function api_ce_delta_compute()
{
    global $lang, $escaper;

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return json_response(405, $escaper->escapeHtml($lang['InvalidRequest'] ?? 'Invalid request.'), null);
    }

    $raw = file_get_contents('php://input');
    $payload = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($payload)) {
        $payload = $_POST;
    }

    $risk_id = (int) ($payload['risk_id'] ?? $payload['id'] ?? 0);
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid id.'), null);
    }

    if (function_exists('api_guard_risk_mitigation_tab')) {
        api_guard_risk_mitigation_tab($risk_id);
    } elseif (!check_risk_access_permission($risk_id)) {
        return json_response(403, $escaper->escapeHtml($lang['NoPermission'] ?? 'Permission denied.'), null);
    }

    if (function_exists('ce_settings_snapshot_preload_for_render')) {
        require_once realpath(__DIR__ . '/ce_settings_cache.php');
        ce_settings_snapshot_preload_for_render();
    }

    $changes = is_array($payload['changes'] ?? null) ? $payload['changes'] : $payload;
    if (isset($payload['ce_status'])) {
        $changes['ce_status'] = (string) $payload['ce_status'];
    }
    if (isset($payload['status']) && !isset($changes['status'])) {
        $changes['status'] = (string) $payload['status'];
    }

    $result = ce_compute_delta($risk_id, $changes);

    if (empty($result['ok']) && !empty($result['fallback'])) {
        return json_response(200, '', $result);
    }
    if (empty($result['ok'])) {
        return json_response(400, $escaper->escapeHtml($lang['SaveFailed'] ?? 'Compute failed.'), $result);
    }

    return json_response(200, '', $result);
}
