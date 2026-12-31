<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/risk_id_helper.php';
require_once __DIR__ . '/risk_calculation.php';
require_once __DIR__ . '/ce_likelihood_impact.php';
require_once __DIR__ . '/ce_risk_calculation_flow.php';
require_once __DIR__ . '/ce_normalized_linear.php';
require_once __DIR__ . '/ce_layered_3d_matrix.php';
require_once __DIR__ . '/ce_target_policy.php';
require_once __DIR__ . '/ce_risk_intelligence.php';
require_once __DIR__ . '/ce_control_library_db.php';
require_once __DIR__ . '/ce_risk_controls_engine.php';
require_once __DIR__ . '/ce_p5_learning.php';
require_once __DIR__ . '/ce_control_normalization.php';
require_once __DIR__ . '/ce_risk_trace.php';
require_once __DIR__ . '/ce_compute_ce.php';
require_once __DIR__ . '/event_log.php';

/**
 * V1 DE guard: logs when Direct Exposure is set but ignored by V1 scoring.
 *
 * @param array<string, mixed> $scoring_row
 * @return string|null Warning message for explain panels (optional)
 */
function risk_scoring_v1_de_guard(int $display_risk_id, array $scoring_row): ?string
{
    $display = risk_normalize_to_display_id($display_risk_id);

    if (!isset($scoring_row['de_current']) && !isset($scoring_row['de_target'])) {
        return null;
    }

    $de_current = isset($scoring_row['de_current']) ? (float) $scoring_row['de_current'] : 0.0;
    $de_target = isset($scoring_row['de_target']) ? (float) $scoring_row['de_target'] : 0.0;

    if ($de_current <= 0.0 && $de_target <= 0.0) {
        return null;
    }

    if (!isset($GLOBALS['de_ignored_v1_logged']) || !is_array($GLOBALS['de_ignored_v1_logged'])) {
        $GLOBALS['de_ignored_v1_logged'] = [];
    }
    if (!empty($GLOBALS['de_ignored_v1_logged'][$display])) {
        return 'Direct Exposure (DE) only applies to V2 scoring.';
    }
    $GLOBALS['de_ignored_v1_logged'][$display] = true;

    if (function_exists('log_event')) {
        log_event('DE_IGNORED_IN_V1', [
            'risk_id' => $display,
            'de_current' => $de_current,
            'de_target' => $de_target,
        ]);
    }

    return 'Direct Exposure (DE) only applies to V2 scoring.';
}

/**
 * Map UI/display risk id to internal risk_scoring.id (delegates to risk_parse_input_id).
 */
function get_internal_risk_id($display_id): int
{
    return risk_parse_input_id($display_id);
}

/**
 * Map internal risk_scoring.id to display risk id (delegates to risk_get_display_id).
 */
function get_display_risk_id(int $internal_id): int
{
    return risk_get_display_id($internal_id);
}

/**
 * Control Effectiveness (CE) risk scoring — single source of truth (Phase 3).
 *
 * Layered 3D pipeline (no intermediate rounding on continuous legs):
 *   inherent: L₀/I₀ from assessment
 *   current:  L = L₀×(1−CE_L_current), I = I₀×(1−CE_I_current); discrete snap once
 *   target:   L = L₀×(1−CE_L_target), I = I₀×(1−CE_I_target); CE from future-state union (current∪planned)
 *
 * DE is design metadata — not used in Current/Target residual math.
 * Current and planned CE rows are stored separately (status current|planned).
 * Stored risk scores = discrete L × I (1–25). score_display equals raw score.
 */

/**
 * @return string Column name for target score (target_risk required).
 *
 * @throws RuntimeException when migration has not created target_risk.
 */
function ce_target_risk_column(): string
{
    if (!function_exists('field_exists_in_table') || !field_exists_in_table('target_risk', 'risk_scoring')) {
        throw new RuntimeException(
            'CE scoring requires risk_scoring.target_risk. Run CE migration (residual_risk_new → target_risk).'
        );
    }

    return 'target_risk';
}

/**
 * When manual_override_target is set, use stored target L/I instead of CE-derived target leg.
 *
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function ce_scores_apply_manual_current_override(array $scores, array $row): array
{
    if (empty($row['manual_override_current'])
        || ($row['current_likelihood'] ?? '') === ''
        || ($row['current_impact'] ?? '') === ''
        || !isset($scores['current']) || !is_array($scores['current'])) {
        return $scores;
    }

    $manual_l = max(1, min(5, (int) $row['current_likelihood']));
    $manual_i = max(1, min(5, (int) $row['current_impact']));
    $use_norm = function_exists('ce_normalized_linear_enabled') && ce_normalized_linear_enabled();

    if ($use_norm && function_exists('ce_norm_build_leg')) {
        $current = ce_norm_build_leg($manual_l, $manual_i, 0.0, 0.0, false);
    } else {
        if (!function_exists('ce_build_leg')) {
            require_once __DIR__ . '/ce_layered_3d_matrix.php';
        }
        $current = ce_build_leg($manual_l, $manual_i, 0.0, 0.0, false);
    }

    $current['source'] = 'manual_override_current';
    $current['score_display'] = (float) ($current['score'] ?? ($manual_l * $manual_i));
    $scores['current'] = $current;

    return $scores;
}

/**
 * Apply stored manual current/target L/I overrides onto a scores payload.
 *
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function ce_scores_apply_manual_overrides(array $scores, array $row): array
{
    $scores = ce_scores_apply_manual_current_override($scores, $row);

    return ce_scores_apply_manual_target_override($scores, $row);
}

/**
 * Phase 3 SSOT: when no planned RCE rows exist (and no manual target override),
 * Target Risk must equal Current Risk (same CE / L×I), not inherent.
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function ce_scores_mirror_target_when_planned_empty(array $scores): array
{
    $internal = (int) ($scores['internal_id'] ?? 0);
    if ($internal <= 0) {
        return $scores;
    }
    if (!empty($scores['policy']['manual_override_target'])) {
        return $scores;
    }
    $tgt = (array) ($scores['target'] ?? []);
    if ((string) ($tgt['source'] ?? '') === 'manual_override_target') {
        return $scores;
    }

    // Preserve stored migrated Target L/I → CE (do not mirror over manual targets).
    $migrated_target_sources = [
        'v2_target_migrated_manual_ce',
        'migrated_manual_ce',
    ];
    if (in_array((string) ($tgt['source'] ?? ''), $migrated_target_sources, true)) {
        return $scores;
    }
    if (!function_exists('CE_MANUAL_TARGET_SOURCE_MIGRATED')) {
        require_once realpath(__DIR__ . '/ce_manual_target_to_ce.php');
    }
    if ((string) ($scores['policy']['target_ce_source'] ?? '') === CE_MANUAL_TARGET_SOURCE_MIGRATED
        || (string) (($scores['ce']['target']['source'] ?? '')) === CE_MANUAL_TARGET_SOURCE_MIGRATED
        || (string) (($scores['audit']['target_ce_source'] ?? '')) === CE_MANUAL_TARGET_SOURCE_MIGRATED) {
        return $scores;
    }

    if (!function_exists('ce_target_baseline_from_row')) {
        require_once realpath(__DIR__ . '/ce_target_baseline.php');
    }
    $baseline_sources = [
        CE_TARGET_BASELINE_SOURCE,
        'target_baseline_ce',
        'v2_target_baseline_ce',
    ];
    if (!empty($scores['target_baseline'])
        || in_array((string) ($tgt['source'] ?? ''), $baseline_sources, true)
        || in_array((string) ($scores['policy']['target_ce_source'] ?? ''), $baseline_sources, true)
        || in_array((string) ($scores['audit']['target_ce_source'] ?? ''), $baseline_sources, true)) {
        return $scores;
    }
    if ($internal > 0 && function_exists('ce_target_baseline_ensure_schema')) {
        ce_target_baseline_ensure_schema();
        $db = db_open();
        $bstmt = $db->prepare(
            'SELECT target_ce_baseline_l, target_ce_baseline_i FROM risk_scoring WHERE id = :id LIMIT 1'
        );
        $bstmt->bindValue(':id', $internal, PDO::PARAM_INT);
        $bstmt->execute();
        $brow = $bstmt->fetch(PDO::FETCH_ASSOC) ?: [];
        db_close($db);
        if (ce_target_baseline_from_row($brow) !== null) {
            return $scores;
        }
    }

    if (!function_exists('ce_load_control_effectiveness')) {
        return $scores;
    }
    $loaded = ce_load_control_effectiveness($internal);
    $real_planned = function_exists('ce_target_baseline_filter_controls')
        ? ce_target_baseline_filter_controls($loaded['planned'] ?? [])
        : ($loaded['planned'] ?? []);
    if (!empty($real_planned)) {
        return $scores;
    }

    $current = (array) ($scores['current'] ?? []);
    if ($current === []) {
        return $scores;
    }

    $target = $current;
    $target['source'] = 'mirrors_current_no_planned';
    $ce_l = max(0.0, min(1.0, (float) ($current['CE_L'] ?? $current['ce_likelihood'] ?? ($scores['audit']['CE_current_L'] ?? 0))));
    $ce_i = max(0.0, min(1.0, (float) ($current['CE_I'] ?? $current['ce_impact'] ?? ($scores['audit']['CE_current_I'] ?? 0))));
    $target['CE_L'] = $ce_l;
    $target['CE_I'] = $ce_i;
    $target['CE_L_target'] = $ce_l;
    $target['CE_I_target'] = $ce_i;
    $target['ce_likelihood'] = $ce_l;
    $target['ce_impact'] = $ce_i;
    $scores['target'] = $target;

    if (!isset($scores['audit']) || !is_array($scores['audit'])) {
        $scores['audit'] = [];
    }
    $scores['audit']['CE_target_L'] = $ce_l;
    $scores['audit']['CE_target_I'] = $ce_i;
    $scores['policy'] = array_merge((array) ($scores['policy'] ?? []), [
        'planned_empty_mirrors_current' => true,
    ]);

    if (function_exists('error_log')) {
        error_log(sprintf(
            '[CE_SCORE] risk_id=%d planned_empty → target mirrors current score=%s CE_L=%s CE_I=%s',
            $internal,
            (string) ($target['score_display'] ?? $target['score'] ?? ''),
            (string) $ce_l,
            (string) $ce_i
        ));
    }

    return $scores;
}

/**
 * Route target leg through treatment strategy scoring_mode (inherit | forced_min | frozen).
 *
 * @param array<string, mixed> $scores
 * @param array<string, mixed>|false|null $scoring_row
 * @return array<string, mixed>
 */
function ce_scores_apply_strategy_target_routing(array $scores, $scoring_row = null): array
{
    $internal = (int) ($scores['internal_id'] ?? 0);
    if ($internal <= 0) {
        return $scores;
    }

    if (!function_exists('risk_treatment_get_behavior')) {
        require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
    }

    $behavior = risk_treatment_get_behavior(risk_treatment_get_strategy($internal));
    $mode = $behavior['scoring_mode'] ?? RISK_TREATMENT_SCORING_INHERIT;

    if ($scoring_row === null || $scoring_row === false) {
        $scoring_row = ce_fetch_manual_target_override_row($internal);
        if ($scoring_row === false) {
            $scoring_row = [];
        }
    }

    switch ($mode) {
        case RISK_TREATMENT_SCORING_FORCED_MIN:
            $forced = risk_treatment_build_forced_min_target_leg($internal);
            if ($forced !== false) {
                $scores['target'] = $forced;
            }
            break;

        case RISK_TREATMENT_SCORING_FROZEN:
            $current = isset($scores['current']) && is_array($scores['current']) ? $scores['current'] : null;
            $scores['target'] = risk_treatment_build_frozen_target_leg($internal, $scoring_row, $current);
            break;

        case RISK_TREATMENT_SCORING_INHERIT:
        default:
            break;
    }

    $scores['treatment'] = [
        'strategy' => $behavior['strategy'],
        'scoring_mode' => $mode,
    ];

    return $scores;
}

function ce_scores_apply_manual_target_override(array $scores, array $row): array
{
    // Phase 4: manual Target L/I overrides are deprecated — use stored Target CE instead.
    if (!function_exists('ce_manual_target_li_writes_disabled')) {
        require_once __DIR__ . '/ce_manual_target_to_ce.php';
    }
    if (ce_manual_target_li_writes_disabled()) {
        if (!empty($row['manual_override_target']) && function_exists('log_event')) {
            log_event('DEPRECATED_MANUAL_TARGET_LI', [
                'risk_id' => (int) ($scores['risk_id'] ?? $scores['display_id'] ?? 0),
                'message' => 'manual_override_target ignored — use ce_l_target/ce_i_target',
            ]);
        }

        return $scores;
    }

    if (function_exists('ce_target_li_scoring_guard_enabled') && ce_target_li_scoring_guard_enabled()) {
        ce_target_li_assert_scoring_not_li_direct('ce_scores_apply_manual_target_override');
    }
    if (($row['target_likelihood'] ?? '') !== '' || ($row['target_impact'] ?? '') !== '') {
        if (function_exists('ce_target_phase5_guard_enabled')) {
            require_once __DIR__ . '/ce_target_baseline.php';
            if (ce_target_phase5_guard_enabled()) {
                ce_target_li_assert_read_target_li_deprecated('ce_scores_apply_manual_target_override');
            }
        }
    }

    if (empty($row['manual_override_target'])
        || ($row['target_likelihood'] ?? '') === ''
        || ($row['target_impact'] ?? '') === ''
        || !isset($scores['target']) || !is_array($scores['target'])) {
        return $scores;
    }

    $manual_l = max(1, min(5, (int) $row['target_likelihood']));
    $manual_i = max(1, min(5, (int) $row['target_impact']));
    $use_norm = function_exists('ce_normalized_linear_enabled') && ce_normalized_linear_enabled();

    if ($use_norm && function_exists('ce_norm_build_leg')) {
        $target = ce_norm_build_leg($manual_l, $manual_i, 0.0, 0.0, false);
    } else {
        if (!function_exists('ce_build_leg')) {
            require_once __DIR__ . '/ce_layered_3d_matrix.php';
        }
        $target = ce_build_leg($manual_l, $manual_i, 0.0, 0.0, false);
    }

    $target['source'] = 'manual_override_target';
    $target['score_display'] = (float) ($target['score'] ?? ($manual_l * $manual_i));
    $scores['target'] = $target;

    return $scores;
}

/**
 * Load risk_scoring row fields needed for manual target override checks.
 *
 * @return array<string, mixed>|false
 */
function ce_fetch_manual_target_override_row(int $internal_risk_id)
{
    if ($internal_risk_id <= 0) {
        return false;
    }

    if (function_exists('risk_fetch_scoring_row_for_li')) {
        if (!function_exists('risk_fetch_scoring_row_for_li')) {
            require_once realpath(__DIR__ . '/risk_import_mode.php');
        }
        return risk_fetch_scoring_row_for_li($internal_risk_id);
    }

    return false;
}

/**
 * Map continuous level (after CE) to discrete ordinal 1–5 (snap before matrix).
 */
function ce_map_continuous_to_discrete(float $continuous): int
{
    return ce_snap_to_level($continuous);
}

/**
 * Apply ce_confidence at aggregation time: CE_i = stored_fraction × confidence.
 * Stored EL/EI in DB are unchanged (backward compatible).
 */
function ce_row_effective_fraction(float $fraction, array $control): float
{
    $confidence = 1.0;
    if (isset($control['ce_confidence']) && $control['ce_confidence'] !== null && $control['ce_confidence'] !== '') {
        $confidence = max(0.0, min(1.0, (float) $control['ce_confidence']));
    }

    return max(0.0, min(1.0, $fraction * $confidence));
}

/**
 * Aggregate control effectiveness from raw DB rows: CE_total = 1 - Π(1 - CE_i).
 * Only rows with control_id > 0 participate. Values are clamped to [0, 1].
 * CE_i = f(DE, OCE) via Option 2, then × ce_confidence when column present.
 *
 * @param array<int, array<string, mixed>> $controls
 * @deprecated Application code should use ce_compute_ce($controls, $dimension, ['mode' => 'product']).
 */
function ce_compute_aggregate_from_controls(array $controls, string $dimension): float
{
    if (!function_exists('ce_aggregation_product_combine')) {
        require_once __DIR__ . '/ce_aggregation.php';
    }

    // Deprecated path: delegate to safeguarded product combine.
    return ce_aggregation_product_combine($controls, $dimension);
}

/**
 * @deprecated Use ce_compute_ce($controls, $dimension, ['mode' => 'product']).
 */
function ce_aggregate_effectiveness(array $controls, string $dimension): float
{
    return (float) ce_compute_ce($controls, $dimension, ['mode' => CE_COMPUTE_MODE_PRODUCT]);
}

/**
 * Per-control axis fraction used in complementary aggregation (matches ce_compute_aggregate_from_controls).
 *
 * Option 2 input layer: stored effectiveness_* = OCE; CE = f(DE, OCE) when DE present.
 * Missing DE → CE ≈ OCE (backward compatible).
 *
 * @param array<string, mixed> $row
 */
function ce_row_axis_aggregate_fraction(array $row, string $dimension): float
{
    // ── Phase 2C SEMANTIC LOCK ──────────────────────────────────────────────
    // Control Effectiveness (CE) IS the stored effectiveness value. There is
    // exactly one CE definition and one scoring path. Design Effectiveness (DE)
    // is informational metadata and NEVER modifies the score. No legacy
    // axis-spread normalization, no DE combination, no mode/lifecycle branches.
    $ce = ($dimension === 'impact')
        ? ce_row_control_effectiveness_impact($row)
        : ce_row_control_effectiveness_likelihood($row);

    return ce_row_effective_fraction($ce, $row);
}

/**
 * Per-axis incremental planned CE detail — delegates to P-Core product decomposition.
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array{incremental: float, ignored_weaker: bool, raw_signed_sum: float, positive_complementary: float, ce_total?: float, details?: array}
 */
function ce_compute_incremental_axis_detail(
    array $current_controls,
    array $planned_controls,
    string $dimension,
    ?bool $allow_degradation = null
): array {
    if (!function_exists('ce_compute_ce_incremental_detail')) {
        require_once __DIR__ . '/ce_compute_ce.php';
    }

    return ce_compute_ce_incremental_detail(
        $current_controls,
        $planned_controls,
        $dimension,
        $allow_degradation
    );
}

/**
 * @deprecated Phase 4 — returns planned OCE aggregate (pipeline), not Current+Δ stacking.
 */
function ce_compute_incremental_planned_aggregate(
    array $current_controls,
    array $planned_controls,
    string $dimension,
    ?bool $allow_degradation = null
): float {
    unset($current_controls, $allow_degradation);
    if (!function_exists('compute_ce_pipeline_axis')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }

    return compute_ce_pipeline_axis($planned_controls, $dimension, false);
}

/**
 * Attach target CE metadata (incremental + total) to a scoring leg.
 *
 * @param array<string, mixed> $leg
 * @return array<string, mixed>
 */
function ce_attach_target_ce_metadata(
    array $leg,
    float $ce_current_L,
    float $ce_current_I,
    float $ce_incremental_L,
    float $ce_incremental_I,
    bool $has_planned,
    bool $ignored_weaker_L = false,
    bool $ignored_weaker_I = false
): array {
    $ce_total_L = max(0.0, min(1.0, (float) ($leg['CE_L'] ?? 0)));
    $ce_total_I = max(0.0, min(1.0, (float) ($leg['CE_I'] ?? 0)));

    $leg['CE_current_L'] = max(0.0, min(1.0, $ce_current_L));
    $leg['CE_current_I'] = max(0.0, min(1.0, $ce_current_I));
    $leg['CE_incremental_L'] = $has_planned ? max(-1.0, min(1.0, $ce_incremental_L)) : 0.0;
    $leg['CE_incremental_I'] = $has_planned ? max(-1.0, min(1.0, $ce_incremental_I)) : 0.0;
    $leg['CE_total_L'] = $ce_total_L;
    $leg['CE_total_I'] = $ce_total_I;
    $leg['CE_incremental_ignored_weaker_L'] = $has_planned && $ignored_weaker_L;
    $leg['CE_incremental_ignored_weaker_I'] = $has_planned && $ignored_weaker_I;

    return $leg;
}

/**
 * @deprecated Phase 3 — do not use for scoring. Prefer ce_build_target_leg_independent().
 * Legacy: Target from accumulated current + incremental planned CE.
 *
 * @return array<string, mixed>
 */
function ce_build_target_leg_accumulated(
    int $classicL,
    int $classicI,
    float $ce_current_L,
    float $ce_current_I,
    float $ce_incremental_L,
    float $ce_incremental_I,
    bool $has_planned,
    bool $ignored_weaker_L = false,
    bool $ignored_weaker_I = false,
    ?bool $allow_degradation = null
): array {
    $ce_target_L = ce_resolve_target_axis_effectiveness($ce_current_L, $ce_incremental_L, $has_planned, $allow_degradation);
    $ce_target_I = ce_resolve_target_axis_effectiveness($ce_current_I, $ce_incremental_I, $has_planned, $allow_degradation);

    $target = ce_build_leg($classicL, $classicI, $ce_target_L, $ce_target_I, true);
    $target = ce_attach_target_ce_metadata(
        $target,
        $ce_current_L,
        $ce_current_I,
        $ce_incremental_L,
        $ce_incremental_I,
        $has_planned,
        $ignored_weaker_L,
        $ignored_weaker_I
    );

    if ($has_planned && ($ce_incremental_L < -1e-9 || $ce_incremental_I < -1e-9)) {
        $target['source'] = 'degraded_planned_control_effectiveness';
    } elseif ($has_planned && ($ce_incremental_L > 1e-9 || $ce_incremental_I > 1e-9)) {
        $target['source'] = 'accumulated_planned_control_effectiveness';
    } elseif ($ce_current_L > 1e-9 || $ce_current_I > 1e-9) {
        $target['source'] = 'no_planned_increment_matches_current';
    } else {
        $target['source'] = 'inherent_no_controls';
    }

    return $target;
}

/**
 * Phase 3 — Target leg from inherent L₀/I₀ and planned CE aggregate only.
 *
 * When no planned controls exist, Target mirrors the Current leg (Phase 3 contract).
 * Optional $current_leg supplies that mirror; without it, falls back to inherent (legacy).
 *
 * @param array<string, mixed>|null $current_leg
 * @return array<string, mixed>
 */
function ce_build_target_leg_independent(
    int $classicL,
    int $classicI,
    float $ce_target_L,
    float $ce_target_I,
    bool $has_planned,
    ?array $current_leg = null
): array {
    if (!$has_planned) {
        if (is_array($current_leg) && $current_leg !== []) {
            $target = $current_leg;
            $target['source'] = 'mirrors_current_no_planned';
            $target['layered_model'] = 'phase3_independent';
            $ce_l = max(0.0, min(1.0, (float) ($current_leg['CE_L'] ?? $current_leg['ce_likelihood'] ?? 0)));
            $ce_i = max(0.0, min(1.0, (float) ($current_leg['CE_I'] ?? $current_leg['ce_impact'] ?? 0)));
            $target['CE_L'] = $ce_l;
            $target['CE_I'] = $ce_i;
            $target['CE_L_target'] = $ce_l;
            $target['CE_I_target'] = $ce_i;
            $target['ce_likelihood'] = $ce_l;
            $target['ce_impact'] = $ce_i;

            return ce_attach_target_ce_metadata($target, $ce_l, $ce_i, 0.0, 0.0, false);
        }

        $target = ce_build_leg($classicL, $classicI, 0.0, 0.0, false);
        $target['source'] = 'inherent_no_planned_controls';
        $target['CE_L'] = 0.0;
        $target['CE_I'] = 0.0;
        $target['ce_likelihood'] = 0.0;
        $target['ce_impact'] = 0.0;

        return $target;
    }

    $target = ce_build_leg($classicL, $classicI, $ce_target_L, $ce_target_I, true);
    $target = ce_attach_target_ce_metadata(
        $target,
        0.0,
        0.0,
        $ce_target_L,
        $ce_target_I,
        true,
        false,
        false
    );
    $target['source'] = 'independent_planned_ce';
    $target['ce_likelihood'] = $ce_target_L;
    $target['ce_impact'] = $ce_target_I;
    $target['CE_L_target'] = $ce_target_L;
    $target['CE_I_target'] = $ce_target_I;
    $target['CE_planned_operating_L'] = $ce_target_L;
    $target['CE_planned_operating_I'] = $ce_target_I;
    $target['layered_model'] = 'phase3_independent';

    return $target;
}

/**
 * @deprecated Phase 3 — Target incremental/union modes removed. Prefer ce_build_target_leg_independent().
 * Legacy: Target stacked on continuous Current (Current + incremental planned).
 *
 * @param array<string, mixed> $current_leg Current leg from ce_build_leg()
 * @return array<string, mixed>
 */
function ce_build_target_leg_layered_on_current(
    int $classicL,
    int $classicI,
    array $current_leg,
    float $ce_current_L,
    float $ce_current_I,
    float $ce_incremental_L,
    float $ce_incremental_I,
    bool $has_planned,
    bool $ignored_weaker_L = false,
    bool $ignored_weaker_I = false,
    ?bool $allow_degradation = null
): array {
    $l0 = (float) max(1, min(5, $classicL));
    $i0 = (float) max(1, min(5, $classicI));
    $cur_l = (float) ($current_leg['continuous_L'] ?? $l0);
    $cur_i = (float) ($current_leg['continuous_I'] ?? $i0);

    $tgt_l = ce_risk_calc_target_continuous_from_current($l0, $cur_l, $ce_current_L, $ce_incremental_L, $has_planned, $allow_degradation);
    $tgt_i = ce_risk_calc_target_continuous_from_current($i0, $cur_i, $ce_current_I, $ce_incremental_I, $has_planned, $allow_degradation);

    $ce_target_L = ce_resolve_target_axis_effectiveness($ce_current_L, $ce_incremental_L, $has_planned, $allow_degradation);
    $ce_target_I = ce_resolve_target_axis_effectiveness($ce_current_I, $ce_incremental_I, $has_planned, $allow_degradation);

    $discL = ce_snap_to_level((float) $tgt_l['continuous']);
    $discI = ce_snap_to_level((float) $tgt_i['continuous']);
    $raw = ce_score_from_discrete($discL, $discI);

    $target = [
        'L' => $discL,
        'I' => $discI,
        'score' => $raw,
        'score_display' => (float) (int) $raw,
        'continuous_L' => (float) $tgt_l['continuous'],
        'continuous_I' => (float) $tgt_i['continuous'],
        'CE_L' => $ce_target_L,
        'CE_I' => $ce_target_I,
        'layered_model' => '3d_matrix_lifecycle',
        'L0' => $l0,
        'I0' => $i0,
        'L_current_continuous' => $cur_l,
        'I_current_continuous' => $cur_i,
        'risk_level_label' => ce_layered_risk_level($raw, $discL, $discI),
    ];

    $target = ce_attach_target_ce_metadata(
        $target,
        $ce_current_L,
        $ce_current_I,
        $ce_incremental_L,
        $ce_incremental_I,
        $has_planned,
        $ignored_weaker_L,
        $ignored_weaker_I
    );

    if (!$has_planned) {
        $target['source'] = 'no_planned_matches_current';
    } elseif ($ce_incremental_L < -1e-9 || $ce_incremental_I < -1e-9) {
        $target['source'] = 'degraded_planned_control_effectiveness';
    } elseif ($ce_incremental_L > 1e-9 || $ce_incremental_I > 1e-9) {
        $target['source'] = 'layered_lifecycle_on_current';
    } else {
        $target['source'] = 'no_planned_increment_matches_current';
    }

    return $target;
}

/**
 * @deprecated Phase 3 — prefer ce_build_target_leg_independent() / norm leg from planned OCE only.
 * Normalized linear target leg (legacy accumulated Current + incremental).
 *
 * @return array<string, mixed>
 */
function ce_norm_build_target_leg_accumulated(
    int $classicL,
    int $classicI,
    float $ce_current_L,
    float $ce_current_I,
    float $ce_incremental_L,
    float $ce_incremental_I,
    bool $has_planned,
    bool $ignored_weaker_L = false,
    bool $ignored_weaker_I = false,
    ?bool $allow_degradation = null
): array {
    $ce_target_L = ce_resolve_target_axis_effectiveness($ce_current_L, $ce_incremental_L, $has_planned, $allow_degradation);
    $ce_target_I = ce_resolve_target_axis_effectiveness($ce_current_I, $ce_incremental_I, $has_planned, $allow_degradation);

    $target = ce_norm_build_leg($classicL, $classicI, $ce_target_L, $ce_target_I, true);
    $target = ce_attach_target_ce_metadata(
        $target,
        $ce_current_L,
        $ce_current_I,
        $ce_incremental_L,
        $ce_incremental_I,
        $has_planned,
        $ignored_weaker_L,
        $ignored_weaker_I
    );

    if ($has_planned && ($ce_incremental_L < -1e-9 || $ce_incremental_I < -1e-9)) {
        $target['source'] = 'degraded_planned_control_effectiveness';
    } elseif ($has_planned && ($ce_incremental_L > 1e-9 || $ce_incremental_I > 1e-9)) {
        $target['source'] = 'accumulated_planned_control_effectiveness';
    } elseif ($ce_current_L > 1e-9 || $ce_current_I > 1e-9) {
        $target['source'] = 'no_planned_increment_matches_current';
    } else {
        $target['source'] = 'inherent_no_controls';
    }

    return $target;
}

/**
 * Clamp effectiveness fractions to [0, 1].
 *
 * @return array{el: float, ei: float}
 */
function ce_clamp_effectiveness_values(float $effectiveness_likelihood, float $effectiveness_impact): array
{
    return [
        'el' => max(0.0, min(1.0, $effectiveness_likelihood)),
        'ei' => max(0.0, min(1.0, $effectiveness_impact)),
    ];
}

/**
 * Verify control_id references a live framework control.
 */
function ce_validate_control_id(int $control_id): bool
{
    if ($control_id <= 0 || !function_exists('table_exists') || !table_exists('framework_controls')) {
        return false;
    }

    if (!function_exists('ce_control_graph_control_exists')) {
        require_once __DIR__ . '/ce_control_graph_cache.php';
    }
    if (ce_control_graph_enabled()) {
        return ce_control_graph_control_exists($control_id);
    }

    return ce_control_graph_control_exists_compute($control_id);
}

/**
 * Validate a single CE save (audit: reject invalid/duplicate before write).
 *
 * @param array<int, true> $seen_control_ids
 * @return array{ok: bool, error?: string, el?: float, ei?: float}
 */
function ce_validate_control_effectiveness_save(
    int $control_id,
    float $effectiveness_likelihood,
    float $effectiveness_impact,
    array &$seen_control_ids
): array {
    if ($control_id <= 0) {
        return ['ok' => false, 'error' => 'invalid_control_id'];
    }

    if (isset($seen_control_ids[$control_id])) {
        return ['ok' => false, 'error' => 'duplicate_control_id'];
    }

    if (!ce_validate_control_id($control_id)) {
        return ['ok' => false, 'error' => 'control_not_found'];
    }

    $seen_control_ids[$control_id] = true;
    $clamped = ce_clamp_effectiveness_values($effectiveness_likelihood, $effectiveness_impact);

    return [
        'ok' => true,
        'el' => $clamped['el'],
        'ei' => $clamped['ei'],
    ];
}

/**
 * CE engine is active and scores must come only from per-control effectiveness.
 */
function ce_uses_control_level_scoring(): bool
{
    if (!function_exists('get_setting')) {
        return true;
    }

    $engine = get_setting('risk_scoring_engine');

    return $engine === '' || $engine === 'control_effectiveness';
}

/**
 * Raw score from discrete L and I (audit formula: L × I).
 */
function ce_score_from_discrete(int $likelihood, int $impact): float
{
    $l = max(1, min(5, $likelihood));
    $i = max(1, min(5, $impact));

    return calculateRisk($l, $i);
}

/**
 * Apply CE on continuous levels, then map to discrete once (final step).
 *
 * @return array{L:int,I:int,score:float,score_display:float,continuous_L:float,continuous_I:float,CE_L:float,CE_I:float}
 */
function ce_finalize_leg_from_continuous(
    float $continuous_L,
    float $continuous_I,
    float $ceL = 0.0,
    float $ceI = 0.0,
    bool $apply_ce = false
): array {
    $l0 = max(1.0, min(5.0, $continuous_L));
    $i0 = max(1.0, min(5.0, $continuous_I));
    $contL = $l0;
    $contI = $i0;
    $aggCeL = 0.0;
    $aggCeI = 0.0;

    if ($apply_ce) {
        $aggCeL = max(0.0, min(1.0, $ceL));
        $aggCeI = max(0.0, min(1.0, $ceI));
        $contL = $l0 * (1.0 - $aggCeL);
        $contI = $i0 * (1.0 - $aggCeI);
    }

    $discL = ce_snap_to_level($contL);
    $discI = ce_snap_to_level($contI);
    $raw = ce_score_from_discrete($discL, $discI);

    $leg = [
        'L' => $discL,
        'I' => $discI,
        'score' => $raw,
        'score_display' => (float) (int) $raw,
        'continuous_L' => $contL,
        'continuous_I' => $contI,
        'CE_L' => $aggCeL,
        'CE_I' => $aggCeI,
        'layered_model' => '3d_matrix',
        'L0' => $l0,
        'I0' => $i0,
        'L1_raw' => $contL,
        'I1_raw' => $contI,
        'L_final' => $discL,
        'I_final' => $discI,
        'risk_level_label' => ce_layered_risk_level($raw, $discL, $discI),
    ];

    ce_layered_debug_log([
        'L0' => $l0,
        'I0' => $i0,
        'CE_L' => $aggCeL,
        'CE_I' => $aggCeI,
        'L1_raw' => $contL,
        'I1_raw' => $contI,
        'L_final' => $discL,
        'I_final' => $discI,
        'Risk' => $raw,
        'apply_ce' => $apply_ce,
    ], (int) ($GLOBALS['ce_layered_debug_risk_display_id'] ?? 0));

    return $leg;
}

/**
 * Inherent discrete → continuous (same numeric value) → optional current CE → discrete.
 *
 * @return array{L:int,I:int,score:float,score_display:float,continuous_L:float,continuous_I:float,CE_L:float,CE_I:float}
 */
function ce_build_leg(int $L, int $I, float $ceL = 0.0, float $ceI = 0.0, bool $apply_ce = false): array
{
    $inherentL = (float) max(1, min(5, $L));
    $inherentI = (float) max(1, min(5, $I));

    return ce_finalize_leg_from_continuous($inherentL, $inherentI, $ceL, $ceI, $apply_ce);
}

/**
 * Load CE rows for a risk (internal id).
 *
 * @return array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>}
 */
function ce_load_control_effectiveness(int $internal_risk_id): array
{
    if (!empty($GLOBALS['ce_incremental_use_direct_ce_load'])) {
        return ce_load_control_effectiveness_compute($internal_risk_id);
    }

    if (!function_exists('ce_risk_batch_control_effectiveness')) {
        require_once __DIR__ . '/ce_risk_data_batch.php';
    }
    if (ce_risk_batch_enabled()) {
        return ce_risk_batch_control_effectiveness($internal_risk_id);
    }

    return ce_load_control_effectiveness_compute($internal_risk_id);
}

/**
 * @return array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>}
 */
function ce_load_control_effectiveness_compute(int $internal_risk_id): array
{
    $empty = ['current' => [], 'planned' => []];

    if ($internal_risk_id <= 0 || !function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
        return $empty;
    }

    $db = db_open();
    $select = 'id, risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status';
    $join = '';
    if (function_exists('table_exists')
        && table_exists('framework_controls')
        && function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls')
    ) {
        $select .= ', fc.ce_design_percent AS design_effectiveness';
        $join = 'LEFT JOIN framework_controls fc ON rce.control_id = fc.id AND (fc.deleted = 0 OR fc.deleted IS NULL)';
    }
    if (function_exists('ce_li_has_split_columns') && ce_li_has_split_columns()) {
        $select .= ', ce_likelihood, ce_impact';
    }
    if (function_exists('field_exists_in_table') && field_exists_in_table('ce_operating_percent', 'risk_control_effectiveness')) {
        $select .= ', ce_operating_percent, ce_target_percent';
    }
    if (function_exists('field_exists_in_table')
        && field_exists_in_table('ce_source', 'risk_control_effectiveness')
        && field_exists_in_table('inferred_from_maturity', 'risk_control_effectiveness')
    ) {
        $select .= ', ce_source, inferred_from_maturity';
    }
    if (function_exists('field_exists_in_table') && field_exists_in_table('ce_confidence', 'risk_control_effectiveness')) {
        $select .= ', ce_confidence';
    }
    $stmt = $db->prepare("
        SELECT {$select}
        FROM risk_control_effectiveness rce
        {$join}
        WHERE risk_id = :risk_id
          AND control_id IS NOT NULL
          AND control_id > 0
        ORDER BY id ASC
    ");
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as $row) {
        $row = ce_row_apply_legacy_operating_ce($row);
        $status = isset($row['status']) ? (string) $row['status'] : 'current';
        if ($status === 'planned') {
            $empty['planned'][] = $row;
        } else {
            $empty['current'][] = $row;
        }
    }

    if (function_exists('error_log')) {
        error_log(sprintf(
            '[CE_CONTROLS] risk_id=%d total=%d current=%d planned=%d',
            $internal_risk_id,
            count($rows),
            count($empty['current']),
            count($empty['planned'])
        ));
    }

    return $empty;
}

/**
 * @return array<string, mixed>|false
 */
function get_risk_scores_by_internal_id(int $internal_risk_id)
{
    if ($internal_risk_id <= 0) {
        return false;
    }

    return get_risk_scores($internal_risk_id, true);
}

/**
 * Single source of truth for inherent / current / target scores.
 *
 * @param int|string $risk_id Display risk ID or internal id when $internal_id=true (see risk_parse_input_id())
 * @return array<string, mixed>|false
 */
function get_risk_scores($risk_id, bool $internal_id = false)
{
    if (!function_exists('ce_should_defer_risk_scores')) {
        require_once realpath(__DIR__ . '/ce_compute_deferral.php');
    }
    if (ce_should_defer_risk_scores()) {
        ce_deferral_record_skip('risk_scores');

        return false;
    }

    if (!function_exists('ce_guard_wrap')) {
        require_once realpath(__DIR__ . '/ce_guard.php');
    }

    $result = ce_guard_wrap(
        'get_risk_scores',
        static function () use ($risk_id, $internal_id) {
            $internal = $internal_id ? (int) $risk_id : get_internal_risk_id($risk_id);
            if ($internal > 0) {
                if (!function_exists('risk_scoring_is_v2')) {
                    require_once __DIR__ . '/risk_scoring_router.php';
                }
                if (risk_scoring_is_v2($internal)) {
                    if (!function_exists('get_risk_scores_v2')) {
                        require_once __DIR__ . '/ce_risk_scoring_v2.php';
                    }
                    $v2 = get_risk_scores_v2($risk_id, $internal_id);
                    if ($v2 === false) {
                        return false;
                    }
                    $from_cache = !empty($v2['inputs']['from_cache']) || !empty($v2['policy']['from_cache']);
                    $override_row = ce_fetch_manual_target_override_row($internal);
                    if (is_array($override_row)) {
                        $v2 = ce_scores_apply_manual_overrides($v2, $override_row);
                    }
                    $scoring_row = is_array($override_row) ? $override_row : null;
                    $v2 = ce_scores_apply_strategy_target_routing($v2, $scoring_row);
                    if (!function_exists('strategy_guard_assert_scores_routed')) {
                        require_once __DIR__ . '/risk_strategy_guard.php';
                    }
                    if (function_exists('strategy_guard_assert_scores_routed')) {
                        $v2 = strategy_guard_assert_scores_routed($v2);
                    }

                    $v2 = ce_scores_apply_display_enrichment($v2);
                    if ($from_cache) {
                        $v2['inputs'] = array_merge((array) ($v2['inputs'] ?? []), ['from_cache' => true]);
                        $v2['policy'] = array_merge((array) ($v2['policy'] ?? []), ['from_cache' => true]);
                    }

                    return $v2;
                }
            }

            return ce_get_risk_scores_compute($risk_id, $internal_id);
        },
        [(int) $risk_id, (bool) $internal_id],
        CE_PROFILER_TAG_CE_CORE
    );

    if (!is_array($result)) {
        return $result;
    }

    if (!function_exists('risk_calculation_enrich_scores_payload')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }

    $display_id = $internal_id
        ? (function_exists('get_display_risk_id') ? get_display_risk_id((int) $risk_id) : risk_get_display_id((int) $risk_id))
        : (int) $risk_id;
    $display_id = risk_normalize_to_display_id($display_id);

    return risk_calculation_enrich_scores_payload($result, $display_id);
}

/**
 * Apply P3–P5 intelligence layers to a minimal scores payload (e.g. CE event cache hit).
 * Without this, mitigation intelligence panels render empty (SoA, evidence, AI, trend, etc.).
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function ce_scores_apply_display_enrichment(array $scores): array
{
    if (!empty($scores['policy']['import_locked'])) {
        return $scores;
    }

    $internal = (int) ($scores['internal_id'] ?? 0);
    if ($internal <= 0) {
        return $scores;
    }

    $controls = ce_load_control_effectiveness($internal);
    $current_controls = $controls['current'] ?? [];
    $planned_controls = $controls['planned'] ?? [];
    if (!function_exists('ce_target_baseline_filter_controls')) {
        require_once __DIR__ . '/ce_target_baseline.php';
    }
    $planned_controls = ce_target_baseline_filter_controls($planned_controls);

    if (!function_exists('ce_hybrid_resolve_controls_for_scoring')) {
        require_once realpath(__DIR__ . '/ce_hybrid_scoring.php');
    }
    // FIX C-05: prevent hybrid scoring ambiguity (Phase 1 uses LI only)
    if (!function_exists('risk_calculation_method_is_li_based')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }
    if (!risk_calculation_method_is_li_based($internal)) {
        $resolved = ce_hybrid_resolve_controls_for_scoring($internal);
        if (!empty($resolved['current']) || !empty($resolved['planned'])) {
            $current_controls = $resolved['current'];
            $planned_controls = $resolved['planned'];
        }
    }

    $classicL = max(1, (int) ($scores['inherent']['L'] ?? 1));
    $classicI = max(1, (int) ($scores['inherent']['I'] ?? 1));

    if (!function_exists('ce_target_degradation_allowed')) {
        require_once realpath(__DIR__ . '/ce_target_policy.php');
    }
    $allow_degradation = ce_target_degradation_allowed();

    if (empty($scores['controls']) || !is_array($scores['controls'])) {
        $scores['controls'] = [
            'current_count' => count($current_controls),
            'planned_count' => count($planned_controls),
            'current_db_count' => count($controls['current'] ?? []),
            'planned_db_count' => count($controls['planned'] ?? []),
        ];
    }

    if (empty($scores['policy']) || !is_array($scores['policy'])) {
        $scores['policy'] = ['degradation_allowed' => $allow_degradation];
    }

    if (!function_exists('ce_incremental_axis_detail_empty')) {
        require_once realpath(__DIR__ . '/ce_target_policy.php');
    }

    if (!function_exists('ce_intelligence_enrich_scores')) {
        require_once realpath(__DIR__ . '/ce_risk_intelligence.php');
    }

    $scores = ce_intelligence_enrich_scores($scores, [
        'current_controls' => $current_controls,
        'planned_controls' => $planned_controls,
        'allow_degradation' => $allow_degradation,
        'classicL' => $classicL,
        'classicI' => $classicI,
        'incrL_detail' => ce_incremental_axis_detail_empty(),
        'incrI_detail' => ce_incremental_axis_detail_empty(),
    ]);

    // SSOT: empty planned DB must not leave Target at inherent / stale CE.
    return ce_scores_mirror_target_when_planned_empty($scores);
}

/**
 * @param int|string $risk_id
 * @return array<string, mixed>|false
 */
function ce_get_risk_scores_compute($risk_id, bool $internal_id = false)
{
    if (!function_exists('db_open')) {
        return false;
    }

    $internal = $internal_id ? (int) $risk_id : get_internal_risk_id($risk_id);
    $display_id = $internal_id ? get_display_risk_id($internal) : (int) $risk_id;

    if ($internal <= 0) {
        return false;
    }

    if (!function_exists('risk_calculation_version_guard')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    risk_calculation_version_guard($display_id);

    if (!function_exists('risk_version_resolve_scoring_route')) {
        require_once realpath(__DIR__ . '/risk_version_scoring.php');
    }

    $version_ctx = [];
    if (function_exists('risk_versions_schema_ready') && risk_versions_schema_ready()) {
        if (!function_exists('risk_version_get_scoring_context')) {
            require_once realpath(__DIR__ . '/risk_versions.php');
        }
        $version_ctx = risk_version_get_scoring_context($internal);
    }

    $scoring_row = function_exists('risk_fetch_scoring_row_for_li')
        ? risk_fetch_scoring_row_for_li($internal)
        : false;
    $scoring_row = is_array($scoring_row) ? $scoring_row : null;

    try {
        $route = risk_version_resolve_scoring_route($internal, $version_ctx, $scoring_row);
    } catch (RuntimeException $e) {
        if (function_exists('strategy_guard_strict_mode') && strategy_guard_strict_mode()) {
            throw $e;
        }

        return false;
    }

    if ($route['route'] === 'li') {
        $stored = risk_version_compute_li_scores($internal, $display_id, $version_ctx);
        if ($stored !== false) {
            $stored = ce_scores_apply_strategy_target_routing($stored, $scoring_row);
            if (function_exists('ce_scores_apply_display_enrichment')) {
                return ce_scores_apply_display_enrichment($stored);
            }

            return $stored;
        }
        // FIX C-05: prevent hybrid scoring ambiguity (Phase 1 uses LI only)
        if (!function_exists('risk_calculation_method_is_li_based')) {
            require_once realpath(__DIR__ . '/risk_import_mode.php');
        }
        if (risk_calculation_method_is_li_based($internal)) {
            return false;
        }
        // Incomplete stored L/I on CE-based risks — fall through to CE computation.
    }

    if (!function_exists('risk_calculation_method_is_li_based')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }
    if (risk_calculation_method_is_li_based($internal)) {
        // FIX C-05: prevent hybrid scoring ambiguity (Phase 1 uses LI only)
        return false;
    }

    if (!function_exists('ce_control_graph_preload')) {
        require_once realpath(__DIR__ . '/ce_control_graph_cache.php');
    }
    if (function_exists('ce_control_graph_enabled') && ce_control_graph_enabled()) {
        ce_control_graph_preload();
    }

    if (empty($GLOBALS['ce_event_force_full_recompute'])) {
        if (!function_exists('risk_scoring_is_v2')) {
            require_once __DIR__ . '/risk_scoring_router.php';
        }
        $v2_risk = risk_scoring_is_v2($internal);
        if (!$v2_risk) {
        if (!function_exists('ce_event_pipeline_cache_read_enabled')) {
            require_once realpath(__DIR__ . '/ce_event_state_cache.php');
        }
        if (ce_event_pipeline_cache_read_enabled()) {
            $cached = ce_cache_try_build_scores_from_state($display_id);
            if ($cached !== false) {
                $override_row = ce_fetch_manual_target_override_row($internal);
                if (is_array($override_row)) {
                    $cached = ce_scores_apply_manual_overrides($cached, $override_row);
                }
                $cached = ce_scores_apply_strategy_target_routing($cached, is_array($override_row) ? $override_row : null);
                if (!function_exists('strategy_guard_assert_scores_routed')) {
                    require_once realpath(__DIR__ . '/risk_strategy_guard.php');
                }
                $cached = strategy_guard_assert_scores_routed($cached);
                if (!function_exists('ce_event_metrics_send_debug_header')) {
                    require_once realpath(__DIR__ . '/ce_event_metrics.php');
                }
                ce_event_metrics_send_debug_header();

                return ce_scores_apply_display_enrichment($cached);
            }
        }
        }
    }

    $db = db_open();
    $target_col = ce_target_risk_column();

    $extra_select = '';
    if (field_exists_in_table('manual_override_current', 'risk_scoring')) {
        $extra_select .= ', rs.manual_override_current';
    }
    if (field_exists_in_table('manual_override_target', 'risk_scoring')) {
        $extra_select .= ', rs.manual_override_target';
    }
    if (field_exists_in_table('ce_l_target', 'risk_scoring')) {
        $extra_select .= ', rs.ce_l_target, rs.ce_i_target, rs.ce_source, rs.ce_pipeline_version';
    }
    if (field_exists_in_table('target_ce_baseline_l', 'risk_scoring')) {
        $extra_select .= ', rs.target_ce_baseline_l, rs.target_ce_baseline_i';
    }
    if (field_exists_in_table('de_current', 'risk_scoring')) {
        $extra_select .= ', rs.de_current, rs.de_target';
    }

    $stmt = $db->prepare("
        SELECT
            rs.calculated_risk,
            rs.scoring_method,
            rs.CLASSIC_likelihood,
            rs.CLASSIC_impact,
            rs.current_likelihood,
            rs.current_impact,
            rs.target_likelihood,
            rs.target_impact,
            rs.current_risk,
            rs.{$target_col} AS target_risk_stored
            {$extra_select}
        FROM risk_scoring rs
        WHERE rs.id = :id
        LIMIT 1
    ");
    $stmt->bindParam(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$row) {
        return false;
    }

    if (!function_exists('risk_scoring_is_v2')) {
        require_once __DIR__ . '/risk_scoring_router.php';
    }

    $v1_de_warn = null;
    if (!risk_scoring_is_v2($internal)) {
        $v1_de_warn = risk_scoring_v1_de_guard($display_id, $row);
    }

    if (function_exists('risk_try_build_stored_li_scores') && !risk_scoring_is_v2($internal)) {
        $stored_li = risk_try_build_stored_li_scores($internal, $display_id, $row);
        if ($stored_li !== false) {
            if (is_string($v1_de_warn) && $v1_de_warn !== '') {
                $stored_li['policy'] = array_merge((array) ($stored_li['policy'] ?? []), [
                    'explain_warning' => $v1_de_warn,
                ]);
            }
            $stored_li = ce_scores_apply_strategy_target_routing($stored_li, $row);
            if (function_exists('ce_scores_apply_display_enrichment')) {
                return ce_scores_apply_display_enrichment($stored_li);
            }

            return $stored_li;
        }
    }

    $classicL = (int) ($row['CLASSIC_likelihood'] ?? 0);
    $classicI = (int) ($row['CLASSIC_impact'] ?? 0);
    if ($classicL < 1 || $classicI < 1) {
        $classicL = max(1, $classicL);
        $classicI = max(1, $classicI);
    }

    $use_norm = ce_normalized_linear_enabled();
    if ($use_norm) {
        $GLOBALS['ce_norm_debug_risk_display_id'] = $display_id;
        $inherent = ce_norm_build_leg($classicL, $classicI, 0.0, 0.0, false);
    } else {
        $GLOBALS['ce_layered_debug_risk_display_id'] = $display_id;
        $inherent = ce_build_leg($classicL, $classicI, 0.0, 0.0, false);
    }
    $stored_inherent = isset($row['calculated_risk']) ? (float) $row['calculated_risk'] : 0.0;
    if ($stored_inherent > 0 && !$use_norm) {
        $inherent['score_display'] = $stored_inherent;
        $legacy_check = risk_score_legacy_check($stored_inherent);
        if ($legacy_check['legacy'] && function_exists('get_setting') && get_setting('risk_scale_migrated') !== '1') {
            $inherent['legacy_scale_warning'] = $legacy_check['message'];
        }
    }

    $controls = ce_load_control_effectiveness($internal);

    if (!function_exists('ce_hybrid_resolve_controls_for_scoring')) {
        require_once realpath(__DIR__ . '/ce_hybrid_scoring.php');
    }
    $resolved = ce_hybrid_resolve_controls_for_scoring($internal);
    $use_resolved = !empty($resolved['current']) || !empty($resolved['planned']);
    $current_controls = $use_resolved ? $resolved['current'] : $controls['current'];
    $planned_controls = $use_resolved ? $resolved['planned'] : $controls['planned'];
    if (!function_exists('ce_target_baseline_filter_controls')) {
        require_once __DIR__ . '/ce_target_baseline.php';
    }
    $planned_controls = ce_target_baseline_filter_controls($planned_controls);

    if (!function_exists('ce_risk_current_controls_locked')) {
        require_once realpath(__DIR__ . '/ce_risk_validation.php');
    }
    $current_controls_locked = ce_risk_current_controls_locked($internal);
    $allow_degradation = ce_target_degradation_allowed();

    // Target Residual: keep current baseline + apply planned (future posture). Empty planned → mirror Current.
    $p5_target_only = [];
    ce_p5_target_calculation_mode(); // hard-lock + heal setting

    if (function_exists('ce_proposal_apply_to_scoring_layers')) {
        require_once realpath(__DIR__ . '/control_proposal_engine.php');
        if (ce_proposal_tables_ready()) {
            ce_proposal_apply_to_scoring_layers($display_id, $planned_controls, $p5_target_only);
        }
    }

    // Phase 4 SSOT: Current from current OCE; Target from future-state (current∪planned) via pipeline stages.
    if (!function_exists('compute_ce_pipeline_stages')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }
    $ce_stages = compute_ce_pipeline_stages($current_controls, $planned_controls);
    $ce_stages = ce_target_baseline_apply_to_stages(
        $ce_stages,
        array_merge($row, ['id' => $internal]),
        $current_controls,
        $planned_controls
    );
    $ceLc = (float) $ce_stages['CE_L_current'];
    $ceIc = (float) $ce_stages['CE_I_current'];
    $ceLpOperating = (float) $ce_stages['CE_L_target'];
    $ceIpOperating = (float) $ce_stages['CE_I_target'];

    $has_current_ce_rows = !empty($current_controls);
    $has_planned_ce_rows = !empty($planned_controls);

    // Incremental detail is telemetry-only (legacy flag required if modes were hit).
    $incrL_detail = ce_incremental_axis_detail_empty();
    $incrI_detail = ce_incremental_axis_detail_empty();
    $ceLpIncremental = 0.0;
    $ceIpIncremental = 0.0;

    if (!$has_current_ce_rows) {
        $current = array_merge($inherent, ['source' => 'inherent_no_controls']);
    } elseif ($use_norm) {
        $current = ce_norm_build_leg($classicL, $classicI, $ceLc, $ceIc, true);
        $current['source'] = 'normalized_linear';
    } else {
        $current = ce_build_leg($classicL, $classicI, $ceLc, $ceIc, true);
        $current['source'] = 'layered_3d_matrix';
    }

    if (!empty($row['manual_override_current'])
        && ($row['current_likelihood'] ?? '') !== ''
        && ($row['current_impact'] ?? '') !== '') {
        $current = ce_scores_apply_manual_current_override(['current' => $current], $row)['current'];
    }

    if (!function_exists('risk_treatment_get_behavior')) {
        require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
    }
    $treatment_behavior = risk_treatment_get_behavior(risk_treatment_get_strategy($internal));
    $treatment_scoring_mode = $treatment_behavior['scoring_mode'] ?? RISK_TREATMENT_SCORING_INHERIT;

    $target = null;
    $integrity = null;
    $p5_target_migrated = false;

    switch ($treatment_scoring_mode) {
        case RISK_TREATMENT_SCORING_FORCED_MIN:
            $forced_target = risk_treatment_build_forced_min_target_leg($internal);
            $target = $forced_target !== false
                ? $forced_target
                : ce_build_leg(RISK_TARGET_AVOID_LI_LEVEL, RISK_TARGET_AVOID_LI_LEVEL, 0.0, 0.0, false);
            $integrity = [
                'validation' => ['valid' => true, 'warnings' => [], 'improved' => true, 'manual' => true],
                'enforced' => false,
            ];
            break;

        case RISK_TREATMENT_SCORING_FROZEN:
            $target = risk_treatment_build_frozen_target_leg($internal, $row, $current);
            if (!empty($row['manual_override_target'])
                && ($row['target_likelihood'] ?? '') !== ''
                && ($row['target_impact'] ?? '') !== '') {
                $target = ce_scores_apply_manual_target_override(['target' => $target], $row)['target'];
            }
            $integrity = [
                'validation' => ['valid' => true, 'warnings' => [], 'improved' => true, 'manual' => true],
                'enforced' => false,
            ];
            break;

        case RISK_TREATMENT_SCORING_INHERIT:
        default:
    // Phase 3 SSOT: single Target path — planned OCE only on L₀/I₀ (independent).
    // Migrated manual Target CE applies when no planned controls exist.
    if (!$has_planned_ce_rows) {
        if (!function_exists('ce_resolve_target_ce_for_scoring')) {
            require_once __DIR__ . '/ce_manual_target_to_ce.php';
        }
        $resolved_tgt = ce_resolve_target_ce_for_scoring($row, $ce_stages, 0);
        if ($resolved_tgt['source'] === CE_MANUAL_TARGET_SOURCE_MIGRATED) {
            $ceLpOperating = (float) $resolved_tgt['CE_L_target'];
            $ceIpOperating = (float) $resolved_tgt['CE_I_target'];
            $has_planned_ce_rows = true; // force independent build with stored CE
            $p5_target_migrated = true;
        }
    }
    $target = ce_build_target_leg_independent(
        $classicL,
        $classicI,
        $ceLpOperating,
        $ceIpOperating,
        $has_planned_ce_rows,
        $current
    );
    if (!empty($p5_target_migrated)) {
        $target['source'] = 'migrated_manual_ce';
    }

    $target_mode = ce_p5_target_calculation_mode();
    $skip_integrity_floor = true;

    if (!$skip_integrity_floor) {
        $integrity = ce_risk_enforce_target_integrity(
            $classicL,
            $classicI,
            $current,
            $target,
            $ceLc,
            $ceIc,
            $allow_degradation,
            false
        );
        $target = $integrity['target'];
        if (!empty($integrity['enforced'])) {
            $ceLpIncremental = (float) ($target['CE_incremental_L'] ?? $ceLpIncremental);
            $ceIpIncremental = (float) ($target['CE_incremental_I'] ?? $ceIpIncremental);
        }
    } else {
        $integrity = [
            'validation' => ['valid' => true, 'warnings' => [], 'improved' => true, 'manual' => true],
            'enforced' => false,
            'target_mode' => $target_mode,
        ];
    }

    // Manual Target L/I override is deprecated (no-op under Phase 4 default).
    $target = ce_scores_apply_manual_target_override(['target' => $target], $row)['target'];
            break;
    }

    $planned_db_count = count($controls['planned']);

    if ($use_norm) {
        unset($GLOBALS['ce_norm_debug_risk_display_id']);
    } else {
        unset($GLOBALS['ce_layered_debug_risk_display_id']);
    }

    $result = [
        'risk_id' => $display_id,
        'internal_id' => $internal,
        'calculation_method' => function_exists('risk_get_calculation_method')
            ? risk_get_calculation_method($internal)
            : RISK_CALC_METHOD_CE_BASED,
        'scoring_method' => (int) ($row['scoring_method'] ?? 1),
        'inherent' => $inherent,
        'current' => $current,
        'target' => $target,
        'controls' => [
            'current_count' => count($current_controls),
            'planned_count' => count($planned_controls),
            'current_db_count' => count($controls['current']),
            'planned_db_count' => count($controls['planned']),
        ],
        'policy' => [
            'degradation_allowed' => $allow_degradation,
            'current_controls_locked' => $current_controls_locked,
        ],
        'treatment' => [
            'strategy' => $treatment_behavior['strategy'],
            'scoring_mode' => $treatment_scoring_mode,
        ],
        'validation' => (array) ($integrity['validation'] ?? []),
        'audit' => [
            'CE_current_L' => $ceLc,
            'CE_current_I' => $ceIc,
            'CE_planned_operating_L' => $ceLpOperating,
            'CE_planned_operating_I' => $ceIpOperating,
            'CE_incremental_L' => $ceLpIncremental,
            'CE_incremental_I' => $ceIpIncremental,
            'CE_incremental_ignored_weaker_L' => (bool) $incrL_detail['ignored_weaker'],
            'CE_incremental_ignored_weaker_I' => (bool) $incrI_detail['ignored_weaker'],
            'CE_target_L' => (float) ($target['CE_total_L'] ?? $target['CE_L'] ?? $target['ce_likelihood'] ?? 0),
            'CE_target_I' => (float) ($target['CE_total_I'] ?? $target['CE_I'] ?? $target['ce_impact'] ?? 0),
            'CE_L_target' => (float) ($target['CE_L_target'] ?? $target['CE_total_L'] ?? $target['CE_L'] ?? $target['ce_likelihood'] ?? 0),
            'CE_I_target' => (float) ($target['CE_I_target'] ?? $target['CE_total_I'] ?? $target['CE_I'] ?? $target['ce_impact'] ?? 0),
            'CE_planned_L' => $ceLpOperating,
            'CE_planned_I' => $ceIpOperating,
            'target_ce_source' => (string) ($target['source'] ?? 'independent_planned_ce'),
            'target_mode' => 'independent',
            'trace' => [
                'current_row_ids' => array_map(static function ($r) {
                    return (int) ($r['id'] ?? 0);
                }, $controls['current']),
                'planned_row_ids' => array_map(static function ($r) {
                    return (int) ($r['id'] ?? 0);
                }, $controls['planned']),
            ],
        ],
    ];
    $result['CE_L_target'] = (float) $result['audit']['CE_L_target'];
    $result['CE_I_target'] = (float) $result['audit']['CE_I_target'];
    $result['target_likelihood'] = (int) ($target['L'] ?? 0);
    $result['target_impact'] = (int) ($target['I'] ?? 0);
    $result['target_risk'] = (float) ($target['score_display'] ?? $target['score'] ?? 0);
    $result['policy'] = array_merge((array) ($result['policy'] ?? []), [
        'target_ce_model' => (string) (($ce_stages['meta']['target_ce_model'] ?? '') !== ''
            ? $ce_stages['meta']['target_ce_model']
            : 'phase4_pipeline_future_state_current_union_planned'),
        'target_mode' => 'independent',
        'ce_pipeline_version' => CE_PIPELINE_VERSION,
        'ce_pipeline_mode' => CE_PIPELINE_MODE,
        'aggregation_method' => CE_PIPELINE_AGGREGATION,
        'uses_de' => false,
    ]);
    $baseline_meta = (array) ($ce_stages['meta'] ?? []);
    if (($baseline_meta['target_ce_model'] ?? '') === 'phase5_baseline_multiplicative') {
        $result['target_baseline'] = [
            'CE_L' => (float) ($baseline_meta['target_ce_baseline_L'] ?? 0),
            'CE_I' => (float) ($baseline_meta['target_ce_baseline_I'] ?? 0),
            'CE_planned_real_L' => (float) ($baseline_meta['target_ce_planned_real_L'] ?? 0),
            'CE_planned_real_I' => (float) ($baseline_meta['target_ce_planned_real_I'] ?? 0),
            'CE_L_total' => (float) ($ce_stages['CE_L_target'] ?? 0),
            'CE_I_total' => (float) ($ce_stages['CE_I_target'] ?? 0),
        ];
        $result['policy']['target_ce_source'] = CE_TARGET_BASELINE_SOURCE;
        $result['audit']['CE_baseline_L'] = (float) ($baseline_meta['target_ce_baseline_L'] ?? 0);
        $result['audit']['CE_baseline_I'] = (float) ($baseline_meta['target_ce_baseline_I'] ?? 0);
        $result['audit']['CE_planned_real_L'] = (float) ($baseline_meta['target_ce_planned_real_L'] ?? 0);
        $result['audit']['CE_planned_real_I'] = (float) ($baseline_meta['target_ce_planned_real_I'] ?? 0);
        $result['audit']['target_ce_source'] = CE_TARGET_BASELINE_SOURCE;
        if (isset($result['target']) && is_array($result['target'])) {
            $result['target']['source'] = 'target_baseline_ce';
        }
    }
    $result['CE_L_current'] = $ceLc;
    $result['CE_I_current'] = $ceIc;
    $result['ce_pipeline'] = $ce_stages;
    if (isset($result['current']) && is_array($result['current'])) {
        $result['current']['explanation'] = $ce_stages['current']['explanation'] ?? [];
    }
    if (isset($result['target']) && is_array($result['target'])) {
        $result['target']['explanation'] = $ce_stages['target']['explanation'] ?? [];
    }
    $result = ce_pipeline_guard_scores($result);
    $result = ce_intelligence_enrich_scores($result, [
        'current_controls' => $current_controls,
        'planned_controls' => $planned_controls,
        'allow_degradation' => $allow_degradation,
        'classicL' => $classicL,
        'classicI' => $classicI,
        'incrL_detail' => $incrL_detail,
        'incrI_detail' => $incrI_detail,
    ]);

    $result['risk_trace'] = ce_build_risk_trace(
        $inherent,
        $current_controls,
        $planned_controls,
        $current,
        $target,
        $result['audit'] ?? []
    );

    if (!function_exists('ce_risk_build_explain_narrative')) {
        require_once realpath(__DIR__ . '/ce_risk_explain.php');
    }
    $result['explain_narrative'] = ce_risk_build_explain_narrative($result);
    if (isset($result['explain']) && is_array($result['explain'])) {
        $result['explain']['narrative'] = $result['explain_narrative']['narrative'] ?? '';
        $result['explain']['decision_summary'] = $result['explain_narrative']['decision_summary'] ?? '';
    }

    if (!function_exists('ce_risk_build_decision_intelligence')) {
        require_once realpath(__DIR__ . '/ce_risk_simulation.php');
    }
    $result['decision_intelligence'] = ce_risk_build_decision_intelligence(
        $result,
        $current_controls,
        $planned_controls
    );
    $result['ai_explain'] = ce_risk_build_ai_explain_sections($result, $result['decision_intelligence']);

    if (!function_exists('ce_event_pipeline_enabled')) {
        require_once realpath(__DIR__ . '/ce_event_state_cache.php');
    }
    // SSOT: DB planned empty → Target leg must equal Current (UI may show current
    // controls as read-only inheritance; score must match that current CE).
    $result = ce_scores_mirror_target_when_planned_empty($result);

    if (ce_event_pipeline_enabled()) {
        ce_cache_sync_from_full_scores($display_id, $result);
    }
    if (!function_exists('ce_event_metrics_send_debug_header')) {
        require_once realpath(__DIR__ . '/ce_event_metrics.php');
    }
    ce_event_metrics_send_debug_header();

    if (!function_exists('strategy_guard_assert_scores_routed')) {
        require_once realpath(__DIR__ . '/risk_strategy_guard.php');
    }

    return strategy_guard_assert_scores_routed($result);
}

/**
 * Low-level CE score persistence to risk_scoring (orchestrator contract only).
 */
function persist_risk_scores_from_ce_impl(int $risk_id): bool
{
    $internal_pre = get_internal_risk_id($risk_id);
    if ($internal_pre > 0) {
        if (!function_exists('risk_scoring_is_v2')) {
            require_once __DIR__ . '/risk_scoring_router.php';
        }
        if (risk_scoring_is_v2($internal_pre)) {
            if (!function_exists('persist_risk_scores_v2')) {
                require_once __DIR__ . '/ce_risk_scoring_v2.php';
            }

            return persist_risk_scores_v2($risk_id);
        }
    }

    if (!function_exists('ce_event_pipeline_mode')) {
        require_once realpath(__DIR__ . '/ce_event_state_cache.php');
    }
    if (ce_event_pipeline_mode() === CE_EVENT_PIPELINE_MODE_FULL && ce_cache_persist_risk_scoring_from_state((int) $risk_id)) {
        return true;
    }
    $manual_override_target = false;
    $manual_override_current = false;
    $allows_ce_target_persist = true;
    if ($internal_pre > 0) {
        if (!function_exists('risk_treatment_allows_ce_target_persist')) {
            require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
        }
        $allows_ce_target_persist = risk_treatment_allows_ce_target_persist($internal_pre);
    }
    if ($internal_pre > 0 && function_exists('field_exists_in_table')) {
        $extra = [];
        if (field_exists_in_table('manual_override_target', 'risk_scoring')) {
            $extra[] = 'manual_override_target';
        }
        if (field_exists_in_table('manual_override_current', 'risk_scoring')) {
            $extra[] = 'manual_override_current';
        }
        if ($extra !== []) {
            $db_ov = db_open();
            $stmt_ov = $db_ov->prepare('SELECT ' . implode(', ', $extra) . ' FROM risk_scoring WHERE id = :id LIMIT 1');
            $stmt_ov->execute([':id' => $internal_pre]);
            $ov_row = $stmt_ov->fetch(PDO::FETCH_ASSOC) ?: [];
            db_close($db_ov);
            if (!function_exists('ce_manual_target_override_is_effective')) {
                require_once realpath(__DIR__ . '/ce_manual_target_to_ce.php');
            }
            $manual_override_target = ce_manual_target_override_is_effective($ov_row);
            $manual_override_current = !empty($ov_row['manual_override_current']);
        }
    }

    $stored_before = null;
    if ($internal_pre > 0) {
        $db_pre = db_open();
        $stmt_pre = $db_pre->prepare('SELECT current_risk FROM risk_scoring WHERE id = :id LIMIT 1');
        $stmt_pre->execute([':id' => $internal_pre]);
        $stored_before = $stmt_pre->fetchColumn();
        db_close($db_pre);
    }

    $scores = get_risk_scores($risk_id);
    if ($scores === false) {
        return false;
    }

    $internal = (int) $scores['internal_id'];
    $target_col = ce_target_risk_column();

    $current_raw = (float) $scores['current']['score'];
    $target_raw = (float) $scores['target']['score'];

    $db = db_open();

    $sets = [
        'current_risk = :current_risk',
    ];
    $params = [
        ':current_risk' => $current_raw,
        ':id' => $internal,
    ];

    if (!$manual_override_target && $allows_ce_target_persist) {
        $sets[] = "{$target_col} = :target_risk";
        $params[':target_risk'] = $target_raw;
        if ($target_col !== 'residual_risk_new' && field_exists_in_table('residual_risk_new', 'risk_scoring')) {
            $sets[] = 'residual_risk_new = :residual_risk_new';
            $params[':residual_risk_new'] = $target_raw;
        }
    }

    if (!$manual_override_current && field_exists_in_table('current_likelihood', 'risk_scoring')) {
        $sets[] = 'current_likelihood = :current_likelihood';
        $sets[] = 'current_impact = :current_impact';
        $params[':current_likelihood'] = (int) $scores['current']['L'];
        $params[':current_impact'] = (int) $scores['current']['I'];
    }

    // Keep target_likelihood/target_impact in sync with the SSOT target leg.
    // These discrete columns are legacy after the Phase 4/5 CE migration, but
    // bulk exports/reports still read them directly (bypassing get_risk_scores()),
    // so they must mirror the computed target L/I. Mirrors the v2 persist path.
    if (!$manual_override_target && $allows_ce_target_persist && field_exists_in_table('target_likelihood', 'risk_scoring')) {
        $sets[] = 'target_likelihood = :target_likelihood';
        $sets[] = 'target_impact = :target_impact';
        $params[':target_likelihood'] = (int) $scores['target']['L'];
        $params[':target_impact'] = (int) $scores['target']['I'];
    }

    $sql = 'UPDATE risk_scoring SET ' . implode(', ', $sets) . ' WHERE id = :id';
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $ok = $stmt->execute();
    db_close($db);

    if ($ok && function_exists('add_current_risk_scoring_history')) {
        add_current_risk_scoring_history($internal, $current_raw);
    }
    if ($ok && !$manual_override_target && $allows_ce_target_persist && function_exists('add_target_risk_scoring_history')) {
        add_target_risk_scoring_history($internal, $target_raw);
    }

    if ($ok && function_exists('ce_assistant_record_learning_from_scores')) {
        if (!function_exists('ce_hybrid_resolve_controls_for_scoring')) {
            require_once realpath(__DIR__ . '/ce_hybrid_scoring.php');
        }
        $resolved = ce_hybrid_resolve_controls_for_scoring($internal);
        $current_controls = !empty($resolved['current']) ? $resolved['current'] : (ce_load_control_effectiveness($internal)['current'] ?? []);
        ce_assistant_record_learning_from_scores($scores, $current_controls);
    }

    if ($ok && ce_p5_risk_intelligence_enabled()) {
        $learning_controls = get_risk_controls($internal, 'current', true);
        if ($learning_controls === []) {
            $learning_controls = (array) (ce_load_control_effectiveness($internal)['current'] ?? []);
        }
        ce_p5_learning_on_persist(
            $internal,
            ['current' => ['score' => (float) ($stored_before ?? 0)]],
            $scores,
            $learning_controls
        );
    }

    // ADDED: denormalized risks.* report cache (does not change CE formula).
    if ($ok && is_array($scores)) {
        if (!function_exists('risk_score_service_store_denormalized')) {
            $svc = realpath(__DIR__ . '/services/RiskScoreService.php');
            if ($svc !== false && is_readable($svc)) {
                require_once $svc;
            }
        }
        if (function_exists('risk_score_service_store_denormalized')) {
            risk_score_service_store_denormalized($internal, $scores);
        } elseif (function_exists('risk_calculation_persist_risks_score_cache')) {
            risk_calculation_persist_risks_score_cache($internal, $scores);
        }
    }

    return (bool) $ok;
}

/**
 * Persist current/target scores and discrete L/I derived from CE (unless manual override).
 *
 * Outside the scoring contract this delegates to the versioned submission orchestrator.
 */
function persist_risk_scores_from_ce(int $risk_id): bool
{
    if (function_exists('risk_version_submit_in_scoring_contract') && risk_version_submit_in_scoring_contract()) {
        return persist_risk_scores_from_ce_impl($risk_id);
    }

    $internal = get_internal_risk_id($risk_id);
    if ($internal > 0
        && function_exists('risk_versions_schema_ready')
        && risk_versions_schema_ready()
        && function_exists('risk_version_submit_after_ce_change')) {
        if (!function_exists('risk_version_submit_register_shutdown_flush')) {
            require_once realpath(__DIR__ . '/risk_version_submit.php');
        }
        $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
        risk_version_submit_after_ce_change($internal, $uid, 'CE scores persisted');

        return true;
    }

    if ($internal > 0) {
        if (!function_exists('risk_version_resolve_scoring_route')) {
            require_once realpath(__DIR__ . '/risk_version_scoring.php');
        }

        $version_ctx = [];
        if (function_exists('risk_versions_schema_ready') && risk_versions_schema_ready()) {
            require_once realpath(__DIR__ . '/risk_versions.php');
            $version_ctx = risk_version_get_scoring_context($internal);
        }

        try {
            $route = risk_version_resolve_scoring_route($internal, $version_ctx);
        } catch (RuntimeException $e) {
            if (function_exists('strategy_guard_strict_mode') && strategy_guard_strict_mode()) {
                throw $e;
            }

            return false;
        }

        if ($route['route'] === 'li') {
            if (function_exists('risk_calculation_refresh_after_li_update')) {
                require_once realpath(__DIR__ . '/risk_calculation.php');
                $display_id = risk_get_display_id((int) $internal);

                return risk_calculation_refresh_after_li_update($display_id);
            }

            return true;
        }
    }

    return persist_risk_scores_from_ce_impl($risk_id);
}

/**
 * Score for a single L/I pair (heatmaps, API). Raw L × I on 1–25 scale.
 */
function calculate_risk_score($impact, $likelihood)
{
    return ce_score_to_display_scale(ce_score_from_discrete((int) $likelihood, (int) $impact));
}

/**
 * SQL fragment for target score column (replaces legacy residual % expressions).
 */
function ce_sql_target_score_field(string $scoring_alias = 'scoring'): string
{
    return $scoring_alias . '.' . ce_target_risk_column();
}

/**
 * Save or update one control effectiveness row.
 */
/**
 * GOV-CM-01: Check whether risk_control_effectiveness has the CM ownership column.
 */
function ce_rce_has_cm_ownership_column(): bool
{
    return function_exists('field_exists_in_table')
        && field_exists_in_table('cm_risk_control_assessment_id', 'risk_control_effectiveness');
}

/**
 * GOV-CM-01: SQL predicate fragment restricting legacy writes to non-CM-owned rows.
 */
function ce_rce_cm_guard_sql(string $alias = ''): string
{
    if (!ce_rce_has_cm_ownership_column()) {
        return '';
    }
    $prefix = $alias !== '' ? $alias . '.' : '';
    return " AND {$prefix}cm_risk_control_assessment_id IS NULL";
}

/**
 * GOV-CM-01: Fail-closed ownership check for a (risk_id, control_id, status) RCE row.
 * Returns true if the row is managed by Control Management (or ownership cannot be verified).
 */
function ce_rce_is_cm_managed(PDO $db, int $internal_risk_id, int $control_id, string $status, bool $for_update = false): bool
{
    if (!ce_rce_has_cm_ownership_column()) {
        return false;
    }
    try {
        $sql = 'SELECT cm_risk_control_assessment_id FROM risk_control_effectiveness WHERE risk_id = :rid AND control_id = :cid AND status = :st LIMIT 1'
            . ($for_update ? ' FOR UPDATE' : '');
        $chk = $db->prepare($sql);
        $chk->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
        $chk->bindValue(':cid', $control_id, PDO::PARAM_INT);
        $chk->bindValue(':st', $status, PDO::PARAM_STR);
        $chk->execute();
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return false;
        }
        return $row['cm_risk_control_assessment_id'] !== null && (int) $row['cm_risk_control_assessment_id'] > 0;
    } catch (Throwable $e) {
        error_log('[GOV-CM-01] Fail-closed CM ownership check error: ' . $e->getMessage());
        return true;
    }
}

function ce_upsert_control_effectiveness(
    int $internal_risk_id,
    int $control_id,
    float $effectiveness_likelihood,
    float $effectiveness_impact,
    string $status = 'current',
    ?array &$seen_control_ids = null,
    ?int $ce_level_l = null,
    ?int $ce_level_i = null,
    ?string $ce_source = null,
    ?string $ce_source_l = null,
    ?string $ce_source_i = null,
    ?string $ce_justification_l = null,
    ?string $ce_justification_i = null,
    ?float $ce_deviation_l = null,
    ?float $ce_deviation_i = null,
    ?string $ce_governance_l = null,
    ?string $ce_governance_i = null,
    ?float $ce_operating_percent = null,
    ?float $ce_target_percent = null,
    bool $preserve_exact_percent = false
): bool {
    if ($internal_risk_id <= 0 || !table_exists('risk_control_effectiveness')) {
        return false;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';

    if ($status === 'planned') {
        // Import / lifecycle-bypass contexts must write planned RCE without Mitigate gate.
        $cc_meta = function_exists('ce_change_control_active_context')
            ? ce_change_control_active_context()
            : [];
        $bypass_strategy = !empty($cc_meta['bypass_enforcement'])
            || !empty($cc_meta['bypass_lifecycle'])
            || (
                defined('CE_CHANGE_SOURCE_IMPORT')
                && (string) ($cc_meta['source'] ?? '') === CE_CHANGE_SOURCE_IMPORT
            );
        if (!$bypass_strategy) {
            if (!function_exists('strategy_guard_before_ce_planned_write')) {
                require_once realpath(__DIR__ . '/risk_strategy_guard.php');
            }
            if (strategy_guard_before_ce_planned_write($internal_risk_id) !== null) {
                return false;
            }
        }
    }
    $seen = $seen_control_ids ?? [];
    $validated = ce_validate_control_effectiveness_save(
        $control_id,
        $effectiveness_likelihood,
        $effectiveness_impact,
        $seen
    );
    if ($seen_control_ids !== null) {
        $seen_control_ids = $seen;
    }
    if (!$validated['ok']) {
        return false;
    }

    $effectiveness_likelihood = $validated['el'];
    $effectiveness_impact = $validated['ei'];

    if (!function_exists('ce_scale_level_from_percent')) {
        require_once __DIR__ . '/ce_scale.php';
    }
    if (!$preserve_exact_percent) {
        if ($ce_level_l === null || $ce_level_l <= 0) {
            $ce_level_l = ce_scale_level_from_percent($effectiveness_likelihood);
        }
        if ($ce_level_i === null || $ce_level_i <= 0) {
            $ce_level_i = ce_scale_level_from_percent($effectiveness_impact);
        }
        $ce_level_l = max(1, min(5, (int) $ce_level_l));
        $ce_level_i = max(1, min(5, (int) $ce_level_i));

        $canonical_l = ce_scale_percent_from_level($ce_level_l);
        $canonical_i = ce_scale_percent_from_level($ce_level_i);
        if ($canonical_l !== null) {
            $effectiveness_likelihood = $canonical_l;
        }
        if ($canonical_i !== null) {
            $effectiveness_impact = $canonical_i;
        }
    } else {
        if ($ce_level_l === null || $ce_level_l <= 0) {
            $ce_level_l = $effectiveness_likelihood > 1e-6
                ? ce_scale_level_from_percent($effectiveness_likelihood)
                : 0;
        }
        if ($ce_level_i === null || $ce_level_i <= 0) {
            $ce_level_i = $effectiveness_impact > 1e-6
                ? ce_scale_level_from_percent($effectiveness_impact)
                : 0;
        }
        $ce_level_l = max(0, min(5, (int) $ce_level_l));
        $ce_level_i = max(0, min(5, (int) $ce_level_i));
    }

    $agg_percent = max($effectiveness_likelihood, $effectiveness_impact);
    // Phase 2C: ce_operating_percent is a DEPRECATED legacy scalar no longer read
    // by the scoring engine. Do not auto-populate it — leave NULL so no stale
    // secondary CE value can accumulate.
    $ce_operating_percent = null;
    if ($status === 'planned' && $ce_target_percent === null) {
        $ce_target_percent = $agg_percent;
    }

    if (!function_exists('CE_SOURCE_INHERITED')) {
        require_once __DIR__ . '/ce_design_operating.php';
    }

    $ce_source_l = $ce_source_l ?? CE_SOURCE_MANUAL_PERCENT;
    $ce_source_i = $ce_source_i ?? CE_SOURCE_MANUAL_PERCENT;
    $ce_source = $ce_source ?? ce_scale_summarize_row_source($ce_source_l, $ce_source_i);
    $allowed_sources = [
        CE_SOURCE_MANUAL_PERCENT, CE_SOURCE_MAPPED_FROM_LEVEL, CE_SOURCE_CALCULATED,
        CE_SOURCE_MATURITY, CE_SOURCE_INFERRED, CE_SOURCE_MANUAL_LEGACY,
        CE_SOURCE_INHERITED, CE_SOURCE_MANUAL,
    ];
    if (!in_array($ce_source, $allowed_sources, true)) {
        $ce_source = CE_SOURCE_MANUAL_PERCENT;
    }
    if (!in_array($ce_source_l, $allowed_sources, true)) {
        $ce_source_l = CE_SOURCE_MANUAL_PERCENT;
    }
    if (!in_array($ce_source_i, $allowed_sources, true)) {
        $ce_source_i = CE_SOURCE_MANUAL_PERCENT;
    }

    $has_levels = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_level_l', 'risk_control_effectiveness');
    $has_source_detail = $has_levels && field_exists_in_table('ce_source_l', 'risk_control_effectiveness');
    $has_justification = $has_levels && field_exists_in_table('ce_justification_l', 'risk_control_effectiveness');
    $has_ce_source = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_source', 'risk_control_effectiveness');
    $has_governance = $has_levels && field_exists_in_table('ce_deviation_l', 'risk_control_effectiveness');
    $has_design_cols = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_operating_percent', 'risk_control_effectiveness');

    $db = db_open();
    $own_tx = false;
    if (!$db->inTransaction()) {
        $db->beginTransaction();
        $own_tx = true;
    }
    if (ce_rce_is_cm_managed($db, $internal_risk_id, $control_id, $status, true)) {
        if ($own_tx && $db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);
        error_log("[GOV-CM-01] Blocked legacy ce_upsert_control_effectiveness on CM-managed RCE (risk_id={$internal_risk_id}, control_id={$control_id}, status={$status})");
        return false;
    }
    if ($has_levels && $has_source_detail && $has_justification && $has_ce_source && $has_governance && $has_design_cols) {
        $stmt = $db->prepare("
            INSERT INTO risk_control_effectiveness
                (risk_id, control_id, effectiveness_likelihood, effectiveness_impact,
                 ce_level_l, ce_level_i, ce_source_l, ce_source_i, ce_justification_l, ce_justification_i,
                 ce_deviation_l, ce_deviation_i, ce_governance_l, ce_governance_i,
                 ce_operating_percent, ce_target_percent,
                 ce_source, status)
            VALUES
                (:risk_id, :control_id, :el, :ei,
                 :ce_level_l, :ce_level_i, :ce_source_l, :ce_source_i, :ce_justification_l, :ce_justification_i,
                 :ce_dev_l, :ce_dev_i, :ce_gov_l, :ce_gov_i,
                 :ce_op, :ce_tgt,
                 :ce_source, :status)
            ON DUPLICATE KEY UPDATE
                effectiveness_likelihood = VALUES(effectiveness_likelihood),
                effectiveness_impact = VALUES(effectiveness_impact),
                ce_level_l = VALUES(ce_level_l),
                ce_level_i = VALUES(ce_level_i),
                ce_source_l = VALUES(ce_source_l),
                ce_source_i = VALUES(ce_source_i),
                ce_justification_l = VALUES(ce_justification_l),
                ce_justification_i = VALUES(ce_justification_i),
                ce_deviation_l = VALUES(ce_deviation_l),
                ce_deviation_i = VALUES(ce_deviation_i),
                ce_governance_l = VALUES(ce_governance_l),
                ce_governance_i = VALUES(ce_governance_i),
                ce_operating_percent = VALUES(ce_operating_percent),
                ce_target_percent = VALUES(ce_target_percent),
                ce_source = VALUES(ce_source),
                updated_at = CURRENT_TIMESTAMP
        ");
        $stmt->bindValue(':ce_level_l', $ce_level_l, PDO::PARAM_INT);
        $stmt->bindValue(':ce_level_i', $ce_level_i, PDO::PARAM_INT);
        $stmt->bindValue(':ce_source_l', $ce_source_l);
        $stmt->bindValue(':ce_source_i', $ce_source_i);
        $stmt->bindValue(':ce_justification_l', $ce_justification_l);
        $stmt->bindValue(':ce_justification_i', $ce_justification_i);
        $stmt->bindValue(':ce_dev_l', $ce_deviation_l ?? 0.0);
        $stmt->bindValue(':ce_dev_i', $ce_deviation_i ?? 0.0);
        $stmt->bindValue(':ce_gov_l', $ce_governance_l ?? 'ok');
        $stmt->bindValue(':ce_gov_i', $ce_governance_i ?? 'ok');
        $stmt->bindValue(':ce_op', null);
        $stmt->bindValue(':ce_tgt', $status === 'planned' ? ($ce_target_percent ?? $agg_percent) : null);
        $stmt->bindValue(':ce_source', $ce_source);
    } elseif ($has_levels && $has_source_detail && $has_justification && $has_ce_source && $has_governance) {
        $stmt = $db->prepare("
            INSERT INTO risk_control_effectiveness
                (risk_id, control_id, effectiveness_likelihood, effectiveness_impact,
                 ce_level_l, ce_level_i, ce_source_l, ce_source_i, ce_justification_l, ce_justification_i,
                 ce_deviation_l, ce_deviation_i, ce_governance_l, ce_governance_i,
                 ce_source, status)
            VALUES
                (:risk_id, :control_id, :el, :ei,
                 :ce_level_l, :ce_level_i, :ce_source_l, :ce_source_i, :ce_justification_l, :ce_justification_i,
                 :ce_dev_l, :ce_dev_i, :ce_gov_l, :ce_gov_i,
                 :ce_source, :status)
            ON DUPLICATE KEY UPDATE
                effectiveness_likelihood = VALUES(effectiveness_likelihood),
                effectiveness_impact = VALUES(effectiveness_impact),
                ce_level_l = VALUES(ce_level_l),
                ce_level_i = VALUES(ce_level_i),
                ce_source_l = VALUES(ce_source_l),
                ce_source_i = VALUES(ce_source_i),
                ce_justification_l = VALUES(ce_justification_l),
                ce_justification_i = VALUES(ce_justification_i),
                ce_deviation_l = VALUES(ce_deviation_l),
                ce_deviation_i = VALUES(ce_deviation_i),
                ce_governance_l = VALUES(ce_governance_l),
                ce_governance_i = VALUES(ce_governance_i),
                ce_source = VALUES(ce_source),
                updated_at = CURRENT_TIMESTAMP
        ");
        $stmt->bindValue(':ce_level_l', $ce_level_l, PDO::PARAM_INT);
        $stmt->bindValue(':ce_level_i', $ce_level_i, PDO::PARAM_INT);
        $stmt->bindValue(':ce_source_l', $ce_source_l);
        $stmt->bindValue(':ce_source_i', $ce_source_i);
        $stmt->bindValue(':ce_justification_l', $ce_justification_l);
        $stmt->bindValue(':ce_justification_i', $ce_justification_i);
        $stmt->bindValue(':ce_dev_l', $ce_deviation_l ?? 0.0);
        $stmt->bindValue(':ce_dev_i', $ce_deviation_i ?? 0.0);
        $stmt->bindValue(':ce_gov_l', $ce_governance_l ?? 'ok');
        $stmt->bindValue(':ce_gov_i', $ce_governance_i ?? 'ok');
        $stmt->bindValue(':ce_source', $ce_source);
    } elseif ($has_levels && $has_source_detail && $has_justification && $has_ce_source) {
        $stmt = $db->prepare("
            INSERT INTO risk_control_effectiveness
                (risk_id, control_id, effectiveness_likelihood, effectiveness_impact,
                 ce_level_l, ce_level_i, ce_source_l, ce_source_i, ce_justification_l, ce_justification_i,
                 ce_source, status)
            VALUES
                (:risk_id, :control_id, :el, :ei,
                 :ce_level_l, :ce_level_i, :ce_source_l, :ce_source_i, :ce_justification_l, :ce_justification_i,
                 :ce_source, :status)
            ON DUPLICATE KEY UPDATE
                effectiveness_likelihood = VALUES(effectiveness_likelihood),
                effectiveness_impact = VALUES(effectiveness_impact),
                ce_level_l = VALUES(ce_level_l),
                ce_level_i = VALUES(ce_level_i),
                ce_source_l = VALUES(ce_source_l),
                ce_source_i = VALUES(ce_source_i),
                ce_justification_l = VALUES(ce_justification_l),
                ce_justification_i = VALUES(ce_justification_i),
                ce_source = VALUES(ce_source),
                updated_at = CURRENT_TIMESTAMP
        ");
        $stmt->bindValue(':ce_level_l', $ce_level_l, PDO::PARAM_INT);
        $stmt->bindValue(':ce_level_i', $ce_level_i, PDO::PARAM_INT);
        $stmt->bindValue(':ce_source_l', $ce_source_l);
        $stmt->bindValue(':ce_source_i', $ce_source_i);
        $stmt->bindValue(':ce_justification_l', $ce_justification_l);
        $stmt->bindValue(':ce_justification_i', $ce_justification_i);
        $stmt->bindValue(':ce_source', $ce_source);
    } elseif ($has_levels && $has_ce_source) {
        $stmt = $db->prepare("
            INSERT INTO risk_control_effectiveness
                (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, ce_level_l, ce_level_i, ce_source, status)
            VALUES
                (:risk_id, :control_id, :el, :ei, :ce_level_l, :ce_level_i, :ce_source, :status)
            ON DUPLICATE KEY UPDATE
                effectiveness_likelihood = VALUES(effectiveness_likelihood),
                effectiveness_impact = VALUES(effectiveness_impact),
                ce_level_l = VALUES(ce_level_l),
                ce_level_i = VALUES(ce_level_i),
                ce_source = VALUES(ce_source),
                updated_at = CURRENT_TIMESTAMP
        ");
        $stmt->bindValue(':ce_level_l', $ce_level_l, PDO::PARAM_INT);
        $stmt->bindValue(':ce_level_i', $ce_level_i, PDO::PARAM_INT);
        $stmt->bindValue(':ce_source', $ce_source);
    } elseif ($has_levels) {
        $stmt = $db->prepare("
            INSERT INTO risk_control_effectiveness
                (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, ce_level_l, ce_level_i, status)
            VALUES
                (:risk_id, :control_id, :el, :ei, :ce_level_l, :ce_level_i, :status)
            ON DUPLICATE KEY UPDATE
                effectiveness_likelihood = VALUES(effectiveness_likelihood),
                effectiveness_impact = VALUES(effectiveness_impact),
                ce_level_l = VALUES(ce_level_l),
                ce_level_i = VALUES(ce_level_i),
                updated_at = CURRENT_TIMESTAMP
        ");
        $stmt->bindValue(':ce_level_l', $ce_level_l, PDO::PARAM_INT);
        $stmt->bindValue(':ce_level_i', $ce_level_i, PDO::PARAM_INT);
    } else {
        $stmt = $db->prepare("
            INSERT INTO risk_control_effectiveness
                (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status)
            VALUES
                (:risk_id, :control_id, :el, :ei, :status)
            ON DUPLICATE KEY UPDATE
                effectiveness_likelihood = VALUES(effectiveness_likelihood),
                effectiveness_impact = VALUES(effectiveness_impact),
                updated_at = CURRENT_TIMESTAMP
        ");
    }
    if (!function_exists('ce_change_control_gate_upsert')) {
        require_once __DIR__ . '/ce_change_control.php';
    }
    if (!ce_change_control_gate_upsert(
        $internal_risk_id,
        $control_id,
        $effectiveness_likelihood,
        $effectiveness_impact,
        $status,
        $ce_justification_l,
        $ce_justification_i
    )) {
        if ($own_tx && $db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);
        return false;
    }

    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':el', $effectiveness_likelihood);
    $stmt->bindValue(':ei', $effectiveness_impact);
    $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    $ok = $stmt->execute();
    if ($ok && ce_li_has_split_columns()) {
        $sync = $db->prepare(
            'UPDATE risk_control_effectiveness
             SET ce_likelihood = :el, ce_impact = :ei
             WHERE risk_id = :rid AND control_id = :cid AND status = :status' . ce_rce_cm_guard_sql()
        );
        $sync->bindValue(':el', $effectiveness_likelihood);
        $sync->bindValue(':ei', $effectiveness_impact);
        $sync->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
        $sync->bindValue(':cid', $control_id, PDO::PARAM_INT);
        $sync->bindValue(':status', $status, PDO::PARAM_STR);
        $sync->execute();
    }
    if ($own_tx && $db->inTransaction()) {
        if ($ok) {
            $db->commit();
        } else {
            $db->rollBack();
        }
    }
    db_close($db);

    if ($ok) {
        // Drop the request-scoped batch CE cache so subsequent loads in the SAME request
        // (e.g. save-control / sync-controls / Save Mitigation response summaries) see the
        // freshly persisted CE instead of the pre-mutation snapshot.
        if (function_exists('ce_risk_batch_invalidate_control_effectiveness')) {
            if (!function_exists('ce_risk_batch_enabled') || ce_risk_batch_enabled()) {
                ce_risk_batch_invalidate_control_effectiveness($internal_risk_id);
            }
        }
        if (!function_exists('ce_event_emit_control_upsert')) {
            require_once realpath(__DIR__ . '/ce_event_dispatcher.php');
        }
        if (function_exists('get_display_risk_id')) {
            $display_rid = (int) get_display_risk_id($internal_risk_id);
            if ($display_rid > 0) {
                ce_event_emit_control_upsert(
                    $display_rid,
                    $control_id,
                    $effectiveness_likelihood,
                    $effectiveness_impact,
                    $status,
                    (string) ($ce_source ?? 'manual'),
                    []
                );
            }
        }
        if (function_exists('risk_version_submit_mark_ce_dirty')) {
            if (!function_exists('risk_version_submit_register_shutdown_flush')) {
                require_once realpath(__DIR__ . '/risk_version_submit.php');
            }
            risk_version_submit_mark_ce_dirty($internal_risk_id);
        }
    }

    return (bool) $ok;
}
