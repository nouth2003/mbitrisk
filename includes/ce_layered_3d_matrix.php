<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Layered 3D CE risk: continuous L/I on 1–5, snap to matrix ordinals, Risk = L×I (1–25).
 */

/**
 * Snap continuous level to discrete 1–5 for 5×5 matrix (>= thresholds).
 */
function ce_snap_to_level(float $value): int
{
    if ($value >= 4.5) {
        return 5;
    }
    if ($value >= 3.5) {
        return 4;
    }
    if ($value >= 2.5) {
        return 3;
    }
    if ($value >= 1.5) {
        return 2;
    }

    return 1;
}

/**
 * Risk level label from matrix score (1–25) using configured method when L/I are known.
 */
function ce_layered_risk_level(float $score, ?int $likelihood = null, ?int $impact = null): string
{
    if ($likelihood !== null && $impact !== null && $likelihood >= 1 && $impact >= 1) {
        if (!function_exists('get_risk_level_by_method')) {
            require_once __DIR__ . '/risk_level_method.php';
        }

        return get_risk_level_by_method($impact, $likelihood, $score);
    }

    if (!function_exists('riskLevel')) {
        require_once __DIR__ . '/risk_calculation.php';
    }

    return riskLevel($score);
}

/**
 * Ordinal axis label e.g. "3 (Trung bình)".
 */
function ce_layered_format_ordinal_display(int $ordinal, string $axis): string
{
    $ordinal = max(1, min(5, $ordinal));
    $label = '';
    if (function_exists('get_name_by_value')) {
        $label = (string) get_name_by_value($axis, $ordinal);
    }

    return $label !== '' ? $ordinal . ' (' . $label . ')' : (string) $ordinal;
}

function ce_layered_debug_enabled(): bool
{
    if (!function_exists('get_setting')) {
        return false;
    }
    if (get_setting('ce_layered_debug_log') === '1') {
        return true;
    }

    return get_setting('ce_normalized_debug_log') === '1';
}

/**
 * @param array<string, mixed> $payload
 */
function ce_layered_debug_log(array $payload, int $risk_display_id = 0): void
{
    if (!ce_layered_debug_enabled()) {
        return;
    }

    $line = '[CE_LAYERED_3D] ' . json_encode($payload, JSON_UNESCAPED_UNICODE);
    error_log($line);

    if ($risk_display_id > 0 && function_exists('write_log')) {
        $uid = (int) ($_SESSION['uid'] ?? 0);
        write_log($risk_display_id, $uid, $line, 'risk');
    }
}

/**
 * UI: continuous raw → snapped ordinal e.g. "2.8 → 3".
 */
function ce_layered_format_axis_display(float $l1_raw, int $l_final): string
{
    $raw = number_format($l1_raw, 1, '.', '');

    return $raw . ' → ' . (string) $l_final;
}

/**
 * @param array<string, mixed> $leg
 */
function ce_layered_render_mitigation_lia_html(array $leg, string $likelihood_label, string $impact_label): string
{
    global $escaper;

    if (empty($leg['layered_model'])) {
        return '';
    }

    $l_ord = (int) ($leg['L_final'] ?? $leg['L'] ?? 0);
    $i_ord = (int) ($leg['I_final'] ?? $leg['I'] ?? 0);
    $l_disp = ce_layered_format_ordinal_display($l_ord, 'likelihood');
    $i_disp = ce_layered_format_ordinal_display($i_ord, 'impact');
    $risk = (int) round((float) ($leg['score_display'] ?? $leg['score'] ?? 0));
    $level = ce_layered_risk_level((float) $risk, $l_ord, $i_ord);
    $risk_score_label = $GLOBALS['lang']['RiskScore'] ?? 'Risk Score';
    $risk_level_label = $GLOBALS['lang']['RiskLevel'] ?? 'Risk Level';

    if (!function_exists('ce_render_lia_level_indicator')) {
        require_once __DIR__ . '/ce_mitigation_controls_ui.php';
    }

    return "
        <div class='d-flex align-items-center mb-2 mitigation-lia-row'>
            <label class='mb-0 me-2 mitigation-lia-label'>" . $escaper->escapeHtml($likelihood_label) . ":</label>
            <span class='ce-layered-lia-value'>" . ce_render_lia_level_indicator($l_ord, 'likelihood', $l_disp) . "</span>
        </div>
        <div class='d-flex align-items-center mb-2 mitigation-lia-row'>
            <label class='mb-0 me-2 mitigation-lia-label'>" . $escaper->escapeHtml($impact_label) . ":</label>
            <span class='ce-layered-lia-value'>" . ce_render_lia_level_indicator($i_ord, 'impact', $i_disp) . "</span>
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

/**
 * Render mitigation L/I/score from CE scores (layered 25-scale preferred).
 *
 * @return bool True if HTML was echoed.
 */
function ce_echo_mitigation_lia_for_risk(int $risk_display_id, string $phase, string $likelihood_label, string $impact_label): bool
{
    if (ce_layered_echo_mitigation_lia_for_risk($risk_display_id, $phase, $likelihood_label, $impact_label)) {
        return true;
    }

    if (function_exists('ce_norm_echo_mitigation_lia_for_risk')) {
        return ce_norm_echo_mitigation_lia_for_risk($risk_display_id, $phase, $likelihood_label, $impact_label);
    }

    return false;
}

/**
 * @return bool True if HTML was echoed.
 */
function ce_layered_echo_mitigation_lia_for_risk(int $risk_display_id, string $phase, string $likelihood_label, string $impact_label): bool
{
    if ($risk_display_id <= 0) {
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
    if (!is_array($leg) || empty($leg['layered_model'])) {
        return false;
    }

    echo ce_layered_render_mitigation_lia_html($leg, $likelihood_label, $impact_label);

    return true;
}
