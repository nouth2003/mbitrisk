<?php

declare(strict_types=1);

/**
 * P-Core — CE computation adapter (Phase 4 Hardening).
 *
 * Residual CE always routes through compute_ce_pipeline_axis().
 * Modes union / incremental are permanently rejected (no runtime toggle).
 */

const CE_COMPUTE_CE_MAX = 0.90;
const CE_POLICY_INCREMENTAL_TOLERANCE = 0.01;

const CE_COMPUTE_MODE_PRODUCT = 'product';
const CE_COMPUTE_MODE_OVERLAP = 'overlap';
const CE_COMPUTE_MODE_UNION = 'union';
const CE_COMPUTE_MODE_INCREMENTAL = 'incremental';
const CE_COMPUTE_MODE_P7_PROJECTION = 'p7_projection';

const CE_COMPUTE_CONTEXT_SIMULATION = 'simulation';
const CE_COMPUTE_CONTEXT_ACTUAL = 'actual';

/** Product marginal decomposition — dominant-control guard (1 − ce_i). */
const CE_PRODUCT_DOMINANT_EPS = 1e-9;
/** Normalized contribution sum tolerance vs ce_total. */
const CE_PRODUCT_NORM_EPS = 1e-6;

/**
 * @deprecated Phase 2C SEMANTIC LOCK. The former complementary model
 *   CE = 1 - (1 - DE) * (1 - OCE) has been RETIRED. There is exactly one CE
 *   definition: CE is the stored effectiveness value directly, and Design
 *   Effectiveness NEVER modifies it. This function is retained only for
 *   signature compatibility and now returns the effectiveness value unchanged
 *   (DE ignored). No caller should reintroduce a DE combination.
 *
 * @return array{likelihood: float, impact: float}
 */
function ce_compute_control_effectiveness(float $DE, float $OCE_L, float $OCE_I): array
{
    unset($DE);

    return [
        'likelihood' => max(0.0, min(1.0, (float) $OCE_L)),
        'impact' => max(0.0, min(1.0, (float) $OCE_I)),
    ];
}

/**
 * @param array<int, array<string, mixed>> $controls
 * @param array<string, mixed> $options
 * @return float|array<string, mixed>
 */
function ce_compute_ce(array $controls, string $dimension, array $options = [])
{
    $dim = ce_compute_ce_normalize_dimension($dimension);
    ce_compute_ce_validate_controls($controls);

    $context = (string) ($options['context'] ?? CE_COMPUTE_CONTEXT_ACTUAL);
    $requested_mode = (string) ($options['mode'] ?? CE_COMPUTE_MODE_PRODUCT);
    $mode = $context === CE_COMPUTE_CONTEXT_SIMULATION
        ? CE_COMPUTE_MODE_PRODUCT
        : $requested_mode;

    if ($mode === CE_COMPUTE_MODE_OVERLAP) {
        if (!function_exists('risk_calculation_should_defer_score_sort_to_php')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        if (risk_calculation_should_defer_score_sort_to_php()) {
            $mode = CE_COMPUTE_MODE_PRODUCT;
        }
    }

    $trace = !empty($options['trace']);
    $log = !empty($options['log']);

    $raw = ce_compute_ce_route($controls, $dim, $mode, $options);
    $policy = ce_policy_finalize_meta($raw, $options);
    $value = (float) $policy['value'];

    $incremental_check = null;
    if ($mode === CE_COMPUTE_MODE_INCREMENTAL) {
        $incremental_check = ce_policy_check_incremental_consistency(
            $controls,
            $dim,
            $options,
            $value
        );
        if (!empty($options['assert_incremental']) && empty($incremental_check['ok'])) {
            throw new InvalidArgumentException(
                'ce_compute_ce: incremental consistency check failed: '
                . (string) ($incremental_check['message'] ?? '')
            );
        }
    }

    if ($log) {
        ce_policy_log_compute($dim, $mode, $context, $raw, $policy, $options);
    }

    if ($trace) {
        return [
            'value' => $value,
            'mode' => $mode,
            'requested_mode' => $requested_mode,
            'context' => $context,
            'controls_count' => ce_compute_ce_count_usable_controls($controls, $mode),
            'controls_used' => ce_compute_ce_count_usable_controls($controls, $mode),
            'source' => $mode,
            'contributions' => ce_compute_ce_build_contributions($controls, $dim, $mode),
            'clamp_applied' => (bool) ($policy['clamp_applied'] ?? false),
            'ce_before_policy' => (float) ($policy['ce_before'] ?? $raw),
            'incremental_consistency' => $incremental_check,
        ];
    }

    return $value;
}

/**
 * Policy finalization — clamp, normalize, round, optional org override.
 */
function ce_policy_finalize(float $ce, array $options = []): float
{
    return (float) ce_policy_finalize_meta($ce, $options)['value'];
}

/**
 * @return array{value: float, ce_before: float, clamp_applied: bool}
 */
function ce_policy_finalize_meta(float $ce, array $options = []): array
{
    if (!is_finite($ce)) {
        throw new InvalidArgumentException('ce_policy_finalize: result is not finite.');
    }

    $ce_before = $ce;
    $ce = max(0.0, min(1.0, $ce));

    $max_fraction = CE_COMPUTE_CE_MAX;
    if (function_exists('get_setting')) {
        $org_max = get_setting('ce_max_fraction');
        if ($org_max !== '' && is_numeric($org_max)) {
            $max_fraction = max(0.0, min(1.0, (float) $org_max));
        }
    }
    if (isset($options['max_fraction']) && is_numeric($options['max_fraction'])) {
        $max_fraction = max(0.0, min(1.0, (float) $options['max_fraction']));
    }

    $clamp_applied = $ce > $max_fraction + 1e-9;
    $ce = min($max_fraction, $ce);

    return [
        'value' => round($ce, 4),
        'ce_before' => round($ce_before, 4),
        'clamp_applied' => $clamp_applied,
    ];
}

/**
 * CE_incremental + CE_current ≈ CE_product(current ∪ planned).
 *
 * @param array<int, array<string, mixed>> $planned_controls
 * @param array<string, mixed> $options
 * @return array{ok: bool, expected: float, actual: float, delta: float, message: string}
 */
function ce_policy_check_incremental_consistency(
    array $planned_controls,
    string $dimension,
    array $options,
    float $incremental_final
): array {
    $current = (array) ($options['current_controls'] ?? []);
    $ce_current = isset($options['ce_current'])
        ? (float) $options['ce_current']
        : null;

    if ($ce_current === null && $current !== []) {
        $ce_current = (float) ce_compute_ce_route($current, $dimension, CE_COMPUTE_MODE_PRODUCT, $options);
        $ce_current = (float) ce_policy_finalize_meta($ce_current, $options)['value'];
    }
    if ($ce_current === null) {
        $ce_current = 0.0;
    }

    $combined = array_merge($current, $planned_controls);
    $product_total = (float) ce_compute_ce_route($combined, $dimension, CE_COMPUTE_MODE_PRODUCT, $options);
    $product_total = (float) ce_policy_finalize_meta($product_total, $options)['value'];

    $layered = $ce_current + $incremental_final;
    if (array_key_exists('allow_degradation', $options) && $options['allow_degradation'] === false) {
        $layered = max($ce_current, $layered);
    }
    $layered = (float) ce_policy_finalize_meta($layered, $options)['value'];

    $delta = abs($layered - $product_total);
    $ok = $delta <= CE_POLICY_INCREMENTAL_TOLERANCE;

    return [
        'ok' => $ok,
        'expected' => round($product_total, 4),
        'actual' => round($layered, 4),
        'delta' => round($delta, 4),
        'message' => $ok
            ? 'incremental + current aligns with product aggregate'
            : sprintf(
                'incremental consistency delta %.4f exceeds tolerance %.2f',
                $delta,
                CE_POLICY_INCREMENTAL_TOLERANCE
            ),
    ];
}

/**
 * @param array<string, mixed> $options
 */
function ce_policy_log_compute(
    string $dimension,
    string $mode,
    string $context,
    float $raw,
    array $policy,
    array $options
): void {
    if (!function_exists('write_log')) {
        return;
    }

    $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
    $layer = (string) ($options['layer'] ?? $options['source_layer'] ?? 'P-Core');
    $risk_id = (int) ($options['risk_id'] ?? 0);
    $message = sprintf(
        'CE compute [%s/%s] mode=%s raw=%.4f final=%.4f clamp=%s',
        $layer,
        $context,
        $mode,
        $raw,
        (float) ($policy['value'] ?? 0),
        !empty($policy['clamp_applied']) ? 'yes' : 'no'
    );
    if ($dimension !== '') {
        $message .= ' dim=' . $dimension;
    }

    write_log($risk_id > 0 ? $risk_id : 1, $uid, $message, 'risk');
}

function ce_compute_ce_normalize_dimension(string $dimension): string
{
    $d = strtolower(trim($dimension));
    if ($d === 'likelihood' || $d === 'l') {
        return 'likelihood';
    }
    if ($d === 'impact' || $d === 'i') {
        return 'impact';
    }

    throw new InvalidArgumentException('ce_compute_ce: dimension must be likelihood or impact.');
}

/**
 * @param array<int, mixed> $controls
 */
function ce_compute_ce_validate_controls(array $controls): void
{
    foreach ($controls as $i => $control) {
        if ($control !== null && !is_array($control)) {
            throw new InvalidArgumentException(
                'ce_compute_ce: controls[' . $i . '] must be an array.'
            );
        }
    }
}

/**
 * @param array<int, array<string, mixed>> $controls
 * @param array<string, mixed> $options
 */
function ce_compute_ce_route(array $controls, string $dimension, string $mode, array $options): float
{
    if (!function_exists('compute_ce_pipeline_axis')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }
    ce_pipeline_assert_mode_locked();

    $allow_zero = (($options['context'] ?? '') === CE_COMPUTE_CONTEXT_SIMULATION)
        || !empty($options['allow_zero_control_id']);

    switch ($mode) {
        case CE_COMPUTE_MODE_UNION:
        case CE_COMPUTE_MODE_INCREMENTAL:
            ce_pipeline_reject_legacy_path('ce_compute_ce_route:' . $mode);

            // unreachable
            return 0.0;

        case CE_COMPUTE_MODE_P7_PROJECTION:
            return compute_ce_pipeline_axis($controls, $dimension, true);

        case CE_COMPUTE_MODE_OVERLAP:
        case CE_COMPUTE_MODE_PRODUCT:
        case '':
            return compute_ce_pipeline_axis($controls, $dimension, $allow_zero);

        default:
            throw new InvalidArgumentException('ce_compute_ce: unknown mode "' . $mode . '".');
    }
}

/**
 * Product aggregate for simulation (includes P7 suggestion rows without library control_id).
 */
function ce_compute_ce_simulation_product_aggregate(array $controls, string $dimension): float
{
    if (!function_exists('ce_sanitize_ce_i')) {
        require_once __DIR__ . '/ce_scale.php';
    }
    if (!function_exists('ce_aggregate_product_safeguarded')) {
        require_once __DIR__ . '/ce_aggregation_safeguards.php';
    }

    $entries = [];
    foreach ($controls as $idx => $row) {
        if (!is_array($row)) {
            continue;
        }
        $mapped = ce_sanitize_ce_i(ce_compute_ce_row_fraction_for_axis($row, $dimension));
        $entries[] = [
            'control_id' => (int) ($row['control_id'] ?? ($idx + 1)),
            'CE_i_input' => $mapped['CE_i_input'],
            'CE_i_normalized' => (float) $mapped['CE_i_normalized'],
        ];
    }
    if ($entries === []) {
        return 0.0;
    }

    return (float) ce_aggregate_product_safeguarded($entries, ['skip_bucket_jump_log' => true])['CE_total'];
}

/**
 * @param array<string, mixed> $row
 */
function ce_compute_ce_row_fraction_for_axis(array $row, string $dimension): float
{
    if (isset($row['ce_l_suggested']) || isset($row['ce_i_suggested'])) {
        return ce_compute_ce_p7_row_fraction($row, $dimension);
    }
    if (!function_exists('ce_row_axis_aggregate_fraction')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    return (float) ce_row_axis_aggregate_fraction($row, $dimension);
}

/**
 * @param array<int, array<string, mixed>> $controls
 * @return array<int, array<string, mixed>>
 */
function ce_compute_ce_build_contributions(array $controls, string $dimension, string $mode): array
{
    $rows = [];
    foreach ($controls as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        $fraction = 0.0;
        if ($mode === CE_COMPUTE_MODE_P7_PROJECTION) {
            $fraction = ce_compute_ce_p7_row_fraction($row, $dimension);
        } elseif (function_exists('ce_row_axis_aggregate_fraction')) {
            if (!function_exists('ce_compute_aggregate_from_controls')) {
                require_once __DIR__ . '/ce_risk_scoring.php';
            }
            $fraction = (float) ce_row_axis_aggregate_fraction($row, $dimension);
        }
        if ($cid <= 0 && $fraction <= 0.0) {
            continue;
        }
        $rows[] = [
            'control_id' => $cid,
            'name' => (string) ($row['short_name'] ?? $row['title'] ?? ''),
            'ce_fraction' => round($fraction, 4),
            'pattern_id' => (string) ($row['pattern_id'] ?? $row['p7_pattern_id'] ?? ''),
        ];
    }

    return $rows;
}

/**
 * P7 suggestion aggregate for one axis (same formula as ce_p7_aggregate_projection).
 *
 * @param array<int, array<string, mixed>> $controls
 * @param array<string, mixed> $options
 */
function ce_compute_ce_p7_projection(array $controls, string $dimension, array $options): float
{
    if (!empty($options['p7_ctx']) && function_exists('ce_p7_aggregate_projection')) {
        require_once __DIR__ . '/ce_p7_control_suggestion_engine.php';
        $agg = ce_p7_aggregate_projection((array) $options['p7_ctx'], $controls);

        return (float) ($dimension === 'impact' ? ($agg['ce_i_total'] ?? 0) : ($agg['ce_l_total'] ?? 0));
    }

    $product = 1.0;
    $used = 0;
    foreach ($controls as $row) {
        if (!is_array($row)) {
            continue;
        }
        $ce = ce_compute_ce_p7_row_fraction($row, $dimension);
        if ($ce <= 0.0) {
            continue;
        }
        $product *= (1.0 - $ce);
        $used++;
    }

    return $used === 0 ? 0.0 : (1.0 - $product);
}

/**
 * @param array<string, mixed> $row
 */
function ce_compute_ce_p7_row_fraction(array $row, string $dimension): float
{
    if ($dimension === 'impact') {
        if (isset($row['ce_i_suggested'])) {
            return (float) $row['ce_i_suggested'];
        }

        return (float) ($row['effectiveness_impact'] ?? $row['ce_impact'] ?? 0);
    }

    if (isset($row['ce_l_suggested'])) {
        return (float) $row['ce_l_suggested'];
    }

    return (float) ($row['effectiveness_likelihood'] ?? $row['ce_likelihood'] ?? 0);
}

/** @deprecated Use ce_policy_finalize() */
function ce_compute_ce_finalize(float $ce): float
{
    return ce_policy_finalize($ce);
}

/**
 * Product-model marginal contributions — O(n), order-independent.
 *
 * CE_total = ce_compute_ce(controls) = 1 − Π(1 − ce_i).
 * raw_i = ce_i × Π_{j≠i}(1 − ce_j); normalized_i scaled so Σ normalized_i = CE_total.
 *
 * @param array<int, array{control_id?: int|string, ce: float}> $entries
 * @param array<string, mixed> $options dimension, explain
 * @return array{ce_total: float, details: array<int, array<string, mixed>>, product_all: float, explain?: array<string, mixed>}
 */
function ce_product_marginal_decompose(array $entries, array $options = []): array
{
    if ($entries === []) {
        return ['ce_total' => 0.0, 'details' => [], 'product_all' => 1.0];
    }

    $dim = ce_compute_ce_normalize_dimension((string) ($options['dimension'] ?? 'likelihood'));
    $explain = !empty($options['explain']);

    if (!function_exists('ce_sanitize_ce_i')) {
        require_once __DIR__ . '/ce_scale.php';
    }
    if (!function_exists('ce_aggregate_product_safeguarded')) {
        require_once __DIR__ . '/ce_aggregation_safeguards.php';
    }

    $ces = [];
    $ids = [];
    $controls = [];
    $safeguard_entries = [];
    foreach ($entries as $idx => $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $mapped = ce_sanitize_ce_i($entry['ce'] ?? null);
        $ce = (float) $mapped['CE_i_normalized'];
        $cid = $entry['control_id'] ?? ($idx + 1);
        $ces[$idx] = $ce;
        $ids[$idx] = $cid;
        $row = ['control_id' => is_numeric($cid) ? (int) $cid : 0];
        if ($row['control_id'] <= 0 && is_string($cid) && $cid !== '') {
            $row['control_id'] = abs(crc32($cid)) ?: ($idx + 1);
        }
        if ($dim === 'impact') {
            $row['effectiveness_impact'] = $ce;
        } else {
            $row['effectiveness_likelihood'] = $ce;
        }
        $controls[] = $row;
        $safeguard_entries[] = [
            'control_id' => (int) $row['control_id'],
            'CE_i_input' => $mapped['CE_i_input'],
            'CE_i_normalized' => $ce,
            '_entry_idx' => $idx,
        ];
    }

    if ($controls === []) {
        return ['ce_total' => 0.0, 'details' => [], 'product_all' => 1.0];
    }

    $ce_total = (float) ce_compute_ce($controls, $dim, ['mode' => CE_COMPUTE_MODE_PRODUCT]);

    // Local product factors use the same safeguarded effective fractions as the pipeline.
    $safeguarded = ce_aggregate_product_safeguarded($safeguard_entries, ['skip_bucket_jump_log' => true]);
    $eff_by_cid = [];
    foreach ($safeguarded['details'] as $detail) {
        $eff_by_cid[(int) $detail['control_id']] = (float) $detail['CE_i_effective'];
    }
    foreach ($safeguard_entries as $se) {
        $idx = (int) $se['_entry_idx'];
        $cid = (int) $se['control_id'];
        if (isset($eff_by_cid[$cid])) {
            $ces[$idx] = $eff_by_cid[$cid];
        }
    }

    $product_all = 1.0;
    foreach ($ces as $ce) {
        $product_all *= (1.0 - $ce);
    }

    $raws = [];
    $dominant_idxs = [];
    foreach ($ces as $idx => $ce) {
        if ($ce <= 0.0) {
            $raws[$idx] = 0.0;
            continue;
        }
        $survival = 1.0 - $ce;
        if ($survival < CE_PRODUCT_DOMINANT_EPS) {
            $dominant_idxs[] = $idx;
            $raws[$idx] = 0.0;
            continue;
        }
        $raws[$idx] = $ce * ($product_all / $survival);
    }

    if ($dominant_idxs !== []) {
        $non_dom_sum = 0.0;
        foreach ($raws as $idx => $raw) {
            if (!in_array($idx, $dominant_idxs, true)) {
                $non_dom_sum += $raw;
            }
        }
        $remain = max(0.0, $ce_total - $non_dom_sum);
        $share = $remain / count($dominant_idxs);
        foreach ($dominant_idxs as $idx) {
            $raws[$idx] = $share;
        }
    }

    $sum_raw = array_sum($raws);
    $normalized_vals = [];
    foreach ($entries as $idx => $entry) {
        if (!isset($ces[$idx])) {
            continue;
        }
        $normalized_vals[$idx] = $sum_raw > 0.0 ? ($raws[$idx] / $sum_raw) * $ce_total : 0.0;
    }

    $sum_norm = array_sum($normalized_vals);
    if (abs($sum_norm - $ce_total) > CE_PRODUCT_NORM_EPS && $sum_norm > 0.0) {
        $scale = $ce_total / $sum_norm;
        foreach ($normalized_vals as $idx => $val) {
            $normalized_vals[$idx] = $val * $scale;
        }
    }

    $details = [];
    $largest_idx = null;
    $largest_val = -1.0;
    foreach ($entries as $idx => $entry) {
        if (!isset($ces[$idx])) {
            continue;
        }
        $normalized = round($normalized_vals[$idx], 4);
        if ($normalized > $largest_val) {
            $largest_val = $normalized;
            $largest_idx = count($details);
        }
        $details[] = [
            'control_id' => $ids[$idx],
            'ce' => round($ces[$idx], 4),
            'raw_contribution' => round($raws[$idx], 4),
            'normalized_contribution' => $normalized,
            'relative_weight' => 0.0,
        ];
    }

    $sum_rounded = array_sum(array_column($details, 'normalized_contribution'));
    if ($details !== [] && abs($sum_rounded - $ce_total) > CE_PRODUCT_NORM_EPS && $largest_idx !== null) {
        $details[$largest_idx]['normalized_contribution'] = round(
            $details[$largest_idx]['normalized_contribution'] + ($ce_total - $sum_rounded),
            4
        );
    }

    foreach ($details as $i => $row) {
        $normalized = (float) $row['normalized_contribution'];
        $details[$i]['relative_weight'] = $ce_total > CE_PRODUCT_NORM_EPS
            ? round($normalized / $ce_total, 4)
            : 0.0;
    }

    $out = [
        'ce_total' => round($ce_total, 4),
        'details' => $details,
        'product_all' => $product_all,
    ];
    if ($explain) {
        $out['explain'] = [
            'formula' => 'CE_total = 1 - product_all',
            'product_all' => round($product_all, 10),
            'sum_raw' => round($sum_raw, 10),
            'sum_normalized' => round(array_sum(array_column($details, 'normalized_contribution')), 10),
        ];
    }

    return $out;
}

/**
 * Convenience wrapper for scalar CE fraction arrays (unit tests / explain).
 *
 * @param array<int, float> $fractions
 */
function ce_product_marginal_decompose_fractions(array $fractions, array $options = []): array
{
    $entries = [];
    foreach (array_values($fractions) as $i => $ce) {
        $entries[] = ['control_id' => $i + 1, 'ce' => (float) $ce];
    }

    return ce_product_marginal_decompose($entries, $options);
}

/**
 * Incremental CE that stacks on current via complementary product: 1 − (1−target)/(1−current).
 */
function ce_complementary_incremental_on_current(float $ce_current, float $ce_target): float
{
    $ce_current = max(0.0, min(1.0, $ce_current));
    $ce_target = max(0.0, min(1.0, $ce_target));
    if ($ce_target <= $ce_current + 1e-9) {
        return 0.0;
    }
    if ($ce_current >= 1.0 - CE_PRODUCT_DOMINANT_EPS) {
        return 0.0;
    }

    return max(0.0, min(1.0, 1.0 - (1.0 - $ce_target) / (1.0 - $ce_current)));
}

/**
 * Merge current + planned into effective target rows (degradation policy).
 *
 * @return array{entries: array<int, array{control_id: int, ce: float}>, ignored_weaker: bool, merged_controls: array<int, array<string, mixed>>}
 */
function ce_incremental_merge_planned_controls(
    array $current_controls,
    array $planned_controls,
    string $dimension,
    bool $allow_degradation
): array {
    if (!function_exists('ce_row_axis_aggregate_fraction')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $merged = [];
    foreach ($current_controls as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $merged[$cid] = $row;
        }
    }

    $ignored_weaker = false;
    foreach ($planned_controls as $planned) {
        if (!is_array($planned)) {
            continue;
        }
        $cid = (int) ($planned['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $planned_eff = (float) ce_row_axis_aggregate_fraction($planned, $dimension);
        if (isset($merged[$cid])) {
            $cur_eff = (float) ce_row_axis_aggregate_fraction($merged[$cid], $dimension);
            if ($planned_eff < $cur_eff - 1e-9 && !$allow_degradation) {
                $ignored_weaker = true;
                continue;
            }
        }
        $merged[$cid] = $planned;
    }

    $entries = [];
    foreach ($merged as $cid => $row) {
        $entries[] = [
            'control_id' => $cid,
            'ce' => (float) ce_row_axis_aggregate_fraction($row, $dimension),
        ];
    }

    return [
        'entries' => $entries,
        'ignored_weaker' => $ignored_weaker,
        'merged_controls' => array_values($merged),
    ];
}

/**
 * Product-based incremental detail — per-control contributions sum to CE_total.
 *
 * @return array{
 *   incremental: float,
 *   ignored_weaker: bool,
 *   raw_signed_sum: float,
 *   positive_complementary: float,
 *   ce_total: float,
 *   details: array<int, array<string, mixed>>
 * }
 */
function ce_compute_ce_incremental_detail(
    array $current_controls,
    array $planned_controls,
    string $dimension,
    ?bool $allow_degradation = null
): array {
    if (!function_exists('ce_profiler_start')) {
        require_once realpath(__DIR__ . '/ce_profiler.php');
    }
    ce_profiler_start('ce_compute_ce_incremental_detail', CE_PROFILER_TAG_CE_CORE, [
        'dimension' => $dimension,
        'planned_count' => count($planned_controls),
    ]);
    try {
    if (!function_exists('ce_target_degradation_allowed')) {
        require_once __DIR__ . '/ce_target_policy.php';
    }
    $allow_degradation = $allow_degradation ?? ce_target_degradation_allowed();
    $dim = ce_compute_ce_normalize_dimension($dimension);

    if ($planned_controls === []) {
        $empty = ce_incremental_axis_detail_empty();
        $empty['ce_total'] = 0.0;
        $empty['details'] = [];

        return $empty;
    }

    $merge = ce_incremental_merge_planned_controls(
        $current_controls,
        $planned_controls,
        $dim,
        (bool) $allow_degradation
    );

    $decompose = ce_product_marginal_decompose($merge['entries'], ['dimension' => $dim]);
    $ce_total = (float) ($decompose['ce_total'] ?? 0.0);

    $ce_current = $current_controls === []
        ? 0.0
        : (float) ce_compute_ce($current_controls, $dim, ['mode' => CE_COMPUTE_MODE_PRODUCT]);

    $raw_signed_sum = max(-1.0, min(1.0, $ce_total - $ce_current));

    if ($allow_degradation && $raw_signed_sum < -1e-9) {
        $incremental = $raw_signed_sum;
    } else {
        $incremental = ce_complementary_incremental_on_current($ce_current, $ce_total);
    }

    $incremental_final = $incremental < 0.0
        ? round(max(-1.0, $incremental), 4)
        : ce_policy_finalize($incremental);

    return [
        'incremental' => $incremental_final,
        'ignored_weaker' => $merge['ignored_weaker'],
        'raw_signed_sum' => round($raw_signed_sum, 4),
        'positive_complementary' => max(0.0, $incremental_final),
        'ce_total' => $ce_total,
        'details' => $decompose['details'],
    ];
    } finally {
        ce_profiler_end('ce_compute_ce_incremental_detail');
    }
}

/**
 * @deprecated Phase 4 Hardening — always throws. Use compute_ce_pipeline().
 */
function ce_compute_ce_layered_total(
    array $current_controls,
    array $planned_controls,
    string $dimension,
    float $ce_current,
    ?bool $allow_degradation = null
): float {
    unset($current_controls, $planned_controls, $dimension, $ce_current, $allow_degradation);
    if (!function_exists('ce_pipeline_reject_legacy_path')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }
    ce_pipeline_reject_legacy_path('ce_compute_ce_layered_total');

    return 0.0;
}

/**
 * @param array<int, array<string, mixed>> $controls
 */
function ce_compute_ce_count_usable_controls(array $controls, string $mode): int
{
    if ($mode === CE_COMPUTE_MODE_INCREMENTAL) {
        $n = 0;
        foreach ($controls as $row) {
            if (is_array($row) && (int) ($row['control_id'] ?? 0) > 0) {
                $n++;
            }
        }

        return $n;
    }

    if ($mode === CE_COMPUTE_MODE_P7_PROJECTION) {
        $n = 0;
        foreach ($controls as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (ce_compute_ce_p7_row_fraction($row, 'likelihood') > 0
                || ce_compute_ce_p7_row_fraction($row, 'impact') > 0
            ) {
                $n++;
            }
        }

        return $n;
    }

    $n = 0;
    foreach ($controls as $row) {
        if (is_array($row) && (int) ($row['control_id'] ?? 0) > 0) {
            $n++;
        }
    }

    return $n;
}
