<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Scoped flush for version sync queue — use at API / service request boundaries.
 *
 * Nested calls only flush on the outermost wrapper (depth 1) to avoid double sync.
 *
 * Finalize order: RECOMPUTE → VALIDATE CLEAN → ENQUEUE → FLUSH → VERIFY
 */

require_once realpath(__DIR__ . '/ce_engine.php');
require_once realpath(__DIR__ . '/ce_incremental.php');

function risk_version_wrapper_ensure_submit(): void
{
    if (!function_exists('risk_version_submit_flush_or_fail')) {
        require_once realpath(__DIR__ . '/risk_version_submit.php');
    }
}

/**
 * CE upserts may mark ce_dirty without enqueueing — ensure queue before flush.
 */
function risk_version_wrapper_enqueue_dirty(): void
{
    risk_version_wrapper_ensure_submit();

    if (!function_exists('risk_version_submit_after_ce_change')) {
        return;
    }

    $dirty = $GLOBALS['_risk_version_submit_ce_dirty'] ?? [];
    foreach (array_keys($dirty) as $internal_risk_id) {
        $internal_risk_id = (int) $internal_risk_id;
        if ($internal_risk_id <= 0) {
            continue;
        }
        if (!empty($GLOBALS['_risk_version_submit_sync_queue'][$internal_risk_id])) {
            continue;
        }
        $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
        risk_version_submit_after_ce_change($internal_risk_id, $uid, 'CE mutation (wrapper flush)');
    }
}

function risk_version_wrapper_needs_flush(): bool
{
    if (function_exists('risk_version_submit_has_pending_queue') && risk_version_submit_has_pending_queue()) {
        return true;
    }

    return ce_has_any_dirty();
}

/**
 * RECOMPUTE → VALIDATE CLEAN → ENQUEUE → FLUSH → VERIFY
 *
 * @return list<int> Internal risk IDs recomputed before flush
 */
function risk_version_wrapper_finalize_after_mutation(): array
{
    $processed = [];
    if (ce_incremental_enabled()) {
        foreach (ce_get_all_dirty_risks() as $internal_id) {
            if (ce_incremental_resolve_dirty($internal_id)) {
                $processed[] = $internal_id;
            }
        }
    } else {
        $processed = ce_recompute_all_dirty();
    }

    if (ce_has_any_dirty()) {
        throw new RuntimeException('CE dirty state remains before version flush');
    }

    risk_version_wrapper_enqueue_dirty();
    risk_version_wrapper_ensure_submit();
    risk_version_submit_flush_or_fail();

    $drift_ids = $processed;
    if (ce_incremental_enabled()) {
        $drift_ids = array_values(array_unique(array_merge(
            $drift_ids,
            array_map('intval', array_keys($GLOBALS['_risk_version_submit_sync_queue'] ?? []))
        )));
    }
    ce_assert_no_scoring_drift_batch($drift_ids);

    if (ce_has_any_dirty()) {
        error_log('[CRITICAL] Post-flush CE-dirty flag still set');
    }

    return $processed;
}

/**
 * @template T
 * @param callable(): T $fn
 * @return T
 */
function with_risk_version_flush(callable $fn)
{
    $depth = (int) ($GLOBALS['_risk_version_wrapper_depth'] ?? 0);
    $GLOBALS['_risk_version_wrapper_depth'] = $depth + 1;

    try {
        $result = $fn();

        if ((int) ($GLOBALS['_risk_version_wrapper_depth'] ?? 0) === 1 && risk_version_wrapper_needs_flush()) {
            risk_version_wrapper_finalize_after_mutation();
        }

        return $result;
    } catch (Throwable $e) {
        if (function_exists('risk_version_submit_rollback')) {
            risk_version_submit_rollback();
        } elseif (function_exists('risk_version_submit_has_pending_queue')) {
            $GLOBALS['_risk_version_submit_sync_queue'] = [];
            $GLOBALS['_risk_version_submit_ce_dirty'] = [];
        }

        throw $e;
    } finally {
        $next = (int) ($GLOBALS['_risk_version_wrapper_depth'] ?? 1) - 1;
        $GLOBALS['_risk_version_wrapper_depth'] = max(0, $next);
    }
}
