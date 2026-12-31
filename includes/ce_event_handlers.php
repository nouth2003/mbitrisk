<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_event_state_cache.php';
require_once __DIR__ . '/ce_incremental_state_update.php';
require_once __DIR__ . '/ce_event_metrics.php';

/**
 * @param array<string, mixed> $payload
 */
function ce_handle_control_change_event(array $payload): void
{
    $risk_id = (int) ($payload['risk_id'] ?? 0);
    if ($risk_id <= 0 || !ce_event_pipeline_enabled()) {
        return;
    }

    if (!function_exists('ce_cache_refresh_from_pipeline')) {
        require_once __DIR__ . '/ce_event_state_cache.php';
    }
    if (!ce_cache_refresh_from_pipeline($risk_id)) {
        ce_cache_mark_dirty($risk_id);
    }
}

/**
 * P6.3 / P6.1b activation — incremental current CE only.
 *
 * @param array<string, mixed> $payload
 */
function ce_handle_control_promotion_event(array $payload): void
{
    $payload['type'] = 'ce.control.promoted';
    $payload['status'] = 'current';
    if (!isset($payload['axis'])) {
        $payload['axis'] = 'both';
    }
    ce_handle_control_change_event($payload);

    if (ce_event_pipeline_mode() === CE_EVENT_PIPELINE_MODE_FULL) {
        ce_cache_persist_risk_scoring_from_state((int) ($payload['risk_id'] ?? 0));
    }
}

/**
 * Admin / batch forced recompute marker.
 *
 * @param array<string, mixed> $payload
 */
function ce_handle_risk_recompute_event(array $payload): void
{
    $risk_id = (int) ($payload['risk_id'] ?? 0);
    if ($risk_id <= 0) {
        return;
    }
    ce_cache_mark_dirty($risk_id);
}

/**
 * Route event to handler (no get_risk_scores / contributions).
 *
 * @param array<string, mixed> $event
 */
function ce_event_dispatch_handler(array $event): void
{
    $type = (string) ($event['type'] ?? '');
    $payload = (array) ($event['payload'] ?? $event);
    if (!isset($payload['risk_id']) && isset($event['risk_id'])) {
        $payload['risk_id'] = $event['risk_id'];
    }

    switch ($type) {
        case 'ce.control.promoted':
            ce_handle_control_promotion_event($payload);
            break;
        case 'ce.control.deactivated':
            $payload['type'] = 'ce.control.deleted';
            ce_handle_control_change_event($payload);
            break;
        case 'ce.risk.recompute.requested':
            ce_handle_risk_recompute_event($payload);
            break;
        case 'ce.control.created':
        case 'ce.control.updated':
        case 'ce.control.deleted':
        default:
            ce_handle_control_change_event(array_merge($payload, ['type' => $type]));
            break;
    }
}

function ce_event_register_default_handlers(): void
{
    if (!function_exists('ce_subscribe')) {
        return;
    }
    ce_subscribe('ce.control.created', 'ce_event_dispatch_handler');
    ce_subscribe('ce.control.updated', 'ce_event_dispatch_handler');
    ce_subscribe('ce.control.deleted', 'ce_event_dispatch_handler');
    ce_subscribe('ce.control.promoted', 'ce_event_dispatch_handler');
    ce_subscribe('ce.control.deactivated', 'ce_event_dispatch_handler');
    ce_subscribe('ce.risk.recompute.requested', 'ce_event_dispatch_handler');
}
