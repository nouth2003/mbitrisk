<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.4 — UI-aware compute deferral (skip heavy CE work for invisible tabs).
 */

function ce_compute_deferral_enabled(): bool
{
    if (!empty($GLOBALS['ce_deferral_force_compute']) || !empty($GLOBALS['ce_event_force_full_recompute'])) {
        return false;
    }
    if (!empty($GLOBALS['ce_compute_deferral_force'])) {
        return true;
    }
    if (function_exists('get_setting')) {
        $v = get_setting('ce_compute_deferral_enabled');
        if ($v === '0') {
            return false;
        }
        if ($v === '1') {
            return true;
        }
    }

    return true;
}

function ce_deferral_reset(): void
{
    $GLOBALS['ce_active_tab'] = 'details';
    $GLOBALS['ce_edit_action'] = '';
    $GLOBALS['ce_render_context_stack'] = [];
    $GLOBALS['ce_deferral_stats'] = [
        'risk_scores_skipped' => 0,
        'control_compute_skipped' => 0,
        'hybrid_scoring_skipped' => 0,
    ];
}

function ce_deferral_stats(): array
{
    if (!isset($GLOBALS['ce_deferral_stats']) || !is_array($GLOBALS['ce_deferral_stats'])) {
        ce_deferral_reset();
    }

    return $GLOBALS['ce_deferral_stats'];
}

function ce_deferral_record_skip(string $kind): void
{
    $stats = ce_deferral_stats();
    if ($kind === 'risk_scores') {
        $stats['risk_scores_skipped']++;
    } elseif ($kind === 'control_compute') {
        $stats['control_compute_skipped']++;
    } elseif ($kind === 'hybrid_scoring') {
        $stats['hybrid_scoring_skipped']++;
    }
    $GLOBALS['ce_deferral_stats'] = $stats;
}

/**
 * Resolve active tab from request action, template, and optional ?tab=.
 */
function ce_active_tab_from_request(string $action, string $template, ?string $tab_get = null): string
{
    if ($tab_get !== null && $tab_get !== '') {
        return $tab_get;
    }

    switch ($action) {
        case 'edittargetrisk':
            return 'target_risk';
        case 'editmitigation':
            return 'mitigation';
        case 'editdetail':
            return 'details';
        case 'editreview':
            return 'review';
        default:
            break;
    }

    switch ($template) {
        case 'score-overview':
            return 'scoring';
        case 'overview':
            return 'overview';
        default:
            return 'details';
    }
}

function ce_active_tab_set(string $tab, string $action = ''): void
{
    $GLOBALS['ce_active_tab'] = $tab;
    $GLOBALS['ce_edit_action'] = $action;
}

function ce_active_tab_get(): string
{
    return (string) ($GLOBALS['ce_active_tab'] ?? 'details');
}

function ce_is_tab_active(string $tab): bool
{
    return ce_active_tab_get() === $tab;
}

/**
 * @param string[] $tabs
 */
function ce_is_tab_active_any(array $tabs): bool
{
    $active = ce_active_tab_get();

    return in_array($active, $tabs, true);
}

/**
 * Bootstrap deferral context for a tab HTML request.
 */
function ce_compute_deferral_bootstrap(string $action, string $template): void
{
    if (!isset($GLOBALS['ce_deferral_stats'])) {
        ce_deferral_reset();
    }

    $tab_get = isset($_GET['tab']) ? (string) $_GET['tab'] : null;
    ce_active_tab_set(ce_active_tab_from_request($action, $template, $tab_get), $action);
}

function ce_render_context_push(string $tab): void
{
    if (!isset($GLOBALS['ce_render_context_stack']) || !is_array($GLOBALS['ce_render_context_stack'])) {
        $GLOBALS['ce_render_context_stack'] = [];
    }
    $GLOBALS['ce_render_context_stack'][] = $tab;
}

function ce_render_context_pop(): void
{
    if (!empty($GLOBALS['ce_render_context_stack']) && is_array($GLOBALS['ce_render_context_stack'])) {
        array_pop($GLOBALS['ce_render_context_stack']);
    }
}

function ce_render_context(): ?string
{
    if (empty($GLOBALS['ce_render_context_stack']) || !is_array($GLOBALS['ce_render_context_stack'])) {
        return null;
    }
    $stack = $GLOBALS['ce_render_context_stack'];
    $ctx = end($stack);

    return is_string($ctx) ? $ctx : null;
}

/**
 * Tab panes that may invoke get_risk_scores when they are the active tab.
 *
 * @return string[]
 */
function ce_deferral_risk_score_tabs(): array
{
    return ['target_risk', 'mitigation', 'scoring', 'overview'];
}

/**
 * Tab panes that may invoke control-percent / hybrid scoring when active.
 *
 * @return string[]
 */
function ce_deferral_control_compute_tabs(): array
{
    return ['target_risk', 'mitigation', 'scoring', 'controls'];
}

function ce_render_needs_risk_scores(?string $render_ctx): bool
{
    if ($render_ctx === null || $render_ctx === '') {
        return true;
    }
    if (!in_array($render_ctx, ce_deferral_risk_score_tabs(), true)) {
        return false;
    }

    return $render_ctx === ce_active_tab_get();
}

function ce_render_needs_control_compute(?string $render_ctx): bool
{
    if ($render_ctx === null || $render_ctx === '') {
        return true;
    }
    if (!in_array($render_ctx, ce_deferral_control_compute_tabs(), true)) {
        return false;
    }

    return $render_ctx === ce_active_tab_get();
}

function ce_should_defer_risk_scores(): bool
{
    if (!ce_compute_deferral_enabled()) {
        return false;
    }

    $ctx = ce_render_context();
    if ($ctx === null) {
        return false;
    }

    if (!function_exists('ce_hydration_should_defer_section')) {
        require_once realpath(__DIR__ . '/ce_hydration.php');
    }
    if (function_exists('ce_light_render_is_active')
        && ce_light_render_is_active()
        && in_array($ctx, ce_deferral_risk_score_tabs(), true)
        && function_exists('ce_hydration_should_defer_section')
        && !ce_hydration_should_defer_section('summary', 'view')) {
        return false;
    }

    if (ce_render_needs_risk_scores($ctx)) {
        return false;
    }

    return true;
}

function ce_should_defer_control_compute(): bool
{
    if (!ce_compute_deferral_enabled()) {
        return false;
    }

    $ctx = ce_render_context();
    if ($ctx === null) {
        return false;
    }

    if (!function_exists('ce_hydration_should_defer_section')) {
        require_once realpath(__DIR__ . '/ce_hydration.php');
    }
    if (function_exists('ce_light_render_is_active')
        && ce_light_render_is_active()
        && in_array($ctx, ce_deferral_control_compute_tabs(), true)
        && function_exists('ce_hydration_should_defer_section')
        && !ce_hydration_should_defer_section('controls', 'view')) {
        return false;
    }

    if (ce_render_needs_control_compute($ctx)) {
        return false;
    }

    return true;
}

function ce_should_defer_hybrid_scoring(): bool
{
    if (!ce_compute_deferral_enabled()) {
        return false;
    }

    $ctx = ce_render_context();
    if ($ctx === null) {
        return false;
    }
    if (ce_render_needs_risk_scores($ctx) || ce_render_needs_control_compute($ctx)) {
        return false;
    }

    return true;
}

/**
 * Request-scoped lazy wrapper around get_risk_scores().
 *
 * @param int|string $risk_id
 * @return array<string, mixed>|false|null null when deferred
 */
function ce_get_risk_scores_lazy($risk_id, bool $internal_id = false)
{
    static $cache = [];

    $key = (int) $risk_id . ':' . ($internal_id ? '1' : '0');
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    if (ce_should_defer_risk_scores()) {
        ce_deferral_record_skip('risk_scores');

        return $cache[$key] = null;
    }

    if (!function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    return $cache[$key] = get_risk_scores($risk_id, $internal_id);
}

/**
 * @param array<string, mixed> $report
 * @return array<string, mixed>
 */
function ce_deferral_merge_profiler_report(array $report): array
{
    if (!ce_compute_deferral_enabled()) {
        return $report;
    }

    $stats = ce_deferral_stats();
    $report['deferred'] = [
        'active_tab' => ce_active_tab_get(),
        'render_context' => ce_render_context(),
        'risk_scores_skipped' => (int) ($stats['risk_scores_skipped'] ?? 0),
        'control_compute_skipped' => (int) ($stats['control_compute_skipped'] ?? 0),
        'hybrid_scoring_skipped' => (int) ($stats['hybrid_scoring_skipped'] ?? 0),
    ];

    if (($stats['risk_scores_skipped'] ?? 0) > 0) {
        $report['warnings'][] = 'deferral: get_risk_scores skipped '
            . (int) $stats['risk_scores_skipped'] . '× (inactive tab panes)';
    }

    return $report;
}
