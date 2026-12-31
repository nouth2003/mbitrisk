<?php

declare(strict_types=1);

/**
 * Portfolio-level CE uncertainty dashboard (CRO view, read-only).
 */

require_once realpath(__DIR__ . '/ce_uncertainty_ui_helpers.php');

/**
 * Render portfolio uncertainty dashboard HTML.
 *
 * @param array<string, mixed> $options limit, top_n, iterations
 */
function render_portfolio_uncertainty_dashboard(array $options = []): string
{
    global $lang, $escaper;

    if (!function_exists('ce_ui_is_active')) {
        require_once realpath(__DIR__ . '/../../../includes/ce_risk_scoring_ui.php');
    }
    if (!ce_ui_is_active()) {
        return '';
    }

    $filters = array_merge([
        'limit' => CE_UNCERTAINTY_PORTFOLIO_DEFAULT_LIMIT,
        'top_n' => (int) ($options['top_n'] ?? 15),
        'iterations' => CE_MONTE_CARLO_DEFAULT_ITERATIONS,
    ], $options);

    $portfolio = ce_uncertainty_enrich_portfolio(
        ce_uncertainty_simulate_portfolio_cached($filters)
    );

    if ((int) (($portfolio['summary']['risks_simulated'] ?? 0)) === 0) {
        return '';
    }

    portfolio_uncertainty_dashboard_styles_once();

    ob_start();
    portfolio_uncertainty_dashboard_body($portfolio, $escaper, $lang, $filters);

    return (string) ob_get_clean();
}

/**
 * Echo wrapper for template integration.
 *
 * @param array<string, mixed> $options
 */
function ce_render_portfolio_uncertainty_dashboard(array $options = []): void
{
    echo render_portfolio_uncertainty_dashboard($options);
}

/**
 * Collapsible portfolio section for risk Target tab (reporting users).
 *
 * @param array<string, mixed> $options
 */
function ce_render_portfolio_uncertainty_collapsible(array $options = []): void
{
    global $lang, $escaper;

    if (!ce_uncertainty_rbac_can_view_portfolio()) {
        return;
    }

    $filters = array_merge([
        'limit' => CE_UNCERTAINTY_PORTFOLIO_DEFAULT_LIMIT,
        'top_n' => (int) ($options['top_n'] ?? 15),
    ], $options);

    $portfolio = ce_uncertainty_simulate_portfolio_cached($filters);
    $summary = (array) ($portfolio['summary'] ?? []);

    $html = render_portfolio_uncertainty_dashboard($options);
    if ($html === '') {
        return;
    }

    if (!function_exists('ce_render_intel_collapsible_panel')) {
        require_once realpath(__DIR__ . '/../../../includes/ce_mitigation_controls_ui.php');
    }

    $title = $lang['CEPortfolioUncertaintyTitle'] ?? 'Portfolio Uncertainty (CRO)';

    $header_hint = sprintf(
        '%d risks · %s safe · %s at risk',
        (int) ($summary['risks_simulated'] ?? 0),
        format_percent(((float) ($summary['pct_safe'] ?? 0)) / 100.0, 0),
        format_percent(((float) ($summary['pct_at_risk'] ?? 0)) / 100.0, 0)
    );

    ce_render_intel_collapsible_panel(
        'portfolio-uncertainty',
        0,
        $title,
        static function () use ($html): void {
            echo $html;
        },
        '<span class="text-muted small ms-2">' . $escaper->escapeHtml($header_hint) . '</span>',
        '',
        'ce-portfolio-uncertainty-panel'
    );
}

/**
 * @param array<string, mixed> $portfolio
 * @param array<string, mixed> $filters
 */
function portfolio_uncertainty_dashboard_body(array $portfolio, $escaper, array $lang, array $filters): void
{
    $summary = (array) ($portfolio['summary'] ?? []);
    $buckets = (array) ($portfolio['probability_buckets'] ?? []);
    $top_n = (int) ($filters['top_n'] ?? 15);

    echo '<div class="ce-portfolio-uncertainty" id="ce-portfolio-uncertainty-dashboard">';

    echo '<div class="mb-3">';
    echo '<h5 class="fw-semibold mb-1">' . $escaper->escapeHtml($lang['CEPortfolioUncertaintyTitle'] ?? 'Portfolio Uncertainty Dashboard') . '</h5>';
    echo '<p class="text-muted small mb-0">' . $escaper->escapeHtml($lang['CEPortfolioUncertaintySubtitle'] ?? 'Monte Carlo view of target attainment and tail risk across the portfolio.') . '</p>';
    echo '</div>';

    portfolio_uncertainty_render_kpi_cards($summary, $escaper, $lang);
    portfolio_uncertainty_render_distribution_bar($buckets, (int) ($summary['risks_simulated'] ?? 0), $escaper, $lang);

    echo '<div class="row g-3 mt-1">';
    echo '<div class="col-lg-7">';
    portfolio_uncertainty_render_at_risk_table($portfolio, $top_n, $escaper, $lang);
    echo '</div><div class="col-lg-5">';
    portfolio_uncertainty_render_tail_risk_table($portfolio, $top_n, $escaper, $lang);
    echo '</div></div>';

    portfolio_uncertainty_render_insights($portfolio, $escaper, $lang);

    echo '<p class="text-muted small mt-3 mb-0">';
    echo $escaper->escapeHtml(sprintf(
        $lang['CEPortfolioSimMeta'] ?? 'Simulated %d risk(s) · %d iterations · read-only',
        (int) ($summary['risks_simulated'] ?? 0),
        (int) (($portfolio['simulation_meta']['iterations'] ?? CE_MONTE_CARLO_DEFAULT_ITERATIONS))
    ));
    echo '</p>';

    echo '</div>';
}

/**
 * @param array<string, mixed> $summary
 */
function portfolio_uncertainty_render_kpi_cards(array $summary, $escaper, array $lang): void
{
    $cards = [
        ['key' => 'pct_safe', 'label' => $lang['CESafe'] ?? 'Safe', 'icon' => '✅', 'class' => 'ce-pud-card--green'],
        ['key' => 'pct_moderate', 'label' => $lang['CEModerate'] ?? 'Moderate', 'icon' => '⚠', 'class' => 'ce-pud-card--yellow'],
        ['key' => 'pct_at_risk', 'label' => $lang['CEAtRisk'] ?? 'At risk', 'icon' => '❌', 'class' => 'ce-pud-card--red'],
        ['key' => 'high_tail_count', 'label' => $lang['CEHighTail'] ?? 'High tail risk', 'icon' => '🔥', 'class' => 'ce-pud-card--orange', 'suffix' => ''],
    ];

    echo '<div class="row g-3 ce-pud-kpi-row mb-3">';
    foreach ($cards as $card) {
        $val = (float) ($summary[$card['key']] ?? 0);
        $display = $card['key'] === 'high_tail_count'
            ? (string) (int) $val
            : number_format($val, 0) . '%';
        echo '<div class="col-6 col-md-3">';
        echo '<div class="ce-pud-card ' . $escaper->escapeHtml($card['class']) . '">';
        echo '<div class="ce-pud-card__icon">' . $escaper->escapeHtml($card['icon']) . '</div>';
        echo '<div class="ce-pud-card__value">' . $escaper->escapeHtml($display) . '</div>';
        echo '<div class="ce-pud-card__label">' . $escaper->escapeHtml($card['label']) . '</div>';
        echo '</div></div>';
    }
    echo '</div>';
}

/**
 * @param array<string, mixed> $buckets
 */
function portfolio_uncertainty_render_distribution_bar(array $buckets, int $total, $escaper, array $lang): void
{
    if ($total <= 0) {
        return;
    }

    $safe = (int) ($buckets['safe'] ?? 0);
    $mod = (int) ($buckets['moderate'] ?? 0);
    $risk = (int) ($buckets['at_risk'] ?? 0);
    $safe_pct = ($safe / $total) * 100.0;
    $mod_pct = ($mod / $total) * 100.0;
    $risk_pct = ($risk / $total) * 100.0;

    echo '<div class="ce-pud-dist mb-3">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['CEProbDistribution'] ?? 'Probability distribution') . '</div>';
    echo '<div class="ce-pud-dist-bar d-flex rounded overflow-hidden" role="img" aria-label="Probability distribution">';
    if ($safe_pct > 0) {
        echo '<div class="ce-pud-dist-seg ce-pud-dist-seg--green" style="width:' . round($safe_pct, 2) . '%" title="80–100%: ' . $safe . '"></div>';
    }
    if ($mod_pct > 0) {
        echo '<div class="ce-pud-dist-seg ce-pud-dist-seg--yellow" style="width:' . round($mod_pct, 2) . '%" title="50–80%: ' . $mod . '"></div>';
    }
    if ($risk_pct > 0) {
        echo '<div class="ce-pud-dist-seg ce-pud-dist-seg--red" style="width:' . round($risk_pct, 2) . '%" title="0–50%: ' . $risk . '"></div>';
    }
    echo '</div>';
    echo '<div class="d-flex justify-content-between small text-muted mt-1">';
    echo '<span>0–50% (' . $escaper->escapeHtml((string) $risk) . ')</span>';
    echo '<span>50–80% (' . $escaper->escapeHtml((string) $mod) . ')</span>';
    echo '<span>80–100% (' . $escaper->escapeHtml((string) $safe) . ')</span>';
    echo '</div></div>';
}

/**
 * @param array<string, mixed> $portfolio
 */
function portfolio_uncertainty_render_at_risk_table(array $portfolio, int $top_n, $escaper, array $lang): void
{
    $rows = (array) ($portfolio['risk_rows'] ?? []);
    $flagged = array_values(array_filter($rows, static fn (array $r) => !empty($r['false_security'])));
    $display = array_slice($flagged !== [] ? $flagged : $rows, 0, $top_n);

    echo '<div class="ce-pud-table-wrap">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['CEAtRiskUnderUncertainty'] ?? 'At risk under uncertainty') . '</div>';
    echo '<div class="table-responsive"><table class="table table-sm table-hover ce-pud-table mb-0">';
    echo '<thead><tr>';
    echo '<th>' . $escaper->escapeHtml($lang['Risk'] ?? 'Risk') . '</th>';
    echo '<th>' . $escaper->escapeHtml($lang['Deterministic'] ?? 'Deterministic') . '</th>';
    echo '<th>' . $escaper->escapeHtml($lang['Probability'] ?? 'Probability') . '</th>';
    echo '<th>' . $escaper->escapeHtml($lang['Flag'] ?? 'Flag') . '</th>';
    echo '</tr></thead><tbody>';

    if ($display === []) {
        echo '<tr><td colspan="4" class="text-muted">' . $escaper->escapeHtml($lang['NoData'] ?? 'No data') . '</td></tr>';
    }

    foreach ($display as $row) {
        $prob = (float) ($row['probability_meeting_target'] ?? 0);
        $flag = portfolio_uncertainty_delta_flag($row);
        echo '<tr>';
        echo '<td>#' . $escaper->escapeHtml((string) ($row['risk_id'] ?? '')) . '</td>';
        echo '<td>' . $escaper->escapeHtml((string) ($row['deterministic_status'] ?? '')) . '</td>';
        echo '<td>' . $escaper->escapeHtml(format_percent($prob)) . '</td>';
        echo '<td>' . $escaper->escapeHtml($flag) . '</td>';
        echo '</tr>';
    }

    echo '</tbody></table></div></div>';
}

/**
 * @param array<string, mixed> $portfolio
 */
function portfolio_uncertainty_render_tail_risk_table(array $portfolio, int $top_n, $escaper, array $lang): void
{
    $rows = array_slice((array) ($portfolio['tail_risks_sorted'] ?? $portfolio['tail_risks'] ?? []), 0, $top_n);

    echo '<div class="ce-pud-table-wrap">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['CETailRiskTable'] ?? 'Tail risk (P95 residual)') . '</div>';
    echo '<div class="table-responsive"><table class="table table-sm table-hover ce-pud-table mb-0">';
    echo '<thead><tr>';
    echo '<th>' . $escaper->escapeHtml($lang['Risk'] ?? 'Risk') . '</th>';
    echo '<th>P95</th><th>' . $escaper->escapeHtml($lang['Target'] ?? 'Target') . '</th><th>Ratio</th>';
    echo '</tr></thead><tbody>';

    foreach ($rows as $row) {
        $ratio = $row['ratio_to_target'] ?? null;
        $ratio_display = is_numeric($ratio) ? number_format((float) $ratio, 1) . '×' : '—';
        $hot = is_numeric($ratio) && (float) $ratio > CE_UNCERTAINTY_TAIL_RATIO_WARNING;
        echo '<tr' . ($hot ? ' class="ce-pud-row-hot"' : '') . '>';
        echo '<td>#' . $escaper->escapeHtml((string) ($row['risk_id'] ?? '')) . '</td>';
        echo '<td>' . $escaper->escapeHtml(number_format((float) ($row['residual_p95'] ?? 0), 3)) . '</td>';
        echo '<td>' . $escaper->escapeHtml(number_format((float) ($row['target_residual'] ?? 0), 3)) . '</td>';
        echo '<td>' . ($hot ? '🔥 ' : '') . $escaper->escapeHtml($ratio_display) . '</td>';
        echo '</tr>';
    }

    echo '</tbody></table></div></div>';
}

/**
 * @param array<string, mixed> $row
 */
function portfolio_uncertainty_delta_flag(array $row): string
{
    $prob = (float) ($row['probability_meeting_target'] ?? 0);
    if (!empty($row['false_security'])) {
        return $prob < CE_UNCERTAINTY_PROB_YELLOW ? '❌' : '⚠';
    }
    if ($prob >= CE_UNCERTAINTY_PROB_GREEN) {
        return '✅';
    }
    if ($prob >= CE_UNCERTAINTY_PROB_YELLOW) {
        return '⚠';
    }

    return '❌';
}

/**
 * @param array<string, mixed> $portfolio
 */
function portfolio_uncertainty_render_insights(array $portfolio, $escaper, array $lang): void
{
    $insights = ce_uncertainty_build_portfolio_insights($portfolio, $lang);
    if ($insights === []) {
        return;
    }

    echo '<div class="ce-pud-insights mt-3">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['CEPortfolioInsights'] ?? 'Portfolio insights') . '</div>';
    echo '<ul class="mb-0 ps-3 small">';
    foreach ($insights as $line) {
        echo '<li>' . $escaper->escapeHtml($line) . '</li>';
    }
    echo '</ul></div>';
}

function portfolio_uncertainty_dashboard_styles_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo '<style>
.ce-pud-card { border-radius:10px; padding:1rem; border:1px solid #dee2e6; height:100%; text-align:center; }
.ce-pud-card__icon { font-size:1.25rem; }
.ce-pud-card__value { font-size:1.5rem; font-weight:700; line-height:1.2; }
.ce-pud-card__label { font-size:.75rem; color:#6c757d; }
.ce-pud-card--green { background:#ecfdf3; border-color:#198754; }
.ce-pud-card--yellow { background:#fffbeb; border-color:#ffc107; }
.ce-pud-card--red { background:#fff5f5; border-color:#dc3545; }
.ce-pud-card--orange { background:#fff8f0; border-color:#fd7e14; }
.ce-pud-dist-bar { height:24px; background:#e9ecef; }
.ce-pud-dist-seg--green { background:#198754; }
.ce-pud-dist-seg--yellow { background:#ffc107; }
.ce-pud-dist-seg--red { background:#dc3545; }
.ce-pud-table-wrap { background:#f8f9fa; border-radius:8px; padding:.75rem; height:100%; }
.ce-pud-row-hot { background:#fff5f5 !important; }
.ce-pud-insights { background:#f0f7ff; border:1px solid #cfe2ff; border-radius:8px; padding:.75rem 1rem; }
</style>';
}
