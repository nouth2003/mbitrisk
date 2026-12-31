<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_layered_3d_matrix.php';

/**
 * P6 — Decision intelligence: sensitivity, ranking, scenarios, multi-option paths.
 */

/**
 * @return array{L: int, I: int, score: int, ce_L: float, ce_I: float, risk_level: string}
 */
function ce_risk_simulate_from_ce_fractions(int $classic_l, int $classic_i, float $ce_l, float $ce_i): array
{
    if (!function_exists('ce_build_leg')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $ce_l = max(0.0, min(1.0, $ce_l));
    $ce_i = max(0.0, min(1.0, $ce_i));
    $leg = ce_build_leg($classic_l, $classic_i, $ce_l, $ce_i, true);
    $score = (int) round((float) ($leg['score_display'] ?? $leg['score'] ?? 0));

    return [
        'L' => (int) ($leg['L'] ?? 1),
        'I' => (int) ($leg['I'] ?? 1),
        'score' => max(1, $score),
        'ce_L' => $ce_l,
        'ce_I' => $ce_i,
        'risk_level' => ce_layered_risk_level((float) $score),
    ];
}

/**
 * @param array<string, mixed> $scores
 * @return array<int, array<string, mixed>>
 */
function ce_risk_sensitivity_analysis(array $scores, int $step_percent = 20): array
{
    $classic_l = (int) ($scores['inherent']['L'] ?? 0);
    $classic_i = (int) ($scores['inherent']['I'] ?? 0);
    if ($classic_l < 1 || $classic_i < 1) {
        return [];
    }

    $audit = (array) ($scores['audit'] ?? []);
    $ce_l = (float) ($audit['CE_current_L'] ?? 0);
    $ce_i = (float) ($audit['CE_current_I'] ?? 0);
    $cur_score = (int) round((float) ($scores['current']['score'] ?? 0));
    $step = max(1, min(50, $step_percent)) / 100.0;
    $rows = [];

    foreach (['likelihood' => $ce_l, 'impact' => $ce_i] as $axis => $cur_ce) {
        $to_ce = min(1.0, $cur_ce + $step);
        if ($to_ce <= $cur_ce + 1e-9) {
            continue;
        }
        $try_l = $axis === 'likelihood' ? $to_ce : $ce_l;
        $try_i = $axis === 'impact' ? $to_ce : $ce_i;
        $sim = ce_risk_simulate_from_ce_fractions($classic_l, $classic_i, $try_l, $try_i);
        $rows[] = [
            'axis' => $axis,
            'from_ce' => round($cur_ce, 4),
            'to_ce' => round($to_ce, 4),
            'from_score' => $cur_score,
            'to_score' => $sim['score'],
            'delta' => $sim['score'] - $cur_score,
            'summary' => sprintf(
                'Improving %s CE from %s%% → %s%% reduces risk from %d → %d',
                $axis === 'likelihood' ? 'Likelihood' : 'Impact',
                (string) round($cur_ce * 100),
                (string) round($to_ce * 100),
                $cur_score,
                $sim['score']
            ),
        ];
    }

    usort($rows, static fn ($a, $b) => ($a['delta'] ?? 0) <=> ($b['delta'] ?? 0));

    return $rows;
}

/**
 * @param array<string, mixed> $scores
 * @param array<int, array<string, mixed>> $current_controls
 * @return array{ranking: array<int, array<string, mixed>>, low_value: array<int, array<string, mixed>>, conclusion: string}
 */
function ce_risk_control_contribution_ranking(array $scores, array $current_controls, float $low_threshold = 1.0): array
{
    $classic_l = (int) ($scores['inherent']['L'] ?? 0);
    $classic_i = (int) ($scores['inherent']['I'] ?? 0);
    if (!function_exists('ce_intelligence_control_attribution')) {
        require_once __DIR__ . '/ce_risk_intelligence.php';
    }

    $attribution = ce_intelligence_control_attribution($classic_l, $classic_i, $current_controls, 'current');
    $ranking = $attribution;
    usort($ranking, static fn ($a, $b) => ($b['risk_delta'] ?? 0) <=> ($a['risk_delta'] ?? 0));

    $low_value = [];
    foreach ($ranking as $row) {
        if ((float) ($row['risk_delta'] ?? 0) < $low_threshold) {
            $low_value[] = array_merge($row, [
                'flag' => 'Low impact – consider optimization or removal',
            ]);
        }
    }

    $top = $ranking[0] ?? null;
    $conclusion = $top !== null && (int) ($top['risk_delta'] ?? 0) > 0
        ? sprintf('Top contributor: %s (reduces risk by %d)', (string) ($top['name'] ?? ''), (int) $top['risk_delta'])
        : 'No single control dominates risk reduction.';

    return [
        'ranking' => $ranking,
        'low_value' => $low_value,
        'conclusion' => $conclusion,
    ];
}

/**
 * @param array<string, mixed> $scores
 * @return array<int, array<string, mixed>>
 */
function ce_risk_build_whatif_scenarios(array $scores): array
{
    $classic_l = (int) ($scores['inherent']['L'] ?? 0);
    $classic_i = (int) ($scores['inherent']['I'] ?? 0);
    $audit = (array) ($scores['audit'] ?? []);
    $ce_l = (float) ($audit['CE_current_L'] ?? 0);
    $ce_i = (float) ($audit['CE_current_I'] ?? 0);
    $cur_score = (int) round((float) ($scores['current']['score'] ?? 0));

    $scenarios = [];

    $fail_l = max(0.0, $ce_l - 0.2);
    $fail_i = max(0.0, $ce_i - 0.2);
    $fail = ce_risk_simulate_from_ce_fractions($classic_l, $classic_i, $fail_l, $fail_i);
    $scenarios[] = [
        'id' => 'control_failure',
        'label' => 'Control failure (−20% CE)',
        'score' => $fail['score'],
        'delta_vs_current' => $fail['score'] - $cur_score,
        'summary' => sprintf('If controls degrade (−20%% CE), risk increases from %d → %d', $cur_score, $fail['score']),
    ];

    $enh_l = min(1.0, $ce_l + 0.2);
    $enh_i = min(1.0, $ce_i + 0.2);
    $enh = ce_risk_simulate_from_ce_fractions($classic_l, $classic_i, $enh_l, $enh_i);
    $scenarios[] = [
        'id' => 'control_enhancement',
        'label' => 'Control enhancement (+20% CE)',
        'score' => $enh['score'],
        'delta_vs_current' => $enh['score'] - $cur_score,
        'summary' => sprintf('If controls improve (+20%% CE), risk changes from %d → %d', $cur_score, $enh['score']),
    ];

    $part_l = max(0.0, $ce_l - 0.2);
    $part = ce_risk_simulate_from_ce_fractions($classic_l, $classic_i, $part_l, $ce_i);
    $scenarios[] = [
        'id' => 'partial_degradation_l',
        'label' => 'Partial degradation (L −20%)',
        'score' => $part['score'],
        'delta_vs_current' => $part['score'] - $cur_score,
        'summary' => sprintf('If likelihood CE drops 20%%, risk changes from %d → %d', $cur_score, $part['score']),
    ];

    return $scenarios;
}

/**
 * Multi-option paths toward appetite (non-degradation: never below current CE).
 *
 * @param array<string, mixed> $scores
 * @return array<int, array<string, mixed>>
 */
function ce_risk_build_recommendation_options(array $scores, int $classic_l, int $classic_i): array
{
    if (!function_exists('ce_risk_appetite_threshold')) {
        require_once __DIR__ . '/ce_risk_intelligence.php';
    }

    $audit = (array) ($scores['audit'] ?? []);
    $ce_l = (float) ($audit['CE_current_L'] ?? 0);
    $ce_i = (float) ($audit['CE_current_I'] ?? 0);
    $threshold = ce_risk_appetite_threshold();

    $templates = [
        [
            'id' => 'moderate',
            'label' => 'Moderate improvement (low cost)',
            'target_l' => max($ce_l, 0.70),
            'target_i' => max($ce_i, 0.50),
        ],
        [
            'id' => 'balanced',
            'label' => 'Balanced improvement',
            'target_l' => max($ce_l, 0.85),
            'target_i' => max($ce_i, 0.60),
        ],
        [
            'id' => 'aggressive',
            'label' => 'Aggressive improvement (high control strength)',
            'target_l' => max($ce_l, 0.90),
            'target_i' => max($ce_i, 0.75),
        ],
    ];

    $options = [];
    foreach ($templates as $tpl) {
        $sim = ce_risk_simulate_from_ce_fractions($classic_l, $classic_i, (float) $tpl['target_l'], (float) $tpl['target_i']);
        $options[] = [
            'id' => $tpl['id'],
            'label' => $tpl['label'],
            'CE_L' => round((float) $tpl['target_l'], 4),
            'CE_I' => round((float) $tpl['target_i'], 4),
            'estimated_risk' => $sim['score'],
            'within_appetite' => $sim['score'] <= $threshold,
            'summary' => sprintf(
                'CE L %s%%, I %s%% → risk %d',
                (string) round((float) $tpl['target_l'] * 100),
                (string) round((float) $tpl['target_i'] * 100),
                $sim['score']
            ),
        ];
    }

    return $options;
}

/**
 * Sensitivity conclusion: which axis reduces risk more per step.
 *
 * @param array<int, array<string, mixed>> $sensitivity
 */
function ce_risk_sensitivity_conclusion(array $sensitivity): string
{
    if ($sensitivity === []) {
        return 'Insufficient CE headroom for sensitivity comparison.';
    }

    $best = $sensitivity[0];
    foreach ($sensitivity as $row) {
        if (($row['delta'] ?? 0) < ($best['delta'] ?? 0)) {
            $best = $row;
        }
    }

    $axis = (string) ($best['axis'] ?? 'likelihood');
    $label = $axis === 'impact' ? 'Impact' : 'Likelihood';

    return $label . ' controls have higher marginal impact → prioritize '
        . ($axis === 'likelihood' ? 'monitoring/detection' : 'containment/recovery') . '.';
}

/**
 * @param array<string, mixed> $scores
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array<string, mixed>
 */
function ce_risk_build_decision_intelligence(
    array $scores,
    array $current_controls,
    array $planned_controls
): array {
    $classic_l = (int) ($scores['inherent']['L'] ?? 0);
    $classic_i = (int) ($scores['inherent']['I'] ?? 0);
    $audit = (array) ($scores['audit'] ?? []);
    $delta = (array) ($scores['delta'] ?? []);

    $sensitivity = ce_risk_sensitivity_analysis($scores);
    $ranking = ce_risk_control_contribution_ranking($scores, $current_controls);
    $scenarios = ce_risk_build_whatif_scenarios($scores);
    $options = ce_risk_build_recommendation_options($scores, $classic_l, $classic_i);

    $ce_tgt_l = (float) ($audit['CE_target_L'] ?? 0);
    $ce_tgt_i = (float) ($audit['CE_target_I'] ?? 0);

    if (!function_exists('ce_risk_build_control_contributions')) {
        require_once __DIR__ . '/ce_risk_contributions.php';
    }
    $contrib = ce_risk_build_control_contributions($scores, [
        'classicL' => $classic_l,
        'classicI' => $classic_i,
        'current_controls' => $current_controls,
        'planned_controls' => $planned_controls,
    ]);

    return [
        'baseline' => [
            'inherent_score' => (int) ($delta['inherent_score'] ?? 0),
            'current_score' => (int) ($delta['current_score'] ?? 0),
            'target_score' => (int) ($delta['target_score'] ?? 0),
            'CE_current_L' => (float) ($audit['CE_current_L'] ?? 0),
            'CE_current_I' => (float) ($audit['CE_current_I'] ?? 0),
            'CE_target_L' => $ce_tgt_l,
            'CE_target_I' => $ce_tgt_i,
            'classic_L' => $classic_l,
            'classic_I' => $classic_i,
        ],
        'presets' => [
            'current' => [
                'CE_L' => (float) ($audit['CE_current_L'] ?? 0),
                'CE_I' => (float) ($audit['CE_current_I'] ?? 0),
                'label' => 'Current State',
            ],
            'planned' => [
                'CE_L' => $ce_tgt_l,
                'CE_I' => $ce_tgt_i,
                'label' => 'Planned State',
            ],
            'optimized' => [
                'CE_L' => (float) ($options[0]['CE_L'] ?? $ce_tgt_l),
                'CE_I' => (float) ($options[0]['CE_I'] ?? $ce_tgt_i),
                'label' => 'Optimized (moderate path)',
            ],
            'worst_case' => [
                'CE_L' => max(0.0, (float) ($audit['CE_current_L'] ?? 0) - 0.2),
                'CE_I' => max(0.0, (float) ($audit['CE_current_I'] ?? 0) - 0.2),
                'label' => 'Worst Case (−20% CE)',
            ],
        ],
        'sensitivity' => $sensitivity,
        'sensitivity_conclusion' => ce_risk_sensitivity_conclusion($sensitivity),
        'control_ranking' => $ranking['ranking'],
        'control_contributions' => (array) ($contrib['control_contributions'] ?? []),
        'contribution_messaging' => (array) ($contrib['messaging'] ?? []),
        'contribution_validation' => (array) ($contrib['validation'] ?? []),
        'low_value_controls' => $ranking['low_value'],
        'ranking_conclusion' => $ranking['conclusion'],
        'scenarios' => $scenarios,
        'recommendation_options' => $options,
        'appetite_threshold' => function_exists('ce_risk_appetite_threshold')
            ? ce_risk_appetite_threshold()
            : 8.0,
    ];
}

/**
 * P6.4 — Structured AI-style explain sections.
 *
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $intelligence
 * @return array<string, mixed>
 */
function ce_risk_build_ai_explain_sections(array $scores, array $intelligence): array
{
    $inh = (int) round((float) ($scores['inherent']['score'] ?? 0));
    $cur = (int) round((float) ($scores['current']['score'] ?? 0));
    $tgt = (int) round((float) ($scores['target']['score'] ?? 0));
    $audit = (array) ($scores['audit'] ?? []);
    $ce_l = (float) ($audit['CE_current_L'] ?? 0);
    $ce_i = (float) ($audit['CE_current_I'] ?? 0);
    $explain = (array) ($scores['explain'] ?? []);
    $ignored = (array) ($explain['ignored_controls'] ?? []);
    $sensitivity = (array) ($intelligence['sensitivity'] ?? []);
    $ranking = (array) ($intelligence['control_ranking'] ?? []);
    $options = (array) ($intelligence['recommendation_options'] ?? []);

    $level_word = $cur <= 6 ? 'low' : ($cur <= 12 ? 'moderate' : 'high');

    $summary = sprintf(
        'This risk is currently controlled to a %s level (%d) from an inherent level of %d due to controls reducing likelihood and impact by %s%% / %s%%.',
        $level_word,
        $cur,
        $inh,
        (string) round($ce_l * 100),
        (string) round($ce_i * 100)
    );

    $drives = (string) ($intelligence['sensitivity_conclusion'] ?? '');
    if ($drives === '') {
        $res_l = (float) ($scores['inherent']['L'] ?? 0) * (1.0 - $ce_l);
        $res_i = (float) ($scores['inherent']['I'] ?? 0) * (1.0 - $ce_i);
        $drives = $res_l >= $res_i
            ? 'Likelihood remains the dominant factor contributing to residual risk.'
            : 'Impact remains the dominant factor contributing to residual risk.';
    }

    $works = 'Current controls contribute to risk reduction.';
    if ($ranking !== []) {
        $top = $ranking[0];
        $works = sprintf(
            '%s contributes most to reducing risk (−%d).',
            (string) ($top['name'] ?? 'Top control'),
            abs((int) ($top['risk_delta'] ?? 0))
        );
    }

    $not_works = $ignored !== []
        ? 'Planned controls do not improve effectiveness and were ignored: ' . implode('; ', $ignored)
        : ($tgt >= $cur
            ? 'No additional planned improvement detected at target phase.'
            : 'Planned controls improved aggregate effectiveness.');

    $next = 'Maintain current control strength and monitor effectiveness.';
    foreach ($options as $opt) {
        if (!empty($opt['within_appetite'])) {
            $next = sprintf(
                'To reach acceptable levels: %s (CE L %s%%, I %s%% → risk %d).',
                (string) ($opt['label'] ?? ''),
                (string) round(((float) ($opt['CE_L'] ?? 0)) * 100),
                (string) round(((float) ($opt['CE_I'] ?? 0)) * 100),
                (int) ($opt['estimated_risk'] ?? 0)
            );
            break;
        }
    }
    if ($next === 'Maintain current control strength and monitor effectiveness.' && $options !== []) {
        $opt = $options[count($options) - 1];
        $next = sprintf(
            'Strengthen controls toward CE L %s%%, I %s%% (est. risk %d) to approach appetite.',
            (string) round(((float) ($opt['CE_L'] ?? 0)) * 100),
            (string) round(((float) ($opt['CE_I'] ?? 0)) * 100),
            (int) ($opt['estimated_risk'] ?? 0)
        );
    }

    $why = $sensitivity !== []
        ? (string) ($intelligence['sensitivity_conclusion'] ?? '')
        : 'Improving the weaker axis yields the largest risk reduction per control investment.';

    $sections = [
        'summary' => $summary,
        'what_drives_risk' => $drives,
        'what_works' => $works,
        'what_does_not_work' => $not_works,
        'what_to_do_next' => $next,
        'why_this_matters' => $why,
    ];

    $narrative = [];
    foreach ([
        'Summary' => 'summary',
        'What drives risk' => 'what_drives_risk',
        'What works' => 'what_works',
        'What does not work' => 'what_does_not_work',
        'What to do next' => 'what_to_do_next',
        'Why this matters' => 'why_this_matters',
    ] as $title => $key) {
        $narrative[] = $title . ': ' . (string) ($sections[$key] ?? '');
    }

    return [
        'sections' => $sections,
        'narrative' => implode("\n\n", $narrative),
    ];
}

/**
 * P6 ai_explain may be a narrative string (legacy) or structured array from ce_risk_build_ai_explain_sections().
 *
 * @param mixed $ai_explain
 */
function ce_risk_ai_explain_as_text($ai_explain): string
{
    if (is_array($ai_explain)) {
        return (string) ($ai_explain['narrative'] ?? '');
    }

    return is_string($ai_explain) ? $ai_explain : '';
}

/**
 * Simulate with optional CE override; respects non-degradation vs current baseline.
 *
 * @param array<string, mixed> $scores get_risk_scores() payload
 * @return array<string, mixed>|false
 */
function ce_risk_simulate_request(array $scores, ?float $ce_l = null, ?float $ce_i = null): array|false
{
    $classic_l = (int) ($scores['inherent']['L'] ?? 0);
    $classic_i = (int) ($scores['inherent']['I'] ?? 0);
    if ($classic_l < 1 || $classic_i < 1) {
        return false;
    }

    $audit = (array) ($scores['audit'] ?? []);
    $base_l = (float) ($audit['CE_current_L'] ?? 0);
    $base_i = (float) ($audit['CE_current_I'] ?? 0);
    $sim_l = $ce_l ?? $base_l;
    $sim_i = $ce_i ?? $base_i;

    if (!function_exists('ce_target_degradation_allowed')) {
        require_once __DIR__ . '/ce_target_policy.php';
    }
    if (!ce_target_degradation_allowed()) {
        $sim_l = max($base_l, $sim_l);
        $sim_i = max($base_i, $sim_i);
    }

    $sim = ce_risk_simulate_from_ce_fractions($classic_l, $classic_i, $sim_l, $sim_i);
    $cur = (int) round((float) ($scores['current']['score'] ?? 0));
    $threshold = function_exists('ce_risk_appetite_threshold') ? ce_risk_appetite_threshold() : 8.0;

    return [
        'simulated' => $sim,
        'delta_vs_current' => $sim['score'] - $cur,
        'within_appetite' => $sim['score'] <= $threshold,
        'appetite_threshold' => $threshold,
        'non_degradation_applied' => !ce_target_degradation_allowed(),
    ];
}
