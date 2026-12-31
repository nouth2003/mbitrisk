<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Test / debug helpers for risk version queue integrity.
 */

require_once realpath(__DIR__ . '/ce_engine.php');

function risk_version_has_pending(): bool
{
    if (!function_exists('risk_version_submit_has_pending_queue')) {
        if (!file_exists(realpath(__DIR__ . '/risk_version_submit.php'))) {
            return ce_has_any_dirty();
        }
        require_once realpath(__DIR__ . '/risk_version_submit.php');
    }

    return risk_version_submit_has_pending_queue() || ce_has_any_dirty();
}

function assert_no_pending_risk_version_queue(): void
{
    if (risk_version_has_pending()) {
        $queueCount = isset($GLOBALS['_risk_version_submit_sync_queue'])
            ? count($GLOBALS['_risk_version_submit_sync_queue'])
            : 0;
        $dirtyCount = isset($GLOBALS['_risk_version_submit_ce_dirty'])
            ? count($GLOBALS['_risk_version_submit_ce_dirty'])
            : 0;

        throw new RuntimeException(
            'Pending risk version queue detected (queue=' . $queueCount . ', ce_dirty=' . $dirtyCount . ')'
        );
    }
}
