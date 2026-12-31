<?php


/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/risk_id_helper.php'));

/**
 * P6.4b — deferred AJAX hydration (render first, compute later).
 */

function ce_hydration_enabled(): bool
{
    if (!empty($GLOBALS['ce_hydration_force'])) {
        return true;
    }
    if (!empty($GLOBALS['ce_settings_snapshot_loaded']) && is_array($GLOBALS['ce_settings_snapshot'] ?? null)) {
        return ($GLOBALS['ce_settings_snapshot']['ce_hydration_enabled'] ?? '1') !== '0';
    }
    if (isset($GLOBALS['setting_ce_hydration_enabled'])) {
        return $GLOBALS['setting_ce_hydration_enabled'] !== '0';
    }

    return true;
}

function ce_light_render_is_active(): bool
{
    return !empty($GLOBALS['ce_light_render']) && ce_hydration_enabled();
}

function ce_hydration_should_skip_preload(): bool
{
    return ce_light_render_is_active();
}

/**
 * Enable light render for tab HTML requests that will hydrate asynchronously.
 */
function ce_hydration_maybe_enable_light_render(int $risk_id, string $template, string $action): void
{
    $GLOBALS['ce_light_render'] = false;
    if (function_exists('ce_render_safe_disable')) {
        ce_render_safe_disable();
    }

    if (!ce_hydration_enabled() || $risk_id <= 0) {
        return;
    }

    if ($template !== 'details') {
        return;
    }

    $hydrate_actions = ['edittargetrisk', 'editmitigation', 'editdetail', 'editreview', ''];
    if (!in_array($action, $hydrate_actions, true)) {
        return;
    }

    $GLOBALS['ce_light_render'] = true;
    if (!function_exists('ce_render_safe_enable_with_light_render')) {
        require_once realpath(__DIR__ . '/ce_render_safe.php');
    }
    ce_render_safe_enable_with_light_render();

    if (!function_exists('ce_settings_snapshot_preload_for_render')) {
        require_once realpath(__DIR__ . '/ce_settings_cache.php');
    }
    ce_settings_snapshot_preload_for_render();

    if (!function_exists('ce_guard_snapshot_preload_for_render')) {
        require_once realpath(__DIR__ . '/ce_guard_snapshot.php');
    }
    ce_guard_snapshot_preload_for_render($risk_id);
}

/**
 * Batch preload for hydration requests (full compute path).
 */
function ce_hydration_preload_for_risk(int $display_risk_id): void
{
    if ($display_risk_id <= 0) {
        return;
    }

    $internal_risk_id = risk_parse_input_id($display_risk_id);
    if ($internal_risk_id <= 0) {
        return;
    }

    if (!function_exists('ce_control_graph_preload')) {
        require_once realpath(__DIR__ . '/ce_control_graph_cache.php');
    }
    ce_control_graph_preload();

    if (!function_exists('ce_risk_batch_preload_for_risks')) {
        require_once realpath(__DIR__ . '/ce_risk_data_batch.php');
    }
    ce_risk_batch_preload_for_risks([$internal_risk_id]);
}

/**
 * @return array<string, mixed>|null
 */
function ce_hydration_risk_row(int $display_risk_id): ?array
{
    if ($display_risk_id <= 0 || !function_exists('get_risk_by_id')) {
        return null;
    }
    $risk = get_risk_by_id($display_risk_id);
    if (!is_array($risk) || count($risk) === 0) {
        return null;
    }

    return $risk[0];
}

function ce_hydration_emit_script_once(): void
{
    // ce_hydration.js is loaded from management/view.php (defer). Do not inject a second
    // copy here — it ran before panel.js and caused duplicate handlers / stuck placeholders.
}

function ce_hydration_emit_section_placeholder(
    string $section,
    int $risk_id,
    string $tab,
    string $mode = 'view',
    array $extra = []
): void {
    global $escaper;

    ce_hydration_emit_script_once();

    $status = (string) ($extra['status'] ?? ($tab === 'target_risk' ? 'planned' : 'current'));
    $action = (string) ($extra['action'] ?? '');

    if (!function_exists('ce_state_reconcile_emit_root_once')) {
        require_once realpath(__DIR__ . '/ce_state_reconcile.php');
    }
    ce_state_reconcile_emit_root_once($risk_id, $tab, $status, $mode);

    $guard_attrs = '';
    if (function_exists('ce_guard_snapshot_placeholder_attrs')) {
        if (!function_exists('ce_guard_snapshot_enabled')) {
            require_once realpath(__DIR__ . '/ce_guard_snapshot.php');
        }
        foreach (ce_guard_snapshot_placeholder_attrs($risk_id, $tab, $status, $mode) as $attr => $val) {
            $guard_attrs .= ' ' . $attr . '="' . $escaper->escapeHtml($val) . '"';
        }
    }
    if (function_exists('ce_state_reconcile_placeholder_attrs')) {
        foreach (ce_state_reconcile_placeholder_attrs($risk_id, $tab, $status, $mode) as $attr => $val) {
            $guard_attrs .= ' ' . $attr . '="' . $escaper->escapeHtml($val) . '"';
        }
    }

    echo "<div class='ce-hydrate-placeholder' data-ce-hydrate='" . $escaper->escapeHtml($section) . "'"
        . " data-risk-id='" . (int) $risk_id . "'"
        . " data-ce-tab='" . $escaper->escapeHtml($tab) . "'"
        . " data-ce-mode='" . $escaper->escapeHtml($mode) . "'"
        . " data-ce-status='" . $escaper->escapeHtml($status) . "'"
        . ($action !== '' ? " data-ce-action='" . $escaper->escapeHtml($action) . "'" : '')
        . $guard_attrs
        . ">";
    echo "<div class='ce-hydrate-loading text-muted small p-3'>"
        . "<i class='fa fa-spinner fa-spin' aria-hidden='true'></i> "
        . $escaper->escapeHtml(
            $section === 'controls'
                ? ($GLOBALS['lang']['LoadingControls'] ?? 'Loading controls…')
                : ($GLOBALS['lang']['Loading'] ?? 'Loading...')
        )
        . '</div></div>';
}

/**
 * Intelligence / analytics are not needed for first paint — defer whenever light render is active.
 * Hydrated asynchronously via ceHydrationRun (view and edit).
 */
function ce_hydration_should_defer_intelligence(string $mode = 'view'): bool
{
    unset($mode);

    return ce_light_render_is_active();
}

function ce_hydration_should_defer_section(string $section, string $mode = 'view'): bool
{
    if (!ce_light_render_is_active()) {
        return false;
    }

    if ($section === 'intelligence') {
        return ce_hydration_should_defer_intelligence($mode);
    }

    // Edit tabs must render named inputs in the initial HTML so save collects POST fields reliably.
    if ($mode === 'edit') {
        return false;
    }

    if (!function_exists('ce_render_context')) {
        require_once realpath(__DIR__ . '/ce_compute_deferral.php');
    }

    $ctx = ce_render_context();
    if ($ctx === null) {
        return false;
    }

    if ($section === 'summary') {
        if (!in_array($ctx, ce_deferral_risk_score_tabs(), true)) {
            return false;
        }

        // Nested sub-tabs need full server render only while that tab is active.
        if ($ctx === 'mitigation' && ce_is_tab_active('mitigation')) {
            if (!function_exists('risk_mitigation_subtabs_enabled')) {
                $treatmentUi = realpath(__DIR__ . '/risk_treatment_ui.php');
                if ($treatmentUi !== false) {
                    require_once $treatmentUi;
                }
            }
            if (function_exists('risk_mitigation_subtabs_enabled') && risk_mitigation_subtabs_enabled()) {
                return false;
            }
        }

        return $ctx !== ce_active_tab_get();
    }

    if ($section === 'controls') {
        if (!in_array($ctx, ce_deferral_control_compute_tabs(), true)) {
            return false;
        }

        if ($ctx === 'mitigation' && ce_is_tab_active('mitigation')) {
            if (!function_exists('risk_mitigation_subtabs_enabled')) {
                $treatmentUi = realpath(__DIR__ . '/risk_treatment_ui.php');
                if ($treatmentUi !== false) {
                    require_once $treatmentUi;
                }
            }
            if (function_exists('risk_mitigation_subtabs_enabled') && risk_mitigation_subtabs_enabled()) {
                return false;
            }
        }

        return $ctx !== ce_active_tab_get();
    }

    return false;
}

/**
 * Render CE summary block (used by hydration endpoint).
 */
function ce_hydration_render_summary_section(
    int $risk_display_id,
    $mitigation_controls,
    int $mitigation_id,
    string $tab_context,
    string $mode,
    string $status,
    ?callable $after_risk_flow_card = null
): void {
    if ($tab_context === 'target_risk') {
        if (!function_exists('display_target_ce_summary_top')) {
            require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
        }
        display_target_ce_summary_top(
            $risk_display_id,
            $mitigation_controls,
            $mitigation_id,
            $mode,
            $after_risk_flow_card
        );

        return;
    }

    if (!function_exists('display_mitigation_ce_summary_top')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    display_mitigation_ce_summary_top(
        $risk_display_id,
        $mitigation_controls,
        $mitigation_id,
        $mode,
        $status,
        $after_risk_flow_card,
        'mitigation'
    );
}

/**
 * @return array<string, mixed>
 */
function ce_hydration_merge_profiler_report(array $report): array
{
    if (!ce_hydration_enabled()) {
        return $report;
    }

    $report['hydration'] = [
        'light_render' => ce_light_render_is_active(),
        'preload_skipped' => ce_hydration_should_skip_preload(),
        'render_safe' => function_exists('ce_render_safe_mode_is_active') && ce_render_safe_mode_is_active(),
    ];

    return $report;
}

/**
 * @param array<string, mixed> $row
 * @return array{
 *     mitigation_controls: string,
 *     mitigation_id: int,
 *     current_solution: mixed,
 *     current_likelihood: mixed,
 *     current_impact: mixed,
 *     mitigation_percent: int
 * }
 */
function ce_hydration_mitigation_meta_from_row(int $risk_display_id, array $row): array
{
    $controls = (string) ($row['mitigation_controls'] ?? '');
    $mitigation_id = (int) ($row['mitigation_id'] ?? 0);
    $current_solution = $row['current_solution'] ?? '';
    $mitigation_percent = (int) ($row['mitigation_percent'] ?? 0);

    if (function_exists('get_mitigation_by_id')) {
        $mitigation = get_mitigation_by_id($risk_display_id);
        if (is_array($mitigation) && isset($mitigation[0]) && is_array($mitigation[0])) {
            $m0 = $mitigation[0];
            if ($controls === '' && isset($m0['mitigation_controls'])) {
                $controls = (string) $m0['mitigation_controls'];
            }
            if ($mitigation_id <= 0 && isset($m0['mitigation_id'])) {
                $mitigation_id = (int) $m0['mitigation_id'];
            }
            if ($current_solution === '' && isset($m0['current_solution'])) {
                $current_solution = $m0['current_solution'];
            }
            if (isset($m0['mitigation_percent'])) {
                $mp = (int) $m0['mitigation_percent'];
                if ($mp >= 0 && $mp <= 100) {
                    $mitigation_percent = $mp;
                }
            }
        }
    }

    if ($controls === '' && $mitigation_id > 0) {
        if (!function_exists('ce_ui_load_control_ids_from_mitigation')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
        }
        $linked_ids = ce_ui_load_control_ids_from_mitigation($mitigation_id);
        if ($linked_ids !== []) {
            $controls = implode(',', $linked_ids);
        }
    }

    return [
        'mitigation_controls' => $controls,
        'mitigation_id' => $mitigation_id,
        'current_solution' => $current_solution,
        'current_likelihood' => $row['current_likelihood'] ?? null,
        'current_impact' => $row['current_impact'] ?? null,
        'mitigation_percent' => $mitigation_percent,
    ];
}

/**
 * @param array<string, mixed> $row
 * @return callable|null
 */
function ce_hydration_standard_details_before_controls_callback(int $risk_display_id, array $row): ?callable
{
    if (!function_exists('mitigation_standard_details_before_controls_callback')) {
        require_once realpath(__DIR__ . '/display.php');
    }

    $mitigation_date = '';
    $planning_strategy = $row['planning_strategy'] ?? '';
    $mitigation_effort = $row['mitigation_effort'] ?? '';
    $mitigation_cost = (int) ($row['mitigation_cost'] ?? 1);
    $mitigation_owner = $row['current_mitigation_owner'] ?? '';
    $mitigation_team = $row['current_mitigation_team'] ?? '';
    $planning_date = '';
    $security_requirements = '';
    $security_recommendations = '';
    $mitigation_percent = (int) ($row['mitigation_percent'] ?? 0);
    $planned_mitigation_percent = 0;

    if (function_exists('get_mitigation_by_id')) {
        $mitigation = get_mitigation_by_id($risk_display_id);
        if (is_array($mitigation) && isset($mitigation[0]) && is_array($mitigation[0])) {
            $m0 = $mitigation[0];
            $mitigation_date = function_exists('format_date')
                ? format_date($m0['submission_date'] ?? '')
                : (string) ($m0['submission_date'] ?? '');
            $planning_strategy = $m0['planning_strategy'] ?? $planning_strategy;
            $mitigation_effort = $m0['mitigation_effort'] ?? $mitigation_effort;
            $mitigation_cost = (int) ($m0['mitigation_cost'] ?? $mitigation_cost);
            $mitigation_owner = $m0['current_mitigation_owner'] ?? $mitigation_owner;
            $mitigation_team = $m0['current_mitigation_team'] ?? $mitigation_team;
            $planning_date = function_exists('format_date')
                ? format_date($m0['planning_date'] ?? '')
                : (string) ($m0['planning_date'] ?? '');
            $security_requirements = $m0['security_requirements'] ?? '';
            $security_recommendations = $m0['security_recommendations'] ?? '';
            if (isset($m0['mitigation_percent'])) {
                $mp = (int) $m0['mitigation_percent'];
                if ($mp >= 0 && $mp <= 100) {
                    $mitigation_percent = $mp;
                }
            }
            if (isset($m0['planned_mitigation_percent'])) {
                $pmp = (int) $m0['planned_mitigation_percent'];
                if ($pmp >= 0 && $pmp <= 100) {
                    $planned_mitigation_percent = $pmp;
                }
            }
        }
    }

    return mitigation_standard_details_before_controls_callback(
        $risk_display_id,
        $mitigation_date,
        $planning_strategy,
        $mitigation_effort,
        $mitigation_cost,
        $mitigation_owner,
        $mitigation_team,
        $planning_date,
        $security_requirements,
        $security_recommendations,
        $mitigation_percent,
        $planned_mitigation_percent
    );
}

/**
 * Callback: Current Solution + Unified Controls + What-if below Risk Flow Card (mitigation tab).
 *
 * @param array<string, mixed> $row
 */
function ce_hydration_mitigation_after_risk_flow_card_callback(
    int $risk_display_id,
    string $mode,
    array $row
): ?callable {
    if (!function_exists('display_mitigation_tab_ce_below_risk_flow_card')) {
        require_once realpath(__DIR__ . '/display.php');
    }

    $meta = ce_hydration_mitigation_meta_from_row($risk_display_id, $row);
    $mitigation_owner = $row['current_mitigation_owner'] ?? '';
    $mitigation_team = $row['current_mitigation_team'] ?? '';
    $mitigation_date = '';
    if (function_exists('get_mitigation_by_id')) {
        $mitigation = get_mitigation_by_id($risk_display_id);
        if (is_array($mitigation) && isset($mitigation[0]) && is_array($mitigation[0])) {
            $m0 = $mitigation[0];
            $mitigation_owner = $m0['current_mitigation_owner'] ?? $mitigation_owner;
            $mitigation_team = $m0['current_mitigation_team'] ?? $mitigation_team;
            $mitigation_date = function_exists('format_date')
                ? format_date($m0['submission_date'] ?? '')
                : (string) ($m0['submission_date'] ?? '');
        }
    }

    return static function () use ($risk_display_id, $mode, $meta, $mitigation_owner, $mitigation_team, $mitigation_date): void {
        $include_controls = true;
        if (!function_exists('risk_mitigation_subtabs_enabled')) {
            $treatmentUi = realpath(__DIR__ . '/risk_treatment_ui.php');
            if ($treatmentUi !== false) {
                require_once $treatmentUi;
            }
        }
        if (function_exists('risk_mitigation_subtabs_enabled') && risk_mitigation_subtabs_enabled()) {
            $include_controls = false;
        }

        display_mitigation_tab_ce_below_risk_flow_card(
            $risk_display_id,
            $meta['mitigation_controls'],
            $meta['mitigation_id'],
            $mode,
            $meta['current_solution'],
            $meta['current_likelihood'],
            $meta['current_impact'],
            $meta['mitigation_percent'],
            null,
            null,
            false,
            [],
            null,
            $mitigation_owner,
            $mitigation_team,
            $mitigation_date,
            $include_controls
        );
    };
}

/**
 * Callback: Target meta + planned controls below Risk Flow Card (target tab).
 *
 * @param array<string, mixed> $row
 */
function ce_hydration_target_after_risk_flow_card_callback(
    int $risk_display_id,
    string $mode,
    array $row,
    string $mitigation_controls,
    int $mitigation_id
): ?callable {
    if (!function_exists('display_target_tab_ce_below_risk_flow_card')) {
        require_once realpath(__DIR__ . '/display.php');
    }

    $planning_strategy = '';
    $target_owner = '';
    $target_team = '';
    $security_recommendations = '';
    $security_requirements = '';
    if (function_exists('get_mitigation_by_id')) {
        $mitigation = get_mitigation_by_id($risk_display_id);
        if (is_array($mitigation) && isset($mitigation[0]) && is_array($mitigation[0])) {
            $m0 = $mitigation[0];
            $planning_strategy = $m0['planning_strategy'] ?? $planning_strategy;
            if (function_exists('ownership_get_mitigation_owner')) {
                $target_owner = ownership_get_mitigation_owner($m0, CE_OWNERSHIP_LIFECYCLE_TARGET);
            } else {
                $target_owner = $m0['target_mitigation_owner'] ?? $target_owner;
            }
            $target_team = $m0['target_mitigation_team'] ?? $target_team;
            $security_recommendations = $m0['security_recommendations'] ?? $security_recommendations;
            $security_requirements = $m0['security_requirements'] ?? $security_requirements;
        }
    }

    if (!function_exists('risk_treatment_subtabs_enabled')) {
        require_once realpath(__DIR__ . '/risk_treatment_ui.php');
    }
    if (risk_treatment_subtabs_enabled()) {
        return risk_treatment_target_after_risk_flow_card_callback(
            $risk_display_id,
            $mode,
            $security_recommendations,
            $security_requirements
        );
    }

    return static function () use (
        $risk_display_id,
        $mitigation_controls,
        $mitigation_id,
        $mode,
        $row,
        $planning_strategy,
        $target_owner,
        $target_team,
        $security_recommendations,
        $security_requirements
    ): void {
        display_target_tab_ce_below_risk_flow_card(
            $risk_display_id,
            $mitigation_controls,
            $mitigation_id,
            $mode,
            $planning_strategy,
            $target_owner,
            $target_team,
            $security_recommendations,
            $security_requirements,
            $row['target_likelihood'] ?? null,
            $row['target_impact'] ?? null
        );
    };
}

/**
 * GET JSON risk scores (hydration).
 */
function api_ce_hydrate_risk_scores()
{
    global $lang, $escaper;

    $risk_id = (int) ($_GET['risk_id'] ?? $_GET['id'] ?? 0);
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid id.'), null);
    }

    if (function_exists('api_guard_risk_view')) {
        api_guard_risk_view($risk_id);
    } elseif (!check_risk_access_permission($risk_id)) {
        return json_response(403, $escaper->escapeHtml($lang['NoPermission'] ?? 'Permission denied.'), null);
    }

    $GLOBALS['ce_deferral_force_compute'] = true;
    $GLOBALS['ce_light_render'] = false;
    if (function_exists('ce_render_safe_disable')) {
        ce_render_safe_disable();
    }

    ce_hydration_preload_for_risk($risk_id);

    if (!function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $scores = get_risk_scores($risk_id);

    return json_response(200, '', [
        'risk_id' => $risk_id,
        'scores' => $scores === false ? null : $scores,
    ]);
}

/**
 * GET HTML fragment for a deferred section or tab pane.
 */
function api_ce_hydrate_panel()
{
    global $lang, $escaper;

    $risk_id = (int) ($_GET['risk_id'] ?? $_GET['id'] ?? 0);
    $section = (string) ($_GET['section'] ?? 'summary');
    $tab = (string) ($_GET['tab'] ?? $_GET['tab_context'] ?? 'target_risk');
    $mode = (string) ($_GET['mode'] ?? 'view');
    $status = (string) ($_GET['status'] ?? ($tab === 'target_risk' ? 'planned' : 'current'));
    $action = (string) ($_GET['action'] ?? '');

    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid id.'), null);
    }

    if (function_exists('api_guard_risk_view')) {
        api_guard_risk_view($risk_id);
    } elseif (!check_risk_access_permission($risk_id)) {
        return json_response(403, $escaper->escapeHtml($lang['NoPermission'] ?? 'Permission denied.'), null);
    }

    $row = ce_hydration_risk_row($risk_id);
    if ($row === null) {
        return json_response(404, $escaper->escapeHtml($lang['RiskIdDoesNotExist'] ?? 'Risk not found.'), null);
    }

    $GLOBALS['ce_deferral_force_compute'] = true;
    $GLOBALS['ce_light_render'] = false;
    if (function_exists('ce_render_safe_disable')) {
        ce_render_safe_disable();
    }

    if (!function_exists('ce_compute_deferral_bootstrap')) {
        require_once realpath(__DIR__ . '/ce_compute_deferral.php');
    }
    ce_active_tab_set($tab, $action);
    ce_render_context_push($tab);

    ce_hydration_preload_for_risk($risk_id);

    $mitigation_meta = ce_hydration_mitigation_meta_from_row($risk_id, $row);
    $mitigation_controls = $mitigation_meta['mitigation_controls'];
    $mitigation_id = $mitigation_meta['mitigation_id'];

    $html = '';
    ob_start();
    if ($section === 'summary') {
        $after_card = null;
        if ($tab === 'target_risk') {
            $after_card = ce_hydration_target_after_risk_flow_card_callback(
                $risk_id,
                $mode,
                $row,
                $mitigation_controls,
                $mitigation_id
            );
        } elseif ($tab === 'mitigation') {
            $after_card = ce_hydration_mitigation_after_risk_flow_card_callback($risk_id, $mode, $row);
        }

        ce_hydration_render_summary_section(
            $risk_id,
            $mitigation_controls,
            $mitigation_id,
            $tab,
            $mode,
            $status,
            $after_card
        );
    } elseif ($section === 'controls') {
        if (!function_exists('display_mitigation_tab_ce_footer')) {
            require_once realpath(__DIR__ . '/display.php');
        }
        if ($tab === 'target_risk') {
            display_target_tab_ce_footer($risk_id, $mitigation_controls, $mitigation_id, $mode);
        } else {
            display_mitigation_tab_ce_footer(
                $risk_id,
                $mitigation_controls,
                $mitigation_id,
                $status,
                $mode
            );
        }
    } elseif ($section === 'intelligence') {
        ce_hydration_render_intelligence_section(
            $risk_id,
            $tab,
            $mode,
            $status,
            $action,
            $mitigation_controls,
            $mitigation_id
        );
    } elseif ($section === 'tab') {
        ce_hydration_render_tab_fragment($risk_id, $tab, $mode, $action, $row);
    } else {
        ob_end_clean();
        ce_render_context_pop();

        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
    }
    $html = (string) ob_get_clean();
    ce_render_context_pop();

    $payload = ['risk_id' => $risk_id, 'section' => $section, 'tab' => $tab, 'html' => $html];
    if (!function_exists('ce_state_reconcile_hydrate_payload')) {
        require_once realpath(__DIR__ . '/ce_state_reconcile.php');
    }
    if (ce_state_reconcile_enabled()) {
        $payload = array_merge($payload, ce_state_reconcile_hydrate_payload($risk_id, $tab, $status, $mode));
    }

    return json_response(200, '', $payload);
}

/**
 * Render heavy CE blocks for an inactive tab pane.
 *
 * @param array<string, mixed> $row
 */
function ce_hydration_render_tab_fragment(
    int $risk_id,
    string $tab,
    string $mode,
    string $action,
    array $row
): void {
    if (!function_exists('display_mitigation_tab_ce_footer')) {
        require_once realpath(__DIR__ . '/display.php');
    }

    $mitigation_meta = ce_hydration_mitigation_meta_from_row($risk_id, $row);
    $mitigation_controls = $mitigation_meta['mitigation_controls'];
    $mitigation_id = $mitigation_meta['mitigation_id'];

    if ($tab === 'mitigation') {
        $after_card = ce_hydration_mitigation_after_risk_flow_card_callback($risk_id, $mode, $row);
        ce_hydration_render_summary_section(
            $risk_id,
            $mitigation_controls,
            $mitigation_id,
            'mitigation',
            $mode,
            'current',
            $after_card
        );
        display_mitigation_tab_ce_footer($risk_id, $mitigation_controls, $mitigation_id, 'current', $mode);
    } elseif ($tab === 'target_risk') {
        $after_card = ce_hydration_target_after_risk_flow_card_callback(
            $risk_id,
            $mode,
            $row,
            $mitigation_controls,
            $mitigation_id
        );
        ce_hydration_render_summary_section(
            $risk_id,
            $mitigation_controls,
            $mitigation_id,
            'target_risk',
            $mode,
            'planned',
            $after_card
        );
        display_target_tab_ce_footer($risk_id, $mitigation_controls, $mitigation_id, $mode);
    }
}

/**
 * Emit a deferred intelligence placeholder (analytics, DI, optimization, etc.).
 */
function ce_hydration_maybe_emit_intelligence_placeholder(
    int $risk_id,
    string $tab,
    string $mode,
    string $intel_action,
    array $extra = []
): bool {
    if (!ce_hydration_should_defer_intelligence($mode)) {
        return false;
    }

    $extra['action'] = $intel_action;
    ce_hydration_emit_section_placeholder('intelligence', $risk_id, $tab, $mode, $extra);

    return true;
}

/**
 * Render deferred intelligence / analytics blocks (hydration endpoint).
 */
function ce_hydration_render_intelligence_section(
    int $risk_id,
    string $tab,
    string $mode,
    string $status,
    string $intel_action,
    $mitigation_controls,
    int $mitigation_id
): void {
    global $lang;

    if ($intel_action === 'summary-intel') {
        if (!function_exists('ce_render_summary_intelligence_panels')) {
            require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
        }
        $tab_context = $tab === 'target_risk' ? 'target_risk' : 'mitigation';
        if (!function_exists('ce_ui_should_render_summary_intelligence')) {
            require_once realpath(__DIR__ . '/ce_ui/ce_ui_feature_flags.php');
        }
        if (ce_ui_should_render_summary_intelligence($tab_context)) {
            ce_render_summary_intelligence_panels(
                $risk_id,
                false,
                $mitigation_controls,
                $mitigation_id,
                $mode,
                $status,
                $tab_context
            );
        }

        return;
    }

    if ($intel_action === 'mitigation-treatment-extras') {
        if (!function_exists('risk_treatment_show_decision_intelligence_tab')) {
            require_once realpath(__DIR__ . '/risk_treatment_ui.php');
        }
        if (risk_treatment_show_decision_intelligence_tab()) {
            if (!function_exists('ce_render_intel_collapsible_panel')) {
                require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
            }
            echo "<div id='treatment-decision' data-treatment-panel='decision' class='treatment-decision-intel'>\n";
            ce_render_intel_collapsible_panel(
                'decision-intelligence',
                $risk_id,
                $lang['DecisionIntelligence'] ?? 'Decision Intelligence',
                static function () use ($risk_id): void {
                    display_mitigation_decision_intelligence_section($risk_id);
                }
            );
            echo "</div>\n";
        }
        display_mitigation_risk_simulation_panel($risk_id);
        if (!function_exists('ce_render_summary_intelligence_panels')) {
            require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
        }
        if (!function_exists('ce_ui_should_render_summary_intelligence')) {
            require_once realpath(__DIR__ . '/ce_ui/ce_ui_feature_flags.php');
        }
        if (ce_ui_should_render_summary_intelligence('mitigation')) {
            ce_render_summary_intelligence_panels(
                $risk_id,
                false,
                $mitigation_controls,
                $mitigation_id,
                $mode,
                'current',
                'mitigation'
            );
        }

        return;
    }

    if ($intel_action === 'target-treatment-extras') {
        if (!function_exists('ce_render_risk_target_analytics_panels')) {
            require_once realpath(__DIR__ . '/../modules/risk/display.php');
        }
        ce_render_risk_target_analytics_panels($risk_id);

        if (!function_exists('risk_treatment_show_decision_intelligence_tab')) {
            require_once realpath(__DIR__ . '/risk_treatment_ui.php');
        }
        if (risk_treatment_show_decision_intelligence_tab()) {
            if (!function_exists('ce_render_intel_collapsible_panel')) {
                require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
            }
            $decision_label = $lang['DecisionIntelligence'] ?? 'Decision Intelligence';
            echo "<div id='treatment-decision' data-treatment-panel='decision' class='treatment-decision-intel'>\n";
            ce_render_intel_collapsible_panel(
                'decision-intelligence',
                $risk_id,
                $decision_label,
                static function () use ($risk_id): void {
                    display_treatment_decision_intelligence_section($risk_id);
                }
            );
            echo "</div>\n";
        }

        if (!function_exists('ce_render_summary_intelligence_panels')) {
            require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
        }
        if (!function_exists('ce_ui_should_render_summary_intelligence')) {
            require_once realpath(__DIR__ . '/ce_ui/ce_ui_feature_flags.php');
        }
        if (ce_ui_should_render_summary_intelligence('target_risk')) {
            ce_render_summary_intelligence_panels(
                $risk_id,
                false,
                $mitigation_controls,
                $mitigation_id,
                $mode,
                'planned',
                'target_risk'
            );
        }

        return;
    }

    if ($intel_action === 'target-below-card-extras') {
        if (!function_exists('ce_render_risk_target_analytics_panels')) {
            require_once realpath(__DIR__ . '/../modules/risk/display.php');
        }
        ce_render_risk_target_analytics_panels($risk_id);

        if (!function_exists('ce_render_target_lifecycle_workflow_panels')) {
            require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
        }
        $can_edit_proposals = function_exists('has_permission') && has_permission('plan_mitigations');
        ce_render_target_lifecycle_workflow_panels($risk_id, $can_edit_proposals);

        if (!function_exists('ce_render_target_supplementary_plan_panels')) {
            require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
        }
        ce_render_target_supplementary_plan_panels($risk_id, $mitigation_controls, $mitigation_id);

        return;
    }

    if ($intel_action === 'planning-nested') {
        if (!function_exists('ce_render_target_planning_nested_intelligence_panels')) {
            require_once realpath(__DIR__ . '/ce_ui/ce_simulation_unified_panel.php');
        }
        ce_render_target_planning_nested_intelligence_panels(
            $risk_id,
            $mode,
            $mitigation_controls,
            $mitigation_id
        );

        return;
    }

    if ($intel_action === 'controls-audit') {
        $internal_id = function_exists('risk_parse_input_id') ? risk_parse_input_id($risk_id) : 0;
        if ($internal_id > 0) {
            if (!function_exists('ce_governance_render_risk_audit_panel')) {
                require_once realpath(__DIR__ . '/ce_governance.php');
            }
            echo "<div class='ce-intelligence-panels ce-intelligence-panels--nested'>";
            ce_governance_render_risk_audit_panel($internal_id, $risk_id, 'current');
            echo '</div>';
        }
    }
}
