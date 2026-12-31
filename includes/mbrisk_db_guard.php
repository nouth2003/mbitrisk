<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Fail-closed database configuration validation for marked environments.
 *
 * MBRISK_ENV selects the configuration contract:
 *   - 'isolated_http_test' -> explicit DB_* required and DB_DATABASE MUST be
 *     'mbrisk_test123' (any other database, including 'mbriskdata', is
 *     rejected before a connection is attempted).
 *   - 'production' / 'development' -> explicit DB_* required (no fallback).
 *   - unset (legacy) -> no-op (production compatibility; the production
 *     configuration migration moves production to explicit configuration).
 *
 * This guard runs before database constants are defined and before any
 * database connection is attempted.
 */

$mbrisk_env = getenv('MBRISK_ENV') ?: '';

if ($mbrisk_env !== '') {
    foreach (array('DB_HOSTNAME', 'DB_USERNAME', 'DB_PASSWORD', 'DB_DATABASE') as $mbrisk_req) {
        $mbrisk_value = getenv($mbrisk_req);
        if ($mbrisk_value === false || trim((string) $mbrisk_value) === '') {
            // Fail closed before any database connection; no secret in the message.
            throw new RuntimeException('DB configuration incomplete: ' . $mbrisk_req);
        }
    }
    if (!in_array($mbrisk_env, array('isolated_http_test', 'production', 'development'), true)) {
        throw new RuntimeException('Unknown environment marker: ' . $mbrisk_env);
    }
    if ($mbrisk_env === 'isolated_http_test' && getenv('DB_DATABASE') !== 'mbrisk_test123') {
        throw new RuntimeException('isolated_http_test requires DB_DATABASE=mbrisk_test123');
    }
}
