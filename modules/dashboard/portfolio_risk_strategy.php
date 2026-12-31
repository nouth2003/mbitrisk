<?php

declare(strict_types=1);

/**
 * CRO Portfolio Risk Strategy Dashboard (read-only visualization).
 */

require_once realpath(__DIR__ . '/../../includes/ce_portfolio_risk_strategy.php');

/**
 * Render full executive dashboard.
 *
 * @param array<string, mixed> $filters
 */
function render_portfolio_risk_strategy_dashboard(array $filters = []): void
{
    global $lang, $escaper;

    if (!function_exists('ce_ui_is_active')) {
        require_once realpath(__DIR__ . '/../../includes/ce_risk_scoring_ui.php');
    }
    if (!ce_ui_is_active()) {
        echo '<div class="alert alert-warning">CE scoring is not active.</div>';

        return;
    }

    $data = get_portfolio_risk_strategy($filters);
    portfolio_risk_strategy_styles_once();

    $title = $lang['PortfolioRiskStrategyTitle'] ?? 'Portfolio Risk Strategy';
    $subtitle = $lang['PortfolioRiskStrategySubtitle']
        ?? 'Are we on track to meet risk targets, and where should we act first?';

    echo '<div class="prs-dashboard" id="portfolio-risk-strategy-dashboard">';
    echo '<div class="prs-header mb-4">';
    echo '<h4 class="fw-semibold mb-1">' . $escaper->escapeHtml($title) . '</h4>';
    echo '<p class="text-muted mb-0">' . $escaper->escapeHtml($subtitle) . '</p>';
    echo '</div>';

    portfolio_risk_strategy_render_executive_summary($data, $escaper, $lang);
    portfolio_risk_strategy_render_distribution($data, $escaper, $lang);
    echo '<div class="row g-3 mt-1">';
    echo '<div class="col-lg-7">';
    portfolio_risk_strategy_render_top_risks_table($data, $escaper, $lang);
    echo '</div><div class="col-lg-5">';
    portfolio_risk_strategy_render_insights_panel($data, $escaper, $lang);
    portfolio_risk_strategy_render_recommendations($data, $escaper, $lang);
    echo '</div></div>';

    portfolio_risk_strategy_render_gap_metrics_footer($data, $escaper, $lang);

    echo '<hr class="my-4">';
    render_ce_uncertainty_dashboard([
        'limit' => max(0, (int) ($filters['limit'] ?? 0)) ?: CE_UNCERTAINTY_PORTFOLIO_DEFAULT_LIMIT,
        'top_n' => (int) ($filters['top_n'] ?? 15),
        'iterations' => CE_PORTFOLIO_UNCERTAINTY_DEFAULT_ITERATIONS,
    ]);

    echo '<p class="text-muted small mt-3 mb-0">'
        . $escaper->escapeHtml($lang['PortfolioRiskStrategyReadOnly'] ?? 'Read-only strategic view — no controls or CE values are modified.')
        . '</p>';
    echo '</div>';
}

/**
 * @param array<string, mixed> $data
 */
function portfolio_risk_strategy_render_executive_summary($data, $escaper, array $lang): void
{
    $perf = (array) ($data['performance'] ?? []);
    $summary = (array) ($data['summary'] ?? []);

    $cards = [
        ['key' => 'pct_on_track', 'label' => $lang['PRSOnTrack'] ?? 'On track', 'icon' => '✔', 'class' => 'prs-card--green'],
        ['key' => 'pct_meeting_target', 'label' => $lang['PRSMeetingTarget'] ?? 'Meeting target band', 'icon' => '◆', 'class' => 'prs-card--teal'],
        ['key' => 'pct_at_risk', 'label' => $lang['PRSAtRisk'] ?? 'At risk', 'icon' => '⚠', 'class' => 'prs-card--orange'],
        ['key' => 'pct_critical', 'label' => $lang['PRSCritical'] ?? 'Critical gap', 'icon' => '🔥', 'class' => 'prs-card--red'],
    ];

    echo '<div class="row g-3 prs-exec-summary">';
    foreach ($cards as $card) {
        $val = (float) ($perf[$card['key']] ?? 0);
        echo '<div class="col-6 col-md-3">';
        echo '<div class="prs-card ' . $escaper->escapeHtml($card['class']) . '">';
        echo '<div class="prs-card__icon">' . $escaper->escapeHtml($card['icon']) . '</div>';
        echo '<div class="prs-card__value">' . $escaper->escapeHtml(number_format($val, 0)) . '%</div>';
        echo '<div class="prs-card__label">' . $escaper->escapeHtml($card['label']) . '</div>';
        echo '<div class="prs-card__sub">' . (int) ($summary['total_risks'] ?? 0) . ' risks with targets</div>';
        echo '</div></div>';
    }
    echo '</div>';
}

/**
 * @param array<string, mixed> $data
 */
function portfolio_risk_strategy_render_distribution($data, $escaper, array $lang): void
{
    $dist = (array) ($data['distribution'] ?? []);
    $total = max(1, array_sum(array_map('intval', $dist)));
    $segments = [
        'on_track' => ['label' => 'ON TRACK', 'class' => 'prs-bar--green'],
        'under_control' => ['label' => 'UNDER CONTROL', 'class' => 'prs-bar--yellow'],
        'at_risk' => ['label' => 'AT RISK', 'class' => 'prs-bar--orange'],
        'critical_gap' => ['label' => 'CRITICAL', 'class' => 'prs-bar--red'],
    ];

    echo '<div class="prs-section card border mt-4"><div class="card-body">';
    echo '<h6 class="fw-semibold mb-3">' . $escaper->escapeHtml($lang['PRSGapDistribution'] ?? 'Gap severity distribution') . '</h6>';
    echo '<div class="prs-stacked-bar" role="img" aria-label="Gap distribution">';
    foreach ($segments as $key => $seg) {
        $count = (int) ($dist[$key] ?? 0);
        if ($count <= 0) {
            continue;
        }
        $pct = round(($count / $total) * 100.0, 1);
        echo '<div class="prs-stacked-bar__seg ' . $escaper->escapeHtml($seg['class']) . '" style="width:' . $pct . '%" title="'
            . $escaper->escapeHtml($seg['label'] . ': ' . $count) . '">';
        echo '<span>' . $escaper->escapeHtml($seg['label']) . ' ' . $count . '</span>';
        echo '</div>';
    }
    echo '</div><div class="prs-legend d-flex flex-wrap gap-3 mt-2 small">';
    foreach ($segments as $key => $seg) {
        $count = (int) ($dist[$key] ?? 0);
        echo '<span><i class="prs-legend-dot ' . $escaper->escapeHtml($seg['class']) . '"></i> '
            . $escaper->escapeHtml($seg['label']) . ': ' . $count . '</span>';
    }
    echo '</div></div></div>';
}

/**
 * @param array<string, mixed> $data
 */
function portfolio_risk_strategy_render_top_risks_table($data, $escaper, array $lang): void
{
    $rows = (array) ($data['top_risks'] ?? []);
    $base = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '..';

    echo '<div class="prs-section card border h-100"><div class="card-body">';
    echo '<h6 class="fw-semibold mb-3">' . $escaper->escapeHtml($lang['PRSTopRisks'] ?? 'Top risks by residual gap') . '</h6>';
    if ($rows === []) {
        echo '<p class="text-muted small mb-0">' . $escaper->escapeHtml($lang['PRSNoData'] ?? 'No risks with target constraints found.') . '</p>';
        echo '</div></div>';

        return;
    }

    echo '<div class="table-responsive"><table class="table table-sm table-hover mb-0 prs-top-table">';
    echo '<thead><tr>';
    echo '<th>' . $escaper->escapeHtml($lang['Risk'] ?? 'Risk') . '</th>';
    echo '<th class="text-end">' . $escaper->escapeHtml($lang['PRSGapPct'] ?? 'Gap %') . '</th>';
    echo '<th>' . $escaper->escapeHtml($lang['Status'] ?? 'Status') . '</th>';
    echo '<th>' . $escaper->escapeHtml($lang['PRSDominantAxis'] ?? 'Dominant') . '</th>';
    echo '</tr></thead><tbody>';

    foreach ($rows as $row) {
        $rid = (int) ($row['risk_id'] ?? 0);
        $status = (string) ($row['status'] ?? '');
        echo '<tr>';
        echo '<td><a href="' . $escaper->escapeHtml($base . '/management/view.php?id=' . $rid) . '">#' . $rid . '</a></td>';
        echo '<td class="text-end">' . $escaper->escapeHtml(number_format((float) ($row['gap_total_pct'] ?? 0) * 100, 0)) . '%</td>';
        echo '<td>' . portfolio_risk_strategy_status_badge($status, $escaper) . '</td>';
        echo '<td class="small text-muted">' . $escaper->escapeHtml(ucfirst((string) ($row['dominant_axis'] ?? ''))) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div></div></div>';
}

/**
 * @param array<string, mixed> $data
 */
function portfolio_risk_strategy_render_insights_panel($data, $escaper, array $lang): void
{
    $insights = (array) ($data['systemic_insights'] ?? []);

    echo '<div class="prs-section card border mb-3"><div class="card-body">';
    echo '<h6 class="fw-semibold mb-3">' . $escaper->escapeHtml($lang['PRSSystemicInsights'] ?? 'Systemic insights') . '</h6>';
    if ($insights === []) {
        echo '<p class="text-muted small mb-0">' . $escaper->escapeHtml($lang['PRSNoInsights'] ?? 'No systemic patterns detected.') . '</p>';
    } else {
        echo '<ul class="list-unstyled mb-0 prs-insights-list">';
        foreach ($insights as $insight) {
            $sev = (string) ($insight['severity'] ?? 'medium');
            echo '<li class="prs-insight prs-insight--' . $escaper->escapeHtml($sev) . '">';
            echo $escaper->escapeHtml((string) ($insight['message'] ?? ''));
            echo '</li>';
        }
        echo '</ul>';
    }
    echo '</div></div>';
}

/**
 * @param array<string, mixed> $data
 */
function portfolio_risk_strategy_render_recommendations($data, $escaper, array $lang): void
{
    $recs = (array) ($data['recommendations'] ?? []);

    echo '<div class="prs-section card border"><div class="card-body">';
    echo '<h6 class="fw-semibold mb-3">' . $escaper->escapeHtml($lang['PRSRecommendations'] ?? 'Strategic recommendations') . '</h6>';
    if ($recs === []) {
        echo '<p class="text-muted small mb-0">' . $escaper->escapeHtml($lang['PRSNoRecs'] ?? 'No recommendations at this time.') . '</p>';
    } else {
        echo '<ol class="mb-0 ps-3 small prs-rec-list">';
        foreach ($recs as $rec) {
            echo '<li class="mb-2">' . $escaper->escapeHtml((string) ($rec['message'] ?? '')) . '</li>';
        }
        echo '</ol>';
    }
    echo '</div></div>';
}

/**
 * @param array<string, mixed> $data
 */
function portfolio_risk_strategy_render_gap_metrics_footer($data, $escaper, array $lang): void
{
    $gm = (array) ($data['gap_metrics'] ?? []);

    echo '<div class="prs-metrics row g-2 mt-3 small text-muted">';
    $metrics = [
        'avg_gap_L' => $lang['PRSAvgGapL'] ?? 'Avg gap L',
        'avg_gap_I' => $lang['PRSAvgGapI'] ?? 'Avg gap I',
        'avg_gap_total' => $lang['PRSAvgGapTotal'] ?? 'Avg residual gap',
        'weighted_gap_total' => $lang['PRSWeightedGap'] ?? 'Inherent-weighted gap',
    ];
    foreach ($metrics as $key => $label) {
        echo '<div class="col-6 col-md-3"><span class="fw-semibold">' . $escaper->escapeHtml($label) . ':</span> ';
        echo $escaper->escapeHtml(number_format((float) ($gm[$key] ?? 0), 2));
        echo '</div>';
    }
    echo '</div>';
}

function portfolio_risk_strategy_status_badge(string $status, $escaper): string
{
    $map = [
        'on_track' => 'bg-success',
        'under_control' => 'bg-info text-dark',
        'at_risk' => 'bg-warning text-dark',
        'critical_gap' => 'bg-danger',
    ];
    $labels = [
        'on_track' => 'ON TRACK',
        'under_control' => 'UNDER CONTROL',
        'at_risk' => 'AT RISK',
        'critical_gap' => 'CRITICAL',
    ];
    $cls = $map[$status] ?? 'bg-secondary';
    $lbl = $labels[$status] ?? strtoupper(str_replace('_', ' ', $status));

    return '<span class="badge ' . $escaper->escapeHtml($cls) . ' prs-status-badge">' . $escaper->escapeHtml($lbl) . '</span>';
}

function portfolio_risk_strategy_styles_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo '<style>
.prs-dashboard { --prs-green:#198754; --prs-yellow:#ffc107; --prs-orange:#fd7e14; --prs-red:#dc3545; --prs-teal:#20c997; }
.prs-card { border-radius:10px; padding:1rem 1.1rem; border:1px solid #e9ecef; background:#fff; min-height:110px; }
.prs-card--green { border-left:4px solid var(--prs-green); }
.prs-card--teal { border-left:4px solid var(--prs-teal); }
.prs-card--orange { border-left:4px solid var(--prs-orange); }
.prs-card--red { border-left:4px solid var(--prs-red); }
.prs-card__value { font-size:1.75rem; font-weight:700; line-height:1.1; }
.prs-card__label { font-size:.85rem; font-weight:600; color:#495057; }
.prs-card__sub { font-size:.75rem; color:#868e96; }
.prs-stacked-bar { display:flex; height:36px; border-radius:6px; overflow:hidden; background:#f1f3f5; }
.prs-stacked-bar__seg { display:flex; align-items:center; justify-content:center; font-size:.65rem; font-weight:700; color:#fff; min-width:2px; white-space:nowrap; overflow:hidden; }
.prs-bar--green { background:var(--prs-green); }
.prs-bar--yellow { background:var(--prs-yellow); color:#212529; }
.prs-bar--orange { background:var(--prs-orange); }
.prs-bar--red { background:var(--prs-red); }
.prs-legend-dot { display:inline-block; width:10px; height:10px; border-radius:50%; margin-right:4px; vertical-align:middle; }
.prs-insight { padding:.5rem .65rem; margin-bottom:.5rem; border-radius:6px; background:#f8f9fa; border-left:3px solid #adb5bd; font-size:.85rem; }
.prs-insight--high { border-left-color:var(--prs-red); background:#fff5f5; }
.prs-insight--medium { border-left-color:var(--prs-orange); background:#fff8f0; }
.prs-status-badge { font-size:.65rem; letter-spacing:.03em; }
.prs-top-table td, .prs-top-table th { vertical-align:middle; }
</style>';
}

/**
 * JSON API helper for integrations / future widgets.
 *
 * @return never
 */
function portfolio_risk_strategy_json_response(array $filters = []): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(get_portfolio_risk_strategy($filters), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}
