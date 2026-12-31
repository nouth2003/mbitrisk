<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.3.3 — request-scoped CE function-level latency profiler.
 */

const CE_PROFILER_TAG_CE_CORE = 'CE_CORE';
const CE_PROFILER_TAG_PROPOSAL = 'PROPOSAL';
const CE_PROFILER_TAG_P7 = 'P7';
const CE_PROFILER_TAG_PORTFOLIO = 'PORTFOLIO';
const CE_PROFILER_TAG_DB = 'DB';
const CE_PROFILER_TAG_INTELLIGENCE = 'INTELLIGENCE';
const CE_PROFILER_TAG_UI_RENDER = 'UI_RENDER';

const CE_PROFILER_SLOW_MS = 500.0;
const CE_PROFILER_WARN_FN_MS = 300.0;
const CE_PROFILER_WARN_GET_RISK_SCORES_MS = 800.0;
const CE_PROFILER_WARN_DB_COUNT = 50;
const CE_PROFILER_WARN_N1_REPEAT = 5;

function ce_profiler_reset_state(): void
{
    if (function_exists('ce_render_safe_reset_request_context')) {
        ce_render_safe_reset_request_context();
    } elseif (isset($GLOBALS['ce_light_render'])) {
        $GLOBALS['ce_light_render'] = false;
    }

    $GLOBALS['ce_profiler'] = [
        'active' => false,
        'armed' => false,
        'request_id' => '',
        'context' => '',
        'start_time' => 0.0,
        'risk_id' => null,
        'control_count' => null,
        'context_hash' => '',
        'spans' => [],
        'open_stack' => [],
        'span_seq' => 0,
        'aggregates' => [],
        'db_queries' => [],
        'db_hotspots' => [],
        'function_counts' => [],
        'warnings' => [],
        'flushed' => false,
        'shutdown_registered' => false,
    ];
}

function ce_profiler_ensure(): void
{
    if (!isset($GLOBALS['ce_profiler']) || !is_array($GLOBALS['ce_profiler'])) {
        ce_profiler_reset_state();
    }
}

function ce_profiler_armed(): bool
{
    ce_profiler_ensure();
    if (!empty($GLOBALS['ce_profiler']['armed'])) {
        return true;
    }
    if (!empty($GLOBALS['ce_profiler']['active'])) {
        return true;
    }
    if (PHP_SAPI === 'cli' && !empty($GLOBALS['ce_profiler_force_cli'])) {
        return true;
    }
    if (isset($_GET['ce_profiler']) && (string) $_GET['ce_profiler'] === '1') {
        return true;
    }
    $hdr = $_SERVER['HTTP_X_CE_PROFILER_ENABLE'] ?? '';
    if ($hdr === '1' || strtolower((string) $hdr) === 'true') {
        return true;
    }
    if (function_exists('get_setting') && get_setting('ce_profiler_enabled') === '1') {
        return true;
    }

    return false;
}

function ce_profiler_is_active(): bool
{
    ce_profiler_ensure();

    return !empty($GLOBALS['ce_profiler']['active']);
}

/**
 * @param array<string, mixed> $context
 */
function ce_profiler_start_request(array $context): void
{
    ce_profiler_ensure();
    if (!ce_profiler_armed() && empty($context['force'])) {
        return;
    }

    $request_id = (string) ($context['request_id'] ?? uniqid('ceprof_', true));
    $GLOBALS['ce_profiler']['active'] = true;
    $GLOBALS['ce_profiler']['armed'] = true;
    $GLOBALS['ce_profiler']['request_id'] = $request_id;
    $GLOBALS['ce_profiler']['context'] = (string) ($context['context'] ?? 'unknown');
    $GLOBALS['ce_profiler']['start_time'] = microtime(true);
    if (array_key_exists('risk_id', $context)) {
        $GLOBALS['ce_profiler']['risk_id'] = $context['risk_id'] !== null ? (int) $context['risk_id'] : null;
    }
    if (array_key_exists('control_count', $context)) {
        $GLOBALS['ce_profiler']['control_count'] = $context['control_count'] !== null ? (int) $context['control_count'] : null;
    }
    $GLOBALS['ce_profiler']['context_hash'] = ce_profiler_build_context_hash();

    $profiler_context = (string) ($context['context'] ?? '');
    if (in_array($profiler_context, ['edit_target', 'edit_mitigation'], true)) {
        $GLOBALS['ce_light_render'] = true;
        if (!function_exists('ce_render_safe_enable_with_light_render')) {
            require_once __DIR__ . '/ce_render_safe.php';
        }
        ce_render_safe_enable_with_light_render();
        if (!function_exists('ce_settings_snapshot_preload_for_render')) {
            require_once __DIR__ . '/ce_settings_cache.php';
        }
        ce_settings_snapshot_preload_for_render();
    }

    if (empty($GLOBALS['ce_profiler']['shutdown_registered'])) {
        register_shutdown_function('ce_profiler_shutdown_flush');
        $GLOBALS['ce_profiler']['shutdown_registered'] = true;
    }

    if (!function_exists('ce_guard_reset')) {
        require_once __DIR__ . '/ce_guard.php';
    }
    ce_guard_reset();

    if (!function_exists('ce_schema_cache_reset')) {
        require_once __DIR__ . '/ce_schema_cache.php';
    }
    ce_schema_cache_reset();

    if (!function_exists('ce_risk_batch_reset')) {
        require_once __DIR__ . '/ce_risk_data_batch.php';
    }
    ce_risk_batch_reset();

    if (!function_exists('ce_control_graph_reset')) {
        require_once __DIR__ . '/ce_control_graph_cache.php';
    }
    ce_control_graph_reset();
}

function ce_profiler_build_context_hash(): string
{
    ce_profiler_ensure();
    $p = $GLOBALS['ce_profiler'];
    $payload = implode('|', [
        (string) ($p['context'] ?? ''),
        (string) ($p['risk_id'] ?? ''),
        (string) ($p['control_count'] ?? ''),
    ]);

    return substr(hash('sha256', $payload), 0, 16);
}

/**
 * @param array<string, mixed> $meta
 */
function ce_profiler_start(string $label, ?string $tag = null, array $meta = []): void
{
    if (!ce_profiler_is_active()) {
        return;
    }
    ce_profiler_ensure();
    $now = microtime(true);
    $seq = (int) $GLOBALS['ce_profiler']['span_seq']++;
    $depth = count($GLOBALS['ce_profiler']['open_stack']);
    $parent = $depth > 0 ? $GLOBALS['ce_profiler']['open_stack'][$depth - 1] : null;
    $token = $label . '#' . $seq;
    $GLOBALS['ce_profiler']['open_stack'][] = $token;
    $GLOBALS['ce_profiler']['spans'][] = [
        'token' => $token,
        'label' => $label,
        'tag' => $tag ?? ce_profiler_tag_for_label($label),
        'parent' => $parent,
        'depth' => $depth,
        'start' => $now,
        'end' => null,
        'duration_ms' => null,
        'meta' => $meta,
    ];
    $GLOBALS['ce_profiler']['function_counts'][$label] = (int) ($GLOBALS['ce_profiler']['function_counts'][$label] ?? 0) + 1;
}

function ce_profiler_end(string $label): void
{
    if (!ce_profiler_is_active()) {
        return;
    }
    ce_profiler_ensure();
    $stack = &$GLOBALS['ce_profiler']['open_stack'];
    if ($stack === []) {
        return;
    }
    $token = array_pop($stack);
    $now = microtime(true);
    for ($i = count($GLOBALS['ce_profiler']['spans']) - 1; $i >= 0; $i--) {
        if (($GLOBALS['ce_profiler']['spans'][$i]['token'] ?? '') !== $token) {
            continue;
        }
        if ($GLOBALS['ce_profiler']['spans'][$i]['end'] !== null) {
            break;
        }
        $start = (float) $GLOBALS['ce_profiler']['spans'][$i]['start'];
        $dur = ($now - $start) * 1000.0;
        $GLOBALS['ce_profiler']['spans'][$i]['end'] = $now;
        $GLOBALS['ce_profiler']['spans'][$i]['duration_ms'] = $dur;
        $agg = &$GLOBALS['ce_profiler']['aggregates'][$label];
        if (!is_array($agg)) {
            $agg = ['label' => $label, 'duration_ms' => 0.0, 'count' => 0, 'max_ms' => 0.0, 'tag' => $GLOBALS['ce_profiler']['spans'][$i]['tag']];
        }
        $agg['duration_ms'] += $dur;
        $agg['count']++;
        $agg['max_ms'] = max($agg['max_ms'], $dur);
        break;
    }
}

/**
 * @param array<string, mixed> $meta
 */
function ce_profiler_checkpoint(string $label, array $meta = []): void
{
    if (!ce_profiler_is_active()) {
        return;
    }
    ce_profiler_ensure();
    $now = microtime(true);
    $duration_ms = isset($meta['duration_ms']) ? (float) $meta['duration_ms'] : 0.0;
    $sql_key = (string) ($meta['sql'] ?? $label);
    $rows = (int) ($meta['rows'] ?? 0);

    $GLOBALS['ce_profiler']['db_queries'][] = [
        'label' => $label,
        'sql' => $sql_key,
        'rows' => $rows,
        'duration_ms' => $duration_ms,
        'at' => $now,
    ];

    if (!isset($GLOBALS['ce_profiler']['db_hotspots'][$sql_key])) {
        $GLOBALS['ce_profiler']['db_hotspots'][$sql_key] = [
            'query' => $sql_key,
            'count' => 0,
            'total_ms' => 0.0,
        ];
    }
    $GLOBALS['ce_profiler']['db_hotspots'][$sql_key]['count']++;
    $GLOBALS['ce_profiler']['db_hotspots'][$sql_key]['total_ms'] += $duration_ms;
}

function ce_profiler_tag_for_label(string $label): string
{
    if (strpos($label, 'get_risk_scores') !== false
        || strpos($label, 'ce_compute') !== false
        || strpos($label, 'ce_analysis') !== false
        || strpos($label, 'ce_simulate') !== false
        || strpos($label, 'ce_apply_control') !== false) {
        return CE_PROFILER_TAG_CE_CORE;
    }
    if (strpos($label, 'proposal') !== false) {
        return CE_PROFILER_TAG_PROPOSAL;
    }
    if (strpos($label, 'p7') !== false || strpos($label, 'ce_p7') !== false) {
        return CE_PROFILER_TAG_P7;
    }
    if (strpos($label, 'portfolio') !== false) {
        return CE_PROFILER_TAG_PORTFOLIO;
    }
    if (strpos($label, 'intelligence') !== false) {
        return CE_PROFILER_TAG_INTELLIGENCE;
    }
    if ($label === 'db_query') {
        return CE_PROFILER_TAG_DB;
    }

    return CE_PROFILER_TAG_CE_CORE;
}

function ce_profiler_sql_fingerprint(string $sql): string
{
    $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;
    $sql = preg_replace('/\'[^\']*\'/', '?', $sql) ?? $sql;
    $sql = preg_replace('/"[^"]*"/', '?', $sql) ?? $sql;
    $sql = preg_replace('/\b\d+\b/', '?', $sql) ?? $sql;
    $upper = strtoupper(ltrim($sql));
    $verb = 'QUERY';
    foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE'] as $v) {
        if (strpos($upper, $v) === 0) {
            $verb = $v;
            break;
        }
    }
    if (preg_match('/\bFROM\s+`?([a-zA-Z0-9_]+)`?/i', $sql, $m)) {
        return strtolower($verb) . ':' . strtolower($m[1]);
    }
    if (preg_match('/\bINTO\s+`?([a-zA-Z0-9_]+)`?/i', $sql, $m)) {
        return strtolower($verb) . ':' . strtolower($m[1]);
    }
    if (preg_match('/\bUPDATE\s+`?([a-zA-Z0-9_]+)`?/i', $sql, $m)) {
        return strtolower($verb) . ':' . strtolower($m[1]);
    }

    return strtolower($verb) . ':' . substr(hash('crc32b', $sql), 0, 8);
}

/**
 * @return array<string, mixed>
 */
function ce_profiler_build_report(): array
{
    ce_profiler_ensure();
    $p = $GLOBALS['ce_profiler'];
    $total_ms = ((microtime(true) - (float) ($p['start_time'] ?: microtime(true))) * 1000.0);

    $aggregates = array_values($p['aggregates'] ?? []);
    usort($aggregates, static function ($a, $b) {
        return ($b['duration_ms'] <=> $a['duration_ms']) ?: ($b['max_ms'] <=> $a['max_ms']);
    });
    $top_slowest = [];
    foreach (array_slice($aggregates, 0, 10) as $row) {
        $top_slowest[] = [
            'label' => $row['label'],
            'duration_ms' => round((float) $row['duration_ms'], 2),
            'max_ms' => round((float) $row['max_ms'], 2),
            'count' => (int) $row['count'],
            'tag' => $row['tag'] ?? CE_PROFILER_TAG_CE_CORE,
        ];
    }

    $db_hotspots = array_values($p['db_hotspots'] ?? []);
    usort($db_hotspots, static fn ($a, $b) => $b['total_ms'] <=> $a['total_ms']);
    foreach ($db_hotspots as &$h) {
        $h['total_ms'] = round((float) $h['total_ms'], 2);
    }
    unset($h);

    $warnings = ce_profiler_collect_warnings($total_ms, $aggregates, $db_hotspots);

    $call_chain = [];
    foreach ($p['spans'] ?? [] as $span) {
        if ($span['duration_ms'] === null) {
            continue;
        }
        $call_chain[] = [
            'label' => $span['label'],
            'tag' => $span['tag'] ?? '',
            'depth' => (int) ($span['depth'] ?? 0),
            'duration_ms' => round((float) $span['duration_ms'], 2),
            'parent' => $span['parent'],
        ];
    }

    $report = [
        'request_id' => (string) ($p['request_id'] ?? ''),
        'context' => (string) ($p['context'] ?? ''),
        'context_hash' => (string) ($p['context_hash'] ?? ''),
        'risk_id' => $p['risk_id'] ?? null,
        'control_count' => $p['control_count'] ?? null,
        'total_time_ms' => round($total_ms, 2),
        'top_slowest' => $top_slowest,
        'db_hotspots' => array_slice($db_hotspots, 0, 20),
        'db_query_count' => count($p['db_queries'] ?? []),
        'function_call_counts' => $p['function_counts'] ?? [],
        'warnings' => $warnings,
        'call_chain' => $call_chain,
        'spans' => $p['spans'] ?? [],
    ];

    if (function_exists('ce_guard_merge_profiler_report')) {
        $report = ce_guard_merge_profiler_report($report);
    }
    if (function_exists('ce_schema_merge_profiler_report')) {
        $report = ce_schema_merge_profiler_report($report);
    }
    if (function_exists('ce_risk_batch_merge_profiler_report')) {
        $report = ce_risk_batch_merge_profiler_report($report);
    }
    if (function_exists('ce_control_graph_merge_profiler_report')) {
        $report = ce_control_graph_merge_profiler_report($report);
    }
    if (function_exists('ce_deferral_merge_profiler_report')) {
        $report = ce_deferral_merge_profiler_report($report);
    }
    if (function_exists('ce_hydration_merge_profiler_report')) {
        $report = ce_hydration_merge_profiler_report($report);
    }
    if (function_exists('ce_render_safe_merge_profiler_report')) {
        $report = ce_render_safe_merge_profiler_report($report);
    }
    if (function_exists('ce_settings_cache_merge_profiler_report')) {
        $report = ce_settings_cache_merge_profiler_report($report);
    }
    if (function_exists('ce_incremental_merge_profiler_report')) {
        $report = ce_incremental_merge_profiler_report($report);
    }
    if (function_exists('ce_incremental_scoring_merge_profiler_report')) {
        $report = ce_incremental_scoring_merge_profiler_report($report);
    }
    if (function_exists('ce_guard_snapshot_merge_profiler_report')) {
        $report = ce_guard_snapshot_merge_profiler_report($report);
    }
    if (function_exists('ce_state_reconcile_merge_profiler_report')) {
        $report = ce_state_reconcile_merge_profiler_report($report);
    }
    if (function_exists('ce_panel_audit_merge_profiler_report')) {
        $report = ce_panel_audit_merge_profiler_report($report);
    }

    return $report;
}

/**
 * @param array<int, array<string, mixed>> $aggregates
 * @param array<int, array<string, mixed>> $db_hotspots
 * @return array<int, string>
 */
function ce_profiler_collect_warnings(float $total_ms, array $aggregates, array $db_hotspots): array
{
    ce_profiler_ensure();
    $warnings = [];
    foreach ($aggregates as $row) {
        if (($row['max_ms'] ?? 0) > CE_PROFILER_WARN_FN_MS) {
            $warnings[] = 'slow_function:' . $row['label'] . ':' . round((float) $row['max_ms'], 1) . 'ms';
        }
    }
    foreach ($aggregates as $row) {
        if (($row['label'] ?? '') === 'get_risk_scores' && ($row['max_ms'] ?? 0) > CE_PROFILER_WARN_GET_RISK_SCORES_MS) {
            $warnings[] = 'get_risk_scores_slow:' . round((float) $row['max_ms'], 1) . 'ms';
        }
    }
    $sim_count = (int) ($GLOBALS['ce_profiler']['function_counts']['ce_simulate_with_contributions'] ?? 0);
    if ($sim_count > 1) {
        $warnings[] = 'ce_simulate_with_contributions_called:' . $sim_count;
    }
    $db_count = count($GLOBALS['ce_profiler']['db_queries'] ?? []);
    if ($db_count > CE_PROFILER_WARN_DB_COUNT) {
        $warnings[] = 'db_queries_high:' . $db_count;
    }
    foreach ($db_hotspots as $h) {
        if (($h['count'] ?? 0) > CE_PROFILER_WARN_N1_REPEAT) {
            $warnings[] = 'n_plus_one:' . ($h['query'] ?? '') . ':' . (int) $h['count'];
        }
    }
    if ($total_ms > CE_PROFILER_SLOW_MS) {
        $warnings[] = 'slow_request:' . round($total_ms, 1) . 'ms';
    }

    return array_values(array_unique($warnings));
}

/**
 * @return array<string, mixed>|null
 */
function ce_profiler_flush(?bool $attach_to_response = null): ?array
{
    if (!ce_profiler_is_active()) {
        if (function_exists('ce_guard_enabled') && ce_guard_enabled() && function_exists('ce_guard_build_report')) {
            return ce_guard_merge_profiler_report([
                'warnings' => [],
                'total_time_ms' => 0,
            ]);
        }

        return null;
    }
    ce_profiler_ensure();
    if (!empty($GLOBALS['ce_profiler']['flushed'])) {
        return $GLOBALS['ce_profiler']['last_report'] ?? null;
    }

    while (!empty($GLOBALS['ce_profiler']['open_stack'])) {
        $top = $GLOBALS['ce_profiler']['open_stack'][count($GLOBALS['ce_profiler']['open_stack']) - 1];
        $label = explode('#', $top)[0] ?? $top;
        ce_profiler_end($label);
    }

    $report = ce_profiler_build_report();
    $GLOBALS['ce_profiler']['flushed'] = true;
    $GLOBALS['ce_profiler']['last_report'] = $report;

    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        header('X-CE-Profiler: enabled');
        if (!empty($report['warnings'])) {
            header('X-CE-Profiler-Warnings: ' . substr(implode(',', array_slice($report['warnings'], 0, 5)), 0, 512));
        }
    }

    $log_dir = ce_profiler_log_dir();
    if ($log_dir !== '') {
        $file = $log_dir . '/' . preg_replace('/[^a-zA-Z0-9_.-]/', '_', (string) $report['request_id']) . '.json';
        @file_put_contents($file, json_encode($report, JSON_UNESCAPED_SLASHES));
        $report['log_file'] = $file;
    }

    if (($report['total_time_ms'] ?? 0) >= CE_PROFILER_SLOW_MS) {
        ce_profiler_persist_slow_trace($report);
    }

    ce_profiler_store_baseline_snapshot($report);

    return $report;
}

function ce_profiler_shutdown_flush(): void
{
    ce_profiler_flush();
}

function ce_profiler_log_dir(): string
{
    $base = sys_get_temp_dir() . '/ce_profiler';
    if (!is_dir($base)) {
        @mkdir($base, 0775, true);
    }

    return is_dir($base) && is_writable($base) ? $base : '';
}

/**
 * @param array<string, mixed> $report
 */
function ce_profiler_persist_slow_trace(array $report): void
{
    if (!function_exists('db_open') || !function_exists('field_exists_in_table')) {
        return;
    }
    if (!field_exists_in_table('request_id', 'ce_profiler_slow_traces')) {
        return;
    }
    try {
        $db = db_open();
        $stmt = $db->prepare('
            INSERT INTO ce_profiler_slow_traces
                (request_id, context, context_hash, risk_id, control_count, total_time_ms, report_json, created_at)
            VALUES
                (:request_id, :context, :context_hash, :risk_id, :control_count, :total_ms, :report_json, NOW())
        ');
        $stmt->execute([
            ':request_id' => (string) ($report['request_id'] ?? ''),
            ':context' => (string) ($report['context'] ?? ''),
            ':context_hash' => (string) ($report['context_hash'] ?? ''),
            ':risk_id' => $report['risk_id'] ?? null,
            ':control_count' => $report['control_count'] ?? null,
            ':total_ms' => (float) ($report['total_time_ms'] ?? 0),
            ':report_json' => json_encode($report, JSON_UNESCAPED_SLASHES),
        ]);
        if (function_exists('db_close')) {
            db_close($db);
        }
    } catch (Throwable $e) {
        // Optional sink — never break the request.
    }
}

/**
 * @param array<string, mixed> $report
 */
function ce_profiler_store_baseline_snapshot(array $report): void
{
    $hash = (string) ($report['context_hash'] ?? '');
    if ($hash === '') {
        return;
    }
    if (!isset($GLOBALS['ce_profiler_baselines']) || !is_array($GLOBALS['ce_profiler_baselines'])) {
        $GLOBALS['ce_profiler_baselines'] = [];
    }
    $GLOBALS['ce_profiler_baselines'][$hash] = [
        'context' => $report['context'] ?? '',
        'risk_id' => $report['risk_id'] ?? null,
        'control_count' => $report['control_count'] ?? null,
        'total_time_ms' => $report['total_time_ms'] ?? 0,
        'top_slowest' => $report['top_slowest'] ?? [],
        'stored_at' => microtime(true),
    ];
}

/**
 * @return array<string, mixed>|null
 */
function ce_profiler_compare_baseline(?string $context_hash = null): ?array
{
    ce_profiler_ensure();
    $hash = $context_hash ?? (string) ($GLOBALS['ce_profiler']['context_hash'] ?? '');
    if ($hash === '' || empty($GLOBALS['ce_profiler_baselines'][$hash])) {
        return null;
    }
    $baseline = $GLOBALS['ce_profiler_baselines'][$hash];
    $current = ce_profiler_build_report();
    $delta_ms = round((float) $current['total_time_ms'] - (float) $baseline['total_time_ms'], 2);
    $pct = (float) $baseline['total_time_ms'] > 0
        ? round(($delta_ms / (float) $baseline['total_time_ms']) * 100, 1)
        : 0.0;

    return [
        'context_hash' => $hash,
        'baseline_total_ms' => $baseline['total_time_ms'],
        'current_total_ms' => $current['total_time_ms'],
        'delta_ms' => $delta_ms,
        'delta_pct' => $pct,
        'baseline_top_slowest' => $baseline['top_slowest'],
        'current_top_slowest' => $current['top_slowest'],
    ];
}

/**
 * Speedscope-compatible nested profile export.
 *
 * @return array<string, mixed>
 */
function ce_profiler_export_flamegraph(): array
{
    $report = ce_profiler_is_active() ? ce_profiler_build_report() : ['spans' => []];
    $events = [];
    $base = (float) ($GLOBALS['ce_profiler']['start_time'] ?? microtime(true));
    foreach ($report['spans'] ?? [] as $span) {
        if ($span['end'] === null) {
            continue;
        }
        $events[] = [
            'type' => 'O',
            'at' => round(((float) $span['start'] - $base) * 1000, 3),
            'frame' => (int) ($span['depth'] ?? 0),
            'name' => $span['label'],
        ];
        $events[] = [
            'type' => 'C',
            'at' => round(((float) $span['end'] - $base) * 1000, 3),
            'frame' => (int) ($span['depth'] ?? 0),
            'name' => $span['label'],
        ];
    }

    return [
        'format' => 'speedscope',
        'version' => 1,
        'request_id' => $report['request_id'] ?? '',
        'events' => $events,
        'spans' => $report['spans'] ?? [],
    ];
}

/**
 * @param array<string, mixed> $meta
 */
function ce_profiler_span(string $label, ?string $tag, callable $fn, array $meta = [])
{
    if (!ce_profiler_is_active()) {
        return $fn();
    }
    ce_profiler_start($label, $tag, $meta);
    try {
        return $fn();
    } finally {
        ce_profiler_end($label);
    }
}

/**
 * @return PDO|CeProfilerPdoProxy
 */
function ce_profiler_wrap_pdo(PDO $pdo)
{
    if (!ce_profiler_armed()) {
        return $pdo;
    }
    if ($pdo instanceof CeProfilerPdoProxy) {
        return $pdo;
    }

    return new CeProfilerPdoProxy($pdo);
}

/**
 * Resolve profiler context from management tab action.
 */
function ce_profiler_context_from_action(string $action): ?string
{
    switch ($action) {
        case 'edittargetrisk':
            return 'edit_target';
        case 'editmitigation':
            return 'edit_mitigation';
        default:
            return null;
    }
}

/**
 * @param array<string, mixed> $extra
 */
function ce_profiler_maybe_start_for_tab(int $risk_id, string $template, string $action = '', array $extra = []): void
{
    if (!function_exists('ce_profiler_start_request')) {
        require_once __DIR__ . '/ce_profiler.php';
    }
    $context = ce_profiler_context_from_action($action);
    if ($context === null && $template === 'details' && $action === '') {
        return;
    }
    if ($context === null) {
        return;
    }

    ce_profiler_ensure();
    if (!empty($GLOBALS['ce_profiler']['active'])) {
        $GLOBALS['ce_profiler']['context'] = $context;
        if ($risk_id > 0) {
            $GLOBALS['ce_profiler']['risk_id'] = $risk_id;
        }
        $GLOBALS['ce_profiler']['context_hash'] = ce_profiler_build_context_hash();

        return;
    }

    ce_profiler_start_request(array_merge([
        'context' => $context,
        'request_id' => uniqid('ceprof_', true),
        'risk_id' => $risk_id,
    ], $extra));
}

/**
 * Lightweight PDO proxy — delegates all calls; instruments prepare/query/exec.
 */
final class CeProfilerPdoProxy
{
    private PDO $inner;

    public function __construct(PDO $inner)
    {
        $this->inner = $inner;
    }

    public function prepare($statement, $options = [])
    {
        $stmt = $this->inner->prepare($statement, $options);
        if ($stmt === false) {
            return false;
        }

        return new CeProfilerPdoStatementProxy($stmt, (string) $statement);
    }

    public function query($query, $fetchMode = null, ...$fetchModeArgs)
    {
        $start = microtime(true);
        $stmt = $fetchMode === null
            ? $this->inner->query($query)
            : $this->inner->query($query, $fetchMode, ...$fetchModeArgs);
        if (ce_profiler_is_active() && $stmt !== false) {
            ce_profiler_checkpoint('db_query', [
                'sql' => ce_profiler_sql_fingerprint((string) $query),
                'rows' => 0,
                'duration_ms' => (microtime(true) - $start) * 1000.0,
            ]);
        }

        return $stmt;
    }

    public function exec($statement)
    {
        $start = microtime(true);
        $result = $this->inner->exec($statement);
        if (ce_profiler_is_active()) {
            ce_profiler_checkpoint('db_query', [
                'sql' => ce_profiler_sql_fingerprint((string) $statement),
                'rows' => is_int($result) ? $result : 0,
                'duration_ms' => (microtime(true) - $start) * 1000.0,
            ]);
        }

        return $result;
    }

    public function __call(string $name, array $args)
    {
        return $this->inner->$name(...$args);
    }
}

/**
 * @internal
 */
final class CeProfilerPdoStatementProxy
{
    private PDOStatement $inner;
    private string $sql;

    public function __construct(PDOStatement $inner, string $sql)
    {
        $this->inner = $inner;
        $this->sql = $sql;
    }

    public function execute($params = null): bool
    {
        $start = microtime(true);
        $ok = $this->inner->execute($params);
        if (ce_profiler_is_active()) {
            $rows = 0;
            try {
                $rows = $this->inner->rowCount();
            } catch (Throwable $e) {
                $rows = 0;
            }
            ce_profiler_checkpoint('db_query', [
                'sql' => ce_profiler_sql_fingerprint($this->sql),
                'rows' => $rows,
                'duration_ms' => (microtime(true) - $start) * 1000.0,
            ]);
        }

        return $ok;
    }

    public function __call(string $name, array $args)
    {
        return $this->inner->$name(...$args);
    }
}
