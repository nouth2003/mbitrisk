<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.4c — zero-overhead render path (skip schema introspection during light render).
 */

function ce_render_safe_enabled(): bool
{
    if (!empty($GLOBALS['ce_render_safe_force'])) {
        return true;
    }
    if (!empty($GLOBALS['ce_settings_snapshot_loaded']) && is_array($GLOBALS['ce_settings_snapshot'] ?? null)) {
        return ($GLOBALS['ce_settings_snapshot']['ce_render_safe_enabled'] ?? '1') !== '0';
    }
    $key = 'setting_ce_render_safe_enabled';
    if (isset($GLOBALS[$key])) {
        return $GLOBALS[$key] !== '0';
    }

    return true;
}

function ce_render_safe_stats_reset(): void
{
    $GLOBALS['ce_render_safe_stats'] = [
        'schema_checks_skipped' => 0,
        'field_exists_skipped' => 0,
        'table_exists_skipped' => 0,
        'column_type_skipped' => 0,
    ];
}

/**
 * @return array<string, int>
 */
function ce_render_safe_stats(): array
{
    if (!isset($GLOBALS['ce_render_safe_stats']) || !is_array($GLOBALS['ce_render_safe_stats'])) {
        ce_render_safe_stats_reset();
    }

    return $GLOBALS['ce_render_safe_stats'];
}

function ce_render_safe_record_skip(string $kind): void
{
    if (!ce_render_safe_enabled()) {
        return;
    }
    $stats = ce_render_safe_stats();
    $stats['schema_checks_skipped'] = (int) ($stats['schema_checks_skipped'] ?? 0) + 1;
    if ($kind === 'field_exists') {
        $stats['field_exists_skipped'] = (int) ($stats['field_exists_skipped'] ?? 0) + 1;
    } elseif ($kind === 'table_exists') {
        $stats['table_exists_skipped'] = (int) ($stats['table_exists_skipped'] ?? 0) + 1;
    } elseif ($kind === 'column_type') {
        $stats['column_type_skipped'] = (int) ($stats['column_type_skipped'] ?? 0) + 1;
    }
    $GLOBALS['ce_render_safe_stats'] = $stats;
}

/**
 * True during light-render HTML shell (not hydration/full compute requests).
 */
function ce_render_safe_mode_is_active(): bool
{
    if (!ce_render_safe_enabled()) {
        return false;
    }
    if (!empty($GLOBALS['ce_deferral_force_compute']) || !empty($GLOBALS['ce_event_force_full_recompute'])) {
        return false;
    }
    if (!empty($GLOBALS['ce_render_safe_mode'])) {
        return true;
    }
    if (!empty($GLOBALS['ce_light_render'])) {
        if (function_exists('ce_hydration_enabled')) {
            return ce_hydration_enabled();
        }

        return true;
    }

    return false;
}

function ce_render_safe_enable_with_light_render(): void
{
    $GLOBALS['ce_render_safe_mode'] = true;
}

function ce_render_safe_disable(): void
{
    $GLOBALS['ce_render_safe_mode'] = false;
}

/**
 * Clear per-request light-render flags (call after getTabHtml shell render).
 */
function ce_render_safe_reset_request_context(): void
{
    $GLOBALS['ce_light_render'] = false;
    ce_render_safe_disable();
    if (function_exists('ce_settings_cache_invalidate')) {
        require_once __DIR__ . '/ce_settings_cache.php';
        ce_settings_cache_invalidate();
    }
}

/**
 * Request-scoped static HTML fragment cache for light render.
 */
function ce_render_static_block(string $key, ?string $html = null): string
{
    static $cache = [];

    if ($html !== null) {
        $cache[$key] = $html;
    }

    return (string) ($cache[$key] ?? '');
}

/**
 * @param array<string, mixed> $report
 * @return array<string, mixed>
 */
function ce_render_safe_merge_profiler_report(array $report): array
{
    if (!ce_render_safe_enabled()) {
        return $report;
    }

    $stats = ce_render_safe_stats();
    $schema_stats = $report['schema_stats'] ?? [];
    $report['render_safe'] = [
        'active' => ce_render_safe_mode_is_active(),
        'schema_checks_skipped' => (int) ($stats['schema_checks_skipped'] ?? 0),
        'field_exists_skipped' => (int) ($stats['field_exists_skipped'] ?? 0),
        'table_exists_skipped' => (int) ($stats['table_exists_skipped'] ?? 0),
        'column_type_skipped' => (int) ($stats['column_type_skipped'] ?? 0),
        'schema_calls' => (int) ($schema_stats['total_calls'] ?? 0),
    ];

    if (ce_render_safe_mode_is_active() && (int) ($schema_stats['total_calls'] ?? 0) > 0) {
        $report['warnings'][] = 'render_safe: schema_calls '
            . (int) $schema_stats['total_calls'] . ' during light render (expected 0)';
    }

    return $report;
}
