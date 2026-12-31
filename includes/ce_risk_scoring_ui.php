<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/ce_risk_scoring.php'));
require_once(realpath(__DIR__ . '/ce_autofill.php'));
require_once(realpath(__DIR__ . '/ce_scale.php'));
require_once(realpath(__DIR__ . '/ce_governance.php'));
require_once(realpath(__DIR__ . '/ce_design_operating.php'));
require_once(realpath(__DIR__ . '/ce_risk_mode.php'));
require_once(realpath(__DIR__ . '/ce_de_ce_relationship.php'));
require_once(realpath(__DIR__ . '/ce_likelihood_impact.php'));

/**
 * CE scoring UI is active when the table exists and engine setting is CE.
 */
function ce_ui_is_active(): bool
{
    if (!function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
        return false;
    }

    if (!function_exists('get_setting')) {
        return true;
    }

    $engine = get_setting('risk_scoring_engine');

    return $engine === '' || $engine === 'control_effectiveness';
}

/**
 * Likelihood/impact for mitigation UI — derived from CE pipeline (same as score widgets).
 *
 * @return array{current_likelihood: int, current_impact: int, target_likelihood: int, target_impact: int}|null
 */
function ce_resolve_mitigation_likelihood_impact_for_display(int $risk_id): ?array
{
    if (!ce_ui_is_active()) {
        return null;
    }

    if (function_exists('ce_light_render_is_active') && ce_light_render_is_active()) {
        return null;
    }

    $scores = get_risk_scores($risk_id);
    if ($scores === false) {
        return null;
    }

    return [
        'current_likelihood' => (int) ($scores['current']['L'] ?? 0),
        'current_impact' => (int) ($scores['current']['I'] ?? 0),
        'target_likelihood' => (int) ($scores['target']['L'] ?? 0),
        'target_impact' => (int) ($scores['target']['I'] ?? 0),
    ];
}

/**
 * @return int[]
 */
function ce_ui_parse_control_ids($mitigation_controls): array
{
    if ($mitigation_controls === null || $mitigation_controls === '') {
        return [];
    }

    $parts = is_array($mitigation_controls) ? $mitigation_controls : explode(',', (string) $mitigation_controls);
    $ids = [];
    foreach ($parts as $part) {
        $id = (int) $part;
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }

    return array_values($ids);
}

/**
 * Load linked mitigation control IDs from mitigation_to_controls when the CSV string is empty.
 *
 * @return int[]
 */
function ce_ui_load_control_ids_from_mitigation(int $mitigation_id): array
{
    if ($mitigation_id <= 0 || !table_exists('mitigation_to_controls')) {
        return [];
    }

    if (!function_exists('ce_control_graph_controls_for_mitigation')) {
        require_once realpath(__DIR__ . '/ce_control_graph_cache.php');
    }
    if (ce_control_graph_enabled()) {
        ce_control_graph_ensure();
        $ids = ce_control_graph_controls_for_mitigation($mitigation_id);
        if ($ids !== []) {
            return $ids;
        }
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT DISTINCT mtc.control_id
         FROM mitigation_to_controls mtc
         INNER JOIN framework_controls fc ON mtc.control_id = fc.id AND fc.deleted = 0
         WHERE mtc.mitigation_id = :mitigation_id AND mtc.control_id > 0
         ORDER BY mtc.control_id ASC'
    );
    $stmt->bindValue(':mitigation_id', $mitigation_id, PDO::PARAM_INT);
    $stmt->execute();
    $ids = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $control_id) {
        $id = (int) $control_id;
        if ($id > 0) {
            $ids[] = $id;
        }
    }
    db_close($db);

    return $ids;
}

/**
 * Resolve control IDs from CSV and/or mitigation_to_controls.
 *
 * @return int[]
 */
function ce_ui_resolve_control_ids($mitigation_controls, $mitigation_id): array
{
    $from_csv = ce_ui_parse_control_ids($mitigation_controls);
    if ($from_csv !== []) {
        return $from_csv;
    }

    $mitigation_id = (int) $mitigation_id;
    if ($mitigation_id > 0) {
        $linked = ce_ui_load_control_ids_from_mitigation($mitigation_id);
        if ($linked !== []) {
            return $linked;
        }
    }

    return [];
}

/**
 * Planned/target control IDs from risk_control_effectiveness (status=planned).
 * When no planned rows exist, inherit the Current Risk control set (SSOT) — do not
 * leave Target empty. CSV is last-resort only when neither planned nor current exist.
 *
 * @return int[]
 */
function ce_ui_resolve_planned_control_ids(int $internal_risk_id, $fallback_csv = ''): array
{
    if ($internal_risk_id <= 0) {
        return ce_ui_parse_control_ids($fallback_csv);
    }

    $ids = [];
    foreach (ce_ui_db_control_rows($internal_risk_id, 'planned') as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $ids[$cid] = $cid;
        }
    }

    if ($ids !== []) {
        return array_values($ids);
    }

    // SSOT: planned empty → reuse current RCE control set (same list as Mitigation).
    foreach (ce_ui_db_control_rows($internal_risk_id, 'current') as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $ids[$cid] = $cid;
        }
    }
    if ($ids !== []) {
        return array_values($ids);
    }

    return ce_ui_parse_control_ids($fallback_csv);
}

/**
 * CSV of planned control IDs for target-tab multiselect preselection.
 */
function ce_ui_planned_controls_csv(int $internal_risk_id, $fallback_csv = ''): string
{
    $ids = ce_ui_resolve_planned_control_ids($internal_risk_id, $fallback_csv);

    return $ids !== [] ? implode(',', $ids) : '';
}

/**
 * Ensure CE rows exist for newly linked controls (does not update existing values).
 *
 * @param int[] $control_ids
 */
function ce_ui_ensure_control_effectiveness_rows(int $internal_risk_id, array $control_ids, string $status): void
{
    $status = ($status === 'planned') ? 'planned' : 'current';
    if ($internal_risk_id <= 0 || $control_ids === [] || !table_exists('risk_control_effectiveness')) {
        return;
    }

    $existing = ce_ui_index_by_control_id(ce_ui_db_control_rows($internal_risk_id, $status));
    $to_seed = [];
    foreach ($control_ids as $control_id) {
        $control_id = (int) $control_id;
        if ($control_id > 0 && !isset($existing[$control_id])) {
            $to_seed[] = $control_id;
        }
    }

    if ($to_seed === []) {
        return;
    }

    if (file_exists(realpath(__DIR__ . '/ce_autofill.php'))) {
        require_once realpath(__DIR__ . '/ce_autofill.php');
        if (function_exists('ce_autofill_is_active') && ce_autofill_is_active()) {
            foreach ($to_seed as $control_id) {
                ensure_ce_exists($internal_risk_id, $control_id, $status);
            }
            if (!function_exists('ce_risk_batch_invalidate_control_effectiveness')) {
                require_once realpath(__DIR__ . '/ce_risk_data_batch.php');
            }
            if (function_exists('ce_risk_batch_invalidate_control_effectiveness')) {
                ce_risk_batch_invalidate_control_effectiveness($internal_risk_id);
            }

            return;
        }
    }

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO risk_control_effectiveness
            (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status)
         VALUES (:risk_id, :control_id, 0, 0, :status)'
    );
    foreach ($to_seed as $control_id) {
        $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
        $stmt->execute();
    }
    db_close($db);

    if (!function_exists('ce_risk_batch_invalidate_control_effectiveness')) {
        require_once realpath(__DIR__ . '/ce_risk_data_batch.php');
    }
    if (function_exists('ce_risk_batch_invalidate_control_effectiveness')) {
        ce_risk_batch_invalidate_control_effectiveness($internal_risk_id);
    }
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function ce_ui_index_by_control_id(array $rows): array
{
    $indexed = [];
    foreach ($rows as $row) {
        if (!isset($row['control_id']) || $row['control_id'] === null || $row['control_id'] === '') {
            continue;
        }
        $cid = (int) $row['control_id'];
        if ($cid > 0) {
            $indexed[$cid] = $row;
        }
    }

    return $indexed;
}

/**
 * Control-level rows only (from mitigation control list). No aggregate fallback.
 *
 * @return array<int, array<string, mixed>>
 */
function ce_ui_merged_control_rows(int $internal_risk_id, $mitigation_controls, string $status, $mitigation_id = 0): array
{
    $status = ($status === 'planned') ? 'planned' : 'current';
    $control_ids = $status === 'planned'
        ? ce_ui_resolve_planned_control_ids($internal_risk_id, $mitigation_controls)
        : ce_ui_resolve_control_ids($mitigation_controls, (int) $mitigation_id);
    if ($control_ids === [] && $internal_risk_id > 0) {
        foreach (ce_ui_db_control_rows($internal_risk_id, $status) as $row) {
            $cid = (int) ($row['control_id'] ?? 0);
            if ($cid > 0) {
                $control_ids[] = $cid;
            }
        }
        $control_ids = array_values(array_unique($control_ids));
    }
    $loaded = ce_load_control_effectiveness($internal_risk_id);
    $by_planned = ce_ui_index_by_control_id($loaded['planned']);
    $by_current = ce_ui_index_by_control_id($loaded['current']);
    $by_control = $status === 'planned' ? $by_planned : $by_current;
    $planned_db_empty = ($status === 'planned' && $loaded['planned'] === []);

    if (function_exists('error_log')) {
        error_log(sprintf(
            '[CE_CONTROLS] risk_id=%d status=%s total_loaded=%d current=%d planned=%d resolved_ids=%d planned_fallback=%d',
            $internal_risk_id,
            $status,
            count($loaded['current']) + count($loaded['planned']),
            count($loaded['current']),
            count($loaded['planned']),
            count($control_ids),
            $planned_db_empty ? 1 : 0
        ));
    }

    $merged = [];
    foreach ($control_ids as $control_id) {
        $existing = $by_control[$control_id] ?? null;
        $inherited_from_current = false;
        // Target UI SSOT: if no planned RCE row, inherit current values (read-only display).
        if ($status === 'planned' && $existing === null && isset($by_current[$control_id])) {
            $existing = $by_current[$control_id];
            $inherited_from_current = true;
        }
        if ($existing !== null) {
            $existing = ce_row_apply_legacy_operating_ce($existing);
        }
        $merged[] = ce_row_apply_legacy_operating_ce([
            'control_id' => $control_id,
            'status' => $status,
            'effectiveness_likelihood' => isset($existing['effectiveness_likelihood']) ? (float) $existing['effectiveness_likelihood'] : 0.0,
            'effectiveness_impact' => isset($existing['effectiveness_impact']) ? (float) $existing['effectiveness_impact'] : 0.0,
            'ce_likelihood' => isset($existing['ce_likelihood']) ? (float) $existing['ce_likelihood'] : null,
            'ce_impact' => isset($existing['ce_impact']) ? (float) $existing['ce_impact'] : null,
            'ce_level_l' => isset($existing['ce_level_l']) ? (int) $existing['ce_level_l'] : null,
            'ce_level_i' => isset($existing['ce_level_i']) ? (int) $existing['ce_level_i'] : null,
            'ce_source_l' => isset($existing['ce_source_l']) ? (string) $existing['ce_source_l'] : '',
            'ce_source_i' => isset($existing['ce_source_i']) ? (string) $existing['ce_source_i'] : '',
            'ce_justification_l' => isset($existing['ce_justification_l']) ? (string) $existing['ce_justification_l'] : '',
            'ce_justification_i' => isset($existing['ce_justification_i']) ? (string) $existing['ce_justification_i'] : '',
            'ce_source' => isset($existing['ce_source'])
                ? (string) $existing['ce_source']
                : ($inherited_from_current ? 'inherited_current' : ''),
            'inferred_from_maturity' => isset($existing['inferred_from_maturity']) ? (int) $existing['inferred_from_maturity'] : 0,
            'ce_operating_percent' => isset($existing['ce_operating_percent']) ? (float) $existing['ce_operating_percent'] : null,
            'ce_target_percent' => isset($existing['ce_target_percent']) ? (float) $existing['ce_target_percent'] : null,
            'inherited_from_current' => $inherited_from_current,
            'no_planned_effectiveness' => $inherited_from_current,
            'planned_fallback_current' => $planned_db_empty && $inherited_from_current,
        ]);
    }

    if (!function_exists('ce_control_graph_get_framework_controls')) {
        require_once realpath(__DIR__ . '/ce_control_graph_cache.php');
    }
    if (!function_exists('get_framework_controls')) {
        require_once realpath(__DIR__ . '/governance.php');
    }

    $catalog = [];
    $control_ids = [];
    foreach ($merged as $item) {
        $cid = (int) ($item['control_id'] ?? 0);
        if ($cid > 0) {
            $control_ids[$cid] = $cid;
        }
    }
    if ($control_ids !== []) {
        foreach (ce_control_graph_get_framework_controls(implode(',', array_values($control_ids))) as $control) {
            $catalog[(int) $control['id']] = $control;
        }
    }

    foreach ($merged as &$item) {
        $control = $catalog[(int) $item['control_id']] ?? [];
        $item['control_name'] = $control['short_name'] ?? ($control['control_number'] ?? ('#' . $item['control_id']));
        $item['control_number'] = $control['control_number'] ?? '';
        if (ce_design_model_enabled()) {
            if (isset($control['ce_design_percent']) && $control['ce_design_percent'] !== '' && $control['ce_design_percent'] !== null) {
                $item['ce_design_percent'] = max(0.0, min(1.0, (float) $control['ce_design_percent']));
            } else {
                $item['ce_design_percent'] = ce_design_get_control_percent((int) $item['control_id']);
            }
        }
        $item['control_group'] = $control['control_group'] ?? null;
        $item['control_group_weight'] = $control['control_group_weight'] ?? null;
    }
    unset($item);

    return $merged;
}

/**
 * Attach control_owner_name from framework catalog (batch load).
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function ce_ui_enrich_control_owner_names(array $rows): array
{
    if ($rows === []) {
        return $rows;
    }

    if (!function_exists('get_framework_controls')) {
        require_once realpath(__DIR__ . '/governance.php');
    }

    $control_ids = [];
    foreach ($rows as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $control_ids[$cid] = $cid;
        }
    }
    if ($control_ids === []) {
        return $rows;
    }

    $catalog = [];
    $ids_csv = implode(',', array_values($control_ids));
    foreach (get_framework_controls($ids_csv) as $control) {
        $catalog[(int) $control['id']] = $control;
    }

    foreach ($rows as &$row) {
        $cid = (int) ($row['control_id'] ?? 0);
        $row['control_owner_name'] = (string) ($catalog[$cid]['control_owner_name'] ?? '');
    }
    unset($row);

    return $rows;
}

/**
 * Planned CE preview per control (DB + Hybrid D maturity fallback) for UI.
 *
 * @return array<int, array<string, mixed>>
 */
function ce_ui_target_ce_preview_map(int $internal_risk_id): array
{
    if ($internal_risk_id <= 0) {
        return [];
    }

    if (!function_exists('ce_hybrid_resolve_controls_for_scoring')) {
        require_once realpath(__DIR__ . '/ce_hybrid_scoring.php');
    }

    $resolved = ce_hybrid_resolve_controls_for_scoring($internal_risk_id);
    $map = [];
    foreach ($resolved['planned'] as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $map[$cid] = $row;
        }
    }

    return $map;
}

function ce_ui_format_target_ce_preview(array $row): string
{
    $el = (float) ($row['effectiveness_likelihood'] ?? 0);
    $ei = (float) ($row['effectiveness_impact'] ?? 0);

    return ce_ui_format_percent($el) . ' / ' . ce_ui_format_percent($ei);
}

function ce_ui_format_percent(float $fraction): string
{
    return number_format($fraction * 100.0, 1) . '%';
}

/**
 * Build <option> list for qualitative CE level dropdown.
 */
function ce_ui_level_select_options(?int $selected = null): string
{
    global $escaper;

    $html = "<option value=''>" . $escaper->escapeHtml('—') . '</option>';
    foreach (ce_scale_get_definitions() as $level => $def) {
        $label = ce_scale_label_from_level((int) $level);
        $pct = round((float) $def['percent'] * 100.0, 0);
        $sel = ($selected !== null && (int) $selected === (int) $level) ? ' selected' : '';
        $text = $level . ' — ' . $label . ' (' . $pct . '%)';
        $tip = ce_scale_level_tooltip((int) $level);
        $html .= "<option value='" . (int) $level . "'" . $sel
            . " title='" . $escaper->escapeHtml($tip) . "'>"
            . $escaper->escapeHtml($text) . '</option>';
    }

    return $html;
}

/**
 * Badge for CE row provenance (maturity vs manual).
 */
function ce_ui_render_ce_source_badge(array $row): string
{
    global $escaper, $lang;

    if (!ce_autofill_has_source_columns()) {
        return '';
    }

    $source = (string) ($row['ce_source'] ?? '');
    if ($source === CE_SOURCE_INHERITED || $source === 'maturity' || ((int) ($row['inferred_from_maturity'] ?? 0) === 1 && $source !== CE_SOURCE_MANUAL && $source !== CE_SOURCE_MANUAL_PERCENT)) {
        $label = $lang['CESourceInherited'] ?? 'Inherited (design)';
        return ' <span class="badge bg-info ms-1">' . $escaper->escapeHtml($label) . '</span>';
    }
    if ($source === CE_SOURCE_MANUAL || $source === 'manual') {
        $label = $lang['CESourceManual'] ?? 'Manual';
        return ' <span class="badge bg-success ms-1">' . $escaper->escapeHtml($label) . '</span>';
    }
    if ($source === CE_SOURCE_MAPPED_FROM_LEVEL) {
        $label = $lang['CESourceMappedFromLevel'] ?? 'From level';
        return ' <span class="badge bg-primary ms-1">' . $escaper->escapeHtml($label) . '</span>';
    }
    if ($source === CE_SOURCE_MANUAL_PERCENT || $source === 'manual') {
        $label = $lang['CESourceManualPercent'] ?? 'Manual %';
        return ' <span class="badge bg-success ms-1">' . $escaper->escapeHtml($label) . '</span>';
    }
    if ($source === CE_SOURCE_CALCULATED) {
        $label = $lang['CESourceCalculated'] ?? 'Calculated';
        return ' <span class="badge bg-secondary ms-1">' . $escaper->escapeHtml($label) . '</span>';
    }

    return '';
}

/**
 * Highlight when reconciled values were adjusted from a mismatched dual input.
 */
function ce_ui_render_deviation_badge(bool $was_deviant, int $level): string
{
    global $escaper, $lang;

    if (!$was_deviant) {
        return '';
    }

    $tip = ce_scale_level_tooltip($level);
    $title = ($lang['CEDeviationBadgeTitle'] ?? 'Adjusted to match scale')
        . ($tip !== '' ? ' — ' . $tip : '');

    return ' <span class="badge bg-warning text-dark ms-1" title="' . $escaper->escapeHtml($title) . '">'
        . $escaper->escapeHtml($lang['CEDeviationBadge'] ?? 'Adjusted')
        . '</span>';
}

/**
 * Governance severity badge (OK / warning / approval).
 *
 * @param array<string, mixed> $assess from ce_governance_assess_raw_input()
 */
function ce_ui_render_governance_badge(array $assess): string
{
    global $escaper, $lang;

    if (!ce_governance_is_enabled()) {
        return '';
    }

    $severity = (string) ($assess['severity'] ?? CE_GOV_SEVERITY_OK);
    $dev = (float) ($assess['deviation'] ?? 0);
    $dev_pct = number_format($dev * 100.0, 1);
    $std_pct = number_format(((float) ($assess['standard_percent'] ?? 0)) * 100.0, 1);
    $title = sprintf(
        $lang['CEGovBadgeTitle'] ?? 'Deviation %s%% from standard %s%% (level %s)',
        $dev_pct,
        $std_pct,
        (string) ($assess['level'] ?? '')
    );

    if ($severity === CE_GOV_SEVERITY_OK) {
        return ' <span class="badge bg-success ms-1" title="' . $escaper->escapeHtml($title) . '">'
            . $escaper->escapeHtml($lang['CEGovBadgeOk'] ?? 'OK')
            . '</span>';
    }
    if ($severity === CE_GOV_SEVERITY_WARNING) {
        return ' <span class="badge bg-warning text-dark ms-1" title="' . $escaper->escapeHtml($title) . '">'
            . $escaper->escapeHtml($lang['CEGovBadgeWarning'] ?? 'Warning')
            . '</span>';
    }

    return ' <span class="badge bg-danger ms-1" title="' . $escaper->escapeHtml($title) . '">'
        . $escaper->escapeHtml($lang['CEGovBadgeApproval'] ?? 'Approval')
        . '</span>';
}

/** @return list<string> */
function ce_ui_get_governance_errors(): array
{
    return $GLOBALS['ce_ui_governance_errors'] ?? [];
}

/** @param list<string> $errors */
function ce_ui_set_governance_errors(array $errors): void
{
    $GLOBALS['ce_ui_governance_errors'] = $errors;
}

/**
 * Badge when stored CE_current diverges from catalog maturity beyond threshold.
 *
 * @param array<string, mixed>|null $drift_item
 */
function ce_ui_render_drift_badge(?array $drift_item): string
{
    global $escaper, $lang;

    if ($drift_item === null || empty($drift_item)) {
        return '';
    }

    $max_drift = (float) ($drift_item['max_drift'] ?? 0);
    $pct = number_format($max_drift * 100.0, 1);
    $title = sprintf(
        $lang['CEDriftBadgeTitle'] ?? 'CE differs from catalog maturity by up to %s%%',
        $pct
    );

    return ' <span class="badge bg-warning text-dark ms-1" title="' . $escaper->escapeHtml($title) . '">'
        . $escaper->escapeHtml($lang['CEDriftBadge'] ?? 'Drift')
        . '</span>';
}

/**
 * Badges when operating CE exceeds DE or gap is large.
 *
 * @param array<string, mixed> $assess from ce_de_ce_row_assessment()
 */
function ce_ui_render_de_ce_badges(array $assess): string
{
    global $escaper, $lang;

    if (!ce_de_ce_relationship_enabled()) {
        return '';
    }

    $html = '';
    if (!empty($assess['exceeds_l']) || !empty($assess['exceeds_i'])) {
        $title = $lang['CEDeExceedsDesignWarning']
            ?? 'Operating effectiveness exceeds design effectiveness';
        $html .= ' <span class="badge bg-warning text-dark ms-1" title="' . $escaper->escapeHtml($title) . '">'
            . $escaper->escapeHtml($lang['CEDeExceedsDesignShort'] ?? 'CE &gt; DE') . '</span>';
    }
    if (!empty($assess['large_gap_l']) || !empty($assess['large_gap_i'])) {
        $title = $lang['CEDeLargeGapWarning']
            ?? 'Large gap between design and operating effectiveness';
        $html .= ' <span class="badge bg-info text-dark ms-1" title="' . $escaper->escapeHtml($title) . '">'
            . $escaper->escapeHtml($lang['CEDeLargeGapShort'] ?? 'Gap') . '</span>';
    }

    return $html;
}

/**
 * Summary alert for maturity drift on current CE rows.
 */
function display_ce_drift_warning_panel(int $internal_risk_id): void
{
    global $escaper, $lang;

    if ($internal_risk_id <= 0) {
        return;
    }

    if (!file_exists(realpath(__DIR__ . '/ce_drift.php'))) {
        return;
    }

    require_once realpath(__DIR__ . '/ce_drift.php');

    $report = ce_detect_maturity_drift($internal_risk_id);
    if (empty($report['has_drift'])) {
        return;
    }

    $threshold_pct = number_format(((float) ($report['threshold'] ?? 0.15)) * 100.0, 0);
    $intro = sprintf(
        $lang['CEDriftPanelIntro'] ?? 'The following controls have current CE that differs from catalog maturity by more than %s%%:',
        $threshold_pct
    );

    echo "
                                <div class='alert alert-warning mb-2 ce-drift-panel'>
                                    <strong>" . $escaper->escapeHtml($lang['CEDriftPanelTitle'] ?? 'Maturity drift detected') . "</strong>
                                    <p class='mb-1 small'>" . $escaper->escapeHtml($intro) . "</p>
                                    <ul class='mb-0 small'>
    ";

    foreach ($report['items'] as $item) {
        $label = trim((string) ($item['control_number'] ?? '') . ' ' . (string) ($item['control_name'] ?? ''));
        if ($label === '') {
            $label = '#' . (int) ($item['control_id'] ?? 0);
        }
        $actual = ce_ui_format_percent((float) ($item['actual_el'] ?? 0)) . ' / ' . ce_ui_format_percent((float) ($item['actual_ei'] ?? 0));
        $expected = ce_ui_format_percent((float) ($item['expected_el'] ?? 0)) . ' / ' . ce_ui_format_percent((float) ($item['expected_ei'] ?? 0));
        $reason_key = (string) ($item['reason'] ?? '');
        $reason = ($reason_key === 'manual_vs_maturity')
            ? ($lang['CEDriftReasonManual'] ?? 'Manual CE override')
            : ($lang['CEDriftReasonStale'] ?? 'Catalog maturity changed since CE was saved');

        echo "
                                        <li>" . $escaper->escapeHtml($label) . " — "
            . $escaper->escapeHtml($actual) . " vs " . $escaper->escapeHtml($expected)
            . " <span class='text-muted'>(" . $escaper->escapeHtml($reason) . ")</span></li>
        ";
    }

    echo "
                                    </ul>
                                </div>
    ";
}

/**
 * Drop a legacy manual Target L/I override when manual writes are disabled.
 *
 * Phase 4 scoring already ignores the flag in that state; clearing it keeps
 * persisted Target Risk and the UI in sync with planned CE values.
 */
function ce_clear_manual_target_override_if_disabled(int $internal_risk_id): void
{
    if ($internal_risk_id <= 0) {
        return;
    }
    if (!function_exists('ce_manual_target_li_writes_disabled')) {
        require_once __DIR__ . '/ce_manual_target_to_ce.php';
    }
    if (!ce_manual_target_li_writes_disabled()) {
        return;
    }

    ce_clear_manual_override($internal_risk_id, 'target');
}

function ce_clear_manual_override(int $internal_risk_id, string $which = 'both'): void
{
    $sets = [];
    if ($which === 'both' || $which === 'current') {
        if (field_exists_in_table('manual_override_current', 'risk_scoring')) {
            $sets[] = 'manual_override_current = 0';
        }
    }
    if ($which === 'both' || $which === 'target') {
        if (field_exists_in_table('manual_override_target', 'risk_scoring')) {
            $sets[] = 'manual_override_target = 0';
        }
    }
    if (!$sets) {
        return;
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE risk_scoring SET ' . implode(', ', $sets) . ' WHERE id = :id');
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

/**
 * Extract percent values from POST row (canonical field names only).
 *
 * @param array<string, mixed> $values
 * @return array{el: float, ei: float}
 */
/**
 * @param array<string, mixed> $values
 * @return array<string, mixed>|null null when governance validation fails
 */
function ce_ui_parse_post_row_values(array $values, int $internal_risk_id = 0): ?array
{
    if (!function_exists('normalizeCeInput')) {
        require_once realpath(__DIR__ . '/ce_likelihood_impact.php');
    }

    $normalized = normalizeCeInput($values);
    if ($normalized['current'] !== null) {
        if (!isset($values['effectiveness_likelihood']) || $values['effectiveness_likelihood'] === '') {
            $values['effectiveness_likelihood'] = $normalized['current']['ce_likelihood'];
        }
        if (!isset($values['effectiveness_impact']) || $values['effectiveness_impact'] === '') {
            $values['effectiveness_impact'] = $normalized['current']['ce_impact'];
        }
    }

    $gov_l = ce_governance_validate_dimension_input($values, 'likelihood', $internal_risk_id);
    $gov_i = ce_governance_validate_dimension_input($values, 'impact', $internal_risk_id);
    if (!$gov_l['valid'] || !$gov_i['valid']) {
        $errors = array_merge(
            ce_governance_format_errors($gov_l['errors'], $GLOBALS['lang']['ControlEffectivenessLikelihood'] ?? 'L'),
            ce_governance_format_errors($gov_i['errors'], $GLOBALS['lang']['ControlEffectivenessImpact'] ?? 'I')
        );
        $existing = ce_ui_get_governance_errors();
        ce_ui_set_governance_errors(array_merge($existing, $errors));

        return null;
    }

    $norm_l = ce_scale_reconcile_dimension_input($values, 'likelihood');
    $norm_i = ce_scale_reconcile_dimension_input($values, 'impact');

    return [
        'el' => $norm_l['percent'],
        'ei' => $norm_i['percent'],
        'ce_level_l' => $norm_l['level'],
        'ce_level_i' => $norm_i['level'],
        'ce_source_l' => $norm_l['source'],
        'ce_source_i' => $norm_i['source'],
        'ce_source' => ce_scale_summarize_row_source($norm_l['source'], $norm_i['source']),
        'was_deviant_l' => $norm_l['was_deviant'],
        'was_deviant_i' => $norm_i['was_deviant'],
        'requires_justification_l' => $norm_l['requires_justification'] || $gov_l['needs_justification'],
        'requires_justification_i' => $norm_i['requires_justification'] || $gov_i['needs_justification'],
        'ce_justification_l' => $norm_l['justification'],
        'ce_justification_i' => $norm_i['justification'],
        'ce_deviation_l' => (float) ($gov_l['assess']['deviation'] ?? 0),
        'ce_deviation_i' => (float) ($gov_i['assess']['deviation'] ?? 0),
        'ce_governance_l' => (string) ($gov_l['assess']['severity'] ?? CE_GOV_SEVERITY_OK),
        'ce_governance_i' => (string) ($gov_i['assess']['severity'] ?? CE_GOV_SEVERITY_OK),
        'gov_assess_l' => $gov_l['assess'],
        'gov_assess_i' => $gov_i['assess'],
    ];
}

/**
 * Save per-control CE from ce_current or ce_planned POST groups.
 *
 * @param array<string, mixed> $postGroup
 */
function ce_ui_save_from_post(int $internal_risk_id, array $postGroup, string $status): bool
{
    if ($internal_risk_id <= 0 || !ce_ui_is_active()) {
        return false;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    if ($status === 'planned') {
        if (!function_exists('ce_target_ce_proposal_block_direct_writes')) {
            require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');
        }
        if (ce_target_ce_proposal_block_direct_writes()) {
            return false;
        }
    }

    if (!function_exists('ce_change_control_with_context')) {
        require_once realpath(__DIR__ . '/ce_change_control.php');
    }

    return ce_change_control_with_context([
        'risk_id' => $internal_risk_id,
        'source' => defined('CE_CHANGE_SOURCE_UI') ? CE_CHANGE_SOURCE_UI : 'ui',
        'context' => ($status === 'planned') ? 'target' : 'current',
        'user_id' => (int) ($_SESSION['uid'] ?? 0),
    ], static function () use ($internal_risk_id, $postGroup, $status): bool {
        return ce_ui_save_from_post_inner($internal_risk_id, $postGroup, $status);
    });
}

/**
 * @internal Wrapped by ce_change_control_with_context in ce_ui_save_from_post.
 */
function ce_ui_save_from_post_inner(int $internal_risk_id, array $postGroup, string $status): bool
{
    $status = ($status === 'planned') ? 'planned' : 'current';
    if ($status === 'current') {
        if (!function_exists('ce_control_lifecycle_block_current_mutation')) {
            require_once realpath(__DIR__ . '/ce_control_lifecycle.php');
        }
        if (ce_control_lifecycle_block_current_mutation($internal_risk_id) !== null) {
            return false;
        }
    }
    $saved_control_ids = [];
    $seen_control_ids = [];

    foreach ($postGroup as $control_id_raw => $values) {
        if (!is_array($values)) {
            continue;
        }
        $control_id = (int) $control_id_raw;
        if ($control_id <= 0) {
            continue;
        }

        $parsed = ce_ui_parse_post_row_values($values, $internal_risk_id);
        if ($parsed === null) {
            continue;
        }

        $de_check = ce_de_ce_validate_row($control_id, (float) $parsed['el'], (float) $parsed['ei'], $status, $values);
        if (!empty($de_check['warnings']) && function_exists('set_alert')) {
            foreach ($de_check['warnings'] as $warn) {
                set_alert(true, 'warning', $warn);
            }
        }
        if (!empty($de_check['requires_de_justification_l']) && empty($de_check['has_de_justification_l'])) {
            $existing = ce_ui_get_governance_errors();
            ce_ui_set_governance_errors(array_merge(
                $existing,
                ce_governance_format_errors(
                    ['justification_required'],
                    ($GLOBALS['lang']['CEDeExceedsDesignLikelihood'] ?? 'CE > DE (Likelihood)')
                )
            ));
            continue;
        }
        if (!empty($de_check['requires_de_justification_i']) && empty($de_check['has_de_justification_i'])) {
            $existing = ce_ui_get_governance_errors();
            ce_ui_set_governance_errors(array_merge(
                $existing,
                ce_governance_format_errors(
                    ['justification_required'],
                    ($GLOBALS['lang']['CEDeExceedsDesignImpact'] ?? 'CE > DE (Impact)')
                )
            ));
            continue;
        }

        if (!empty($parsed['requires_justification_l']) && ($parsed['ce_justification_l'] ?? '') === '') {
            $existing = ce_ui_get_governance_errors();
            ce_ui_set_governance_errors(array_merge(
                $existing,
                ce_governance_format_errors(['justification_required'], $GLOBALS['lang']['ControlEffectivenessLikelihood'] ?? 'L')
            ));
            continue;
        }
        if (!empty($parsed['requires_justification_i']) && ($parsed['ce_justification_i'] ?? '') === '') {
            $existing = ce_ui_get_governance_errors();
            ce_ui_set_governance_errors(array_merge(
                $existing,
                ce_governance_format_errors(['justification_required'], $GLOBALS['lang']['ControlEffectivenessImpact'] ?? 'I')
            ));
            continue;
        }

        $old_row = ce_governance_fetch_existing_row($internal_risk_id, $control_id, $status);

        if (!ce_upsert_control_effectiveness(
            $internal_risk_id,
            $control_id,
            $parsed['el'],
            $parsed['ei'],
            $status,
            $seen_control_ids,
            $parsed['ce_level_l'] ?? null,
            $parsed['ce_level_i'] ?? null,
            $parsed['ce_source'] ?? null,
            $parsed['ce_source_l'] ?? null,
            $parsed['ce_source_i'] ?? null,
            $parsed['ce_justification_l'] ?? null,
            $parsed['ce_justification_i'] ?? null,
            $parsed['ce_deviation_l'] ?? null,
            $parsed['ce_deviation_i'] ?? null,
            $parsed['ce_governance_l'] ?? null,
            $parsed['ce_governance_i'] ?? null
        )) {
            continue;
        }

        $just = trim((string) (($parsed['ce_justification_l'] ?? '') . ' ' . ($parsed['ce_justification_i'] ?? '')));
        ce_governance_audit_log(
            $internal_risk_id,
            $control_id,
            $status,
            'likelihood',
            $old_row,
            (float) $parsed['el'],
            (int) $parsed['ce_level_l'],
            (array) ($parsed['gov_assess_l'] ?? []),
            (array) ($parsed['gov_assess_i'] ?? []),
            $just
        );
        ce_governance_audit_log(
            $internal_risk_id,
            $control_id,
            $status,
            'impact',
            $old_row,
            (float) $parsed['ei'],
            (int) $parsed['ce_level_i'],
            (array) ($parsed['gov_assess_l'] ?? []),
            (array) ($parsed['gov_assess_i'] ?? []),
            $just
        );

        if (ce_de_ce_relationship_enabled()) {
            $assess = $de_check['assessment'] ?? ce_de_ce_row_assessment([
                'control_id' => $control_id,
                'effectiveness_likelihood' => $parsed['el'],
                'effectiveness_impact' => $parsed['ei'],
            ], $status);
            $de_just = trim((string) ($values['ce_de_justification_l'] ?? '') . ' ' . ($values['ce_de_justification_i'] ?? ''));
            if ($de_just === '') {
                $de_just = $just;
            }
            ce_de_ce_audit_log(
                $internal_risk_id,
                $control_id,
                $status,
                'likelihood',
                (float) $assess['de'],
                (float) $assess['ce_l'],
                (float) $assess['effective_l'],
                $de_just
            );
            ce_de_ce_audit_log(
                $internal_risk_id,
                $control_id,
                $status,
                'impact',
                (float) $assess['de'],
                (float) $assess['ce_i'],
                (float) $assess['effective_i'],
                $de_just
            );
        }

        $saved_control_ids[] = $control_id;
    }

    ce_ui_prune_controls($internal_risk_id, $saved_control_ids, $status);

    if ($saved_control_ids !== []) {
        ce_autofill_mark_manual($internal_risk_id, $saved_control_ids, $status);
    }

    if ($status === 'planned') {
        ce_clear_manual_override($internal_risk_id, 'target');
    } else {
        ce_clear_manual_override($internal_risk_id, 'current');
    }

    // Recompute even when rows were pruned with no new upserts (e.g. cleared CE values).
    return true;
}

/**
 * @param int[] $keep_control_ids
 */
function ce_ui_prune_controls(int $internal_risk_id, array $keep_control_ids, string $status): void
{
    $status = ($status === 'planned') ? 'planned' : 'current';

    if (!function_exists('ce_change_control_fetch_prune_victims')) {
        require_once realpath(__DIR__ . '/ce_change_control.php');
    }
    if (function_exists('ce_change_control_fetch_prune_victims') && function_exists('ce_change_control_log_removals')) {
        $victims = ce_change_control_fetch_prune_victims($internal_risk_id, $keep_control_ids, $status);
        $ctx = function_exists('ce_change_control_active_context') ? ce_change_control_active_context() : [];
        ce_change_control_log_removals($victims, array_merge([
            'risk_id' => $internal_risk_id,
            'context' => function_exists('ce_change_control_status_context')
                ? ce_change_control_status_context($status)
                : ($status === 'planned' ? 'target' : 'current'),
            'source' => defined('CE_CHANGE_SOURCE_SYNC') ? CE_CHANGE_SOURCE_SYNC : 'sync',
            'user_id' => (int) ($_SESSION['uid'] ?? 0),
        ], $ctx));

        if ($victims !== [] && function_exists('get_display_risk_id') && function_exists('ce_event_emit_control_deleted')) {
            require_once realpath(__DIR__ . '/ce_event_dispatcher.php');
            $display_id = (int) get_display_risk_id($internal_risk_id);
            if ($display_id > 0) {
                foreach ($victims as $victim) {
                    $control_id = (int) ($victim['control_id'] ?? 0);
                    if ($control_id <= 0) {
                        continue;
                    }
                    ce_event_emit_control_deleted(
                        $display_id,
                        $control_id,
                        (float) ($victim['effectiveness_likelihood'] ?? 0),
                        (float) ($victim['effectiveness_impact'] ?? 0),
                        $status
                    );
                }
            }
        }
    }

    $db = db_open();
    $cm_guard_sql = (function_exists('field_exists_in_table') && field_exists_in_table('cm_risk_control_assessment_id', 'risk_control_effectiveness'))
        ? ' AND cm_risk_control_assessment_id IS NULL'
        : '';

    if (count($keep_control_ids) === 0) {
        $stmt = $db->prepare('DELETE FROM risk_control_effectiveness WHERE risk_id = :risk_id AND status = :status AND control_id IS NOT NULL' . $cm_guard_sql);
        $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
        $stmt->execute();
        db_close($db);
        if (!function_exists('ce_risk_batch_invalidate_control_effectiveness')) {
            require_once realpath(__DIR__ . '/ce_risk_data_batch.php');
        }
        if (function_exists('ce_risk_batch_invalidate_control_effectiveness')) {
            ce_risk_batch_invalidate_control_effectiveness($internal_risk_id);
        }

        return;
    }

    $placeholders = implode(',', array_fill(0, count($keep_control_ids), '?'));
    $sql = "DELETE FROM risk_control_effectiveness WHERE risk_id = ? AND status = ? AND control_id IS NOT NULL{$cm_guard_sql} AND control_id NOT IN ({$placeholders})";
    $stmt = $db->prepare($sql);
    $bind = array_merge([$internal_risk_id, $status], array_map('intval', $keep_control_ids));
    $stmt->execute($bind);
    db_close($db);
    if (!function_exists('ce_risk_batch_invalidate_control_effectiveness')) {
        require_once realpath(__DIR__ . '/ce_risk_data_batch.php');
    }
    if (function_exists('ce_risk_batch_invalidate_control_effectiveness')) {
        ce_risk_batch_invalidate_control_effectiveness($internal_risk_id);
    }
}

/**
 * Mitigation control linkage does NOT create CE rows (audit: only explicit user input).
 *
 * @param int[] $control_ids
 */
function ce_ui_sync_mitigation_controls(int $internal_risk_id, array $control_ids): void
{
    if ($internal_risk_id <= 0 || $control_ids === []) {
        return;
    }

    foreach ($control_ids as $control_id) {
        $control_id = (int) $control_id;
        if ($control_id <= 0) {
            continue;
        }
        ensure_ce_exists($internal_risk_id, $control_id, 'current');
    }
}

/**
 * Raw CE rows from DB for a status (source of truth for UI aggregation).
 *
 * @return array<int, array<string, mixed>>
 */
function ce_ui_db_control_rows(int $internal_risk_id, string $status): array
{
    $loaded = ce_load_control_effectiveness($internal_risk_id);
    $status = ($status === 'planned') ? 'planned' : 'current';

    return $status === 'planned' ? $loaded['planned'] : $loaded['current'];
}

/**
 * Shows aggregated CE totals recomputed from DB control rows only (never from audit cache).
 */
function display_ce_computed_summary(int $internal_risk_id, string $status): void
{
    global $escaper, $lang;

    if (!ce_ui_is_active() || $internal_risk_id <= 0) {
        return;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    $rows = ce_ui_db_control_rows($internal_risk_id, $status);
    $count = count($rows);

    if ($count === 0) {
        $message = $lang['CENoEffectivenessRiskUnchanged']
            ?? 'No control effectiveness defined → risk unchanged.';
        echo "<p class='text-muted small mb-2 ce-computed-summary'>" . $escaper->escapeHtml($message) . "</p>";

        return;
    }

    if (!function_exists('ce_build_aggregation_breakdown')) {
        require_once realpath(__DIR__ . '/ce_aggregation.php');
    }
    $rows = ce_aggregation_enrich_control_groups($rows);

    $break_l = ce_build_aggregation_breakdown($rows, 'likelihood');
    $break_i = ce_build_aggregation_breakdown($rows, 'impact');

    if (ce_de_ce_relationship_enabled()) {
        $formula = ce_de_ce_strict_mode()
            ? ($lang['CEDeCeFormulaStrict'] ?? 'Per control: effective = MIN(DE, CE); risk uses aggregated effective CE.')
            : ($lang['CEDeCeFormula'] ?? 'Per control: effective = DE × CE; risk = inherent × (1 − effective_CE_total).');
        if ($break_l['mode'] === 'grouped') {
            $formula .= ' ' . ($lang['CEAggregationFormulaGrouped'] ?? 'Groups: Σ(CE_group × weight).');
        } else {
            $formula .= ' ' . ($lang['CEAggregationFormulaSimple'] ?? 'Combine: 1−Π(1−effective_i).');
        }
    } else {
        $formula = $break_l['mode'] === 'grouped'
            ? ($lang['CEAggregationFormulaGrouped'] ?? 'Grouped: CE_group = 1−Π(1−CE_i); total = Σ(group CE × weight).')
            : ($lang['CEAggregationFormulaSimple'] ?? 'Combined: CE_total = 1−Π(1−CE_i).');
    }
    $template = $lang['CEComputedFromControls']
        ?? 'Computed from %d control(s): CE (Likelihood) = %s, CE (Impact) = %s.';
    $message = sprintf($template, $count, ce_ui_format_percent($break_l['total']), ce_ui_format_percent($break_i['total']));

    echo "<p class='text-muted small mb-1 ce-computed-summary'>" . $escaper->escapeHtml($message) . "</p>";
    echo "<p class='text-muted small mb-2 ce-computed-formula'><em>" . $escaper->escapeHtml($formula) . "</em></p>";

    display_ce_aggregation_breakdown($break_l, $break_i);
}

/**
 * Individual, group, and total CE breakdown (Likelihood + Impact).
 *
 * @param array<string, mixed> $break_l
 * @param array<string, mixed> $break_i
 */
function display_ce_aggregation_breakdown(array $break_l, array $break_i): void
{
    global $escaper, $lang;

    if (empty($break_l['individual'])) {
        return;
    }

    $dim_l = $lang['ControlEffectivenessLikelihood'] ?? 'Likelihood';
    $dim_i = $lang['ControlEffectivenessImpact'] ?? 'Impact';
    $ind_title = $lang['CEAggregationIndividual'] ?? 'Individual CE';
    $grp_title = $lang['CEAggregationGroups'] ?? 'Group CE';
    $total_title = $lang['CEAggregationTotal'] ?? 'Total CE';
    $control_col = $lang['Control'] ?? 'Control';
    $group_col = $lang['CEControlGroup'] ?? 'Group';
    $weight_col = $lang['CEControlGroupWeight'] ?? 'Weight';
    $contrib_col = $lang['CEAggregationContribution'] ?? 'Contribution';

    echo "<div class='ce-aggregation-breakdown small mb-3'>";
    $show_de = function_exists('ce_risk_mode_uses_de') && ce_risk_mode_uses_de();
    $de_col = $lang['CEDesignDE'] ?? 'DE';
    $op_col = $lang['CEOperatingCE'] ?? 'CE (operating)';
    $eff_col = $lang['CEEffectiveCE'] ?? 'Effective CE';

    echo "<div class='fw-semibold mb-1'>" . $escaper->escapeHtml($ind_title) . "</div>";
    echo "<div class='table-responsive mb-2'><table class='table table-bordered table-sm mb-0'>";
    echo "<thead><tr><th>" . $escaper->escapeHtml($control_col) . "</th><th>" . $escaper->escapeHtml($group_col) . "</th>";
    if ($show_de) {
        echo "<th class='text-center'>" . $escaper->escapeHtml($de_col) . "</th>";
    }
    echo "<th class='text-center'>" . $escaper->escapeHtml($op_col) . " (" . $escaper->escapeHtml($dim_l) . ")</th>";
    echo "<th class='text-center'>" . $escaper->escapeHtml($op_col) . " (" . $escaper->escapeHtml($dim_i) . ")</th>";
    if ($show_de) {
        echo "<th class='text-center'>" . $escaper->escapeHtml($eff_col) . " (" . $escaper->escapeHtml($dim_l) . ")</th>";
        echo "<th class='text-center'>" . $escaper->escapeHtml($eff_col) . " (" . $escaper->escapeHtml($dim_i) . ")</th>";
    }
    echo "</tr></thead><tbody>";

    $by_id_i = [];
    foreach ($break_i['individual'] as $row) {
        $by_id_i[(int) $row['control_id']] = $row;
    }
    foreach ($break_l['individual'] as $row) {
        $cid = (int) $row['control_id'];
        $grp = $row['group'] ?? '';
        $grp_label = $grp !== '' && $grp !== null ? (string) $grp : ($lang['CEAggregationUngrouped'] ?? '—');
        $ce_i_row = $by_id_i[$cid] ?? null;
        $ce_i = $ce_i_row ? (float) ($ce_i_row['operating_ce'] ?? $ce_i_row['ce']) : 0.0;
        $op_l = (float) ($row['operating_ce'] ?? $row['ce']);
        $de_val = (float) ($row['design_de'] ?? 0);
        $eff_l = (float) ($row['effective_ce'] ?? $row['ce']);
        $eff_i = $ce_i_row ? (float) ($ce_i_row['effective_ce'] ?? $ce_i_row['ce']) : 0.0;
        echo "<tr><td>" . $escaper->escapeHtml($row['label']) . "</td><td>" . $escaper->escapeHtml($grp_label) . "</td>";
        if ($show_de) {
            echo "<td class='text-center'>" . $escaper->escapeHtml(ce_ui_format_percent($de_val)) . "</td>";
        }
        echo "<td class='text-center'>" . $escaper->escapeHtml(ce_ui_format_percent($op_l)) . "</td>";
        echo "<td class='text-center'>" . $escaper->escapeHtml(ce_ui_format_percent($ce_i)) . "</td>";
        if ($show_de) {
            echo "<td class='text-center'><strong>" . $escaper->escapeHtml(ce_ui_format_percent($eff_l)) . "</strong></td>";
            echo "<td class='text-center'><strong>" . $escaper->escapeHtml(ce_ui_format_percent($eff_i)) . "</strong></td>";
        }
        echo "</tr>";
    }
    echo "</tbody></table></div>";

    if ($break_l['mode'] === 'grouped' && !empty($break_l['groups'])) {
        echo "<div class='fw-semibold mb-1'>" . $escaper->escapeHtml($grp_title) . "</div>";
        echo "<div class='table-responsive mb-2'><table class='table table-bordered table-sm mb-0'>";
        echo "<thead><tr><th>" . $escaper->escapeHtml($group_col) . "</th><th class='text-center'>" . $escaper->escapeHtml($dim_l) . "</th>";
        echo "<th class='text-center'>" . $escaper->escapeHtml($dim_i) . "</th><th class='text-center'>" . $escaper->escapeHtml($weight_col) . "</th>";
        echo "<th class='text-center'>" . $escaper->escapeHtml($contrib_col) . " (" . $escaper->escapeHtml($dim_l) . ")</th></tr></thead><tbody>";

        $groups_i = [];
        foreach ($break_i['groups'] as $g) {
            $groups_i[$g['key']] = $g;
        }
        foreach ($break_l['groups'] as $g) {
            $gi = $groups_i[$g['key']] ?? null;
            echo "<tr><td>" . $escaper->escapeHtml($g['label']) . " <span class='text-muted'>(" . (int) $g['control_count'] . ")</span></td>";
            echo "<td class='text-center'>" . $escaper->escapeHtml(ce_ui_format_percent((float) $g['ce'])) . "</td>";
            echo "<td class='text-center'>" . $escaper->escapeHtml($gi ? ce_ui_format_percent((float) $gi['ce']) : '—') . "</td>";
            echo "<td class='text-center'>" . $escaper->escapeHtml(number_format((float) $g['weight'] * 100.0, 1) . '%') . "</td>";
            echo "<td class='text-center'>" . $escaper->escapeHtml(ce_ui_format_percent((float) $g['weighted'])) . "</td></tr>";
        }
        echo "</tbody></table></div>";
    }

    echo "<div class='fw-semibold mb-1'>" . $escaper->escapeHtml($total_title) . "</div>";
    echo "<p class='mb-0'>" . $escaper->escapeHtml($dim_l) . ": <strong>" . $escaper->escapeHtml(ce_ui_format_percent((float) $break_l['total'])) . "</strong>";
    echo " · " . $escaper->escapeHtml($dim_i) . ": <strong>" . $escaper->escapeHtml(ce_ui_format_percent((float) $break_i['total'])) . "</strong></p>";
    echo "</div>";
}

/**
 * Compact accordion styling aligned with Mitigation Controls table (view mode).
 */
function ce_controls_section_compact_styles(string $section_id, string $mode): string
{
    return "
        <style>
            #{$section_id} {
                font-size: 13px;
            }
            #{$section_id} .accordion-button {
                font-size: 13px;
            }
            #{$section_id} td,
            #{$section_id} th {
                padding-top: 0.2rem;
                padding-bottom: 0.2rem;
                line-height: 1;
                font-size: 13px;
            }
            #{$section_id} .ce-computed-summary,
            #{$section_id} .text-muted.small {
                font-size: 13px;
                line-height: 1.3;
            }
            #{$section_id} .alert {
                padding: 0.35rem 0.5rem;
                margin-bottom: 0.35rem;
                font-size: 13px;
            }
            #{$section_id} .accordion-body {
                padding: 0.35rem;
                font-size: 13px;
            }
            #{$section_id} .form-control,
            #{$section_id} input,
            #{$section_id} select,
            #{$section_id} textarea {
                font-size: 13px;
                line-height: 1;
            }
            #{$section_id} tr.ce-de-exceeds td {
                background-color: rgba(255, 193, 7, 0.15);
            }
            #{$section_id} tr.ce-de-large-gap td {
                background-color: rgba(13, 202, 240, 0.12);
            }
            #{$section_id} .ce-controls-section[data-ce-status='planned'] .ce-pct-level-row {
                display: flex;
                align-items: stretch;
                gap: 0.25rem;
                width: 100%;
            }
            #{$section_id} .ce-controls-section[data-ce-status='planned'] .ce-pct-level-row .ce-pct-input {
                flex: 0 0 20%;
                max-width: 20%;
                min-width: 0;
                margin-bottom: 0 !important;
            }
            #{$section_id} .ce-controls-section[data-ce-status='planned'] .ce-pct-level-row .ce-level-select {
                flex: 0 0 80%;
                max-width: 80%;
                min-width: 0;
            }
            #{$section_id} .ce-controls-section[data-ce-status='planned'] .ce-controls-table th.ce-target-ce-col,
            #{$section_id} .ce-controls-section[data-ce-status='planned'] .ce-controls-table td.ce-target-ce-col {
                width: 224px;
                min-width: 224px;
                max-width: 224px;
            }
        </style>
    ";
}

/**
 * Per-control CE table (only input source for CE data).
 *
 * @param string $mode view|edit
 */
function display_control_effectiveness_section($risk_display_id, $mitigation_controls, $mitigation_id, string $status, string $mode = 'view'): void
{
    global $escaper, $lang;

    if (!ce_ui_is_active()) {
        return;
    }

    $internal_id = get_internal_risk_id($risk_display_id);
    if ($internal_id <= 0) {
        return;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    $rows = ce_ui_merged_control_rows($internal_id, $mitigation_controls, $status, (int) $mitigation_id);
    $show_owner_col = ($status === 'planned');
    if ($show_owner_col) {
        $rows = ce_ui_enrich_control_owner_names($rows);
    }
    $db_row_count = count(ce_ui_db_control_rows($internal_id, $status));
    $post_prefix = ($status === 'planned') ? 'ce_planned' : 'ce_current';

    $section_title = ($status === 'planned')
        ? ($lang['PlannedControlEffectiveness'] ?? 'Planned control effectiveness')
        : ($lang['CurrentControlEffectiveness'] ?? 'Current control effectiveness');

    $show_design = ce_design_model_enabled();
    $show_de_ce = ce_risk_mode_uses_de() && ce_de_ce_relationship_enabled();
    $design_col = $lang['CEDesignDE'] ?? ($lang['CEDesignCE'] ?? 'Design (DE)');
    $effective_l_col = $lang['CEEffectiveLikelihood'] ?? 'Effective CE (L)';
    $effective_i_col = $lang['CEEffectiveImpact'] ?? 'Effective CE (I)';
    $el_col = $status === 'planned'
        ? ($lang['CETargetCELikelihood'] ?? 'Target CE (Likelihood) %')
        : ($lang['CEOperatingCELikelihood'] ?? 'Current CE (Likelihood) %');
    $ei_col = $status === 'planned'
        ? ($lang['CETargetCEImpact'] ?? 'Target CE (Impact) %')
        : ($lang['CEOperatingCEImpact'] ?? 'Current CE (Impact) %');
    $level_col = $lang['CEQualitativeLevel'] ?? 'Level';
    $control_col = $lang['Control'] ?? 'Control';
    $owner_col = $lang['ControlOwner'] ?? 'Control Owner';
    $ce_axis_col_class = $status === 'planned' ? ' ce-target-ce-col' : '';
    $ce_axis_col_min_width = $status === 'planned' ? '224px' : '140px';

    $no_controls_message = $lang['NoMitigationControlsForCE']
        ?? 'Add mitigation controls on the Mitigation tab to enter control effectiveness values.';

    $section_key = uniqid((string) rand());
    $section_id = 'ce-controls-section-wrap-' . $section_key;
    $accordion_body_id = $section_id . '-accordion-body';
    $drift_map = [];
    $defer_planned_extras = ($status === 'planned');
    $editor_collapsed = ($status === 'planned');
    $accordion_btn_class = $editor_collapsed ? 'accordion-button collapsed risk-flow-editor-toggle' : 'accordion-button';
    $accordion_body_class = $editor_collapsed ? 'accordion-collapse collapse' : 'accordion-collapse collapse show';
    $editor_toggle = $lang['RiskFlowEditorTogglePlanned'] ?? 'Edit planned control effectiveness';
    $panel_id_attr = $status === 'planned'
        ? " data-ce-panel-id='target-ce-unified-r" . (int) $risk_display_id . "'"
        : '';

    echo ce_controls_section_compact_styles($section_id, $mode);
    echo "
        <div class='mb-0 ce-controls-section-container risk-flow-editor-wrap' id='" . $escaper->escapeHtml($section_id) . "'" . $panel_id_attr . ">
            <div class='accordion'>
                <div class='accordion-item'>
                    <h2 class='accordion-header'>
                        <button type='button' class='" . $escaper->escapeHtml($accordion_btn_class) . "'
                            data-bs-toggle='collapse' data-bs-target='#" . $escaper->escapeHtml($accordion_body_id) . "'
                            aria-expanded='" . ($editor_collapsed ? 'false' : 'true') . "'>"
        . ($editor_collapsed
            ? "<i class='fa fa-chevron-right risk-flow-chevron me-1'></i><span class='fw-semibold'>" . $escaper->escapeHtml($editor_toggle) . "</span>"
            : $escaper->escapeHtml($section_title))
        . "</button>
                    </h2>
                    <div id='" . $escaper->escapeHtml($accordion_body_id) . "' class='" . $escaper->escapeHtml($accordion_body_class) . "'>
                        <div class='accordion-body'>
                            <div class='ce-controls-section' data-ce-status='" . $escaper->escapeHtml($status) . "' data-ce-mode='" . $escaper->escapeHtml($mode) . "'>
    ";

    if (!$defer_planned_extras) {
        display_ce_computed_summary($internal_id, $status);
    }

    if ($mode === 'view' && $status === 'current' && count($rows) > 0) {
        if (file_exists(realpath(__DIR__ . '/ce_drift.php'))) {
            require_once realpath(__DIR__ . '/ce_drift.php');
            $drift_map = ce_drift_map_by_control_id($internal_id);
        }
        display_ce_drift_warning_panel($internal_id);
    }

    if ($mode === 'view' && $status === 'current' && count($rows) > 0) {
        $sync_label = $lang['ImportCEFromMaturity'] ?? 'Import CE from Control Maturity';
        echo "
                                <div class='mb-2'>
                                    <button type='button' class='btn btn-sm btn-outline-primary sync-ce-from-maturity-btn'
                                        data-risk-id='" . $escaper->escapeHtml((string) $risk_display_id) . "'>
                                        " . $escaper->escapeHtml($sync_label) . "
                                    </button>
                                </div>
        ";
        display_ce_sync_from_maturity_script();
    }

    if (count($rows) === 0) {
        echo "
                                <div class='alert alert-info mb-0 ce-controls-empty'>" . $escaper->escapeHtml($no_controls_message) . "</div>
        ";
        if ($mode === 'edit') {
            display_ce_controls_refresh_script();
        }
        echo "
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        ";

        return;
    }

    if ($db_row_count === 0 && $mode === 'view') {
        echo "
                                <div class='alert alert-warning mb-2 ce-controls-unassessed'>" . $escaper->escapeHtml(
                $lang['CEControlsLinkedNotAssessed'] ?? 'Controls are linked but no effectiveness values are saved in the database yet.'
            ) . "</div>
        ";
    }

    $target_ce_col = $lang['TargetCEFromMaturity'] ?? 'Target CE (from maturity)';
    $show_target_preview = ($status === 'current' && $mode === 'view');
    $show_promote_col = ($status === 'planned' && $mode === 'view');
    $plan_col = $lang['CreateImplementationPlanShort'] ?? 'Plan';
    $target_preview_map = $show_target_preview ? ce_ui_target_ce_preview_map($internal_id) : [];
    $input_mode = ce_input_mode();
    $just_low = (int) round(ce_scale_justification_thresholds()['low'] * 100);
    $just_high = (int) round(ce_scale_justification_thresholds()['high'] * 100);
    $gov_thresholds = ce_governance_deviation_thresholds();
    $gov_ok_pct = (int) round($gov_thresholds['ok'] * 100);
    $gov_warn_pct = (int) round($gov_thresholds['warning'] * 100);

    if ($show_de_ce) {
        echo "
                                <div class='alert alert-light border small py-2 mb-2 ce-de-ce-legend'>
                                    <strong>" . $escaper->escapeHtml($lang['CEDeCeLegendTitle'] ?? 'Design vs operating') . "</strong>
                                    " . $escaper->escapeHtml($lang['CEDeCeLegendBody']
            ?? 'Effective CE = DE × CE (used in risk score). Highlighted when CE > DE or gap is large.') . "
                                </div>
        ";
    }

    if (ce_governance_is_enabled()) {
        $role = ce_governance_resolve_role(null, $internal_id);
        $role_label = $lang['CEGovRole_' . $role] ?? $role;
        echo "
                                <div class='alert alert-light border small py-2 mb-2 ce-governance-legend'>
                                    <strong>" . $escaper->escapeHtml($lang['CEGovLegendTitle'] ?? 'CE governance') . "</strong>
                                    " . $escaper->escapeHtml(sprintf(
            $lang['CEGovLegendBody'] ?? 'Deviation ≤%d%% OK; ≤%d%% warning; above requires approval. Your role: %s.',
            $gov_ok_pct,
            $gov_warn_pct,
            $role_label
        )) . "
                                </div>
        ";
    }

    echo "
                                <div class='table-responsive'>
                                    <table class='table table-bordered table-sm ce-controls-table'>
                                        <thead>
                                            <tr>
                                                <th>" . $escaper->escapeHtml($control_col) . "</th>
    ";
    if ($show_owner_col) {
        echo "
                                                <th style='min-width:120px'>" . $escaper->escapeHtml($owner_col) . "</th>
        ";
    }
    if ($show_design) {
        echo "
                                                <th class='text-center' style='min-width:90px'>" . $escaper->escapeHtml($design_col) . "</th>
        ";
    }
    echo "
                                                <th class='text-center" . $ce_axis_col_class . "' style='min-width:" . $escaper->escapeHtml($ce_axis_col_min_width) . "'>" . $escaper->escapeHtml($el_col) . "</th>
                                                <th class='text-center" . $ce_axis_col_class . "' style='min-width:" . $escaper->escapeHtml($ce_axis_col_min_width) . "'>" . $escaper->escapeHtml($ei_col) . "</th>
    ";
    if ($show_de_ce) {
        echo "
                                                <th class='text-center' style='min-width:100px'>" . $escaper->escapeHtml($effective_l_col) . "</th>
                                                <th class='text-center' style='min-width:100px'>" . $escaper->escapeHtml($effective_i_col) . "</th>
        ";
    }
    if ($show_target_preview) {
        echo "
                                                <th class='text-center' style='min-width:160px'>" . $escaper->escapeHtml($target_ce_col) . "</th>
        ";
    }
    if ($show_promote_col) {
        echo "
                                                <th class='text-center' style='min-width:120px'>" . $escaper->escapeHtml($plan_col) . "</th>
        ";
    }
    echo "
                                            </tr>
                                        </thead>
                                        <tbody>
    ";

    foreach ($rows as $row) {
        $control_id = (int) $row['control_id'];
        $label = trim((string) ($row['control_number'] ?? '') . ' ' . (string) ($row['control_name'] ?? ''));
        if ($label === '') {
            $label = '#' . $control_id;
        }
        $el_frac = (float) ($row['effectiveness_likelihood'] ?? 0);
        $ei_frac = (float) ($row['effectiveness_impact'] ?? 0);
        $el_pct = round($el_frac * 100.0, 1);
        $ei_pct = round($ei_frac * 100.0, 1);
        $de_assess = $show_de_ce ? ce_de_ce_row_assessment($row, $status) : [];
        $tr_class = '';
        if ($show_de_ce) {
            if (!empty($de_assess['exceeds_l']) || !empty($de_assess['exceeds_i'])) {
                $tr_class = 'ce-de-exceeds';
            } elseif (!empty($de_assess['large_gap_l']) || !empty($de_assess['large_gap_i'])) {
                $tr_class = 'ce-de-large-gap';
            }
        }

        echo "<tr class='" . $escaper->escapeHtml($tr_class) . "'"
            . ($show_de_ce ? " data-de-pct='" . $escaper->escapeHtml((string) round($de_assess['de'] * 100.0, 2)) . "'" : '')
            . "><td>" . $escaper->escapeHtml($label) . ce_ui_render_ce_source_badge($row)
            . ce_ui_render_drift_badge($drift_map[$control_id] ?? null)
            . ($show_de_ce ? ce_ui_render_de_ce_badges($de_assess) : '') . "</td>";

        if ($show_owner_col) {
            $owner_name = trim((string) ($row['control_owner_name'] ?? ''));
            echo "<td class='ce-control-owner small'>"
                . ($owner_name !== '' ? $escaper->escapeHtml($owner_name) : "<span class='text-muted'>—</span>")
                . "</td>";
        }

        if ($show_design) {
            $design_pct = isset($row['ce_design_percent']) ? (float) $row['ce_design_percent'] : ce_design_get_control_percent($control_id);
            echo "<td class='text-center text-muted'>" . $escaper->escapeHtml(number_format($design_pct * 100.0, 1) . '%') . "</td>";
        }

        if ($mode === 'edit') {
            $name_el = $post_prefix . '[' . $control_id . '][effectiveness_likelihood]';
            $name_ei = $post_prefix . '[' . $control_id . '][effectiveness_impact]';
            $name_ll = $post_prefix . '[' . $control_id . '][ce_level_l]';
            $name_li = $post_prefix . '[' . $control_id . '][ce_level_i]';
            $name_auth_l = $post_prefix . '[' . $control_id . '][ce_authority_l]';
            $name_auth_i = $post_prefix . '[' . $control_id . '][ce_authority_i]';
            $name_just_l = $post_prefix . '[' . $control_id . '][ce_justification_l]';
            $name_just_i = $post_prefix . '[' . $control_id . '][ce_justification_i]';
            $level_l = isset($row['ce_level_l']) ? (int) $row['ce_level_l'] : ce_scale_level_from_percent($el_frac);
            $level_i = isset($row['ce_level_i']) ? (int) $row['ce_level_i'] : ce_scale_level_from_percent($ei_frac);
            $need_just_l = ce_scale_requires_justification($el_frac);
            $need_just_i = ce_scale_requires_justification($ei_frac);
            $assess_l = ce_governance_assess_raw_input([
                'effectiveness_likelihood' => $el_pct,
                'ce_level_l' => $level_l,
            ], 'likelihood');
            $assess_i = ce_governance_assess_raw_input([
                'effectiveness_impact' => $ei_pct,
                'ce_level_i' => $level_i,
            ], 'impact');
            if ($assess_l['severity'] !== CE_GOV_SEVERITY_OK) {
                $need_just_l = true;
            }
            if ($assess_i['severity'] !== CE_GOV_SEVERITY_OK) {
                $need_just_i = true;
            }
            $pct_readonly = $input_mode === CE_INPUT_MODE_STRICT_LEVEL ? ' readonly' : '';
            $lvl_disabled = $input_mode === CE_INPUT_MODE_STRICT_PERCENT ? ' disabled' : '';
            $default_auth = $input_mode === CE_INPUT_MODE_STRICT_LEVEL ? 'level' : 'percent';
            $just_ph = $escaper->escapeHtml($lang['CEJustificationRequired'] ?? 'Justification required');
            $pct_level_row_open = $status === 'planned' ? "<div class='ce-pct-level-row'>" : '';
            $pct_level_row_close = $status === 'planned' ? '</div>' : '';
            $pct_mb_class = $status === 'planned' ? '' : ' mb-1';
            echo "
                <td class='text-center" . $ce_axis_col_class . "'>
                    <input type='hidden' name='" . $escaper->escapeHtml($name_auth_l) . "' value='" . $escaper->escapeHtml($default_auth) . "' class='ce-authority-field' data-ce-dimension='l' />
                    " . $pct_level_row_open . "
                    <input type='number' class='form-control form-control-sm text-center ce-control-input ce-pct-input" . $pct_mb_class . "'
                        name='" . $escaper->escapeHtml($name_el) . "'
                        data-ce-dimension='l' data-ce-input-mode='" . $escaper->escapeHtml($input_mode) . "'
                        data-ce-gov-ok='" . $gov_ok_pct . "' data-ce-gov-warn='" . $gov_warn_pct . "'
                        data-ce-range-min='" . (int) round($assess_l['range_min'] * 100) . "' data-ce-range-max='" . (int) round($assess_l['range_max'] * 100) . "'
                        min='0' max='100' step='0.1' value='" . $escaper->escapeHtml((string) $el_pct) . "'" . $pct_readonly . " />
                    <select class='form-select form-select-sm ce-level-select' name='" . $escaper->escapeHtml($name_ll) . "' data-ce-dimension='l'" . $lvl_disabled . ">
                        " . ce_ui_level_select_options($level_l > 0 ? $level_l : null) . "
                    </select>
                    " . $pct_level_row_close . "
                    <div class='ce-gov-indicator small mt-1'>" . ce_ui_render_governance_badge($assess_l) . "</div>
                    <textarea class='form-control form-control-sm ce-justification-input mt-1" . ($need_just_l ? '' : ' d-none') . "'
                        name='" . $escaper->escapeHtml($name_just_l) . "' rows='1' placeholder='" . $just_ph . "'"
                        . " data-ce-dimension='l' data-threshold-low='" . $just_low . "' data-threshold-high='" . $just_high . "'>"
                        . $escaper->escapeHtml((string) ($row['ce_justification_l'] ?? '')) . "</textarea>
                </td>
                <td class='text-center" . $ce_axis_col_class . "'>
                    <input type='hidden' name='" . $escaper->escapeHtml($name_auth_i) . "' value='" . $escaper->escapeHtml($default_auth) . "' class='ce-authority-field' data-ce-dimension='i' />
                    " . $pct_level_row_open . "
                    <input type='number' class='form-control form-control-sm text-center ce-control-input ce-pct-input" . $pct_mb_class . "'
                        name='" . $escaper->escapeHtml($name_ei) . "'
                        data-ce-dimension='i' data-ce-input-mode='" . $escaper->escapeHtml($input_mode) . "'
                        data-ce-gov-ok='" . $gov_ok_pct . "' data-ce-gov-warn='" . $gov_warn_pct . "'
                        data-ce-range-min='" . (int) round($assess_i['range_min'] * 100) . "' data-ce-range-max='" . (int) round($assess_i['range_max'] * 100) . "'
                        min='0' max='100' step='0.1' value='" . $escaper->escapeHtml((string) $ei_pct) . "'" . $pct_readonly . " />
                    <select class='form-select form-select-sm ce-level-select' name='" . $escaper->escapeHtml($name_li) . "' data-ce-dimension='i'" . $lvl_disabled . ">
                        " . ce_ui_level_select_options($level_i > 0 ? $level_i : null) . "
                    </select>
                    " . $pct_level_row_close . "
                    <div class='ce-gov-indicator small mt-1'>" . ce_ui_render_governance_badge($assess_i) . "</div>
                    <textarea class='form-control form-control-sm ce-justification-input mt-1" . ($need_just_i ? '' : ' d-none') . "'
                        name='" . $escaper->escapeHtml($name_just_i) . "' rows='1' placeholder='" . $just_ph . "'"
                        . " data-ce-dimension='i' data-threshold-low='" . $just_low . "' data-threshold-high='" . $just_high . "'>"
                        . $escaper->escapeHtml((string) ($row['ce_justification_i'] ?? '')) . "</textarea>
                </td>
            ";
            if ($show_de_ce) {
                echo "
                <td class='text-center text-muted small ce-effective-preview-l'>"
                    . $escaper->escapeHtml(number_format($de_assess['effective_l'] * 100.0, 1) . '%') . "</td>
                <td class='text-center text-muted small ce-effective-preview-i'>"
                    . $escaper->escapeHtml(number_format($de_assess['effective_i'] * 100.0, 1) . '%') . "</td>
                ";
            }
        } else {
            $level_l = isset($row['ce_level_l']) ? (int) $row['ce_level_l'] : ce_scale_level_from_percent($el_frac);
            $level_i = isset($row['ce_level_i']) ? (int) $row['ce_level_i'] : ce_scale_level_from_percent($ei_frac);
            $dev_l = ce_scale_is_deviant($el_frac, $level_l);
            $dev_i = ce_scale_is_deviant($ei_frac, $level_i);
            $assess_l = ce_governance_assess_raw_input([
                'effectiveness_likelihood' => $el_frac,
                'ce_level_l' => $level_l,
            ], 'likelihood');
            $assess_i = ce_governance_assess_raw_input([
                'effectiveness_impact' => $ei_frac,
                'ce_level_i' => $level_i,
            ], 'impact');
            echo "
                <td class='text-center" . $ce_axis_col_class . "'>" . $escaper->escapeHtml(ce_scale_format_display($el_frac, $level_l))
                . ce_ui_render_deviation_badge($dev_l, $level_l)
                . ce_ui_render_governance_badge($assess_l) . "</td>
                <td class='text-center" . $ce_axis_col_class . "'>" . $escaper->escapeHtml(ce_scale_format_display($ei_frac, $level_i))
                . ce_ui_render_deviation_badge($dev_i, $level_i)
                . ce_ui_render_governance_badge($assess_i) . "</td>
            ";
            if ($show_de_ce) {
                echo "
                <td class='text-center'><strong>" . $escaper->escapeHtml(ce_ui_format_percent($de_assess['effective_l'])) . "</strong></td>
                <td class='text-center'><strong>" . $escaper->escapeHtml(ce_ui_format_percent($de_assess['effective_i'])) . "</strong></td>
                ";
            }
            if ($show_target_preview) {
                $preview = $target_preview_map[$control_id] ?? null;
                $preview_text = $preview ? ce_ui_format_target_ce_preview($preview) : '—';
                $virtual = !empty($preview['virtual']);
                $virtual_badge = $virtual
                    ? ' <span class="badge bg-secondary ms-1">' . $escaper->escapeHtml($lang['CEPreviewVirtual'] ?? 'preview') . '</span>'
                    : '';
                echo "
                <td class='text-center text-muted'>" . $escaper->escapeHtml($preview_text) . $virtual_badge . "</td>
                ";
            }
            if ($show_promote_col) {
                if (!function_exists('ce_control_can_create_plan')) {
                    require_once realpath(__DIR__ . '/ce_control_actions.php');
                }
                $can_plan = ce_control_can_create_plan($internal_id, $control_id);
                echo "
                <td class='text-center'>
                ";
                if ($can_plan) {
                    $plan_one = $lang['CreateImplementationPlanShort'] ?? 'Plan';
                    echo "
                    <button type='button' class='btn btn-xs btn-outline-primary create-implementation-plan-btn'
                        data-risk-id='" . $escaper->escapeHtml((string) $risk_display_id) . "'
                        data-control-id='" . $escaper->escapeHtml((string) $control_id) . "'>
                        " . $escaper->escapeHtml($plan_one) . "
                    </button>
                    ";
                } else {
                    $skip = ce_control_plan_skip_reason($internal_id, $control_id);
                    $hint = $lang['CreateImplementationPlanNoActionHint'] ?? '—';
                    if ($skip === 'open_action_exists') {
                        $hint = $lang['CreateImplementationPlanOpenExistsShort'] ?? 'In progress';
                    } elseif ($skip === 'already_at_target') {
                        $hint = $lang['CreateImplementationPlanAlreadyAppliedShort'] ?? 'Applied';
                    }
                    echo "<span class='text-muted small'>" . $escaper->escapeHtml($hint) . "</span>";
                }
                echo "
                </td>
                ";
            }
        }

        echo "</tr>";
    }

    echo "
                                        </tbody>
                                    </table>
                                </div>
                                <p class='text-muted small mb-0'>" . $escaper->escapeHtml($lang['ControlEffectivenessHelp'] ?? 'Per-control effectiveness: enter % (0–100) or choose a qualitative level. Total CE = 1 − Π(1 − CEᵢ). Target risk applies planned CE on current levels.') . "</p>
    ";

    if ($defer_planned_extras) {
        display_ce_computed_summary($internal_id, $status);
        if ($mode === 'view' && count($rows) > 0) {
            if (!function_exists('ce_implementation_plan_creatable_control_ids')) {
                require_once realpath(__DIR__ . '/ce_control_actions.php');
            }
            $creatable_ids = ce_implementation_plan_creatable_control_ids($internal_id);
            if ($creatable_ids !== []) {
                $plan_label = $lang['CreateImplementationPlan'] ?? 'Create Implementation Plan';
                echo "
                                <div class='mb-2 mt-2'>
                                    <button type='button' class='btn btn-sm btn-outline-primary create-implementation-plan-btn'
                                        data-risk-id='" . $escaper->escapeHtml((string) $risk_display_id) . "'>
                                        " . $escaper->escapeHtml($plan_label) . "
                                    </button>
                                </div>
                ";
            } else {
                echo "
                                <div class='alert alert-info mb-2 mt-2 small'>" . $escaper->escapeHtml(
                    $lang['CreateImplementationPlanAlreadyAtTarget'] ?? 'Planned CE already matches current CE (or catalog maturity is at target). Update planned CE values or set desired maturity on controls to create new actions.'
                ) . "</div>
                ";
            }
        }
    }

    echo "
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    ";

    if ($mode === 'edit') {
        display_ce_controls_refresh_script();
        display_ce_level_sync_script();
    }
}

/**
 * POST handler for Import CE from Control Maturity (fills missing rows; optional overwrite).
 */
function display_ce_sync_from_maturity_script(): void
{
    global $escaper, $lang;

    static $rendered = false;
    if ($rendered) {
        return;
    }
    $rendered = true;

    $sync_failed = $escaper->escapeJs($lang['CESyncFromMaturityFailed'] ?? 'Could not import control effectiveness from maturity.');
    $sync_loading = $escaper->escapeJs($lang['CESyncFromMaturityLoading'] ?? 'Importing from maturity…');

    echo "
        <script>
        (function () {
            if (window.__ceSyncFromMaturityBound) { return; }
            window.__ceSyncFromMaturityBound = true;

            function ceSyncShowAlerts(statusMessage) {
                if (!statusMessage) { return; }
                if (typeof showAlertsFromArray === 'function') {
                    showAlertsFromArray(statusMessage);
                    return;
                }
                if (typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage(String(statusMessage), true);
                }
            }

            \$('body').on('click', '.sync-ce-from-maturity-btn', function (e) {
                e.preventDefault();
                var riskId = parseInt(\$(this).data('risk-id'), 10);
                if (!riskId) { return; }

                var \$btn = \$(this);
                var originalHtml = \$btn.html();
                \$btn.prop('disabled', true);
                \$btn.html('<span class=\"spinner-border spinner-border-sm me-1\" role=\"status\" aria-hidden=\"true\"></span>{$sync_loading}');

                var form = new FormData();
                form.append('id', String(riskId));

                \$.ajax({
                    type: 'POST',
                    url: BASE_URL + '/api/management/risk/ce/sync-from-maturity?id=' + riskId,
                    data: form,
                    async: true,
                    cache: false,
                    contentType: false,
                    processData: false,
                    dataType: 'json'
                }).done(function (response) {
                    var payload = response && response.data ? response.data : {};
                    var created = parseInt(payload.created, 10) || 0;
                    var updated = parseInt(payload.updated, 10) || 0;
                    ceSyncShowAlerts(response ? response.status_message : null);

                    if (created > 0 || updated > 0) {
                        window.setTimeout(function () {
                            window.location.reload();
                        }, 900);
                        return;
                    }

                    \$btn.prop('disabled', false);
                    \$btn.html(originalHtml);
                }).fail(function (xhr) {
                    if (typeof retryCSRF === 'function' && retryCSRF(xhr, this)) {
                        return;
                    }
                    var msg = '{$sync_failed}';
                    if (xhr.responseJSON && xhr.responseJSON.status_message) {
                        if (Array.isArray(xhr.responseJSON.status_message)) {
                            msg = xhr.responseJSON.status_message.map(function (m) {
                                return m && m.text ? m.text : '';
                            }).filter(Boolean).join('\\n') || msg;
                        } else if (typeof xhr.responseJSON.status_message === 'string') {
                            msg = xhr.responseJSON.status_message;
                        }
                    }
                    if (typeof showAlertFromMessage === 'function') {
                        showAlertFromMessage(msg, false);
                    } else {
                        alert(msg);
                    }
                    \$btn.prop('disabled', false);
                    \$btn.html(originalHtml);
                });
            });
        })();
        </script>
    ";
}

/**
 * @deprecated Use display_ce_implementation_plan_scripts() from ce_control_actions_ui.php
 */
function display_ce_apply_target_controls_script(): void
{
    if (function_exists('display_ce_implementation_plan_scripts')) {
        display_ce_implementation_plan_scripts();
    }
}

/** @deprecated Use display_ce_implementation_plan_scripts() */
function display_ce_promote_planned_script(): void
{
    display_ce_apply_target_controls_script();
}

/**
 * Sync qualitative CE level ↔ percent inputs in edit mode.
 */
function display_ce_level_sync_script(): void
{
    global $escaper;

    static $rendered = false;
    if ($rendered) {
        return;
    }
    $rendered = true;

    $scale_json = json_encode(ce_scale_get_definitions(), JSON_UNESCAPED_UNICODE);
    $input_mode = ce_input_mode();
    $input_mode_js = method_exists($escaper, 'escapeJs')
        ? $escaper->escapeJs($input_mode)
        : htmlspecialchars($input_mode, ENT_QUOTES, 'UTF-8');
    $eps = CE_SCALE_DEVIATION_EPSILON;

    echo "
        <script>
        (function () {
            if (window.__ceLevelSyncBound) { return; }
            window.__ceLevelSyncBound = true;
            var CE_SCALE = " . $scale_json . ";
            var CE_INPUT_MODE = '{$input_mode_js}';
            var CE_EPS = " . json_encode($eps) . ";

            function ceNearestLevel(pctFraction) {
                var best = 1;
                var bestDelta = 1e9;
                Object.keys(CE_SCALE).forEach(function (k) {
                    var p = parseFloat(CE_SCALE[k].percent);
                    var d = Math.abs(pctFraction - p);
                    if (d < bestDelta) {
                        bestDelta = d;
                        best = parseInt(k, 10);
                    }
                });
                return best;
            }

            function ceCanonicalPercent(level) {
                return CE_SCALE[level] ? parseFloat(CE_SCALE[level].percent) : null;
            }

            function ceSetAuthority(\$cell, dim, auth) {
                \$cell.find('.ce-authority-field[data-ce-dimension=\"' + dim + '\"]').val(auth);
            }

            function ceHighlightDeviation(\$cell, frac, level) {
                var canon = ceCanonicalPercent(level);
                var deviant = canon !== null && Math.abs(frac - canon) > CE_EPS;
                \$cell.toggleClass('table-warning', deviant);
            }

            function ceToggleJustification(\$pct) {
                var raw = parseFloat(\$pct.val());
                if (isNaN(raw)) { return; }
                var frac = raw > 1 ? raw / 100 : raw;
                var low = parseFloat(\$pct.closest('td').find('.ce-justification-input').data('threshold-low')) / 100;
                var high = parseFloat(\$pct.closest('td').find('.ce-justification-input').data('threshold-high')) / 100;
                var need = frac > high + CE_EPS || (frac > CE_EPS && frac < low - CE_EPS);
                \$pct.closest('td').find('.ce-justification-input').toggleClass('d-none', !need);
            }

            function ceUpdateGovBadge(\$pct) {
                var \$cell = \$pct.closest('td');
                var \$ind = \$cell.find('.ce-gov-indicator');
                if (!\$ind.length) { return; }
                var raw = parseFloat(\$pct.val());
                if (isNaN(raw)) { return; }
                var frac = raw > 1 ? raw / 100 : raw;
                var level = parseInt(\$cell.find('.ce-level-select').val(), 10) || ceNearestLevel(frac);
                var std = ceCanonicalPercent(level);
                if (std === null) { return; }
                var dev = Math.abs(frac - std);
                var okT = (parseFloat(\$pct.data('ce-gov-ok')) || 5) / 100;
                var warnT = (parseFloat(\$pct.data('ce-gov-warn')) || 15) / 100;
                var rMin = (parseFloat(\$pct.data('ce-range-min')) || 0) / 100;
                var rMax = (parseFloat(\$pct.data('ce-range-max')) || 100) / 100;
                var sev = 'ok';
                var cls = 'bg-success';
                var label = 'OK';
                if (dev > warnT + CE_EPS) {
                    sev = 'approval_required';
                    cls = 'bg-danger';
                    label = 'Approval';
                } else if (dev > okT + CE_EPS) {
                    sev = 'warning';
                    cls = 'bg-warning text-dark';
                    label = 'Warning';
                }
                if (frac < rMin - CE_EPS || frac > rMax + CE_EPS) {
                    \$cell.addClass('table-danger');
                } else {
                    \$cell.removeClass('table-danger');
                }
                \$ind.html('<span class=\"badge ' + cls + ' ms-1\">' + label + '</span>');
                if (sev !== 'ok') {
                    ceToggleJustification(\$pct);
                }
            }

            \$('body').on('change', '.ce-level-select', function () {
                if (CE_INPUT_MODE === 'strict_percent') { return; }
                var level = parseInt(\$(this).val(), 10);
                var \$cell = \$(this).closest('td');
                var \$pct = \$cell.find('.ce-pct-input');
                if (!level || !CE_SCALE[level]) {
                    return;
                }
                var pct = Math.round(parseFloat(CE_SCALE[level].percent) * 1000) / 10;
                \$pct.val(pct);
                ceSetAuthority(\$cell, \$(this).data('ce-dimension'), 'level');
                ceHighlightDeviation(\$cell, CE_SCALE[level].percent, level);
                ceToggleJustification(\$pct);
                ceUpdateGovBadge(\$pct);
            });

            \$('body').on('input change', '.ce-pct-input', function () {
                if (CE_INPUT_MODE === 'strict_level') { return; }
                var raw = parseFloat(\$(this).val());
                if (isNaN(raw)) { return; }
                var frac = raw > 1 ? raw / 100 : raw;
                var level = ceNearestLevel(frac);
                var \$cell = \$(this).closest('td');
                var \$sel = \$cell.find('.ce-level-select');
                if (CE_INPUT_MODE !== 'strict_percent') {
                    \$sel.val(String(level));
                }
                ceSetAuthority(\$cell, \$(this).data('ce-dimension'), 'percent');
                ceHighlightDeviation(\$cell, frac, level);
                ceToggleJustification(\$(this));
                ceUpdateGovBadge(\$(this));
            });

            \$('.ce-pct-input').each(function () {
                ceToggleJustification(\$(this));
                ceUpdateGovBadge(\$(this));
            });
        })();
        </script>
    ";
}

/**
 * Rebuild CE input rows when mitigation controls are selected before save.
 */
function display_ce_controls_refresh_script(): void
{
    global $escaper, $lang;

    static $rendered = false;
    if ($rendered) {
        return;
    }
    $rendered = true;

    $no_controls_message = $escaper->escapeJs($lang['NoMitigationControlsForCE']
        ?? 'Add mitigation controls on the Mitigation tab to enter control effectiveness values.');
    $el_col = $escaper->escapeJs($lang['ControlEffectivenessLikelihood'] ?? 'Effectiveness (Likelihood) %');
    $ei_col = $escaper->escapeJs($lang['ControlEffectivenessImpact'] ?? 'Effectiveness (Impact) %');
    $control_col = $escaper->escapeJs($lang['Control'] ?? 'Control');
    $owner_col_js = $escaper->escapeJs($lang['ControlOwner'] ?? 'Control Owner');
    $ce_axis_col_planned_min_js = $escaper->escapeJs('224px');
    $ce_axis_col_default_min_js = $escaper->escapeJs('140px');

    echo "
        <script>
        (function () {
            function ceCollectMitigationControlIds(form) {
                var ids = [];
                var raw = \$('input[name=mitigation_controls]', form).val()
                    || \$('.mitigation_control_ids', form).val()
                    || '';
                if (raw && String(raw).trim() !== '') {
                    String(raw).split(',').forEach(function (part) {
                        var id = parseInt(part, 10);
                        if (id > 0 && ids.indexOf(id) === -1) {
                            ids.push(id);
                        }
                    });
                    if (ids.length) {
                        return ids;
                    }
                }
                var \$select = \$('.mitigation_controls', form);
                if (\$select.length) {
                    \$select.find('option:selected').each(function () {
                        var id = parseInt(\$(this).val(), 10);
                        if (id > 0 && ids.indexOf(id) === -1) {
                            ids.push(id);
                        }
                    });
                }
                return ids;
            }

            function ceRefreshSection(form) {
                var \$section = \$('.ce-controls-section[data-ce-mode=\"edit\"]', form);
                if (!\$section.length) { return; }
                var status = \$section.data('ce-status') || 'current';
                var prefix = (status === 'planned') ? 'ce_planned' : 'ce_current';
                var controlIds = ceCollectMitigationControlIds(form);
                var savedValues = {};
                \$section.find('input.ce-control-input').each(function () {
                    var name = $(this).attr('name') || '';
                    var match = name.match(new RegExp('^' + prefix + '\\\\[(\\\\d+)\\\\]\\\\[(effectiveness_likelihood|effectiveness_impact)\\\\]$'));
                    if (match) {
                        if (!savedValues[match[1]]) { savedValues[match[1]] = {}; }
                        savedValues[match[1]][match[2]] = $(this).val();
                    }
                });
                \$section.find('.ce-controls-dynamic').remove();
                \$section.find('.ce-controls-empty').remove();
                \$section.find('.table-responsive').has('.ce-controls-table').remove();

                if (!controlIds.length) {
                    \$section.append('<div class=\"alert alert-info mb-0 ce-controls-empty\">{$no_controls_message}</div>');
                    return;
                }

                var showOwner = (status === 'planned');
                var headers = '<th>{$control_col}</th>';
                if (showOwner) {
                    headers += '<th style=\"min-width:120px\">{$owner_col_js}</th>';
                }
                var ceColMin = (status === 'planned') ? '{$ce_axis_col_planned_min_js}' : '{$ce_axis_col_default_min_js}';
                var ceColClass = (status === 'planned') ? ' ce-target-ce-col' : '';
                headers += '<th class=\"text-center' + ceColClass + '\" style=\"min-width:' + ceColMin + '\">{$el_col}</th><th class=\"text-center' + ceColClass + '\" style=\"min-width:' + ceColMin + '\">{$ei_col}</th>';
                var rows = '';
                controlIds.forEach(function (controlId) {
                    var label = controlId;
                    var \$select = \$('.mitigation_controls', form);
                    if (\$select.length) {
                        var \$opt = \$select.find('option[value=\"' + controlId + '\"]');
                        if (\$opt.length) { label = \$opt.text(); }
                    }
                    var elVal = (savedValues[controlId] && savedValues[controlId].effectiveness_likelihood) ? savedValues[controlId].effectiveness_likelihood : '0';
                    var eiVal = (savedValues[controlId] && savedValues[controlId].effectiveness_impact) ? savedValues[controlId].effectiveness_impact : '0';
                    rows += '<tr><td>' + $('<div>').text(label).html() + '</td>';
                    if (showOwner) {
                        rows += '<td class=\"ce-control-owner small text-muted\">—</td>';
                    }
                    rows += '<td class=\"text-center' + ceColClass + '\"><input type=\"number\" class=\"form-control form-control-sm text-center ce-control-input\" name=\"' + prefix + '[' + controlId + '][effectiveness_likelihood]\" min=\"0\" max=\"100\" step=\"0.1\" value=\"' + elVal + '\" /></td>' +
                        '<td class=\"text-center' + ceColClass + '\"><input type=\"number\" class=\"form-control form-control-sm text-center ce-control-input\" name=\"' + prefix + '[' + controlId + '][effectiveness_impact]\" min=\"0\" max=\"100\" step=\"0.1\" value=\"' + eiVal + '\" /></td></tr>';
                });

                var html = '<div class=\"ce-controls-dynamic table-responsive\"><table class=\"table table-bordered table-sm ce-controls-table\"><thead><tr>' + headers + '</tr></thead><tbody>' + rows + '</tbody></table></div>';
                \$section.append(html);
            }

            function ceBind(form) {
                var \$section = \$('.ce-controls-section[data-ce-mode=\"edit\"]', form);
                if (!\$section.find('.ce-controls-table tbody tr').length) {
                    ceRefreshSection(form);
                }
                \$('.mitigation_controls', form).off('change.ceRefresh').on('change.ceRefresh', function () {
                    ceRefreshSection(form);
                });
                \$('body').off('click.ceRefresh', '.mitigating-controls-modal [name=add_controls]').on('click.ceRefresh', '.mitigating-controls-modal [name=add_controls]', function () {
                    var \$form = \$(this).parents('form');
                    setTimeout(function () { ceRefreshSection(\$form); }, 0);
                });
            }

            window.ceRefreshMitigationForm = function (form) {
                ceRefreshSection($(form));
            };

            $(function () {
                $('form[name=mitigation], form[name=target_risk]').each(function () {
                    ceBind(this);
                });
            });
        })();
        </script>
    ";
}

/**
 * Save control-level CE from POST (ignores any aggregate fields).
 */
function ce_ui_save_from_request(int $internal_risk_id, array $post): void
{
    if (!ce_ui_is_active() || $internal_risk_id <= 0) {
        return;
    }

    ce_ui_set_governance_errors([]);
    $dirty = false;

    if (!empty($post['ce_current']) && is_array($post['ce_current'])) {
        ce_ui_save_from_post($internal_risk_id, $post['ce_current'], 'current');
        $dirty = true;
    }

    if (!empty($post['ce_planned']) && is_array($post['ce_planned'])) {
        if (!function_exists('ce_target_ce_proposal_block_direct_writes')) {
            require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');
        }
        if (ce_target_ce_proposal_block_direct_writes()) {
            if (function_exists('set_alert')) {
                global $lang;
                set_alert(
                    true,
                    'warning',
                    $lang['CeTargetProposalDirectWriteBlocked']
                        ?? 'Target CE changes must use the CE Change Proposals workflow.'
                );
            }
        } else {
            ce_ui_save_from_post($internal_risk_id, $post['ce_planned'], 'planned');
            $dirty = true;
        }
    }

    if (!empty($post['ce_synthetic_target']) && is_array($post['ce_synthetic_target'])) {
        if (!function_exists('ce_synthetic_target_save_from_post')) {
            require_once realpath(__DIR__ . '/ce_control_helper.php');
        }
        if (ce_synthetic_target_save_from_post($internal_risk_id, $post['ce_synthetic_target'])) {
            $dirty = true;
        }
    }

    $gov_errors = ce_ui_get_governance_errors();
    if ($gov_errors !== [] && function_exists('set_alert')) {
        foreach (array_unique($gov_errors) as $msg) {
            set_alert(true, 'bad', $msg);
        }
    }

    // Batch recompute once after all control rows are saved (not per upsert).
    if ($dirty && $gov_errors === []) {
        if (function_exists('risk_version_submit_after_ce_change')) {
            require_once realpath(__DIR__ . '/risk_version_submit.php');
            $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
            risk_version_submit_after_ce_change($internal_risk_id, $uid, 'CE controls saved from UI');
        } elseif (function_exists('persist_risk_scores_from_ce')) {
            persist_risk_scores_from_ce(get_display_risk_id($internal_risk_id));
        }
    }
}
