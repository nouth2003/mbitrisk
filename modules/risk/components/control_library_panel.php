<?php

declare(strict_types=1);

/**
 * Control Library panel — ISO / NIST mapped real controls (read-only).
 */

require_once realpath(__DIR__ . '/../../../includes/control_library.php');
require_once realpath(__DIR__ . '/../../../includes/control_optimization_engine.php');
require_once realpath(__DIR__ . '/ce_uncertainty_ui_helpers.php');

/**
 * Render control library panel with selection + dynamic preview.
 *
 * @param array<string, mixed> $options
 */
function ce_render_control_library_panel(int $risk_display_id, array $options = []): void
{
    global $lang, $escaper;

    if ($risk_display_id <= 0) {
        return;
    }

    // FEATURE FLAG (P1): library merged into unified recommendations panel
    if (function_exists('ce_use_unified_control_recommendations') && ce_use_unified_control_recommendations()) {
        return;
    }

    if (!function_exists('ce_ui_is_active')) {
        require_once realpath(__DIR__ . '/../../../includes/ce_risk_scoring_ui.php');
    }
    if (!ce_ui_is_active()) {
        return;
    }

    $controls = get_controls_for_risk($risk_display_id, [
        'limit' => (int) ($options['library_limit'] ?? 12),
    ]);
    if ($controls === []) {
        return;
    }

    $selected_ids = control_library_panel_parse_selection($risk_display_id);
    $preview = null;
    if ($selected_ids !== []) {
        $preview = control_library_simulate_selection($risk_display_id, $selected_ids, array_merge([
            'probability_threshold' => CONTROL_OPT_DEFAULT_PROB_THRESHOLD,
            'iterations' => 300,
        ], $options));
    }

    if (!function_exists('ce_render_intel_collapsible_panel')) {
        require_once realpath(__DIR__ . '/../../../includes/ce_mitigation_controls_ui.php');
    }

    $title = $lang['ControlLibraryPanelTitle'] ?? 'Control Library (ISO / NIST)';
    $header_hint = sprintf(
        $lang['ControlLibraryHeaderHint'] ?? '%d relevant controls',
        count($controls)
    );

    control_library_panel_styles_once();

    ce_render_intel_collapsible_panel(
        'control-library',
        $risk_display_id,
        $title,
        static function () use ($controls, $selected_ids, $preview, $risk_display_id, $escaper, $lang): void {
            control_library_panel_body($controls, $selected_ids, $preview, $risk_display_id, $escaper, $lang);
        },
        '<span class="text-muted small ms-2">' . $escaper->escapeHtml($header_hint) . '</span>',
        '',
        'ce-control-library-panel'
    );
}

/**
 * @return array<int, string>
 */
function control_library_panel_parse_selection(int $risk_display_id): array
{
    if (empty($_GET['cl_preview']) && empty($_POST['cl_preview'])) {
        return [];
    }

    $raw = (string) ($_GET['cl_sel'] ?? $_POST['cl_sel'] ?? '');
    if ($raw === '') {
        return [];
    }

    $ids = array_values(array_filter(array_map('trim', explode(',', $raw))));
    $valid = [];
    foreach ($ids as $id) {
        if (control_library_get_by_id($id) !== null) {
            $valid[] = $id;
        }
    }

    return $valid;
}

/**
 * @param array<int, array<string, mixed>> $controls
 * @param array<int, string> $selected_ids
 * @param array<string, mixed>|false|null $preview
 */
function control_library_panel_body(
    array $controls,
    array $selected_ids,
    $preview,
    int $risk_display_id,
    $escaper,
    array $lang
): void {
    echo '<div class="ce-control-library-body" id="ce-control-library-body" data-risk-id="' . $escaper->escapeHtml((string) $risk_display_id) . '">';

    echo '<p class="text-muted small">';
    echo $escaper->escapeHtml($lang['ControlLibraryIntro'] ?? 'Select real-world controls mapped to ISO 27001 and NIST. Preview impact before adoption.');
    echo '</p>';

    echo '<form method="get" class="ce-control-library-form" id="ce-control-library-form">';
    foreach ($_GET as $key => $val) {
        if (in_array($key, ['cl_sel', 'cl_preview'], true)) {
            continue;
        }
        if (is_string($val) || is_numeric($val)) {
            echo '<input type="hidden" name="' . $escaper->escapeHtml((string) $key) . '" value="' . $escaper->escapeHtml((string) $val) . '">';
        }
    }
    echo '<input type="hidden" name="cl_preview" value="1">';

    echo '<div class="table-responsive mb-3"><table class="table table-sm align-middle ce-control-library-table">';
    echo '<thead><tr>';
    echo '<th style="width:2rem"></th>';
    echo '<th>' . $escaper->escapeHtml($lang['Control'] ?? 'Control') . '</th>';
    echo '<th>' . $escaper->escapeHtml($lang['Framework'] ?? 'Framework') . '</th>';
    echo '<th>CE_L</th><th>CE_I</th>';
    echo '<th>' . $escaper->escapeHtml($lang['Type'] ?? 'Type') . '</th>';
    echo '<th>' . $escaper->escapeHtml($lang['Cost'] ?? 'Cost') . '</th>';
    echo '</tr></thead><tbody>';

    foreach ($controls as $control) {
        $cid = (string) ($control['control_id'] ?? '');
        $profile = (array) ($control['ce_profile'] ?? []);
        $checked = in_array($cid, $selected_ids, true) ? ' checked' : '';
        $type = (string) ($control['control_type'] ?? 'preventive');

        echo '<tr>';
        echo '<td><input type="checkbox" class="form-check-input cl-control-toggle" name="cl_controls[]" value="' . $escaper->escapeHtml($cid) . '"' . $checked . '></td>';
        echo '<td>';
        echo '<div class="fw-semibold">' . $escaper->escapeHtml((string) ($control['name'] ?? '')) . '</div>';
        echo '<div class="text-muted small">' . $escaper->escapeHtml($cid) . '</div>';
        control_library_panel_render_mapping($control, $escaper);
        echo '<div class="small text-muted mt-1">' . $escaper->escapeHtml(control_library_explain($control)) . '</div>';
        echo '</td>';
        echo '<td><span class="badge bg-light text-dark border">' . $escaper->escapeHtml((string) ($control['framework'] ?? '')) . '</span></td>';
        echo '<td>' . $escaper->escapeHtml(number_format((float) ($profile['ce_l'] ?? 0), 2)) . '</td>';
        echo '<td>' . $escaper->escapeHtml(number_format((float) ($profile['ce_i'] ?? 0), 2)) . '</td>';
        echo '<td>' . control_library_panel_type_badge($type, $escaper, $lang) . '</td>';
        echo '<td>' . $escaper->escapeHtml(ucfirst((string) ($control['implementation_cost'] ?? 'medium'))) . '</td>';
        echo '</tr>';
    }

    echo '</tbody></table></div>';
    echo '<button type="submit" class="btn btn-sm btn-primary">' . $escaper->escapeHtml($lang['ControlLibraryPreview'] ?? 'Preview impact') . '</button>';
    echo '</form>';

    if ($preview !== null && $preview !== false) {
        control_library_panel_render_preview($preview, $escaper, $lang);
    }

    echo '<p class="text-muted small mt-3 mb-0">';
    echo $escaper->escapeHtml($lang['ControlLibraryReadOnly'] ?? 'Read-only library — selections are not persisted.');
    echo '</p>';

    echo '</div>';
    control_library_panel_script_once();
}

/**
 * @param array<string, mixed> $control
 */
function control_library_panel_render_mapping(array $control, $escaper): void
{
    $iso = (string) ($control['control_id'] ?? '');
    $nist = (array) ($control['nist_mapping'] ?? []);
    if ($iso === '' && $nist === []) {
        return;
    }

    echo '<div class="small mt-1">';
    echo '<span class="text-muted">' . $escaper->escapeHtml($iso) . '</span>';
    if ($nist !== []) {
        echo ' <span class="text-muted">↔</span> <span class="text-primary">' . $escaper->escapeHtml(implode(', ', $nist)) . '</span>';
    }
    echo '</div>';
}

/**
 * @param array<string, mixed> $preview
 */
function control_library_panel_render_preview(array $preview, $escaper, array $lang): void
{
    $status = (string) ($preview['status'] ?? '');
    $current = (array) ($preview['current_state'] ?? []);
    $rec = (array) ($preview['recommended_solution'] ?? []);

    echo '<div class="ce-control-library-preview mt-3 p-3 border rounded">';
    echo '<div class="fw-semibold small mb-2">' . $escaper->escapeHtml($lang['ControlLibraryPreviewResult'] ?? 'Selection preview') . '</div>';

    if ($status === 'solution_found' && $rec !== []) {
        echo '<div class="row g-2 small">';
        echo '<div class="col-md-4">' . $escaper->escapeHtml($lang['Before'] ?? 'Before') . ': <strong>' . $escaper->escapeHtml(format_percent((float) ($current['probability'] ?? 0))) . '</strong></div>';
        echo '<div class="col-md-4">' . $escaper->escapeHtml($lang['After'] ?? 'After') . ': <strong class="text-success">' . $escaper->escapeHtml(format_percent((float) ($rec['expected_probability'] ?? 0))) . '</strong></div>';
        echo '<div class="col-md-4">' . $escaper->escapeHtml($lang['ControlOptGap'] ?? 'Gap') . ': <strong>' . $escaper->escapeHtml(number_format((float) ($rec['deterministic_gap_after']['gap_total'] ?? 0), 3)) . '</strong></div>';
        echo '</div>';
        if (!empty($preview['insight'])) {
            echo '<p class="small mb-0 mt-2">' . $escaper->escapeHtml((string) $preview['insight']) . '</p>';
        }
    } else {
        echo '<p class="small text-warning mb-0">' . $escaper->escapeHtml($preview['insight'] ?? ($lang['ControlLibraryPreviewNoSolution'] ?? 'Selected controls do not yet meet the confidence threshold.')) . '</p>';
    }
    echo '</div>';
}

function control_library_panel_type_badge(string $type, $escaper, array $lang): string
{
    $map = [
        'preventive' => ['bg-success', $lang['ControlTypePreventive'] ?? 'Preventive'],
        'detective' => ['bg-info text-dark', $lang['ControlTypeDetective'] ?? 'Detective'],
        'corrective' => ['bg-warning text-dark', $lang['ControlTypeCorrective'] ?? 'Corrective'],
    ];
    $cfg = $map[strtolower($type)] ?? $map['preventive'];

    return '<span class="badge ' . $escaper->escapeHtml($cfg[0]) . '">' . $escaper->escapeHtml($cfg[1]) . '</span>';
}

function control_library_panel_styles_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo '<style>
.ce-control-library-table { font-size:.85rem; }
.ce-control-library-table td { vertical-align:top; }
.ce-control-library-preview { background:#f8f9fa; }
</style>';
}

function control_library_panel_script_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo <<<'JS'
<script>
(function () {
    var form = document.getElementById('ce-control-library-form');
    if (!form) return;
    form.addEventListener('submit', function (e) {
        var boxes = form.querySelectorAll('.cl-control-toggle:checked');
        var ids = Array.prototype.map.call(boxes, function (b) { return b.value; });
        var existing = form.querySelector('input[name="cl_sel"]');
        if (existing) existing.remove();
        var hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'cl_sel';
        hidden.value = ids.join(',');
        form.appendChild(hidden);
    });
})();
</script>
JS;
}
