<?php

require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Treatment tab UI — Target Risk / Controls / Decision Intelligence as stacked panels.
 */

require_once realpath(__DIR__ . '/risk_target_treatment.php');
require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
require_once realpath(__DIR__ . '/ce_ui/ce_ui_feature_flags.php');
require_once realpath(__DIR__ . '/ce_ui/ce_control_recommendations_panel.php');

function risk_treatment_subtabs_enabled(): bool
{
    return function_exists('risk_target_treatment_schema_ready') && risk_target_treatment_schema_ready();
}

/**
 * @return array<string, mixed>
 */
function risk_treatment_capabilities_for_display(int $risk_display_id): array
{
    $internal = risk_parse_input_id($risk_display_id);
    $strategy = risk_treatment_get_strategy($internal);

    return risk_treatment_ui_capabilities($strategy);
}

function risk_treatment_strategy_banner_line(int $risk_display_id): string
{
    global $lang;

    $caps = risk_treatment_capabilities_for_display($risk_display_id);
    $labels = risk_target_treatment_labels();
    $current_strategy_name = $labels[$caps['strategy'] ?? RISK_TREATMENT_MITIGATE] ?? ($caps['strategy'] ?? 'mitigate');
    $banner_text = trim((string) ($caps['banner'] ?? ''));
    $banner_line = ($lang['TreatmentStrategyBannerPrefix'] ?? 'Strategy') . ': ' . $current_strategy_name;
    if ($banner_text !== '') {
        $banner_line .= ' — ' . $banner_text;
    }

    return $banner_line;
}

/**
 * Emit ultra-compact status bar styles once per request.
 */
function risk_mitigation_status_bar_emit_styles_once(): void
{
    static $emitted = false;
    if ($emitted) {
        return;
    }
    $emitted = true;

    echo <<<'CSS'
<style id="risk-status-bar-styles">
.risk-status-bar {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  padding: 4px 8px;
  background: #f8f9fb;
  border: 1px solid #e5e7eb;
  border-radius: 6px;
  height: 28px;
  margin: 0;
  box-sizing: border-box;
  flex: 0 1 auto;
  max-width: 100%;
}
.risk-tab-title-heading .risk-status-bar {
  margin-left: 0;
}
.risk-status-bar .badge {
  padding: 2px 8px;
  border-radius: 999px;
  font-weight: 500;
  font-size: 11px;
  line-height: 1.4;
  border: 0;
}
.risk-status-bar .badge-strategy {
  background: #e0f2fe;
  color: #0369a1;
}
.risk-status-bar .badge-import {
  background: #fef3c7;
  color: #92400e;
}
.risk-status-bar .badge-ce-off {
  background: #e5e7eb;
  color: #374151;
}
.risk-status-bar .dot {
  color: #9ca3af;
  user-select: none;
}
.risk-status-bar .info-icon {
  margin-left: 4px;
  cursor: help;
  color: #6b7280;
  font-style: normal;
  line-height: 1;
  flex-shrink: 0;
}
.risk-status-bar .risk-status-bar-cta {
  margin-left: 4px;
  padding: 0;
  border: 0;
  background: transparent;
  color: #0369a1;
  font-size: 12px;
  font-weight: 500;
  text-decoration: underline;
  cursor: pointer;
}
.risk-status-bar .risk-status-bar-cta:hover {
  color: #075985;
}
.risk-status-bar a.badge-strategy {
  text-decoration: none;
}
.risk-status-bar a.badge-strategy:hover {
  filter: brightness(0.97);
}
</style>
CSS;
}

/**
 * Compact strategy label for the Mitigation status bar.
 */
function risk_mitigation_status_bar_strategy_label(string $strategy): string
{
    global $lang;

    $strategy = function_exists('risk_target_treatment_normalize')
        ? risk_target_treatment_normalize($strategy)
        : strtolower(trim($strategy));

    if ($strategy === RISK_TREATMENT_MITIGATE) {
        return $lang['RiskStatusBarTarget'] ?? 'Target';
    }

    $labels = function_exists('risk_target_treatment_labels') ? risk_target_treatment_labels() : [];

    return $labels[$strategy] ?? ucfirst($strategy);
}

/**
 * Ultra-compact Mitigation Current status bar (replaces stacked strategy / CE / import banners).
 *
 * @return string HTML (empty when nothing to show). When $echo is true, also prints the HTML.
 */
function risk_mitigation_render_status_bar(int $risk_display_id, bool $echo = true): string
{
    global $lang, $escaper;

    if ($risk_display_id <= 0) {
        return '';
    }

    if (!function_exists('ce_ui_is_active')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
    }
    if (!ce_ui_is_active()) {
        return '';
    }
    if (!function_exists('ce_mitigation_unified_ui_enabled')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    if (!ce_mitigation_unified_ui_enabled()) {
        return '';
    }

    $internal_id = function_exists('get_internal_risk_id')
        ? (int) get_internal_risk_id($risk_display_id)
        : risk_parse_input_id($risk_display_id);
    if ($internal_id <= 0) {
        return '';
    }

    if (!function_exists('risk_import_mode_is_imported')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }
    if (!function_exists('risk_import_hybrid_can_convert_to_ce')) {
        require_once realpath(__DIR__ . '/risk_import_li_hybrid.php');
    }

    $strategy = risk_treatment_get_strategy($internal_id);
    $show_strategy = risk_treatment_subtabs_enabled();
    $import_mode = risk_import_mode_is_imported($internal_id);
    $ce_off = risk_import_hybrid_can_convert_to_ce($internal_id);

    if (!$show_strategy && !$import_mode && !$ce_off) {
        return '';
    }

    static $emitted = [];
    if (isset($emitted[$risk_display_id])) {
        return '';
    }
    $emitted[$risk_display_id] = true;

    risk_mitigation_status_bar_emit_styles_once();

    $parts = [];
    if ($show_strategy) {
        $strategy_label = risk_mitigation_status_bar_strategy_label($strategy);
        $parts[] = "<a href='#' class='badge badge-strategy treatment-strategy-goto-treatment-tab'"
            . " data-strategy='" . $escaper->escapeHtml($strategy) . "'"
            . " title='" . $escaper->escapeHtml($lang['TargetTreatmentStrategy'] ?? 'Target Treatment Strategy') . "'>"
            . $escaper->escapeHtml($strategy_label)
            . '</a>';
    }
    if ($import_mode) {
        $parts[] = "<span class='badge badge-import'>"
            . $escaper->escapeHtml($lang['RiskStatusBarImportMode'] ?? 'Import Mode')
            . '</span>';
    }
    if ($ce_off) {
        $parts[] = "<span class='badge badge-ce-off'>"
            . $escaper->escapeHtml($lang['RiskStatusBarCeOff'] ?? 'CE Off')
            . '</span>';
    }

    if ($parts === []) {
        return '';
    }

    $joined = implode("<span class='dot' aria-hidden='true'>•</span>", $parts);
    $tooltip = $lang['RiskStatusBarImportTooltip']
        ?? 'Scores are preserved from import. Control-based recalculation is disabled.';

    $html = "<div class='risk-status-bar' role='status' data-risk-id='" . (int) $risk_display_id . "'>"
        . $joined;

    if ($import_mode || $ce_off) {
        $html .= "<span class='info-icon' tabindex='0' data-bs-toggle='tooltip' data-bs-placement='top'"
            . " title='" . $escaper->escapeHtml($tooltip) . "'"
            . " aria-label='" . $escaper->escapeHtml($tooltip) . "'>ⓘ</span>";
    }

    if ($ce_off) {
        if (!function_exists('risk_import_mode_render_convert_status_cta')) {
            require_once realpath(__DIR__ . '/risk_import_mode.php');
        }
        $html .= risk_import_mode_render_convert_status_cta($risk_display_id, $internal_id);
    }

    $html .= '</div>';

    if ($echo) {
        echo $html;
    }

    return $html;
}

/**
 * @deprecated Replaced by risk_mitigation_render_status_bar().
 */
function risk_treatment_render_strategy_banner(int $risk_display_id, bool $show_treatment_link = false, string $context = 'treatment'): void
{
    if ($context === 'mitigation') {
        risk_mitigation_render_status_bar($risk_display_id);
    }
}

/**
 * Mitigation Current status bar (formerly stacked strategy banner).
 */
function risk_treatment_render_mitigation_strategy_banner(int $risk_display_id): void
{
    risk_mitigation_render_status_bar($risk_display_id);
}

function risk_treatment_show_decision_intelligence_tab(): bool
{
    if (!function_exists('ce_ai_risk_decision_panel_user_can_view')) {
        $panelUi = realpath(__DIR__ . '/ce_ai/ce_risk_decision_panel_ui.php');
        if ($panelUi === false) {
            return false;
        }
        require_once $panelUi;
    }

    return function_exists('ce_ai_risk_decision_panel_user_can_view')
        && ce_ai_risk_decision_panel_user_can_view();
}

function risk_treatment_render_subtab_nav(int $risk_display_id, string $active = 'target'): void
{
    global $lang, $escaper;

    $caps = risk_treatment_capabilities_for_display($risk_display_id);
    $caps_json = htmlspecialchars(json_encode($caps, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');

    // Keep .treatment-subtabs for JS capability hooks; layout is stacked panels (not tabs).
    echo "
        <div class='treatment-stacked-panels treatment-subtabs mb-3'
            data-treatment-capabilities='" . $caps_json . "'
            data-risk-id='" . (int) $risk_display_id . "'>
    ";
}

/**
 * @param string      $pane_id  target|controls|decision
 * @param bool        $active   unused for panels (kept for call-site compatibility)
 * @param string|null $title    panel heading
 * @param bool        $visible  when false, panel starts hidden (e.g. Controls for non-mitigate)
 */
function risk_treatment_render_subtab_pane_open(
    string $pane_id,
    bool $active = true,
    ?string $title = null,
    bool $visible = true
): void {
    global $escaper;

    $id = htmlspecialchars($pane_id, ENT_QUOTES, 'UTF-8');
    $hidden = $visible ? '' : ' d-none';
    echo "<section class='treatment-panel border rounded p-3 mb-3 bg-white" . $hidden . "' id='treatment-" . $id . "' data-treatment-panel='" . $id . "'>\n";
    if ($title !== null && $title !== '') {
        echo "<h5 class='h6 fw-semibold mb-3 treatment-panel-title'>" . $escaper->escapeHtml($title) . "</h5>\n";
    }
}

function risk_treatment_render_subtab_pane_close(): void
{
    echo "</section>\n";
}

function risk_treatment_render_subtab_shell_close(): void
{
    echo "</div><!-- .treatment-stacked-panels -->\n";
}

function risk_treatment_render_controls_empty_state(): void
{
    global $lang, $escaper;

    echo "
        <div class='text-muted small py-4 text-center treatment-controls-empty'>
            " . $escaper->escapeHtml($lang['TreatmentControlsNotAvailable'] ?? 'Controls are only available when treatment strategy is Mitigate.') . "
        </div>
    ";
}

/**
 * Suggested Controls, implementation/recommended panels
 * (rendered outside Edit planned CE; no Controls frame).
 */
function display_treatment_controls_section(
    int $risk_id,
    $mitigation_controls,
    int $mitigation_id,
    string $mode
): void {
    if (!function_exists('ce_ui_is_active')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
    }
    if (!ce_ui_is_active() || !function_exists('ce_mitigation_unified_ui_enabled')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    if (!ce_ui_is_active() || !ce_mitigation_unified_ui_enabled()) {
        return;
    }

    $caps = risk_treatment_capabilities_for_display($risk_id);
    if (empty($caps['allow_controls'])) {
        return;
    }

    if (!function_exists('ce_render_target_lifecycle_workflow_panels')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    $can_edit_proposals = function_exists('has_permission') && has_permission('plan_mitigations');
    ce_render_target_lifecycle_workflow_panels($risk_id, $can_edit_proposals);

    if (!function_exists('ce_render_target_supplementary_plan_panels')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    ce_render_target_supplementary_plan_panels($risk_id, $mitigation_controls, $mitigation_id);
}

/**
 * Edit planned control effectiveness (outside the Controls frame).
 */
function display_treatment_planned_ce_panel(
    int $risk_id,
    $mitigation_controls,
    int $mitigation_id,
    string $mode
): void {
    if (!function_exists('ce_ui_is_active')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
    }
    if (!ce_ui_is_active() || !function_exists('ce_mitigation_unified_ui_enabled')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    if (!ce_ui_is_active() || !ce_mitigation_unified_ui_enabled()) {
        return;
    }

    $caps = risk_treatment_capabilities_for_display($risk_id);
    if (empty($caps['allow_controls'])) {
        return;
    }

    if (!function_exists('display_target_unified_controls_panel')) {
        require_once realpath(__DIR__ . '/ce_target_planning_controls.php');
    }

    display_target_unified_controls_panel($risk_id, $mitigation_controls, $mitigation_id, $mode);
    if ($mode === 'edit') {
        display_mitigation_controls_script();
    }
}

/**
 * Decision Intelligence sub-tab content (AI advisor / simulation / feedback).
 */
function display_treatment_decision_intelligence_section(int $risk_id): void
{
    if (!function_exists('ce_maybe_render_embedded_ai_decision_panel')) {
        $panelUi = realpath(__DIR__ . '/ce_ai/ce_risk_decision_panel_ui.php');
        if ($panelUi === false) {
            return;
        }
        require_once $panelUi;
    }

    if (!function_exists('ce_maybe_render_embedded_ai_decision_panel')
        || !ce_ai_risk_decision_panel_user_can_view()) {
        return;
    }

    $scores = false;
    if (!function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    if (function_exists('get_risk_scores')) {
        $scores = get_risk_scores($risk_id);
    }

    echo "<div class='treatment-decision-pane' data-risk-id='" . (int) $risk_id . "'>";
    ce_maybe_render_embedded_ai_decision_panel($risk_id, $scores !== false ? $scores : false, 'treatment');
    echo '</div>';
}

/**
 * Decision Intelligence on Mitigation tab (separate DOM instance from Treatment).
 */
function display_mitigation_decision_intelligence_section(int $risk_id): void
{
    if (!function_exists('ce_maybe_render_embedded_ai_decision_panel')) {
        $panelUi = realpath(__DIR__ . '/ce_ai/ce_risk_decision_panel_ui.php');
        if ($panelUi === false) {
            return;
        }
        require_once $panelUi;
    }

    if (!function_exists('ce_maybe_render_embedded_ai_decision_panel')
        || !ce_ai_risk_decision_panel_user_can_view()) {
        return;
    }

    $scores = false;
    if (!function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    if (function_exists('get_risk_scores')) {
        $scores = get_risk_scores($risk_id);
    }

    echo "<div class='mitigation-decision-pane' data-risk-id='" . (int) $risk_id . "'>";
    ce_maybe_render_embedded_ai_decision_panel($risk_id, $scores !== false ? $scores : false, 'mitigation');
    echo '</div>';
}

/**
 * Whether Mitigation main tab uses Risk / Controls / Decision Intelligence sub-tabs.
 */
function risk_mitigation_subtabs_enabled(): bool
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
    if (!ce_mitigation_unified_ui_enabled()) {
        return false;
    }

    return risk_treatment_subtabs_enabled();
}

function risk_mitigation_render_subtab_nav(int $risk_display_id, string $active = 'risk'): void
{
    // Keep .mitigation-subtabs as a compatibility hook, but render the
    // former tabs as vertically stacked panels.
    echo "
        <div class='mitigation-stacked-panels mitigation-subtabs'
            data-risk-id='" . (int) $risk_display_id . "'>
    ";
}

function risk_mitigation_render_subtab_pane_open(
    string $pane_id,
    bool $active,
    ?string $title = null
): void
{
    global $escaper;

    $id = htmlspecialchars($pane_id, ENT_QUOTES, 'UTF-8');
    echo "<section class='mitigation-panel border rounded p-3 mb-3 bg-white' id='mitigation-" . $id
        . "' data-mitigation-panel='" . $id . "'>\n";
    if ($title !== null && $title !== '') {
        echo "<h5 class='h6 fw-semibold mb-3 mitigation-panel-title'>"
            . $escaper->escapeHtml($title) . "</h5>\n";
    }
}

function risk_mitigation_render_subtab_pane_close(): void
{
    echo "</section>\n";
}

function risk_mitigation_render_subtab_shell_close(): void
{
    echo "</div><!-- .mitigation-stacked-panels -->\n";
}

/**
 * Current control-effectiveness editor.
 */
function display_mitigation_subtab_controls_section(
    int $risk_id,
    $mitigation_controls,
    int $mitigation_id,
    string $mode,
    array $active_fields = []
): void {
    if (!function_exists('display_mitigation_unified_controls_panel')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }

    $show_controls_table = true;
    foreach ($active_fields as $field) {
        $name = $field['name'] ?? '';
        if ($name === 'MitigationControlsList' || $name === 'MitigationControls') {
            $show_controls_table = false;
            break;
        }
    }

    if (!$show_controls_table) {
        return;
    }

    display_mitigation_unified_controls_panel(
        $risk_id,
        $mitigation_controls,
        $mitigation_id,
        $mode,
        null,
        'current'
    );
    if ($mode === 'edit') {
        display_mitigation_controls_script();
    }
}

/**
 * Current-risk simulation panel, rendered outside Current Risk.
 */
function display_mitigation_risk_simulation_panel(int $risk_id): void
{
    if (!function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    $whatif_scores = get_risk_scores($risk_id);
    if ($whatif_scores !== false && function_exists('ce_render_whatif_panel')) {
        echo "<div class='mitigation-whatif-below-panel'>";
        ce_render_whatif_panel(
            $whatif_scores,
            'current',
            'mitigation-ce-unified-r' . $risk_id,
            false
        );
        echo '</div>';
    }
}

/**
 * Render Mitigation Risk tab with Risk / Controls / Decision Intelligence sub-tabs.
 *
 * @param callable $after_risk_meta Receives no args; renders owner/solution below risk flow (no controls).
 */
function risk_mitigation_render_unified_subtabs(
    int $risk_id,
    $mitigation_controls,
    int $mitigation_id,
    string $mode,
    callable $after_risk_meta,
    array $active_fields = []
): void {
    global $lang;

    if (!function_exists('display_mitigation_tab_ce_summary_top')) {
        require_once realpath(__DIR__ . '/display.php');
    }

    risk_mitigation_render_subtab_nav($risk_id, 'risk');

    risk_mitigation_render_subtab_pane_open(
        'risk',
        true,
        null
    );
    display_mitigation_tab_ce_summary_top($risk_id, $mitigation_controls, $mitigation_id, $mode, $after_risk_meta);
    echo "<div id='mitigation-controls' class='mitigation-controls-current-risk' data-mitigation-panel='controls'>\n";
    display_mitigation_subtab_controls_section($risk_id, $mitigation_controls, $mitigation_id, $mode, $active_fields);
    echo "</div>\n";
    risk_mitigation_render_subtab_pane_close();

    if (!function_exists('ce_hydration_maybe_emit_intelligence_placeholder')) {
        require_once realpath(__DIR__ . '/ce_hydration.php');
    }
    if (!ce_hydration_maybe_emit_intelligence_placeholder($risk_id, 'mitigation', $mode, 'mitigation-treatment-extras', [
        'status' => 'current',
    ])) {
        if (risk_treatment_show_decision_intelligence_tab()) {
            if (!function_exists('ce_render_intel_collapsible_panel')) {
                require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
            }

            // Keep the Decision Intelligence mount point for its client-side code
            // and use the same collapsible chrome as Target risk degradation policy.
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

        // Render degradation policy through Control optimization outside Current
        // Risk and after Decision Intelligence / Risk simulation.
        if (!function_exists('ce_render_summary_intelligence_panels')) {
            require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
        }
        // FEATURE FLAG (P0.1): intelligence on primary tab only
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
    }

    risk_mitigation_render_subtab_shell_close();
}

/**
 * Target Risk sub-tab: strategy + solution/plan + supporting docs directly below the risk flow card.
 */
function risk_treatment_target_after_risk_flow_card_callback(
    int $risk_id,
    string $mode,
    $target_solution,
    $target_plan
): callable {
    if (!function_exists('display_target_treatment_strategy_view')) {
        require_once realpath(__DIR__ . '/display.php');
    }

    return static function () use ($risk_id, $mode, $target_solution, $target_plan): void {
        if ($mode === 'edit') {
            display_target_treatment_strategy_edit($risk_id);
            display_target_solution_plan_section_edit($target_solution, $target_plan);
            display_target_supporting_documentation_section($risk_id, 'edit');
        } else {
            display_target_treatment_strategy_view($risk_id);
            display_target_solution_plan_section_view($target_solution, $target_plan);
            display_target_supporting_documentation_section($risk_id, 'view');
        }
    };
}

/**
 * Render unified Target Risk tab: planned CE + related sections (no Controls frame).
 */
function risk_treatment_render_unified_tab(
    int $risk_id,
    $mitigation_controls,
    $mitigation_id,
    string $mode,
    $planning_strategy,
    $mitigation_owner,
    $mitigation_team,
    $target_solution,
    $target_plan,
    $target_likelihood = null,
    $target_impact = null
): void {
    global $lang;

    if (!function_exists('display_target_tab_ce_summary_top')) {
        require_once realpath(__DIR__ . '/display.php');
    }

    $caps = risk_treatment_capabilities_for_display($risk_id);
    $show_controls = !empty($caps['show_controls_tab']);
    $decision_label = $lang['DecisionIntelligence'] ?? 'Decision Intelligence';

    risk_treatment_render_subtab_nav($risk_id, 'target');

    risk_treatment_render_subtab_pane_open('target', true, null, true);
    $after_card = risk_treatment_target_after_risk_flow_card_callback(
        $risk_id,
        $mode,
        $target_solution,
        $target_plan
    );
    display_target_tab_ce_summary_top($risk_id, $mitigation_controls, (int) $mitigation_id, $mode, $after_card);

    // Mitigate-only sections (planned CE + suggestions/plans/docs) share visibility scope.
    $scope_hidden = $show_controls ? '' : ' d-none';
    echo "<div id='treatment-controls-scope' data-treatment-controls-scope='1' class='treatment-controls-scope"
        . $scope_hidden . "'>\n";

    display_treatment_planned_ce_panel($risk_id, $mitigation_controls, (int) $mitigation_id, $mode);
    display_treatment_controls_section($risk_id, $mitigation_controls, (int) $mitigation_id, $mode);

    // FEATURE FLAG (P1): unified Control Recommendations panel
    if (ce_use_unified_control_recommendations() && function_exists('ce_render_control_recommendations_panel')) {
        ce_render_control_recommendations_panel($risk_id, [
            'mitigation_controls' => $mitigation_controls,
            'mitigation_id' => (int) $mitigation_id,
            'mode' => $mode,
        ]);
    }

    echo "</div><!-- #treatment-controls-scope -->\n";

    risk_treatment_render_subtab_pane_close();

    if (!function_exists('ce_hydration_maybe_emit_intelligence_placeholder')) {
        require_once realpath(__DIR__ . '/ce_hydration.php');
    }
    if (!ce_hydration_maybe_emit_intelligence_placeholder($risk_id, 'target_risk', $mode, 'target-treatment-extras', [
        'status' => 'planned',
    ])) {
        if (!function_exists('ce_render_risk_target_analytics_panels')) {
            require_once realpath(__DIR__ . '/../modules/risk/display.php');
        }
        ce_render_risk_target_analytics_panels($risk_id);

        if (risk_treatment_show_decision_intelligence_tab()) {
            if (!function_exists('ce_render_intel_collapsible_panel')) {
                require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
            }
            // Keep #treatment-decision for AI panel JS; match degradation-policy intel chrome.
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

        // Degradation policy + other intel panels sit below Decision Intelligence.
        if (!function_exists('ce_render_summary_intelligence_panels')) {
            require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
        }
        // FEATURE FLAG (P0.1): intelligence on primary tab only
        if (ce_ui_should_render_summary_intelligence('target_risk')) {
            ce_render_summary_intelligence_panels(
                $risk_id,
                false,
                $mitigation_controls,
                (int) $mitigation_id,
                $mode,
                'planned',
                'target_risk'
            );
        }
    }

    risk_treatment_render_subtab_shell_close();
}
