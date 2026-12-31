<?php

declare(strict_types=1);

/**
 * Phase 4 Hardening — Unified CE pipeline (SSOT, immutable).
 *
 * One engine for Current, Target, and simulation/ghost scenarios.
 * Stages differ only by the control dataset passed in.
 *
 * Aggregation (fixed): multiplicative independent
 *   CE = 1 − Π(1 − CE_i)
 * Design Effectiveness (DE) is never used.
 * Legacy union / incremental / layered engines are permanently disabled.
 */

const CE_PIPELINE_VERSION = 'phase4_unified';
/** @readonly Immutable pipeline mode — not overridable via env/config/UI/API. */
const CE_PIPELINE_MODE = 'phase4_unified';
const CE_PIPELINE_AGGREGATION = 'multiplicative_independent';
const CE_PIPELINE_STAGE_CURRENT = 'current';
const CE_PIPELINE_STAGE_TARGET = 'target';
const CE_PIPELINE_STAGE_SIMULATION = 'simulation';

const CE_PIPELINE_REASON_LOW_EFFECTIVENESS = 'low_effectiveness';
const CE_PIPELINE_REASON_HIGH_IMPACT = 'high_impact';
const CE_PIPELINE_REASON_MISSING_CONTROL = 'missing_control';
const CE_PIPELINE_REASON_IMPROVEMENT = 'improvement';

/**
 * Single CE pipeline entry point.
 *
 * Input keys:
 *   - controls (list of control rows / ghost rows)
 *   - stage: current|target|simulation (label only; does not change math)
 *   - dimension: L|I|likelihood|impact|both (default both)
 *   - allow_zero_control_id: bool (simulation/P7 ghost rows)
 *
 * @param array<string, mixed> $input
 * @return array{
 *   CE: float,
 *   CE_L: float,
 *   CE_I: float,
 *   meta: array<string, mixed>,
 *   explanation: array<int, array<string, mixed>>,
 *   explanation_L: array<int, array<string, mixed>>,
 *   explanation_I: array<int, array<string, mixed>>
 * }
 */
function compute_ce_pipeline(array $input): array
{
    ce_pipeline_assert_mode_locked();

    $controls = isset($input['controls']) && is_array($input['controls'])
        ? array_values($input['controls'])
        : [];
    $stage = ce_pipeline_normalize_stage((string) ($input['stage'] ?? CE_PIPELINE_STAGE_CURRENT));
    $dimension = ce_pipeline_normalize_dimension((string) ($input['dimension'] ?? 'both'));
    $allow_zero_id = !empty($input['allow_zero_control_id'])
        || $stage === CE_PIPELINE_STAGE_SIMULATION;

    $axis_l = null;
    $axis_i = null;

    if ($dimension === 'both' || $dimension === 'likelihood') {
        $axis_l = ce_pipeline_aggregate_axis($controls, 'likelihood', $allow_zero_id, $stage);
    }
    if ($dimension === 'both' || $dimension === 'impact') {
        $axis_i = ce_pipeline_aggregate_axis($controls, 'impact', $allow_zero_id, $stage);
    }

    $ce_l = $axis_l !== null ? (float) $axis_l['CE'] : 0.0;
    $ce_i = $axis_i !== null ? (float) $axis_i['CE'] : 0.0;
    $ce = ce_pipeline_clamp(1.0 - (1.0 - $ce_l) * (1.0 - $ce_i));

    $explanation_l = $axis_l['explanation'] ?? [];
    $explanation_i = $axis_i['explanation'] ?? [];
    $explanation = $dimension === 'impact'
        ? $explanation_i
        : ($dimension === 'likelihood' ? $explanation_l : ce_pipeline_merge_explanations($explanation_l, $explanation_i, $stage));

    $explanation = ce_pipeline_stamp_stage_fields($explanation, $stage);

    $controls_used = max(
        (int) ($axis_l['controls_used'] ?? 0),
        (int) ($axis_i['controls_used'] ?? 0)
    );
    $pipeline_hash = ce_pipeline_hash($controls, $stage);

    return [
        'CE' => round($ce, 4),
        'CE_L' => round($ce_l, 4),
        'CE_I' => round($ce_i, 4),
        'meta' => [
            'stage' => $stage,
            'controls_used' => $controls_used,
            'aggregation_method' => CE_PIPELINE_AGGREGATION,
            'ce_pipeline_version' => CE_PIPELINE_VERSION,
            'ce_pipeline_mode' => CE_PIPELINE_MODE,
            'ce_pipeline_hash' => $pipeline_hash,
            'uses_de' => false,
            'dimension' => $dimension,
        ],
        'explanation' => $explanation,
        'explanation_L' => ce_pipeline_stamp_stage_fields($explanation_l, $stage),
        'explanation_I' => ce_pipeline_stamp_stage_fields($explanation_i, $stage),
    ];
}

/**
 * Alias with ce_ prefix for include-style call sites.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function ce_compute_ce_pipeline(array $input): array
{
    return compute_ce_pipeline($input);
}

/**
 * Convenience: Current CE from current OCE rows.
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @return array<string, mixed>
 */
function compute_ce_pipeline_current(array $current_controls): array
{
    return compute_ce_pipeline([
        'controls' => $current_controls,
        'stage' => CE_PIPELINE_STAGE_CURRENT,
        'dimension' => 'both',
    ]);
}

/**
 * Convenience: Target CE from planned OCE rows.
 *
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array<string, mixed>
 */
function compute_ce_pipeline_target(array $planned_controls): array
{
    return compute_ce_pipeline([
        'controls' => $planned_controls,
        'stage' => CE_PIPELINE_STAGE_TARGET,
        'dimension' => 'both',
    ]);
}

/**
 * Convenience: simulation/ghost CE (same math; may include zero control_id rows).
 *
 * @param array<int, array<string, mixed>> $simulated_controls
 * @return array<string, mixed>
 */
function compute_ce_pipeline_simulation(array $simulated_controls): array
{
    return compute_ce_pipeline([
        'controls' => $simulated_controls,
        'stage' => CE_PIPELINE_STAGE_SIMULATION,
        'dimension' => 'both',
        'allow_zero_control_id' => true,
    ]);
}

/**
 * Merge Current + Planned OCE for Target Residual (future posture on treatment-controls).
 * Same control_id: planned overrides current, except when the planned effectiveness is
 * weaker and the non-degradation policy is active (default). In that case the current
 * per-axis effectiveness is kept so Target can never regress below Current.
 * Empty planned → [] (pipeline mirrors Current).
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array<int, array<string, mixed>>
 */
function ce_merge_controls_for_target_future_state(array $current_controls, array $planned_controls): array
{
    $has_planned = false;
    foreach ($planned_controls as $row) {
        if (is_array($row) && (int) ($row['control_id'] ?? 0) > 0) {
            $has_planned = true;
            break;
        }
    }
    if (!$has_planned) {
        return [];
    }

    $by_id = [];
    foreach ($current_controls as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $by_id[$cid] = $row;
        }
    }
    foreach ($planned_controls as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            if (isset($by_id[$cid]) && is_array($by_id[$cid])) {
                $row = ce_pipeline_target_row_apply_non_degradation($by_id[$cid], $row);
            }
            $by_id[$cid] = $row;
        }
    }

    return array_values($by_id);
}

/**
 * Preserve the Current per-axis effectiveness when a Planned row for the same control
 * is weaker and target degradation is not allowed. Planned values win when stronger.
 *
 * @param array<string, mixed> $current_row
 * @param array<string, mixed> $planned_row
 * @return array<string, mixed>
 */
function ce_pipeline_target_row_apply_non_degradation(array $current_row, array $planned_row): array
{
    if (!function_exists('ce_target_degradation_allowed')) {
        require_once __DIR__ . '/ce_target_policy.php';
    }
    if (ce_target_degradation_allowed()) {
        return $planned_row;
    }

    $axis_fields = [
        'likelihood' => ['effectiveness_likelihood', 'ce_likelihood', 'effectiveness_L'],
        'impact' => ['effectiveness_impact', 'ce_impact', 'effectiveness_I'],
    ];

    foreach ($axis_fields as $axis => $fields) {
        $plan_value = null;
        foreach ($fields as $field) {
            if (isset($planned_row[$field]) && $planned_row[$field] !== '') {
                $plan_value = (float) $planned_row[$field];
                break;
            }
        }
        if ($plan_value === null) {
            continue;
        }

        $current_value = null;
        foreach ($fields as $field) {
            if (isset($current_row[$field]) && $current_row[$field] !== '') {
                $current_value = (float) $current_row[$field];
                break;
            }
        }
        if ($current_value === null) {
            continue;
        }

        if ($plan_value + 1e-9 < $current_value) {
            $planned_row['effectiveness_' . $axis] = $current_value;
            $planned_row['ce_' . $axis] = $current_value;
            $planned_row['ce_non_degradation_ignored'] = true;
            $planned_row['ce_ignored_weaker_' . $axis] = true;
        }
    }

    return $planned_row;
}

/**
 * Unified current+target package for API / scoring.
 *
 * Current CE = current OCE only.
 * Target CE = future posture (current∪planned); mirrors Current when planned is empty.
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array{
 *   current: array{CE_L: float, CE_I: float, CE: float, explanation: array},
 *   target: array{CE_L: float, CE_I: float, CE: float, explanation: array},
 *   CE_L_current: float,
 *   CE_I_current: float,
 *   CE_L_target: float,
 *   CE_I_target: float,
 *   meta: array<string, mixed>
 * }
 */
function compute_ce_pipeline_stages(array $current_controls, array $planned_controls): array
{
    ce_pipeline_assert_mode_locked();

    $current = compute_ce_pipeline_current($current_controls);
    $planned_rows = 0;
    foreach ($planned_controls as $row) {
        if (is_array($row) && (int) ($row['control_id'] ?? 0) > 0) {
            $planned_rows++;
        }
    }
    $target_controls = ce_merge_controls_for_target_future_state($current_controls, $planned_controls);
    if ($planned_rows === 0) {
        $target = $current;
        $target['meta'] = array_merge((array) ($target['meta'] ?? []), [
            'stage' => CE_PIPELINE_STAGE_TARGET,
            'mirrored_from' => 'current_no_planned',
        ]);
        $target['explanation'] = ce_pipeline_stamp_stage_fields(
            (array) ($target['explanation'] ?? []),
            CE_PIPELINE_STAGE_TARGET
        );
    } else {
        $target = compute_ce_pipeline_target($target_controls);
        $target['meta'] = array_merge((array) ($target['meta'] ?? []), [
            'future_state_controls' => count($target_controls),
            'planned_only_count' => $planned_rows,
            'includes_current_baseline' => count($target_controls) > $planned_rows,
        ]);
    }

    $current_expl = ce_pipeline_attach_ai_fields(
        (array) ($current['explanation'] ?? []),
        [],
        CE_PIPELINE_STAGE_CURRENT
    );
    $target_expl = ce_pipeline_attach_ai_fields(
        (array) ($target['explanation'] ?? []),
        (array) ($current['explanation'] ?? []),
        CE_PIPELINE_STAGE_TARGET
    );

    return [
        'current' => [
            'CE_L' => (float) $current['CE_L'],
            'CE_I' => (float) $current['CE_I'],
            'CE' => (float) $current['CE'],
            'explanation' => $current_expl,
        ],
        'target' => [
            'CE_L' => (float) $target['CE_L'],
            'CE_I' => (float) $target['CE_I'],
            'CE' => (float) $target['CE'],
            'explanation' => $target_expl,
        ],
        'CE_L_current' => (float) $current['CE_L'],
        'CE_I_current' => (float) $current['CE_I'],
        'CE_L_target' => (float) $target['CE_L'],
        'CE_I_target' => (float) $target['CE_I'],
        'meta' => [
            'ce_pipeline_version' => CE_PIPELINE_VERSION,
            'ce_pipeline_mode' => CE_PIPELINE_MODE,
            'aggregation_method' => CE_PIPELINE_AGGREGATION,
            'uses_de' => false,
            'planned_empty_mirrors_current' => $planned_rows === 0,
            'target_future_state' => $planned_rows > 0,
            'ce_pipeline_hash_current' => (string) ($current['meta']['ce_pipeline_hash'] ?? ''),
            'ce_pipeline_hash_target' => (string) ($target['meta']['ce_pipeline_hash'] ?? ce_pipeline_hash($target_controls, CE_PIPELINE_STAGE_TARGET)),
        ],
    ];
}

/**
 * Axis-only pipeline scalar (for ce_compute_ce adapters).
 *
 * @param array<int, array<string, mixed>> $controls
 */
function compute_ce_pipeline_axis(array $controls, string $dimension, bool $allow_zero_control_id = false): float
{
    ce_pipeline_assert_mode_locked();
    $axis = ce_pipeline_aggregate_axis(
        $controls,
        ce_pipeline_normalize_dimension($dimension) === 'impact' ? 'impact' : 'likelihood',
        $allow_zero_control_id,
        CE_PIPELINE_STAGE_CURRENT
    );

    return (float) $axis['CE'];
}

/**
 * @param array<int, array<string, mixed>> $controls
 * @return array{CE: float, controls_used: int, explanation: array<int, array<string, mixed>>}
 */
function ce_pipeline_aggregate_axis(
    array $controls,
    string $dimension,
    bool $allow_zero_control_id,
    string $stage = CE_PIPELINE_STAGE_CURRENT
): array {
    if (!function_exists('ce_sanitize_ce_i')) {
        require_once __DIR__ . '/ce_scale.php';
    }
    if (!function_exists('ce_aggregate_product_safeguarded')) {
        require_once __DIR__ . '/ce_aggregation_safeguards.php';
    }

    $entries = [];
    $rows_meta = [];

    foreach ($controls as $idx => $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0 && !$allow_zero_control_id) {
            if (!isset($row['ce_l_suggested']) && !isset($row['ce_i_suggested']) && empty($row['is_ghost'])) {
                continue;
            }
        }
        // Strict order: raw → sanitize → normalize → (safeguards: ρ → dampen → Π → cap)
        $oce_raw = ce_pipeline_row_oce($row, $dimension);
        $mapped = ce_sanitize_ce_i($oce_raw);
        $control_id = $cid > 0 ? $cid : (int) ($idx + 1);
        $entries[] = [
            'control_id' => $control_id,
            'CE_i_input' => $mapped['CE_i_input'],
            'CE_i_normalized' => (float) $mapped['CE_i_normalized'],
        ];
        $rows_meta[] = [
            'control_id' => $control_id,
            'effectiveness' => (float) $mapped['CE_i_normalized'],
            'effectiveness_input' => $mapped['CE_i_input'],
            'effectiveness_label' => $mapped['CE_i_label'],
            'name' => (string) ($row['short_name'] ?? $row['title'] ?? $row['name'] ?? ''),
            'type' => !empty($row['is_ghost']) || isset($row['ce_l_suggested']) || isset($row['ce_i_suggested'])
                ? 'ghost'
                : 'control',
        ];
    }

    if ($entries === []) {
        return [
            'CE' => 0.0,
            'controls_used' => 0,
            'explanation' => [],
            'CE_total_raw' => 0.0,
            'CE_total_capped' => 0.0,
            'applied_controls_count' => 0,
            'correlation_factor' => (float) ce_aggregation_safeguards_config()['CORRELATION_FACTOR'],
            'dampening_applied' => false,
        ];
    }

    // Jump already logged in ce_sanitize_ce_i — skip duplicate in safeguards.
    $agg = ce_aggregate_product_safeguarded($entries, ['skip_bucket_jump_log' => true]);
    $fractions = $agg['effective_fractions'];
    // Align explanation rows with dampening order (details are sorted desc).
    $meta_by_id = [];
    foreach ($rows_meta as $meta) {
        $meta_by_id[(int) $meta['control_id']] = $meta;
    }
    $ordered_meta = [];
    foreach ($agg['details'] as $detail) {
        $cid = (int) $detail['control_id'];
        $meta = $meta_by_id[$cid] ?? [
            'control_id' => $cid,
            'effectiveness' => (float) $detail['CE_i_normalized'],
            'name' => '',
            'type' => 'control',
        ];
        $meta['effectiveness'] = (float) $detail['CE_i_effective'];
        $meta['CE_i_normalized'] = (float) $detail['CE_i_normalized'];
        $meta['CE_i_adjusted'] = (float) $detail['CE_i_adjusted'];
        $meta['dampen_weight'] = (float) $detail['weight'];
        $ordered_meta[] = $meta;
    }

    $ce = ce_pipeline_finalize((float) $agg['CE_total']);
    $explanation = ce_pipeline_build_explanation($ordered_meta, $fractions, $ce, $dimension, $stage);

    return [
        'CE' => $ce,
        'controls_used' => (int) $agg['applied_controls_count'],
        'explanation' => $explanation,
        'CE_total_raw' => (float) $agg['CE_total_raw'],
        'CE_total_capped' => (float) $agg['CE_total_capped'],
        'applied_controls_count' => (int) $agg['applied_controls_count'],
        'correlation_factor' => (float) $agg['correlation_factor'],
        'dampening_applied' => (bool) $agg['dampening_applied'],
    ];
}

/**
 * Per-control OCE fraction — DE ignored.
 *
 * @param array<string, mixed> $row
 */
function ce_pipeline_row_oce(array $row, string $dimension): float
{
    $dim = ($dimension === 'impact' || $dimension === 'i' || $dimension === 'I')
        ? 'impact'
        : 'likelihood';

    if (isset($row['ce_l_suggested']) || isset($row['ce_i_suggested'])) {
        if (!function_exists('ce_compute_ce_p7_row_fraction')) {
            require_once __DIR__ . '/ce_compute_ce.php';
        }

        return max(0.0, min(1.0, (float) ce_compute_ce_p7_row_fraction($row, $dim)));
    }

    if (!function_exists('ce_row_control_effectiveness_likelihood')) {
        require_once __DIR__ . '/ce_likelihood_impact.php';
    }

    $raw = $dim === 'impact'
        ? (float) ce_row_control_effectiveness_impact($row)
        : (float) ce_row_control_effectiveness_likelihood($row);
    $raw = max(0.0, min(1.0, $raw));

    if (function_exists('ce_row_effective_fraction')) {
        // Confidence multiplier only — DE never applied (Phase 2C / Phase 4).
        return max(0.0, min(1.0, (float) ce_row_effective_fraction($raw, $row)));
    }

    if (isset($row['ce_confidence']) && $row['ce_confidence'] !== null && $row['ce_confidence'] !== '') {
        $raw *= max(0.0, min(1.0, (float) $row['ce_confidence']));
    }

    return max(0.0, min(1.0, $raw));
}

/**
 * @param array<int, array<string, mixed>> $rows_meta
 * @param array<int, float> $fractions
 * @return array<int, array<string, mixed>>
 */
function ce_pipeline_build_explanation(
    array $rows_meta,
    array $fractions,
    float $ce_total,
    string $dimension,
    string $stage = CE_PIPELINE_STAGE_CURRENT
): array {
    $n = count($fractions);
    if ($n === 0) {
        return [];
    }

    $product_all = 1.0;
    foreach ($fractions as $f) {
        $product_all *= (1.0 - $f);
    }

    $raw_contrib = [];
    foreach ($fractions as $i => $f) {
        if ($f <= 0.0) {
            $raw_contrib[$i] = 0.0;
            continue;
        }
        $survival = 1.0 - $f;
        if ($survival < 1e-9) {
            $raw_contrib[$i] = $ce_total;
            continue;
        }
        $raw_contrib[$i] = $f * ($product_all / $survival);
    }

    $sum = array_sum($raw_contrib);
    $out = [];
    foreach ($rows_meta as $i => $meta) {
        $contrib = $sum > 1e-12
            ? ($raw_contrib[$i] / $sum) * $ce_total
            : 0.0;
        $effectiveness = (float) ($meta['effectiveness'] ?? 0);
        $out[] = [
            'control_id' => (int) ($meta['control_id'] ?? 0),
            'name' => (string) ($meta['name'] ?? ''),
            'effectiveness' => round($effectiveness, 4),
            'contribution' => round($contrib, 4),
            'delta_contribution' => 0.0,
            'stage' => $stage,
            'reason_code' => ce_pipeline_reason_code($effectiveness, $contrib, 0.0, false),
            'type' => (string) ($meta['type'] ?? 'control'),
            'dimension' => $dimension,
        ];
    }

    usort($out, static function (array $a, array $b): int {
        $cmp = ($b['contribution'] <=> $a['contribution']);
        if ($cmp !== 0) {
            return $cmp;
        }

        return ((int) $a['control_id'] <=> (int) $b['control_id']);
    });

    $rank = 1;
    foreach ($out as &$row) {
        $row['rank'] = $rank++;
    }
    unset($row);

    return $out;
}

/**
 * @param array<int, array<string, mixed>> $expl_l
 * @param array<int, array<string, mixed>> $expl_i
 * @return array<int, array<string, mixed>>
 */
function ce_pipeline_merge_explanations(
    array $expl_l,
    array $expl_i,
    string $stage = CE_PIPELINE_STAGE_CURRENT
): array {
    $by_id = [];
    foreach ($expl_l as $row) {
        $id = (int) ($row['control_id'] ?? 0);
        $key = $id > 0 ? 'c' . $id : 'l' . count($by_id);
        $by_id[$key] = [
            'control_id' => $id,
            'name' => (string) ($row['name'] ?? ''),
            'effectiveness' => (float) ($row['effectiveness'] ?? 0),
            'contribution' => (float) ($row['contribution'] ?? 0),
            'contribution_L' => (float) ($row['contribution'] ?? 0),
            'contribution_I' => 0.0,
            'delta_contribution' => 0.0,
            'stage' => $stage,
            'reason_code' => (string) ($row['reason_code'] ?? CE_PIPELINE_REASON_HIGH_IMPACT),
            'type' => (string) ($row['type'] ?? 'control'),
        ];
    }
    foreach ($expl_i as $row) {
        $id = (int) ($row['control_id'] ?? 0);
        $key = $id > 0 ? 'c' . $id : 'i' . count($by_id);
        if (!isset($by_id[$key])) {
            $by_id[$key] = [
                'control_id' => $id,
                'name' => (string) ($row['name'] ?? ''),
                'effectiveness' => (float) ($row['effectiveness'] ?? 0),
                'contribution' => 0.0,
                'contribution_L' => 0.0,
                'contribution_I' => 0.0,
                'delta_contribution' => 0.0,
                'stage' => $stage,
                'reason_code' => (string) ($row['reason_code'] ?? CE_PIPELINE_REASON_HIGH_IMPACT),
                'type' => (string) ($row['type'] ?? 'control'),
            ];
        }
        $by_id[$key]['contribution_I'] = (float) ($row['contribution'] ?? 0);
        $by_id[$key]['contribution'] = max(
            (float) $by_id[$key]['contribution_L'],
            (float) $by_id[$key]['contribution_I']
        );
        if ((string) ($by_id[$key]['name'] ?? '') === '') {
            $by_id[$key]['name'] = (string) ($row['name'] ?? '');
        }
        $eff = (float) ($row['effectiveness'] ?? 0);
        if ($eff > (float) $by_id[$key]['effectiveness']) {
            $by_id[$key]['effectiveness'] = $eff;
        }
    }

    $out = array_values($by_id);
    usort($out, static function (array $a, array $b): int {
        return ($b['contribution'] <=> $a['contribution']) ?: ((int) $a['control_id'] <=> (int) $b['control_id']);
    });
    $rank = 1;
    foreach ($out as &$row) {
        $row['contribution'] = round((float) $row['contribution'], 4);
        $row['contribution_L'] = round((float) $row['contribution_L'], 4);
        $row['contribution_I'] = round((float) $row['contribution_I'], 4);
        $row['effectiveness'] = round((float) $row['effectiveness'], 4);
        $row['delta_contribution'] = round((float) ($row['delta_contribution'] ?? 0), 4);
        $row['stage'] = $stage;
        $row['reason_code'] = ce_pipeline_reason_code(
            (float) $row['effectiveness'],
            (float) $row['contribution'],
            (float) $row['delta_contribution'],
            false
        );
        $row['rank'] = $rank++;
    }
    unset($row);

    return $out;
}

function ce_pipeline_normalize_stage(string $stage): string
{
    $s = strtolower(trim($stage));
    if (in_array($s, [CE_PIPELINE_STAGE_TARGET, 'planned', 'residual'], true)) {
        return CE_PIPELINE_STAGE_TARGET;
    }
    if (in_array($s, [CE_PIPELINE_STAGE_SIMULATION, 'sim', 'ghost', 'scenario'], true)) {
        return CE_PIPELINE_STAGE_SIMULATION;
    }

    return CE_PIPELINE_STAGE_CURRENT;
}

function ce_pipeline_normalize_dimension(string $dimension): string
{
    $d = strtolower(trim($dimension));
    if (in_array($d, ['i', 'impact'], true)) {
        return 'impact';
    }
    if (in_array($d, ['l', 'likelihood', 'likelihood_only'], true)) {
        return 'likelihood';
    }

    return 'both';
}

function ce_pipeline_clamp(float $ce): float
{
    if (!is_finite($ce)) {
        return 0.0;
    }

    return max(0.0, min(1.0, $ce));
}

function ce_pipeline_max_fraction(): float
{
    $max_fraction = 0.90;
    if (defined('CE_COMPUTE_CE_MAX')) {
        $max_fraction = (float) CE_COMPUTE_CE_MAX;
    }
    if (function_exists('get_setting')) {
        $org = get_setting('ce_max_fraction');
        if ($org !== '' && $org !== null && is_numeric($org)) {
            $max_fraction = max(0.0, min(1.0, (float) $org));
        }
        // Align with V2 org override when present.
        $v2 = get_setting('risk_scoring_v2_ce_max_fraction');
        if ($v2 !== '' && $v2 !== null && $v2 !== false && is_numeric($v2)) {
            $max_fraction = max(0.0, min(1.0, (float) $v2));
        }
    }

    return $max_fraction;
}

function ce_pipeline_finalize(float $ce): float
{
    $ce = ce_pipeline_clamp($ce);
    $ce = min(ce_pipeline_max_fraction(), $ce);

    return round($ce, 4);
}

/**
 * Attach pipeline block onto a get_risk_scores()-shaped payload.
 *
 * @param array<string, mixed> $scores
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array<string, mixed>
 */
function ce_pipeline_enrich_scores_payload(array $scores, array $current_controls, array $planned_controls): array
{
    $pkg = compute_ce_pipeline_stages($current_controls, $planned_controls);

    $scores['ce_pipeline'] = $pkg;
    $scores['CE_L_current'] = $pkg['CE_L_current'];
    $scores['CE_I_current'] = $pkg['CE_I_current'];
    $scores['CE_L_target'] = $pkg['CE_L_target'];
    $scores['CE_I_target'] = $pkg['CE_I_target'];
    $scores['policy'] = array_merge((array) ($scores['policy'] ?? []), [
        'ce_pipeline_version' => CE_PIPELINE_VERSION,
        'ce_pipeline_mode' => CE_PIPELINE_MODE,
        'aggregation_method' => CE_PIPELINE_AGGREGATION,
        'uses_de' => false,
    ]);

    if (isset($scores['current']) && is_array($scores['current'])) {
        $scores['current']['explanation'] = $pkg['current']['explanation'];
    }
    if (isset($scores['target']) && is_array($scores['target'])) {
        $scores['target']['explanation'] = $pkg['target']['explanation'];
    }

    return ce_pipeline_guard_scores($scores);
}

/**
 * Immutable governance lock — CE_PIPELINE_MODE cannot be overridden.
 */
function ce_pipeline_assert_mode_locked(): void
{
    // Refuse any attempt to re-enable retired multi-mode engines.
    if (!empty($GLOBALS['ce_allow_legacy_ce_modes'])) {
        unset($GLOBALS['ce_allow_legacy_ce_modes']);
        throw new LogicException(
            'Deprecated CE engine — Phase 4 only. Legacy flag ce_allow_legacy_ce_modes is permanently disabled.'
        );
    }
    if (CE_PIPELINE_MODE !== CE_PIPELINE_VERSION || CE_PIPELINE_MODE !== 'phase4_unified') {
        throw new LogicException('CE pipeline mode mismatch — expected phase4_unified.');
    }
}

/**
 * Assert scores / adapter payload is on the Phase 4 pipeline.
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function ce_pipeline_guard_scores(array $scores): array
{
    ce_pipeline_assert_mode_locked();
    $version = (string) ($scores['policy']['ce_pipeline_version']
        ?? $scores['ce_pipeline']['meta']['ce_pipeline_version']
        ?? $scores['ce_pipeline_version']
        ?? '');
    if ($version === '') {
        $scores['policy'] = array_merge((array) ($scores['policy'] ?? []), [
            'ce_pipeline_version' => CE_PIPELINE_VERSION,
            'ce_pipeline_mode' => CE_PIPELINE_MODE,
        ]);
        $version = CE_PIPELINE_VERSION;
    }
    if ($version !== CE_PIPELINE_VERSION) {
        throw new LogicException(
            'CE pipeline version mismatch: expected ' . CE_PIPELINE_VERSION . ', got "' . $version . '".'
        );
    }

    return $scores;
}

/**
 * Throw when a retired Phase-2/3 CE path is invoked. No opt-out flag.
 */
function ce_pipeline_reject_legacy_path(string $path): void
{
    throw new LogicException(
        'Deprecated CE engine — Phase 4 only. Legacy path "' . $path . '" is disabled. Use compute_ce_pipeline().'
    );
}

/**
 * @deprecated Always false — kept only so accidental callers compile; do not use.
 */
function ce_pipeline_legacy_modes_allowed(): bool
{
    return false;
}

/**
 * Deterministic hash of control OCE inputs + aggregation method (drift detection).
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_pipeline_hash(array $controls, string $stage): string
{
    $rows = [];
    foreach ($controls as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0 && empty($row['is_ghost']) && !isset($row['ce_l_suggested']) && !isset($row['ce_i_suggested'])) {
            continue;
        }
        $rows[] = [
            'id' => $cid,
            'l' => round(ce_pipeline_row_oce($row, 'likelihood'), 6),
            'i' => round(ce_pipeline_row_oce($row, 'impact'), 6),
        ];
    }
    usort($rows, static function (array $a, array $b): int {
        return ($a['id'] <=> $b['id']) ?: (strcmp(json_encode($a), json_encode($b)));
    });
    $payload = json_encode([
        'stage' => $stage,
        'agg' => CE_PIPELINE_AGGREGATION,
        'ver' => CE_PIPELINE_VERSION,
        'rows' => $rows,
    ], JSON_UNESCAPED_SLASHES);

    return substr(hash('sha256', (string) $payload), 0, 16);
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function ce_pipeline_stamp_stage_fields(array $rows, string $stage): array
{
    foreach ($rows as &$row) {
        $row['stage'] = $stage;
        if (!isset($row['delta_contribution'])) {
            $row['delta_contribution'] = 0.0;
        }
        if (!isset($row['reason_code'])) {
            $row['reason_code'] = ce_pipeline_reason_code(
                (float) ($row['effectiveness'] ?? 0),
                (float) ($row['contribution'] ?? 0),
                (float) ($row['delta_contribution'] ?? 0),
                false
            );
        }
    }
    unset($row);

    return $rows;
}

/**
 * Attach AI-ready delta_contribution + reason_code (target vs current baseline).
 *
 * @param array<int, array<string, mixed>> $rows
 * @param array<int, array<string, mixed>> $baseline_rows
 * @return array<int, array<string, mixed>>
 */
function ce_pipeline_attach_ai_fields(array $rows, array $baseline_rows, string $stage): array
{
    $base = [];
    foreach ($baseline_rows as $b) {
        $id = (int) ($b['control_id'] ?? 0);
        if ($id > 0) {
            $base[$id] = (float) ($b['contribution'] ?? 0);
        }
    }

    $out = [];
    foreach ($rows as $row) {
        $id = (int) ($row['control_id'] ?? 0);
        $contrib = (float) ($row['contribution'] ?? 0);
        $eff = (float) ($row['effectiveness'] ?? 0);
        $missing = ($stage === CE_PIPELINE_STAGE_TARGET && $id > 0 && !array_key_exists($id, $base));
        // Current stage: absolute contribution only (no baseline delta).
        // Target/simulation: delta vs Current explanation contribution.
        $delta = ($stage === CE_PIPELINE_STAGE_CURRENT)
            ? 0.0
            : ($contrib - ($base[$id] ?? 0.0));
        $row['stage'] = $stage;
        $row['delta_contribution'] = round($delta, 4);
        $row['reason_code'] = ce_pipeline_reason_code($eff, $contrib, $delta, $missing);
        $out[] = $row;
    }

    usort($out, static function (array $a, array $b) use ($stage): int {
        if ($stage === CE_PIPELINE_STAGE_TARGET) {
            $cmp = (abs((float) $b['delta_contribution']) <=> abs((float) $a['delta_contribution']));
            if ($cmp !== 0) {
                return $cmp;
            }
        }
        $cmp = ((float) $b['contribution'] <=> (float) $a['contribution']);
        if ($cmp !== 0) {
            return $cmp;
        }

        return ((int) $a['control_id'] <=> (int) $b['control_id']);
    });

    $rank = 1;
    foreach ($out as &$row) {
        $row['rank'] = $rank++;
    }
    unset($row);

    return $out;
}

function ce_pipeline_reason_code(
    float $effectiveness,
    float $contribution,
    float $delta_contribution,
    bool $missing_from_baseline
): string {
    if ($missing_from_baseline && $contribution > 1e-9) {
        return CE_PIPELINE_REASON_MISSING_CONTROL;
    }
    if ($delta_contribution > 0.02) {
        return CE_PIPELINE_REASON_IMPROVEMENT;
    }
    if ($effectiveness > 0.0 && $effectiveness < 0.3) {
        return CE_PIPELINE_REASON_LOW_EFFECTIVENESS;
    }
    if ($contribution >= 0.1 || $effectiveness >= 0.5) {
        return CE_PIPELINE_REASON_HIGH_IMPACT;
    }
    if ($effectiveness < 0.3) {
        return CE_PIPELINE_REASON_LOW_EFFECTIVENESS;
    }

    return CE_PIPELINE_REASON_HIGH_IMPACT;
}

/**
 * Top-N drivers from a pipeline stages package (for UI / AI).
 *
 * @param array<string, mixed> $stages
 * @return array<int, array<string, mixed>>
 */
function ce_pipeline_top_drivers(array $stages, string $stage = CE_PIPELINE_STAGE_TARGET, int $limit = 3): array
{
    $expl = (array) (($stages[$stage]['explanation'] ?? []) ?: []);
    return array_slice($expl, 0, max(0, $limit));
}
