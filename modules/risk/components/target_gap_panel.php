<?php

declare(strict_types=1);

/**
 * Target Gap panel — visualization only (no DB writes, no control creation).
 */

require_once realpath(__DIR__ . '/../../../includes/ce_target_gap_engine.php');

/**
 * Render target gap analysis panel for a risk (Target Risk tab).
 */
function ce_render_target_gap_panel(int $risk_display_id): void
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

    $gap = get_risk_target_gap($risk_display_id);
    if ($gap === false) {
        return;
    }

    $has_target = ((float) ($gap['ce_target']['total'] ?? 0) > 0)
        || ((float) ($gap['ce_target']['L'] ?? 0) > 0)
        || ((float) ($gap['ce_target']['I'] ?? 0) > 0);
    if (!$has_target) {
        return;
    }

    if (!function_exists('ce_render_intel_collapsible_panel')) {
        require_once realpath(__DIR__ . '/../../../includes/ce_mitigation_controls_ui.php');
    }

    $estimate = estimate_controls_needed($risk_display_id);
    $title = $lang['TargetGapPanelTitle'] ?? 'Target Gap Analysis';
    $status = (string) ($gap['status'] ?? 'on_track');
    $status_label = ce_target_gap_panel_status_label($status);
    $header_hint = sprintf(
        '%s · Residual gap %s',
        $status_label,
        ce_target_gap_panel_format_pct((float) ($gap['gap']['total'] ?? 0))
    );

    ce_target_gap_panel_styles_once();

    ce_render_intel_collapsible_panel(
        'target-gap',
        $risk_display_id,
        $title,
        static function () use ($gap, $estimate, $escaper, $lang): void {
            ce_target_gap_panel_body($gap, is_array($estimate) ? $estimate : [], $escaper, $lang);
        },
        '<span class="text-muted small ms-2 ce-target-gap-header-hint">' . $escaper->escapeHtml($header_hint) . '</span>',
        '',
        'ce-target-gap-panel'
    );
}

/**
 * @param array<string, mixed> $gap
 * @param array<string, mixed> $estimate
 */
function ce_target_gap_panel_body(array $gap, array $estimate, $escaper, array $lang): void
{
    $status = (string) ($gap['status'] ?? 'on_track');
    $badge_class = ce_target_gap_panel_badge_class($status);

    echo '<div class="ce-target-gap-panel__body">';

    echo '<div class="d-flex flex-wrap align-items-center gap-2 mb-3">';
    echo '<span class="badge ' . $escaper->escapeHtml($badge_class) . ' ce-target-gap-status-badge">'
        . $escaper->escapeHtml(ce_target_gap_panel_status_label($status)) . '</span>';
    echo '<span class="text-muted small">'
        . $escaper->escapeHtml($lang['TargetGapConstraintNote'] ?? 'Target = stored constraint · Axis gap = ΔCE · Combined gap = residual risk space')
        . '</span>';
    echo '</div>';

    ce_target_gap_panel_axis_row(
        $lang['Likelihood'] ?? 'Likelihood',
        (float) ($gap['ce_current']['L'] ?? 0),
        (float) ($gap['ce_target']['L'] ?? 0),
        (float) ($gap['gap']['L'] ?? 0),
        $escaper
    );
    ce_target_gap_panel_axis_row(
        $lang['Impact'] ?? 'Impact',
        (float) ($gap['ce_current']['I'] ?? 0),
        (float) ($gap['ce_target']['I'] ?? 0),
        (float) ($gap['gap']['I'] ?? 0),
        $escaper
    );
    ce_target_gap_panel_axis_row(
        $lang['Combined'] ?? 'Combined (residual)',
        (float) ($gap['residual']['current'] ?? 0),
        (float) ($gap['residual']['target'] ?? 0),
        (float) ($gap['gap']['total'] ?? 0),
        $escaper,
        true,
        (float) ($gap['gap']['total_pct'] ?? 0)
    );

    if ($gap['risk_score_gap'] !== null) {
        echo '<div class="ce-target-gap-score-row mt-2 pt-2 border-top small text-muted">';
        echo $escaper->escapeHtml($lang['RiskScoreGap'] ?? 'Risk score gap (current − target): ')
            . '<strong>' . $escaper->escapeHtml(number_format((float) $gap['risk_score_gap'], 2)) . '</strong>';
        echo '</div>';
    }

    $msg = (string) ($estimate['estimate']['message'] ?? '');
    if ($msg !== '') {
        echo '<div class="alert alert-light border small mt-3 mb-0 ce-target-gap-estimate">';
        echo '<i class="fa fa-lightbulb-o me-1"></i>' . $escaper->escapeHtml($msg);
        echo '</div>';
    }

    echo '<div class="text-muted small mt-2">';
    echo $escaper->escapeHtml($lang['TargetGapReadOnlyNote'] ?? 'Read-only analysis — does not modify controls or CE values.');
    echo '</div>';

    echo '</div>';
}

function ce_target_gap_panel_axis_row(
    string $label,
    float $current,
    float $target,
    float $gap,
    $escaper,
    bool $emphasis = false,
    ?float $gap_pct = null
): void {
    $pct_cur = max(0, min(100, (int) round($current * 100)));
    $pct_tgt = max(0, min(100, (int) round($target * 100)));
    $row_class = 'ce-target-gap-axis' . ($emphasis ? ' ce-target-gap-axis--combined' : '');

    echo '<div class="' . $escaper->escapeHtml($row_class) . ' mb-2">';
    echo '<div class="d-flex justify-content-between small mb-1">';
    echo '<span class="fw-semibold">' . $escaper->escapeHtml($label) . '</span>';
    $gap_label = ce_target_gap_panel_format_pct($gap);
    if ($gap_pct !== null && $gap_pct > 0) {
        $gap_label .= ' (' . number_format($gap_pct * 100.0, 0) . '% of current residual)';
    }
    echo '<span>'
        . $escaper->escapeHtml(ce_target_gap_panel_format_pct($current))
        . ' / '
        . $escaper->escapeHtml(ce_target_gap_panel_format_pct($target))
        . ' · Gap '
        . $escaper->escapeHtml($gap_label)
        . '</span>';
    echo '</div>';
    echo '<div class="ce-target-gap-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $pct_cur . '">';
    echo '<div class="ce-target-gap-bar__current" style="width:' . $pct_cur . '%"></div>';
    echo '<div class="ce-target-gap-bar__target" style="width:' . $pct_tgt . '%"></div>';
    echo '</div>';
    echo '</div>';
}

function ce_target_gap_panel_format_pct(float $value): string
{
    return number_format(max(0.0, min(1.0, $value)) * 100.0, 0) . '%';
}

function ce_target_gap_panel_status_label(string $status): string
{
    $map = [
        'on_track' => 'ON TRACK',
        'under_control' => 'UNDER CONTROL',
        'at_risk' => 'AT RISK',
        'critical_gap' => 'CRITICAL GAP',
    ];

    return $map[$status] ?? strtoupper(str_replace('_', ' ', $status));
}

function ce_target_gap_panel_badge_class(string $status): string
{
    $map = [
        'on_track' => 'bg-success',
        'under_control' => 'bg-info text-dark',
        'at_risk' => 'bg-warning text-dark',
        'critical_gap' => 'bg-danger',
    ];

    return $map[$status] ?? 'bg-secondary';
}

function ce_target_gap_panel_styles_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo '<style>
.ce-target-gap-bar {
    position: relative;
    height: 10px;
    background: #eef1f5;
    border-radius: 999px;
    overflow: hidden;
}
.ce-target-gap-bar__target {
    position: absolute;
    left: 0;
    top: 0;
    height: 100%;
    background: rgba(25, 135, 84, 0.25);
    border-right: 2px solid #198754;
    pointer-events: none;
}
.ce-target-gap-bar__current {
    position: absolute;
    left: 0;
    top: 0;
    height: 100%;
    background: linear-gradient(90deg, #0d6efd, #6ea8fe);
    border-radius: 999px;
    z-index: 1;
}
.ce-target-gap-axis--combined .ce-target-gap-bar {
    height: 12px;
}
.ce-target-gap-status-badge {
    font-size: 0.7rem;
    letter-spacing: 0.04em;
}
</style>';
}
