<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.3.4 — Anti-Cascade Guard (request-level execution control).
 */

const CE_GUARD_MODE_WARNING = 'warning';
const CE_GUARD_MODE_MEMOIZE = 'memoize';
const CE_GUARD_MODE_SHORT_CIRCUIT = 'short_circuit';
const CE_GUARD_MODE_STRICT = 'strict';

const CE_GUARD_MISS = '__ce_guard_miss__';

/**
 * @return array<string, array<string, int|bool>>
 */
function ce_guard_thresholds(): array
{
    return [
        'get_risk_scores' => ['soft' => 3, 'hard' => 5, 'memo' => true],
        'ce_analysis_load_base' => ['soft' => 3, 'hard' => 5, 'memo' => true],
        'ce_proposal_target_ce_rows_for_risk' => ['soft' => 3, 'hard' => 10, 'memo' => true],
        'ce_simulate_with_contributions' => ['soft' => 1, 'hard' => 2, 'memo' => true, 'forbidden_edit' => true],
        'ce_p7_load_risk_context' => ['soft' => 1, 'hard' => 2, 'memo' => true, 'forbidden_edit' => true],
        'ce_intelligence_enrich_scores' => ['soft' => 3, 'hard' => 10, 'memo' => true],
        'field_exists_in_table' => ['soft' => 5, 'hard' => 50, 'memo' => true, 'db_proxy' => true],
    ];
}

function ce_guard_reset(): void
{
    $GLOBALS['ce_guard_registry'] = [];
    $GLOBALS['ce_guard_memo'] = [];
    $GLOBALS['ce_guard_last'] = [];
    $GLOBALS['ce_guard_flags'] = [];
    $GLOBALS['ce_guard_warnings'] = [];
}

function ce_guard_ensure(): void
{
    if (!isset($GLOBALS['ce_guard_registry']) || !is_array($GLOBALS['ce_guard_registry'])) {
        ce_guard_reset();
    }
}

function ce_guard_enabled(): bool
{
    if (!empty($GLOBALS['ce_guard_force'])) {
        return true;
    }
    if (!empty($GLOBALS['ce_settings_snapshot_loaded']) && is_array($GLOBALS['ce_settings_snapshot'] ?? null)) {
        return ($GLOBALS['ce_settings_snapshot']['ce_guard_enabled'] ?? '1') !== '0';
    }
    if (isset($GLOBALS['setting_ce_guard_enabled'])) {
        return $GLOBALS['setting_ce_guard_enabled'] !== '0';
    }
    if (function_exists('get_setting')) {
        $v = get_setting('ce_guard_enabled');
        if ($v === '0') {
            return false;
        }
        if ($v === '1') {
            return true;
        }
    }
    if (function_exists('ce_profiler_armed') && ce_profiler_armed()) {
        return true;
    }

    return true;
}

function ce_guard_mode(): string
{
    if (!empty($GLOBALS['ce_guard_mode_override'])) {
        return (string) $GLOBALS['ce_guard_mode_override'];
    }
    if (!empty($GLOBALS['ce_settings_snapshot_loaded']) && is_array($GLOBALS['ce_settings_snapshot'] ?? null)) {
        $mode = (string) ($GLOBALS['ce_settings_snapshot']['ce_guard_mode'] ?? '');
        if ($mode !== '') {
            return $mode;
        }
    }
    if (isset($GLOBALS['setting_ce_guard_mode'])) {
        $mode = (string) $GLOBALS['setting_ce_guard_mode'];
        if ($mode !== '') {
            return $mode;
        }
    }
    if (function_exists('get_setting')) {
        $mode = get_setting('ce_guard_mode');
        if (is_string($mode) && $mode !== '') {
            return $mode;
        }
    }

    return CE_GUARD_MODE_WARNING;
}

function ce_guard_mode_rank(string $mode): int
{
    return match ($mode) {
        CE_GUARD_MODE_STRICT => 4,
        CE_GUARD_MODE_SHORT_CIRCUIT => 3,
        CE_GUARD_MODE_MEMOIZE => 2,
        default => 1,
    };
}

function ce_guard_is_guarded(string $fn): bool
{
    return array_key_exists($fn, ce_guard_thresholds());
}

function ce_guard_request_context(): string
{
    if (isset($GLOBALS['ce_profiler']['context'])) {
        return (string) $GLOBALS['ce_profiler']['context'];
    }

    return '';
}

function ce_guard_is_edit_context(): bool
{
    return in_array(ce_guard_request_context(), ['edit_target', 'edit_mitigation'], true);
}

function ce_guard_caller_label(): string
{
    $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4);
    $pick = $trace[3]['function'] ?? ($trace[2]['function'] ?? ($trace[1]['function'] ?? 'unknown'));

    return (string) $pick;
}

function ce_guard_memo_key(string $fn, array $args): string
{
    return $fn . ':' . hash('xxh128', serialize($args));
}

/**
 * Drop memoized results for a guarded function (e.g. after L/I mutation).
 *
 * @param array<int, mixed>|null $memoArgs When null, clears all memo entries for $fn.
 */
function ce_guard_invalidate_memo(string $fn, ?array $memoArgs = null): void
{
    ce_guard_ensure();

    if ($memoArgs === null) {
        foreach (array_keys($GLOBALS['ce_guard_memo']) as $key) {
            if (strncmp($key, $fn . ':', strlen($fn) + 1) === 0) {
                unset($GLOBALS['ce_guard_memo'][$key]);
            }
        }

        return;
    }

    unset($GLOBALS['ce_guard_memo'][ce_guard_memo_key($fn, $memoArgs)]);
}

/**
 * @return array<string, mixed>
 */
function ce_guard_registry_entry(string $fn): array
{
    ce_guard_ensure();
    if (!isset($GLOBALS['ce_guard_registry'][$fn])) {
        $GLOBALS['ce_guard_registry'][$fn] = [
            'count' => 0,
            'total_time_ms' => 0.0,
            'callers' => [],
        ];
    }

    return $GLOBALS['ce_guard_registry'][$fn];
}

function ce_guard_add_flag(string $flag): void
{
    ce_guard_ensure();
    $GLOBALS['ce_guard_flags'][$flag] = true;
}

function ce_guard_add_warning(string $warning): void
{
    ce_guard_ensure();
    $GLOBALS['ce_guard_warnings'][] = $warning;
    if (function_exists('ce_profiler_is_active') && ce_profiler_is_active()) {
        ce_profiler_ensure();
        $GLOBALS['ce_profiler']['warnings'][] = $warning;
    }
}

function ce_guard_evaluate(string $fn): void
{
    if (!ce_guard_is_guarded($fn)) {
        return;
    }
    ce_guard_ensure();
    ce_guard_registry_entry($fn);
    $count = (int) ($GLOBALS['ce_guard_registry'][$fn]['count'] ?? 0);
    $cfg = ce_guard_thresholds()[$fn];
    $soft = (int) ($cfg['soft'] ?? 3);
    $hard = (int) ($cfg['hard'] ?? 10);

    if ($count > $soft) {
        ce_guard_add_flag("CASCADE:{$fn}");
        ce_guard_add_warning("CASCADE: {$fn} called {$count}× (threshold {$soft})");
    }
    $total_ms = (float) ($GLOBALS['ce_guard_registry'][$fn]['total_time_ms'] ?? 0);
    if ($total_ms > 300 && $count > 1) {
        ce_guard_add_flag("MULTIPLIED_COST:{$fn}");
        ce_guard_add_warning("MULTIPLIED COST: {$fn} total " . round($total_ms, 1) . "ms across {$count} calls");
    }
    if (!empty($cfg['db_proxy']) && $count > $soft) {
        ce_guard_add_flag("N+1_RISK:{$fn}");
    }
    if (!empty($cfg['forbidden_edit']) && ce_guard_is_edit_context() && $count >= 1) {
        ce_guard_add_flag("ARCH_VIOLATION:{$fn}");
        ce_guard_add_warning("ARCHITECTURAL VIOLATION: {$fn} in " . ce_guard_request_context());
    }
    if ($count > $hard) {
        ce_guard_add_flag("HARD_LIMIT:{$fn}");
    }
}

/**
 * @param mixed $result
 */
function ce_guard_store_result(string $fn, string $memoKey, $result): void
{
    ce_guard_ensure();
    $GLOBALS['ce_guard_last'][$fn] = $result;
    $cfg = ce_guard_thresholds()[$fn] ?? [];
    if (!empty($cfg['memo'])) {
        $GLOBALS['ce_guard_memo'][$memoKey] = $result;
    }
}

/**
 * @return mixed
 */
function ce_guard_forbidden_fallback(string $fn)
{
    return match ($fn) {
        'ce_p7_load_risk_context' => false,
        'ce_simulate_with_contributions' => [
            'risk' => 0,
            'L' => 0,
            'I' => 0,
            'scores' => ['inherent' => 0, 'current' => 0, 'target' => 0],
            'contributions' => [],
            'control_contributions' => [],
            'validation' => [],
            'messaging' => ['blocked_by' => 'ce_guard'],
        ],
        default => null,
    };
}

/**
 * @return mixed CE_GUARD_MISS sentinel or cached value
 */
function ce_guard_try_memo(string $fn, string $memoKey)
{
    if (ce_guard_mode_rank(ce_guard_mode()) < ce_guard_mode_rank(CE_GUARD_MODE_MEMOIZE)) {
        return CE_GUARD_MISS;
    }
    ce_guard_ensure();
    if (array_key_exists($memoKey, $GLOBALS['ce_guard_memo'])) {
        return $GLOBALS['ce_guard_memo'][$memoKey];
    }

    return CE_GUARD_MISS;
}

/**
 * @return mixed
 */
function ce_guard_try_short_circuit(string $fn, string $memoKey)
{
    if (ce_guard_mode_rank(ce_guard_mode()) < ce_guard_mode_rank(CE_GUARD_MODE_SHORT_CIRCUIT)) {
        return CE_GUARD_MISS;
    }
    ce_guard_ensure();
    $cfg = ce_guard_thresholds()[$fn] ?? [];
    $hard = (int) ($cfg['hard'] ?? 10);
    ce_guard_registry_entry($fn);
    if ((int) ($GLOBALS['ce_guard_registry'][$fn]['count'] ?? 0) <= $hard) {
        return CE_GUARD_MISS;
    }
    if (array_key_exists($memoKey, $GLOBALS['ce_guard_memo'])) {
        return $GLOBALS['ce_guard_memo'][$memoKey];
    }
    if (array_key_exists($fn, $GLOBALS['ce_guard_last'])) {
        return $GLOBALS['ce_guard_last'][$fn];
    }

    return CE_GUARD_MISS;
}

/**
 * Execute a guarded function with optional memoization / short-circuit.
 *
 * @param array<int, mixed> $memoArgs
 * @return mixed
 */
function ce_guard_wrap(string $fn, callable $callback, array $memoArgs = [], ?string $profilerTag = null)
{
    if (!ce_guard_enabled() || !ce_guard_is_guarded($fn)) {
        return $callback();
    }

    if (!function_exists('ce_profiler_start')) {
        require_once __DIR__ . '/ce_profiler.php';
    }

    ce_guard_ensure();
    ce_guard_registry_entry($fn);
    $GLOBALS['ce_guard_registry'][$fn]['count'] = (int) ($GLOBALS['ce_guard_registry'][$fn]['count'] ?? 0) + 1;
    $caller = ce_guard_caller_label();
    $GLOBALS['ce_guard_registry'][$fn]['callers'][$caller] = (int) ($GLOBALS['ce_guard_registry'][$fn]['callers'][$caller] ?? 0) + 1;

    $cfg = ce_guard_thresholds()[$fn] ?? [];
    if (!empty($cfg['forbidden_edit']) && ce_guard_is_edit_context()
        && ce_guard_mode_rank(ce_guard_mode()) >= ce_guard_mode_rank(CE_GUARD_MODE_MEMOIZE)
    ) {
        ce_guard_evaluate($fn);
        return ce_guard_forbidden_fallback($fn);
    }

    ce_guard_evaluate($fn);

    if (ce_guard_mode() === CE_GUARD_MODE_STRICT) {
        $soft = (int) ($cfg['soft'] ?? 3);
        $current_count = (int) ($GLOBALS['ce_guard_registry'][$fn]['count'] ?? 0);
        if ($current_count > $soft) {
            throw new RuntimeException("Anti-Cascade Guard triggered: {$fn} called {$current_count}× (threshold {$soft})");
        }
    }

    $memoKey = ce_guard_memo_key($fn, $memoArgs);
    $memoHit = ce_guard_try_memo($fn, $memoKey);
    if ($memoHit !== CE_GUARD_MISS) {
        return $memoHit;
    }

    $short = ce_guard_try_short_circuit($fn, $memoKey);
    if ($short !== CE_GUARD_MISS) {
        return $short;
    }

    $tag = $profilerTag ?? (function_exists('ce_profiler_tag_for_label') ? ce_profiler_tag_for_label($fn) : 'CE_CORE');
    ce_profiler_start($fn, $tag);
    $start = microtime(true);
    try {
        $result = $callback();
    } finally {
        $elapsed = (microtime(true) - $start) * 1000.0;
        ce_profiler_end($fn);
        $GLOBALS['ce_guard_registry'][$fn]['total_time_ms'] = (float) ($GLOBALS['ce_guard_registry'][$fn]['total_time_ms'] ?? 0) + $elapsed;
    }

    ce_guard_store_result($fn, $memoKey, $result);

    return $result;
}

/**
 * Hook from ce_profiler_start for functions not routed through ce_guard_wrap.
 */
function ce_guard_on_profiler_start(string $label): void
{
    if (!ce_guard_enabled() || !ce_guard_is_guarded($label)) {
        return;
    }
    ce_guard_ensure();
    ce_guard_registry_entry($label);
    $GLOBALS['ce_guard_registry'][$label]['count'] = (int) ($GLOBALS['ce_guard_registry'][$label]['count'] ?? 0) + 1;
    $caller = ce_guard_caller_label();
    $GLOBALS['ce_guard_registry'][$label]['callers'][$caller] = (int) ($GLOBALS['ce_guard_registry'][$label]['callers'][$caller] ?? 0) + 1;
    ce_guard_evaluate($label);
}

/**
 * @return array<string, mixed>
 */
function ce_guard_build_report(): array
{
    ce_guard_ensure();
    $repeaters = [];
    foreach ($GLOBALS['ce_guard_registry'] as $fn => $entry) {
        $repeaters[] = [
            'fn' => $fn,
            'count' => (int) ($entry['count'] ?? 0),
            'total_time_ms' => round((float) ($entry['total_time_ms'] ?? 0), 2),
        ];
    }
    usort($repeaters, static fn ($a, $b) => $b['count'] <=> $a['count']);

    $cascade_flags = [];
    foreach (array_keys($GLOBALS['ce_guard_flags'] ?? []) as $flag) {
        if (strpos($flag, 'CASCADE:') === 0) {
            $fn = substr($flag, 8);
            $cfg = ce_guard_thresholds()[$fn] ?? ['soft' => 3];
            $count = (int) (($GLOBALS['ce_guard_registry'][$fn]['count'] ?? 0));
            $cascade_flags[] = "{$fn} > threshold ({$count} > " . (int) $cfg['soft'] . ')';
            continue;
        }
        if (strpos($flag, 'HARD_LIMIT:') === 0) {
            $fn = substr($flag, 11);
            $count = (int) (($GLOBALS['ce_guard_registry'][$fn]['count'] ?? 0));
            $hard = (int) ((ce_guard_thresholds()[$fn]['hard'] ?? 10));
            $cascade_flags[] = "{$fn} > hard_limit ({$count} > {$hard})";
            continue;
        }
        $cascade_flags[] = str_replace('_', ' ', strtolower($flag));
    }

    $call_counts = [];
    foreach ($GLOBALS['ce_guard_registry'] as $fn => $entry) {
        $call_counts[$fn] = (int) ($entry['count'] ?? 0);
    }

    return [
        'top_repeaters' => array_slice($repeaters, 0, 15),
        'cascade_flags' => array_values(array_unique($cascade_flags)),
        'call_counts' => $call_counts,
        'guard_warnings' => array_values(array_unique($GLOBALS['ce_guard_warnings'] ?? [])),
        'guard_mode' => ce_guard_mode(),
    ];
}

/**
 * Normalize guard UI state — always returns complete behavioral flags (never blocks render).
 *
 * @param array<string, mixed> $state
 * @return array<string, mixed>
 */
function ce_guard_normalize(array $state): array
{
    $controls_locked = !empty($state['controls_locked']) || !empty($state['controls_approval_locked']);
    $can_edit = array_key_exists('can_edit', $state) ? !empty($state['can_edit']) : true;
    $user_can_edit = array_key_exists('user_can_edit', $state)
        ? !empty($state['user_can_edit'])
        : $can_edit;

    return [
        'can_edit' => $can_edit,
        'user_can_edit' => $user_can_edit,
        'can_edit_mitigation' => !empty($state['can_edit_mitigation']) || ($can_edit && !$controls_locked),
        'can_edit_target' => !empty($state['can_edit_target']) || $user_can_edit,
        'controls_readonly' => !empty($state['controls_readonly']),
        'controls_locked' => $controls_locked,
        'controls_approval_locked' => $controls_locked,
        'is_locked' => !empty($state['is_locked']) || $controls_locked,
        'approval_state' => (string) ($state['approval_state'] ?? ($controls_locked ? 'locked' : 'open')),
        'sync_path' => (string) ($state['sync_path'] ?? ''),
        'sync_forbidden' => $state['sync_forbidden'] ?? null,
        'has_mitigation' => !empty($state['has_mitigation']),
        'has_target' => !empty($state['has_target']),
        'lifecycle_phase' => (string) ($state['lifecycle_phase'] ?? 'current'),
        'reason' => $state['reason'] ?? null,
        'panels' => is_array($state['panels'] ?? null) ? $state['panels'] : [
            'summary' => true,
            'controls' => true,
            'mitigation' => true,
            'target' => true,
        ],
    ];
}

/**
 * Canonical guard hash from normalized behavioral state.
 */
function ce_guard_hash_from_state(array $state): string
{
    if (!function_exists('ce_state_reconcile_hash')) {
        require_once realpath(__DIR__ . '/ce_state_reconcile.php');
    }
    $normalized = ce_guard_normalize($state);

    return ce_state_reconcile_hash(ce_state_reconcile_canonical($normalized));
}

/**
 * Render-safe UI guard resolution via guard snapshot (P6.4e).
 *
 * @return array<string, mixed>|null null when full compute path should run
 */
function ce_guard_resolve_ui_for_render(int $display_risk_id, string $tab_context = 'mitigation', string $status = 'current', string $mode = 'view'): ?array
{
    if (!function_exists('ce_render_safe_mode_is_active')) {
        require_once realpath(__DIR__ . '/ce_render_safe.php');
    }
    if (!ce_render_safe_mode_is_active() && empty($GLOBALS['ce_light_render'])) {
        return null;
    }
    if (!function_exists('ce_guard_snapshot_ui_resolve')) {
        require_once realpath(__DIR__ . '/ce_guard_snapshot.php');
    }

    return ce_guard_snapshot_ui_resolve($display_risk_id, $tab_context, $status, $mode);
}

/**
 * Merge guard data into profiler report.
 *
 * @param array<string, mixed> $report
 * @return array<string, mixed>
 */
function ce_guard_merge_profiler_report(array $report): array
{
    if (!ce_guard_enabled()) {
        return $report;
    }
    $guard = ce_guard_build_report();
    $report['top_repeaters'] = $guard['top_repeaters'];
    $report['cascade_flags'] = $guard['cascade_flags'];
    $report['call_counts'] = $guard['call_counts'];
    $report['guard_mode'] = $guard['guard_mode'];
    $report['warnings'] = array_values(array_unique(array_merge(
        $report['warnings'] ?? [],
        $guard['guard_warnings'] ?? []
    )));

    return $report;
}
