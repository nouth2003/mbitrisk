<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Configurable auto-heal policies for versioned scoring watchdog.
 */

const RISK_AUTO_HEAL_ALERT = 'alert';
const RISK_AUTO_HEAL_REPAIR = 'repair';
const RISK_AUTO_HEAL_RESCORE = 'rescore';
const RISK_AUTO_HEAL_FAIL = 'fail';

/**
 * @return array<string, string>
 */
function risk_auto_heal_default_policy(): array
{
    return [
        'drift' => RISK_AUTO_HEAL_ALERT,
        'mismatch' => RISK_AUTO_HEAL_REPAIR,
        'ce_dirty' => RISK_AUTO_HEAL_RESCORE,
        'ambiguity' => RISK_AUTO_HEAL_FAIL,
    ];
}

/**
 * @return array<string, string>
 */
function risk_auto_heal_policy(): array
{
    static $policy = null;
    if ($policy !== null) {
        return $policy;
    }

    $policy = risk_auto_heal_default_policy();

    if (!function_exists('get_setting')) {
        return $policy;
    }

    $raw = get_setting('risk_auto_heal_policy', '');
    if (!is_string($raw) || $raw === '') {
        return $policy;
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return $policy;
    }

    foreach ($decoded as $key => $action) {
        if (is_string($key) && is_string($action) && $action !== '') {
            $policy[$key] = $action;
        }
    }

    return $policy;
}

function risk_auto_heal_action(string $issue_type): string
{
    $policy = risk_auto_heal_policy();

    return $policy[$issue_type] ?? RISK_AUTO_HEAL_ALERT;
}

/**
 * Apply policy for an invariant issue. Returns true when repaired/rescored.
 */
function risk_auto_heal_apply(
    string $issue_type,
    int $risk_id,
    int $version_id = 0,
    ?callable $repair_fn = null
): bool {
    $action = risk_auto_heal_action($issue_type);

    if ($action === RISK_AUTO_HEAL_FAIL) {
        if (!function_exists('risk_strict_violation')) {
            require_once realpath(__DIR__ . '/risk_version_strict.php');
        }
        risk_strict_violation(
            'Auto-heal policy fail on ' . $issue_type . ' for risk ' . $risk_id,
            $risk_id
        );
    }

    if ($action === RISK_AUTO_HEAL_REPAIR && $repair_fn !== null) {
        $repair_fn();

        return true;
    }

    if ($action === RISK_AUTO_HEAL_RESCORE && $risk_id > 0) {
        if (!function_exists('risk_version_submit_sync_from_live_impl')) {
            require_once realpath(__DIR__ . '/risk_version_submit.php');
        }
        if (function_exists('risk_version_submit_sync_from_live_impl')) {
            risk_version_submit_sync_from_live_impl($risk_id, 0, 'Auto-heal CE-dirty rescore', true);

            return true;
        }
    }

    if ($action === RISK_AUTO_HEAL_ALERT) {
        if (!function_exists('risk_version_submit_log_critical')) {
            require_once realpath(__DIR__ . '/risk_version_submit.php');
        }
        if (function_exists('risk_version_submit_log_critical')) {
            risk_version_submit_log_critical(
                'Auto-heal alert: ' . $issue_type . ' on risk ' . $risk_id
                . ($version_id > 0 ? ' version ' . $version_id : '')
            );
        }
    }

    return false;
}
