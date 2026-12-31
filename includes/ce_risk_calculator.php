<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.5 — Canonical risk calculator (single source of truth).
 *
 * Inherent = L₀ × I₀ (discrete)
 * Leg score = L₀ × (1 − CE_L) × I₀ × (1 − CE_I) on continuous axes, then snap once.
 *
 * Current and target legs use the SAME formula with DIFFERENT CE inputs — never derive
 * target from current continuous values.
 */

require_once __DIR__ . '/ce_control_library_db.php';
require_once __DIR__ . '/ce_risk_mode.php';

/**
 * Scalar risk from inherent L×I and per-axis CE (percent or fraction).
 *
 * @return array{score: float, score_display: float, continuous_L: float, continuous_I: float, CE_L: float, CE_I: float}
 */
function ce_risk_compute_scalar(int $l0, int $i0, float $ce_l, float $ce_i): array
{
    if (!function_exists('ce_build_leg')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $ce_l_f = ce_risk_percent_to_fraction($ce_l);
    $ce_i_f = ce_risk_percent_to_fraction($ce_i);
    $leg = ce_build_leg($l0, $i0, $ce_l_f, $ce_i_f, true);

    return [
        'score' => (float) ($leg['score'] ?? 0),
        'score_display' => (float) ($leg['score_display'] ?? $leg['score'] ?? 0),
        'continuous_L' => (float) ($leg['continuous_L'] ?? $l0),
        'continuous_I' => (float) ($leg['continuous_I'] ?? $i0),
        'CE_L' => $ce_l_f,
        'CE_I' => $ce_i_f,
    ];
}

/**
 * Compatibility: recompute current/target risk from canonical inputs when the
 * legacy score path does not apply a risk's controls (fresh project-created risks
 * without an approved CI/LI pipeline context). Uses ONLY canonical helpers
 * (ce_risk_compute_current_and_target → compute_ce_pipeline_stages + ce_build_leg)
 * and persists the canonical stored score/CE columns.
 *
 * @param int   $internal_risk_id
 * @param int   $display_id
 * @param array $controls result of ce_risk_load_controls_for_scoring()
 * @param array $ce_current aggregated current CE
 * @param array $ce_planned  aggregated target CE
 * @return array
 */
function ce_risk_from_controls_compat(int $internal_risk_id, int $display_id, array $controls, array $ce_current, array $ce_planned): array
{
    $l0 = 0;
    $i0 = 0;
    $db = db_open();
    $row = $db->query('SELECT CLASSIC_likelihood, CLASSIC_impact, current_likelihood, current_impact, calculated_risk FROM risk_scoring WHERE id = ' . (int) $internal_risk_id)->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        $l0 = (int) (($row['CLASSIC_likelihood'] ?: $row['current_likelihood']) ?: 0);
        $i0 = (int) (($row['CLASSIC_impact'] ?: $row['current_impact']) ?: 0);
    }
    if ($l0 < 1 || $i0 < 1) {
        // Fall back to the stored inherent score (roots).
        $calc = (float) ($row['calculated_risk'] ?? 0);
        $l0 = $l0 < 1 ? 1 : $l0;
        $i0 = $i0 < 1 ? 1 : $i0;
        if ($calc <= 0) {
            $l0 = 1;
            $i0 = 1;
        }
    }

    $stages = compute_ce_pipeline_stages($controls['current'] ?? [], $controls['planned'] ?? []);
    $ceCurL = (float) ($stages['CE_L_current'] ?? $ce_current['l'] ?? 0);
    $ceCurI = (float) ($stages['CE_I_current'] ?? $ce_current['i'] ?? 0);
    $ceTgtL = (float) ($stages['CE_L_target'] ?? $ceTgtL ?? 0);
    $ceTgtI = (float) ($stages['CE_I_target'] ?? $ceTgtI ?? 0);

    // Build BOTH legs from the canonical cumulative pipeline CE (current, and the
    // current ∪ planned future state for target). Using the pipeline's target CE
    // keeps target ≤ current (adding planned controls never worsens risk), which
    // the legacy ce_build_target_leg_independent() can violate for fresh risks.
    $current = function_exists('ce_build_leg') ? ce_build_leg($l0, $i0, $ceCurL, $ceCurI, true) : [];
    $target = function_exists('ce_build_leg') ? ce_build_leg($l0, $i0, $ceTgtL, $ceTgtI, true) : [];

    $currentScore = (float) ($current['score_display'] ?? $current['score'] ?? 0);
    $targetScore = (float) ($target['score_display'] ?? $target['score'] ?? 0);
    $inherentScore = (float) ($l0 * $i0);

    // Persist canonical stored columns so Risk Management + reporting agree.
    $residual_risk_new_clause = '';
    if (function_exists('field_exists_in_table') && field_exists_in_table('residual_risk_new', 'risk_scoring')) {
        $residual_risk_new_clause = ', residual_risk_new = ' . $targetScore;
    }
    $db->exec(
        'UPDATE risk_scoring SET current_risk = ' . $currentScore . ', target_risk = ' . $targetScore . $residual_risk_new_clause .
        ', current_likelihood = ' . (int) ($current['L'] ?? $l0) . ', current_impact = ' . (int) ($current['I'] ?? $i0) .
        ', target_likelihood = ' . (int) ($target['L'] ?? $l0) . ', target_impact = ' . (int) ($target['I'] ?? $i0) .
        ', product_l = ' . (1 - $ceCurL) . ', product_i = ' . (1 - $ceCurI) .
        ', ce_l_target = ' . $ceTgtL . ', ce_i_target = ' . $ceTgtI .
        ' WHERE id = ' . (int) $internal_risk_id
    );
    if (function_exists('field_exists_in_table') && field_exists_in_table('risk_score_current', 'risks')) {
        $fields = [];
        foreach ([
            'risk_score_current' => $currentScore,
            'risk_score_target' => $targetScore,
            'risk_score_residual' => $targetScore,
            'ce_total_l' => (1 - $ceCurL) * 100.0,
            'ce_total_i' => (1 - $ceCurI) * 100.0,
        ] as $col => $val) {
            if (field_exists_in_table($col, 'risks')) {
                $fields[$col] = $val;
            }
        }
        if ($fields) {
            $set = [];
            $params = [':id' => $internal_risk_id];
            foreach ($fields as $col => $val) {
                $set[] = "`{$col}` = :{$col}";
                $params[":{$col}"] = $val;
            }
            $stmt = $db->prepare('UPDATE risks SET ' . implode(', ', $set) . ' WHERE id = :id');
            foreach ($params as $k => $v) {
                $stmt->bindValue($k, $v, is_float($v) ? PDO::PARAM_STR : PDO::PARAM_INT);
            }
            $stmt->execute();
        }
    }
    db_close($db);

    if (function_exists('ce_risk_bust_score_caches')) {
        ce_risk_bust_score_caches($display_id);
    }

    return [
        'ok' => true,
        'compat_ce_applied' => true,
        'ce_current_l' => $ceCurL,
        'ce_current_i' => $ceCurI,
        'ce_target_l' => $ceTgtL,
        'ce_target_i' => $ceTgtI,
        'current_risk' => $currentScore,
        'target_risk' => $targetScore,
        'inherent_risk' => (float) ($l0 * $i0),
        'current_likelihood' => (int) ($current['L'] ?? $l0),
        'current_impact' => (int) ($current['I'] ?? $i0),
        'target_likelihood' => (int) ($target['L'] ?? $l0),
        'target_impact' => (int) ($target['I'] ?? $i0),
        'control_count_current' => (int) ($ce_current['count'] ?? 0),
        'control_count_planned' => (int) ($ce_planned['count'] ?? 0),
    ];
}

/**
 * Aggregate CE for a control set.
 *
 * @param array $controls
 * @return array{l:float, i:float, count:int}
 */
function ce_risk_aggregate_controls(array $controls): array
{
    if ($controls === []) {
        return ['l' => 0.0, 'i' => 0.0, 'count' => 0];
    }

    if (!function_exists('ce_compute_ce')) {
        require_once __DIR__ . '/ce_compute_ce.php';
    }

    return [
        'l' => (float) ce_compute_ce($controls, 'likelihood', ['mode' => CE_COMPUTE_MODE_OVERLAP]),
        'i' => (float) ce_compute_ce($controls, 'impact', ['mode' => CE_COMPUTE_MODE_OVERLAP]),
        'count' => count($controls),
    ];
}

/**
 * Build current + target legs from inherent L₀/I₀ and Phase 4 pipeline union.
 *
 * @deprecated Prefer compute_ce_pipeline_stages() + ce_build_target_leg_independent() directly.
 * @return array{current: array<string, mixed>, target: array<string, mixed>, ce_current: array{l: float, i: float}, ce_target: array{l: float, i: float}}
 */
function ce_risk_compute_current_and_target(
    int $l0,
    int $i0,
    array $current_controls,
    array $planned_controls
): array {
    if (!function_exists('ce_build_leg')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    if (!function_exists('ce_build_target_leg_independent')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    if (!function_exists('compute_ce_pipeline_stages')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }

    $stages = compute_ce_pipeline_stages($current_controls, $planned_controls);
    $ce_current = [
        'l' => (float) ($stages['CE_L_current'] ?? 0),
        'i' => (float) ($stages['CE_I_current'] ?? 0),
        'count' => count($current_controls),
    ];
    $has_planned = $planned_controls !== [];
    $ce_target = [
        'l' => $has_planned
            ? (float) ($stages['CE_L_target'] ?? $ce_current['l'])
            : (float) $ce_current['l'],
        'i' => $has_planned
            ? (float) ($stages['CE_I_target'] ?? $ce_current['i'])
            : (float) $ce_current['i'],
        'count' => count($planned_controls),
    ];

    if ($current_controls !== []) {
        $current = ce_build_leg($l0, $i0, $ce_current['l'], $ce_current['i'], true);
        $current['source'] = 'p65_independent_current';
    } else {
        $current = ce_build_leg($l0, $i0, 0.0, 0.0, false);
        $current['source'] = 'inherent_no_controls';
    }

    $target = ce_build_target_leg_independent(
        $l0,
        $i0,
        $ce_target['l'],
        $ce_target['i'],
        $has_planned,
        $current
    );

    return [
        'current' => $current,
        'target' => $target,
        'ce_current' => $ce_current,
        'ce_target' => $ce_target,
    ];
}

/**
 * Invalidate memoized CE/risk caches for a risk (post control mutation).
 */
function ce_risk_bust_score_caches(int $display_risk_id): void
{
    if ($display_risk_id <= 0) {
        return;
    }

    if (function_exists('ce_guard_reset')) {
        require_once __DIR__ . '/ce_guard.php';
        ce_guard_reset();
    }
    if (function_exists('ce_cache_mark_dirty')) {
        require_once __DIR__ . '/ce_event_state_cache.php';
        ce_cache_mark_dirty($display_risk_id);
    }
}

/**
 * Load control effectiveness rows for scoring (current / planned).
 *
 * @return array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>}
 */
function ce_risk_load_controls_for_scoring(int $internal_risk_id): array
{
    if ($internal_risk_id <= 0) {
        return ['current' => [], 'planned' => []];
    }

    if (!function_exists('ce_hybrid_resolve_controls_for_scoring')) {
        require_once __DIR__ . '/ce_hybrid_scoring.php';
    }
    $resolved = ce_hybrid_resolve_controls_for_scoring($internal_risk_id);
    if (!empty($resolved['current']) || !empty($resolved['planned'])) {
        return [
            'current' => (array) ($resolved['current'] ?? []),
            'planned' => (array) ($resolved['planned'] ?? []),
        ];
    }

    if (!function_exists('ce_load_control_effectiveness')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    return ce_load_control_effectiveness($internal_risk_id);
}

/**
 * P6.5b — controls → aggregate CE → compute risk → persist DB → return payload for UI.
 *
 * @return array<string, mixed>
 */
function ce_recalculate_risk_from_controls(int $internal_risk_id, bool $persist = true): array
{
    if ($internal_risk_id <= 0) {
        return ['ok' => false, 'error' => 'invalid_risk'];
    }

    if (!function_exists('get_display_risk_id')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    if (!function_exists('get_risk_scores_by_internal_id')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $display_id = get_display_risk_id($internal_risk_id);
    ce_risk_bust_score_caches($display_id);

    $controls = ce_risk_load_controls_for_scoring($internal_risk_id);
    $ce_current = ce_risk_aggregate_controls($controls['current']);
    $ce_planned = ce_risk_aggregate_controls($controls['planned']);

    if ($persist && function_exists('persist_risk_scores_from_ce')) {
        persist_risk_scores_from_ce($display_id);
        ce_risk_bust_score_caches($display_id);
    }

    $scores = get_risk_scores_by_internal_id($internal_risk_id);
    if ($scores === false) {
        // Compatibility path: for fresh project-created risks whose CI/LI
        // CE-pipeline context is not approved yet, get_risk_scores() declines.
        // If the risk HAS controls, still recompute current/target risk from the
        // canonical leg builders so controls are reflected (no invented formula).
        if (((int) $ce_current['count'] > 0 || (int) $ce_planned['count'] > 0)
            && function_exists('ce_risk_compute_current_and_target')) {
            return ce_risk_from_controls_compat($internal_risk_id, $display_id, $controls, $ce_current, $ce_planned);
        }

        return [
            'ok' => false,
            'error' => 'scores_unavailable',
            'ce_current_l' => $ce_current['l'],
            'ce_current_i' => $ce_current['i'],
            'ce_target_l' => $ce_planned['l'],
            'ce_target_i' => $ce_planned['i'],
        ];
    }

    // Compatibility path #2: scores returned from the stored-LI path but without
    // applying the control CE (CE_L/CE_I == 0) while controls exist. Recompute the
    // current/target legs canonically so the controls change the risk.
    $scoresCurrentCeZero = (float) ($scores['current']['CE_L'] ?? 0) === 0.0
        && (float) ($scores['current']['CE_I'] ?? 0) === 0.0;
    if ($scoresCurrentCeZero
        && ((int) $ce_current['count'] > 0 || (int) $ce_planned['count'] > 0)
        && function_exists('ce_risk_compute_current_and_target')) {
        return ce_risk_from_controls_compat($internal_risk_id, $display_id, $controls, $ce_current, $ce_planned);
    }

    if (function_exists('ce_cache_sync_from_full_scores')) {
        require_once __DIR__ . '/ce_event_state_cache.php';
        ce_cache_sync_from_full_scores($display_id, $scores);
    }

    $current_leg = (array) ($scores['current'] ?? []);
    $target_leg = (array) ($scores['target'] ?? []);
    $inherent_leg = (array) ($scores['inherent'] ?? []);

    $result = [
        'ok' => true,
        'ce_current_l' => (float) ($scores['audit']['CE_current_L'] ?? $ce_current['l']),
        'ce_current_i' => (float) ($scores['audit']['CE_current_I'] ?? $ce_current['i']),
        'ce_target_l' => (float) ($scores['audit']['CE_target_L'] ?? $scores['audit']['CE_planned_operating_L'] ?? $ce_planned['l']),
        'ce_target_i' => (float) ($scores['audit']['CE_target_I'] ?? $scores['audit']['CE_planned_operating_I'] ?? $ce_planned['i']),
        'current_risk' => (float) ($current_leg['score_display'] ?? $current_leg['score'] ?? 0),
        'target_risk' => (float) ($target_leg['score_display'] ?? $target_leg['score'] ?? 0),
        'inherent_risk' => (float) ($inherent_leg['score_display'] ?? $inherent_leg['score'] ?? 0),
        'current_likelihood' => (int) ($current_leg['L'] ?? 0),
        'current_impact' => (int) ($current_leg['I'] ?? 0),
        'target_likelihood' => (int) ($target_leg['L'] ?? 0),
        'target_impact' => (int) ($target_leg['I'] ?? 0),
        'control_count_current' => (int) $ce_current['count'],
        'control_count_planned' => (int) $ce_planned['count'],
    ];

    if (function_exists('ce_debug_save_enabled') && ce_debug_save_enabled()) {
        error_log('[CE recalc] internal=' . $internal_risk_id . ' payload=' . json_encode($result));
        error_log('[CE recalc] controls current=' . count($controls['current']) . ' planned=' . count($controls['planned']));
    }

    return $result;
}
