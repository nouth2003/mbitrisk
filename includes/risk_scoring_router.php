<?php


/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/risk_id_helper.php'));

if (!defined('RISK_CALCULATION_VERSION_V1')) {
    define('RISK_CALCULATION_VERSION_V1', 'v1');
}
if (!defined('RISK_CALCULATION_VERSION_V2')) {
    define('RISK_CALCULATION_VERSION_V2', 'v2');
}

/**
 * Global master switch for V2 scoring engine routing.
 */
function risk_scoring_v2_globally_enabled(): bool
{
    if (!function_exists('get_setting')) {
        return false;
    }

    return get_setting('risk_scoring_v2_enabled') === '1';
}

/**
 * Resolve engine id for a risk: v1 | v2.
 */
function risk_scoring_resolve_engine(int $internal_risk_id): string
{
    return risk_scoring_is_v2($internal_risk_id)
        ? RISK_CALCULATION_VERSION_V2
        : RISK_CALCULATION_VERSION_V1;
}

/**
 * True when this risk must use get_risk_scores_v2().
 */
function risk_scoring_is_v2(int $internal_risk_id): bool
{
    if ($internal_risk_id <= 0) {
        return false;
    }

    if (risk_scoring_v2_pilot_includes($internal_risk_id)) {
        return true;
    }

    if (!risk_scoring_v2_globally_enabled()) {
        return false;
    }

    if (!function_exists('field_exists_in_table')
        || !field_exists_in_table('risk_calculation_version', 'risks')) {
        return false;
    }

    if (!function_exists('db_open')) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT risk_calculation_version FROM risks WHERE id = :id LIMIT 1'
    );
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $version = $stmt->fetchColumn();
    db_close($db);

    return $version !== false && (string) $version === RISK_CALCULATION_VERSION_V2;
}

/**
 * Pilot list: comma-separated display risk ids force V2 when global flag is off.
 */
function risk_scoring_v2_pilot_includes(int $internal_risk_id): bool
{
    if ($internal_risk_id <= 0 || !function_exists('get_setting')) {
        return false;
    }

    $raw = get_setting('risk_scoring_v2_pilot_risk_ids', '');
    if ($raw === '' || $raw === false) {
        return false;
    }

    $display_id = risk_get_display_id((int) $internal_risk_id);
    foreach (preg_split('/\s*,\s*/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY) as $part) {
        if ((int) $part === $display_id) {
            return true;
        }
    }

    return false;
}

/**
 * New risks should be created as V2 when default-new setting is on.
 */
function risk_scoring_v2_default_for_new_risks(): bool
{
    if (!function_exists('get_setting')) {
        return false;
    }

    return risk_scoring_v2_globally_enabled()
        && get_setting('risk_scoring_v2_default_new') === '1';
}

/**
 * Whether V2 score step trace should be attached for UI explain panels.
 */
function risk_scoring_explain_enabled(): bool
{
    if (function_exists('risk_calculation_ssot_debug_enabled') && risk_calculation_ssot_debug_enabled()) {
        return true;
    }

    if (function_exists('get_setting')) {
        $flag = get_setting('risk_scoring_explain_enabled', '');
        if ($flag === '1') {
            return true;
        }
        if ($flag === '0') {
            return false;
        }
    }

    return risk_scoring_v2_globally_enabled();
}
