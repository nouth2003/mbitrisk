<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * CE recompute boundary — runs at request wrapper before version snapshot flush.
 *
 * Dirty state is tracked in risk_version_submit CE-dirty flags (set by ce_upsert / persist paths).
 * Recompute uses persist_risk_scores_from_ce_impl (never queues version sync).
 */

require_once realpath(__DIR__ . '/risk_id_helper.php');

/**
 * @return list<int> Internal risk IDs with pending CE recompute.
 */
function ce_get_all_dirty_risks(): array
{
    $dirty = $GLOBALS['_risk_version_submit_ce_dirty'] ?? [];

    return array_values(array_filter(array_map('intval', array_keys($dirty)), static fn (int $id) => $id > 0));
}

function ce_has_any_dirty(): bool
{
    return ce_get_all_dirty_risks() !== [];
}

/**
 * @param int $risk_id Display or internal risk id
 */
function ce_is_dirty(int $risk_id, bool $internal_id = false): bool
{
    if ($risk_id <= 0) {
        return false;
    }

    $internal = $internal_id ? $risk_id : get_internal_risk_id($risk_id);
    if ($internal <= 0) {
        return false;
    }

    return !empty($GLOBALS['_risk_version_submit_ce_dirty'][$internal]);
}

function ce_clear_dirty(int $risk_id, bool $internal_id = false): void
{
    $internal = $internal_id ? $risk_id : get_internal_risk_id($risk_id);
    if ($internal <= 0) {
        return;
    }

    if (function_exists('risk_version_submit_note_ce_flushed')) {
        risk_version_submit_note_ce_flushed($internal);

        return;
    }

    unset($GLOBALS['_risk_version_submit_ce_dirty'][$internal]);
}

/**
 * Recompute CE-derived scores into risk_scoring from current control effectiveness rows.
 *
 * @param int $risk_id Display or internal risk id
 */
function ce_recalculate_risk(int $risk_id, bool $internal_id = false): bool
{
    $internal = $internal_id ? $risk_id : get_internal_risk_id($risk_id);
    if ($internal <= 0) {
        return false;
    }

    $display = function_exists('get_display_risk_id')
        ? (int) get_display_risk_id($internal)
        : $internal;
    if ($display <= 0) {
        $display = $internal;
    }

    if (!function_exists('persist_risk_scores_from_ce_impl')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $in_contract = false;
    if (function_exists('risk_version_submit_begin_scoring_contract')) {
        if (!function_exists('risk_version_submit_in_scoring_contract')) {
            require_once realpath(__DIR__ . '/risk_version_submit.php');
        }
        if (!risk_version_submit_in_scoring_contract()) {
            risk_version_submit_begin_scoring_contract();
            $in_contract = true;
        }
    }

    try {
        return persist_risk_scores_from_ce_impl($display);
    } finally {
        if ($in_contract && function_exists('risk_version_submit_end_scoring_contract')) {
            risk_version_submit_end_scoring_contract();
        }
    }
}

/**
 * Recompute when dirty; clear dirty flag on success.
 *
 * @return bool True when recompute ran and succeeded
 */
function ce_recompute_if_dirty(int $risk_id, bool $internal_id = false): bool
{
    if (!ce_is_dirty($risk_id, $internal_id)) {
        return false;
    }

    $internal = $internal_id ? $risk_id : get_internal_risk_id($risk_id);
    if ($internal <= 0) {
        return false;
    }

    if (!ce_recalculate_risk($internal, true)) {
        return false;
    }

    ce_clear_dirty($internal, true);

    return true;
}

/**
 * Recompute all dirty risks before version flush.
 *
 * @return list<int> Internal risk IDs successfully recomputed
 */
function ce_recompute_all_dirty(): array
{
    $processed = [];
    foreach (ce_get_all_dirty_risks() as $internal_id) {
        if (ce_recompute_if_dirty($internal_id, true)) {
            $processed[] = $internal_id;
        }
    }

    return $processed;
}

/**
 * Fresh computed current score (from CE engine).
 */
function ce_compute_current(int $risk_id, bool $internal_id = false): ?float
{
    $internal = $internal_id ? $risk_id : get_internal_risk_id($risk_id);
    if ($internal <= 0) {
        return null;
    }

    $display = function_exists('get_display_risk_id')
        ? (int) get_display_risk_id($internal)
        : $internal;
    if ($display <= 0) {
        $display = $internal;
    }

    if (!function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $scores = get_risk_scores($display);
    if ($scores === false) {
        return null;
    }

    if (isset($scores['current']['score_display'])) {
        return (float) $scores['current']['score_display'];
    }

    return isset($scores['current']['score']) ? (float) $scores['current']['score'] : null;
}

/**
 * Persisted risk_scoring.current_risk snapshot.
 */
function ce_get_stored_snapshot(int $risk_id, bool $internal_id = false): ?float
{
    $internal = $internal_id ? $risk_id : get_internal_risk_id($risk_id);
    if ($internal <= 0 || !function_exists('table_exists') || !table_exists('risk_scoring')) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT current_risk FROM risk_scoring WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $val = $stmt->fetchColumn();
    db_close($db);

    if ($val === false || $val === null || $val === '') {
        return null;
    }

    return (float) $val;
}

/**
 * Log when computed CE score diverges from persisted snapshot (post-flush audit).
 */
function ce_assert_no_scoring_drift(int $risk_id, bool $internal_id = false, float $epsilon = 0.0001): bool
{
    $computed = ce_compute_current($risk_id, $internal_id);
    $stored = ce_get_stored_snapshot($risk_id, $internal_id);

    if ($computed === null || $stored === null) {
        return true;
    }

    if (abs($computed - $stored) > $epsilon) {
        $id_label = $internal_id ? $risk_id : get_internal_risk_id($risk_id);
        error_log("[ERROR] Scoring drift detected for risk {$id_label} (computed={$computed}, stored={$stored})");

        return false;
    }

    return true;
}

/**
 * Post-flush drift check for all risks recomputed in this request.
 *
 * @param list<int> $internal_risk_ids
 */
function ce_assert_no_scoring_drift_batch(array $internal_risk_ids): void
{
    foreach ($internal_risk_ids as $internal_id) {
        $internal_id = (int) $internal_id;
        if ($internal_id > 0) {
            ce_assert_no_scoring_drift($internal_id, true);
        }
    }
}
