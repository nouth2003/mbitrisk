<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.2 — Target tab unified control effectiveness planning panel.
 *
 * Single table: Current (locked baseline) + Target (editable planning layer).
 */

require_once realpath(__DIR__ . '/ce_control_lifecycle.php');
require_once realpath(__DIR__ . '/ce_risk_controls_engine.php');
require_once realpath(__DIR__ . '/control_proposal_engine.php');
require_once realpath(__DIR__ . '/ce_ui/ce_ui_feature_flags.php');
require_once realpath(__DIR__ . '/ce_ui/ce_simulation_unified_panel.php');

function ce_target_planning_require_synthetic_helper(): void
{
    if (!function_exists('ce_synthetic_target_is_control_row')) {
        require_once realpath(__DIR__ . '/ce_control_helper.php');
    }
}

/**
 * Planned control IDs for the target-control multiselect (excludes synthetic baseline rows).
 *
 * @return int[]
 */
function ce_target_picker_planned_control_ids(int $internal_risk_id, $fallback_csv = ''): array
{
    if (!function_exists('ce_ui_resolve_planned_control_ids')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
    }
    ce_target_planning_require_synthetic_helper();

    $ids = ce_ui_resolve_planned_control_ids($internal_risk_id, $fallback_csv);
    if ($ids === []) {
        return [];
    }

    $synthetic = array_flip(ce_target_synthetic_control_ids($internal_risk_id));

    return array_values(array_filter(
        $ids,
        static fn (int $id): bool => !isset($synthetic[$id])
    ));
}

/**
 * CSV of non-synthetic planned controls for the add-target-control picker.
 */
function ce_target_picker_planned_controls_csv(int $internal_risk_id, $fallback_csv = ''): string
{
    $ids = ce_target_picker_planned_control_ids($internal_risk_id, $fallback_csv);

    return $ids !== [] ? implode(',', $ids) : '';
}

/**
 * Unified target planning panel owns the Add Target Control picker on this tab.
 */
function ce_target_unified_planning_picker_active(): bool
{
    if (!function_exists('ce_ui_is_active')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
    }
    if (!ce_ui_is_active()) {
        return false;
    }
    if (!function_exists('ce_mitigation_unified_ui_enabled')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }

    return ce_mitigation_unified_ui_enabled();
}

/**
 * Control IDs hidden from the Add Target Control multiselect (current baseline + already planned).
 *
 * @param array<int, array<string, mixed>> $planning_rows
 * @return int[]
 */
function ce_target_picker_exclude_control_ids(int $internal_risk_id, int $mitigation_id, array $planning_rows = []): array
{
    ce_target_planning_require_synthetic_helper();

    $exclude = [];
    if (!function_exists('ce_load_control_effectiveness')) {
        require_once realpath(__DIR__ . '/ce_control_helper.php');
    }
    if (function_exists('ce_load_control_effectiveness')) {
        $loaded = ce_load_control_effectiveness($internal_risk_id);
        foreach ($loaded['current'] ?? [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cid = (int) ($row['control_id'] ?? 0);
            if ($cid > 0) {
                $exclude[] = $cid;
            }
        }
    }
    if ($exclude === []) {
        $exclude = ce_control_lifecycle_current_control_ids($internal_risk_id, $mitigation_id);
    }

    foreach ($planning_rows as $row) {
        if (!is_array($row) || !ce_target_row_is_planned_layer($row)) {
            continue;
        }
        if (($row['control_source'] ?? '') === 'synthetic_target') {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $exclude[] = $cid;
        }
    }

    return array_values(array_unique(array_filter(array_map('intval', $exclude), static fn (int $id): bool => $id > 0)));
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function ce_target_overlay_synthetic_planning_row(array $row, int $internal_id): array
{
    ce_target_planning_require_synthetic_helper();
    if (!ce_synthetic_target_is_control_row($row)) {
        return $row;
    }

    $resolved = ce_synthetic_target_resolve_ce($internal_id);
    $ce_l = (float) ($resolved['CE_L'] ?? 0);
    $ce_i = (float) ($resolved['CE_I'] ?? 0);
    $applied_l = (float) ($row['ce_l'] ?? $row['ce_likelihood'] ?? 0);
    $applied_i = (float) ($row['ce_i'] ?? $row['ce_impact'] ?? 0);

    $row['control_source'] = 'synthetic_target';
    $row['row_editable'] = true;
    $row['layer_status'] = 'editable';
    $row['is_synthetic_target'] = true;
    $row['synthetic_applied_l'] = $applied_l;
    $row['synthetic_applied_i'] = $applied_i;
    $row['ce_l'] = $ce_l;
    $row['ce_i'] = $ce_i;
    $row['ce_likelihood'] = $ce_l;
    $row['ce_impact'] = $ce_i;
    $row['stored_ce_l'] = $ce_l;
    $row['stored_ce_i'] = $ce_i;
    $row['effective_l'] = $ce_l;
    $row['effective_i'] = $ce_i;
    $row['computed_ce_l'] = $ce_l;
    $row['computed_ce_i'] = $ce_i;
    $row['ce_level_l'] = ce_scale_level_from_percent($ce_l);
    $row['ce_level_i'] = ce_scale_level_from_percent($ce_i);

    return $row;
}

/**
 * @return bool
 */
function ce_target_row_is_planned_layer(array $row): bool
{
    $source = (string) ($row['control_source'] ?? '');

    return $source === 'target' || $source === 'synthetic_target';
}

/**
 * Planned control IDs persisted in risk_control_effectiveness (no CSV fallback).
 *
 * @return int[]
 */
function ce_target_strict_planned_control_ids(int $internal_risk_id): array
{
    if ($internal_risk_id <= 0) {
        return [];
    }

    $ids = [];
    foreach (ce_ui_db_control_rows($internal_risk_id, CE_STATUS_PLANNED) as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $ids[$cid] = $cid;
        }
    }

    return array_values($ids);
}

/**
 * P6.2b — planned IDs excluding current baseline; prune stale duplicates in DB.
 *
 * @param int[] $current_ids
 * @return int[]
 */
function ce_target_sanitize_planned_control_ids(int $internal_risk_id, int $mitigation_id, array $current_ids): array
{
    $planned = ce_target_strict_planned_control_ids($internal_risk_id);
    $clean = ce_p5_filter_target_only_ids($planned, $current_ids);
    if (count($clean) !== count($planned) && $internal_risk_id > 0) {
        if (!function_exists('ce_ui_prune_controls')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
        }
        if (function_exists('ce_ui_prune_controls')) {
            ce_ui_prune_controls($internal_risk_id, $clean, CE_STATUS_PLANNED);
        }
    }

    return $clean;
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_target_build_planning_rows(int $internal_id, $mitigation_controls, int $mitigation_id): array
{
    if (!function_exists('ce_mitigation_build_rows')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    ce_target_planning_require_synthetic_helper();

    $current_rows = ce_mitigation_build_rows($internal_id, $mitigation_controls, $mitigation_id, CE_STATUS_CURRENT);
    $synthetic_rows = [];
    $locked_current_rows = [];
    foreach ($current_rows as $row) {
        if (ce_synthetic_target_is_control_row($row)) {
            $synthetic_rows[] = ce_target_overlay_synthetic_planning_row($row, $internal_id);
            continue;
        }
        $row['control_source'] = 'current';
        $row['row_editable'] = false;
        $row['layer_status'] = 'locked';
        $locked_current_rows[] = $row;
    }
    $current_rows = $locked_current_rows;

    $current_id_set = [];
    foreach ($current_rows as $cr) {
        $cid = (int) ($cr['control_id'] ?? 0);
        if ($cid > 0) {
            $current_id_set[$cid] = true;
        }
    }
    $current_ids = array_keys($current_id_set);

    $planned_ids = ce_target_sanitize_planned_control_ids($internal_id, $mitigation_id, $current_ids);
    $target_rows = [];
    if ($planned_ids !== []) {
        $csv = implode(',', $planned_ids);
        $built = ce_mitigation_build_rows($internal_id, $csv, $mitigation_id, CE_STATUS_PLANNED);
        foreach ($built as $row) {
            if (ce_synthetic_target_is_control_row($row)) {
                $synthetic_rows[] = ce_target_overlay_synthetic_planning_row($row, $internal_id);
                continue;
            }
            $row['control_source'] = 'target';
            $row['row_editable'] = true;
            $row['layer_status'] = 'editable';
            $row['target_only'] = true;
            $target_rows[] = $row;
        }
    }

    $merged = array_merge($current_rows, $synthetic_rows, $target_rows);
    $seen_synthetic = [];
    $deduped = [];
    foreach ($merged as $row) {
        $source = (string) ($row['control_source'] ?? '');
        if ($source === 'synthetic_target') {
            $cid = (int) ($row['control_id'] ?? 0);
            if ($cid > 0 && isset($seen_synthetic[$cid])) {
                continue;
            }
            if ($cid > 0) {
                $seen_synthetic[$cid] = true;
            }
        }
        $deduped[] = $row;
    }
    $merged = $deduped;
    foreach ($merged as &$row) {
        $eff_l = (float) ($row['effective_l'] ?? 0);
        $eff_i = (float) ($row['effective_i'] ?? 0);
        $row['contribution_pct'] = round(ce_mitigation_derived_scalar_ce($eff_l, $eff_i) * 100.0, 1);
    }
    unset($row);

    return $merged;
}

function ce_target_planning_table_colspan(): int
{
    $base = ce_mitigation_table_colspan();

    // ControlType + source + contribution % + action
    return $base + 4;
}

/**
 * @return array<string, array<string, mixed>>
 */
function ce_target_contribution_map_for_risk(int $risk_display_id): array
{
    if ($risk_display_id <= 0) {
        return [];
    }

    if (!function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }
    $scores = get_risk_scores($risk_display_id);
    if ($scores === false) {
        return [];
    }

    if (!function_exists('ce_risk_build_control_contributions')) {
        require_once realpath(__DIR__ . '/ce_risk_contributions.php');
    }
    $contrib = ce_risk_build_control_contributions($scores, ['risk_display_id' => $risk_display_id]);
    $map = [];
    foreach ((array) ($contrib['control_contributions'] ?? []) as $c) {
        if (!is_array($c)) {
            continue;
        }
        $cid = (int) ($c['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $src = ($c['source'] ?? '') === 'target' ? 'target' : 'current';
        $map[$cid . ':' . $src] = $c;
    }

    return $map;
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @param array<string, array<string, mixed>> $map
 * @return array<int, array<string, mixed>>
 */
function ce_target_merge_contributions_into_rows(array $rows, array $map): array
{
    foreach ($rows as &$row) {
        $cid = (int) ($row['control_id'] ?? 0);
        $src = (string) ($row['control_source'] ?? 'current');
        $key = $cid . ':' . $src;
        if (!isset($map[$key])) {
            continue;
        }
        $c = $map[$key];
        $row['contrib_loaded'] = true;
        $row['contrib_type'] = (string) ($c['type'] ?? '');
        $row['delta_risk'] = (int) ($c['delta_risk'] ?? 0);
        $row['impact_axis'] = (string) ($c['impact_axis'] ?? 'likelihood');
        $row['contrib_effective'] = !empty($c['effective']) || (int) ($c['delta_risk'] ?? 0) > 0;
    }
    unset($row);

    return $rows;
}

/**
 * @param array<string, mixed> $row
 */
function ce_target_contribution_impact_label(array $row): string
{
    global $lang;

    if (empty($row['contrib_loaded'])) {
        return '—';
    }

    $delta = (int) ($row['delta_risk'] ?? 0);
    $effective = !empty($row['contrib_effective']) || $delta > 0;
    if (!$effective) {
        return $lang['NoEffect'] ?? 'No effect';
    }

    $axis = (string) ($row['impact_axis'] ?? 'likelihood');

    return $axis === 'impact'
        ? ($lang['Impact'] ?? 'Impact')
        : ($lang['Likelihood'] ?? 'Likelihood');
}

function ce_target_render_delta_risk_cell(array $row): void
{
    global $escaper;

    if (empty($row['contrib_loaded'])) {
        echo "<span class='text-muted'>—</span>";

        return;
    }

    $delta = (int) ($row['delta_risk'] ?? 0);
    if ($delta > 0) {
        echo "<span class='text-success'>−" . $escaper->escapeHtml((string) $delta) . "</span>";

        return;
    }

    echo "<span class='text-muted'>0</span>";
}

/**
 * @return array<string, mixed>|null
 */
function ce_target_planning_panel_context(
    int $risk_display_id,
    $mitigation_controls,
    int $mitigation_id,
    string $mode = 'view'
): ?array {
    if (!function_exists('ce_mitigation_unified_ui_enabled')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    if (!ce_mitigation_unified_ui_enabled()) {
        return null;
    }

    $internal_id = get_internal_risk_id($risk_display_id);
    if ($internal_id <= 0) {
        return null;
    }

    $mode = ($mode === 'edit') ? 'edit' : 'view';
    $can_edit = $mode === 'edit' && has_permission('plan_mitigations') && !is_risk_mgmt_viewer_role();
    $rows = ce_target_build_planning_rows($internal_id, $mitigation_controls, $mitigation_id);
    $current_control_ids = ce_control_lifecycle_current_control_ids($internal_id, $mitigation_id);
    $rows = ce_target_merge_contributions_into_rows(
        $rows,
        ce_target_contribution_map_for_risk($risk_display_id)
    );
    $summary = ce_mitigation_compute_summary($internal_id, array_values(array_filter(
        $rows,
        static fn (array $r): bool => ce_target_row_is_planned_layer($r)
    )), CE_STATUS_PLANNED);

    return [
        'risk_display_id' => $risk_display_id,
        'mitigation_controls' => $mitigation_controls,
        'mitigation_id' => $mitigation_id,
        'internal_id' => $internal_id,
        'mode' => $mode,
        'status' => CE_STATUS_PLANNED,
        'tab_context' => CE_TAB_TARGET_RISK,
        'controls_readonly' => false,
        'controls_approval_locked' => false,
        'can_edit' => $can_edit,
        'user_can_edit' => $can_edit,
        'can_edit_ce' => $can_edit,
        'rows' => $rows,
        'summary' => $summary,
        'panel_id' => 'target-ce-planning-r' . $risk_display_id,
        'unified_planning' => true,
        'current_control_ids' => $current_control_ids,
    ];
}

/**
 * @param array<string, mixed> $ctx
 */
function ce_target_render_planning_controls_table(array $ctx): void
{
    global $lang, $escaper;

    $can_edit = !empty($ctx['can_edit']);
    $rows = (array) ($ctx['rows'] ?? []);
    $internal_id = (int) $ctx['internal_id'];
    $risk_display_id = (int) ($ctx['risk_display_id'] ?? 0);
    $mitigation_controls = $ctx['mitigation_controls'];
    $mitigation_id = (int) ($ctx['mitigation_id'] ?? 0);
    $mode = (string) ($ctx['mode'] ?? 'view');
    $uses_de = ce_risk_mode_uses_de();
    $panel_dom_id = (string) ($ctx['panel_id'] ?? '');
    $editor_collapse_id = 'risk-flow-editor-' . $panel_dom_id;
    $editor_toggle = $lang['RiskFlowEditorTogglePlanned'] ?? 'Edit planned control effectiveness';
    $table_title = $lang['ControlEffectivenessPlanning'] ?? 'Control Effectiveness Planning';
    $editor_marker = function_exists('ce_panel_audit_marker')
        ? ce_panel_audit_marker(ce_panel_audit_panel_key('target_risk', 'effectiveness_editor'))
        : '';

    echo "
        <div class='risk-flow-editor-wrap mt-2 mb-0' id='ce-editor-anchor-" . $escaper->escapeHtml($panel_dom_id) . "'>
            <button class='btn btn-sm btn-outline-secondary w-100 text-start risk-flow-editor-toggle'
                type='button' data-bs-toggle='collapse' data-bs-target='#" . $escaper->escapeHtml($editor_collapse_id) . "'
                aria-expanded='true' aria-controls='" . $escaper->escapeHtml($editor_collapse_id) . "'" . $editor_marker . ">
                <i class='fa fa-chevron-right risk-flow-chevron me-1'></i>
                <span class='fw-semibold'>" . $escaper->escapeHtml($editor_toggle) . "</span>
            </button>
            <div class='collapse show' id='" . $escaper->escapeHtml($editor_collapse_id) . "'>
                <div class='risk-flow-panel-body border border-top-0 rounded-bottom bg-white p-2 small'>
    ";

    echo "
        <div class='visually-hidden'>" . $escaper->escapeHtml($table_title) . "</div>
    ";

    if ($can_edit && function_exists('display_target_controls_edit')) {
        if (!function_exists('ce_ui_planned_controls_csv')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
        }
        $target_controls_csv = ce_target_picker_planned_controls_csv($internal_id, $mitigation_controls);
        $exclude_current = ce_target_picker_exclude_control_ids($internal_id, $mitigation_id, $rows);
        $preferred_order = [];
        if (function_exists('ce_reuse_rank_controls_for_risk')) {
            require_once realpath(__DIR__ . '/ce_control_reuse_engine.php');
            require_once realpath(__DIR__ . '/governance.php');
            $all_controls = get_framework_controls_dropdown_data();
            $exclude_set = array_flip(array_map('intval', $exclude_current));
            $available_ids = [];
            foreach ($all_controls as $control) {
                $cid = (int) ($control['id'] ?? 0);
                if ($cid > 0 && !isset($exclude_set[$cid])) {
                    $available_ids[] = $cid;
                }
            }
            $preferred_order = ce_reuse_rank_controls_for_risk((int) $risk_display_id, $available_ids);
        }
        echo "<div class='mb-2 mitigation-ce-link-controls'>";
        display_target_controls_edit($target_controls_csv, 'mitigation-meta', $exclude_current, $preferred_order);
        echo "</div>";
    }

    echo "
        <div class='row g-2 align-items-center mb-2 mitigation-ce-toolbar-row'>
            <div class='col mitigation-ce-toolbar-left'>
                <div class='d-flex flex-wrap gap-2 align-items-center mitigation-ce-toolbar'>
                    <input type='search' class='form-control form-control-sm mitigation-ce-filter'
                        placeholder='" . $escaper->escapeHtml($lang['MitigationCeFilterPlaceholder'] ?? 'Filter controls…') . "' />
                    <span class='text-muted small'>" . $escaper->escapeHtml($lang['MitigationCeSortHint'] ?? 'Click column headers to sort') . "</span>
                    <label class='form-check form-check-inline mb-0 small mitigation-ce-toggle-eff'>
                        <input type='checkbox' class='form-check-input mitigation-ce-show-eff' />
                        " . $escaper->escapeHtml($lang['MitigationCeShowEffectiveColumns'] ?? 'Show effective (DE×CE)') . "
                    </label>
                    <span class='text-muted small mitigation-ce-scale-help' title='" . $escaper->escapeHtml(ce_scale_guidance_text()) . "'>
                        <i class='fa fa-info-circle'></i> " . $escaper->escapeHtml($lang['CEScaleGuidanceShort'] ?? 'CE scale') . "
                    </span>
                </div>
            </div>
        </div>
    ";

    if ($uses_de && ce_de_ce_relationship_enabled()) {
        echo "
        <div class='alert alert-light border small py-2 mb-2'>
            " . $escaper->escapeHtml($lang['CEDeCeLegendBody']
            ?? 'Effective = DE × CE per control (used in risk score). Rows highlight when CE exceeds DE.') . "
        </div>
        ";
    }

    $has_synthetic = false;
    foreach ($rows as $row) {
        if (($row['control_source'] ?? '') === 'synthetic_target') {
            $has_synthetic = true;
            break;
        }
    }
    if ($has_synthetic) {
        echo "
        <div class='alert alert-light border small py-2 mb-2 ce-target-synthetic-help'>
            " . $escaper->escapeHtml($lang['SyntheticTargetControlPlanHelp']
            ?? 'Baseline target CE from risk scoring. Edit CE (L/I) to set the target total; applied control OCE is recalculated automatically.') . "
        </div>
        ";
    }

    echo "<div class='table-responsive'><table class='table table-bordered table-sm mitigation-ce-unified-table ce-target-planning-table'>";
    echo "<thead><tr>";
    echo "<th style='width:28px'></th>";
    echo "<th data-sort='name' class='mitigation-ce-col-control'>" . $escaper->escapeHtml($lang['Control'] ?? 'Control') . "</th>";
    echo "<th data-sort='type'>" . $escaper->escapeHtml($lang['ControlType'] ?? 'Type') . "</th>";
    echo "<th data-sort='source'>" . $escaper->escapeHtml($lang['Source'] ?? 'Source') . "</th>";
    echo "<th data-sort='owner'>" . $escaper->escapeHtml($lang['ControlOwner'] ?? 'Control Owner') . "</th>";
    if ($uses_de) {
        echo "<th class='text-center mitigation-ce-col-de' data-sort='de_l'>" . $escaper->escapeHtml($lang['CEDesignDELShort'] ?? 'DE (L)') . "</th>";
        echo "<th class='text-center mitigation-ce-col-de' data-sort='de_i'>" . $escaper->escapeHtml($lang['CEDesignDEIShort'] ?? 'DE (I)') . "</th>";
    }
    echo "<th class='text-center mitigation-ce-col-ce' data-sort='ce_l'>" . $escaper->escapeHtml($lang['CEOperatingCEL'] ?? 'CE (L)') . "</th>";
    echo "<th class='text-center mitigation-ce-col-ce' data-sort='ce_i'>" . $escaper->escapeHtml($lang['CEOperatingCEI'] ?? 'CE (I)') . "</th>";
    echo "<th class='text-center mitigation-ce-col-eff' data-sort='eff_l'>" . $escaper->escapeHtml($lang['CEEffectiveCEL'] ?? 'Eff (L)') . "</th>";
    echo "<th class='text-center mitigation-ce-col-eff' data-sort='eff_i'>" . $escaper->escapeHtml($lang['CEEffectiveCEI'] ?? 'Eff (I)') . "</th>";
    echo "<th data-sort='status'>" . $escaper->escapeHtml($lang['Status'] ?? 'Status') . "</th>";
    echo "<th class='text-center' data-sort='contribution'>" . $escaper->escapeHtml($lang['Contribution'] ?? 'Contribution') . "</th>";
    echo "<th class='text-center'>" . $escaper->escapeHtml($lang['Action'] ?? 'Action') . "</th>";
    echo "</tr></thead><tbody>";

    echo ce_target_render_planning_table_body($rows, $can_edit, $internal_id);
    echo "</tbody></table></div>";

    if (!function_exists('ce_hydration_maybe_emit_intelligence_placeholder')) {
        require_once realpath(__DIR__ . '/ce_hydration.php');
    }
    if (!ce_hydration_maybe_emit_intelligence_placeholder($risk_display_id, 'target_risk', $mode, 'planning-nested', [
        'status' => 'planned',
    ])) {
        ce_render_target_planning_nested_intelligence_panels(
            $risk_display_id,
            $mode,
            $mitigation_controls,
            (int) $mitigation_id
        );
    }

    echo '
                </div>
            </div>
        </div>';
}

/**
 * @param array<int, array<string, mixed>> $rows
 */
function ce_target_render_planning_table_body(array $rows, bool $can_edit, int $internal_id): string
{
    global $lang, $escaper;

    $colspan = ce_target_planning_table_colspan();
    $current_label = $lang['CurrentControlsLockedLabel'] ?? 'Current (Locked)';
    $synthetic_label = $lang['SyntheticTargetControlPlanLabel'] ?? 'Target Control Plan (Baseline CE)';
    $target_label = $lang['TargetControlsPlannedLabel'] ?? 'Target (Planned)';

    ob_start();
    if ($rows === []) {
        echo "<tr><td colspan='" . (int) $colspan . "' class='text-muted text-center'>"
            . $escaper->escapeHtml($lang['NoTargetPlanningControls'] ?? 'No controls linked. Add target controls to begin planning.')
            . "</td></tr>";
    }

    $last_source = '';
    foreach ($rows as $row) {
        $source = (string) ($row['control_source'] ?? 'current');
        if ($source !== $last_source) {
            if ($source === 'synthetic_target') {
                echo "<tr class='ce-target-layer-divider ce-target-layer-divider--synthetic table-info'><td colspan='" . (int) $colspan
                    . "' class='small fw-semibold py-1'><i class='fa fa-bullseye text-primary me-1' aria-hidden='true'></i>"
                    . $escaper->escapeHtml($synthetic_label) . "</td></tr>";
            } elseif ($source === 'target') {
                echo "<tr class='ce-target-layer-divider table-secondary'><td colspan='" . (int) $colspan
                    . "' class='small fw-semibold py-1'>" . $escaper->escapeHtml($target_label) . "</td></tr>";
            } elseif ($source === 'current' && $last_source === '') {
                echo "<tr class='ce-target-layer-divider table-light'><td colspan='" . (int) $colspan
                    . "' class='small fw-semibold py-1'><i class='fa fa-lock text-muted me-1' aria-hidden='true'></i>"
                    . $escaper->escapeHtml($current_label) . "</td></tr>";
            }
        }
        $last_source = $source;
        ce_target_render_planning_table_row($row, $can_edit, $internal_id);
    }

    return (string) ob_get_clean();
}

/**
 * @param array<string, mixed> $row
 */
function ce_target_render_planning_table_row(array $row, bool $can_edit, int $internal_id): void
{
    global $lang, $escaper;

    $cid = (int) $row['control_id'];
    $source = (string) ($row['control_source'] ?? 'current');
    $is_synthetic = $source === 'synthetic_target' || !empty($row['is_synthetic_target']);
    $row_editable = !empty($row['row_editable']) && $can_edit;
    $controls_readonly = !$row_editable;
    $post_prefix = $is_synthetic ? 'ce_synthetic_target' : 'ce_planned';
    $label = trim((string) ($row['control_number'] ?? '') . ' ' . (string) ($row['control_name'] ?? ''));
    if ($label === '') {
        $label = '#' . $cid;
    }

    $row_class = 'ce-target-row--' . $source;
    if ($is_synthetic) {
        $row_class .= ' ce-target-row--synthetic';
    }
    if (!empty($row['exceeds_de'])) {
        $row_class .= ' ce-de-exceeds';
    } elseif (!empty($row['large_gap'])) {
        $row_class .= ' ce-de-large-gap';
    }

    $de_l_pct = number_format((float) ($row['de_l'] ?? 0) * 100.0, 1);
    $de_i_pct = number_format((float) ($row['de_i'] ?? 0) * 100.0, 1);
    $stored_ce_l = (float) ($row['stored_ce_l'] ?? $row['ce_l'] ?? 0);
    $stored_ce_i = (float) ($row['stored_ce_i'] ?? $row['ce_i'] ?? 0);
    $display_ce_l = !empty($row['target_ce_proposal_pending']) && isset($row['proposal_ce_l'])
        ? (float) $row['proposal_ce_l']
        : $stored_ce_l;
    $display_ce_i = !empty($row['target_ce_proposal_pending']) && isset($row['proposal_ce_i'])
        ? (float) $row['proposal_ce_i']
        : $stored_ce_i;
    $stored_ce_l_pct = number_format($stored_ce_l * 100.0, 1);
    $stored_ce_i_pct = number_format($stored_ce_i * 100.0, 1);
    $ce_l_pct = number_format($display_ce_l * 100.0, 1);
    $ce_i_pct = number_format($display_ce_i * 100.0, 1);
    $eff_l_pct = number_format($display_ce_l * 100.0, 1);
    $eff_i_pct = number_format($display_ce_i * 100.0, 1);
    $level_l = (int) ($row['ce_level_l'] ?? ce_scale_level_from_percent($display_ce_l));
    $level_i = (int) ($row['ce_level_i'] ?? ce_scale_level_from_percent($display_ce_i));
    $contrib = number_format((float) ($row['contribution_pct'] ?? 0), 1);
    $type_name = trim((string) ($row['control_type_name'] ?? ''));
    if ($type_name === '') {
        $type_name = '—';
    }

    $source_label = $is_synthetic
        ? ($lang['SyntheticTargetControlSourceLabel'] ?? 'Target Plan (Baseline)')
        : ($source === 'target'
            ? ($lang['TargetControlsPlannedLabel'] ?? 'Target (Planned)')
            : ($lang['CurrentControlsLockedLabel'] ?? 'Current (Locked)'));
    $layer_status = $row_editable
        ? ($lang['Editable'] ?? 'Editable')
        : ($lang['Locked'] ?? 'Locked');

    $status_badge = ce_mitigation_status_badge((string) ($row['status_key'] ?? 'ok'), !empty($row['exceeds_de']));

    echo "<tr class='mitigation-ce-data-row " . $escaper->escapeHtml($row_class) . "'"
        . " data-control-id='" . $cid . "'"
        . " data-control-source='" . $escaper->escapeHtml($source) . "'"
        . ($is_synthetic ? " data-synthetic-target='1'" : '')
        . " data-name='" . $escaper->escapeHtml(mb_strtolower($label)) . "'"
        . " data-de-l='" . $escaper->escapeHtml($de_l_pct) . "'"
        . " data-de-i='" . $escaper->escapeHtml($de_i_pct) . "'"
        . " data-ce-l='" . $escaper->escapeHtml($ce_l_pct) . "'"
        . " data-ce-i='" . $escaper->escapeHtml($ce_i_pct) . "'"
        . " data-ce-committed-l='" . $escaper->escapeHtml($stored_ce_l_pct) . "'"
        . " data-ce-committed-i='" . $escaper->escapeHtml($stored_ce_i_pct) . "'"
        . " data-eff-l='" . $escaper->escapeHtml($eff_l_pct) . "'"
        . " data-eff-i='" . $escaper->escapeHtml($eff_i_pct) . "'"
        . " data-contribution='" . $escaper->escapeHtml($contrib) . "'";
    if (!empty($row['target_ce_proposal_pending'])) {
        echo " data-target-ce-proposal-pending='1'"
            . " data-target-ce-proposal-status='" . $escaper->escapeHtml((string) ($row['target_ce_proposal_status'] ?? '')) . "'";
    }
    echo ">";
    echo "<td class='text-center'><button type='button' class='btn btn-sm btn-link p-0 mitigation-ce-expand' aria-expanded='false' data-control-id='" . $cid . "'><i class='fa fa-chevron-right'></i></button></td>";
    echo "<td class='mitigation-ce-col-control'>";
    if ($controls_readonly) {
        echo "<i class='fa fa-lock text-muted me-1' aria-hidden='true'></i>";
    }
    echo $escaper->escapeHtml($label);
    if ($is_synthetic) {
        echo " <span class='badge bg-info text-dark'>" . $escaper->escapeHtml($lang['SyntheticTargetControlBadge'] ?? 'Baseline CE') . '</span>';
    }
    if (!empty($row['target_ce_proposal_pending']) && $source === 'target') {
        if (!defined('CE_TARGET_CE_PROPOSAL_STATUS_DRAFT')) {
            require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');
        }
        $proposal_status = (string) ($row['target_ce_proposal_status'] ?? CE_TARGET_CE_PROPOSAL_STATUS_DRAFT);
        $pending_lbl = $lang['CeTargetProposalPendingBadge'] ?? 'Pending approval';
        $badge_class = $proposal_status === CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED
            ? 'bg-info text-dark'
            : 'bg-warning text-dark';
        echo " <span class='badge " . $escaper->escapeHtml($badge_class) . " ce-target-proposal-pending-badge'>"
            . $escaper->escapeHtml($pending_lbl) . '</span>';
    }
    echo "</td>";
    echo "<td class='small text-muted'>" . $escaper->escapeHtml($type_name) . "</td>";
    echo "<td class='small'><span class='badge " . ($is_synthetic ? 'bg-info text-dark' : ($source === 'target' ? 'bg-primary' : 'bg-secondary')) . "'>"
        . $escaper->escapeHtml($source_label) . "</span></td>";
    $owner_name = trim((string) ($row['control_owner_name'] ?? ''));
    echo "<td class='mitigation-ce-owner small'>" . ($owner_name !== '' ? $escaper->escapeHtml($owner_name) : "<span class='text-muted'>—</span>") . "</td>";

    if (ce_risk_mode_uses_de()) {
        echo "<td class='text-center text-muted mitigation-ce-de-l mitigation-ce-col-de'>" . $escaper->escapeHtml($de_l_pct) . "%</td>";
        echo "<td class='text-center text-muted mitigation-ce-de-i mitigation-ce-col-de'>" . $escaper->escapeHtml($de_i_pct) . "%</td>";
    }

    $ce_l_cell_tip = $escaper->escapeHtml(ce_risk_operating_ce_tooltip('likelihood') . "\n\n" . ce_scale_guidance_text());
    $ce_i_cell_tip = $escaper->escapeHtml(ce_risk_operating_ce_tooltip('impact') . "\n\n" . ce_scale_guidance_text());
    if ($is_synthetic) {
        $ce_l_cell_tip = $escaper->escapeHtml(($lang['SyntheticTargetControlCeLHelp'] ?? 'Target CE total on likelihood axis (baseline).')
            . "\n\n" . ce_scale_guidance_text());
        $ce_i_cell_tip = $escaper->escapeHtml(($lang['SyntheticTargetControlCeIHelp'] ?? 'Target CE total on impact axis (baseline).')
            . "\n\n" . ce_scale_guidance_text());
    }
    echo "<td class='text-center mitigation-ce-ce-l-cell mitigation-ce-col-ce'>";
    if ($row_editable) {
        echo "<div class='d-flex flex-wrap justify-content-center align-items-center gap-1 mitigation-ce-ce-edit-l' title='" . $ce_l_cell_tip . "'>";
        echo "<input type='number' class='form-control form-control-sm text-center mitigation-ce-input mitigation-ce-input-l ce-control-input' min='0' max='100' step='0.1' value='" . $escaper->escapeHtml($ce_l_pct) . "' data-control-id='" . $cid . "' data-dimension='likelihood' data-de-l='" . $escaper->escapeHtml($de_l_pct) . "' name='" . $post_prefix . "[" . $cid . "][effectiveness_likelihood]' />";
        if (!function_exists('ce_ui_level_select_options')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
        }
        echo "<select class='form-select form-select-sm mitigation-ce-level-select mitigation-ce-level-l' data-control-id='" . $cid . "' data-dimension='likelihood'>";
        echo ce_ui_level_select_options($level_l);
        echo "</select></div>";
    } else {
        echo "<span title='" . $ce_l_cell_tip . "'>" . $escaper->escapeHtml(ce_scale_format_display((float) ($row['ce_l'] ?? 0), $level_l)) . "</span>";
    }
    echo "</td>";

    echo "<td class='text-center mitigation-ce-ce-i-cell mitigation-ce-col-ce'>";
    if ($row_editable) {
        echo "<div class='d-flex flex-wrap justify-content-center align-items-center gap-1 mitigation-ce-ce-edit-i' title='" . $ce_i_cell_tip . "'>";
        echo "<input type='number' class='form-control form-control-sm text-center mitigation-ce-input mitigation-ce-input-i ce-control-input' min='0' max='100' step='0.1' value='" . $escaper->escapeHtml($ce_i_pct) . "' data-control-id='" . $cid . "' data-dimension='impact' data-de-i='" . $escaper->escapeHtml($de_i_pct) . "' name='" . $post_prefix . "[" . $cid . "][effectiveness_impact]' />";
        if (!function_exists('ce_ui_level_select_options')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
        }
        echo "<select class='form-select form-select-sm mitigation-ce-level-select mitigation-ce-level-i' data-control-id='" . $cid . "' data-dimension='impact'>";
        echo ce_ui_level_select_options($level_i);
        echo "</select></div>";
        echo "<input type='hidden' class='mitigation-ce-authority-l' value='percent' data-control-id='" . $cid . "' />";
        echo "<input type='hidden' class='mitigation-ce-authority-i' value='percent' data-control-id='" . $cid . "' />";
    } else {
        echo "<span title='" . $ce_i_cell_tip . "'>" . $escaper->escapeHtml(ce_scale_format_display((float) ($row['ce_i'] ?? 0), $level_i)) . "</span>";
    }
    echo "</td>";

    echo "<td class='text-center fw-semibold mitigation-ce-col-eff mitigation-ce-effective-l'>";
    ce_mitigation_render_effective_cell($row, 'likelihood');
    echo "</td>";
    echo "<td class='text-center fw-semibold mitigation-ce-col-eff mitigation-ce-effective-i'>";
    ce_mitigation_render_effective_cell($row, 'impact');
    echo "</td>";
    echo "<td class='mitigation-ce-status small'>" . $escaper->escapeHtml($layer_status) . ' ' . $status_badge . "</td>";
    echo "<td class='text-center small fw-semibold'>" . $escaper->escapeHtml($contrib) . "%</td>";
    echo "<td class='text-center'>";
    if ($row_editable && !$is_synthetic) {
        $remove_label = $lang['Remove'] ?? 'Remove';
        echo "<button type='button' class='btn btn-sm btn-outline-danger ce-target-remove-control' data-control-id='" . $cid
            . "' title='" . $escaper->escapeHtml($remove_label) . "'><i class='fa fa-times'></i></button>";
    } else {
        echo "<span class='text-muted'>" . ($is_synthetic ? '—' : '—') . "</span>";
    }
    echo "</td>";
    echo "</tr>";

    echo "<tr class='mitigation-ce-detail-row d-none' data-detail-for='" . $cid . "'><td colspan='" . ce_target_planning_table_colspan() . "' class='bg-light'>";
    ce_mitigation_render_expand_panel($row, $internal_id, $row_editable);
    echo "</td></tr>";
}

/**
 * P6.2 — Single unified Target tab control panel.
 */
function display_target_unified_controls_panel(
    int $risk_display_id,
    $mitigation_controls,
    int $mitigation_id,
    string $mode = 'view',
    ?callable $between_summary_and_table = null
): void {
    if (!function_exists('ce_mitigation_build_rows')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }

    $ctx = ce_target_planning_panel_context($risk_display_id, $mitigation_controls, $mitigation_id, $mode);
    if ($ctx === null) {
        return;
    }

    ce_mitigation_unified_assets_emit_once();

    global $escaper, $lang;
    $target_ce_proposal_workflow = false;
    if (!function_exists('ce_target_ce_proposal_enabled')) {
        require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');
    }
    if (ce_target_ce_proposal_enabled()) {
        $target_ce_proposal_workflow = true;
        if (!function_exists('ce_render_target_ce_proposal_assets_once')) {
            require_once realpath(__DIR__ . '/ce_target_ce_proposal_ui.php');
        }
        ce_render_target_ce_proposal_assets_once($risk_display_id);
    }
    $current_ids_csv = implode(',', array_map('intval', (array) ($ctx['current_control_ids'] ?? [])));
    $controls_marker = function_exists('ce_panel_audit_marker')
        ? ce_panel_audit_marker(ce_panel_audit_panel_key('target_risk', 'controls'))
        : '';
    echo "<div id='" . $escaper->escapeHtml((string) $ctx['panel_id']) . "'"
        . " class='mitigation-ce-unified-panel ce-target-planning-panel-wrap'"
        . " data-risk-id='" . (int) $ctx['risk_display_id'] . "'"
        . " data-mode='" . $escaper->escapeHtml((string) $ctx['mode']) . "'"
        . " data-ce-status='planned'"
        . " data-tab-context='target_risk'"
        . " data-unified-planning='1'"
        . " data-controls-readonly='0'"
        . " data-user-can-edit='" . (!empty($ctx['user_can_edit']) ? '1' : '0') . "'"
        . " data-can-edit='" . (!empty($ctx['can_edit']) ? '1' : '0') . "'"
        . " data-can-edit-ce='" . (!empty($ctx['can_edit_ce']) ? '1' : '0') . "'"
        . " data-target-ce-proposal-workflow='" . ($target_ce_proposal_workflow ? '1' : '0') . "'"
        . " data-current-control-ids='" . $escaper->escapeHtml($current_ids_csv) . "'"
        . " data-lbl-likelihood='" . $escaper->escapeHtml($lang['Likelihood'] ?? 'Likelihood') . "'"
        . " data-lbl-impact='" . $escaper->escapeHtml($lang['Impact'] ?? 'Impact') . "'"
        . " data-lbl-no-effect='" . $escaper->escapeHtml($lang['NoEffect'] ?? 'No effect') . "'"
        . $controls_marker . '>';

    if ($between_summary_and_table !== null) {
        $between_summary_and_table();
    }

    ce_target_render_planning_controls_table($ctx);

    echo "</div>";
}
