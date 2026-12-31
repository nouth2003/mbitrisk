<?php

declare(strict_types=1);

/**
 * Unified Risk Simulation & Optimization panel (P0.2).
 *
 * Replaces separate uncertainty / Phase 6 / V2 simulation panels in the UI when enabled.
 */

require_once realpath(__DIR__ . '/ce_ui_feature_flags.php');

/**
 * @param array<string, mixed>|false $scores
 * @param array<string, mixed>       $options
 */
function ce_render_simulation_unified_panel(int $risk_id, $scores = false, array $options = []): void
{
    global $lang, $escaper;

    if ($risk_id <= 0) {
        return;
    }

    if (!function_exists('ce_render_whatif_panel') || !function_exists('ce_render_target_v2_simulation_analysis_panel')) {
        $ui = realpath(__DIR__ . '/../ce_mitigation_controls_ui.php');
        if ($ui !== false) {
            require_once $ui;
        }
    }
    if (!function_exists('ce_render_ce_uncertainty_panel')) {
        $unc = realpath(__DIR__ . '/../../modules/risk/components/ce_uncertainty_panel.php');
        if ($unc !== false) {
            require_once $unc;
        }
    }

    if (!function_exists('get_risk_scores')) {
        $scoring = realpath(__DIR__ . '/../ce_risk_scoring.php');
        if ($scoring !== false) {
            require_once $scoring;
        }
    }
    if ($scores === false && function_exists('get_risk_scores')) {
        $scores = get_risk_scores($risk_id);
    }

    $panel_id = 'ce-simulation-unified-' . (int) $risk_id;
    $title = $lang['SimulationUnifiedPanelTitle'] ?? 'Risk Simulation & Optimization';
    $tab_whatif = $lang['SimulationTabWhatIf'] ?? 'What-if';
    $tab_analysis = $lang['SimulationTabAnalysis'] ?? 'Analysis';
    $tab_optimizer = $lang['SimulationTabOptimizer'] ?? 'Optimizer';
    $phase = (string) ($options['phase'] ?? 'planned');

    ce_render_simulation_unified_styles_once();

    echo "
        <div class='panel panel-simulation-unified card border mb-0 mt-1' id='" . $escaper->escapeHtml($panel_id) . "'
            data-risk-id='" . (int) $risk_id . "'>
            <div class='card-header py-2'>
                <span class='fw-semibold'>" . $escaper->escapeHtml($title) . "</span>
            </div>
            <div class='card-body p-2'>
                <ul class='nav nav-tabs mb-2 ce-simulation-unified-tabs' role='tablist'>
                    <li class='nav-item' role='presentation'>
                        <button class='nav-link active' type='button' data-bs-toggle='tab'
                            data-bs-target='#" . $escaper->escapeHtml($panel_id) . "-whatif' role='tab'>"
        . $escaper->escapeHtml($tab_whatif) . "</button>
                    </li>
                    <li class='nav-item' role='presentation'>
                        <button class='nav-link' type='button' data-bs-toggle='tab'
                            data-bs-target='#" . $escaper->escapeHtml($panel_id) . "-analysis' role='tab'>"
        . $escaper->escapeHtml($tab_analysis) . "</button>
                    </li>
                    <li class='nav-item' role='presentation'>
                        <button class='nav-link' type='button' data-bs-toggle='tab'
                            data-bs-target='#" . $escaper->escapeHtml($panel_id) . "-optimizer' role='tab'>"
        . $escaper->escapeHtml($tab_optimizer) . "</button>
                    </li>
                </ul>
                <div class='tab-content ce-simulation-unified-tab-content'>
                    <div class='tab-pane fade show active' id='" . $escaper->escapeHtml($panel_id) . "-whatif' role='tabpanel'>
    ";

    if (is_array($scores) && function_exists('ce_render_whatif_panel')) {
        ce_render_whatif_panel($scores, $phase, 'target-ce-unified-r' . (int) $risk_id, false);
    } else {
        echo "<p class='text-muted small mb-0'>" . $escaper->escapeHtml($lang['SimulationScoresUnavailable'] ?? 'Risk scores unavailable for what-if simulation.') . '</p>';
    }

    echo "
                    </div>
                    <div class='tab-pane fade' id='" . $escaper->escapeHtml($panel_id) . "-analysis' role='tabpanel'>
    ";

    if (function_exists('ce_render_ce_uncertainty_panel')) {
        ce_render_ce_uncertainty_panel($risk_id, $options);
    }
    if (function_exists('ce_render_target_v2_simulation_analysis_panel')) {
        ce_render_target_v2_simulation_analysis_panel($risk_id, array_merge($options, ['nested' => true]));
    }

    echo "
                    </div>
                    <div class='tab-pane fade' id='" . $escaper->escapeHtml($panel_id) . "-optimizer' role='tabpanel'>
    ";

    if (function_exists('ce_render_phase6_target_optimization_panel')) {
        ce_render_phase6_target_optimization_panel($risk_id, array_merge($options, ['nested' => true]));
    }
    if (function_exists('ce_render_control_optimization_panel')) {
        $opt = realpath(__DIR__ . '/../../modules/risk/components/control_optimization_panel.php');
        if ($opt !== false) {
            require_once $opt;
        }
        if (function_exists('ce_render_control_optimization_panel')) {
            ce_render_control_optimization_panel($risk_id, $options);
        }
    }

    echo "
                    </div>
                </div>
            </div>
        </div>
    ";
}

function ce_render_simulation_unified_styles_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo "
        <style>
            .panel-simulation-unified .ce-intelligence-panels { margin-bottom: 0; }
            .panel-simulation-unified .risk-flow-editor-wrap { margin-top: 0 !important; }
            .panel-simulation-unified { margin-top: 0.25rem; margin-bottom: 0; }
        </style>
    ";
}

/**
 * Nested intelligence under target planning table (legacy or unified simulation).
 *
 * @param mixed $mitigation_controls
 */
function ce_render_target_planning_nested_intelligence_panels(
    int $risk_display_id,
    string $mode = 'view',
    $mitigation_controls = null,
    int $mitigation_id = 0
): void {
    if ($risk_display_id <= 0) {
        return;
    }

    echo "<div class='ce-intelligence-panels ce-intelligence-panels--nested'>";

    // FEATURE FLAG: unified simulation panel (P0.2)
    if (ce_ui_should_use_unified_simulation()) {
        $simPanel = realpath(__DIR__ . '/ce_simulation_unified_panel.php');
        if ($simPanel !== false) {
            require_once $simPanel;
        }
        if (function_exists('ce_render_simulation_unified_panel')) {
            ce_render_simulation_unified_panel($risk_display_id, false, [
                'phase' => 'planned',
                'nested' => true,
            ]);
        }
    } else {
        // Legacy: separate simulation / optimization panels
        if (!function_exists('ce_render_ce_uncertainty_panel')) {
            $unc = realpath(__DIR__ . '/../../modules/risk/components/ce_uncertainty_panel.php');
            if ($unc !== false) {
                require_once $unc;
            }
        }
        if (function_exists('ce_render_ce_uncertainty_panel')) {
            ce_render_ce_uncertainty_panel($risk_display_id);
        }

        if (!function_exists('ce_render_phase6_target_optimization_panel')) {
            $ui = realpath(__DIR__ . '/../ce_mitigation_controls_ui.php');
            if ($ui !== false) {
                require_once $ui;
            }
        }
        if (function_exists('ce_render_phase6_target_optimization_panel')) {
            ce_render_phase6_target_optimization_panel($risk_display_id, ['nested' => true]);
        }
        if (function_exists('ce_render_target_v2_simulation_analysis_panel')) {
            ce_render_target_v2_simulation_analysis_panel($risk_display_id, ['nested' => true]);
        }
    }

    $can_edit_proposals = function_exists('has_permission') && has_permission('plan_mitigations');
    if (!function_exists('ce_render_target_proposal_panels')) {
        $ui = realpath(__DIR__ . '/../ce_mitigation_controls_ui.php');
        if ($ui !== false) {
            require_once $ui;
        }
    }
    if (function_exists('ce_render_target_proposal_panels')) {
        ce_render_target_proposal_panels($risk_display_id, $can_edit_proposals);
    }

    echo '</div>';
}
