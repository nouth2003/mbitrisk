<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_compute_ce.php';

/**
 * P3 — Advanced Risk Intelligence Layer (extends P2 CE engine; default = P2 behavior).
 *
 * Control traceability, overlap-aware aggregation, what-if simulation,
 * delta analytics, decision support, appetite, audit-grade explain.
 */

const CE_OVERLAP_MODE_SETTING = 'ce_control_overlap_mode';
const CE_OVERLAP_FACTOR_SETTING = 'ce_overlap_factor';
const CE_OVERLAP_CAP_SETTING = 'ce_overlap_cap';
const CE_RISK_APPETITE_SETTING = 'ce_risk_appetite_threshold';

const CE_OVERLAP_INDEPENDENT = 'independent';
const CE_OVERLAP_CAPPED = 'capped';
const CE_OVERLAP_DIMINISHING = 'diminishing';

/**
 * @param array<string, mixed>|null $overrides keys: mode, factor, cap, appetite
 */
function ce_intelligence_test_override(?array $overrides): void
{
    if ($overrides === null) {
        unset($GLOBALS['ce_intelligence_test_override']);
        return;
    }
    $GLOBALS['ce_intelligence_test_override'] = $overrides;
}

/**
 * @return array<string, mixed>
 */
function ce_intelligence_test_config(): array
{
    return (array) ($GLOBALS['ce_intelligence_test_override'] ?? []);
}

function ce_overlap_mode(): string
{
    $cfg = ce_intelligence_test_config();
    if (isset($cfg['mode'])) {
        return (string) $cfg['mode'];
    }

    if (!function_exists('risk_calculation_should_defer_score_sort_to_php')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    if (risk_calculation_should_defer_score_sort_to_php()) {
        return CE_OVERLAP_INDEPENDENT;
    }

    if (!function_exists('get_setting')) {
        return CE_OVERLAP_INDEPENDENT;
    }
    $mode = (string) (get_setting(CE_OVERLAP_MODE_SETTING) ?? CE_OVERLAP_INDEPENDENT);
    if (!in_array($mode, [CE_OVERLAP_INDEPENDENT, CE_OVERLAP_CAPPED, CE_OVERLAP_DIMINISHING], true)) {
        return CE_OVERLAP_INDEPENDENT;
    }

    return $mode;
}

function ce_overlap_factor(): float
{
    $cfg = ce_intelligence_test_config();
    if (isset($cfg['factor'])) {
        return max(0.0, min(1.0, (float) $cfg['factor']));
    }
    if (!function_exists('get_setting')) {
        return 0.3;
    }
    $v = get_setting(CE_OVERLAP_FACTOR_SETTING);
    if ($v === null || $v === '') {
        return 0.3;
    }

    return max(0.0, min(1.0, (float) $v));
}

function ce_overlap_cap(): float
{
    $cfg = ce_intelligence_test_config();
    if (isset($cfg['cap'])) {
        return max(0.0, min(1.0, (float) $cfg['cap']));
    }
    if (!function_exists('get_setting')) {
        return 1.0;
    }
    $v = get_setting(CE_OVERLAP_CAP_SETTING);
    if ($v === null || $v === '') {
        return 1.0;
    }

    return max(0.0, min(1.0, (float) $v));
}

function ce_risk_appetite_threshold(): float
{
    $cfg = ce_intelligence_test_config();
    if (isset($cfg['appetite'])) {
        return max(1.0, (float) $cfg['appetite']);
    }
    if (!function_exists('get_setting')) {
        return 8.0;
    }
    $v = get_setting(CE_RISK_APPETITE_SETTING);
    if ($v === null || $v === '') {
        return 8.0;
    }

    return max(1.0, (float) $v);
}

/**
 * @param array<int, float> $fractions Per-control CE fractions (0–1), ordered.
 */
function ce_overlap_combine_fractions(array $fractions, ?string $mode = null, ?float $factor = null, ?float $cap = null): float
{
    $mode = $mode ?? ce_overlap_mode();
    $factor = $factor ?? ce_overlap_factor();
    $cap = $cap ?? ce_overlap_cap();

    $fractions = array_values(array_map(static fn ($f) => max(0.0, min(1.0, (float) $f)), $fractions));
    if ($fractions === []) {
        return 0.0;
    }

    if ($mode === CE_OVERLAP_INDEPENDENT) {
        return ce_risk_calc_complementary_aggregate($fractions);
    }

    if ($mode === CE_OVERLAP_CAPPED) {
        return max(0.0, min($cap, array_sum($fractions)));
    }

    // diminishing: CE_total = CE1 + CE2 * (1 - CE1 * overlap_factor), applied sequentially
    $total = 0.0;
    foreach ($fractions as $ce) {
        $total = $total + $ce * (1.0 - $total * $factor);
        $total = max(0.0, min(1.0, $total));
    }

    return $total;
}

/**
 * Aggregate CE for controls with optional overlap mode (default = P2 independent).
 *
 * @param array<int, array<string, mixed>> $controls
 * @deprecated Prefer ce_compute_ce($controls, $dimension, ['mode' => 'overlap']) — used by P-Core router.
 */
function ce_intelligence_aggregate_ce(array $controls, string $dimension): float
{
    if (ce_overlap_mode() === CE_OVERLAP_INDEPENDENT) {
        return ce_compute_aggregate_from_controls($controls, $dimension);
    }

    $fractions = [];
    foreach ($controls as $control) {
        if (empty($control['control_id']) || (int) $control['control_id'] <= 0) {
            continue;
        }
        $fractions[] = ce_row_axis_aggregate_fraction($control, $dimension);
    }

    return ce_overlap_combine_fractions($fractions);
}

/**
 * @param array<int, int> $control_ids
 * @return array<int, string>
 */
function ce_intelligence_control_names(array $control_ids): array
{
    $control_ids = array_values(array_unique(array_filter(array_map('intval', $control_ids), static fn ($id) => $id > 0)));
    if ($control_ids === []) {
        return [];
    }

    $names = [];

    if (function_exists('db_open') && function_exists('table_exists') && table_exists('framework_controls')) {
        $db = db_open();
        $ph = implode(',', array_fill(0, count($control_ids), '?'));
        $stmt = $db->prepare("SELECT id, short_name, long_name FROM framework_controls WHERE id IN ({$ph})");
        $stmt->execute($control_ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $id = (int) ($c['id'] ?? 0);
            $label = trim((string) ($c['short_name'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($c['long_name'] ?? ''));
            }
            if ($label !== '') {
                $names[$id] = $label;
            }
        }
        db_close($db);
    } elseif (function_exists('get_framework_controls')) {
        require_once __DIR__ . '/governance.php';
        $csv = implode(',', $control_ids);
        foreach (get_framework_controls($csv) as $c) {
            $id = (int) ($c['id'] ?? 0);
            $label = trim((string) ($c['short_name'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($c['long_name'] ?? ''));
            }
            if ($label !== '') {
                $names[$id] = $label;
            }
        }
    }

    foreach ($control_ids as $id) {
        if (!isset($names[$id])) {
            $names[$id] = 'Control #' . $id;
        }
    }

    return $names;
}

/**
 * @param array<string, mixed> $row
 * @return array{id: int, name: string, CE_L: float, CE_I: float}
 */
function ce_intelligence_trace_control_row(array $row, array $name_map): array
{
    $id = (int) ($row['control_id'] ?? 0);

    return [
        'id' => $id,
        'name' => (string) ($name_map[$id] ?? ('Control #' . $id)),
        'CE_L' => ce_row_axis_aggregate_fraction($row, 'likelihood'),
        'CE_I' => ce_row_axis_aggregate_fraction($row, 'impact'),
    ];
}

/**
 * Per-planned-control incremental status (applied | ignored | reduced).
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array<int, array<string, mixed>>
 */
function ce_intelligence_build_incremental_effective(
    array $current_controls,
    array $planned_controls,
    bool $allow_degradation
): array {
    $current_by_id = [];
    foreach ($current_controls as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $current_by_id[$cid] = $row;
        }
    }

    $name_map = ce_intelligence_control_names(array_map(static fn ($r) => (int) ($r['control_id'] ?? 0), $planned_controls));
    $out = [];

    foreach ($planned_controls as $planned) {
        $cid = (int) ($planned['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }

        $planned_l = ce_row_axis_aggregate_fraction($planned, 'likelihood');
        $planned_i = ce_row_axis_aggregate_fraction($planned, 'impact');
        $cur_l = isset($current_by_id[$cid]) ? ce_row_axis_aggregate_fraction($current_by_id[$cid], 'likelihood') : 0.0;
        $cur_i = isset($current_by_id[$cid]) ? ce_row_axis_aggregate_fraction($current_by_id[$cid], 'impact') : 0.0;

        $raw_l = $planned_l - $cur_l;
        $raw_i = $planned_i - $cur_i;

        $status_l = 'applied';
        $status_i = 'applied';
        $delta_l = $raw_l;
        $delta_i = $raw_i;

        if (!isset($current_by_id[$cid])) {
            $delta_l = $planned_l;
            $delta_i = $planned_i;
        } elseif ($raw_l < -1e-9 && !$allow_degradation) {
            $status_l = 'ignored';
            $delta_l = 0.0;
        } elseif ($raw_l <= 1e-9) {
            $delta_l = max(0.0, $raw_l);
            if ($raw_l < -1e-9) {
                $status_l = 'applied';
            }
        }

        if (isset($current_by_id[$cid])) {
            if ($raw_i < -1e-9 && !$allow_degradation) {
                $status_i = 'ignored';
                $delta_i = 0.0;
            } elseif ($raw_i <= 1e-9) {
                $delta_i = max(0.0, $raw_i);
            }
        }

        // Overlap reduction: marginal positive delta vs independent complement
        if (ce_overlap_mode() !== CE_OVERLAP_INDEPENDENT && $delta_l > 1e-9) {
            $marginal_l = ce_intelligence_marginal_incremental_fraction($current_controls, $planned_controls, $cid, 'likelihood', $allow_degradation);
            if ($marginal_l + 1e-9 < $delta_l) {
                $status_l = 'reduced';
                $delta_l = $marginal_l;
            }
        }
        if (ce_overlap_mode() !== CE_OVERLAP_INDEPENDENT && $delta_i > 1e-9) {
            $marginal_i = ce_intelligence_marginal_incremental_fraction($current_controls, $planned_controls, $cid, 'impact', $allow_degradation);
            if ($marginal_i + 1e-9 < $delta_i) {
                $status_i = 'reduced';
                $delta_i = $marginal_i;
            }
        }

        $status = ($status_l === 'ignored' && $status_i === 'ignored') ? 'ignored'
            : (($status_l === 'reduced' || $status_i === 'reduced') ? 'reduced' : 'applied');

        $out[] = [
            'id' => $cid,
            'name' => (string) ($name_map[$cid] ?? ('Control #' . $cid)),
            'delta_L' => round($delta_l, 4),
            'delta_I' => round($delta_i, 4),
            'raw_delta_L' => round($raw_l, 4),
            'raw_delta_I' => round($raw_i, 4),
            'planned_CE_L' => round($planned_l, 4),
            'planned_CE_I' => round($planned_i, 4),
            'current_CE_L' => round($cur_l, 4),
            'current_CE_I' => round($cur_i, 4),
            'status' => $status,
            'status_L' => $status_l,
            'status_I' => $status_i,
        ];
    }

    return $out;
}

/**
 * Marginal incremental fraction attributable to one planned control (overlap-aware).
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 */
function ce_intelligence_marginal_incremental_fraction(
    array $current_controls,
    array $planned_controls,
    int $control_id,
    string $dimension,
    bool $allow_degradation
): float {
    unset($current_controls, $allow_degradation);
    if (!function_exists('compute_ce_pipeline_axis')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }
    $with = compute_ce_pipeline_axis($planned_controls, $dimension, false);
    $without_planned = array_values(array_filter(
        $planned_controls,
        static fn ($r) => (int) ($r['control_id'] ?? 0) !== $control_id
    ));
    $without = $without_planned === []
        ? 0.0
        : compute_ce_pipeline_axis($without_planned, $dimension, false);

    return max(0.0, (float) $with - (float) $without);
}

/**
 * Risk score contribution per control (marginal removal from current set).
 *
 * @param array<int, array<string, mixed>> $controls
 * @return array<int, array{id: int, name: string, risk_delta: int}>
 */
function ce_intelligence_control_attribution(
    int $classicL,
    int $classicI,
    array $controls,
    string $phase = 'current'
): array {
    if ($controls === []) {
        return [];
    }

    $ce_l = (float) ce_compute_ce($controls, 'likelihood', ['mode' => CE_COMPUTE_MODE_OVERLAP]);
    $ce_i = (float) ce_compute_ce($controls, 'impact', ['mode' => CE_COMPUTE_MODE_OVERLAP]);
    $with = ce_build_leg($classicL, $classicI, $ce_l, $ce_i, true);
    $with_score = (int) round((float) ($with['score_display'] ?? $with['score'] ?? 0));

    $name_map = ce_intelligence_control_names(array_map(static fn ($r) => (int) ($r['control_id'] ?? 0), $controls));
    $out = [];

    foreach ($controls as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $subset = array_values(array_filter($controls, static fn ($r) => (int) ($r['control_id'] ?? 0) !== $cid));
        if ($subset === []) {
            $without_score = (int) round((float) (ce_build_leg($classicL, $classicI, 0.0, 0.0, true)['score'] ?? 0));
        } else {
            $sub_l = (float) ce_compute_ce($subset, 'likelihood', ['mode' => CE_COMPUTE_MODE_OVERLAP]);
            $sub_i = (float) ce_compute_ce($subset, 'impact', ['mode' => CE_COMPUTE_MODE_OVERLAP]);
            $leg = ce_build_leg($classicL, $classicI, $sub_l, $sub_i, true);
            $without_score = (int) round((float) ($leg['score_display'] ?? $leg['score'] ?? 0));
        }
        $risk_delta = $with_score - $without_score;

        $out[] = [
            'id' => $cid,
            'name' => (string) ($name_map[$cid] ?? ('Control #' . $cid)),
            'phase' => $phase,
            'risk_delta' => $risk_delta,
            'summary' => sprintf('%s: %+d risk', (string) ($name_map[$cid] ?? ('Control #' . $cid)), $risk_delta),
        ];
    }

    usort($out, static fn ($a, $b) => ($a['risk_delta'] ?? 0) <=> ($b['risk_delta'] ?? 0));

    return $out;
}

/**
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function ce_intelligence_build_delta(array $scores): array
{
    if (!function_exists('ce_delta_roi_from_scores')) {
        require_once __DIR__ . '/ce_delta_roi.php';
    }

    $block = ce_delta_roi_from_scores($scores);
    $d_ci = (int) ($block['current_vs_inherent'] ?? 0);
    $d_tc = (int) ($block['target_vs_current'] ?? 0);

    return [
        // Legacy signed movement (after − before) — keep for existing UI badges
        'current_vs_inherent' => $d_ci,
        'target_vs_current' => $d_tc,
        'target_vs_inherent' => (int) ($block['target_vs_inherent'] ?? 0),
        'direction' => ce_intelligence_delta_direction($d_tc),
        'direction_vs_inherent' => ce_intelligence_delta_direction($d_ci),
        'inherent_score' => (int) round((float) ($block['inherent_score'] ?? 0)),
        'current_score' => (int) round((float) ($block['current_score'] ?? 0)),
        'target_score' => (int) round((float) ($block['target_score'] ?? 0)),
        // SSOT risk reduction (before − after; positive = reduced)
        'delta_r_current' => (float) ($block['delta_r_current'] ?? 0),
        'delta_r_target' => (float) ($block['delta_r_target'] ?? 0),
        'delta_r_planned' => (float) ($block['delta_r_planned'] ?? 0),
        'formula' => (string) ($block['formula'] ?? 'ΔR = Risk_before − Risk_after (snapped score_display)'),
    ];
}

function ce_intelligence_delta_direction(int $delta): string
{
    if ($delta < 0) {
        return 'reduced';
    }
    if ($delta > 0) {
        return 'increased';
    }

    return 'unchanged';
}

/**
 * What-if: apply CE directly on inherent base (non-persisting).
 *
 * @return array<string, mixed>|false
 */
function simulate_risk_from_ce($risk_id, float $ce_L, float $ce_I, bool $internal_id = false)
{
    if (!function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $display_id = $internal_id ? get_display_risk_id((int) $risk_id) : (int) $risk_id;
    $base = get_risk_scores($display_id);
    if ($base === false) {
        return false;
    }

    $classicL = (int) ($base['inherent']['L'] ?? 0);
    $classicI = (int) ($base['inherent']['I'] ?? 0);
    if ($classicL < 1 || $classicI < 1) {
        return false;
    }

    $ce_L = max(0.0, min(1.0, $ce_L));
    $ce_I = max(0.0, min(1.0, $ce_I));

    $leg = ce_build_leg($classicL, $classicI, $ce_L, $ce_I, true);
    $score = (int) round((float) ($leg['score_display'] ?? $leg['score'] ?? 0));
    $cur = (int) round((float) (($base['current']['score_display'] ?? $base['current']['score'] ?? 0)));
    $tgt = (int) round((float) (($base['target']['score_display'] ?? $base['target']['score'] ?? 0)));

    return [
        'risk_id' => $display_id,
        'input' => ['CE_L' => $ce_L, 'CE_I' => $ce_I],
        'output' => [
            'L' => (int) ($leg['L'] ?? 0),
            'I' => (int) ($leg['I'] ?? 0),
            'risk_score' => $score,
            'delta_vs_current' => $score - $cur,
            'delta_vs_target' => $score - $tgt,
        ],
        'simulation' => [
            'input' => ['CE_L' => $ce_L, 'CE_I' => $ce_I],
            'output' => [
                'risk_score' => $score,
                'delta' => $score - $cur,
            ],
        ],
    ];
}

/**
 * Decision support: suggest CE improvements toward appetite threshold.
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function ce_intelligence_build_recommendation(array $scores, int $classicL, int $classicI): array
{
    $audit = (array) ($scores['audit'] ?? []);
    $target = (array) ($scores['target'] ?? []);
    $threshold = ce_risk_appetite_threshold();

    $ce_cur_l = (float) ($audit['CE_current_L'] ?? 0);
    $ce_cur_i = (float) ($audit['CE_current_I'] ?? 0);
    $ce_tgt_l = (float) ($target['CE_total_L'] ?? $audit['CE_target_L'] ?? $ce_cur_l);
    $ce_tgt_i = (float) ($target['CE_total_I'] ?? $audit['CE_target_I'] ?? $ce_cur_i);

    $tgt_score = (float) ($target['score_display'] ?? $target['score'] ?? 0);

    $residual_l = $classicL * (1.0 - $ce_tgt_l);
    $residual_i = $classicI * (1.0 - $ce_tgt_i);
    $weaker_axis = ($residual_l >= $residual_i) ? 'likelihood' : 'impact';

    $suggest_l = $ce_tgt_l;
    $suggest_i = $ce_tgt_i;

    if ($tgt_score > $threshold) {
        $needed = ce_intelligence_ce_for_target_score($classicL, $classicI, $threshold, $ce_tgt_l, $ce_tgt_i, $weaker_axis);
        $suggest_l = $needed['CE_L'];
        $suggest_i = $needed['CE_I'];
    } else {
        $bump = 0.1;
        if ($weaker_axis === 'likelihood') {
            $suggest_l = min(1.0, $ce_tgt_l + $bump);
        } else {
            $suggest_i = min(1.0, $ce_tgt_i + $bump);
        }
    }

    $est_leg = ce_build_leg($classicL, $classicI, $suggest_l, $suggest_i, true);
    $est_score = (int) round((float) ($est_leg['score_display'] ?? $est_leg['score'] ?? 0));

    $advice = $weaker_axis === 'likelihood'
        ? 'Increase likelihood controls (monitoring, detection)'
        : 'Increase impact controls (containment, recovery)';

    if ($tgt_score <= $threshold) {
        $advice = 'Target within appetite; maintain or strengthen ' . $weaker_axis . ' controls for resilience.';
    }

    return [
        'suggested_CE_L' => round($suggest_l, 4),
        'suggested_CE_I' => round($suggest_i, 4),
        'estimated_risk' => $est_score,
        'dominant_axis' => $weaker_axis,
        'advice' => $advice,
        'appetite_threshold' => $threshold,
    ];
}

/**
 * @return array{CE_L: float, CE_I: float}
 */
function ce_intelligence_ce_for_target_score(
    int $classicL,
    int $classicI,
    float $target_score,
    float $ce_l,
    float $ce_i,
    string $improve_axis
): array {
    $target_score = max(1.0, $target_score);
    $ce_l = max(0.0, min(1.0, $ce_l));
    $ce_i = max(0.0, min(1.0, $ce_i));

    for ($step = 0; $step <= 100; $step++) {
        $try_l = $improve_axis === 'likelihood' ? min(1.0, $ce_l + $step * 0.01) : $ce_l;
        $try_i = $improve_axis === 'impact' ? min(1.0, $ce_i + $step * 0.01) : $ce_i;
        $leg = ce_build_leg($classicL, $classicI, $try_l, $try_i, true);
        $score = (float) ($leg['score_display'] ?? $leg['score'] ?? 999);
        if ($score <= $target_score + 0.01) {
            return ['CE_L' => $try_l, 'CE_I' => $try_i];
        }
    }

    return ['CE_L' => 1.0, 'CE_I' => 1.0];
}

/**
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function ce_intelligence_build_appetite(array $scores): array
{
    $threshold = ce_risk_appetite_threshold();
    $tgt = (float) (($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0));
    $within = $tgt <= $threshold;

    return [
        'threshold' => $threshold,
        'within_appetite' => $within,
        'gap' => round($tgt - $threshold, 2),
        'target_score' => (int) round($tgt),
    ];
}

/**
 * Extend P2 explain with attribution, ignored logic, overlap notes.
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function ce_intelligence_enhance_explain(array $scores, array $context = []): array
{
    if (!function_exists('ce_build_risk_calculation_explain')) {
        require_once __DIR__ . '/ce_target_policy.php';
    }

    $explain = (array) ($scores['explain'] ?? ce_build_risk_calculation_explain($scores));
    $classicL = (int) ($context['classicL'] ?? $scores['inherent']['L'] ?? 0);
    $classicI = (int) ($context['classicI'] ?? $scores['inherent']['I'] ?? 0);
    $current_controls = (array) ($context['current_controls'] ?? []);
    $planned_controls = (array) ($context['planned_controls'] ?? []);
    $incremental = (array) ($context['incremental_effective'] ?? ($scores['controls']['incremental_effective'] ?? []));

    if (!function_exists('ce_risk_build_control_contributions')) {
        require_once realpath(__DIR__ . '/ce_risk_contributions.php');
    }
    $contrib = ce_risk_build_control_contributions($scores, [
        'classicL' => $classicL,
        'classicI' => $classicI,
        'current_controls' => $current_controls,
        'planned_controls' => $planned_controls,
    ]);
    $contribution_rows = (array) ($contrib['control_contributions'] ?? []);

    $explain['attribution'] = [
        'current' => ce_intelligence_control_attribution($classicL, $classicI, $current_controls, 'current'),
        'contributions' => $contribution_rows,
        'summary_lines' => ce_contribution_summary_lines($contribution_rows),
        'messaging' => (array) ($contrib['messaging'] ?? []),
    ];

    $ignored_lines = [];
    foreach ($incremental as $row) {
        if (($row['status'] ?? '') === 'ignored') {
            $ignored_lines[] = sprintf(
                '%s planned CE (L %s%% / I %s%%) < current (L %s%% / I %s%%) → ignored due to non-degradation policy',
                (string) ($row['name'] ?? 'Control'),
                number_format((float) ($row['planned_CE_L'] ?? 0) * 100, 0),
                number_format((float) ($row['planned_CE_I'] ?? 0) * 100, 0),
                number_format((float) ($row['current_CE_L'] ?? 0) * 100, 0),
                number_format((float) ($row['current_CE_I'] ?? 0) * 100, 0)
            );
        }
        if (($row['status'] ?? '') === 'reduced') {
            $ignored_lines[] = sprintf(
                'Effectiveness for %s reduced due to overlap (factor %s, mode %s)',
                (string) ($row['name'] ?? 'Control'),
                (string) ce_overlap_factor(),
                ce_overlap_mode()
            );
        }
    }
    $explain['ignored_controls'] = $ignored_lines;
    $explain['overlap'] = [
        'mode' => ce_overlap_mode(),
        'factor' => ce_overlap_factor(),
        'cap' => ce_overlap_cap(),
        'active' => ce_overlap_mode() !== CE_OVERLAP_INDEPENDENT,
    ];

    if (!empty($explain['planned']) && is_array($explain['planned'])) {
        $explain['planned']['ignored_detail'] = $ignored_lines;
    }

    return $explain;
}

/**
 * Enrich get_risk_scores() result with P3 intelligence (backward compatible).
 *
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $context
 * @return array<string, mixed>
 */
function ce_intelligence_enrich_scores(array $scores, array $context = []): array
{
    if (!function_exists('ce_guard_wrap')) {
        require_once realpath(__DIR__ . '/ce_guard.php');
    }

    return ce_guard_wrap(
        'ce_intelligence_enrich_scores',
        static fn () => ce_intelligence_enrich_scores_compute($scores, $context),
        [(int) ($scores['risk_id'] ?? $scores['internal_id'] ?? 0), md5(json_encode($context) ?: '')],
        CE_PROFILER_TAG_INTELLIGENCE
    );
}

/**
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $context
 * @return array<string, mixed>
 */
function ce_intelligence_enrich_scores_compute(array $scores, array $context = []): array
{
    $current_controls = (array) ($context['current_controls'] ?? []);
    $planned_controls = (array) ($context['planned_controls'] ?? []);
    $allow_degradation = (bool) ($context['allow_degradation'] ?? false);
    $classicL = (int) ($context['classicL'] ?? $scores['inherent']['L'] ?? 0);
    $classicI = (int) ($context['classicI'] ?? $scores['inherent']['I'] ?? 0);

    $all_ids = array_merge(
        array_map(static fn ($r) => (int) ($r['control_id'] ?? 0), $current_controls),
        array_map(static fn ($r) => (int) ($r['control_id'] ?? 0), $planned_controls)
    );
    $name_map = ce_intelligence_control_names($all_ids);

    $controls_meta = (array) ($scores['controls'] ?? []);
    $controls_meta['current'] = array_map(
        static fn ($r) => ce_intelligence_trace_control_row($r, $name_map),
        $current_controls
    );
    $controls_meta['planned'] = array_map(
        static fn ($r) => ce_intelligence_trace_control_row($r, $name_map),
        $planned_controls
    );
    $controls_meta['incremental_effective'] = ce_intelligence_build_incremental_effective(
        $current_controls,
        $planned_controls,
        $allow_degradation
    );
    $scores['controls'] = $controls_meta;

    $scores['delta'] = ce_intelligence_build_delta($scores);
    $scores['recommendation'] = ce_intelligence_build_recommendation($scores, $classicL, $classicI);
    $scores['appetite'] = ce_intelligence_build_appetite($scores);

    $scores['policy']['overlap_mode'] = ce_overlap_mode();
    $scores['policy']['overlap_factor'] = ce_overlap_factor();
    $scores['policy']['appetite_threshold'] = ce_risk_appetite_threshold();

    $scores['explain'] = ce_intelligence_enhance_explain($scores, [
        'classicL' => $classicL,
        'classicI' => $classicI,
        'current_controls' => $current_controls,
        'planned_controls' => $planned_controls,
        'incremental_effective' => $controls_meta['incremental_effective'],
    ]);

    if (!function_exists('ce_risk_build_control_contributions')) {
        require_once realpath(__DIR__ . '/ce_risk_contributions.php');
    }
    $contrib = ce_risk_build_control_contributions($scores, [
        'classicL' => $classicL,
        'classicI' => $classicI,
        'current_controls' => $current_controls,
        'planned_controls' => $planned_controls,
    ]);
    $scores['control_contributions'] = (array) ($contrib['control_contributions'] ?? []);
    $scores['contribution_messaging'] = (array) ($contrib['messaging'] ?? []);
    $scores['contribution_validation'] = (array) ($contrib['validation'] ?? []);

    if (!function_exists('ce_assistant_enrich_scores')) {
        require_once __DIR__ . '/ce_risk_assistant.php';
    }
    $scores = ce_assistant_enrich_scores($scores, $context);

    return $scores;
}

/**
 * Persist overlap + appetite settings (admin).
 *
 * @param array<string, mixed> $settings mode, factor, cap, appetite
 */
function ce_intelligence_settings_update(array $settings): bool
{
    if (!function_exists('update_or_insert_setting')) {
        return false;
    }

    $ok = true;
    if (isset($settings['mode'])) {
        $mode = (string) $settings['mode'];
        if (!in_array($mode, [CE_OVERLAP_INDEPENDENT, CE_OVERLAP_CAPPED, CE_OVERLAP_DIMINISHING], true)) {
            $mode = CE_OVERLAP_INDEPENDENT;
        }
        $ok = update_or_insert_setting(CE_OVERLAP_MODE_SETTING, $mode) && $ok;
    }
    if (isset($settings['factor'])) {
        $ok = update_or_insert_setting(CE_OVERLAP_FACTOR_SETTING, (string) max(0.0, min(1.0, (float) $settings['factor']))) && $ok;
    }
    if (isset($settings['cap'])) {
        $ok = update_or_insert_setting(CE_OVERLAP_CAP_SETTING, (string) max(0.0, min(1.0, (float) $settings['cap']))) && $ok;
    }
    if (isset($settings['appetite'])) {
        $ok = update_or_insert_setting(CE_RISK_APPETITE_SETTING, (string) max(1.0, (float) $settings['appetite'])) && $ok;
    }

    return $ok;
}
