<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Runtime observability metrics and alert hooks for versioned scoring.
 */

/** @var array<string, int> */
$GLOBALS['risk_version_observability_metrics'] = $GLOBALS['risk_version_observability_metrics'] ?? [];

/** @var array<string, int> */
$GLOBALS['risk_version_observability_minute_bucket'] = $GLOBALS['risk_version_observability_minute_bucket'] ?? [];

/** @var array<int, array<string, mixed>> */
$GLOBALS['risk_version_observability_recent_alerts'] = $GLOBALS['risk_version_observability_recent_alerts'] ?? [];

function risk_version_observability_increment(string $key, int $amount = 1): void
{
    if (!isset($GLOBALS['risk_version_observability_metrics'][$key])) {
        $GLOBALS['risk_version_observability_metrics'][$key] = 0;
    }
    $GLOBALS['risk_version_observability_metrics'][$key] += $amount;

    $minute = date('Y-m-d H:i');
    if (!isset($GLOBALS['risk_version_observability_minute_bucket'][$minute])) {
        $GLOBALS['risk_version_observability_minute_bucket'][$minute] = [];
    }
    if (!isset($GLOBALS['risk_version_observability_minute_bucket'][$minute][$key])) {
        $GLOBALS['risk_version_observability_minute_bucket'][$minute][$key] = 0;
    }
    $GLOBALS['risk_version_observability_minute_bucket'][$minute][$key] += $amount;
}

/**
 * @return array<string, int>
 */
function risk_version_observability_snapshot(): array
{
    return (array) ($GLOBALS['risk_version_observability_metrics'] ?? []);
}

/**
 * @return array<string, mixed>
 */
function risk_version_observability_rates(): array
{
    $now = date('Y-m-d H:i');
    $prev = date('Y-m-d H:i', time() - 60);
    $buckets = (array) ($GLOBALS['risk_version_observability_minute_bucket'] ?? []);
    $current = $buckets[$now] ?? [];
    $previous = $buckets[$prev] ?? [];

    return [
        'current_minute' => $current,
        'previous_minute' => $previous,
        'scoring_executions_per_minute' => (int) (($current['scoring_executions'] ?? 0) + ($previous['scoring_executions'] ?? 0)),
        'version_forks_per_minute' => (int) (($current['version_forks'] ?? 0) + ($previous['version_forks'] ?? 0)),
        'drift_detections_per_minute' => (int) (($current['drift_detections'] ?? 0) + ($previous['drift_detections'] ?? 0)),
        'drift_detections' => (int) ($GLOBALS['risk_version_observability_metrics']['drift_detections'] ?? 0),
        'invariant_violations' => (int) ($GLOBALS['risk_version_observability_metrics']['invariant_violations'] ?? 0),
        'flush_failures' => (int) ($GLOBALS['risk_version_observability_metrics']['flush_failures'] ?? 0),
        'idempotent_skips' => (int) ($GLOBALS['risk_version_observability_metrics']['idempotent_skips'] ?? 0),
    ];
}

/**
 * @return array<string, mixed>
 */
function risk_version_observability_alert_thresholds(): array
{
    $drift_env = getenv('RISK_ALERT_DRIFT_THRESHOLD');
    $drift = $drift_env !== false && $drift_env !== '' ? (int) $drift_env : 5;

    return [
        'drift_per_minute' => max(1, $drift),
    ];
}

/**
 * Evaluate alert thresholds and emit notifications.
 *
 * @return array<string, mixed>
 */
function risk_version_observability_check_alerts(): array
{
    $rates = risk_version_observability_rates();
    $thresholds = risk_version_observability_alert_thresholds();
    $alerts = [];

    if (($rates['drift_detections_per_minute'] ?? 0) > $thresholds['drift_per_minute']) {
        $alerts[] = [
            'level' => 'ALERT',
            'code' => 'drift_rate_exceeded',
            'message' => 'Drift detections exceeded threshold: '
                . $rates['drift_detections_per_minute'] . '/min (max ' . $thresholds['drift_per_minute'] . ')',
            'value' => $rates['drift_detections_per_minute'],
            'threshold' => $thresholds['drift_per_minute'],
        ];
    }

    if (($rates['invariant_violations'] ?? 0) > 0) {
        $alerts[] = [
            'level' => 'ALERT',
            'code' => 'invariant_violations',
            'message' => 'Invariant violations detected: ' . $rates['invariant_violations'],
            'value' => $rates['invariant_violations'],
        ];
    }

    if (($rates['flush_failures'] ?? 0) > 0) {
        $alerts[] = [
            'level' => 'CRITICAL',
            'code' => 'flush_failures',
            'message' => 'Version sync flush failures: ' . $rates['flush_failures'],
            'value' => $rates['flush_failures'],
        ];
    }

    foreach ($alerts as $alert) {
        risk_version_observability_emit_alert($alert);
    }

    return [
        'ok' => $alerts === [],
        'alerts' => $alerts,
        'rates' => $rates,
        'thresholds' => $thresholds,
    ];
}

/**
 * @param array<string, mixed> $alert
 */
function risk_version_observability_emit_alert(array $alert): void
{
    $GLOBALS['risk_version_observability_recent_alerts'][] = array_merge($alert, [
        'emitted_at' => date('c'),
    ]);

    $level = (string) ($alert['level'] ?? 'ALERT');
    $message = (string) ($alert['message'] ?? 'Risk version observability alert');
    $log_line = '[' . $level . '] risk_version: ' . $message;
    error_log($log_line);

    if (function_exists('write_log')) {
        write_log(0, 0, $log_line, 'risk');
    }

    if (isset($GLOBALS['risk_version_observability_alert_hook'])
        && is_callable($GLOBALS['risk_version_observability_alert_hook'])) {
        call_user_func($GLOBALS['risk_version_observability_alert_hook'], $alert);
    }

    if (function_exists('get_setting')) {
        $webhook = get_setting('risk_alert_webhook_url', '');
        if (is_string($webhook) && $webhook !== '' && function_exists('curl_init')) {
            risk_version_observability_post_webhook($webhook, $alert);
        }
    }
}

/**
 * @param array<string, mixed> $alert
 */
function risk_version_observability_post_webhook(string $url, array $alert): void
{
    $payload = json_encode([
        'source' => 'mbrisk_risk_version',
        'alert' => $alert,
        'rates' => risk_version_observability_rates(),
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init($url);
    if ($ch === false) {
        return;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
    ]);
    curl_exec($ch);
    curl_close($ch);
}

/**
 * @return array<int, array<string, mixed>>
 */
function risk_version_observability_recent_alerts(): array
{
    return (array) ($GLOBALS['risk_version_observability_recent_alerts'] ?? []);
}
