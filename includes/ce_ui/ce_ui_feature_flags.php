<?php

declare(strict_types=1);

/**
 * CE UI unification feature flags (P0).
 *
 * Rendering-only toggles; backend logic is unchanged. When unification is off,
 * legacy panel layout is preserved.
 */

function ce_ui_unification_enabled(): bool
{
    return true;
}

/**
 * Primary tab for summary intelligence panels: mitigation | target
 */
function ce_intelligence_primary_tab(): string
{
    return 'target';
}

function ce_use_unified_simulation_panel(): bool
{
    return true;
}

function ce_use_unified_ai_panel(): bool
{
    return true;
}

function ce_use_unified_flow_card(): bool
{
    return true;
}

/**
 * Whether summary intelligence should render for the given tab context.
 */
function ce_ui_should_render_summary_intelligence(string $tab_context): bool
{
    if (!ce_ui_unification_enabled()) {
        return true;
    }

    $primary = ce_intelligence_primary_tab();
    if ($tab_context === 'target_risk') {
        return $primary === 'target';
    }

    return $primary === 'mitigation';
}

function ce_ui_should_skip_standalone_gap_degradation(): bool
{
    return ce_ui_unification_enabled() && ce_use_unified_flow_card();
}

function ce_ui_should_skip_ai_assistant_panel(): bool
{
    return ce_ui_unification_enabled() && ce_use_unified_ai_panel();
}

function ce_ui_should_use_unified_simulation(): bool
{
    return ce_ui_unification_enabled() && ce_use_unified_simulation_panel();
}

function ce_use_unified_control_recommendations(): bool
{
    return ce_ui_unification_enabled();
}

function ce_use_unified_compliance_panel(): bool
{
    return ce_ui_unification_enabled();
}

/**
 * P2: Target Risk Decision Warning Engine (upgrade of degradation warning panel).
 */
function ce_use_decision_warning_engine(): bool
{
    return ce_ui_unification_enabled();
}

/** Max rows rendered in unified list UIs (performance guard). */
function ce_ui_max_list_items(): int
{
    return 100;
}

/**
 * Request-scoped render guard for unified control recommendations panel.
 */
function ce_ui_mark_control_recommendations_rendered(int $risk_id): bool
{
    if (defined('CE_RENDERED_CONTROL_PANEL')) {
        return false;
    }
    define('CE_RENDERED_CONTROL_PANEL', (int) $risk_id);

    return true;
}

/**
 * Request-scoped render guard for unified compliance panel.
 */
function ce_ui_mark_compliance_panel_rendered(int $risk_id): bool
{
    if (defined('CE_RENDERED_COMPLIANCE_PANEL')) {
        return false;
    }
    define('CE_RENDERED_COMPLIANCE_PANEL', (int) $risk_id);

    return true;
}

function ce_ui_load_feature_flags(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;
    $path = realpath(__DIR__ . '/ce_ui_feature_flags.php');
    if ($path !== false && !function_exists('ce_ui_unification_enabled')) {
        require_once $path;
    }
}
