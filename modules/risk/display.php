<?php

declare(strict_types=1);

/**
 * Risk module display integration — Target tab analytics panels.
 *
 * Centralizes CE target gap and control optimization rendering.
 */

require_once realpath(__DIR__ . '/components/target_gap_panel.php');
require_once realpath(__DIR__ . '/components/control_library_panel.php');
require_once realpath(__DIR__ . '/components/control_optimization_panel.php');
require_once realpath(__DIR__ . '/../../includes/ce_ui/ce_ui_feature_flags.php');
require_once realpath(__DIR__ . '/../../includes/ce_ui/ce_compliance_unified_panel.php');

/**
 * Render Target-tab CE analytics for one risk (audit timeline, gap, optimization).
 */
function ce_render_risk_target_analytics_panels(int $risk_id, array $options = []): void
{
    if ($risk_id <= 0) {
        return;
    }

    if (!function_exists('get_internal_risk_id')) {
        require_once realpath(__DIR__ . '/../../includes/ce_risk_scoring.php');
    }
    $internal_id = (int) get_internal_risk_id($risk_id);
    if ($internal_id > 0) {
        if (!function_exists('ce_governance_render_risk_audit_panel')) {
            require_once realpath(__DIR__ . '/../../includes/ce_governance.php');
        }
        ce_governance_render_risk_audit_panel($internal_id, $risk_id, 'target');
    }

    // FEATURE FLAG (P0.4): gap absorbed into unified flow card
    if (!ce_ui_should_skip_standalone_gap_degradation()) {
        ce_render_target_gap_panel($risk_id);
    }
    // FEATURE FLAG (P1): library merged into unified recommendations panel
    if (!ce_use_unified_control_recommendations()) {
        ce_render_control_library_panel($risk_id, $options);
    }
    // FEATURE FLAG (P0.2): control optimization in unified simulation panel
    if (!ce_ui_should_use_unified_simulation()) {
        ce_render_control_optimization_panel($risk_id, $options);
    }

    // FEATURE FLAG (P1): unified Compliance & Evidence (deduped via CE_RENDERED_COMPLIANCE_PANEL guard)
    if (ce_use_unified_compliance_panel() && function_exists('ce_render_compliance_unified_panel')) {
        ce_render_compliance_unified_panel($risk_id);
    }
}
