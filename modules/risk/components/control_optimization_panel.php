<?php

declare(strict_types=1);

/**
 * Control Optimization panel — read-only recommendations (Target Risk tab).
 */

require_once realpath(__DIR__ . '/../../../includes/control_optimization_engine.php');
require_once realpath(__DIR__ . '/ce_uncertainty_ui_helpers.php');

/**
 * Render control optimization recommendation panel.
 *
 * @param array<string, mixed> $options
 */
function ce_render_control_optimization_panel(int $risk_display_id, array $options = []): void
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

    $result = optimize_controls_for_risk($risk_display_id, array_merge([
        'probability_threshold' => CONTROL_OPT_DEFAULT_PROB_THRESHOLD,
        'max_controls' => CONTROL_OPT_DEFAULT_MAX_CONTROLS,
        'iterations' => CONTROL_OPT_DEFAULT_ITERATIONS,
    ], $options));

    if ($result === false) {
        return;
    }

    $status = (string) ($result['status'] ?? '');
    if ($status === 'no_target') {
        return;
    }

    if (!function_exists('ce_render_intel_collapsible_panel')) {
        require_once realpath(__DIR__ . '/../../../includes/ce_mitigation_controls_ui.php');
    }

    $title = $lang['ControlOptimizationPanelTitle'] ?? 'Control Optimization';
    $header_hint = control_opt_panel_header_hint($result, $lang);

    control_opt_panel_styles_once();

    ce_render_intel_collapsible_panel(
        'control-optimization',
        $risk_display_id,
        $title,
        static function () use ($result, $escaper, $lang): void {
            control_opt_panel_body($result, $escaper, $lang);
        },
        '<span class="text-muted small ms-2">' . $escaper->escapeHtml($header_hint) . '</span>',
        '',
        'ce-control-opt-panel'
    );
}

/**
 * @param array<string, mixed> $result
 */
function control_opt_panel_header_hint(array $result, array $lang): string
{
    $status = (string) ($result['status'] ?? '');
    if ($status === 'already_optimal') {
        return $lang['ControlOptAlreadyOptimal'] ?? 'Already on track';
    }
    if ($status === 'no_solution') {
        return $lang['ControlOptNoSolutionShort'] ?? 'No feasible solution';
    }

    $rec = (array) ($result['recommended_solution'] ?? []);
    $n = (int) ($rec['num_controls'] ?? 0);
    $prob = (float) ($rec['expected_probability'] ?? 0);

    return sprintf(
        $lang['ControlOptHeaderHint'] ?? '%d control(s) · %.0f%% expected',
        $n,
        $prob * 100.0
    );
}

/**
 * @param array<string, mixed> $result
 */
function control_opt_panel_body(array $result, $escaper, array $lang): void
{
    $status = (string) ($result['status'] ?? '');
    $current = (array) ($result['current_state'] ?? []);
    $rec = (array) ($result['recommended_solution'] ?? []);
    $delta = (array) ($result['improvement_delta'] ?? []);

    echo '<div class="ce-control-opt-body">';

    if ($status === 'already_optimal') {
        echo '<div class="alert alert-success py-2 small mb-0">';
        echo $escaper->escapeHtml($result['insight'] ?? ($lang['ControlOptAlreadyOptimal'] ?? 'Target already met.'));
        echo '</div></div>';

        return;
    }

    control_opt_render_before_after($current, $rec, $delta, $escaper, $lang);

    if ($status === 'no_solution') {
        echo '<div class="alert alert-warning py-2 small mt-3 mb-0">';
        echo $escaper->escapeHtml($result['insight'] ?? ($lang['ControlOptNoSolution'] ?? 'No feasible combination found.'));
        echo '</div></div>';

        return;
    }

    control_opt_render_recommended_controls($rec, $escaper, $lang);
    control_opt_render_impact_bars($current, $rec, $escaper, $lang);

    $alternatives = (array) ($result['alternatives'] ?? []);
    if ($alternatives !== []) {
        control_opt_render_alternatives($alternatives, $escaper, $lang);
    }

    if (!empty($result['insight'])) {
        echo '<div class="ce-control-opt-insight mt-3">';
        echo '<div class="fw-semibold small mb-1">' . $escaper->escapeHtml($lang['ControlOptInsight'] ?? 'Decision insight') . '</div>';
        echo '<p class="small mb-0">' . $escaper->escapeHtml((string) $result['insight']) . '</p>';
        echo '</div>';
    }

    echo '<p class="text-muted small mt-3 mb-0">';
    echo $escaper->escapeHtml($lang['ControlOptReadOnlyNote'] ?? 'Read-only recommendation — no controls are created or modified.');
    echo '</p>';

    echo '</div>';
}

/**
 * @param array<string, mixed> $current
 * @param array<string, mixed> $rec
 * @param array<string, mixed> $delta
 */
function control_opt_render_before_after(array $current, array $rec, array $delta, $escaper, array $lang): void
{
    $prob_before = (float) ($current['probability'] ?? 0);
    $prob_after = (float) ($rec['expected_probability'] ?? $prob_before);
    $gap_before = (float) ($current['gap_total'] ?? 0);
    $gap_after = (float) ($rec['deterministic_gap_after']['gap_total'] ?? $gap_before);

    echo '<div class="row g-2 mb-3">';
    echo '<div class="col-md-6"><div class="ce-control-opt-stat-box">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['ControlOptProbability'] ?? 'Probability meeting target') . '</div>';
    echo '<div class="d-flex justify-content-between small"><span>' . $escaper->escapeHtml($lang['Before'] ?? 'Before') . '</span><strong>' . $escaper->escapeHtml(format_percent($prob_before)) . '</strong></div>';
    echo '<div class="d-flex justify-content-between small"><span>' . $escaper->escapeHtml($lang['After'] ?? 'After') . '</span><strong class="text-success">' . $escaper->escapeHtml(format_percent($prob_after)) . '</strong></div>';
    if (isset($delta['probability_delta'])) {
        $d = (float) $delta['probability_delta'];
        echo '<div class="small text-muted mt-1">Δ ' . $escaper->escapeHtml(format_percent($d, 0)) . '</div>';
    }
    echo '</div></div>';

    echo '<div class="col-md-6"><div class="ce-control-opt-stat-box">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['ControlOptGap'] ?? 'Residual gap') . '</div>';
    echo '<div class="d-flex justify-content-between small"><span>' . $escaper->escapeHtml($lang['Before'] ?? 'Before') . '</span><strong>' . $escaper->escapeHtml(number_format($gap_before, 3)) . '</strong></div>';
    echo '<div class="d-flex justify-content-between small"><span>' . $escaper->escapeHtml($lang['After'] ?? 'After') . '</span><strong class="text-success">' . $escaper->escapeHtml(number_format($gap_after, 3)) . '</strong></div>';
    echo '</div></div></div>';
}

/**
 * @param array<string, mixed> $rec
 */
function control_opt_render_recommended_controls(array $rec, $escaper, array $lang): void
{
    $controls = (array) ($rec['controls'] ?? []);
    if ($controls === []) {
        return;
    }

    echo '<div class="ce-control-opt-controls mb-3">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['ControlOptRecommended'] ?? 'Recommended controls') . '</div>';
    echo '<div class="table-responsive"><table class="table table-sm mb-0">';
    echo '<thead><tr>';
    echo '<th>' . $escaper->escapeHtml($lang['Control'] ?? 'Control') . '</th>';
    echo '<th>' . $escaper->escapeHtml($lang['Framework'] ?? 'Framework') . '</th>';
    echo '<th>CE_L</th><th>CE_I</th>';
    echo '<th>' . $escaper->escapeHtml($lang['Confidence'] ?? 'Confidence') . '</th>';
    echo '<th>' . $escaper->escapeHtml($lang['Impact'] ?? 'Impact') . '</th>';
    echo '</tr></thead><tbody>';

    foreach ($controls as $ctrl) {
        if (!is_array($ctrl)) {
            continue;
        }
        $impact = (string) ($ctrl['impact_level'] ?? 'medium');
        $name = (string) ($ctrl['name'] ?? $ctrl['label'] ?? '—');
        $cid = (string) ($ctrl['control_id'] ?? '');
        $nist = (array) ($ctrl['nist_mapping'] ?? []);
        echo '<tr>';
        echo '<td>';
        echo '<div class="fw-semibold">' . $escaper->escapeHtml($name) . '</div>';
        if ($cid !== '') {
            echo '<div class="small text-muted">' . $escaper->escapeHtml($cid);
            if ($nist !== []) {
                echo ' ↔ ' . $escaper->escapeHtml(implode(', ', $nist));
            }
            echo '</div>';
        }
        if (!empty($ctrl['explanation'])) {
            echo '<div class="small text-muted">' . $escaper->escapeHtml((string) $ctrl['explanation']) . '</div>';
        }
        echo '</td>';
        echo '<td>' . $escaper->escapeHtml((string) ($ctrl['framework'] ?? '—')) . '</td>';
        echo '<td>' . $escaper->escapeHtml(number_format((float) ($ctrl['ce_l'] ?? 0), 2)) . '</td>';
        echo '<td>' . $escaper->escapeHtml(number_format((float) ($ctrl['ce_i'] ?? 0), 2)) . '</td>';
        echo '<td>' . $escaper->escapeHtml(format_percent((float) ($ctrl['confidence'] ?? 0))) . '</td>';
        echo '<td>' . control_opt_impact_badge($impact, $escaper, $lang) . '</td>';
        echo '</tr>';
    }

    echo '</tbody></table></div></div>';
}

/**
 * @param array<string, mixed> $current
 * @param array<string, mixed> $rec
 */
function control_opt_render_impact_bars(array $current, array $rec, $escaper, array $lang): void
{
    $prob_before = (float) ($current['probability'] ?? 0);
    $prob_after = (float) ($rec['expected_probability'] ?? 0);
    $res_before = (float) ($current['residual_current'] ?? 0);
    $res_after = (float) ($rec['residual_mean'] ?? $res_before);
    $target = (float) ($current['residual_target'] ?? 0);
    $max = max(0.01, $res_before, $res_after, $target) * 1.1;

    echo '<div class="ce-control-opt-viz mb-2">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['ControlOptImpactViz'] ?? 'Impact visualization') . '</div>';

    control_opt_render_bar_row($lang['Probability'] ?? 'Probability', $prob_before, $prob_after, 1.0, $escaper, true);
    control_opt_render_bar_row($lang['ResidualMean'] ?? 'Residual (mean)', $res_before, $res_after, $max, $escaper, false);

    if ($target > 0) {
        echo '<div class="small text-muted">Target residual: ' . $escaper->escapeHtml(number_format($target, 3)) . '</div>';
    }
    echo '</div>';
}

function control_opt_render_bar_row(
    string $label,
    float $before,
    float $after,
    float $max,
    $escaper,
    bool $is_percent
): void {
    $before_pct = ($before / $max) * 100.0;
    $after_pct = ($after / $max) * 100.0;
    $fmt = static fn (float $v) => $is_percent ? format_percent($v) : number_format($v, 3);

    echo '<div class="ce-control-opt-bar-row mb-2">';
    echo '<div class="small fw-semibold mb-1">' . $escaper->escapeHtml($label) . '</div>';
    echo '<div class="ce-control-opt-bar ce-control-opt-bar--before" style="width:' . round($before_pct, 1) . '%" title="Before: ' . $escaper->escapeHtml($fmt($before)) . '"></div>';
    echo '<div class="ce-control-opt-bar ce-control-opt-bar--after" style="width:' . round($after_pct, 1) . '%" title="After: ' . $escaper->escapeHtml($fmt($after)) . '"></div>';
    echo '<div class="d-flex justify-content-between small text-muted"><span>Before ' . $escaper->escapeHtml($fmt($before)) . '</span>';
    echo '<span>After ' . $escaper->escapeHtml($fmt($after)) . '</span></div>';
    echo '</div>';
}

/**
 * @param array<int, array<string, mixed>> $alternatives
 */
function control_opt_render_alternatives(array $alternatives, $escaper, array $lang): void
{
    echo '<div class="ce-control-opt-alt mt-3">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['ControlOptAlternatives'] ?? 'Alternative options') . '</div>';
    echo '<ul class="list-unstyled small mb-0">';
    foreach ($alternatives as $alt) {
        if (!is_array($alt)) {
            continue;
        }
        echo '<li class="py-1 border-top">';
        echo $escaper->escapeHtml(sprintf(
            '%d control(s) · %.0f%% · cost %.2f',
            (int) ($alt['num_controls'] ?? 0),
            ((float) ($alt['expected_probability'] ?? 0)) * 100.0,
            (float) ($alt['cost_score'] ?? 0)
        ));
        echo '</li>';
    }
    echo '</ul></div>';
}

function control_opt_impact_badge(string $level, $escaper, array $lang): string
{
    $map = [
        'low' => ['bg-secondary', $lang['ImpactLow'] ?? 'Low'],
        'medium' => ['bg-info text-dark', $lang['ImpactMedium'] ?? 'Medium'],
        'high' => ['bg-primary', $lang['ImpactHigh'] ?? 'High'],
    ];
    $cfg = $map[$level] ?? $map['medium'];

    return '<span class="badge ' . $escaper->escapeHtml($cfg[0]) . '">' . $escaper->escapeHtml($cfg[1]) . '</span>';
}

function control_opt_panel_styles_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo '<style>
.ce-control-opt-stat-box { background:#f8f9fa; border-radius:8px; padding:.75rem 1rem; height:100%; }
.ce-control-opt-bar { height:8px; border-radius:4px; margin-bottom:2px; max-width:100%; }
.ce-control-opt-bar--before { background:#ffc107; opacity:.55; }
.ce-control-opt-bar--after { background:#198754; }
.ce-control-opt-insight { background:#f0f7ff; border:1px solid #cfe2ff; border-radius:8px; padding:.75rem 1rem; }
.ce-control-opt-controls .table { font-size:.85rem; }
</style>';
}
