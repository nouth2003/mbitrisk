<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_risk_scoring.php';

/**
 * Recompute inherent / current / target from control row sets (pure; mirrors get_risk_scores CE path).
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array{inherent: array, current: array, target: array}
 */
function ce_recompute_from_controls(
    int $classicL,
    int $classicI,
    array $current_controls,
    array $planned_controls
): array {
    $classicL = max(1, min(5, $classicL));
    $classicI = max(1, min(5, $classicI));

    $inherent = ce_build_leg($classicL, $classicI, 0.0, 0.0, false);
    $has_current = !empty($current_controls);
    $has_planned = !empty($planned_controls);

    $ce_current_L = $has_current
        ? (float) ce_compute_ce($current_controls, 'likelihood', ['mode' => CE_COMPUTE_MODE_PRODUCT])
        : 0.0;
    $ce_current_I = $has_current
        ? (float) ce_compute_ce($current_controls, 'impact', ['mode' => CE_COMPUTE_MODE_PRODUCT])
        : 0.0;

    if (!$has_current) {
        $current = array_merge($inherent, ['source' => 'inherent_no_controls']);
    } else {
        $current = ce_build_leg($classicL, $classicI, $ce_current_L, $ce_current_I, true);
        $current['source'] = 'control_effectiveness';
    }

    if (!function_exists('ce_target_degradation_allowed')) {
        require_once __DIR__ . '/ce_target_policy.php';
    }
    $allow_degradation = ce_target_degradation_allowed();
    $incrL_detail = $has_planned
        ? ce_compute_ce_incremental_detail($current_controls, $planned_controls, 'likelihood', $allow_degradation)
        : ce_incremental_axis_detail_empty();
    $incrI_detail = $has_planned
        ? ce_compute_ce_incremental_detail($current_controls, $planned_controls, 'impact', $allow_degradation)
        : ce_incremental_axis_detail_empty();

    $target = ce_build_target_leg_accumulated(
        $classicL,
        $classicI,
        $ce_current_L,
        $ce_current_I,
        (float) $incrL_detail['incremental'],
        (float) $incrI_detail['incremental'],
        $has_planned,
        (bool) $incrL_detail['ignored_weaker'],
        (bool) $incrI_detail['ignored_weaker'],
        $allow_degradation
    );

    return [
        'inherent' => $inherent,
        'current' => $current,
        'target' => $target,
    ];
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function ce_analysis_clone_controls(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $out[] = [
            'control_id' => (int) ($row['control_id'] ?? 0),
            'effectiveness_likelihood' => (float) ($row['effectiveness_likelihood'] ?? 0),
            'effectiveness_impact' => (float) ($row['effectiveness_impact'] ?? 0),
            'status' => isset($row['status']) ? (string) $row['status'] : 'current',
        ];
    }

    return $out;
}

/**
 * @return array<string, mixed>|false
 */
function ce_analysis_load_base(int $risk_id)
{
    if (!function_exists('ce_guard_wrap')) {
        require_once realpath(__DIR__ . '/ce_guard.php');
    }

    return ce_guard_wrap(
        'ce_analysis_load_base',
        static fn () => ce_analysis_load_base_compute($risk_id),
        [$risk_id],
        CE_PROFILER_TAG_CE_CORE
    );
}

/**
 * @return array<string, mixed>|false
 */
function ce_analysis_load_base_compute(int $risk_id)
{
    $scores = get_risk_scores($risk_id);
    if ($scores === false) {
        return false;
    }

    $internal_id = (int) $scores['internal_id'];
    $controls = ce_load_control_effectiveness($internal_id);
    $classicL = (int) $scores['inherent']['L'];
    $classicI = (int) $scores['inherent']['I'];
    $current = ce_analysis_clone_controls($controls['current']);
    $planned = ce_analysis_clone_controls($controls['planned']);

    return [
        'classicL' => $classicL,
        'classicI' => $classicI,
        'current_controls' => $current,
        'planned_controls' => $planned,
        'baseline' => ce_recompute_from_controls($classicL, $classicI, $current, $planned),
    ];
}

/**
 * @param array<int, array<string, mixed>> $current
 * @param array<int, array<string, mixed>> $planned
 * @return array{current: array, planned: array}
 */
function ce_analysis_apply_scenario(array $current, array $planned, array $scenario): array
{
    $current = ce_analysis_clone_controls($current);
    $planned = ce_analysis_clone_controls($planned);

    $type = (string) ($scenario['type'] ?? '');

    switch ($type) {
        case 'scale_all':
            $delta = (float) ($scenario['value'] ?? 0);
            if ($delta > 1.0) {
                $delta /= 100.0;
            }
            foreach ($current as &$row) {
                $row['effectiveness_likelihood'] = max(0.0, min(1.0, (float) $row['effectiveness_likelihood'] + $delta));
                $row['effectiveness_impact'] = max(0.0, min(1.0, (float) $row['effectiveness_impact'] + $delta));
            }
            unset($row);
            foreach ($planned as &$row) {
                $row['effectiveness_likelihood'] = max(0.0, min(1.0, (float) $row['effectiveness_likelihood'] + $delta));
                $row['effectiveness_impact'] = max(0.0, min(1.0, (float) $row['effectiveness_impact'] + $delta));
            }
            unset($row);
            break;

        case 'remove_control':
            $remove_id = (int) ($scenario['control_id'] ?? 0);
            $current = array_values(array_filter($current, static function ($row) use ($remove_id) {
                return (int) ($row['control_id'] ?? 0) !== $remove_id;
            }));
            $planned = array_values(array_filter($planned, static function ($row) use ($remove_id) {
                return (int) ($row['control_id'] ?? 0) !== $remove_id;
            }));
            break;

        case 'add_control':
            $control = $scenario['control'] ?? null;
            if (is_array($control)) {
                $row = [
                    'control_id' => (int) ($control['control_id'] ?? 0),
                    'effectiveness_likelihood' => max(0.0, min(1.0, (float) ($control['effectiveness_likelihood'] ?? 0))),
                    'effectiveness_impact' => max(0.0, min(1.0, (float) ($control['effectiveness_impact'] ?? 0))),
                    'status' => ($control['status'] ?? 'current') === 'planned' ? 'planned' : 'current',
                ];
                if ($row['status'] === 'planned') {
                    $planned[] = $row;
                } else {
                    $current[] = $row;
                }
            }
            break;

        default:
            break;
    }

    return [
        'current' => $current,
        'planned' => $planned,
    ];
}

function ce_analysis_delta_percent(float $delta, float $baseline): ?float
{
    if (abs($baseline) < 1e-9) {
        return $delta === 0.0 ? 0.0 : null;
    }

    return round(($delta / $baseline) * 100.0, 4);
}

function ce_analysis_row_has_effectiveness(array $row): bool
{
    $el = (float) ($row['effectiveness_likelihood'] ?? 0);
    $ei = (float) ($row['effectiveness_impact'] ?? 0);

    return $el > 0.0 || $ei > 0.0;
}

/**
 * Scenario simulation (read-only DB for base load; no writes).
 *
 * @param array<int, array<string, mixed>> $scenarios
 * @return array<int, array<string, mixed>>
 */
function ce_simulate_scenarios(int $risk_id, array $scenarios): array
{
    $base = ce_analysis_load_base($risk_id);
    if ($base === false) {
        return [];
    }

    $classicL = (int) $base['classicL'];
    $classicI = (int) $base['classicI'];
    $baseline_target = (float) $base['baseline']['target']['score'];
    $results = [];

    foreach ($scenarios as $scenario) {
        if (!is_array($scenario)) {
            continue;
        }

        $name = (string) ($scenario['name'] ?? 'scenario');
        $sets = ce_analysis_apply_scenario(
            $base['current_controls'],
            $base['planned_controls'],
            $scenario
        );

        $pipeline = ce_recompute_from_controls(
            $classicL,
            $classicI,
            $sets['current'],
            $sets['planned']
        );

        $current_score = (float) $pipeline['current']['score'];
        $target_score = (float) $pipeline['target']['score'];
        $delta_score = round($target_score - $baseline_target, 6);

        $results[] = [
            'scenario' => $name,
            'current_score' => $current_score,
            'target_score' => $target_score,
            'delta_score' => $delta_score,
            'delta_percent' => ce_analysis_delta_percent($delta_score, $baseline_target),
        ];
    }

    return $results;
}

/**
 * Rank current controls by marginal contribution (raw current score).
 *
 * @return array<int, array<string, mixed>>
 */
function ce_rank_control_contribution(int $risk_id): array
{
    $base = ce_analysis_load_base($risk_id);
    if ($base === false) {
        return [];
    }

    $classicL = (int) $base['classicL'];
    $classicI = (int) $base['classicI'];
    $all_current = $base['current_controls'];
    $planned = $base['planned_controls'];
    $baseline_score = (float) $base['baseline']['current']['score'];

    $rows = [];
    foreach ($all_current as $row) {
        $control_id = (int) ($row['control_id'] ?? 0);
        if ($control_id <= 0) {
            continue;
        }
        if (!ce_analysis_row_has_effectiveness($row)) {
            continue;
        }

        $without = array_values(array_filter($all_current, static function ($r) use ($control_id) {
            return (int) ($r['control_id'] ?? 0) !== $control_id;
        }));

        $recomputed = ce_recompute_from_controls($classicL, $classicI, $without, $planned);
        $new_score = (float) $recomputed['current']['score'];
        $contribution_score = round($new_score - $baseline_score, 6);

        $rows[] = [
            'control_id' => $control_id,
            'contribution_score' => $contribution_score,
        ];
    }

    usort($rows, static function ($a, $b) {
        return $b['contribution_score'] <=> $a['contribution_score'];
    });

    $positive_sum = 0.0;
    foreach ($rows as $r) {
        if ($r['contribution_score'] > 0) {
            $positive_sum += $r['contribution_score'];
        }
    }

    $rank = 1;
    foreach ($rows as &$row) {
        $row['rank'] = $rank++;
        $row['contribution_percent'] = ($positive_sum > 0.0 && $row['contribution_score'] > 0)
            ? round(($row['contribution_score'] / $positive_sum) * 100.0, 4)
            : 0.0;
    }
    unset($row);

    return $rows;
}

/**
 * Sensitivity of raw score to continuous L vs I (post-CE current continuous baseline).
 *
 * @return array<string, mixed>|false
 */
function ce_analyze_sensitivity(int $risk_id, float $delta = 0.1)
{
    $scores = get_risk_scores($risk_id);
    if ($scores === false) {
        return false;
    }

    $delta = max(0.0, min(1.0, $delta));
    $multiplier = 1.0 + $delta;

    $current = $scores['current'];
    $l_base = (float) $current['continuous_L'];
    $i_base = (float) $current['continuous_I'];

    $baseline_leg = ce_finalize_leg_from_continuous($l_base, $i_base, 0.0, 0.0, false);
    $baseline_score = (float) $baseline_leg['score'];

    $leg_l_up = ce_finalize_leg_from_continuous($l_base * $multiplier, $i_base, 0.0, 0.0, false);
    $leg_i_up = ce_finalize_leg_from_continuous($l_base, $i_base * $multiplier, 0.0, 0.0, false);

    $score_l_up = (float) $leg_l_up['score'];
    $score_i_up = (float) $leg_i_up['score'];

    $sensitivity_l = round($score_l_up - $baseline_score, 6);
    $sensitivity_i = round($score_i_up - $baseline_score, 6);

    $dominant = 'balanced';
    if (abs($sensitivity_l - $sensitivity_i) > 1e-9) {
        $dominant = abs($sensitivity_l) > abs($sensitivity_i) ? 'L' : 'I';
    }

    $ratio = null;
    if (abs($sensitivity_i) > 1e-9) {
        $ratio = round($sensitivity_l / $sensitivity_i, 6);
    }

    return [
        'sensitivity_L' => $sensitivity_l,
        'sensitivity_I' => $sensitivity_i,
        'dominant' => $dominant,
        'ratio' => $ratio,
    ];
}
