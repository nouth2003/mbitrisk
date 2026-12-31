<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Production fail-fast toggle for versioned scoring (RISK_STRICT_MODE).
 */

function risk_strict_mode(): bool
{
    static $mode = null;
    if ($mode !== null) {
        return $mode;
    }

    if (!function_exists('get_setting')) {
        $mode = false;

        return $mode;
    }

    $env = getenv('RISK_STRICT_MODE');
    if ($env === '1' || $env === 'true' || $env === 'TRUE') {
        $mode = true;

        return $mode;
    }

    $mode = get_setting('risk_strict_mode', '0') === '1';

    return $mode;
}

/**
 * Escalate invariant / drift violations — throw in strict mode, else log CRITICAL.
 */
function risk_strict_violation(string $message, ?int $internal_risk_id = null): void
{
    if (!function_exists('risk_version_observability_increment')) {
        require_once realpath(__DIR__ . '/risk_version_observability.php');
    }
    risk_version_observability_increment('invariant_violations');

    if (risk_strict_mode()) {
        throw new RuntimeException($message);
    }

    if (!function_exists('risk_version_submit_log_critical')) {
        require_once realpath(__DIR__ . '/risk_version_submit.php');
    }
    risk_version_submit_log_critical($message);
}

/**
 * Escalate scoring drift — ERROR in strict mode.
 */
function risk_strict_drift(string $message, int $internal_risk_id = 0): void
{
    if (!function_exists('risk_version_observability_increment')) {
        require_once realpath(__DIR__ . '/risk_version_observability.php');
    }
    risk_version_observability_increment('drift_detections');

    if (risk_strict_mode()) {
        throw new RuntimeException($message);
    }

    error_log('[ERROR] ' . $message);
    if ($internal_risk_id > 0 && function_exists('risk_version_audit')) {
        require_once realpath(__DIR__ . '/risk_versions.php');
        risk_version_audit($internal_risk_id, TREATMENT_AUDIT_SCORING_DRIFT_DETECTED, [
            'reason' => $message,
            'request_id' => function_exists('risk_version_submit_request_id') ? risk_version_submit_request_id() : null,
        ]);
    }
}
