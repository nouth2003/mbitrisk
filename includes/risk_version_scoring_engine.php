<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Versioned scoring engine identity for replay stability across deployments.
 */

/** Bump when scoring contract / hash payload semantics change. */
const RISK_VERSION_SCORING_ENGINE_VERSION = '1.0.0';

function risk_version_current_scoring_engine_version(): string
{
    return RISK_VERSION_SCORING_ENGINE_VERSION;
}

function risk_version_scoring_engine_version_column_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    $ready = function_exists('field_exists_in_table')
        && field_exists_in_table('scoring_engine_version', 'risk_versions');

    return $ready;
}

/**
 * Empty stored version is treated as compatible (pre-migration rows).
 */
function risk_version_scoring_engine_versions_compatible(string $stored, ?string $current = null): bool
{
    if ($stored === '') {
        return true;
    }

    $current = $current ?? risk_version_current_scoring_engine_version();

    return $stored === $current;
}

/**
 * Snapshot scoring-related settings stored on the version for forensic replay.
 *
 * @return array<string, mixed>
 */
function risk_version_collect_scoring_config_snapshot(): array
{
    if (!function_exists('get_setting')) {
        return [];
    }

    $keys = [
        'risk_scoring_engine',
        'ce_incremental_scoring_enabled',
        'ce_state_reconcile_enabled',
        'risk_strict_mode',
    ];

    $snapshot = [];
    foreach ($keys as $key) {
        $val = get_setting($key, null);
        if ($val !== null && $val !== false) {
            $snapshot[$key] = $val;
        }
    }

    return $snapshot;
}

function risk_version_persist_scoring_engine_version(int $version_id, $db = null): void
{
    if ($version_id <= 0 || !risk_version_scoring_engine_version_column_ready()) {
        return;
    }

    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    $engine = risk_version_current_scoring_engine_version();
    $stmt = $db->prepare('UPDATE risk_versions SET scoring_engine_version = :v WHERE id = :id');
    $stmt->bindValue(':v', $engine, PDO::PARAM_STR);
    $stmt->bindValue(':id', $version_id, PDO::PARAM_INT);
    $stmt->execute();

    if ($own_db) {
        db_close($db);
    }
}
