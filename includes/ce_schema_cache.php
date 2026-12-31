<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.3.5 — request-level schema preload (eliminate information_schema N+1).
 */

const CE_SCHEMA_UNIQUE_WARN_THRESHOLD = 50;

function ce_schema_cache_reset(): void
{
    $GLOBALS['ce_schema_cache'] = null;
    $GLOBALS['ce_schema_table_types'] = null;
    $GLOBALS['ce_schema_cache_loaded'] = false;
    $GLOBALS['ce_schema_stats'] = [
        'total_calls' => 0,
        'unique_keys' => 0,
        'preload_ms' => 0.0,
        'keys' => [],
        'table_lookups' => 0,
    ];
}

function ce_schema_stats_ensure(): void
{
    if (!isset($GLOBALS['ce_schema_stats']) || !is_array($GLOBALS['ce_schema_stats'])) {
        ce_schema_cache_reset();
    }
}

function ce_schema_cache_enabled(): bool
{
    if (!empty($GLOBALS['ce_schema_cache_force'])) {
        return true;
    }
    if (function_exists('get_setting')) {
        $v = get_setting('ce_schema_cache_enabled');
        if ($v === '0') {
            return false;
        }
        if ($v === '1') {
            return true;
        }
    }

    return true;
}

/**
 * @return array<string, array<string, bool>>
 */
function ce_schema_preload_once(): array
{
    if (!function_exists('ce_render_safe_mode_is_active')) {
        require_once __DIR__ . '/ce_render_safe.php';
    }
    if (ce_render_safe_mode_is_active()) {
        if (!isset($GLOBALS['ce_schema_cache']) || !is_array($GLOBALS['ce_schema_cache'])) {
            $GLOBALS['ce_schema_cache'] = [];
            $GLOBALS['ce_schema_cache_loaded'] = true;
        }

        return $GLOBALS['ce_schema_cache'];
    }

    ce_schema_stats_ensure();
    if (!empty($GLOBALS['ce_schema_cache_loaded']) && is_array($GLOBALS['ce_schema_cache'])) {
        return $GLOBALS['ce_schema_cache'];
    }

    if (!function_exists('db_open')) {
        $GLOBALS['ce_schema_cache'] = [];
        $GLOBALS['ce_schema_cache_loaded'] = true;

        return [];
    }

    $start = microtime(true);
    $db = db_open();
    $stmt = $db->prepare('
        SELECT c.table_name, c.column_name, c.data_type, t.table_type
        FROM information_schema.columns c
        INNER JOIN information_schema.tables t
            ON t.table_schema = c.table_schema AND t.table_name = c.table_name
        WHERE c.table_schema = DATABASE()
    ');
    $stmt->execute();
    $schema = [];
    $table_types = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $table = (string) ($row['table_name'] ?? '');
        $column = (string) ($row['column_name'] ?? '');
        $type = (string) ($row['table_type'] ?? 'BASE TABLE');
        $dataType = strtolower((string) ($row['data_type'] ?? ''));
        if ($table === '' || $column === '') {
            continue;
        }
        if (!isset($schema[$table])) {
            $schema[$table] = [];
        }
        $schema[$table][$column] = $dataType !== '' ? $dataType : true;
        $table_types[$table] = $type;
    }
    $GLOBALS['ce_schema_table_types'] = $table_types;
    if (function_exists('db_close')) {
        db_close($db);
    }

    $elapsed_ms = (microtime(true) - $start) * 1000.0;
    $GLOBALS['ce_schema_cache'] = $schema;
    $GLOBALS['ce_schema_cache_loaded'] = true;
    $GLOBALS['ce_schema_stats']['preload_ms'] = round($elapsed_ms, 3);

    if (function_exists('ce_profiler_checkpoint')) {
        ce_profiler_checkpoint('schema_preload', [
            'sql' => 'select:information_schema_columns',
            'rows' => count($schema, COUNT_RECURSIVE) - count($schema),
            'duration_ms' => $elapsed_ms,
        ]);
    }

    return $schema;
}

function ce_schema_stats_record(string $field, string $table): void
{
    ce_schema_stats_ensure();
    $key = $table . '.' . $field;
    $GLOBALS['ce_schema_stats']['total_calls'] = (int) ($GLOBALS['ce_schema_stats']['total_calls'] ?? 0) + 1;
    if (empty($GLOBALS['ce_schema_stats']['keys'][$key])) {
        $GLOBALS['ce_schema_stats']['keys'][$key] = true;
        $GLOBALS['ce_schema_stats']['unique_keys'] = count($GLOBALS['ce_schema_stats']['keys']);
    }

    ce_schema_evaluate_guard();
}

function ce_schema_evaluate_guard(): void
{
    ce_schema_stats_ensure();
    $unique = (int) ($GLOBALS['ce_schema_stats']['unique_keys'] ?? 0);
    if ($unique <= CE_SCHEMA_UNIQUE_WARN_THRESHOLD) {
        return;
    }
    if (ce_schema_cache_enabled()) {
        return;
    }
    if (!function_exists('ce_guard_add_warning')) {
        require_once __DIR__ . '/ce_guard.php';
    }
    ce_guard_add_warning('Schema introspection overuse — consider preload cache (' . $unique . ' unique keys)');
    if (function_exists('ce_guard_add_flag')) {
        ce_guard_add_flag('SCHEMA_EXPLOSION');
    }
}

/**
 * O(1) in-memory column lookup (loads schema once per request).
 *
 * @return int 1 if column exists, 0 otherwise (matches legacy rowCount semantics)
 */
function field_exists_cached($field, $table): int
{
    if (!function_exists('ce_render_safe_mode_is_active')) {
        require_once __DIR__ . '/ce_render_safe.php';
    }
    if (ce_render_safe_mode_is_active()) {
        ce_render_safe_record_skip('field_exists');

        return 1;
    }

    $field = (string) $field;
    $table = (string) $table;
    ce_schema_stats_record($field, $table);
    $schema = ce_schema_preload_once();

    $col = $schema[$table][$field] ?? null;

    return ($col === true || (is_string($col) && $col !== '')) ? 1 : 0;
}

/**
 * @return string lowercase data type or empty string
 */
function get_type_of_column_cached($table, $column): string
{
    if (!function_exists('ce_render_safe_mode_is_active')) {
        require_once __DIR__ . '/ce_render_safe.php';
    }
    if (ce_render_safe_mode_is_active()) {
        ce_render_safe_record_skip('column_type');

        return 'varchar';
    }

    $table = (string) $table;
    $column = (string) $column;
    ce_schema_stats_record($column, $table);
    $schema = ce_schema_preload_once();
    if (!isset($schema[$table][$column])) {
        return '';
    }
    $val = $schema[$table][$column];

    return is_string($val) ? $val : 'varchar';
}

function table_exists_cached($table): bool
{
    if (!function_exists('ce_render_safe_mode_is_active')) {
        require_once __DIR__ . '/ce_render_safe.php';
    }
    if (ce_render_safe_mode_is_active()) {
        ce_render_safe_record_skip('table_exists');

        return true;
    }

    $table = (string) $table;
    ce_schema_stats_ensure();
    $GLOBALS['ce_schema_stats']['table_lookups'] = (int) ($GLOBALS['ce_schema_stats']['table_lookups'] ?? 0) + 1;
    $schema = ce_schema_preload_once();

    return isset($schema[$table]);
}

function table_is_view_cached(string $table): bool
{
    if (!table_exists_cached($table)) {
        return false;
    }
    $types = $GLOBALS['ce_schema_table_types'] ?? [];

    return strtoupper((string) ($types[$table] ?? '')) === 'VIEW';
}

/**
 * @return array<string, mixed>
 */
function ce_schema_build_stats(): array
{
    ce_schema_stats_ensure();
    $stats = $GLOBALS['ce_schema_stats'];
    $unique = (int) ($stats['unique_keys'] ?? 0);

    return [
        'enabled' => ce_schema_cache_enabled(),
        'loaded' => !empty($GLOBALS['ce_schema_cache_loaded']),
        'table_count' => is_array($GLOBALS['ce_schema_cache'] ?? null) ? count($GLOBALS['ce_schema_cache']) : 0,
        'total_calls' => (int) ($stats['total_calls'] ?? 0),
        'unique_keys' => $unique,
        'preload_ms' => (float) ($stats['preload_ms'] ?? 0),
        'table_lookups' => (int) ($stats['table_lookups'] ?? 0),
    ];
}

/**
 * @param array<string, mixed> $report
 * @return array<string, mixed>
 */
function ce_schema_merge_profiler_report(array $report): array
{
    $stats = ce_schema_build_stats();
    $report['schema_stats'] = $stats;

    if (($stats['unique_keys'] ?? 0) > CE_SCHEMA_UNIQUE_WARN_THRESHOLD && empty($stats['enabled'])) {
        $report['cascade_flags'] = array_values(array_unique(array_merge(
            $report['cascade_flags'] ?? [],
            ['schema introspection overuse — consider preload cache']
        )));
    }

    if (!empty($stats['enabled']) && !empty($stats['loaded'])) {
        $schema_db_hits = 0;
        foreach ($report['db_hotspots'] ?? [] as $h) {
            $q = (string) ($h['query'] ?? '');
            if ($q === 'select:information_schema' || $q === 'select:information_schema_columns') {
                $schema_db_hits += (int) ($h['count'] ?? 0);
            }
        }
        if ($schema_db_hits > 1) {
            $report['warnings'][] = 'schema_cache: information_schema queried ' . $schema_db_hits . '× (expected ≤1) — check ce_schema_cache_enabled';
        }
    }

    return $report;
}
