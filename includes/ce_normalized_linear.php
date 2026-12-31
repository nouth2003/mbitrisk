<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/** Normalized value for ordinal level 1–5 (L/I inherent scale). */
const CE_NORM_ORDINAL_VALUES = [1 => 0.1, 2 => 0.3, 3 => 0.5, 4 => 0.7, 5 => 0.9];

/**
 * Normalized linear CE risk model enabled (replaces discrete 1–5 step reduction).
 */
function ce_normalized_linear_enabled(): bool
{
    // Mandatory: layered 3D matrix (L×I, 1–25). Legacy 0–1 linear model is disabled.
    return false;
}

function ce_normalized_debug_enabled(): bool
{
    return function_exists('get_setting') && get_setting('ce_normalized_debug_log') === '1';
}

function ce_normalized_linear_update(bool $enabled): bool
{
    if (!function_exists('set_setting')) {
        return false;
    }

    return set_setting('ce_normalized_linear_model', $enabled ? '1' : '0');
}

function ce_normalized_debug_log_update(bool $enabled): bool
{
    if (!function_exists('set_setting')) {
        return false;
    }

    return set_setting('ce_normalized_debug_log', $enabled ? '1' : '0');
}

/**
 * @param mixed $level Ordinal 1–5, numeric 0–1, or label (VI/EN)
 */
function ce_norm_map_level_to_value($level): float
{
    if (is_numeric($level) && (float) $level > 0 && (float) $level <= 1.0 + 1e-6) {
        $f = (float) $level;
        if ($f > 1.0) {
            return max(0.0, min(1.0, $f / 100.0));
        }

        return max(0.0, min(1.0, $f));
    }

    $ord = (int) $level;
    if ($ord >= 1 && $ord <= 5) {
        return (float) (CE_NORM_ORDINAL_VALUES[$ord] ?? 0.5);
    }

    $key = ce_norm_normalize_label_key((string) $level);
    $map = ce_norm_level_label_map();

    return (float) ($map[$key] ?? 0.5);
}

/**
 * @param mixed $ce_level Fraction 0–1, percent, CE scale level 1–5, or label
 */
function ce_norm_map_ce_to_value($ce_level): float
{
    if ($ce_level === null || $ce_level === '') {
        return 0.0;
    }

    if (is_numeric($ce_level)) {
        $f = (float) $ce_level;
        if ($f > 1.0) {
            return max(0.0, min(1.0, $f / 100.0));
        }

        return max(0.0, min(1.0, $f));
    }

    $key = ce_norm_normalize_label_key((string) $ce_level);
    $map = ce_norm_ce_label_map();

    return (float) ($map[$key] ?? ce_norm_map_level_to_value($ce_level));
}

/**
 * Map normalized 0–1 value to qualitative level (5 bands, threshold-based).
 */
function ce_norm_map_value_to_level(float $value): string
{
    $value = max(0.0, min(1.0, $value));
    if ($value >= 0.8) {
        return 'Rất cao';
    }
    if ($value >= 0.6) {
        return 'Cao';
    }
    if ($value >= 0.4) {
        return 'Trung bình';
    }
    if ($value >= 0.2) {
        return 'Thấp';
    }

    return 'Rất thấp';
}

/**
 * Risk score level (0–1 product scale).
 */
function ce_norm_map_score_to_level(float $score): string
{
    $score = max(0.0, min(1.0, $score));
    if ($score >= 0.5) {
        return 'Cao';
    }
    if ($score >= 0.2) {
        return 'Trung bình';
    }

    return 'Thấp';
}

/**
 * Map normalized value back to DB ordinal 1–5 (nearest).
 */
function ce_norm_value_to_ordinal(float $value): int
{
    $value = max(0.0, min(1.0, $value));
    $best = 3;
    $best_dist = 999.0;
    foreach (CE_NORM_ORDINAL_VALUES as $ord => $v) {
        $dist = abs($value - $v);
        if ($dist < $best_dist) {
            $best_dist = $dist;
            $best = (int) $ord;
        }
    }

    return $best;
}

/**
 * Linear reduction: L_current = L0 × (1 − CE_L).
 */
function ce_norm_apply_ce(float $l0, float $i0, float $ce_l, float $ce_i): array
{
    $ce_l = max(0.0, min(1.0, $ce_l));
    $ce_i = max(0.0, min(1.0, $ce_i));
    $l_cur = max(0.0, min(1.0, $l0 * (1.0 - $ce_l)));
    $i_cur = max(0.0, min(1.0, $i0 * (1.0 - $ce_i)));
    $score = $l_cur * $i_cur;

    return [
        'L_current' => $l_cur,
        'I_current' => $i_cur,
        'Score' => $score,
    ];
}

/**
 * Build scoring leg compatible with get_risk_scores() / persist.
 *
 * @return array<string, mixed>
 */
function ce_norm_build_leg(int $likelihood_ord, int $impact_ord, float $ce_l, float $ce_i, bool $apply_ce = false): array
{
    if (!function_exists('calculateRisk')) {
        require_once __DIR__ . '/risk_calculation.php';
    }

    $l0 = ce_norm_map_level_to_value($likelihood_ord);
    $i0 = ce_norm_map_level_to_value($impact_ord);
    $ce_l = max(0.0, min(1.0, $ce_l));
    $ce_i = max(0.0, min(1.0, $ce_i));

    if ($apply_ce) {
        $calc = ce_norm_apply_ce($l0, $i0, $ce_l, $ce_i);
        $l_cur = $calc['L_current'];
        $i_cur = $calc['I_current'];
        $score = $calc['Score'];
    } else {
        $l_cur = $l0;
        $i_cur = $i0;
        $score = $l0 * $i0;
    }

    $disc_l = ce_norm_value_to_ordinal($l_cur);
    $disc_i = ce_norm_value_to_ordinal($i_cur);
    $matrix_score = function_exists('calculateRisk')
        ? calculateRisk($disc_l, $disc_i)
        : (float) ($disc_l * $disc_i);

    $leg = [
        'L' => $disc_l,
        'I' => $disc_i,
        'score' => $matrix_score,
        'score_display' => $matrix_score,
        'continuous_L' => $l_cur,
        'continuous_I' => $i_cur,
        'CE_L' => $ce_l,
        'CE_I' => $ce_i,
        'norm_L0' => $l0,
        'norm_I0' => $i0,
        'norm_L_current' => $l_cur,
        'norm_I_current' => $i_cur,
        'norm_L_label' => ce_norm_map_value_to_level($l_cur),
        'norm_I_label' => ce_norm_map_value_to_level($i_cur),
        'norm_score_label' => ce_norm_map_score_to_level($score),
        'norm_model' => 'linear_0_1',
        'risk_level_label' => function_exists('riskLevel') ? riskLevel($matrix_score) : ce_norm_map_score_to_level($score),
    ];

    ce_norm_debug_log([
        'L0' => $l0,
        'I0' => $i0,
        'CE_L' => $ce_l,
        'CE_I' => $ce_i,
        'L_current' => $l_cur,
        'I_current' => $i_cur,
        'Score' => $score,
        'apply_ce' => $apply_ce,
    ], (int) ($GLOBALS['ce_norm_debug_risk_display_id'] ?? 0));

    return $leg;
}

/**
 * Debug trace (error_log; optional risk activity log).
 *
 * @param array<string, mixed> $payload
 */
function ce_norm_debug_log(array $payload, int $risk_display_id = 0): void
{
    if (!function_exists('get_setting') || get_setting('ce_normalized_debug_log') !== '1') {
        return;
    }

    $line = '[CE_NORM] ' . json_encode($payload, JSON_UNESCAPED_UNICODE);
    error_log($line);

    if ($risk_display_id > 0 && function_exists('write_log')) {
        $uid = (int) ($_SESSION['uid'] ?? 0);
        write_log($risk_display_id, $uid, $line, 'risk');
    }
}

/**
 * UI: numeric + label e.g. "0.49 (Trung bình)".
 */
function ce_norm_format_axis_display(float $value, ?string $label = null): string
{
    $label = $label ?? ce_norm_map_value_to_level($value);
    $num = number_format($value, 2, '.', '');

    return $num . ' (' . $label . ')';
}

/**
 * Render mitigation L/I indicators with numeric + label.
 *
 * @param array<string, mixed> $leg
 */
/**
 * Render mitigation L/I from risk scores when normalized model is active.
 *
 * @return bool True if HTML was echoed.
 */
function ce_norm_echo_mitigation_lia_for_risk(int $risk_display_id, string $phase, string $likelihood_label, string $impact_label): bool
{
    if ($risk_display_id <= 0 || !ce_normalized_linear_enabled()) {
        return false;
    }

    if (!function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $scores = get_risk_scores($risk_display_id);
    if ($scores === false) {
        return false;
    }

    $leg = $scores[$phase] ?? null;
    if (!is_array($leg) || empty($leg['norm_model'])) {
        return false;
    }

    echo ce_norm_render_mitigation_lia_html($leg, $likelihood_label, $impact_label);

    return true;
}

function ce_norm_render_mitigation_lia_html(array $leg, string $likelihood_label, string $impact_label): string
{
    global $escaper;

    if (empty($leg['norm_model'])) {
        return '';
    }

    if (function_exists('ce_layered_format_ordinal_display')) {
        $l_disp = ce_layered_format_ordinal_display((int) ($leg['L'] ?? 0), 'likelihood');
        $i_disp = ce_layered_format_ordinal_display((int) ($leg['I'] ?? 0), 'impact');
    } else {
        $l_disp = ce_norm_format_axis_display((float) ($leg['norm_L_current'] ?? 0), (string) ($leg['norm_L_label'] ?? ''));
        $i_disp = ce_norm_format_axis_display((float) ($leg['norm_I_current'] ?? 0), (string) ($leg['norm_I_label'] ?? ''));
    }
    $risk = (int) round((float) ($leg['score_display'] ?? $leg['score'] ?? 0));
    $level = (string) ($leg['risk_level_label'] ?? (function_exists('riskLevel') ? riskLevel((float) $risk) : ''));
    $risk_score_label = $GLOBALS['lang']['RiskScore'] ?? 'Risk Score';
    $risk_level_label = $GLOBALS['lang']['RiskLevel'] ?? 'Risk Level';
    $l_ord = (int) ($leg['L'] ?? 0);
    $i_ord = (int) ($leg['I'] ?? 0);
    if (!function_exists('ce_render_lia_level_indicator')) {
        require_once __DIR__ . '/ce_mitigation_controls_ui.php';
    }

    return "
        <div class='d-flex align-items-center mb-2 mitigation-lia-row'>
            <label class='mb-0 me-2 mitigation-lia-label'>" . $escaper->escapeHtml($likelihood_label) . ":</label>
            <span class='ce-norm-lia-value'>" . ce_render_lia_level_indicator($l_ord, 'likelihood', $l_disp) . "</span>
        </div>
        <div class='d-flex align-items-center mb-2 mitigation-lia-row'>
            <label class='mb-0 me-2 mitigation-lia-label'>" . $escaper->escapeHtml($impact_label) . ":</label>
            <span class='ce-norm-lia-value'>" . ce_render_lia_level_indicator($i_ord, 'impact', $i_disp) . "</span>
        </div>
        <div class='d-flex align-items-center mb-2 mitigation-lia-row'>
            <label class='mb-0 me-2 mitigation-lia-label'>" . $escaper->escapeHtml($risk_score_label) . ":</label>
            <span>" . ce_render_score_indicator($risk, $l_ord, $i_ord) . "</span>
        </div>
        <div class='d-flex align-items-center mb-2 mitigation-lia-row'>
            <label class='mb-0 me-2 mitigation-lia-label'>" . $escaper->escapeHtml($risk_level_label) . ":</label>
            <span>" . ce_render_risk_level_indicator($level, $l_ord, $i_ord, (float) $risk) . "</span>
        </div>
    ";
}

function ce_norm_normalize_label_key(string $label): string
{
    $label = trim(mb_strtolower($label, 'UTF-8'));
    $label = preg_replace('/\s+/u', ' ', $label) ?? $label;

    return $label;
}

/**
 * @return array<string, float>
 */
function ce_norm_level_label_map(): array
{
    global $lang;

    $map = [
        'rất thấp' => 0.1,
        'rat thap' => 0.1,
        'very low' => 0.1,
        'insignificant' => 0.1,
        'thấp' => 0.3,
        'thap' => 0.3,
        'low' => 0.3,
        'trung bình' => 0.5,
        'trung binh' => 0.5,
        'medium' => 0.5,
        'partial' => 0.5,
        'cao' => 0.7,
        'high' => 0.7,
        'largely effective' => 0.7,
        'rất cao' => 0.9,
        'rat cao' => 0.9,
        'very high' => 0.9,
        'critical' => 0.9,
        'highly effective' => 0.9,
    ];

    if (!empty($lang['NormLevelRatThap'])) {
        $map[ce_norm_normalize_label_key($lang['NormLevelRatThap'])] = 0.1;
    }
    if (!empty($lang['NormLevelThap'])) {
        $map[ce_norm_normalize_label_key($lang['NormLevelThap'])] = 0.3;
    }
    if (!empty($lang['NormLevelTrungBinh'])) {
        $map[ce_norm_normalize_label_key($lang['NormLevelTrungBinh'])] = 0.5;
    }
    if (!empty($lang['NormLevelCao'])) {
        $map[ce_norm_normalize_label_key($lang['NormLevelCao'])] = 0.7;
    }
    if (!empty($lang['NormLevelRatCao'])) {
        $map[ce_norm_normalize_label_key($lang['NormLevelRatCao'])] = 0.9;
    }

    return $map;
}

/**
 * @return array<string, float>
 */
function ce_norm_ce_label_map(): array
{
    global $lang;

    $map = [
        'kém' => 0.1,
        'kem' => 0.1,
        'poor' => 0.1,
        'ineffective' => 0.1,
        'yếu' => 0.3,
        'yeu' => 0.3,
        'weak' => 0.3,
        'very low' => 0.3,
        'trung bình' => 0.5,
        'trung binh' => 0.5,
        'average' => 0.5,
        'partial' => 0.5,
        'khá' => 0.7,
        'kha' => 0.7,
        'fair' => 0.7,
        'largely effective' => 0.7,
        'tốt' => 0.9,
        'tot' => 0.9,
        'good' => 0.9,
        'highly effective' => 0.9,
        'best' => 0.9,
    ];

    if (!empty($lang['CEScalePoor'])) {
        $map[ce_norm_normalize_label_key($lang['CEScalePoor'])] = 0.1;
    }
    if (!empty($lang['CEScaleWeak'])) {
        $map[ce_norm_normalize_label_key($lang['CEScaleWeak'])] = 0.3;
    }
    if (!empty($lang['CEScaleAverage'])) {
        $map[ce_norm_normalize_label_key($lang['CEScaleAverage'])] = 0.5;
    }
    if (!empty($lang['CEScaleFair'])) {
        $map[ce_norm_normalize_label_key($lang['CEScaleFair'])] = 0.7;
    }
    if (!empty($lang['CEScaleGood'])) {
        $map[ce_norm_normalize_label_key($lang['CEScaleGood'])] = 0.9;
    }

    return $map;
}

/**
 * Aggregate operating CE fractions for one axis (complementary), then use in linear formula.
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_norm_aggregate_ce_fraction(array $controls, string $dimension): float
{
    if ($controls === []) {
        return 0.0;
    }

    if (!function_exists('ce_compute_ce')) {
        require_once __DIR__ . '/ce_compute_ce.php';
    }

    return (float) ce_compute_ce($controls, $dimension, ['mode' => CE_COMPUTE_MODE_PRODUCT]);
}
