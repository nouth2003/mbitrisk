<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.4d — request-scoped settings snapshot (eliminate select:settings N+1).
 */

function ce_settings_cache_enabled(): bool
{
    if (!empty($GLOBALS['ce_settings_cache_force'])) {
        return true;
    }
    if (!empty($GLOBALS['ce_settings_snapshot_loaded']) && is_array($GLOBALS['ce_settings_snapshot'] ?? null)) {
        $v = $GLOBALS['ce_settings_snapshot']['ce_settings_cache_enabled'] ?? '1';

        return $v !== '0';
    }
    $key = 'setting_ce_settings_cache_enabled';
    if (isset($GLOBALS[$key])) {
        return $GLOBALS[$key] !== '0';
    }

    return true;
}

function ce_settings_cache_stats_reset(): void
{
    $GLOBALS['ce_settings_cache_stats'] = [
        'snapshot_loaded' => false,
        'preload_queries' => 0,
        'snapshot_reads' => 0,
    ];
}

/**
 * @return array<string, mixed>
 */
function ce_settings_cache_stats(): array
{
    if (!isset($GLOBALS['ce_settings_cache_stats']) || !is_array($GLOBALS['ce_settings_cache_stats'])) {
        ce_settings_cache_stats_reset();
    }

    return $GLOBALS['ce_settings_cache_stats'];
}

function ce_settings_cache_should_use_snapshot(): bool
{
    if (!ce_settings_cache_enabled()) {
        return false;
    }
    if (!empty($GLOBALS['ce_settings_snapshot_loaded'])) {
        return true;
    }
    if (empty($GLOBALS['ce_render_safe_mode']) && empty($GLOBALS['ce_light_render'])) {
        return false;
    }
    if (!empty($GLOBALS['ce_deferral_force_compute']) || !empty($GLOBALS['ce_event_force_full_recompute'])) {
        return false;
    }

    return true;
}

/**
 * @return array<string, string>
 */
function ce_settings_snapshot(): array
{
    if (!empty($GLOBALS['ce_settings_snapshot_loaded']) && is_array($GLOBALS['ce_settings_snapshot'] ?? null)) {
        return $GLOBALS['ce_settings_snapshot'];
    }

    $cache = [];
    if (!function_exists('db_open')) {
        $GLOBALS['ce_settings_snapshot'] = $cache;
        $GLOBALS['ce_settings_snapshot_loaded'] = true;

        return $cache;
    }

    $start = microtime(true);
    $db = db_open();
    $stmt = $db->prepare('SELECT name, value FROM settings');
    $stmt->execute();
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $name = (string) ($row['name'] ?? '');
        if ($name === '') {
            continue;
        }
        $cache[$name] = (string) ($row['value'] ?? '');
    }
    if (function_exists('db_close')) {
        db_close($db);
    }

    $GLOBALS['ce_settings_snapshot'] = $cache;
    $GLOBALS['ce_settings_snapshot_loaded'] = true;

    $stats = ce_settings_cache_stats();
    $stats['snapshot_loaded'] = true;
    $stats['preload_queries'] = (int) ($stats['preload_queries'] ?? 0) + 1;
    $GLOBALS['ce_settings_cache_stats'] = $stats;

    if (function_exists('ce_profiler_checkpoint')) {
        ce_profiler_checkpoint('settings_snapshot_loaded', [
            'sql' => 'select:settings',
            'rows' => count($cache),
            'duration_ms' => (microtime(true) - $start) * 1000.0,
        ]);
    }

    return $cache;
}

/**
 * Preload settings once at the start of light-render tab HTML.
 */
function ce_settings_snapshot_preload_for_render(): void
{
    if (!ce_settings_cache_should_use_snapshot()) {
        return;
    }
    if (!empty($GLOBALS['ce_settings_snapshot_loaded'])) {
        return;
    }

    ce_settings_snapshot();
}

/**
 * @param mixed $default
 * @return mixed
 */
function ce_settings_snapshot_get(string $setting, $default = false, bool $cached = true)
{
    $stats = ce_settings_cache_stats();
    $stats['snapshot_reads'] = (int) ($stats['snapshot_reads'] ?? 0) + 1;
    $GLOBALS['ce_settings_cache_stats'] = $stats;

    $key = 'setting_' . $setting;
    if ($cached && isset($GLOBALS[$key])) {
        return $GLOBALS[$key];
    }

    $snap = ce_settings_snapshot();
    if (!array_key_exists($setting, $snap)) {
        $result = $default;
    } else {
        $result = trim($snap[$setting]);
    }

    if ($cached) {
        $GLOBALS[$key] = $result;
    }

    return $result;
}

function ce_settings_cache_invalidate(): void
{
    $GLOBALS['ce_settings_snapshot'] = null;
    $GLOBALS['ce_settings_snapshot_loaded'] = false;
    $stats = ce_settings_cache_stats();
    $stats['snapshot_loaded'] = false;
    $GLOBALS['ce_settings_cache_stats'] = $stats;
}

function ce_settings_cache_update_key(string $name, $value): void
{
    if (!empty($GLOBALS['ce_settings_snapshot_loaded']) && is_array($GLOBALS['ce_settings_snapshot'] ?? null)) {
        $GLOBALS['ce_settings_snapshot'][$name] = (string) $value;
    }
    $GLOBALS['setting_' . $name] = $value;
}

/**
 * @param array<string, mixed> $report
 * @return array<string, mixed>
 */
function ce_settings_cache_merge_profiler_report(array $report): array
{
    if (!ce_settings_cache_enabled()) {
        return $report;
    }

    $stats = ce_settings_cache_stats();
    $settings_hits = 0;
    foreach ($report['db_hotspots'] ?? [] as $h) {
        $q = (string) ($h['query'] ?? '');
        if ($q === 'select:settings' || strpos($q, 'settings') !== false && strpos($q, 'select') !== false) {
            $settings_hits += (int) ($h['count'] ?? 0);
        }
    }

    $report['settings_cache'] = [
        'snapshot_loaded' => !empty($stats['snapshot_loaded']),
        'preload_queries' => (int) ($stats['preload_queries'] ?? 0),
        'snapshot_reads' => (int) ($stats['snapshot_reads'] ?? 0),
        'select_settings_db_hits' => $settings_hits,
    ];

    if (function_exists('ce_render_safe_mode_is_active')
        && ce_render_safe_mode_is_active()
        && $settings_hits > 1) {
        $report['warnings'][] = 'settings_cache: select:settings queried '
            . $settings_hits . '× during light render (expected ≤1)';
    }

    return $report;
}
