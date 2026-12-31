<?php

declare(strict_types=1);

/**
 * CE uncertainty / Monte Carlo panel (read-only).
 *
 * Renders probability gauge, residual distribution, downside risk,
 * deterministic vs simulation comparison, and auto-generated insights.
 */

require_once realpath(__DIR__ . '/ce_uncertainty_ui_helpers.php');

/**
 * Render probabilistic CE panel on Target Risk tab.
 *
 * @param array<string, mixed> $options iterations, uncertainty_factor
 */
function ce_render_ce_uncertainty_panel(int $risk_display_id, array $options = []): void
{
    global $lang, $escaper;

    if ($risk_display_id <= 0) {
        return;
    }
    if (!function_exists('ce_ui_is_active')) {
        require_once realpath(__DIR__ . '/../../../includes/ce_risk_scoring_ui.php');
    }
    if (!ce_ui_is_active()) {
        return;
    }

    $sim = ce_uncertainty_simulate_risk_cached($risk_display_id, array_merge([
        'iterations' => CE_MONTE_CARLO_DEFAULT_ITERATIONS,
    ], $options));

    if ($sim === false) {
        ce_render_ce_uncertainty_panel_unavailable($risk_display_id, $escaper, $lang);

        return;
    }

    if (!function_exists('ce_render_intel_collapsible_panel')) {
        require_once realpath(__DIR__ . '/../../../includes/ce_mitigation_controls_ui.php');
    }

    $prob = (float) ($sim['probability_meeting_target'] ?? 0);
    $title = $lang['CEUncertaintyPanelTitle'] ?? 'CE Uncertainty Simulation';
    $header_hint = sprintf(
        '%s %s',
        format_percent($prob),
        $lang['CEProbMeetingTargetShort'] ?? 'prob. meeting target'
    );

    ce_uncertainty_panel_styles_once();

    ce_render_intel_collapsible_panel(
        'ce-uncertainty',
        $risk_display_id,
        $title,
        static function () use ($sim, $escaper, $lang): void {
            ce_uncertainty_panel_body($sim, $escaper, $lang);
        },
        '<span class="text-muted small ms-2">' . $escaper->escapeHtml($header_hint) . '</span>',
        '',
        'ce-uncertainty-panel'
    );
}

/**
 * @param array<string, mixed> $sim
 */
function ce_uncertainty_panel_body(array $sim, $escaper, array $lang): void
{
    $prob = (float) ($sim['probability_meeting_target'] ?? 0);
    $prob_class = ce_uncertainty_prob_css_class($prob);
    $res = (array) ($sim['residual_distribution'] ?? []);
    $down = (array) ($sim['downside_risk'] ?? []);
    $meta = (array) ($sim['simulation_meta'] ?? []);
    $val = (array) ($sim['validation'] ?? []);
    $det = (array) ($sim['deterministic_gap'] ?? []);
    $target_residual = (float) ($meta['residual_target'] ?? ($sim['target']['residual'] ?? 0));
    $p95 = (float) ($down['worst_case_p95'] ?? ($res['p95'] ?? 0));
    $ratio = calculate_ratio($p95, $target_residual);

    echo '<div class="ce-uncertainty-body">';

    // 1. Probability gauge (hero)
    ce_uncertainty_render_probability_gauge($prob, $prob_class, $escaper, $lang);

    echo '<div class="row g-3 mb-3">';

    // 2. Residual distribution visualization
    echo '<div class="col-lg-7">';
    ce_uncertainty_render_residual_distribution_bar($res, $target_residual, $escaper, $lang);
    echo '</div>';

    // 3. Downside risk box
    echo '<div class="col-lg-5">';
    ce_uncertainty_render_downside_box($down, $target_residual, $ratio, $escaper, $lang);
    echo '</div>';

    echo '</div>';

    // 4. Deterministic vs simulation comparison
    ce_uncertainty_render_deterministic_comparison($det, $val, $meta, $escaper, $lang);

    // 5. Auto insight block
    ce_uncertainty_render_insight_block($sim, $escaper, $lang);

    echo '</div>';
}

/**
 * Hero probability gauge with color thresholds.
 */
function ce_uncertainty_render_probability_gauge(float $prob, string $prob_class, $escaper, array $lang): void
{
    $pct = format_percent($prob);
    $level = risk_level_label($prob, $lang);
    $icon = $prob >= CE_UNCERTAINTY_PROB_GREEN ? '✅' : ($prob >= CE_UNCERTAINTY_PROB_YELLOW ? '⚠' : '❌');

    echo '<div class="ce-uncertainty-prob-card ' . $escaper->escapeHtml($prob_class) . ' mb-3">';
    echo '<div class="row align-items-center g-2">';
    echo '<div class="col-auto">';
    echo '<div class="ce-uncertainty-gauge" role="img" aria-label="' . $escaper->escapeHtml($pct) . '">';
    echo '<svg viewBox="0 0 120 70" class="ce-uncertainty-gauge__svg">';
    echo '<path d="M10 60 A50 50 0 0 1 110 60" fill="none" stroke="#e9ecef" stroke-width="10" stroke-linecap="round"/>';
    $arc_pct = max(0.0, min(1.0, $prob));
    $angle = M_PI * (1.0 - $arc_pct);
    $cx = 60;
    $cy = 60;
    $r = 50;
    $ex = $cx + $r * cos($angle);
    $ey = $cy - $r * sin($angle);
    $large = $arc_pct > 0.5 ? 1 : 0;
    $color = get_probability_color($prob) === 'green' ? '#198754' : (get_probability_color($prob) === 'yellow' ? '#ffc107' : '#dc3545');
    echo '<path d="M10 60 A50 50 0 ' . $large . ' 1 ' . round($ex, 2) . ' ' . round($ey, 2) . '" fill="none" stroke="' . $color . '" stroke-width="10" stroke-linecap="round"/>';
    echo '</svg>';
    echo '<div class="ce-uncertainty-gauge__value">' . $escaper->escapeHtml($pct) . '</div>';
    echo '</div></div>';
    echo '<div class="col">';
    echo '<div class="ce-uncertainty-prob-card__label">' . $escaper->escapeHtml($lang['CEProbMeetingTarget'] ?? 'Probability of meeting target') . '</div>';
    echo '<div class="ce-uncertainty-prob-card__hint">' . $escaper->escapeHtml($icon . ' ' . $level) . '</div>';
    echo '<div class="small text-muted mt-1">' . $escaper->escapeHtml($lang['CEGaugeThresholds'] ?? '>80% safe · 50–80% moderate · <50% at risk') . '</div>';
    echo '</div></div></div>';
}

/**
 * Horizontal bar with percentile markers and target line.
 *
 * @param array<string, mixed> $res
 */
function ce_uncertainty_render_residual_distribution_bar(array $res, float $target_residual, $escaper, array $lang): void
{
    $markers = [
        'p50' => (float) ($res['p50'] ?? 0),
        'p90' => (float) ($res['p90'] ?? 0),
        'p95' => (float) ($res['p95'] ?? 0),
        'p99' => (float) ($res['p99'] ?? 0),
    ];
    $max_val = max(0.01, $target_residual, ...array_values($markers)) * 1.15;

    echo '<div class="ce-uncertainty-stat-box h-100">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['CEResidualDistribution'] ?? 'Residual risk distribution') . '</div>';
    echo '<div class="ce-uncertainty-dist-bar mb-3">';

    foreach ($markers as $key => $val) {
        $left = ($val / $max_val) * 100.0;
        $label = strtoupper($key);
        echo '<div class="ce-uncertainty-dist-marker" style="left:' . round($left, 2) . '%" title="' . $escaper->escapeHtml($label . ': ' . number_format($val, 3)) . '">';
        echo '<span class="ce-uncertainty-dist-marker__tick"></span>';
        echo '<span class="ce-uncertainty-dist-marker__label">' . $escaper->escapeHtml($label) . '</span>';
        echo '</div>';
    }

    if ($target_residual > 0) {
        $tleft = ($target_residual / $max_val) * 100.0;
        echo '<div class="ce-uncertainty-dist-target" style="left:' . round($tleft, 2) . '%" title="' . $escaper->escapeHtml($lang['CETargetResidual'] ?? 'Target residual') . '">';
        echo '<span class="ce-uncertainty-dist-target__line"></span>';
        echo '<span class="ce-uncertainty-dist-target__label">' . $escaper->escapeHtml($lang['Target'] ?? 'Target') . '</span>';
        echo '</div>';
    }

    echo '<div class="ce-uncertainty-dist-track"></div>';
    echo '</div>';

    echo '<div class="row g-2">';
    foreach ($markers as $key => $val) {
        echo '<div class="col-6 col-md-3"><div class="small">';
        echo '<span class="text-muted">' . $escaper->escapeHtml(strtoupper($key)) . '</span> ';
        echo '<strong>' . $escaper->escapeHtml(number_format($val, 3)) . '</strong>';
        echo '</div></div>';
    }
    echo '</div></div>';
}

/**
 * @param array<string, mixed> $down
 */
function ce_uncertainty_render_downside_box(array $down, float $target_residual, float $ratio, $escaper, array $lang): void
{
    $tail = (string) ($down['tail_risk_level'] ?? 'medium');
    $p95 = (float) ($down['worst_case_p95'] ?? 0);
    $p99 = (float) ($down['worst_case_p99'] ?? 0);
    $ratio_label = ce_uncertainty_ratio_warning_label($ratio, $lang);

    echo '<div class="ce-uncertainty-stat-box ce-uncertainty-downside h-100">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['CEDownsideRisk'] ?? 'Downside risk') . '</div>';
    echo '<div class="mb-2">' . ce_uncertainty_tail_badge($tail, $escaper, $lang) . '</div>';
    ce_uncertainty_stat_line($lang['CEWorstCaseP95'] ?? 'Worst case (P95)', $p95, $escaper);
    ce_uncertainty_stat_line($lang['CEWorstCaseP99'] ?? 'Worst case (P99)', $p99, $escaper);
    ce_uncertainty_stat_line($lang['CETargetResidual'] ?? 'Target residual', $target_residual, $escaper);

    if ($ratio_label !== null) {
        echo '<div class="ce-uncertainty-ratio-alert mt-2">' . $escaper->escapeHtml($ratio_label) . '</div>';
    } elseif (is_finite($ratio) && $ratio > 0) {
        echo '<div class="small text-muted mt-2">P95 / target = ' . $escaper->escapeHtml(number_format($ratio, 1)) . '×</div>';
    }

    echo '</div>';
}

/**
 * @param array<string, mixed> $det
 * @param array<string, mixed> $val
 * @param array<string, mixed> $meta
 */
function ce_uncertainty_render_deterministic_comparison(array $det, array $val, array $meta, $escaper, array $lang): void
{
    $status = (string) ($det['status'] ?? '');
    $drift = (float) ($val['residual_drift'] ?? 0);

    echo '<div class="ce-uncertainty-compare border rounded p-3 mb-3">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['CEDeterministicVsSimulation'] ?? 'Deterministic vs simulation') . '</div>';
    echo '<div class="row g-2 small">';
    echo '<div class="col-md-4"><span class="text-muted">' . $escaper->escapeHtml($lang['DeterministicStatus'] ?? 'Deterministic status') . ':</span> ';
    echo '<strong>' . $escaper->escapeHtml($status !== '' ? $status : '—') . '</strong></div>';
    echo '<div class="col-md-4"><span class="text-muted">CE_L:</span> ';
    echo $escaper->escapeHtml(number_format((float) ($val['deterministic_ce_L'] ?? 0), 2));
    echo ' → ' . $escaper->escapeHtml(number_format((float) ($val['simulated_ce_L_mean'] ?? 0), 2));
    echo '</div>';
    echo '<div class="col-md-4"><span class="text-muted">CE_I:</span> ';
    echo $escaper->escapeHtml(number_format((float) ($val['deterministic_ce_I'] ?? 0), 2));
    echo ' → ' . $escaper->escapeHtml(number_format((float) ($val['simulated_ce_I_mean'] ?? 0), 2));
    echo '</div>';
    echo '<div class="col-md-4"><span class="text-muted">' . $escaper->escapeHtml($lang['ResidualDrift'] ?? 'Residual drift') . ':</span> ';
    echo '<strong>' . $escaper->escapeHtml(number_format($drift, 3)) . '</strong></div>';
    echo '<div class="col-md-8 text-muted">';
    echo (int) ($meta['iterations'] ?? 0) . ' ' . $escaper->escapeHtml($lang['CEIterations'] ?? 'iterations');
    echo ' · ' . $escaper->escapeHtml((string) ($meta['model'] ?? 'truncated_normal'));
    echo '</div></div></div>';
}

/**
 * @param array<string, mixed> $sim
 */
function ce_uncertainty_render_insight_block(array $sim, $escaper, array $lang): void
{
    $insights = ce_uncertainty_build_risk_insights($sim, $lang);
    if ($insights === []) {
        return;
    }

    echo '<div class="ce-uncertainty-insights">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['CEAutoInsights'] ?? 'Insights') . '</div>';
    echo '<ul class="mb-0 ps-3 small">';
    foreach ($insights as $line) {
        echo '<li>' . $escaper->escapeHtml($line) . '</li>';
    }
    echo '</ul></div>';
}

function ce_uncertainty_stat_line(string $label, float $value, $escaper): void
{
    echo '<div class="d-flex justify-content-between small py-1">';
    echo '<span>' . $escaper->escapeHtml($label) . '</span>';
    echo '<span class="fw-semibold">' . $escaper->escapeHtml(number_format($value, 3)) . '</span>';
    echo '</div>';
}

function ce_uncertainty_tail_badge(string $level, $escaper, array $lang): string
{
    $map = [
        'low' => ['bg-success', $lang['CETailLow'] ?? 'Low tail risk'],
        'medium' => ['bg-warning text-dark', $lang['CETailMedium'] ?? 'Moderate tail risk'],
        'high' => ['bg-danger', $lang['CETailHigh'] ?? 'High tail risk'],
    ];
    $cfg = $map[$level] ?? $map['medium'];

    return '<span class="badge ' . $escaper->escapeHtml($cfg[0]) . '">' . $escaper->escapeHtml($cfg[1]) . '</span>';
}

/**
 * Placeholder when Monte Carlo cannot run (typically no CE target configured).
 */
function ce_render_ce_uncertainty_panel_unavailable(int $risk_display_id, $escaper, array $lang): void
{
    if (!function_exists('get_risk_target_gap')) {
        require_once realpath(__DIR__ . '/../../../includes/ce_target_gap_engine.php');
    }
    $gap = get_risk_target_gap($risk_display_id);
    if ($gap === false) {
        return;
    }

    $has_target = ((float) ($gap['ce_target']['total'] ?? 0) > 0)
        || ((float) ($gap['ce_target']['L'] ?? 0) > 0)
        || ((float) ($gap['ce_target']['I'] ?? 0) > 0);
    if ($has_target) {
        return;
    }

    if (!function_exists('ce_render_intel_collapsible_panel')) {
        require_once realpath(__DIR__ . '/../../../includes/ce_mitigation_controls_ui.php');
    }

    $title = $lang['CEUncertaintyPanelTitle'] ?? 'CE Uncertainty Simulation';
    ce_uncertainty_panel_styles_once();

    ce_render_intel_collapsible_panel(
        'ce-uncertainty',
        $risk_display_id,
        $title,
        static function () use ($escaper, $lang): void {
            echo '<p class="text-muted small mb-0">'
                . $escaper->escapeHtml($lang['CEUncertaintyNoTarget'] ?? 'Set a CE target on this risk to run Monte Carlo uncertainty simulation.')
                . '</p>';
        },
        '<span class="text-muted small ms-2">' . $escaper->escapeHtml($lang['CEUncertaintyAwaitingTarget'] ?? 'Awaiting target') . '</span>',
        '',
        'ce-uncertainty-panel ce-uncertainty-panel--empty'
    );
}

function ce_uncertainty_panel_styles_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo '<style>
.ce-uncertainty-prob-card { border-radius:10px; padding:1rem 1.25rem; border:1px solid #dee2e6; }
.ce-uncertainty-prob-card__label { font-size:.8rem; font-weight:600; color:#495057; }
.ce-uncertainty-prob-card__value { font-size:2rem; font-weight:700; line-height:1.2; }
.ce-uncertainty-prob-card__hint { font-size:.85rem; margin-top:.25rem; }
.ce-uncertainty-prob--green { background:#ecfdf3; border-color:#198754; }
.ce-uncertainty-prob--green .ce-uncertainty-prob-card__value,
.ce-uncertainty-prob--green .ce-uncertainty-gauge__value { color:#198754; }
.ce-uncertainty-prob--yellow { background:#fffbeb; border-color:#ffc107; }
.ce-uncertainty-prob--yellow .ce-uncertainty-prob-card__value,
.ce-uncertainty-prob--yellow .ce-uncertainty-gauge__value { color:#b58105; }
.ce-uncertainty-prob--red { background:#fff5f5; border-color:#dc3545; }
.ce-uncertainty-prob--red .ce-uncertainty-prob-card__value,
.ce-uncertainty-prob--red .ce-uncertainty-gauge__value { color:#dc3545; }
.ce-uncertainty-stat-box { background:#f8f9fa; border-radius:8px; padding:.75rem 1rem; height:100%; }
.ce-uncertainty-gauge { position:relative; width:120px; }
.ce-uncertainty-gauge__svg { width:120px; height:70px; display:block; }
.ce-uncertainty-gauge__value { position:absolute; left:0; right:0; bottom:2px; text-align:center; font-size:1.25rem; font-weight:700; }
.ce-uncertainty-dist-bar { position:relative; height:56px; margin-top:.5rem; }
.ce-uncertainty-dist-track { position:absolute; left:0; right:0; top:28px; height:8px; background:linear-gradient(90deg,#198754,#ffc107,#dc3545); border-radius:4px; opacity:.35; }
.ce-uncertainty-dist-marker { position:absolute; top:0; transform:translateX(-50%); text-align:center; }
.ce-uncertainty-dist-marker__tick { display:block; width:2px; height:22px; margin:0 auto; background:#495057; }
.ce-uncertainty-dist-marker__label { font-size:.65rem; color:#6c757d; }
.ce-uncertainty-dist-target { position:absolute; top:0; transform:translateX(-50%); text-align:center; z-index:2; }
.ce-uncertainty-dist-target__line { display:block; width:3px; height:36px; margin:0 auto; background:#0d6efd; }
.ce-uncertainty-dist-target__label { font-size:.65rem; font-weight:600; color:#0d6efd; }
.ce-uncertainty-ratio-alert { background:#fff3cd; border:1px solid #ffc107; border-radius:6px; padding:.35rem .5rem; font-size:.85rem; font-weight:600; color:#856404; }
.ce-uncertainty-insights { background:#f0f7ff; border:1px solid #cfe2ff; border-radius:8px; padding:.75rem 1rem; }
.ce-uncertainty-compare { background:#fff; }
</style>';
}
