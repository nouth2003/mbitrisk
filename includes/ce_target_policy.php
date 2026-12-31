<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/** When true, weaker planned CE may reduce total CE (increase target risk). Default false. */
const CE_TARGET_DEGRADATION_SETTING = 'ce_target_allow_degradation';

/**
 * Test override for ce_target_degradation_allowed().
 */
function ce_target_degradation_test_override(?bool $allowed): void
{
    if ($allowed === null) {
        unset($GLOBALS['ce_target_degradation_test_override']);
        return;
    }
    $GLOBALS['ce_target_degradation_test_override'] = (bool) $allowed;
}

/**
 * Whether planned CE weaker than current may reduce accumulated target CE.
 */
function ce_target_degradation_allowed(): bool
{
    if (array_key_exists('ce_target_degradation_test_override', $GLOBALS)) {
        return (bool) $GLOBALS['ce_target_degradation_test_override'];
    }
    if (!function_exists('get_setting')) {
        return false;
    }

    return get_setting(CE_TARGET_DEGRADATION_SETTING) === '1';
}

/**
 * Persist degradation policy (admin).
 */
function ce_target_degradation_update(bool $allowed): bool
{
    if (!function_exists('update_or_insert_setting')) {
        return false;
    }

    return update_or_insert_setting(CE_TARGET_DEGRADATION_SETTING, $allowed ? '1' : '0');
}

/**
 * Format CE fraction for display/API (0–100%).
 */
function ce_format_ce_percent(float $fraction): string
{
    return number_format(max(0.0, min(1.0, $fraction)) * 100.0, 1) . '%';
}

/**
 * Format signed incremental CE for display (+10%, −5%, 0%).
 */
function ce_format_signed_ce_delta(float $fraction): string
{
    $pct = round($fraction * 100.0, 1);
    if (abs($pct) < 0.05) {
        return '+0%';
    }
    if ($pct > 0) {
        return '+' . number_format($pct, 1) . '%';
    }

    return number_format($pct, 1) . '%';
}

/**
 * @return array{incremental: float, ignored_weaker: bool, raw_signed_sum: float, positive_complementary: float}
 */
function ce_incremental_axis_detail_empty(): array
{
    return [
        'incremental' => 0.0,
        'ignored_weaker' => false,
        'raw_signed_sum' => 0.0,
        'positive_complementary' => 0.0,
        'ce_total' => 0.0,
        'details' => [],
    ];
}

/**
 * API-friendly CE layers + scores from get_risk_scores() result.
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function ce_risk_scores_to_api(array $scores): array
{
    $audit = (array) ($scores['audit'] ?? []);
    $target = (array) ($scores['target'] ?? []);
    $current = (array) ($scores['current'] ?? []);
    $inherent = (array) ($scores['inherent'] ?? []);

    return [
        'risk_id' => (int) ($scores['risk_id'] ?? 0),
        'inherent_risk' => (float) ($inherent['score_display'] ?? $inherent['score'] ?? 0),
        'current_risk' => (float) ($current['score_display'] ?? $current['score'] ?? 0),
        'target_risk' => (float) ($target['score_display'] ?? $target['score'] ?? 0),
        'risk_trace' => (array) ($scores['risk_trace'] ?? []),
        'inherent' => [
            'L' => (int) ($inherent['L'] ?? 0),
            'I' => (int) ($inherent['I'] ?? 0),
            'score' => (float) ($inherent['score_display'] ?? $inherent['score'] ?? 0),
        ],
        'current' => [
            'L' => (int) ($current['L'] ?? 0),
            'I' => (int) ($current['I'] ?? 0),
            'score' => (float) ($current['score_display'] ?? $current['score'] ?? 0),
            'CE_L' => (float) ($audit['CE_current_L'] ?? $current['CE_L'] ?? 0),
            'CE_I' => (float) ($audit['CE_current_I'] ?? $current['CE_I'] ?? 0),
        ],
        'target' => [
            'L' => (int) ($target['L'] ?? 0),
            'I' => (int) ($target['I'] ?? 0),
            'score' => (float) ($target['score_display'] ?? $target['score'] ?? 0),
            'CE_current_L' => (float) ($target['CE_current_L'] ?? $audit['CE_current_L'] ?? 0),
            'CE_current_I' => (float) ($target['CE_current_I'] ?? $audit['CE_current_I'] ?? 0),
            'CE_incremental_L' => (float) ($target['CE_incremental_L'] ?? $audit['CE_incremental_L'] ?? 0),
            'CE_incremental_I' => (float) ($target['CE_incremental_I'] ?? $audit['CE_incremental_I'] ?? 0),
            'CE_total_L' => (float) ($target['CE_total_L'] ?? $target['CE_L'] ?? $audit['CE_target_L'] ?? 0),
            'CE_total_I' => (float) ($target['CE_total_I'] ?? $target['CE_I'] ?? $audit['CE_target_I'] ?? 0),
            'CE_incremental_ignored_weaker_L' => !empty($target['CE_incremental_ignored_weaker_L']),
            'CE_incremental_ignored_weaker_I' => !empty($target['CE_incremental_ignored_weaker_I']),
        ],
        'policy' => (array) ($scores['policy'] ?? [
            'degradation_allowed' => ce_target_degradation_allowed(),
        ]),
        'validation' => (array) ($scores['validation'] ?? []),
        'explain_narrative' => (array) ($scores['explain_narrative'] ?? []),
        'controls' => [
            'current' => (array) (($scores['controls']['current'] ?? [])),
            'planned' => (array) (($scores['controls']['planned'] ?? [])),
            'incremental_effective' => (array) (($scores['controls']['incremental_effective'] ?? [])),
            'current_count' => (int) ($scores['controls']['current_count'] ?? 0),
            'planned_count' => (int) ($scores['controls']['planned_count'] ?? 0),
        ],
        'delta' => (array) ($scores['delta'] ?? []),
        'recommendation' => (array) ($scores['recommendation'] ?? []),
        'appetite' => (array) ($scores['appetite'] ?? []),
        'control_recommendations' => (array) ($scores['control_recommendations'] ?? []),
        'ai_explain' => function_exists('ce_risk_ai_explain_as_text')
            ? ce_risk_ai_explain_as_text($scores['ai_explain'] ?? '')
            : (is_string($scores['ai_explain'] ?? '') ? $scores['ai_explain'] : ''),
        'trend' => (array) ($scores['trend'] ?? []),
        'smart_advice' => (array) ($scores['smart_advice'] ?? []),
        'SoA' => (array) ($scores['SoA'] ?? []),
        'control_gaps' => (array) ($scores['control_gaps'] ?? []),
        'evidence' => (array) ($scores['evidence'] ?? []),
        'audit_readiness' => (array) ($scores['audit_readiness'] ?? []),
        'compliance_alerts' => (array) ($scores['compliance_alerts'] ?? []),
        'audit_advice' => (array) ($scores['audit_advice'] ?? []),
        'compliance' => (array) ($scores['compliance'] ?? []),
        'explain' => (array) ($scores['explain'] ?? ce_build_risk_calculation_explain($scores)),
    ];
}

/**
 * Structured explain payload for UI / audit (ISO-aligned transparency).
 *
 * @param array<string, mixed> $scores get_risk_scores() return
 * @return array<string, mixed>
 */
function ce_build_risk_calculation_explain(array $scores): array
{
    $inherent = (array) ($scores['inherent'] ?? []);
    $current = (array) ($scores['current'] ?? []);
    $target = (array) ($scores['target'] ?? []);
    $audit = (array) ($scores['audit'] ?? []);

    $ce_cur_l = (float) ($audit['CE_current_L'] ?? $current['CE_L'] ?? 0);
    $ce_cur_i = (float) ($audit['CE_current_I'] ?? $current['CE_I'] ?? 0);
    $ce_inc_l = (float) ($target['CE_incremental_L'] ?? $audit['CE_incremental_L'] ?? 0);
    $ce_inc_i = (float) ($target['CE_incremental_I'] ?? $audit['CE_incremental_I'] ?? 0);
    $ce_tot_l = (float) ($target['CE_total_L'] ?? $target['CE_L'] ?? $audit['CE_target_L'] ?? 0);
    $ce_tot_i = (float) ($target['CE_total_I'] ?? $target['CE_I'] ?? $audit['CE_target_I'] ?? 0);
    $ignored_l = !empty($target['CE_incremental_ignored_weaker_L']);
    $ignored_i = !empty($target['CE_incremental_ignored_weaker_I']);

    return [
        'inherent' => [
            'L' => (int) ($inherent['L'] ?? 0),
            'I' => (int) ($inherent['I'] ?? 0),
            'score' => (float) ($inherent['score_display'] ?? $inherent['score'] ?? 0),
            'summary' => sprintf(
                'L=%d, I=%d → %s',
                (int) ($inherent['L'] ?? 0),
                (int) ($inherent['I'] ?? 0),
                (string) (int) round((float) ($inherent['score_display'] ?? $inherent['score'] ?? 0))
            ),
        ],
        'current' => [
            'CE_L' => $ce_cur_l,
            'CE_I' => $ce_cur_i,
            'CE_display' => ce_format_ce_percent($ce_cur_l) . ' / ' . ce_format_ce_percent($ce_cur_i),
            'L' => (int) ($current['L'] ?? 0),
            'I' => (int) ($current['I'] ?? 0),
            'score' => (float) ($current['score_display'] ?? $current['score'] ?? 0),
            'summary' => sprintf(
                'CE: %s / %s → L=%d, I=%d → %s',
                ce_format_ce_percent($ce_cur_l),
                ce_format_ce_percent($ce_cur_i),
                (int) ($current['L'] ?? 0),
                (int) ($current['I'] ?? 0),
                (string) (int) round((float) ($current['score_display'] ?? $current['score'] ?? 0))
            ),
        ],
        'planned' => [
            'CE_incremental_L' => $ce_inc_l,
            'CE_incremental_I' => $ce_inc_i,
            'delta_display' => ce_format_signed_ce_delta($ce_inc_l) . ' / ' . ce_format_signed_ce_delta($ce_inc_i),
            'ignored_weaker_L' => $ignored_l,
            'ignored_weaker_I' => $ignored_i,
            'degradation_allowed' => ce_target_degradation_allowed(),
            'notes' => array_values(array_filter([
                $ignored_l ? 'Weaker planned likelihood CE ignored (degradation disabled).' : null,
                $ignored_i ? 'Weaker planned impact CE ignored (degradation disabled).' : null,
            ])),
        ],
        'target' => [
            'CE_total_L' => $ce_tot_l,
            'CE_total_I' => $ce_tot_i,
            'CE_display' => ce_format_ce_percent($ce_tot_l) . ' / ' . ce_format_ce_percent($ce_tot_i),
            'L' => (int) ($target['L'] ?? 0),
            'I' => (int) ($target['I'] ?? 0),
            'score' => (float) ($target['score_display'] ?? $target['score'] ?? 0),
            'summary' => sprintf(
                'CE total: %s / %s → L=%d, I=%d → %s',
                ce_format_ce_percent($ce_tot_l),
                ce_format_ce_percent($ce_tot_i),
                (int) ($target['L'] ?? 0),
                (int) ($target['I'] ?? 0),
                (string) (int) round((float) ($target['score_display'] ?? $target['score'] ?? 0))
            ),
        ],
        'formula' => [
            'base' => 'L₀/I₀ inherent assessment',
            'accumulation' => 'CE_target = 1 − (1 − CE_current)(1 − CE_incremental) per axis; additive when degradation + negative Δ',
            'score' => 'Risk = snapped(L) × snapped(I) on 1–25 matrix',
        ],
    ];
}
