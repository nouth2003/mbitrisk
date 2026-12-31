<?php


require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Risk analytics helpers (heatmaps for risk_dashboard_v2; pie dashboard for risk_analytics.php).
 */

require_once realpath(__DIR__ . '/risk_level_method.php');

define('RISK_ANALYTICS_GRID_MIN', 1);
define('RISK_ANALYTICS_GRID_MAX', 5);

/**
 * @return array<int, array<string, mixed>>
 */
function risk_analytics_fetch_open_risks(?int $owner_id = null)
{
    $db = db_open();

    $target_col = 'calculated_risk';
    if (function_exists('ce_target_risk_column')) {
        try {
            require_once realpath(__DIR__ . '/ce_risk_scoring.php');
            $target_col = ce_target_risk_column();
        } catch (Throwable $e) {
            $target_col = 'calculated_risk';
        }
    }

    $has_current = function_exists('field_exists_in_table') && field_exists_in_table('current_likelihood', 'risk_scoring');
    $current_select = $has_current
        ? ', scoring.current_likelihood, scoring.current_impact, scoring.current_risk'
        : ', NULL AS current_likelihood, NULL AS current_impact, NULL AS current_risk';
    $has_target = function_exists('field_exists_in_table') && field_exists_in_table('target_likelihood', 'risk_scoring');
    $target_li_select = $has_target
        ? ', scoring.target_likelihood, scoring.target_impact'
        : ', NULL AS target_likelihood, NULL AS target_impact';
    $target_select = ", scoring.{$target_col} AS target_risk_score";

    // Prefer denormalized report columns when present (no CE recompute).
    $has_denorm = function_exists('field_exists_in_table') && field_exists_in_table('risk_score_current', 'risks');
    $denorm_select = $has_denorm
        ? ', rsk.risk_score_current, rsk.risk_score_target'
        : ', NULL AS risk_score_current, NULL AS risk_score_target';

    $separation_from = '';
    $separation_where = '';
    if (function_exists('team_separation_extra') && team_separation_extra()) {
        require_once realpath(__DIR__ . '/../extras/separation/index.php');
        $separation_from = '
            LEFT JOIN `risk_to_team` rtt ON rsk.id = rtt.risk_id
            LEFT JOIN `risk_to_additional_stakeholder` rtas ON rsk.id = rtas.risk_id
        ';
        $separation_where = ' AND ' . get_user_teams_query('rsk');
    }

    $where = "rsk.status != 'Closed'";
    $params = [];
    if ($owner_id !== null && $owner_id > 0) {
        $where .= ' AND rsk.owner = :owner_id';
        $params['owner_id'] = $owner_id;
    }
    $where .= $separation_where;

    $sql = "
        SELECT
            rsk.id AS internal_id,
            rsk.risk_code,
            rsk.subject,
            scoring.CLASSIC_likelihood AS inherent_likelihood,
            scoring.CLASSIC_impact AS inherent_impact,
            scoring.calculated_risk AS inherent_score
            {$current_select}
            {$target_li_select}
            {$target_select}
            {$denorm_select}
        FROM `risks` rsk
        INNER JOIN `risk_scoring` scoring ON rsk.id = scoring.id
        {$separation_from}
        WHERE {$where}
    ";

    $stmt = $db->prepare($sql);
    foreach ($params as $name => $value) {
        $stmt->bindValue(':' . $name, $value, PDO::PARAM_INT);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    // Fast path: use stored risk_scoring / denormalized columns for heatmaps.
    // Live SSOT recompute only when explicitly requested (debug_recompute).
    $debug_recompute = !empty($GLOBALS['risk_score_debug_recompute'])
        || (isset($_REQUEST['debug_recompute']) && (string) $_REQUEST['debug_recompute'] === '1');
    $bulk = [];
    if ($debug_recompute) {
        if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $prefetch_rows = [];
        foreach ($rows as $row) {
            $internal_id = (int) ($row['internal_id'] ?? 0);
            if ($internal_id > 0) {
                $prefetch_rows[] = ['id' => $internal_id];
            }
        }
        $bulk = $prefetch_rows !== [] ? risk_calculation_prefetch_ssot_bulk($prefetch_rows) : [];
    } elseif (!function_exists('risk_calculation_heatmap_leg_position')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }

    $out = [];
    foreach ($rows as $row) {
        $internal_id = (int) $row['internal_id'];
        $display_id = function_exists('get_display_risk_id')
            ? get_display_risk_id($internal_id)
            : (risk_get_display_id((int) $internal_id));
        $risk_code = (string) ($row['risk_code'] ?? '');
        $public_id = format_risk_public_identifier($risk_code, $internal_id);

        $inherent_l = max(0, (int) ($row['inherent_likelihood'] ?? 0));
        $inherent_i = max(0, (int) ($row['inherent_impact'] ?? 0));
        $inherent_score = (float) ($row['inherent_score'] ?? 0);

        $current_l = (int) ($row['current_likelihood'] ?? 0);
        $current_i = (int) ($row['current_impact'] ?? 0);
        $current_score = (float) ($row['current_risk'] ?? 0);
        if ($has_denorm && isset($row['risk_score_current']) && $row['risk_score_current'] !== null && $row['risk_score_current'] !== '') {
            $current_score = (float) $row['risk_score_current'];
        }

        if ($current_l < 1 || $current_i < 1) {
            $current_l = $inherent_l;
            $current_i = $inherent_i;
            $current_score = $inherent_score;
        }

        $target_score = (float) ($row['target_risk_score'] ?? 0);
        if ($has_denorm && isset($row['risk_score_target']) && $row['risk_score_target'] !== null && $row['risk_score_target'] !== '') {
            $target_score = (float) $row['risk_score_target'];
        }

        $residual_l = max(0, (int) ($row['target_likelihood'] ?? 0));
        $residual_i = max(0, (int) ($row['target_impact'] ?? 0));
        if ($residual_l < 1 || $residual_i < 1) {
            $residual_l = $current_l > 0 ? $current_l : $inherent_l;
            $residual_i = $current_i > 0 ? $current_i : $inherent_i;
        }
        if ($target_score <= 0) {
            $target_score = $current_score > 0 ? $current_score : $inherent_score;
        }

        $inherent_fb = [
            'likelihood' => $inherent_l,
            'impact' => $inherent_i,
            'score' => $inherent_score,
        ];
        $current_fb = [
            'likelihood' => $current_l,
            'impact' => $current_i,
            'score' => $current_score > 0 ? $current_score : $inherent_score,
        ];
        $residual_fb = [
            'likelihood' => $residual_l,
            'impact' => $residual_i,
            'score' => $target_score,
        ];

        if ($debug_recompute && $bulk !== []) {
            $inherent_pos = risk_calculation_heatmap_leg_position($display_id, 'inherent', $inherent_fb, $bulk);
            $current_pos = risk_calculation_heatmap_leg_position($display_id, 'current', $current_fb, $bulk);
            $residual_pos = risk_calculation_heatmap_leg_position($display_id, 'residual', $residual_fb, $bulk);
        } else {
            // Stored columns are authoritative for dashboard heatmaps (no N× get_risk_scores).
            $inherent_pos = $inherent_fb;
            $current_pos = $current_fb;
            $residual_pos = $residual_fb;
        }

        $shifted = ($current_pos['likelihood'] !== $inherent_pos['likelihood']
            || $current_pos['impact'] !== $inherent_pos['impact']);

        $out[] = [
            'internal_id' => $internal_id,
            'display_id' => $display_id,
            'risk_id' => $display_id,
            'risk_code' => $risk_code,
            'public_id' => $public_id,
            'subject' => (string) ($row['subject'] ?? ''),
            'inherent' => $inherent_pos,
            'current' => $current_pos,
            'residual' => $residual_pos,
            'target_score' => $residual_pos['score'],
            // CE aggregates are not needed for heatmap/pie dashboards; keep zeros for API shape.
            'ce_likelihood' => 0.0,
            'ce_impact' => 0.0,
            'residual_source' => $shifted ? 'control_effectiveness' : 'inherent',
        ];
    }

    return $out;
}

/**
 * Normalize L/I to 1–5 for grid placement (0 → excluded).
 */
function risk_analytics_clamp_axis(int $value): int
{
    if ($value < RISK_ANALYTICS_GRID_MIN) {
        return 0;
    }

    return min(RISK_ANALYTICS_GRID_MAX, $value);
}

/**
 * Cell display color from risk level method.
 */
function risk_analytics_cell_color(int $likelihood, int $impact, float $score): string
{
    if ($likelihood < 1 || $impact < 1) {
        return '#f8f9fa';
    }

    if ($score <= 0) {
        $score = calculate_risk_score($impact, $likelihood);
    }

    return get_risk_color_by_method($impact, $likelihood, $score);
}

/**
 * Build 5×5 heatmap grid data.
 *
 * @param array<int, array<string, mixed>> $risks
 * @param string $leg inherent|current|residual
 * @return array{cells: array<string, array<string, mixed>>, max_count: int, total: int}
 */
function risk_analytics_build_heatmap_grid(array $risks, string $leg = 'inherent')
{
    $allowed_legs = ['inherent', 'current', 'residual'];
    if (!in_array($leg, $allowed_legs, true)) {
        $leg = 'inherent';
    }
    $cells = [];

    for ($impact = RISK_ANALYTICS_GRID_MAX; $impact >= RISK_ANALYTICS_GRID_MIN; $impact--) {
        for ($likelihood = RISK_ANALYTICS_GRID_MIN; $likelihood <= RISK_ANALYTICS_GRID_MAX; $likelihood++) {
            $key = "{$likelihood}_{$impact}";
            $theoretical_score = calculate_risk_score($impact, $likelihood);
            $level_label = '';
            if (function_exists('get_risk_level')) {
                $canonical = get_risk_level($impact, $likelihood, $theoretical_score);
                $level_label = resolve_risk_level_display_label($canonical);
            }
            $cells[$key] = [
                'likelihood' => $likelihood,
                'impact' => $impact,
                'count' => 0,
                'risks' => [],
                'max_score' => 0.0,
                'bg_color' => risk_analytics_cell_color($likelihood, $impact, $theoretical_score),
                'level_label' => $level_label,
            ];
        }
    }

    $max_count = 0;

    foreach ($risks as $risk) {
        $pos = $risk[$leg] ?? $risk['inherent'];
        $l = risk_analytics_clamp_axis((int) ($pos['likelihood'] ?? 0));
        $i = risk_analytics_clamp_axis((int) ($pos['impact'] ?? 0));

        if ($l < 1 || $i < 1) {
            continue;
        }

        $key = "{$l}_{$i}";
        if (!isset($cells[$key])) {
            continue;
        }

        $score = (float) ($pos['score'] ?? 0);
        $cells[$key]['count']++;
        $cells[$key]['max_score'] = max($cells[$key]['max_score'], $score);
        $cells[$key]['risks'][] = [
            'id' => (int) $risk['display_id'],
            'public_id' => (string) ($risk['public_id'] ?? $risk['internal_id'] ?? $risk['display_id']),
            'risk_code' => (string) ($risk['risk_code'] ?? ''),
            'url' => !empty($risk['risk_code'])
                ? get_risk_url_relative($risk['risk_code'], true)
                : get_risk_url_relative((int) $risk['display_id']),
            'subject' => (string) $risk['subject'],
            'score' => $score,
        ];

        if ($cells[$key]['count'] > $max_count) {
            $max_count = $cells[$key]['count'];
        }
    }

    return [
        'cells' => $cells,
        'max_count' => $max_count,
        'total' => count($risks),
    ];
}

/**
 * Residual / CE summary for open risks.
 *
 * @param array<int, array<string, mixed>> $risks
 * @return array<string, mixed>
 */
function risk_analytics_residual_summary(array $risks)
{
    $with_ce = 0;
    $total = count($risks);
    $sum_ce_l = 0.0;
    $sum_ce_i = 0.0;
    $shifted = 0;

    foreach ($risks as $risk) {
        if (($risk['residual_source'] ?? '') === 'control_effectiveness') {
            $with_ce++;
            $sum_ce_l += (float) ($risk['ce_likelihood'] ?? 0);
            $sum_ce_i += (float) ($risk['ce_impact'] ?? 0);
        }

        $inh = $risk['inherent'];
        $cur = $risk['current'];
        if ((int) ($cur['likelihood'] ?? 0) !== (int) ($inh['likelihood'] ?? 0)
            || (int) ($cur['impact'] ?? 0) !== (int) ($inh['impact'] ?? 0)
            || abs((float) ($cur['score'] ?? 0) - (float) ($inh['score'] ?? 0)) > 0.01) {
            $shifted++;
        }
    }

    return [
        'total_open' => $total,
        'with_control_effectiveness' => $with_ce,
        'avg_ce_likelihood' => $with_ce > 0 ? round($sum_ce_l / $with_ce * 100, 1) : 0,
        'avg_ce_impact' => $with_ce > 0 ? round($sum_ce_i / $with_ce * 100, 1) : 0,
        'position_shifted' => $shifted,
    ];
}

/**
 * Average score trend (inherent + current/residual) via API.
 *
 * @return array{labels: string[], datasets: array<int, array<string, mixed>>}
 */
function risk_analytics_score_trend_chart_data(string $timeframe = 'month')
{
    global $lang, $escaper;

    $timeframe = in_array($timeframe, ['day', 'month', 'year'], true) ? $timeframe : 'month';

    $inherent_result = ['dates' => [], 'averages' => []];
    $residual_result = ['dates' => [], 'averages' => []];

    if (function_exists('get_reports_risk_average_chart_data')) {
        $inherent_result = get_reports_risk_average_chart_data('inherent', $timeframe) ?: $inherent_result;
        $residual_result = get_reports_risk_average_chart_data('residual', $timeframe) ?: $residual_result;
    }

    $labels = $inherent_result['dates'] ?? [];
    $inherent_label = $escaper->escapeHtml($lang['InherentRisk'] ?? 'Inherent Risk');
    $residual_label = $escaper->escapeHtml($lang['ResidualRisk'] ?? 'Residual Risk');
    $current_label = $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current Risk');

    return [
        'labels' => $labels,
        'datasets' => [
            [
                'label' => $inherent_label,
                'data' => $inherent_result['averages'] ?? [],
                'fill' => false,
                'borderColor' => '#212529',
                'backgroundColor' => 'rgba(33,37,41,0.1)',
                'borderWidth' => 2,
                'tension' => 0.2,
            ],
            [
                'label' => $residual_label . ' / ' . $current_label,
                'data' => $residual_result['averages'] ?? [],
                'fill' => false,
                'borderColor' => '#0d6efd',
                'backgroundColor' => 'rgba(13,110,253,0.1)',
                'borderWidth' => 2,
                'tension' => 0.2,
            ],
        ],
    ];
}

/**
 * Open vs closed trend (reuse reporting).
 *
 * @return array{labels: array, datasets: array}
 */
function risk_analytics_open_close_trend_data()
{
    $opened = get_opened_risks_array('month');
    $closed = get_closed_risks_array('month');

    $open_dates = $opened[0] ?? [];
    $open_counts = $opened[1] ?? [];
    $close_dates = $closed[0] ?? [];
    $close_counts = $closed[1] ?? [];

    $labels = [];
    $open_data = [];
    $close_data = [];
    $net_data = [];

    if ($open_dates === []) {
        return ['labels' => [], 'datasets' => []];
    }

    $date = strtotime($open_dates[0]);
    $min_date = strtotime('2000-01-01');
    if ($date < $min_date) {
        $date = $min_date;
    }

    $opened_sum = 0;
    $closed_sum = 0;
    $end = time();

    while ($date <= $end) {
        $key = date('Y-m-d', $date);
        $labels[] = date(get_default_date_format(), $date);

        $oi = array_search($key, $open_dates, true);
        if ($oi !== false) {
            $opened_sum += (int) $open_counts[$oi];
        }
        $ci = array_search($key, $close_dates, true);
        if ($ci !== false) {
            $closed_sum += (int) $close_counts[$ci];
        }

        $open_data[] = $opened_sum;
        $close_data[] = $closed_sum;
        $net_data[] = $opened_sum - $closed_sum;

        $date = strtotime('+1 month', $date);
    }

    global $lang, $escaper;

    return [
        'labels' => $labels,
        'datasets' => [
            [
                'label' => $escaper->escapeHtml($lang['OpenedRisks'] ?? 'Opened'),
                'data' => $open_data,
                'borderColor' => '#dc3545',
                'fill' => false,
                'tension' => 0.2,
            ],
            [
                'label' => $escaper->escapeHtml($lang['ClosedRisks'] ?? 'Closed'),
                'data' => $close_data,
                'borderColor' => '#198754',
                'fill' => false,
                'tension' => 0.2,
            ],
            [
                'label' => $escaper->escapeHtml($lang['RiskTrendNet'] ?? 'Net open'),
                'data' => $net_data,
                'borderColor' => '#6f42c1',
                'fill' => false,
                'tension' => 0.2,
            ],
        ],
    ];
}

/**
 * Render 5×5 heatmap HTML.
 *
 * @param bool $compact Smaller grid for multi-column dashboard layout (omits per-chart help/legend).
 */
function risk_analytics_render_heatmap(array $grid, string $heatmap_id, string $title, bool $compact = false)
{
    global $lang, $escaper;

    $cells = $grid['cells'] ?? [];
    $wrap_class = 'risk-heatmap-wrap mb-4' . ($compact ? ' risk-heatmap-wrap--compact' : '');

    echo "
        <div class='{$wrap_class}' id='{$escaper->escapeHtml($heatmap_id)}-wrap'>
            <h5 class='mb-2 risk-heatmap-title'>{$escaper->escapeHtml($title)}</h5>
    ";

    if (!$compact) {
        echo "
            <p class='form-text small'>{$escaper->escapeHtml($lang['RiskHeatmapHelp'] ?? 'Cell color reflects risk level (configured method). Number = open risks in that cell.')}</p>
        ";
    }

    echo "
            <div class='risk-heatmap-chart'>
                <div class='risk-heatmap-chart-body'>
                    <div class='risk-heatmap-axis-label risk-heatmap-axis-label-y'>{$escaper->escapeHtml($lang['Impact'] ?? 'Impact')}</div>
                    <div class='risk-heatmap-grid' role='grid' aria-label='{$escaper->escapeHtml($title)}'>
                        <div class='risk-heatmap-corner'></div>
    ";

    for ($l = RISK_ANALYTICS_GRID_MIN; $l <= RISK_ANALYTICS_GRID_MAX; $l++) {
        echo "<div class='risk-heatmap-axis risk-heatmap-axis-x'>{$l}</div>";
    }

    for ($impact = RISK_ANALYTICS_GRID_MAX; $impact >= RISK_ANALYTICS_GRID_MIN; $impact--) {
        echo "<div class='risk-heatmap-axis risk-heatmap-axis-y'>{$impact}</div>";
        for ($likelihood = RISK_ANALYTICS_GRID_MIN; $likelihood <= RISK_ANALYTICS_GRID_MAX; $likelihood++) {
            $key = "{$likelihood}_{$impact}";
            $cell = $cells[$key] ?? [];
            $count = (int) ($cell['count'] ?? 0);
            $bg = $escaper->escapeHtml($cell['bg_color'] ?? '#f8f9fa');
            $label = $cell['level_label'] ?? '';
            $risks_json = $escaper->escapeHtml(json_encode($cell['risks'] ?? []));
            $title_attr = $escaper->escapeHtml("L{$likelihood} × I{$impact}" . ($label !== '' ? " — {$label}" : ''));

            echo "
                <button type='button' class='risk-heatmap-cell'
                    style='background-color:{$bg}'
                    data-l='{$likelihood}' data-i='{$impact}' data-risks='{$risks_json}'
                    title='{$title_attr}' aria-label='{$title_attr}, {$count} risks'>
                    <span class='risk-heatmap-count'>{$count}</span>
            ";
            if ($label !== '') {
                echo "<span class='risk-heatmap-level small'>{$escaper->escapeHtml($label)}</span>";
            }
            echo '</button>';
        }
    }

    echo "
                    </div>
                </div>
                <div class='risk-heatmap-axis-label risk-heatmap-axis-label-x'>{$escaper->escapeHtml($lang['Likelihood'] ?? 'Likelihood')}</div>
            </div>
        </div>
    ";
}

/**
 * Full analytics dashboard markup + assets.
 */
function display_risk_analytics_dashboard(?int $owner_id = null)
{
    global $lang, $escaper;

    $_GET['dynamic_risk_report_page'] = 'dynamic_risk_report.php';

    $teamRows = function_exists('get_teams_with_center_for_reporting_filter')
        ? get_teams_with_center_for_reporting_filter()
        : [];
    $teams = [];
    if (isset($_GET['teams'])) {
        $teams = array_filter(explode(',', (string) $_GET['teams']), 'ctype_digit');
    } else {
        foreach ($teamRows as $teamRow) {
            $teams[] = (int) $teamRow['value'];
        }
        $teams[] = 0;
    }

    // Owner-scoped dashboard (my_risk_analytics.php) shows only the user's own risks.
    $owner_id = $owner_id !== null ? (int) $owner_id : null;
    if ($owner_id !== null && $owner_id <= 0) {
        $owner_id = null;
    }

    $risks = risk_analytics_fetch_open_risks($owner_id);
    $grid_inherent = risk_analytics_build_heatmap_grid($risks, 'inherent');
    $grid_current = risk_analytics_build_heatmap_grid($risks, 'current');
    $grid_residual = risk_analytics_build_heatmap_grid($risks, 'residual');

    echo "
        <style>
        .risk-heatmap-chart {
            width: 100%;
            max-width: 100%;
        }
        .risk-heatmap-chart-body {
            display: flex;
            flex-direction: row;
            align-items: stretch;
            gap: 0.35rem;
            width: 100%;
        }
        .risk-heatmap-grid {
            display: grid;
            grid-template-columns: 48px repeat(5, minmax(72px, 1fr));
            grid-template-rows: 32px repeat(5, minmax(64px, 1fr));
            gap: 3px;
            flex: 1 1 auto;
            min-width: 0;
            max-width: 640px;
            margin-bottom: 0.25rem;
        }
        .risk-heatmap-corner { grid-column: 1; grid-row: 1; }
        .risk-heatmap-axis-x { text-align: center; font-weight: 600; font-size: 0.85rem; align-self: end; }
        .risk-heatmap-axis-y { display: flex; align-items: center; justify-content: center; font-weight: 600; font-size: 0.85rem; }
        .risk-heatmap-cell {
            border: 1px solid rgba(0,0,0,0.15);
            border-radius: 4px;
            min-height: 64px;
            cursor: pointer;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 4px;
            color: #212529;
            transition: transform 0.1s, box-shadow 0.1s;
        }
        .risk-heatmap-cell:hover { transform: scale(1.03); box-shadow: 0 2px 8px rgba(0,0,0,0.2); z-index: 1; }
        .risk-heatmap-count { font-size: 1.35rem; font-weight: 700; text-shadow: 0 0 3px #fff, 0 0 3px #fff; }
        .risk-heatmap-level { opacity: 0.85; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .risk-heatmap-axis-label-x {
            text-align: center;
            font-weight: 600;
            width: 100%;
            padding-left: 1.75rem;
        }
        .risk-heatmap-axis-label-y {
            flex: 0 0 auto;
            display: flex;
            align-items: center;
            justify-content: center;
            writing-mode: vertical-rl;
            transform: rotate(180deg);
            font-weight: 600;
            white-space: nowrap;
            font-size: 0.85rem;
            line-height: 1;
            padding: 0.15rem 0;
        }
        #tab-heatmaps .risk-analytics-heatmap-shared-help { font-size: 0.8rem; }
        #tab-heatmaps .risk-analytics-heatmap-legend .badge,
        #tab-heatmaps .risk-heatmap-legend-badge {
            font-size: 0.7rem;
            color: #212529 !important;
        }
        #tab-heatmaps .risk-analytics-heatmap-row { --heatmap-axis-w: 24px; --heatmap-cell-h: 44px; }
        #tab-heatmaps .risk-heatmap-wrap--compact { margin-bottom: 0; overflow: hidden; }
        #tab-heatmaps .risk-heatmap-wrap--compact .risk-heatmap-title {
            font-size: 0.82rem;
            line-height: 1.25;
            margin-bottom: 0.35rem;
            min-height: 2.5em;
            text-align: center;
        }
        #tab-heatmaps .risk-heatmap-wrap--compact .risk-heatmap-chart-body {
            gap: 0.2rem;
        }
        #tab-heatmaps .risk-heatmap-wrap--compact .risk-heatmap-grid {
            grid-template-columns: var(--heatmap-axis-w) repeat(5, minmax(0, 1fr));
            grid-template-rows: 18px repeat(5, var(--heatmap-cell-h));
            gap: 2px;
            max-width: 100%;
            width: 100%;
            margin-bottom: 0;
        }
        #tab-heatmaps .risk-heatmap-wrap--compact .risk-heatmap-axis-x,
        #tab-heatmaps .risk-heatmap-wrap--compact .risk-heatmap-axis-y { font-size: 0.68rem; }
        #tab-heatmaps .risk-heatmap-wrap--compact .risk-heatmap-cell {
            min-height: var(--heatmap-cell-h);
            padding: 1px 2px;
            border-radius: 3px;
            gap: 0;
            line-height: 1.1;
        }
        #tab-heatmaps .risk-heatmap-wrap--compact .risk-heatmap-count {
            font-size: 0.75rem;
            text-shadow: 0 0 2px #fff, 0 0 2px #fff;
        }
        #tab-heatmaps .risk-heatmap-wrap--compact .risk-heatmap-level {
            font-size: 0.58rem;
            line-height: 1.1;
            max-width: 100%;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        #tab-heatmaps .risk-heatmap-wrap--compact .risk-heatmap-axis-label-x {
            padding-left: 1.1rem;
            font-size: 0.7rem;
        }
        #tab-heatmaps .risk-heatmap-wrap--compact .risk-heatmap-axis-label-y { font-size: 0.7rem; }
        </style>

        <h4 class='page-title mb-3'>{$escaper->escapeHtml($lang['RiskDistribution'] ?? 'Risk distribution')}</h4>
        <div class='row g-3 risk-analytics-pie-row mb-4'>
            <div class='col-lg-3 col-md-6'>
                <div class='border rounded p-2 h-100'>
    ";
    open_risk_approval_status_pie(
        $escaper->escapeHtml($lang['TotalRisk'] ?? 'Total Risk'),
        'risk_analytics_approval_status_pie',
        $teams,
        $owner_id
    );
    echo "
                </div>
            </div>
            <div class='col-lg-3 col-md-6'>
                <div class='border rounded p-2 h-100'>
    ";
    open_risk_level_pie(
        $escaper->escapeHtml($lang['InherentRisk'] ?? 'Inherent Risk'),
        'risk_analytics_inherent_pie',
        $teams,
        'inherent',
        $owner_id
    );
    echo "
                </div>
            </div>
            <div class='col-lg-3 col-md-6'>
                <div class='border rounded p-2 h-100'>
    ";
    open_risk_level_pie(
        $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current Risk'),
        'risk_analytics_current_pie',
        $teams,
        'current',
        $owner_id
    );
    echo "
                </div>
            </div>
            <div class='col-lg-3 col-md-6'>
                <div class='border rounded p-2 h-100'>
    ";
    target_risk_level_pie(
        $escaper->escapeHtml($lang['TargetRiskLevels'] ?? 'Target Risk'),
        $owner_id,
        $teams
    );
    echo "
                </div>
            </div>
        </div>

        <hr class='my-4'>
        <h4 class='page-title mb-3'>{$escaper->escapeHtml($lang['RiskAnalyticsDashboard'] ?? 'Risk Analytics')}</h4>
    ";
    echo "
        <div id='tab-heatmaps'>
                <div class='row g-2 risk-analytics-heatmap-row'>
                    <div class='col-lg-4 col-md-4 col-sm-4'>
    ";
    risk_analytics_render_heatmap(
        $grid_inherent,
        'heatmap-inherent',
        $lang['RiskHeatmapInherent'] ?? 'Inherent risk heatmap (L × I)',
        true
    );
    echo "
                    </div>
                    <div class='col-lg-4 col-md-4 col-sm-4'>
    ";
    risk_analytics_render_heatmap(
        $grid_current,
        'heatmap-current',
        $lang['RiskHeatmapCurrent'] ?? 'Current risk heatmap (L × I)',
        true
    );
    echo "
                    </div>
                    <div class='col-lg-4 col-md-4 col-sm-4'>
    ";
    risk_analytics_render_heatmap(
        $grid_residual,
        'heatmap-residual',
        $lang['RiskHeatmapResidual'] ?? 'Residual risk heatmap (L × I)',
        true
    );
    echo "
                    </div>
                </div>
        </div>

        <div class='modal fade' id='risk-heatmap-cell-modal' tabindex='-1'>
            <div class='modal-dialog modal-lg'>
                <div class='modal-content'>
                    <div class='modal-header'>
                        <h5 class='modal-title' id='risk-heatmap-modal-title'></h5>
                        <button type='button' class='btn-close' data-bs-dismiss='modal'></button>
                    </div>
                    <div class='modal-body'><ul id='risk-heatmap-modal-list' class='list-group list-group-flush'></ul></div>
                </div>
            </div>
        </div>
    ";

    $mgmt_base = $escaper->escapeHtml('../management/view.php?id=');

    echo "
        <script>
        (function() {
            var mgmtBase = '{$mgmt_base}';

            document.querySelectorAll('.risk-heatmap-cell').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    var l = btn.getAttribute('data-l');
                    var i = btn.getAttribute('data-i');
                    var risks = [];
                    try { risks = JSON.parse(btn.getAttribute('data-risks') || '[]'); } catch (e) {}
                    document.getElementById('risk-heatmap-modal-title').textContent =
                        'Likelihood ' + l + ' × Impact ' + i + ' (' + risks.length + ')';
                    var list = document.getElementById('risk-heatmap-modal-list');
                    list.innerHTML = '';
                    if (!risks.length) {
                        list.innerHTML = '<li class=\"list-group-item text-muted\">No risks in this cell.</li>';
                    } else {
                        risks.forEach(function(r) {
                            var li = document.createElement('li');
                            li.className = 'list-group-item d-flex justify-content-between';
                            var a = document.createElement('a');
                            a.href = r.url || (mgmtBase + r.id);
                            a.textContent = '[' + (r.public_id || r.id) + '] ' + (r.subject || '');
                            li.appendChild(a);
                            var span = document.createElement('span');
                            span.className = 'badge bg-secondary';
                            span.textContent = r.score;
                            li.appendChild(span);
                            list.appendChild(li);
                        });
                    }
                    if (typeof bootstrap !== 'undefined') {
                        new bootstrap.Modal(document.getElementById('risk-heatmap-cell-modal')).show();
                    }
                });
            });
        })();
        </script>
    ";
}
