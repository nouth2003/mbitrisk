<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_risk_simulation.php';
require_once __DIR__ . '/ce_compute_ce.php';

/**
 * P6.1b — Target tab guided planning: preview, validation, explain, confidence.
 */

/**
 * @param array<int|string, array<string, mixed>> $ce_planned
 * @return array<int, array<string, mixed>>
 */
function ce_target_planning_overlay_ce_planned(array $rows, array $ce_planned, int $internal_id): array
{
    if (!function_exists('ce_ui_parse_post_row_values')) {
        require_once __DIR__ . '/ce_risk_scoring_ui.php';
    }

    $by_id = [];
    foreach ($rows as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $by_id[$cid] = $row;
        }
    }

    foreach ($ce_planned as $control_id_raw => $values) {
        if (!is_array($values)) {
            continue;
        }
        $parsed = ce_ui_parse_post_row_values($values, $internal_id);
        if ($parsed === null) {
            continue;
        }
        $cid = (int) $control_id_raw;
        if ($cid <= 0) {
            continue;
        }
        $row = $by_id[$cid] ?? ['control_id' => $cid, 'status' => 'planned', 'risk_id' => $internal_id];
        $row['effectiveness_likelihood'] = $parsed['el'];
        $row['effectiveness_impact'] = $parsed['ei'];
        if (function_exists('ce_li_has_split_columns') && ce_li_has_split_columns()) {
            $row['ce_likelihood'] = $parsed['el'];
            $row['ce_impact'] = $parsed['ei'];
        }
        $by_id[$cid] = $row;
    }

    return array_values($by_id);
}

/**
 * Recompute target CE fractions from draft planned controls (preview-only).
 *
 * @param array<int|string, array<string, mixed>>|null $ce_planned
 * @return array{ce_target_L: float, ce_target_I: float, planned_controls: array<int, array<string, mixed>>}|false
 */
function ce_target_planning_resolve_target_ce(
    int $display_id,
    ?array $ce_planned = null,
    ?float $ce_l_override = null,
    ?float $ce_i_override = null
) {
    if (!function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    if (!function_exists('ce_p5_merge_target_controls')) {
        require_once __DIR__ . '/ce_risk_controls_engine.php';
    }
    if (!function_exists('ce_risk_current_controls_locked')) {
        require_once __DIR__ . '/ce_risk_validation.php';
    }
    if (!function_exists('ce_target_degradation_allowed')) {
        require_once __DIR__ . '/ce_target_policy.php';
    }
    if (!function_exists('CE_CONTROL_STATE_PLANNED')) {
        require_once __DIR__ . '/ce_control_lifecycle.php';
    }

    $scores = get_risk_scores($display_id);
    if ($scores === false) {
        return false;
    }

    $internal = (int) ($scores['internal_id'] ?? 0);
    $audit = (array) ($scores['audit'] ?? []);
    $ce_current_l = (float) ($audit['CE_current_L'] ?? 0);
    $ce_current_i = (float) ($audit['CE_current_I'] ?? 0);

    $loaded = ce_load_control_effectiveness($internal);
    $current_controls = $loaded['current'];
    $planned_controls = $loaded['planned'];

    if (function_exists('ce_proposal_merge_into_planned_controls')) {
        require_once __DIR__ . '/control_proposal_engine.php';
        $planned_controls = ce_proposal_merge_into_planned_controls($display_id, $planned_controls);
    }

    if ($ce_planned !== null && $ce_planned !== []) {
        $planned_controls = ce_target_planning_overlay_ce_planned($loaded['planned'], $ce_planned, $internal);
        if (function_exists('ce_proposal_merge_into_planned_controls')) {
            $planned_controls = ce_proposal_merge_into_planned_controls($display_id, $planned_controls);
        }
    }

    if (function_exists('ce_p5_filter_target_only_rows')) {
        $target_only = ce_p5_filter_target_only_rows($current_controls, $planned_controls);
    } else {
        $target_only = $planned_controls;
    }

    $target_only = array_values(array_filter($target_only, static function (array $row): bool {
        $state = (string) ($row['control_state'] ?? CE_CONTROL_STATE_PLANNED);

        return ce_control_state_in_target_ce($state);
    }));

    // Phase 4: Target residual = future posture (kept current ∪ planned OCE).
    ce_p5_target_calculation_mode();

    if (!function_exists('compute_ce_pipeline_target')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }

    if ($target_only === []) {
        $ce_target_l = $ce_current_l;
        $ce_target_i = $ce_current_i;
        $planned_controls = [];
    } else {
        $future = function_exists('ce_merge_controls_for_target_future_state')
            ? ce_merge_controls_for_target_future_state($current_controls, $target_only)
            : $target_only;
        $pipe = compute_ce_pipeline_target($future);
        $ce_target_l = (float) $pipe['CE_L'];
        $ce_target_i = (float) $pipe['CE_I'];
        $planned_controls = $target_only;
    }

    if ($ce_l_override !== null) {
        $ce_target_l = max(0.0, min(1.0, $ce_l_override));
    }
    if ($ce_i_override !== null) {
        $ce_target_i = max(0.0, min(1.0, $ce_i_override));
    }

    $ce_target_l = min(CE_TARGET_CE_MAX_FRACTION, max(0.0, $ce_target_l));
    $ce_target_i = min(CE_TARGET_CE_MAX_FRACTION, max(0.0, $ce_target_i));

    return [
        'ce_target_L' => $ce_target_l,
        'ce_target_I' => $ce_target_i,
        'CE_L_target' => $ce_target_l,
        'CE_I_target' => $ce_target_i,
        'planned_controls' => $planned_controls,
        'target_only_controls' => $target_only,
        'ce_current_L' => $ce_current_l,
        'ce_current_I' => $ce_current_i,
    ];
}

/**
 * P6.1b lifecycle-aware explain payload (ISO traceability).
 *
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $resolved
 * @param array<int, string> $decision_flags
 * @return array<string, mixed>
 */
function ce_target_planning_build_lifecycle_explain(
    int $display_id,
    array $scores,
    array $resolved,
    int $current_score,
    int $target_score,
    array $decision_flags = []
): array {
    if (!function_exists('CE_CONTROL_STATE_SUGGESTED')) {
        require_once __DIR__ . '/ce_control_lifecycle.php';
    }

    $ce_before_l = (float) ($resolved['ce_current_L'] ?? ($scores['audit']['CE_current_L'] ?? 0));
    $ce_before_i = (float) ($resolved['ce_current_I'] ?? ($scores['audit']['CE_current_I'] ?? 0));
    $ce_after_l = (float) ($resolved['ce_target_L'] ?? $ce_before_l);
    $ce_after_i = (float) ($resolved['ce_target_I'] ?? $ce_before_i);

    $planned_used = [];
    foreach ((array) ($resolved['target_only_controls'] ?? []) as $row) {
        $planned_used[] = [
            'control_id' => (int) ($row['control_id'] ?? 0),
            'name' => (string) ($row['short_name'] ?? $row['title'] ?? ''),
            'control_state' => (string) ($row['control_state'] ?? CE_CONTROL_STATE_PLANNED),
            'ce_l' => round((float) ($row['effectiveness_likelihood'] ?? $row['ce_likelihood'] ?? 0), 4),
            'ce_i' => round((float) ($row['effectiveness_impact'] ?? $row['ce_impact'] ?? 0), 4),
        ];
    }

    $excluded = [];
    if (function_exists('ce_proposal_planned_rows_for_risk')) {
        require_once __DIR__ . '/control_proposal_engine.php';
        foreach (ce_proposal_planned_rows_for_risk($display_id) as $row) {
            $state = (string) ($row['control_state'] ?? CE_CONTROL_STATE_PROPOSAL);
            if (ce_control_state_in_target_ce($state)) {
                continue;
            }
            $excluded[] = [
                'control_id' => (int) ($row['control_id'] ?? 0),
                'name' => (string) ($row['title'] ?? ''),
                'control_state' => $state,
                'reason' => 'workflow_only_not_in_target_ce',
            ];
        }
    }

    if (function_exists('ce_p7_suggest_for_risk')) {
        require_once __DIR__ . '/ce_p7_control_suggestion_engine.php';
        $p7 = ce_p7_suggest_for_risk($display_id);
        if (is_array($p7)) {
            foreach ((array) ($p7['suggested_controls'] ?? []) as $s) {
                $excluded[] = [
                    'pattern_id' => (string) ($s['pattern_id'] ?? ''),
                    'name' => (string) ($s['name'] ?? ''),
                    'control_state' => CE_CONTROL_STATE_SUGGESTED,
                    'reason' => 'decision_support_only',
                ];
            }
        }
    }

    return [
        'baseline' => [
            'current_score' => $current_score,
            'current_ce_L' => round($ce_before_l, 4),
            'current_ce_I' => round($ce_before_i, 4),
        ],
        'planned_controls_used' => $planned_used,
        'excluded_controls' => $excluded,
        'ce_before' => ['L' => round($ce_before_l, 4), 'I' => round($ce_before_i, 4)],
        'ce_after' => ['L' => round($ce_after_l, 4), 'I' => round($ce_after_i, 4)],
        'target_risk' => $target_score,
        'decision_flags' => $decision_flags,
        'include_pre_approved' => ce_target_include_pre_approved_controls(),
    ];
}

/**
 * @param array<int|string, array<string, mixed>>|null $ce_planned
 * @return array<string, mixed>|false
 */
function ce_target_planning_preview(int $display_id, ?array $ce_planned = null, ?float $ce_l_override = null, ?float $ce_i_override = null)
{
    if (!function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    if (!function_exists('ce_target_degradation_allowed')) {
        require_once __DIR__ . '/ce_target_policy.php';
    }

    $scores = get_risk_scores($display_id);
    if ($scores === false) {
        return false;
    }

    $resolved = ce_target_planning_resolve_target_ce($display_id, $ce_planned, $ce_l_override, $ce_i_override);
    if ($resolved === false) {
        return false;
    }

    $classic_l = (int) ($scores['inherent']['L'] ?? 0);
    $classic_i = (int) ($scores['inherent']['I'] ?? 0);
    $audit = (array) ($scores['audit'] ?? []);
    $ce_current_l = (float) ($audit['CE_current_L'] ?? 0);
    $ce_current_i = (float) ($audit['CE_current_I'] ?? 0);
    $ce_target_l = (float) $resolved['ce_target_L'];
    $ce_target_i = (float) $resolved['ce_target_I'];

    $current_score = (int) round((float) ($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0));
    $sim = ce_risk_simulate_from_ce_fractions($classic_l, $classic_i, $ce_target_l, $ce_target_i);
    $target_score = (int) $sim['score'];
    $allow_degradation = ce_target_degradation_allowed();
    $decision_flags = [];
    if ($target_score === $current_score) {
        $decision_flags[] = 'no_change';
    }
    if ($target_score < $current_score) {
        $decision_flags[] = 'improvement';
    }
    if ($target_score > $current_score && !$allow_degradation) {
        $decision_flags[] = 'invalid_plan';
        $target_score = $current_score;
        $ce_target_l = $ce_current_l;
        $ce_target_i = $ce_current_i;
        $sim = ce_risk_simulate_from_ce_fractions($classic_l, $classic_i, $ce_target_l, $ce_target_i);
    }

    $lifecycle_explain = ce_target_planning_build_lifecycle_explain(
        $display_id,
        $scores,
        $resolved,
        $current_score,
        $target_score,
        $decision_flags
    );

    $appetite = function_exists('ce_risk_appetite_threshold') ? ce_risk_appetite_threshold() : 8.0;
    $comparison = ce_target_planning_compare($current_score, $target_score, $ce_current_l, $ce_current_i, $ce_target_l, $ce_target_i);
    $validation = ce_target_planning_validate_preview($scores, $ce_target_l, $ce_target_i, $target_score, $ce_planned);
    $explain = ce_target_planning_explain($scores, $comparison, $validation, $ce_target_l, $ce_target_i);
    if (function_exists('ce_proposal_lifecycle_explain_context')) {
        require_once __DIR__ . '/control_proposal_engine.php';
        $lifecycle = ce_proposal_lifecycle_explain_context($display_id, $current_score, $target_score);
        if (($lifecycle['narrative'] ?? '') !== '') {
            $explain['narrative'] = (string) $lifecycle['narrative'];
            $explain['summary'] = (string) $lifecycle['narrative'];
            $explain['lifecycle'] = $lifecycle;
        }
    }
    $confidence = ce_target_planning_confidence_score($scores, $resolved['planned_controls'], $ce_current_l, $ce_current_i, $ce_target_l, $ce_target_i);

    if (!function_exists('ce_risk_build_control_contributions')) {
        require_once __DIR__ . '/ce_risk_contributions.php';
    }
    $internal_id = (int) ($scores['internal_id'] ?? 0);
    $current_controls = [];
    $planned_controls = (array) ($resolved['planned_controls'] ?? []);
    if ($internal_id > 0 && function_exists('ce_load_control_effectiveness')) {
        $loaded = ce_load_control_effectiveness($internal_id);
        $current_controls = (array) ($loaded['current'] ?? []);
        if ($planned_controls === []) {
            $planned_controls = (array) ($loaded['planned'] ?? []);
        }
    }
    $contrib = ce_risk_build_control_contributions($scores, [
        'classicL' => $classic_l,
        'classicI' => $classic_i,
        'current_controls' => $current_controls,
        'planned_controls' => $planned_controls,
    ]);
    if (!empty($contrib['messaging']['message']) && ($comparison['target_score'] ?? 0) === ($comparison['current_score'] ?? 0)) {
        $explain['narrative'] = (string) $contrib['messaging']['message'];
        $explain['summary'] = (string) ($contrib['messaging']['summary'] ?? $explain['narrative']);
    }

    return [
        'risk_id' => $display_id,
        'preview' => [
            'ce_L' => round($ce_target_l, 4),
            'ce_I' => round($ce_target_i, 4),
            'ce_L_pct' => (int) round($ce_target_l * 100),
            'ce_I_pct' => (int) round($ce_target_i * 100),
            'L' => $sim['L'],
            'I' => $sim['I'],
            'score' => $target_score,
            'risk_level' => $sim['risk_level'],
            'appetite_status' => ce_target_planning_appetite_status($target_score, $appetite),
            'appetite_threshold' => $appetite,
        ],
        'comparison' => $comparison,
        'validation' => $validation,
        'explain' => $explain,
        'lifecycle_explain' => $lifecycle_explain,
        'decision_flags' => $decision_flags,
        'confidence' => $confidence,
        'control_contributions' => (array) ($contrib['control_contributions'] ?? []),
        'contribution_messaging' => (array) ($contrib['messaging'] ?? []),
        'baseline' => [
            'current_score' => $current_score,
            'current_ce_L' => round($ce_current_l, 4),
            'current_ce_I' => round($ce_current_i, 4),
            'committed_target_score' => (int) round((float) ($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0)),
        ],
    ];
}

function ce_target_planning_appetite_status(int $score, float $threshold): string
{
    if ($score <= $threshold) {
        return 'within';
    }
    if ($score <= $threshold + 3) {
        return 'near';
    }

    return 'above';
}

/**
 * @return array<string, mixed>
 */
function ce_target_planning_compare(
    int $current_score,
    int $target_score,
    float $ce_current_l,
    float $ce_current_i,
    float $ce_target_l,
    float $ce_target_i
): array {
    $reduction = $target_score - $current_score;
    $allow_degradation = function_exists('ce_target_degradation_allowed') && ce_target_degradation_allowed();

    if ($target_score < $current_score) {
        $status = 'improvement_valid';
        $status_label = 'Improvement: VALID';
    } elseif ($target_score === $current_score) {
        $status = 'no_improvement';
        $status_label = 'No improvement';
    } elseif ($allow_degradation) {
        $status = 'degradation_allowed';
        $status_label = 'Target above current (degradation allowed)';
    } else {
        $status = 'invalid_degradation_blocked';
        $status_label = 'Invalid (degradation blocked)';
    }

    return [
        'current_score' => $current_score,
        'target_score' => $target_score,
        'reduction' => $reduction,
        'status' => $status,
        'status_label' => $status_label,
        'ce_delta_L' => round($ce_target_l - $ce_current_l, 4),
        'ce_delta_I' => round($ce_target_i - $ce_current_i, 4),
    ];
}

/**
 * @param array<string, mixed> $scores
 * @param array<int|string, array<string, mixed>>|null $ce_planned
 * @return array<string, mixed>
 */
function ce_target_planning_validate_preview(
    array $scores,
    float $ce_target_l,
    float $ce_target_i,
    int $target_score,
    ?array $ce_planned = null
): array {
    if (!function_exists('ce_risk_validate_target_integrity')) {
        require_once __DIR__ . '/ce_risk_validation.php';
    }

    $audit = (array) ($scores['audit'] ?? []);
    $ce_current_l = (float) ($audit['CE_current_L'] ?? 0);
    $ce_current_i = (float) ($audit['CE_current_I'] ?? 0);
    $current_score = (int) round((float) ($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0));
    $allow_degradation = function_exists('ce_target_degradation_allowed') && ce_target_degradation_allowed();
    $manual_target = (($scores['target']['source'] ?? '') === 'manual_override');

    $blocked = [];
    $warnings = [];

    if ($manual_target) {
        $warnings[] = 'Manual target override detected; CE-only consistency cannot be guaranteed.';
    }

    if (!$allow_degradation) {
        if ($ce_target_l + 1e-9 < $ce_current_l || $ce_target_i + 1e-9 < $ce_current_i) {
            $blocked[] = 'Planned controls reduce effectiveness and are not allowed';
        }
    }

    $locked_msg = ce_target_planning_validate_locked_controls($scores, $ce_planned);
    if ($locked_msg !== null) {
        $blocked[] = $locked_msg;
    }

    if ($target_score === $current_score) {
        $msg = 'No effective risk reduction detected';
        if (ce_target_planning_block_no_improvement()) {
            $blocked[] = $msg;
        } else {
            $warnings[] = $msg;
        }
    }

    $integrity = ce_risk_validate_target_integrity(
        (array) ($scores['current'] ?? []),
        [
            'score' => $target_score,
            'CE_total_L' => $ce_target_l,
            'CE_total_I' => $ce_target_i,
        ],
        $ce_current_l,
        $ce_current_i,
        $allow_degradation,
        $manual_target
    );
    foreach ($integrity['warnings'] as $w) {
        if (!in_array($w, $warnings, true) && !in_array($w, $blocked, true)) {
            $warnings[] = $w;
        }
    }

    return [
        'allowed' => $blocked === [],
        'blocked' => $blocked !== [],
        'blocked_messages' => $blocked,
        'warnings' => $warnings,
        'improved' => (bool) ($integrity['improved'] ?? false),
    ];
}

/**
 * @param array<string, mixed> $scores
 * @param array<int|string, array<string, mixed>>|null $ce_planned
 */
function ce_target_planning_validate_locked_controls(array $scores, ?array $ce_planned = null): ?string
{
    $internal = (int) ($scores['internal_id'] ?? 0);
    if ($internal <= 0 || !function_exists('ce_risk_current_controls_locked')) {
        return null;
    }
    if (!ce_risk_current_controls_locked($internal)) {
        return null;
    }

    $current_ids = [];
    foreach ((array) (($scores['controls']['current'] ?? []) ?: []) as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $current_ids[$cid] = $cid;
        }
    }
    if ($current_ids === []) {
        $loaded = ce_load_control_effectiveness($internal);
        foreach ($loaded['current'] as $row) {
            $cid = (int) ($row['control_id'] ?? 0);
            if ($cid > 0) {
                $current_ids[$cid] = $cid;
            }
        }
    }

    $planned_ids = [];
    foreach ((array) (($scores['controls']['planned'] ?? [])) as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $planned_ids[$cid] = $cid;
        }
    }
    if ($ce_planned !== null) {
        foreach (array_keys($ce_planned) as $cid) {
            $id = (int) $cid;
            if ($id > 0) {
                $planned_ids[$id] = $id;
            }
        }
    }

    foreach ($current_ids as $cid) {
        if (!isset($planned_ids[$cid])) {
            return 'Locked controls must be included in target plan';
        }
    }

    return null;
}

function ce_target_planning_block_no_improvement(): bool
{
    if (function_exists('get_setting')) {
        return get_setting('ce_target_block_no_improvement') === '1';
    }

    return false;
}

/**
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $comparison
 * @param array<string, mixed> $validation
 * @return array{narrative: string, summary: string}
 */
function ce_target_planning_explain(
    array $scores,
    array $comparison,
    array $validation,
    float $ce_target_l,
    float $ce_target_i
): array {
    $current = (int) ($comparison['current_score'] ?? 0);
    $target = (int) ($comparison['target_score'] ?? 0);
    $audit = (array) ($scores['audit'] ?? []);
    $ce_cur_l = (float) ($audit['CE_current_L'] ?? 0);
    $ce_cur_i = (float) ($audit['CE_current_I'] ?? 0);
    $delta_l = round(($ce_target_l - $ce_cur_l) * 100);
    $delta_i = round(($ce_target_i - $ce_cur_i) * 100);

    if (!empty($validation['blocked_messages'])) {
        $narrative = 'Planned controls were rejected because they reduce effectiveness compared to current controls.';
        if (in_array('Locked controls must be included in target plan', $validation['blocked_messages'], true)) {
            $narrative = 'Locked controls must remain in the target plan after approval.';
        }

        return ['narrative' => $narrative, 'summary' => $narrative];
    }

    if ($target < $current) {
        $axis = abs($delta_l) >= abs($delta_i) ? 'likelihood' : 'impact';
        $pct = $axis === 'likelihood' ? $delta_l : $delta_i;
        $narrative = sprintf(
            'This target plan reduces risk from %d → %d due to improved %s controls (+%d%%).',
            $current,
            $target,
            $axis,
            (int) $pct
        );

        return ['narrative' => $narrative, 'summary' => $narrative];
    }

    if ($target === $current) {
        $narrative = 'No effective improvement detected → target remains equal to current due to non-degradation policy.';

        return ['narrative' => $narrative, 'summary' => $narrative];
    }

    $narrative = sprintf(
        'Target score %d is above current %d; adjust planned control effectiveness before commit.',
        $target,
        $current
    );

    return ['narrative' => $narrative, 'summary' => $narrative];
}

/**
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array{score: int, level: string, label: string}
 */
function ce_target_planning_confidence_score(
    array $scores,
    array $planned_controls,
    float $ce_current_l,
    float $ce_current_i,
    float $ce_target_l,
    float $ce_target_i
): array {
    $ce_gain_l = max(0.0, $ce_target_l - $ce_current_l);
    $ce_gain_i = max(0.0, $ce_target_i - $ce_current_i);
    $gain = ($ce_gain_l + $ce_gain_i) / 2.0;

    $new_controls = 0;
    $current_ids = [];
    foreach ((array) ($scores['controls']['current'] ?? []) as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $current_ids[$cid] = true;
        }
    }
    foreach ($planned_controls as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0 && !isset($current_ids[$cid])) {
            $new_controls++;
        }
    }

    $score = 50;
    $score += (int) round(min(30.0, $gain * 120.0));
    $score -= min(15, $new_controls * 3);
    if ($ce_target_l >= $ce_current_l && $ce_target_i >= $ce_current_i) {
        $score += 5;
    }
    $score = max(5, min(98, $score));

    if ($score > 80) {
        $level = 'high';
        $label = 'High confidence';
    } elseif ($score >= 50) {
        $level = 'medium';
        $label = 'Medium confidence';
    } else {
        $level = 'low';
        $label = 'Low confidence (risky plan)';
    }

    return [
        'score' => $score,
        'level' => $level,
        'label' => $label,
    ];
}

/**
 * Server-side commit gate for saveTargetRisk.
 *
 * @param array<string, mixed> $target_post
 * @return array{allowed: bool, messages: array<int, string>}
 */
function ce_target_planning_validate_commit(int $display_id, array $target_post): array
{
    $ce_planned = isset($target_post['ce_planned']) && is_array($target_post['ce_planned'])
        ? $target_post['ce_planned']
        : null;

    if ($ce_planned === null || $ce_planned === []) {
        return ['allowed' => true, 'messages' => [], 'preview' => null];
    }

    $internal = function_exists('get_internal_risk_id') ? get_internal_risk_id($display_id) : 0;
    if ($internal > 0) {
        if (!function_exists('risk_treatment_get_behavior')) {
            require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
        }
        $behavior = risk_treatment_get_behavior(risk_treatment_get_strategy($internal));
        if (empty($behavior['allow_controls'])) {
            return [
                'allowed' => false,
                'messages' => ['Controls can only be edited when treatment strategy is Mitigate.'],
                'preview' => null,
            ];
        }
    }

    $preview = ce_target_planning_preview($display_id, $ce_planned);
    if ($preview === false) {
        return ['allowed' => false, 'messages' => ['Unable to validate target plan.']];
    }

    $validation = (array) ($preview['validation'] ?? []);
    $messages = array_merge(
        (array) ($validation['blocked_messages'] ?? []),
        (array) ($validation['warnings'] ?? [])
    );

    return [
        'allowed' => !empty($validation['allowed']),
        'messages' => $messages,
        'preview' => $preview,
    ];
}
