<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_incremental_state_update.php';

const CE_EVENT_PIPELINE_MODE_SHADOW = 'shadow';
const CE_EVENT_PIPELINE_MODE_HYBRID = 'hybrid';
const CE_EVENT_PIPELINE_MODE_FULL = 'full';

/** Bump when target/current CE aggregation semantics change to retire stale cache rows. */
const CE_EVENT_CACHE_HASH_VERSION = 'v2_non_degradation_target';

function ce_event_pipeline_table_ready(): bool
{
    return function_exists('table_exists') && table_exists('risk_ce_state_cache');
}

function ce_event_pipeline_mode(): string
{
    if (!function_exists('get_setting')) {
        return CE_EVENT_PIPELINE_MODE_SHADOW;
    }
    $mode = strtolower((string) (get_setting('ce_event_pipeline_mode') ?? CE_EVENT_PIPELINE_MODE_SHADOW));
    if (!in_array($mode, [CE_EVENT_PIPELINE_MODE_SHADOW, CE_EVENT_PIPELINE_MODE_HYBRID, CE_EVENT_PIPELINE_MODE_FULL], true)) {
        return CE_EVENT_PIPELINE_MODE_SHADOW;
    }

    return $mode;
}

function ce_event_pipeline_enabled(): bool
{
    return ce_event_pipeline_table_ready();
}

function ce_event_pipeline_cache_read_enabled(): bool
{
    if (!ce_event_pipeline_enabled()) {
        return false;
    }

    return in_array(ce_event_pipeline_mode(), [CE_EVENT_PIPELINE_MODE_HYBRID, CE_EVENT_PIPELINE_MODE_FULL], true);
}

function ce_event_pipeline_skip_activation_scoring(): bool
{
    return ce_event_pipeline_enabled() && ce_event_pipeline_mode() === CE_EVENT_PIPELINE_MODE_FULL;
}

function ce_event_pipeline_skip_portfolio_scoring(): bool
{
    return ce_event_pipeline_cache_read_enabled();
}

/**
 * @param array<int, array<string, mixed>> $current
 * @param array<int, array<string, mixed>> $planned
 */
function ce_cache_hash_controls(array $current, array $planned): string
{
    $parts = [];
    foreach ($current as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        $parts[] = 'c:' . $cid . ':' . round((float) ($row['effectiveness_likelihood'] ?? 0), 4)
            . ':' . round((float) ($row['effectiveness_impact'] ?? 0), 4);
    }
    foreach ($planned as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        $parts[] = 'p:' . $cid . ':' . round((float) ($row['effectiveness_likelihood'] ?? 0), 4)
            . ':' . round((float) ($row['effectiveness_impact'] ?? 0), 4);
    }
    sort($parts);

    return hash('sha256', CE_EVENT_CACHE_HASH_VERSION . '|' . implode('|', $parts));
}

/**
 * @return array<string, mixed>|null
 */
function ce_cache_risk_state_get(int $risk_display_id): ?array
{
    if ($risk_display_id <= 0 || !ce_event_pipeline_table_ready()) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT risk_id, ce_current_l, ce_current_i, ce_target_l, ce_target_i,
                ce_hash_controls, dirty_flag, last_updated
         FROM risk_ce_state_cache WHERE risk_id = :rid LIMIT 1'
    );
    $stmt->bindValue(':rid', $risk_display_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    db_close($db);

    return $row;
}

/**
 * @param array<string, mixed> $state
 */
function ce_cache_risk_state_upsert(int $risk_display_id, array $state): bool
{
    if ($risk_display_id <= 0 || !ce_event_pipeline_table_ready()) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO risk_ce_state_cache
            (risk_id, ce_current_l, ce_current_i, ce_target_l, ce_target_i, ce_hash_controls, dirty_flag, last_updated)
         VALUES
            (:rid, :cl, :ci, :tl, :ti, :hash, :dirty, NOW())
         ON DUPLICATE KEY UPDATE
            ce_current_l = VALUES(ce_current_l),
            ce_current_i = VALUES(ce_current_i),
            ce_target_l = VALUES(ce_target_l),
            ce_target_i = VALUES(ce_target_i),
            ce_hash_controls = VALUES(ce_hash_controls),
            dirty_flag = VALUES(dirty_flag),
            last_updated = NOW()'
    );
    $stmt->bindValue(':rid', $risk_display_id, PDO::PARAM_INT);
    $stmt->bindValue(':cl', (float) ($state['ce_current_l'] ?? 0));
    $stmt->bindValue(':ci', (float) ($state['ce_current_i'] ?? 0));
    $stmt->bindValue(':tl', (float) ($state['ce_target_l'] ?? 0));
    $stmt->bindValue(':ti', (float) ($state['ce_target_i'] ?? 0));
    $stmt->bindValue(':hash', (string) ($state['ce_hash_controls'] ?? ''));
    $stmt->bindValue(':dirty', (int) ($state['dirty_flag'] ?? 0), PDO::PARAM_INT);
    $ok = $stmt->execute();
    db_close($db);

    return (bool) $ok;
}

function ce_cache_mark_dirty(int $risk_display_id): void
{
    if ($risk_display_id <= 0 || !ce_event_pipeline_table_ready()) {
        return;
    }

    $existing = ce_cache_risk_state_get($risk_display_id);
    if ($existing === null) {
        ce_cache_risk_state_upsert($risk_display_id, [
            'ce_current_l' => 0,
            'ce_current_i' => 0,
            'ce_target_l' => 0,
            'ce_target_i' => 0,
            'ce_hash_controls' => '',
            'dirty_flag' => 1,
        ]);

        return;
    }

    $existing['dirty_flag'] = 1;
    ce_cache_risk_state_upsert($risk_display_id, $existing);
}

/**
 * Recompute cache CE from Phase 4 pipeline (current OCE + target future-state union).
 * Incremental product-add is incorrect for target once current controls are in the union.
 */
function ce_cache_refresh_from_pipeline(int $risk_display_id): bool
{
    if ($risk_display_id <= 0 || !ce_event_pipeline_table_ready()) {
        return false;
    }

    if (!function_exists('get_internal_risk_id')) {
        require_once __DIR__ . '/functions.php';
    }
    $internal = (int) get_internal_risk_id($risk_display_id);
    if ($internal <= 0) {
        ce_cache_mark_dirty($risk_display_id);

        return false;
    }

    if (!function_exists('ce_load_control_effectiveness')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    $loaded = ce_load_control_effectiveness($internal);

    if (!function_exists('ce_hybrid_resolve_controls_for_scoring')) {
        require_once __DIR__ . '/ce_hybrid_scoring.php';
    }
    $resolved = ce_hybrid_resolve_controls_for_scoring($internal);
    $use_resolved = !empty($resolved['current']) || !empty($resolved['planned']);
    $current_controls = $use_resolved ? (array) ($resolved['current'] ?? []) : (array) ($loaded['current'] ?? []);
    $planned_controls = $use_resolved ? (array) ($resolved['planned'] ?? []) : (array) ($loaded['planned'] ?? []);

    if (!function_exists('compute_ce_pipeline_stages')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }
    $stages = compute_ce_pipeline_stages($current_controls, $planned_controls);

    $ce_cur_l = (float) ($stages['CE_L_current'] ?? 0);
    $ce_cur_i = (float) ($stages['CE_I_current'] ?? 0);
    $ce_tgt_l = empty($planned_controls) ? $ce_cur_l : (float) ($stages['CE_L_target'] ?? $ce_cur_l);
    $ce_tgt_i = empty($planned_controls) ? $ce_cur_i : (float) ($stages['CE_I_target'] ?? $ce_cur_i);

    return ce_cache_risk_state_upsert($risk_display_id, [
        'ce_current_l' => $ce_cur_l,
        'ce_current_i' => $ce_cur_i,
        'ce_target_l' => $ce_tgt_l,
        'ce_target_i' => $ce_tgt_i,
        'ce_hash_controls' => ce_cache_hash_controls($loaded['current'], $loaded['planned']),
        'dirty_flag' => 0,
    ]);
}

/**
 * Invalidate all CE/scoring caches for a risk (strategy change, forced L/I, etc.).
 */
function ce_cache_invalidate_by_risk(int $risk_display_id): void
{
    if ($risk_display_id <= 0) {
        return;
    }

    ce_cache_mark_dirty($risk_display_id);

    if (function_exists('ce_event_pipeline_bust_risk')) {
        ce_event_pipeline_bust_risk($risk_display_id);
    }

    unset($GLOBALS['ce_event_force_full_recompute']);
}

/**
 * Sync cache row from a full get_risk_scores() result (shadow / post-recompute).
 *
 * @param array<string, mixed> $scores
 */
function ce_cache_sync_from_full_scores(int $risk_display_id, array $scores): void
{
    if (!ce_event_pipeline_enabled()) {
        return;
    }

    $internal = (int) ($scores['internal_id'] ?? 0);
    $audit = (array) ($scores['audit'] ?? []);
    $loaded = $internal > 0 ? ce_load_control_effectiveness($internal) : ['current' => [], 'planned' => []];

    $ce_cur_l = (float) ($audit['CE_current_L'] ?? 0);
    $ce_cur_i = (float) ($audit['CE_current_I'] ?? 0);
    $ce_tgt_l = (float) ($audit['CE_target_L']
        ?? $audit['CE_planned_operating_L']
        ?? 0);
    $ce_tgt_i = (float) ($audit['CE_target_I']
        ?? $audit['CE_planned_operating_I']
        ?? 0);
    // Empty planned DB → persist mirrored Current CE (never leave Target CE=0 in cache).
    if (empty($loaded['planned'])) {
        $ce_tgt_l = $ce_cur_l;
        $ce_tgt_i = $ce_cur_i;
    }

    ce_cache_risk_state_upsert($risk_display_id, [
        'ce_current_l' => $ce_cur_l,
        'ce_current_i' => $ce_cur_i,
        'ce_target_l' => $ce_tgt_l,
        'ce_target_i' => $ce_tgt_i,
        'ce_hash_controls' => ce_cache_hash_controls($loaded['current'], $loaded['planned']),
        'dirty_flag' => 0,
    ]);
}

/**
 * Build lightweight scores array from cache (no decision_intelligence / contributions).
 *
 * @return array<string, mixed>|false
 */
function ce_cache_try_build_scores_from_state(int $risk_display_id)
{
    if (!ce_event_pipeline_cache_read_enabled()) {
        return false;
    }

    if (!function_exists('ce_event_metrics_inc')) {
        require_once __DIR__ . '/ce_event_metrics.php';
    }
    ce_event_metrics_inc('cache_hit_ratio_den');

    $cache = ce_cache_risk_state_get($risk_display_id);
    if ($cache === null || (int) ($cache['dirty_flag'] ?? 1) === 1) {
        ce_event_metrics_inc('recompute_fallback_count');

        return false;
    }

    if (!function_exists('get_internal_risk_id')) {
        require_once __DIR__ . '/functions.php';
    }
    $internal = (int) get_internal_risk_id($risk_display_id);
    if ($internal <= 0) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT CLASSIC_likelihood, CLASSIC_impact, calculated_risk, scoring_method
         FROM risk_scoring WHERE id = :id LIMIT 1'
    );
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if ($row === false) {
        return false;
    }

    $classicL = max(1, (int) ($row['CLASSIC_likelihood'] ?? 1));
    $classicI = max(1, (int) ($row['CLASSIC_impact'] ?? 1));
    $ce_l = (float) ($cache['ce_current_l'] ?? 0);
    $ce_i = (float) ($cache['ce_current_i'] ?? 0);
    $ce_tl = (float) ($cache['ce_target_l'] ?? $ce_l);
    $ce_ti = (float) ($cache['ce_target_i'] ?? $ce_i);

    // SSOT: no planned RCE rows → Target CE must equal Current CE (never leave Target at CE=0/inherent).
    if (!function_exists('ce_load_control_effectiveness')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    $loaded = ce_load_control_effectiveness($internal);
    if (empty($loaded['planned'])) {
        $ce_tl = $ce_l;
        $ce_ti = $ce_i;
    }

    $expected_hash = ce_cache_hash_controls($loaded['current'], $loaded['planned']);
    if ($expected_hash !== '' && (string) ($cache['ce_hash_controls'] ?? '') !== $expected_hash) {
        ce_event_metrics_inc('recompute_fallback_count');

        return false;
    }

    if (!function_exists('ce_build_leg')) {
        require_once __DIR__ . '/ce_layered_3d_matrix.php';
    }

    $inherent = ce_build_leg($classicL, $classicI, 0.0, 0.0, false);
    $current = ce_build_leg($classicL, $classicI, $ce_l, $ce_i, true);
    $current['source'] = 'event_cache';
    $target = ce_build_leg($classicL, $classicI, $ce_tl, $ce_ti, true);
    $target['source'] = empty($loaded['planned']) ? 'mirrors_current_no_planned' : 'event_cache';

    ce_event_metrics_inc('cache_hit_ratio_num');

    return [
        'risk_id' => $risk_display_id,
        'internal_id' => $internal,
        'scoring_method' => (int) ($row['scoring_method'] ?? 1),
        'inherent' => $inherent,
        'current' => $current,
        'target' => $target,
        'audit' => [
            'CE_current_L' => $ce_l,
            'CE_current_I' => $ce_i,
            'CE_target_L' => $ce_tl,
            'CE_target_I' => $ce_ti,
        ],
        'meta' => [
            'ce_event_cache' => true,
            'ce_hash_controls' => (string) ($cache['ce_hash_controls'] ?? ''),
            'planned_empty_mirrors_current' => empty($loaded['planned']),
        ],
        'policy' => [
            'planned_empty_mirrors_current' => empty($loaded['planned']),
        ],
    ];
}

/**
 * Persist risk_scoring columns from cache state (no get_risk_scores).
 */
function ce_cache_persist_risk_scoring_from_state(int $risk_display_id): bool
{
    $scores = ce_cache_try_build_scores_from_state($risk_display_id);
    if ($scores === false) {
        return false;
    }

    $internal = (int) ($scores['internal_id'] ?? 0);
    if ($internal <= 0) {
        return false;
    }

    $manual_override_target = false;
    $manual_override_current = false;
    $allows_ce_target_persist = true;
    if ($internal > 0) {
        if (!function_exists('risk_treatment_allows_ce_target_persist')) {
            require_once __DIR__ . '/risk_treatment_strategy.php';
        }
        $allows_ce_target_persist = risk_treatment_allows_ce_target_persist($internal);
    }
    if (function_exists('ce_fetch_manual_target_override_row')) {
        if (!function_exists('ce_scores_apply_manual_overrides')) {
            require_once __DIR__ . '/ce_risk_scoring.php';
        }
        $override_row = ce_fetch_manual_target_override_row($internal);
        if (is_array($override_row)) {
            if (!function_exists('ce_manual_target_override_is_effective')) {
                require_once __DIR__ . '/ce_manual_target_to_ce.php';
            }
            $manual_override_target = ce_manual_target_override_is_effective($override_row);
            $manual_override_current = !empty($override_row['manual_override_current']);
            $scores = ce_scores_apply_manual_overrides($scores, $override_row);
        }
    }

    $target_col = function_exists('ce_target_risk_column') ? ce_target_risk_column() : 'target_risk';

    $sets = [
        'current_risk = :cr',
    ];
    $params = [
        ':cr' => (float) ($scores['current']['score'] ?? 0),
        ':id' => $internal,
    ];

    if (!$manual_override_current) {
        $sets[] = 'current_likelihood = :cl';
        $sets[] = 'current_impact = :ci';
        $params[':cl'] = (int) ($scores['current']['L'] ?? 0);
        $params[':ci'] = (int) ($scores['current']['I'] ?? 0);
    }

    if (!$manual_override_target && $allows_ce_target_persist) {
        $sets[] = "{$target_col} = :tr";
        if ($target_col !== 'residual_risk_new' && field_exists_in_table('residual_risk_new', 'risk_scoring')) {
            $sets[] = 'residual_risk_new = :tr';
        }
        $sets[] = 'target_likelihood = :tl';
        $sets[] = 'target_impact = :ti';
        $params[':tr'] = (float) ($scores['target']['score'] ?? 0);
        $params[':tl'] = (int) ($scores['target']['L'] ?? 0);
        $params[':ti'] = (int) ($scores['target']['I'] ?? 0);
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE risk_scoring SET ' . implode(', ', $sets) . ' WHERE id = :id');
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, $key === ':id' ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $ok = $stmt->execute();
    db_close($db);

    return (bool) $ok;
}

/**
 * Portfolio / analysis base load without full get_risk_scores.
 *
 * @return array<string, mixed>|false
 */
function ce_event_portfolio_load_base(int $risk_display_id)
{
    if (!ce_event_pipeline_skip_portfolio_scoring()) {
        return false;
    }

    if (!function_exists('get_internal_risk_id')) {
        require_once __DIR__ . '/functions.php';
    }
    $internal = (int) get_internal_risk_id($risk_display_id);
    if ($internal <= 0) {
        return false;
    }

    $cache = ce_cache_risk_state_get($risk_display_id);
    if ($cache === null || (int) ($cache['dirty_flag'] ?? 1) === 1) {
        if (!function_exists('ce_event_metrics_inc')) {
            require_once __DIR__ . '/ce_event_metrics.php';
        }
        ce_event_metrics_inc('recompute_fallback_count');

        return false;
    }

    $controls = ce_load_control_effectiveness($internal);
    $scores = ce_cache_try_build_scores_from_state($risk_display_id);

    return [
        'classicL' => (int) ($scores['inherent']['L'] ?? 1),
        'classicI' => (int) ($scores['inherent']['I'] ?? 1),
        'current_controls' => $controls['current'],
        'planned_controls' => $controls['planned'],
        'baseline' => $scores !== false ? [
            'inherent' => $scores['inherent'],
            'current' => $scores['current'],
            'target' => $scores['target'],
        ] : [],
        'ce_state' => $cache,
    ];
}
