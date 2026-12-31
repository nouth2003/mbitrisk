<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_event_metrics.php';
require_once __DIR__ . '/ce_event_state_cache.php';
require_once __DIR__ . '/ce_event_handlers.php';

const CE_EVENT_TYPE_CREATED = 'ce.control.created';
const CE_EVENT_TYPE_UPDATED = 'ce.control.updated';
const CE_EVENT_TYPE_DELETED = 'ce.control.deleted';
const CE_EVENT_TYPE_PROMOTED = 'ce.control.promoted';
const CE_EVENT_TYPE_DEACTIVATED = 'ce.control.deactivated';
const CE_EVENT_TYPE_RECOMPUTE = 'ce.risk.recompute.requested';

/** @var array<string, array<int, string>> */
$GLOBALS['ce_event_subscribers'] = $GLOBALS['ce_event_subscribers'] ?? [];

/** @var array<int, array<string, mixed>> */
$GLOBALS['ce_event_pending_dedup'] = $GLOBALS['ce_event_pending_dedup'] ?? [];

function ce_event_queue_enabled(): bool
{
    if (!function_exists('get_setting')) {
        return false;
    }

    return (string) (get_setting('ce_event_queue_enabled') ?? '0') === '1'
        && function_exists('table_exists')
        && table_exists('ce_event_queue');
}

/**
 * @param callable|string $handler
 */
function ce_subscribe(string $event_type, callable|string $handler): void
{
    if (!isset($GLOBALS['ce_event_subscribers'][$event_type])) {
        $GLOBALS['ce_event_subscribers'][$event_type] = [];
    }
    $GLOBALS['ce_event_subscribers'][$event_type][] = $handler;
}

/**
 * @param array<string, mixed> $payload
 */
function ce_emit_event(string $type, array $payload): void
{
    if (!ce_event_pipeline_enabled()) {
        return;
    }

    ce_event_metrics_inc('events_emitted_total');

    $payload['event_type'] = $type;
    if (!isset($payload['timestamp'])) {
        $payload['timestamp'] = time();
    }

    $event = ['type' => $type, 'payload' => $payload];

    if (ce_event_queue_enabled()) {
        ce_event_queue_enqueue($event);

        return;
    }

    ce_event_process_sync($event);
}

/**
 * @param array<string, mixed> $event
 */
function ce_event_process_sync(array $event): void
{
    $type = (string) ($event['type'] ?? '');
    $payload = (array) ($event['payload'] ?? []);
    $risk_id = (int) ($payload['risk_id'] ?? 0);

    if ($risk_id > 0 && ce_event_should_dedup($risk_id, $type)) {
        ce_event_metrics_inc('events_deduped_total');

        return;
    }

    $t0 = microtime(true);

    $handlers = (array) ($GLOBALS['ce_event_subscribers'][$type] ?? []);
    if ($handlers === []) {
        ce_event_dispatch_handler(array_merge(['type' => $type], $payload));
    } else {
        foreach ($handlers as $handler) {
            if (is_string($handler) && function_exists($handler)) {
                $handler(array_merge(['type' => $type], $payload));
            } elseif (is_callable($handler)) {
                $handler(array_merge(['type' => $type], $payload));
            }
        }
    }

    ce_event_metrics_inc('events_processed_total');
    ce_event_metrics_record_latency((microtime(true) - $t0) * 1000.0);
}

function ce_event_should_dedup(int $risk_id, string $type): bool
{
    $key = $risk_id . ':' . $type;
    $now = microtime(true);
    $window = 5.0;

    if (isset($GLOBALS['ce_event_pending_dedup'][$key])) {
        $last = (float) ($GLOBALS['ce_event_pending_dedup'][$key]['ts'] ?? 0);
        if (($now - $last) < $window) {
            return true;
        }
    }

    $GLOBALS['ce_event_pending_dedup'][$key] = ['ts' => $now];

    return false;
}

/**
 * @param array<string, mixed> $event
 */
function ce_event_queue_enqueue(array $event): void
{
    if (!table_exists('ce_event_queue')) {
        ce_event_process_sync($event);

        return;
    }

    $payload = (array) ($event['payload'] ?? []);
    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO ce_event_queue (event_type, risk_id, payload_json, status, created_at)
         VALUES (:type, :rid, :payload, :status, NOW())'
    );
    $stmt->bindValue(':type', (string) ($event['type'] ?? ''));
    $stmt->bindValue(':rid', (int) ($payload['risk_id'] ?? 0), PDO::PARAM_INT);
    $stmt->bindValue(':payload', json_encode($payload, JSON_UNESCAPED_UNICODE));
    $stmt->bindValue(':status', 'pending');
    $stmt->execute();
    db_close($db);
}

/**
 * Process queued events (worker / sync drain).
 */
function ce_event_queue_process_batch(int $limit = 50): int
{
    if (!table_exists('ce_event_queue')) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT id, event_type, payload_json FROM ce_event_queue
         WHERE status = 'pending' ORDER BY id ASC LIMIT :lim"
    );
    $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $processed = 0;
    foreach ($rows as $row) {
        $payload = json_decode((string) ($row['payload_json'] ?? ''), true);
        if (!is_array($payload)) {
            $payload = [];
        }
        ce_event_process_sync([
            'type' => (string) ($row['event_type'] ?? ''),
            'payload' => $payload,
        ]);

        $db = db_open();
        $upd = $db->prepare(
            "UPDATE ce_event_queue SET status = 'done', processed_at = NOW() WHERE id = :id"
        );
        $upd->bindValue(':id', (int) ($row['id'] ?? 0), PDO::PARAM_INT);
        $upd->execute();
        db_close($db);
        $processed++;
    }

    return $processed;
}

function ce_event_pipeline_bootstrap(): void
{
    static $booted = false;
    if ($booted) {
        return;
    }
    $booted = true;
    ce_event_metrics_reset();
    ce_event_register_default_handlers();
}

ce_event_pipeline_bootstrap();

/**
 * Emit after RCE upsert (shadow + incremental path).
 *
 * @param array<string, mixed> $context
 */
function ce_event_emit_control_upsert(
    int $risk_display_id,
    int $control_id,
    float $ce_l,
    float $ce_i,
    string $status,
    string $source,
    array $context = []
): void {
    if (!ce_event_pipeline_enabled()) {
        return;
    }

    $is_new = !empty($context['is_new']);
    $type = $is_new ? CE_EVENT_TYPE_CREATED : CE_EVENT_TYPE_UPDATED;

    ce_emit_event($type, [
        'risk_id' => $risk_display_id,
        'control_id' => (string) $control_id,
        'axis' => 'both',
        'ce_l' => $ce_l,
        'ce_i' => $ce_i,
        'old_ce_l' => (float) ($context['old_ce_l'] ?? 0),
        'old_ce_i' => (float) ($context['old_ce_i'] ?? 0),
        'status' => $status,
        'source' => $source,
        'context' => $context,
    ]);
}

/**
 * Emit after RCE row removal (prune / delete).
 */
function ce_event_emit_control_deleted(
    int $risk_display_id,
    int $control_id,
    float $old_ce_l,
    float $old_ce_i,
    string $status
): void {
    if (!ce_event_pipeline_enabled()) {
        return;
    }

    ce_emit_event(CE_EVENT_TYPE_DELETED, [
        'risk_id' => $risk_display_id,
        'control_id' => (string) $control_id,
        'axis' => 'both',
        'status' => ($status === 'planned') ? 'planned' : 'current',
        'old_ce_l' => $old_ce_l,
        'old_ce_i' => $old_ce_i,
        'source' => 'prune',
    ]);
}

/**
 * Emit P6.1b / P6.3 activation event.
 */
function ce_event_emit_control_promoted(
    int $risk_display_id,
    int $control_id,
    float $ce_l,
    float $ce_i,
    string $source = 'p6'
): void {
    ce_emit_event(CE_EVENT_TYPE_PROMOTED, [
        'risk_id' => $risk_display_id,
        'control_id' => (string) $control_id,
        'axis' => 'both',
        'ce_l' => $ce_l,
        'ce_i' => $ce_i,
        'source' => $source,
        'status' => 'current',
    ]);
}
