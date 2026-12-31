<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Minimal structured event logger (safe in web + CLI).
 *
 * - Emits a single JSON line to PHP error log
 * - Optionally collects events for unit tests via $GLOBALS['__test_log_events'] (array)
 *
 * @param array<string, mixed> $context
 */
function log_event(string $code, array $context = []): void
{
    if (isset($GLOBALS['__test_log_events']) && is_array($GLOBALS['__test_log_events'])) {
        $GLOBALS['__test_log_events'][] = [
            'code' => $code,
            'context' => $context,
        ];

        return;
    }

    $payload = [
        'event' => $code,
        'context' => $context,
        'ts' => gmdate('c'),
    ];

    $line = '[EVENT] ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

    error_log($line);
}

