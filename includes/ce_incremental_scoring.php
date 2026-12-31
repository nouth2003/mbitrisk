<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.5 — incremental scoring engine (diff-only recompute, sub-50ms updates).
 *
 * Builds on ce_incremental_compute.php; adds state diff, partial cache, anti-cascade.
 */

const CE_INCREMENTAL_SCORE_CACHE_TTL = 300;
const CE_INCREMENTAL_SCORING_MIN_INTERVAL_MS = 50.0;

function ce_incremental_scoring_enabled(): bool
{
    if (!empty($GLOBALS['ce_incremental_scoring_force'])) {
        return true;
    }
    if (!empty($GLOBALS['ce_settings_snapshot_loaded']) && is_array($GLOBALS['ce_settings_snapshot'] ?? null)) {
        return ($GLOBALS['ce_settings_snapshot']['ce_incremental_scoring_enabled'] ?? '1') !== '0';
    }
    if (isset($GLOBALS['setting_ce_incremental_scoring_enabled'])) {
        return $GLOBALS['setting_ce_incremental_scoring_enabled'] !== '0';
    }

    return true;
}

function ce_incremental_scoring_stats_reset(): void
{
    $GLOBALS['ce_incremental_scoring_stats'] = [
        'update_calls' => 0,
        'cache_hits' => 0,
        'noop_skips' => 0,
        'cascade_skips' => 0,
        'guard_aborts' => 0,
        'incremental_scoring_ms' => 0.0,
        'delta_detect_ms' => 0.0,
    ];
    if (!isset($GLOBALS['ce_score_cache']) || !is_array($GLOBALS['ce_score_cache'])) {
        $GLOBALS['ce_score_cache'] = [];
    }
    if (!isset($GLOBALS['ce_incremental_scoring_last_ms']) || !is_array($GLOBALS['ce_incremental_scoring_last_ms'])) {
        $GLOBALS['ce_incremental_scoring_last_ms'] = [];
    }
}

/**
 * @return array<string, mixed>
 */
function ce_incremental_scoring_stats(): array
{
    if (!isset($GLOBALS['ce_incremental_scoring_stats']) || !is_array($GLOBALS['ce_incremental_scoring_stats'])) {
        ce_incremental_scoring_stats_reset();
    }

    return $GLOBALS['ce_incremental_scoring_stats'];
}

/**
 * @return array<string, mixed>
 */
function ce_incremental_scoring_merge_profiler_report(array $report): array
{
    if (!ce_incremental_scoring_enabled()) {
        return $report;
    }

    $stats = ce_incremental_scoring_stats();
    $report['incremental_scoring'] = [
        'update_calls' => (int) ($stats['update_calls'] ?? 0),
        'cache_hits' => (int) ($stats['cache_hits'] ?? 0),
        'noop_skips' => (int) ($stats['noop_skips'] ?? 0),
        'cascade_skips' => (int) ($stats['cascade_skips'] ?? 0),
        'guard_aborts' => (int) ($stats['guard_aborts'] ?? 0),
        'incremental_scoring_ms' => round((float) ($stats['incremental_scoring_ms'] ?? 0.0), 2),
        'delta_detect_ms' => round((float) ($stats['delta_detect_ms'] ?? 0.0), 2),
    ];

    return $report;
}

function ce_score_cache_key(int $risk_id, string $mode): string
{
    return 'ce_score_cache:' . $risk_id . ':' . ($mode === 'planned' ? 'planned' : 'current');
}

/**
 * @return array<string, mixed>|null
 */
function ce_score_cache_get(int $risk_id, string $mode): ?array
{
    if (!isset($GLOBALS['ce_score_cache']) || !is_array($GLOBALS['ce_score_cache'])) {
        $GLOBALS['ce_score_cache'] = [];
    }

    $key = ce_score_cache_key($risk_id, $mode);
    $entry = $GLOBALS['ce_score_cache'][$key] ?? null;
    if (!is_array($entry)) {
        return null;
    }

    $age = microtime(true) - (float) ($entry['stored_at'] ?? 0);
    if ($age > CE_INCREMENTAL_SCORE_CACHE_TTL) {
        unset($GLOBALS['ce_score_cache'][$key]);

        return null;
    }

    return $entry;
}

/**
 * @param array<string, mixed> $entry
 */
function ce_score_cache_store(int $risk_id, string $mode, array $entry): void
{
    if (!isset($GLOBALS['ce_score_cache']) || !is_array($GLOBALS['ce_score_cache'])) {
        $GLOBALS['ce_score_cache'] = [];
    }

    $entry['stored_at'] = microtime(true);
    $GLOBALS['ce_score_cache'][ce_score_cache_key($risk_id, $mode)] = $entry;
}

function ce_score_cache_invalidate(int $risk_id, ?string $mode = null): void
{
    if (!isset($GLOBALS['ce_score_cache']) || !is_array($GLOBALS['ce_score_cache'])) {
        return;
    }

    if ($mode === null) {
        unset($GLOBALS['ce_score_cache'][ce_score_cache_key($risk_id, 'current')]);
        unset($GLOBALS['ce_score_cache'][ce_score_cache_key($risk_id, 'planned')]);

        return;
    }

    unset($GLOBALS['ce_score_cache'][ce_score_cache_key($risk_id, $mode)]);
}

/**
 * Normalize scoring input state for diff + hash.
 *
 * @param array<string, mixed> $state
 * @return array<string, mixed>
 */
function ce_incremental_scoring_normalize_state(array $state): array
{
    $mode = ($state['ce_status'] ?? $state['status'] ?? $state['mode'] ?? 'current') === 'planned' ? 'planned' : 'current';
    $control_ids = [];
    $controls_norm = [];

    foreach ($state['controls'] ?? [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $control_ids[$cid] = $cid;
        $controls_norm[$cid] = [
            'control_id' => $cid,
            'de_l' => round((float) ($row['de_l'] ?? $row['de_likelihood'] ?? 0), 4),
            'de_i' => round((float) ($row['de_i'] ?? $row['de_impact'] ?? 0), 4),
            'ce_l' => round((float) ($row['ce_l'] ?? $row['ce_likelihood'] ?? 0), 4),
            'ce_i' => round((float) ($row['ce_i'] ?? $row['ce_impact'] ?? 0), 4),
            'eff_l' => round((float) ($row['eff_l'] ?? $row['effective_l'] ?? $row['effectiveness_likelihood'] ?? 0), 4),
            'eff_i' => round((float) ($row['eff_i'] ?? $row['effective_i'] ?? $row['effectiveness_impact'] ?? 0), 4),
        ];
    }

    if (!empty($state['control_ids_added']) && is_array($state['control_ids_added'])) {
        foreach ($state['control_ids_added'] as $cid) {
            $cid = (int) $cid;
            if ($cid > 0) {
                $control_ids[$cid] = $cid;
            }
        }
    }

    ksort($control_ids);
    ksort($controls_norm);

    return [
        'risk_id' => (int) ($state['risk_id'] ?? 0),
        'mode' => $mode,
        'target_mode' => $mode === 'planned',
        'control_ids' => array_values($control_ids),
        'controls' => array_values($controls_norm),
        'guard_hash' => (string) ($state['guard_hash'] ?? ''),
    ];
}

/**
 * @param array<string, mixed> $state
 */
function ce_incremental_scoring_state_hash(array $state): string
{
    $norm = ce_incremental_scoring_normalize_state($state);
    $payload = [
        'control_ids' => $norm['control_ids'],
        'controls' => $norm['controls'],
        'mode' => $norm['mode'],
    ];

    return md5(json_encode($payload, JSON_THROW_ON_ERROR));
}

/**
 * @param array<string, mixed> $prev_state
 * @param array<string, mixed> $new_state
 * @return array<string, bool>
 */
function ce_incremental_detect_delta(array $prev_state, array $new_state): array
{
    $t0 = microtime(true);
    ce_incremental_scoring_stats();

    $prev = ce_incremental_scoring_normalize_state($prev_state);
    $new = ce_incremental_scoring_normalize_state($new_state);

    $prev_ids = md5(json_encode($prev['control_ids'], JSON_THROW_ON_ERROR));
    $new_ids = md5(json_encode($new['control_ids'], JSON_THROW_ON_ERROR));
    $controls_changed = $prev_ids !== $new_ids;

    $likelihood_changed = false;
    $impact_changed = false;

    if (!$controls_changed) {
        $prev_by = [];
        foreach ($prev['controls'] as $row) {
            $prev_by[(int) $row['control_id']] = $row;
        }
        foreach ($new['controls'] as $row) {
            $cid = (int) $row['control_id'];
            $old = $prev_by[$cid] ?? ['ce_l' => 0, 'ce_i' => 0, 'eff_l' => 0, 'eff_i' => 0, 'de_l' => 0, 'de_i' => 0];
            if (abs((float) $row['ce_l'] - (float) $old['ce_l']) > 1e-6
                || abs((float) $row['eff_l'] - (float) $old['eff_l']) > 1e-6
                || abs((float) $row['de_l'] - (float) $old['de_l']) > 1e-6
            ) {
                $likelihood_changed = true;
            }
            if (abs((float) $row['ce_i'] - (float) $old['ce_i']) > 1e-6
                || abs((float) $row['eff_i'] - (float) $old['eff_i']) > 1e-6
                || abs((float) $row['de_i'] - (float) $old['de_i']) > 1e-6
            ) {
                $impact_changed = true;
            }
        }
    } else {
        $likelihood_changed = true;
        $impact_changed = true;
    }

    if ($prev['target_mode'] !== $new['target_mode']) {
        $likelihood_changed = true;
        $impact_changed = true;
    }

    $delta = [
        'likelihood_changed' => $likelihood_changed || $controls_changed,
        'impact_changed' => $impact_changed || $controls_changed,
        'controls_changed' => $controls_changed,
        'target_mode' => $new['target_mode'],
    ];

    $GLOBALS['ce_incremental_scoring_stats']['delta_detect_ms'] = (float) ($GLOBALS['ce_incremental_scoring_stats']['delta_detect_ms'] ?? 0)
        + ((microtime(true) - $t0) * 1000.0);

    return $delta;
}

/**
 * @param array<string, bool> $delta
 */
function ce_incremental_is_noop(array $delta): bool
{
    return empty($delta['likelihood_changed'])
        && empty($delta['impact_changed'])
        && empty($delta['controls_changed']);
}

/**
 * Build input state from POST/JSON payload.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function ce_extract_input_state(array $input): array
{
    $state = [
        'risk_id' => (int) ($input['risk_id'] ?? $input['id'] ?? 0),
        'guard_hash' => (string) ($input['guard_hash'] ?? ''),
    ];

    if (isset($input['ce_status'])) {
        $state['ce_status'] = (string) $input['ce_status'];
    } elseif (isset($input['status'])) {
        $state['ce_status'] = (string) $input['status'];
    }

    if (isset($input['changes']) && is_array($input['changes'])) {
        $state = array_merge($state, $input['changes']);
    } else {
        if (isset($input['controls']) && is_array($input['controls'])) {
            $state['controls'] = $input['controls'];
        }
        if (isset($input['control_ids_added'])) {
            $state['control_ids_added'] = $input['control_ids_added'];
        }
        if (isset($input['control_ids_removed'])) {
            $state['control_ids_removed'] = $input['control_ids_removed'];
        }
    }

    return ce_incremental_scoring_normalize_state($state);
}

/**
 * @return array<string, mixed>
 */
function ce_fetch_cached_state(int $risk_id, string $mode = 'current'): array
{
    $cached = ce_score_cache_get($risk_id, $mode);
    if (is_array($cached) && isset($cached['input_state']) && is_array($cached['input_state'])) {
        return $cached['input_state'];
    }

    return ce_incremental_scoring_bootstrap_state($risk_id, $mode);
}

function ce_incremental_scoring_db_percent(float $v): float
{
    if ($v > 0.0 && $v <= 1.0) {
        return round($v * 100.0, 4);
    }

    return round($v, 4);
}

/**
 * @return array<string, mixed>
 */
function ce_incremental_scoring_bootstrap_state(int $risk_id, string $mode): array
{
    if (!function_exists('ce_get_cached_risk_state')) {
        require_once realpath(__DIR__ . '/ce_incremental_compute.php');
    }

    $risk_state = ce_get_cached_risk_state($risk_id);
    if ($risk_state === false) {
        return ['risk_id' => $risk_id, 'mode' => $mode, 'controls' => [], 'control_ids' => []];
    }

    $bucket = ($mode === 'planned') ? 'planned' : 'current';
    $controls = [];
    foreach ($risk_state['controls'][$bucket] ?? [] as $cid => $row) {
        if (!is_array($row)) {
            continue;
        }
        $controls[] = [
            'control_id' => (int) $cid,
            'eff_l' => ce_incremental_scoring_db_percent((float) ($row['effectiveness_likelihood'] ?? 0)),
            'eff_i' => ce_incremental_scoring_db_percent((float) ($row['effectiveness_impact'] ?? 0)),
            'ce_l' => ce_incremental_scoring_db_percent((float) ($row['ce_likelihood'] ?? 0)),
            'ce_i' => ce_incremental_scoring_db_percent((float) ($row['ce_impact'] ?? 0)),
            'de_l' => ce_incremental_scoring_db_percent((float) ($row['de_likelihood'] ?? 0)),
            'de_i' => ce_incremental_scoring_db_percent((float) ($row['de_impact'] ?? 0)),
        ];
    }

    return ce_incremental_scoring_normalize_state([
        'risk_id' => $risk_id,
        'ce_status' => $mode,
        'controls' => $controls,
    ]);
}

/**
 * Selective dimension recompute using partial CE cache.
 *
 * @param array<string, bool> $delta_flags
 * @return array<string, mixed>
 */
function ce_incremental_recompute(int $risk_id, array $delta_flags, array $new_state, ?array $partial = null): array
{
    if (!function_exists('ce_compute_ce')) {
        require_once realpath(__DIR__ . '/ce_compute_ce.php');
    }
    if (!function_exists('ce_get_cached_risk_state')) {
        require_once realpath(__DIR__ . '/ce_incremental_compute.php');
    }

    $mode = ($new_state['mode'] ?? 'current') === 'planned' ? 'planned' : 'current';
    $status = $mode;

    if (ce_incremental_is_noop($delta_flags) && is_array($partial) && !empty($partial['result'])) {
        ce_incremental_scoring_stats();
        $GLOBALS['ce_incremental_scoring_stats']['cache_hits'] = (int) ($GLOBALS['ce_incremental_scoring_stats']['cache_hits'] ?? 0) + 1;

        return $partial['result'];
    }

    $changes = [
        'ce_status' => $status,
        'controls' => [],
    ];
    foreach ($new_state['controls'] as $row) {
        $changes['controls'][] = [
            'control_id' => (int) $row['control_id'],
            'eff_l' => (float) ($row['eff_l'] ?? 0),
            'eff_i' => (float) ($row['eff_i'] ?? 0),
            'ce_l' => (float) ($row['ce_l'] ?? 0),
            'ce_i' => (float) ($row['ce_i'] ?? 0),
        ];
    }

    if (!empty($delta_flags['controls_changed'])) {
        return ce_compute_delta($risk_id, $changes);
    }

    if (!function_exists('ce_incremental_compute_legs')) {
        require_once realpath(__DIR__ . '/ce_incremental_compute.php');
    }

    $risk_state = ce_get_cached_risk_state($risk_id);
    if ($risk_state === false) {
        return ce_compute_delta($risk_id, $changes);
    }

    $risk_state = ce_apply_changes($risk_state, $changes);
    $sets = ce_incremental_effective_control_sets($risk_state);
    $current_rows = $sets['current'];
    $planned_rows = $sets['planned'];
    $base = $risk_state['base'];

    $ceLc = (float) ($partial['current_ce_l'] ?? -1);
    $ceIc = (float) ($partial['current_ce_i'] ?? -1);
    $ceLp = (float) ($partial['target_ce_l'] ?? -1);
    $ceIp = (float) ($partial['target_ce_i'] ?? -1);

    if (!empty($delta_flags['likelihood_changed']) || $ceLc < 0) {
        $ceLc = (float) ce_compute_ce($current_rows, 'likelihood', ['mode' => CE_COMPUTE_MODE_OVERLAP]);
    }
    if (!empty($delta_flags['impact_changed']) || $ceIc < 0) {
        $ceIc = (float) ce_compute_ce($current_rows, 'impact', ['mode' => CE_COMPUTE_MODE_OVERLAP]);
    }

    if ($status === 'planned') {
        if (!empty($delta_flags['likelihood_changed']) || $ceLp < 0) {
            $ceLp = (float) ce_compute_ce($planned_rows, 'likelihood', ['mode' => CE_COMPUTE_MODE_OVERLAP]);
        }
        if (!empty($delta_flags['impact_changed']) || $ceIp < 0) {
            $ceIp = (float) ce_compute_ce($planned_rows, 'impact', ['mode' => CE_COMPUTE_MODE_OVERLAP]);
        }
    }

    $GLOBALS['ce_incremental_partial_ce'] = [
        'current_ce_l' => $ceLc,
        'current_ce_i' => $ceIc,
        'target_ce_l' => $ceLp,
        'target_ce_i' => $ceIp,
    ];

    $result = ce_compute_delta($risk_id, $changes);
    unset($GLOBALS['ce_incremental_partial_ce']);

    if (!empty($result['ok']) && empty($result['fallback'])) {
        $result['partial'] = [
            'inherent' => (float) ($base['calculated_risk'] ?? 0),
            'current_ce_l' => $ceLc,
            'current_ce_i' => $ceIc,
            'target_ce_l' => $ceLp >= 0 ? $ceLp : $ceLc,
            'target_ce_i' => $ceIp >= 0 ? $ceIp : $ceIc,
        ];
        $result['delta_flags'] = $delta_flags;
        $result['selective'] = true;
    }

    return $result;
}

/**
 * P6.4f guard consistency check.
 */
function ce_incremental_scoring_guard_allows(int $risk_id, string $client_hash, string $tab, string $status, string $mode): bool
{
    if ($client_hash === '' || !function_exists('ce_state_reconcile_enabled') || !ce_state_reconcile_enabled()) {
        return true;
    }

    if (!function_exists('ce_state_reconcile_full_hash')) {
        require_once realpath(__DIR__ . '/ce_state_reconcile.php');
    }

    $server_hash = ce_state_reconcile_full_hash($risk_id, $tab, $status, $mode);
    if ($server_hash === '') {
        return true;
    }

    return hash_equals($server_hash, $client_hash);
}

/**
 * Main update entry (API + internal).
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function ce_incremental_scoring_update(int $risk_id, array $input): array
{
    $t0 = microtime(true);
    ce_incremental_scoring_stats();
    $GLOBALS['ce_incremental_scoring_stats']['update_calls'] = (int) ($GLOBALS['ce_incremental_scoring_stats']['update_calls'] ?? 0) + 1;

    if (!function_exists('ce_profiler_start')) {
        require_once realpath(__DIR__ . '/ce_profiler.php');
    }
    ce_profiler_start('incremental_scoring', CE_PROFILER_TAG_CE_CORE, ['risk_id' => $risk_id]);

    try {
        if (!ce_incremental_scoring_enabled()) {
            if (!function_exists('ce_incremental_fallback_full_compute')) {
                require_once realpath(__DIR__ . '/ce_incremental_compute.php');
            }
            $mode = ($input['ce_status'] ?? $input['status'] ?? 'current') === 'planned' ? 'planned' : 'current';
            $fallback = ce_incremental_fallback_full_compute($risk_id, $mode);

            return is_array($fallback) ? array_merge($fallback, ['legacy' => true]) : ['ok' => false, 'legacy' => true];
        }

        $new_state = ce_extract_input_state(array_merge($input, ['risk_id' => $risk_id]));
        $mode = (string) ($new_state['mode'] ?? 'current');
        $tab = !empty($new_state['target_mode']) ? 'target_risk' : 'mitigation';
        $view_mode = (string) ($input['view_mode'] ?? $input['mode'] ?? 'edit');

        $client_guard = (string) ($new_state['guard_hash'] ?? '');
        if ($client_guard !== '' && !ce_incremental_scoring_guard_allows($risk_id, $client_guard, $tab, $mode, $view_mode)) {
            ce_incremental_scoring_stats();
            $GLOBALS['ce_incremental_scoring_stats']['guard_aborts'] = (int) ($GLOBALS['ce_incremental_scoring_stats']['guard_aborts'] ?? 0) + 1;

            return ['ok' => false, 'aborted' => true, 'reason' => 'guard_hash_mismatch'];
        }

        $last_key = $risk_id . ':' . $mode;
        $now_ms = microtime(true) * 1000.0;
        $last_ms = (float) ($GLOBALS['ce_incremental_scoring_last_ms'][$last_key] ?? 0);
        if ($last_ms > 0 && ($now_ms - $last_ms) < CE_INCREMENTAL_SCORING_MIN_INTERVAL_MS) {
            $cached = ce_score_cache_get($risk_id, $mode);
            if (is_array($cached) && !empty($cached['result'])) {
                ce_incremental_scoring_stats();
                $GLOBALS['ce_incremental_scoring_stats']['cascade_skips'] = (int) ($GLOBALS['ce_incremental_scoring_stats']['cascade_skips'] ?? 0) + 1;

                return array_merge($cached['result'], ['cascade_skip' => true]);
            }
        }
        $GLOBALS['ce_incremental_scoring_last_ms'][$last_key] = $now_ms;

        $prev_state = ce_fetch_cached_state($risk_id, $mode);
        $delta = ce_incremental_detect_delta($prev_state, $new_state);

        if (ce_incremental_is_noop($delta)) {
            $cached = ce_score_cache_get($risk_id, $mode);
            if (is_array($cached) && !empty($cached['result'])) {
                ce_incremental_scoring_stats();
                $GLOBALS['ce_incremental_scoring_stats']['noop_skips'] = (int) ($GLOBALS['ce_incremental_scoring_stats']['noop_skips'] ?? 0) + 1;

                return array_merge($cached['result'], ['noop' => true]);
            }
        }

        $cached_entry = ce_score_cache_get($risk_id, $mode);
        ce_score_cache_invalidate($risk_id, $mode);

        $partial_input = null;
        if (is_array($cached_entry)) {
            $partial_input = is_array($cached_entry['partial'] ?? null) ? $cached_entry['partial'] : [];
            if (isset($cached_entry['result'])) {
                $partial_input['result'] = $cached_entry['result'];
            }
        }

        $result = ce_incremental_recompute($risk_id, $delta, $new_state, $partial_input);

        if (empty($result['ok'])) {
            if (!empty($result['fallback']) && function_exists('ce_incremental_fallback_full_compute')) {
                require_once realpath(__DIR__ . '/ce_incremental_compute.php');
                $fallback = ce_incremental_fallback_full_compute($risk_id, $mode);
                if (is_array($fallback)) {
                    $result = $fallback;
                }
            }
        }

        if (!empty($result['ok'])) {
            ce_score_cache_store($risk_id, $mode, [
                'input_state' => $new_state,
                'state_hash' => ce_incremental_scoring_state_hash($new_state),
                'partial' => $result['partial'] ?? null,
                'result' => $result,
            ]);
        }

        $elapsed = (microtime(true) - $t0) * 1000.0;
        ce_incremental_scoring_stats();
        $GLOBALS['ce_incremental_scoring_stats']['incremental_scoring_ms'] = (float) ($GLOBALS['ce_incremental_scoring_stats']['incremental_scoring_ms'] ?? 0) + $elapsed;
        $result['elapsed_ms'] = round($elapsed, 2);
        $result['delta'] = $result['delta'] ?? ($result['delta_flags'] ?? $delta);

        return $result;
    } finally {
        ce_profiler_end('incremental_scoring');
    }
}

/**
 * POST /api/management/risk/ce/update-score
 */
function api_ce_update_score()
{
    global $lang, $escaper;

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return json_response(405, $escaper->escapeHtml($lang['InvalidRequest'] ?? 'Invalid request.'), null);
    }

    $raw = file_get_contents('php://input');
    $payload = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($payload)) {
        $payload = $_POST;
    }

    $risk_id = (int) ($payload['risk_id'] ?? $payload['id'] ?? 0);
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid id.'), null);
    }

    if (function_exists('api_guard_risk_mitigation_tab')) {
        api_guard_risk_mitigation_tab($risk_id);
    } elseif (!check_risk_access_permission($risk_id)) {
        return json_response(403, $escaper->escapeHtml($lang['NoPermission'] ?? 'Permission denied.'), null);
    }

    if (function_exists('risk_approval_guard_edit_or_fail')
        && (!function_exists('risk_versions_schema_ready') || !risk_versions_schema_ready())) {
        $lock_message = risk_approval_guard_edit_or_fail($risk_id);
        if ($lock_message !== null) {
            return json_response(403, $escaper->escapeHtml($lock_message), null);
        }
    }

    if (function_exists('ce_settings_snapshot_preload_for_render')) {
        require_once realpath(__DIR__ . '/ce_settings_cache.php');
        ce_settings_snapshot_preload_for_render();
    }

    $result = ce_incremental_scoring_update($risk_id, $payload);

    if (!empty($result['aborted'])) {
        return json_response(409, $escaper->escapeHtml($lang['SaveFailed'] ?? 'State conflict — refresh and retry.'), $result);
    }
    if (empty($result['ok'])) {
        return json_response(400, $escaper->escapeHtml($lang['SaveFailed'] ?? 'Update failed.'), $result);
    }

    return json_response(200, '', $result);
}
