<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.4h — expected CE panel registry (single source of truth).
 */

function ce_panel_audit_enabled(): bool
{
    if (!empty($GLOBALS['ce_panel_audit_force'])) {
        return true;
    }
    if (!empty($GLOBALS['ce_settings_snapshot_loaded']) && is_array($GLOBALS['ce_settings_snapshot'] ?? null)) {
        return ($GLOBALS['ce_settings_snapshot']['ce_panel_audit_enabled'] ?? '1') !== '0';
    }
    if (isset($GLOBALS['setting_ce_panel_audit_enabled'])) {
        return $GLOBALS['setting_ce_panel_audit_enabled'] !== '0';
    }

    return true;
}

/**
 * @return array<string, array<string, list<string>>>
 */
function ce_get_expected_panels(): array
{
    return [
        'mitigation_risk' => [
            'view' => [
                'risk_summary',
                'current_controls',
                'control_effectiveness',
                'risk_score',
            ],
            'edit' => [
                'risk_summary',
                'current_controls',
                'control_effectiveness_editor',
                'add_control',
                'risk_score',
            ],
        ],
        'target_risk' => [
            'view' => [
                'target_summary',
                'target_controls',
                'target_effectiveness',
                'target_score',
            ],
            'edit' => [
                'target_summary',
                'target_controls',
                'target_effectiveness_editor',
                'add_target_control',
                'target_score',
            ],
        ],
    ];
}

function ce_panel_audit_normalize_tab(string $tab): string
{
    $tab = strtolower(trim($tab));
    if (in_array($tab, ['target_risk', 'target', 'targetrisk', 'edittargetrisk'], true)) {
        return 'target_risk';
    }

    return 'mitigation_risk';
}

function ce_panel_audit_normalize_mode(string $mode): string
{
    return ($mode === 'edit') ? 'edit' : 'view';
}

/**
 * Map render tab_context + CE status to audit tab key.
 */
function ce_panel_audit_tab_from_context(string $tab_context, string $status = 'current'): string
{
    if ($tab_context === 'target_risk' || $status === 'planned') {
        return 'target_risk';
    }

    return 'mitigation_risk';
}

/**
 * Resolve tab_context + status for guard / hydration APIs.
 *
 * @return array{tab_context: string, status: string}
 */
function ce_panel_audit_render_context(string $tab, string $mode): array
{
    $tab = ce_panel_audit_normalize_tab($tab);
    if ($tab === 'target_risk') {
        return ['tab_context' => 'target_risk', 'status' => 'planned'];
    }

    return ['tab_context' => 'mitigation', 'status' => 'current'];
}

/**
 * @return list<string>
 */
function ce_panel_audit_expected_for(string $tab, string $mode): array
{
    $tab = ce_panel_audit_normalize_tab($tab);
    $mode = ce_panel_audit_normalize_mode($mode);
    $registry = ce_get_expected_panels();

    return $registry[$tab][$mode] ?? [];
}

/**
 * HTML marker attribute for rendered panels (no-op when audit disabled).
 */
function ce_panel_audit_marker(string $panel_id): string
{
    if (!ce_panel_audit_enabled() || $panel_id === '') {
        return '';
    }

    global $escaper;

    return " data-ce-audit-panel='" . $escaper->escapeHtml($panel_id) . "'";
}

function ce_panel_audit_is_editor_panel(string $panel): bool
{
    return str_contains($panel, 'editor');
}

function ce_panel_audit_is_add_panel(string $panel): bool
{
    return str_starts_with($panel, 'add_');
}

/**
 * Registry metadata: logical section → audit panel id per tab.
 */
function ce_panel_audit_panel_key(string $tab, string $section): string
{
    $tab = ce_panel_audit_normalize_tab($tab);
    $map = [
        'mitigation_risk' => [
            'summary' => 'risk_summary',
            'controls' => 'current_controls',
            'effectiveness' => 'control_effectiveness',
            'effectiveness_editor' => 'control_effectiveness_editor',
            'add_control' => 'add_control',
            'score' => 'risk_score',
        ],
        'target_risk' => [
            'summary' => 'target_summary',
            'controls' => 'target_controls',
            'effectiveness' => 'target_effectiveness',
            'effectiveness_editor' => 'target_effectiveness_editor',
            'add_control' => 'add_target_control',
            'score' => 'target_score',
        ],
    ];

    return $map[$tab][$section] ?? $section;
}
