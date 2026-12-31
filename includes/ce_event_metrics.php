<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.3.2C — in-request CE event pipeline metrics.
 */

function ce_event_metrics_reset(): void
{
    $GLOBALS['ce_event_metrics'] = [
        'events_emitted_total' => 0,
        'events_processed_total' => 0,
        'events_deduped_total' => 0,
        'cache_hit_ratio_num' => 0,
        'cache_hit_ratio_den' => 0,
        'recompute_fallback_count' => 0,
        'event_latency_ms_total' => 0.0,
        'event_latency_ms_count' => 0,
    ];
}

function ce_event_metrics_ensure(): void
{
    if (!isset($GLOBALS['ce_event_metrics']) || !is_array($GLOBALS['ce_event_metrics'])) {
        ce_event_metrics_reset();
    }
}

function ce_event_metrics_inc(string $key, int $by = 1): void
{
    ce_event_metrics_ensure();
    $GLOBALS['ce_event_metrics'][$key] = (int) ($GLOBALS['ce_event_metrics'][$key] ?? 0) + $by;
}

function ce_event_metrics_record_latency(float $ms): void
{
    ce_event_metrics_ensure();
    $GLOBALS['ce_event_metrics']['event_latency_ms_total'] += $ms;
    $GLOBALS['ce_event_metrics']['event_latency_ms_count']++;
}

/**
 * @return array<string, mixed>
 */
function ce_event_metrics_snapshot(): array
{
    ce_event_metrics_ensure();
    $m = $GLOBALS['ce_event_metrics'];
    $den = max(1, (int) ($m['cache_hit_ratio_den'] ?? 0));
    $lat_count = max(1, (int) ($m['event_latency_ms_count'] ?? 0));

    return [
        'events_emitted_total' => (int) ($m['events_emitted_total'] ?? 0),
        'events_processed_total' => (int) ($m['events_processed_total'] ?? 0),
        'events_deduped_total' => (int) ($m['events_deduped_total'] ?? 0),
        'cache_hit_ratio' => round(((int) ($m['cache_hit_ratio_num'] ?? 0)) / $den, 4),
        'recompute_fallback_count' => (int) ($m['recompute_fallback_count'] ?? 0),
        'avg_event_latency_ms' => round(((float) ($m['event_latency_ms_total'] ?? 0)) / $lat_count, 3),
    ];
}

function ce_event_metrics_send_debug_header(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    if (!function_exists('ce_event_pipeline_mode')) {
        return;
    }
    $mode = ce_event_pipeline_mode();
    header('X-CE-Event-Mode: ' . $mode);
    $snap = ce_event_metrics_snapshot();
    header('X-CE-Cache-Hit-Ratio: ' . (string) ($snap['cache_hit_ratio'] ?? 0));
}
