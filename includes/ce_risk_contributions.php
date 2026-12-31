<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_analysis.php';

/**
 * P6.3 — Control Contribution Engine (sequential explain + marginal validation).
 */

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function ce_contribution_clone_controls(array $rows): array
{
    $out = ce_analysis_clone_controls($rows);
    foreach ($rows as $i => $row) {
        if (!isset($out[$i]) || !is_array($row)) {
            continue;
        }
        foreach (['type', 'control_type_name', 'status'] as $key) {
            if (array_key_exists($key, $row)) {
                $out[$i][$key] = $row[$key];
            }
        }
    }

    return $out;
}

function ce_contribution_type_priority(string $type): int
{
    $t = strtolower(trim($type));
    if (str_contains($t, 'prevent')) {
        return 1;
    }
    if (str_contains($t, 'detect')) {
        return 2;
    }
    if (str_contains($t, 'correct')) {
        return 3;
    }

    return 4;
}

/**
 * @param array<int, array<string, mixed>> $controls
 * @param array<int, string> $name_map
 * @return array<int, array<string, mixed>>
 */
function ce_contribution_sort_controls(array $controls, array $name_map = []): array
{
    $rows = [];
    foreach ($controls as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $type = ce_contribution_row_type($row, $cid);
        $rows[] = [
            'row' => $row,
            'control_id' => $cid,
            'type' => $type,
            'priority' => ce_contribution_type_priority($type),
            'name' => (string) (
                $name_map[$cid]
                ?? trim((string) ($row['short_name'] ?? $row['title'] ?? ''))
                ?: ('Control #' . $cid)
            ),
        ];
    }

    usort($rows, static function (array $a, array $b): int {
        $cmp = ($a['priority'] ?? 99) <=> ($b['priority'] ?? 99);
        if ($cmp !== 0) {
            return $cmp;
        }

        return ($a['control_id'] ?? 0) <=> ($b['control_id'] ?? 0);
    });

    return $rows;
}

function ce_contribution_row_type(array $row, int $control_id): string
{
    $type = strtolower(trim((string) ($row['control_type_name'] ?? $row['type'] ?? '')));
    if ($type !== '') {
        if (str_contains($type, 'detect')) {
            return 'detective';
        }
        if (str_contains($type, 'correct')) {
            return 'corrective';
        }
        if (str_contains($type, 'prevent')) {
            return 'preventive';
        }

        return $type;
    }

    static $cache = [];
    if (!isset($cache[$control_id])) {
        $cache[$control_id] = ce_contribution_lookup_type($control_id);
    }

    return $cache[$control_id];
}

function ce_contribution_lookup_type(int $control_id): string
{
    if ($control_id <= 0) {
        return 'preventive';
    }

    if (!function_exists('ce_control_graph_get_framework_control')) {
        require_once __DIR__ . '/ce_control_graph_cache.php';
    }

    $control = ce_control_graph_get_framework_control($control_id);
    if ($control === []) {
        return 'preventive';
    }

    $class = strtolower((string) ($control['control_class_name'] ?? ''));
    if (str_contains($class, 'detect')) {
        return 'detective';
    }
    if (str_contains($class, 'correct')) {
        return 'corrective';
    }

    return 'preventive';
}

function ce_contribution_impact_axis(string $type, float $ce_l, float $ce_i): string
{
    $t = strtolower($type);
    if (str_contains($t, 'detect') || str_contains($t, 'correct')) {
        return $ce_i + 1e-9 >= $ce_l ? 'impact' : 'likelihood';
    }

    return $ce_l + 1e-9 >= $ce_i ? 'likelihood' : 'impact';
}

/**
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 */
function ce_contribution_target_score(
    int $classic_l,
    int $classic_i,
    array $current_controls,
    array $planned_controls
): int {
    $legs = ce_recompute_from_controls($classic_l, $classic_i, $current_controls, $planned_controls);

    return (int) round((float) ($legs['target']['score_display'] ?? $legs['target']['score'] ?? 0));
}

/**
 * Sequential attribution: add controls one-by-one and measure score drop.
 *
 * @param array<int, array{row: array<string, mixed>, control_id: int, type: string, name: string}> $sorted
 * @return array<int, array<string, mixed>>
 */
function ce_contribution_sequential_pass(
    array $sorted,
    int $classic_l,
    int $classic_i,
    array $base_current,
    array $base_planned,
    string $source,
    string $score_leg
): array {
    $subset_current = ce_analysis_clone_controls($base_current);
    $subset_planned = ce_analysis_clone_controls($base_planned);
    $prev = ce_contribution_leg_score($classic_l, $classic_i, $subset_current, $subset_planned, $score_leg);
    $out = [];

    foreach ($sorted as $item) {
        $row = ce_analysis_clone_controls([$item['row']])[0] ?? null;
        if ($row === null) {
            continue;
        }
        if ($source === 'current') {
            $subset_current[] = $row;
        } else {
            $subset_planned[] = $row;
        }
        $next = ce_contribution_leg_score($classic_l, $classic_i, $subset_current, $subset_planned, $score_leg);
        $delta = max(0, $prev - $next);
        $ce_l = (int) round(ce_row_axis_aggregate_fraction($row, 'likelihood') * 100);
        $ce_i = (int) round(ce_row_axis_aggregate_fraction($row, 'impact') * 100);
        $type = (string) ($item['type'] ?? 'preventive');

        $out[] = [
            'control_id' => (int) ($item['control_id'] ?? 0),
            'name' => (string) ($item['name'] ?? ''),
            'type' => $type,
            'source' => $source,
            'ce_l' => $ce_l,
            'ce_i' => $ce_i,
            'delta_risk' => $delta,
            'delta_risk_sequential' => $delta,
            'delta_risk_marginal' => 0,
            'effective' => $delta > 0,
            'impact_axis' => ce_contribution_impact_axis($type, (float) $ce_l, (float) $ce_i),
        ];
        $prev = $next;
    }

    return $out;
}

function ce_contribution_leg_score(
    int $classic_l,
    int $classic_i,
    array $current_controls,
    array $planned_controls,
    string $leg
): int {
    $legs = ce_recompute_from_controls($classic_l, $classic_i, $current_controls, $planned_controls);
    $pick = $legs[$leg] ?? $legs['current'] ?? [];

    return (int) round((float) ($pick['score_display'] ?? $pick['score'] ?? 0));
}

/**
 * Marginal removal validation relative to full target score.
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array<int, array{control_id: int, source: string, delta_risk_marginal: int}>
 */
function ce_contribution_marginal_map(
    int $classic_l,
    int $classic_i,
    array $current_controls,
    array $planned_controls,
    int $target_score
): array {
    $map = [];

    foreach ($current_controls as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $minus = array_values(array_filter(
            $current_controls,
            static fn ($r) => (int) ($r['control_id'] ?? 0) !== $cid
        ));
        $without = ce_contribution_target_score($classic_l, $classic_i, $minus, $planned_controls);
        $delta = max(0, $without - $target_score);
        $map[$cid . ':current'] = [
            'control_id' => $cid,
            'source' => 'current',
            'delta_risk_marginal' => $delta,
        ];
    }

    foreach ($planned_controls as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $minus = array_values(array_filter(
            $planned_controls,
            static fn ($r) => (int) ($r['control_id'] ?? 0) !== $cid
        ));
        $without = ce_contribution_target_score($classic_l, $classic_i, $current_controls, $minus);
        $delta = max(0, $without - $target_score);
        $map[$cid . ':target'] = [
            'control_id' => $cid,
            'source' => 'target',
            'delta_risk_marginal' => $delta,
        ];
    }

    return $map;
}

/**
 * @param array<int, array<string, mixed>> $contributions
 * @param array<string, array{control_id: int, source: string, delta_risk_marginal: int}> $marginal_map
 * @return array<int, array<string, mixed>>
 */
function ce_contribution_merge_marginal(array $contributions, array $marginal_map): array
{
    foreach ($contributions as &$row) {
        $key = (int) ($row['control_id'] ?? 0) . ':' . (string) ($row['source'] ?? '');
        if (isset($marginal_map[$key])) {
            $row['delta_risk_marginal'] = (int) ($marginal_map[$key]['delta_risk_marginal'] ?? 0);
        }
    }
    unset($row);

    return $contributions;
}

/**
 * @param array<int, array<string, mixed>> $contributions
 */
function ce_contribution_build_message(array $contributions, int $r_current, int $r_target, bool $no_improvement): array
{
    global $lang;

    if ($no_improvement) {
        $msg = $lang['ContributionNoImprovement'] ?? 'No valid improvement detected. All target controls have zero contribution.';
        return ['case' => 'no_improvement', 'message' => $msg, 'summary' => $msg];
    }

    $effective = array_values(array_filter($contributions, static fn ($r) => (int) ($r['delta_risk'] ?? 0) > 0));
    usort($effective, static fn ($a, $b) => (int) ($b['delta_risk'] ?? 0) <=> (int) ($a['delta_risk'] ?? 0));

    if ($effective === []) {
        $msg = $lang['ContributionNoImpact'] ?? 'No control materially reduces risk in the current plan.';
        return ['case' => 'none', 'message' => $msg, 'summary' => $msg];
    }

    $top = $effective[0];
    $major = array_filter($effective, static fn ($r) => (int) ($r['delta_risk'] ?? 0) >= 3);
    $minor = array_values(array_filter($effective, static fn ($r) => (int) ($r['delta_risk'] ?? 0) > 0 && (int) ($r['delta_risk'] ?? 0) < 3));

    $reduction = max(0, $r_current - $r_target);
    $sum_delta = array_sum(array_map(static fn ($r) => (int) ($r['delta_risk'] ?? 0), $effective));
    $redundant = count($effective) < count($contributions);

    if ($redundant) {
        $overlap = $lang['ContributionOverlap'] ?? 'Some controls provide overlapping protection and do not further reduce risk.';
    } else {
        $overlap = '';
    }

    if (count($major) <= 1 && $minor === []) {
        $msg = sprintf(
            $lang['ContributionSingle'] ?? 'Risk reduced mainly by %s (−%d).',
            (string) ($top['name'] ?? ''),
            (int) ($top['delta_risk'] ?? 0)
        );
        return ['case' => 'single', 'message' => $msg, 'summary' => $msg, 'overlap' => $overlap];
    }

    $parts = [];
    foreach (array_slice($major, 0, 3) as $row) {
        $parts[] = sprintf('%s (−%d)', (string) ($row['name'] ?? ''), (int) ($row['delta_risk'] ?? 0));
    }
    $msg = ($lang['ContributionPartial'] ?? 'Risk reduced mainly by:') . ' ' . implode('; ', $parts);
    if ($minor !== []) {
        $minor_parts = [];
        foreach (array_slice($minor, 0, 3) as $row) {
            $minor_parts[] = sprintf('%s (−%d)', (string) ($row['name'] ?? ''), (int) ($row['delta_risk'] ?? 0));
        }
        $msg .= '. ' . ($lang['ContributionMinor'] ?? 'Minor contribution:') . ' ' . implode('; ', $minor_parts);
    }

    return [
        'case' => 'partial',
        'message' => $msg,
        'summary' => $msg,
        'overlap' => $overlap,
        'total_reduction' => $reduction,
        'sum_delta' => $sum_delta,
    ];
}

/**
 * P6.3 — simulate risk with per-control contributions (sequential + marginal).
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array<string, mixed>
 */
function ce_simulate_with_contributions(
    int $classic_l,
    int $classic_i,
    array $current_controls,
    array $planned_controls,
    ?array $scores = null
): array {
    if (!function_exists('ce_guard_wrap')) {
        require_once realpath(__DIR__ . '/ce_guard.php');
    }

    return ce_guard_wrap(
        'ce_simulate_with_contributions',
        static fn () => ce_simulate_with_contributions_compute(
            $classic_l,
            $classic_i,
            $current_controls,
            $planned_controls,
            $scores
        ),
        [$classic_l, $classic_i, $current_controls, $planned_controls, $scores],
        CE_PROFILER_TAG_CE_CORE
    );
}

function ce_simulate_with_contributions_compute(
    int $classic_l,
    int $classic_i,
    array $current_controls,
    array $planned_controls,
    ?array $scores = null
): array {
    $classic_l = max(1, min(5, $classic_l));
    $classic_i = max(1, min(5, $classic_i));
    $current_controls = ce_contribution_clone_controls($current_controls);
    $planned_controls = ce_contribution_clone_controls($planned_controls);
    if (!function_exists('ce_p5_filter_target_only_rows')) {
        require_once __DIR__ . '/ce_risk_controls_engine.php';
    }
    $planned_controls = ce_p5_filter_target_only_rows($current_controls, $planned_controls);

    $legs = ce_recompute_from_controls($classic_l, $classic_i, $current_controls, $planned_controls);
    $r_inherent = (int) round((float) ($legs['inherent']['score_display'] ?? $legs['inherent']['score'] ?? 0));
    $r_current = (int) round((float) ($legs['current']['score_display'] ?? $legs['current']['score'] ?? 0));
    $r_target = (int) round((float) ($legs['target']['score_display'] ?? $legs['target']['score'] ?? 0));

    $audit = is_array($scores) ? (array) ($scores['audit'] ?? []) : [];
    if (!function_exists('ce_intelligence_aggregate_ce')) {
        require_once __DIR__ . '/ce_risk_intelligence.php';
    }
    if (!function_exists('ce_compute_ce')) {
        require_once __DIR__ . '/ce_compute_ce.php';
    }
    $ce_cur_l = (float) ($audit['CE_current_L'] ?? ce_compute_ce($current_controls, 'likelihood', ['mode' => CE_COMPUTE_MODE_OVERLAP]));
    $ce_cur_i = (float) ($audit['CE_current_I'] ?? ce_compute_ce($current_controls, 'impact', ['mode' => CE_COMPUTE_MODE_OVERLAP]));
    $ce_tgt_l = (float) ($audit['CE_target_L'] ?? ($legs['target']['CE_total_L'] ?? $legs['target']['CE_L'] ?? 0));
    $ce_tgt_i = (float) ($audit['CE_target_I'] ?? ($legs['target']['CE_total_I'] ?? $legs['target']['CE_I'] ?? 0));

    if (!function_exists('ce_intelligence_control_names')) {
        require_once __DIR__ . '/ce_risk_intelligence.php';
    }
    $ids = array_merge(
        array_map(static fn ($r) => (int) ($r['control_id'] ?? 0), $current_controls),
        array_map(static fn ($r) => (int) ($r['control_id'] ?? 0), $planned_controls)
    );
    $name_map = ce_intelligence_control_names($ids);

    $no_improvement = abs($ce_tgt_l - $ce_cur_l) < 1e-6 && abs($ce_tgt_i - $ce_cur_i) < 1e-6;

    $current_sorted = ce_contribution_sort_controls($current_controls, $name_map);
    $planned_sorted = ce_contribution_sort_controls($planned_controls, $name_map);

    $current_pass = ce_contribution_sequential_pass(
        $current_sorted,
        $classic_l,
        $classic_i,
        [],
        [],
        'current',
        'current'
    );
    $target_pass = $no_improvement
        ? []
        : ce_contribution_sequential_pass(
            $planned_sorted,
            $classic_l,
            $classic_i,
            $current_controls,
            [],
            'target',
            'target'
        );

    if ($no_improvement && $planned_sorted !== []) {
        foreach ($planned_sorted as $item) {
            $row = $item['row'];
            $ce_l = (int) round(ce_row_axis_aggregate_fraction($row, 'likelihood') * 100);
            $ce_i = (int) round(ce_row_axis_aggregate_fraction($row, 'impact') * 100);
            $type = (string) ($item['type'] ?? 'preventive');
            $target_pass[] = [
                'control_id' => (int) ($item['control_id'] ?? 0),
                'name' => (string) ($item['name'] ?? ''),
                'type' => $type,
                'source' => 'target',
                'ce_l' => $ce_l,
                'ce_i' => $ce_i,
                'delta_risk' => 0,
                'delta_risk_sequential' => 0,
                'delta_risk_marginal' => 0,
                'effective' => false,
                'impact_axis' => ce_contribution_impact_axis($type, (float) $ce_l, (float) $ce_i),
            ];
        }
    }

    $contributions = array_merge($current_pass, $target_pass);
    $marginal = ce_contribution_marginal_map($classic_l, $classic_i, $current_controls, $planned_controls, $r_target);
    $contributions = ce_contribution_merge_marginal($contributions, $marginal);

    $sum_current = array_sum(array_map(
        static fn ($r) => (int) ($r['delta_risk'] ?? 0),
        array_filter($contributions, static fn ($r) => ($r['source'] ?? '') === 'current')
    ));
    $sum_target = array_sum(array_map(
        static fn ($r) => (int) ($r['delta_risk'] ?? 0),
        array_filter($contributions, static fn ($r) => ($r['source'] ?? '') === 'target')
    ));

    $messaging = ce_contribution_build_message($contributions, $r_current, $r_target, $no_improvement);

    return [
        'risk' => $r_target,
        'L' => (int) ($legs['target']['L'] ?? 0),
        'I' => (int) ($legs['target']['I'] ?? 0),
        'scores' => [
            'inherent' => $r_inherent,
            'current' => $r_current,
            'target' => $r_target,
        ],
        'contributions' => $contributions,
        'control_contributions' => $contributions,
        'validation' => [
            'sum_current_delta' => $sum_current,
            'sum_target_delta' => $sum_target,
            'expected_current_reduction' => max(0, $r_inherent - $r_current),
            'expected_target_reduction' => max(0, $r_current - $r_target),
            'no_negative' => !array_filter($contributions, static fn ($r) => (int) ($r['delta_risk'] ?? 0) < 0),
            'no_improvement' => $no_improvement,
        ],
        'messaging' => $messaging,
    ];
}

/**
 * Target-risk simulation with contributions (P6.3 alias).
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array<string, mixed>|false
 */
function simulate_target_risk(
    int $risk_display_id,
    array $current_controls,
    array $planned_controls
) {
    if (!function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $scores = get_risk_scores($risk_display_id);
    if ($scores === false) {
        return false;
    }

    $classic_l = (int) ($scores['inherent']['L'] ?? 0);
    $classic_i = (int) ($scores['inherent']['I'] ?? 0);
    if ($classic_l < 1 || $classic_i < 1) {
        return false;
    }

    return ce_simulate_with_contributions($classic_l, $classic_i, $current_controls, $planned_controls, $scores);
}

/**
 * Build contributions from a get_risk_scores() package.
 *
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $context
 * @return array<string, mixed>
 */
function ce_risk_build_control_contributions(array $scores, array $context = []): array
{
    $classic_l = (int) ($context['classicL'] ?? $scores['inherent']['L'] ?? 0);
    $classic_i = (int) ($context['classicI'] ?? $scores['inherent']['I'] ?? 0);
    $current_controls = (array) ($context['current_controls'] ?? []);
    $planned_controls = (array) ($context['planned_controls'] ?? []);
    $risk_display_id = (int) ($context['risk_display_id'] ?? $scores['risk_id'] ?? 0);
    if ($planned_controls === [] && $risk_display_id > 0 && isset($scores['risk_id'])) {
        $risk_display_id = (int) $scores['risk_id'];
    }
    if ($risk_display_id > 0 && function_exists('ce_proposal_merge_into_planned_controls')) {
        require_once __DIR__ . '/control_proposal_engine.php';
        $has_proposed = false;
        foreach ($planned_controls as $prow) {
            if (!empty($prow['is_proposed']) || ce_proposal_is_synthetic_control_id((int) ($prow['control_id'] ?? 0))) {
                $has_proposed = true;
                break;
            }
        }
        if (!$has_proposed && ce_proposal_tables_ready()) {
            $planned_controls = ce_proposal_merge_into_planned_controls($risk_display_id, $planned_controls);
        }
    }

    if ($classic_l < 1 || $classic_i < 1) {
        return [
            'contributions' => [],
            'control_contributions' => [],
            'messaging' => ['case' => 'none', 'message' => '', 'summary' => ''],
            'validation' => [],
        ];
    }

    $result = ce_simulate_with_contributions($classic_l, $classic_i, $current_controls, $planned_controls, $scores);
    if (!empty($result['control_contributions']) && function_exists('ce_proposal_enrich_contributions')) {
        require_once __DIR__ . '/control_proposal_engine.php';
        $enriched = ce_proposal_enrich_contributions((array) $result['control_contributions']);
        $result['control_contributions'] = $enriched;
        $result['contributions'] = $enriched;
    }
    if (function_exists('ce_reuse_enrich_explain')) {
        require_once __DIR__ . '/ce_control_reuse_engine.php';
        $result = ce_reuse_enrich_explain($result);
    }

    return $result;
}

/**
 * @param array<int, array<string, mixed>> $contributions
 * @return array<int, string>
 */
function ce_contribution_summary_lines(array $contributions): array
{
    $lines = [];
    foreach ($contributions as $row) {
        $delta = (int) ($row['delta_risk'] ?? 0);
        $name = (string) ($row['name'] ?? '');
        $source = (string) ($row['source'] ?? '');
        if ($name === '') {
            continue;
        }
        if ($delta > 0) {
            $lines[] = sprintf('%s (%s): −%d risk', $name, $source, $delta);
        } elseif (!($row['effective'] ?? true)) {
            $lines[] = sprintf('%s (%s): no impact', $name, $source);
        }
    }

    return $lines;
}
