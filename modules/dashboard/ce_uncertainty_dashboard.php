<?php

declare(strict_types=1);

/**
 * CRO Portfolio CE Uncertainty Dashboard — decision-oriented reporting UI.
 */

require_once realpath(__DIR__ . '/../../includes/ce_portfolio_uncertainty_engine.php');
require_once realpath(__DIR__ . '/../risk/components/ce_uncertainty_ui_helpers.php');

/**
 * Load portfolio uncertainty assessment (request-scoped via engine cache).
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_uncertainty_dashboard_load(array $options = []): array
{
    $filters = array_merge([
        'limit' => CE_UNCERTAINTY_PORTFOLIO_DEFAULT_LIMIT,
        'iterations' => CE_PORTFOLIO_UNCERTAINTY_DEFAULT_ITERATIONS,
        'top_n' => 15,
        'only_active' => true,
    ], $options);

    return get_portfolio_ce_uncertainty($filters);
}

/**
 * @param array<string, mixed> $options
 */
function render_ce_uncertainty_dashboard(array $options = []): void
{
    global $lang, $escaper;

    if (!function_exists('ce_ui_is_active')) {
        require_once realpath(__DIR__ . '/../../includes/ce_risk_scoring_ui.php');
    }
    if (!ce_ui_is_active()) {
        echo '<div class="alert alert-warning">CE scoring is not active.</div>';

        return;
    }

    $data = ce_uncertainty_dashboard_load($options);
    if ((int) (($data['summary']['total_risks'] ?? 0)) === 0) {
        echo '<div class="alert alert-info">'
            . $escaper->escapeHtml($lang['CEPortfolioNoAssessableRisks'] ?? 'No active risks with target CE constraints to assess.')
            . '</div>';

        return;
    }

    ce_uncertainty_dashboard_styles_once();
    ce_uncertainty_dashboard_body($data, $escaper, $lang);
}

function ce_uncertainty_dashboard_styles_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo '<style>
.ce-ud-card{border-radius:10px;padding:1rem;border:1px solid #dee2e6;height:100%;text-align:center}
.ce-ud-card__value{font-size:1.75rem;font-weight:700;line-height:1.1}
.ce-ud-card__label{font-size:.78rem;color:#6c757d;margin-top:.25rem}
.ce-ud-card--green{background:#ecfdf3;border-color:#198754}
.ce-ud-card--yellow{background:#fffbeb;border-color:#ffc107}
.ce-ud-card--red{background:#fff5f5;border-color:#dc3545}
.ce-ud-panel{background:#f8f9fa;border-radius:8px;padding:.85rem 1rem;height:100%}
.ce-ud-insights{background:#f0f7ff;border:1px solid #cfe2ff;border-radius:8px;padding:.85rem 1rem}
.ce-ud-map{position:relative;height:320px;border:1px solid #dee2e6;border-radius:8px;background:linear-gradient(135deg,#ecfdf3 0%,#fffbeb 45%,#fff5f5 100%);overflow:hidden}
.ce-ud-map-axis-x,.ce-ud-map-axis-y{position:absolute;font-size:.7rem;color:#6c757d;font-weight:600}
.ce-ud-map-axis-x{bottom:6px;left:50%;transform:translateX(-50%)}
.ce-ud-map-axis-y{top:50%;left:6px;transform:rotate(-90deg) translateX(-50%);transform-origin:left top}
.ce-ud-map-dot{position:absolute;width:10px;height:10px;border-radius:50%;border:1px solid rgba(0,0,0,.25);transform:translate(-50%,50%);cursor:default}
.ce-ud-map-dot--green{background:#198754}
.ce-ud-map-dot--yellow{background:#ffc107}
.ce-ud-map-dot--red{background:#dc3545}
.ce-ud-map-quadrant{position:absolute;font-size:.65rem;color:rgba(0,0,0,.45);font-weight:600}
.ce-ud-row-hot{background:#fff5f5!important}
</style>';
}

/**
 * @param array<string, mixed> $data
 */
function ce_uncertainty_dashboard_body(array $data, $escaper, array $lang): void
{
    $summary = (array) ($data['summary'] ?? []);
    $dist = (array) ($summary['probability_distribution'] ?? []);

    echo '<div class="ce-uncertainty-dashboard" id="ce-uncertainty-dashboard">';
    echo '<div class="mb-3">';
    echo '<h5 class="fw-semibold mb-1">' . $escaper->escapeHtml($lang['CEPortfolioUncertaintyTitle'] ?? 'Portfolio CE Uncertainty Assessment') . '</h5>';
    echo '<p class="text-muted small mb-0">' . $escaper->escapeHtml($lang['CEPortfolioUncertaintySubtitle']
        ?? 'How confident are we that current controls will achieve target risk posture under uncertainty?') . '</p>';
    echo '</div>';

    ce_uncertainty_dashboard_confidence_cards($summary, $dist, $escaper, $lang);
    echo '<div class="row g-3 mt-1">';
    echo '<div class="col-lg-6">';
    ce_uncertainty_dashboard_false_confidence_table($data, $escaper, $lang);
    echo '</div><div class="col-lg-6">';
    ce_uncertainty_dashboard_tail_risk_table($data, $escaper, $lang);
    echo '</div></div>';

    echo '<div class="row g-3 mt-1"><div class="col-12">';
    ce_uncertainty_dashboard_risk_map($data, $escaper, $lang);
    echo '</div></div>';

    ce_uncertainty_dashboard_insights($data, $escaper, $lang);

    $meta = (array) ($data['simulation_meta'] ?? []);
    echo '<p class="text-muted small mt-3 mb-0">';
    echo $escaper->escapeHtml(sprintf(
        $lang['CEPortfolioSimMeta'] ?? 'Assessed %d active risk(s) · %d iterations · %.1fs · read-only',
        (int) ($summary['total_risks'] ?? 0),
        (int) ($meta['iterations'] ?? CE_PORTFOLIO_UNCERTAINTY_DEFAULT_ITERATIONS),
        (float) ($meta['runtime_sec'] ?? 0)
    ));
    if (!empty($meta['timed_out'])) {
        echo ' · ' . $escaper->escapeHtml($lang['CEPortfolioTimedOut'] ?? 'partial batch (time limit)');
    }
    echo '</p></div>';
}

/**
 * @param array<string, mixed> $summary
 * @param array<string, int> $dist
 */
function ce_uncertainty_dashboard_confidence_cards(array $summary, array $dist, $escaper, array $lang): void
{
    $cards = [
        [
            'count' => (int) ($dist['high_confidence'] ?? 0),
            'label' => $lang['CEProbHighCard'] ?? 'Risks likely meeting target',
            'sub' => '>80% probability',
            'class' => 'ce-ud-card--green',
        ],
        [
            'count' => (int) ($dist['medium_confidence'] ?? 0),
            'label' => $lang['CEProbModerateCard'] ?? 'Risks uncertain',
            'sub' => '50–80% probability',
            'class' => 'ce-ud-card--yellow',
        ],
        [
            'count' => (int) ($dist['low_confidence'] ?? 0),
            'label' => $lang['CEProbLowCard'] ?? 'Risks likely failing',
            'sub' => '<50% probability',
            'class' => 'ce-ud-card--red',
        ],
    ];

    echo '<div class="row g-3">';
    foreach ($cards as $card) {
        echo '<div class="col-md-4"><div class="ce-ud-card ' . $escaper->escapeHtml($card['class']) . '">';
        echo '<div class="ce-ud-card__value">' . $escaper->escapeHtml((string) $card['count']) . '</div>';
        echo '<div class="ce-ud-card__label fw-semibold">' . $escaper->escapeHtml($card['label']) . '</div>';
        echo '<div class="text-muted small">' . $escaper->escapeHtml($card['sub']) . '</div>';
        echo '</div></div>';
    }
    echo '</div>';
}

/**
 * @param array<string, mixed> $data
 */
function ce_uncertainty_dashboard_false_confidence_table(array $data, $escaper, array $lang): void
{
    $rows = array_values(array_filter(
        (array) ($data['risks'] ?? []),
        static fn (array $r) => !empty($r['analysis']['false_confidence'])
    ));

    usort($rows, static fn (array $a, array $b) =>
        ((float) ($a['simulation']['probability_meeting_target'] ?? 1))
        <=> ((float) ($b['simulation']['probability_meeting_target'] ?? 1)));

    echo '<div class="ce-ud-panel">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['CEFalseConfidenceTitle'] ?? 'False confidence detection') . '</div>';
    echo '<p class="text-muted small">' . $escaper->escapeHtml($lang['CEFalseConfidenceHint'] ?? 'Deterministic OK but simulation FAIL') . '</p>';
    echo '<div class="table-responsive"><table class="table table-sm table-hover mb-0">';
    echo '<thead><tr><th>' . $escaper->escapeHtml($lang['Risk'] ?? 'Risk') . '</th><th>Status</th><th>Prob</th><th>P95</th></tr></thead><tbody>';

    if ($rows === []) {
        echo '<tr><td colspan="4" class="text-muted">' . $escaper->escapeHtml($lang['NoData'] ?? 'No false-confidence risks') . '</td></tr>';
    }

    foreach (array_slice($rows, 0, 12) as $row) {
        echo '<tr class="ce-ud-row-hot">';
        echo '<td>#' . $escaper->escapeHtml((string) ($row['risk_id'] ?? '')) . '</td>';
        echo '<td>' . $escaper->escapeHtml((string) ($row['deterministic']['status'] ?? '')) . '</td>';
        echo '<td>' . $escaper->escapeHtml(format_percent((float) ($row['simulation']['probability_meeting_target'] ?? 0))) . '</td>';
        echo '<td>' . $escaper->escapeHtml(number_format((float) ($row['simulation']['p95'] ?? 0), 3)) . '</td>';
        echo '</tr>';
    }

    echo '</tbody></table></div></div>';
}

/**
 * @param array<string, mixed> $data
 */
function ce_uncertainty_dashboard_tail_risk_table(array $data, $escaper, array $lang): void
{
    $rows = (array) ($data['risks'] ?? []);
    usort($rows, static fn (array $a, array $b) =>
        ((float) ($b['simulation']['p95'] ?? 0)) <=> ((float) ($a['simulation']['p95'] ?? 0)));

    echo '<div class="ce-ud-panel">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['CETailRiskTable'] ?? 'Tail risk exposure') . '</div>';
    echo '<div class="table-responsive"><table class="table table-sm table-hover mb-0">';
    echo '<thead><tr><th>Risk</th><th>P95</th><th>Target</th><th>Ratio</th></tr></thead><tbody>';

    foreach (array_slice($rows, 0, 12) as $row) {
        $ratio = $row['ratio_p95_to_target'] ?? null;
        $ratio_display = is_numeric($ratio) && is_finite((float) $ratio)
            ? number_format((float) $ratio, 1) . '×'
            : '—';
        $hot = is_numeric($ratio) && (float) $ratio > CE_PORTFOLIO_UNCERTAINTY_TAIL_RATIO_HIGH;
        echo '<tr' . ($hot ? ' class="ce-ud-row-hot"' : '') . '>';
        echo '<td>#' . $escaper->escapeHtml((string) ($row['risk_id'] ?? '')) . '</td>';
        echo '<td>' . $escaper->escapeHtml(number_format((float) ($row['simulation']['p95'] ?? 0), 3)) . '</td>';
        echo '<td>' . $escaper->escapeHtml(number_format((float) ($row['deterministic']['residual_target'] ?? 0), 3)) . '</td>';
        echo '<td>' . ($hot ? '🔥 ' : '') . $escaper->escapeHtml($ratio_display) . '</td>';
        echo '</tr>';
    }

    echo '</tbody></table></div></div>';
}

/**
 * Monte Carlo risk map: X = probability, Y = P95 residual.
 *
 * @param array<string, mixed> $data
 */
function ce_uncertainty_dashboard_risk_map(array $data, $escaper, array $lang): void
{
    echo '<div class="ce-ud-panel">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['CEMonteCarloRiskMap'] ?? 'Monte Carlo risk map') . '</div>';
    echo '<div class="ce-ud-map" role="img" aria-label="Probability vs tail risk map">';

    $quadrants = [
        ['top' => '8px', 'left' => '8px', 'text' => 'High tail · Low prob'],
        ['top' => '8px', 'right' => '8px', 'text' => 'High tail · High prob'],
        ['bottom' => '28px', 'left' => '8px', 'text' => 'Low tail · Low prob'],
        ['bottom' => '28px', 'right' => '8px', 'text' => 'Low tail · High prob'],
    ];
    foreach ($quadrants as $q) {
        $style = '';
        foreach (['top', 'right', 'bottom', 'left'] as $k) {
            if (isset($q[$k])) {
                $style .= $k . ':' . $q[$k] . ';';
            }
        }
        echo '<span class="ce-ud-map-quadrant" style="' . $escaper->escapeHtml($style) . '">' . $escaper->escapeHtml($q['text']) . '</span>';
    }

    echo '<span class="ce-ud-map-axis-x">' . $escaper->escapeHtml($lang['CEMapAxisProb'] ?? 'Probability meeting target →') . '</span>';
    echo '<span class="ce-ud-map-axis-y">' . $escaper->escapeHtml($lang['CEMapAxisP95'] ?? 'Residual P95 →') . '</span>';

    $max_p95 = 0.0;
    foreach ((array) ($data['risks'] ?? []) as $row) {
        $max_p95 = max($max_p95, (float) ($row['simulation']['p95'] ?? 0));
    }
    $max_p95 = max($max_p95, 0.05);

    foreach ((array) ($data['risks'] ?? []) as $row) {
        $prob = (float) ($row['simulation']['probability_meeting_target'] ?? 0);
        $p95 = (float) ($row['simulation']['p95'] ?? 0);
        $x = max(5.0, min(95.0, $prob * 100.0));
        $y = max(5.0, min(95.0, ($p95 / $max_p95) * 100.0));
        $color = ce_uncertainty_prob_css_class($prob);
        $title = '#' . ($row['risk_id'] ?? '') . ' · ' . format_percent($prob) . ' · P95=' . number_format($p95, 3);
        echo '<span class="ce-ud-map-dot ce-ud-map-dot--' . $escaper->escapeHtml($color) . '"'
            . ' style="left:' . round($x, 1) . '%;bottom:' . round($y, 1) . '%;"'
            . ' title="' . $escaper->escapeHtml($title) . '"></span>';
    }

    echo '</div></div>';
}

/**
 * @param array<string, mixed> $data
 */
function ce_uncertainty_dashboard_insights(array $data, $escaper, array $lang): void
{
    $insights = (array) ($data['insights'] ?? []);
    if ($insights === []) {
        return;
    }

    echo '<div class="ce-ud-insights mt-3">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['CEPortfolioInsights'] ?? 'Portfolio insights') . '</div>';
    echo '<ul class="mb-0 ps-3 small">';
    foreach ($insights as $line) {
        echo '<li>' . $escaper->escapeHtml((string) $line) . '</li>';
    }
    echo '</ul></div>';
}

/**
 * JSON export payload for reporting APIs.
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_uncertainty_dashboard_json_payload(array $options = []): array
{
    $data = ce_uncertainty_dashboard_load($options);

    return [
        'engine_version' => (string) ($data['engine_version'] ?? CE_PORTFOLIO_UNCERTAINTY_ENGINE_VERSION),
        'generated_at' => (string) ($data['generated_at'] ?? date('c')),
        'summary' => (array) ($data['summary'] ?? []),
        'risks' => (array) ($data['risks'] ?? []),
        'top_uncertain_risks' => (array) ($data['top_uncertain_risks'] ?? []),
        'insights' => (array) ($data['insights'] ?? []),
        'simulation_meta' => (array) ($data['simulation_meta'] ?? []),
    ];
}
