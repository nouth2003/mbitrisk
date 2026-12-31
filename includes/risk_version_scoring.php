<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Versioned risk scoring contract — CE OR LI, never both in one calculation.
 */

require_once realpath(__DIR__ . '/risk_import_mode.php');

const RISK_VERSION_SCORING_MODE_CE_BASED = 'CE_BASED';
const RISK_VERSION_SCORING_MODE_LI_BASED = 'LI_BASED';
const RISK_VERSION_SCORING_MODE_HYBRID_IMPORT = 'HYBRID_IMPORT';

const RISK_VERSION_SCORING_SOURCE_SYSTEM = 'SYSTEM';
const RISK_VERSION_SCORING_SOURCE_IMPORT = 'IMPORT';
const RISK_VERSION_SCORING_SOURCE_CONVERSION = 'CONVERSION';

/** @return string[] */
function risk_version_scoring_mode_valid_values(): array
{
    return [
        RISK_VERSION_SCORING_MODE_CE_BASED,
        RISK_VERSION_SCORING_MODE_LI_BASED,
        RISK_VERSION_SCORING_MODE_HYBRID_IMPORT,
    ];
}

/** @return string[] */
function risk_version_scoring_source_valid_values(): array
{
    return [
        RISK_VERSION_SCORING_SOURCE_SYSTEM,
        RISK_VERSION_SCORING_SOURCE_IMPORT,
        RISK_VERSION_SCORING_SOURCE_CONVERSION,
    ];
}

function risk_version_scoring_columns_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    $ready = function_exists('table_exists')
        && table_exists('risk_versions')
        && function_exists('field_exists_in_table')
        && field_exists_in_table('scoring_mode', 'risk_versions');

    return $ready;
}

function risk_version_normalize_scoring_mode(?string $raw): string
{
    $key = strtoupper(trim((string) $raw));
    if (in_array($key, risk_version_scoring_mode_valid_values(), true)) {
        return $key;
    }

    if ($key === 'CE' || $key === RISK_CALC_METHOD_CE_BASED) {
        return RISK_VERSION_SCORING_MODE_CE_BASED;
    }

    if ($key === 'LI' || $key === RISK_CALC_METHOD_LI_BASED || $key === 'IMPORTED') {
        return RISK_VERSION_SCORING_MODE_LI_BASED;
    }

    return RISK_VERSION_SCORING_MODE_CE_BASED;
}

function risk_version_normalize_scoring_source(?string $raw): string
{
    $key = strtoupper(trim((string) $raw));
    if (in_array($key, risk_version_scoring_source_valid_values(), true)) {
        return $key;
    }

    if ($key === RISK_VERSION_SCORING_SOURCE_IMPORT || $key === 'IMPORT') {
        return RISK_VERSION_SCORING_SOURCE_IMPORT;
    }

    if ($key === RISK_VERSION_SCORING_SOURCE_CONVERSION || $key === 'CONVERSION') {
        return RISK_VERSION_SCORING_SOURCE_CONVERSION;
    }

    return RISK_VERSION_SCORING_SOURCE_SYSTEM;
}

/**
 * Whether CE control-effectiveness rows exist for this risk.
 */
function risk_version_ce_data_exists(int $internal_risk_id, $db = null): bool
{
    if ($internal_risk_id <= 0 || !function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
        return false;
    }

    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id = :risk_id LIMIT 1'
    );
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $count = (int) $stmt->fetchColumn();

    if ($own_db) {
        db_close($db);
    }

    return $count > 0;
}

/**
 * Whether stored L/I legs are available for LI scoring.
 */
function risk_version_li_data_available(int $internal_risk_id, ?array $scoring_row = null): bool
{
    if ($scoring_row === null && function_exists('risk_fetch_scoring_row_for_li')) {
        $scoring_row = risk_fetch_scoring_row_for_li($internal_risk_id);
    }

    if ($scoring_row === false || !is_array($scoring_row)) {
        return false;
    }

    foreach (['current_likelihood', 'current_impact', 'CLASSIC_likelihood', 'CLASSIC_impact'] as $col) {
        if (!empty($scoring_row[$col])) {
            return true;
        }
    }

    if (function_exists('risk_scoring_uses_stored_li')) {
        return risk_scoring_uses_stored_li($internal_risk_id, $scoring_row);
    }

    return false;
}

/**
 * Derive scoring_mode / scoring_source from a version row or live risk state.
 *
 * @param array<string, mixed> $version_ctx
 * @return array{scoring_mode: string, scoring_source: string}
 */
function risk_version_derive_scoring_meta(int $internal_risk_id, array $version_ctx = []): array
{
    if (!empty($version_ctx['scoring_mode']) && risk_version_scoring_columns_ready()) {
        return [
            'scoring_mode' => risk_version_normalize_scoring_mode((string) $version_ctx['scoring_mode']),
            'scoring_source' => risk_version_normalize_scoring_source((string) ($version_ctx['scoring_source'] ?? RISK_VERSION_SCORING_SOURCE_SYSTEM)),
        ];
    }

    $source = (string) ($version_ctx['source'] ?? '');
    if ($source === 'IMPORT' || !empty($version_ctx['requires_ce_rebuild'])) {
        return [
            'scoring_mode' => RISK_VERSION_SCORING_MODE_HYBRID_IMPORT,
            'scoring_source' => RISK_VERSION_SCORING_SOURCE_IMPORT,
        ];
    }

    if ($source === 'CONVERSION') {
        return [
            'scoring_mode' => RISK_VERSION_SCORING_MODE_CE_BASED,
            'scoring_source' => RISK_VERSION_SCORING_SOURCE_CONVERSION,
        ];
    }

    $calc = (string) ($version_ctx['calculation_method'] ?? '');
    $mode = (string) ($version_ctx['risk_mode'] ?? '');

    if ($calc === RISK_CALC_METHOD_LI_BASED || $mode === RISK_MODE_RISK_BASED) {
        return [
            'scoring_mode' => RISK_VERSION_SCORING_MODE_LI_BASED,
            'scoring_source' => RISK_VERSION_SCORING_SOURCE_SYSTEM,
        ];
    }

    if (function_exists('risk_import_mode_is_imported') && risk_import_mode_is_imported($internal_risk_id)) {
        return [
            'scoring_mode' => RISK_VERSION_SCORING_MODE_HYBRID_IMPORT,
            'scoring_source' => RISK_VERSION_SCORING_SOURCE_IMPORT,
        ];
    }

    if (function_exists('risk_calculation_method_is_li_based') && risk_calculation_method_is_li_based($internal_risk_id)) {
        return [
            'scoring_mode' => RISK_VERSION_SCORING_MODE_LI_BASED,
            'scoring_source' => RISK_VERSION_SCORING_SOURCE_SYSTEM,
        ];
    }

    return [
        'scoring_mode' => RISK_VERSION_SCORING_MODE_CE_BASED,
        'scoring_source' => RISK_VERSION_SCORING_SOURCE_SYSTEM,
    ];
}

/**
 * Single scoring contract resolver.
 *
 * IF mode == CE_BASED AND CE data exists → route CE
 * ELSE → route LI
 *
 * @param array<string, mixed>|null $version_ctx
 * @return array{
 *   route: string,
 *   scoring_mode: string,
 *   scoring_source: string,
 *   ce_data_exists: bool,
 *   li_data_available: bool
 * }
 */
function risk_version_resolve_scoring_route(int $internal_risk_id, ?array $version_ctx = null, ?array $scoring_row = null): array
{
    if ($internal_risk_id <= 0) {
        return [
            'route' => 'li',
            'scoring_mode' => RISK_VERSION_SCORING_MODE_LI_BASED,
            'scoring_source' => RISK_VERSION_SCORING_SOURCE_SYSTEM,
            'ce_data_exists' => false,
            'li_data_available' => false,
        ];
    }

    if ($version_ctx === null && function_exists('risk_version_get_scoring_context')) {
        if (!function_exists('risk_versions_schema_ready')) {
            require_once realpath(__DIR__ . '/risk_versions.php');
        }
        if (risk_versions_schema_ready()) {
            $version_ctx = risk_version_get_scoring_context($internal_risk_id);
        } else {
            $version_ctx = [];
        }
    }

    $version_ctx = is_array($version_ctx) ? $version_ctx : [];
    $meta = risk_version_derive_scoring_meta($internal_risk_id, $version_ctx);
    $scoring_mode = $meta['scoring_mode'];
    $scoring_source = $meta['scoring_source'];

    $ce_data_exists = risk_version_ce_data_exists($internal_risk_id);
    $li_data_available = risk_version_li_data_available($internal_risk_id, $scoring_row);

    $force_li = in_array($scoring_mode, [RISK_VERSION_SCORING_MODE_LI_BASED, RISK_VERSION_SCORING_MODE_HYBRID_IMPORT], true);

    $uses_stored_li = false;
    if ($li_data_available) {
        if (!function_exists('risk_scoring_uses_stored_li')) {
            require_once realpath(__DIR__ . '/risk_import_mode.php');
        }
        $uses_stored_li = risk_scoring_uses_stored_li($internal_risk_id, $scoring_row);
    }

    if ($force_li) {
        $route = 'li';
    } elseif ($scoring_mode === RISK_VERSION_SCORING_MODE_CE_BASED) {
        // CE-based risks without stored current/target L/I must use the CE pipeline (inherent + controls).
        $route = $uses_stored_li ? 'li' : 'ce';
    } else {
        $route = 'li';
    }

    risk_version_scoring_assert_not_ambiguous(
        $internal_risk_id,
        $route,
        $scoring_mode,
        $ce_data_exists,
        $li_data_available
    );

    return [
        'route' => $route,
        'scoring_mode' => $scoring_mode,
        'scoring_source' => $scoring_source,
        'ce_data_exists' => $ce_data_exists,
        'li_data_available' => $li_data_available,
    ];
}

/**
 * Strict mode: throw when CE and LI would be combined in one calculation.
 */
function risk_version_scoring_assert_not_ambiguous(
    int $internal_risk_id,
    string $route,
    string $scoring_mode,
    bool $ce_data_exists,
    bool $li_data_available
): void {
    if (!$ce_data_exists || !$li_data_available) {
        return;
    }

    if (!function_exists('strategy_guard_strict_mode')) {
        require_once realpath(__DIR__ . '/risk_strategy_guard.php');
    }

    $strict = strategy_guard_strict_mode();
    if (!$strict && function_exists('risk_strict_mode')) {
        $strict = risk_strict_mode();
    } elseif (!$strict) {
        require_once realpath(__DIR__ . '/risk_version_strict.php');
        $strict = risk_strict_mode();
    }

    if (!$strict) {
        return;
    }

    $ambiguous = ($scoring_mode === RISK_VERSION_SCORING_MODE_CE_BASED && $route === 'li')
        || ($scoring_mode === RISK_VERSION_SCORING_MODE_LI_BASED && $route === 'ce')
        || ($scoring_mode === RISK_VERSION_SCORING_MODE_HYBRID_IMPORT && $route === 'ce');

    if (!$ambiguous) {
        return;
    }

    if (!function_exists('risk_auto_heal_action')) {
        require_once realpath(__DIR__ . '/risk_version_auto_heal.php');
    }
    $ambiguity_policy = risk_auto_heal_action('ambiguity');

    if (function_exists('audit_log_treatment_event')) {
        require_once realpath(__DIR__ . '/risk_treatment_audit.php');
        audit_log_treatment_event($internal_risk_id, TREATMENT_AUDIT_SCORING_AMBIGUOUS, [
            'reason' => 'Ambiguous scoring source',
            'route' => $route,
            'scoring_mode' => $scoring_mode,
        ]);
    }

    if ($ambiguity_policy === RISK_AUTO_HEAL_FAIL || $strict) {
        throw new RuntimeException('Ambiguous scoring source');
    }
}

/**
 * Overlay version L/I legs onto a risk_scoring row (read path only).
 *
 * @param array<string, mixed> $scoring_row
 * @param array<string, mixed> $version_ctx
 * @return array<string, mixed>
 */
function risk_version_overlay_li_from_version(array $scoring_row, array $version_ctx): array
{
    foreach (['current_likelihood', 'current_impact', 'target_likelihood', 'target_impact'] as $col) {
        if (array_key_exists($col, $version_ctx) && $version_ctx[$col] !== null) {
            $scoring_row[$col] = $version_ctx[$col];
        }
    }

    if (risk_version_scoring_columns_ready()) {
        foreach (['initial_likelihood', 'initial_impact', 'residual_likelihood', 'residual_impact'] as $col) {
            if (array_key_exists($col, $version_ctx) && $version_ctx[$col] !== null) {
                $scoring_row[$col] = $version_ctx[$col];
            }
        }
        if (!empty($version_ctx['initial_likelihood'])) {
            $scoring_row['CLASSIC_likelihood'] = $version_ctx['initial_likelihood'];
        }
        if (!empty($version_ctx['initial_impact'])) {
            $scoring_row['CLASSIC_impact'] = $version_ctx['initial_impact'];
        }
        if (!empty($version_ctx['residual_likelihood'])) {
            $scoring_row['current_likelihood'] = $version_ctx['residual_likelihood'];
        }
        if (!empty($version_ctx['residual_impact'])) {
            $scoring_row['current_impact'] = $version_ctx['residual_impact'];
        }
    }

    return $scoring_row;
}

/**
 * Build LI scores using the version contract (never mixes CE aggregation).
 *
 * @return array<string, mixed>|false
 */
function risk_version_compute_li_scores(int $internal_risk_id, int $display_id, ?array $version_ctx = null)
{
    if (!function_exists('risk_try_build_stored_li_scores')) {
        return false;
    }

    $row = function_exists('risk_fetch_scoring_row_for_li') ? risk_fetch_scoring_row_for_li($internal_risk_id) : false;
    if ($row === false) {
        return false;
    }

    if ($version_ctx === null && function_exists('risk_version_get_scoring_context')) {
        require_once realpath(__DIR__ . '/risk_versions.php');
        $version_ctx = risk_versions_schema_ready()
            ? risk_version_get_scoring_context($internal_risk_id)
            : [];
    }

    if (is_array($version_ctx)) {
        $row = risk_version_overlay_li_from_version($row, $version_ctx);
    }

    return risk_try_build_stored_li_scores($internal_risk_id, $display_id, $row);
}

/**
 * Convert LI/hybrid version to CE-based via new immutable version.
 *
 * @return array{success: bool, message?: string, version_id?: int}
 */
function convert_li_to_ce_version(int $internal_risk_id, int $user_id = 0): array
{
    if ($internal_risk_id <= 0) {
        return ['success' => false, 'message' => 'Invalid risk id'];
    }

    if (!function_exists('convert_risk_to_ce_based')) {
        require_once realpath(__DIR__ . '/risk_import_li_hybrid.php');
    }

    $ce_result = convert_risk_to_ce_based($internal_risk_id, $user_id);
    if (empty($ce_result['success'])) {
        return [
            'success' => false,
            'message' => (string) ($ce_result['message'] ?? 'CE conversion failed'),
        ];
    }

    if (!function_exists('risk_versions_schema_ready') || !risk_versions_schema_ready()) {
        return [
            'success' => true,
            'message' => 'Converted to CE-based scoring.',
            'control_id' => $ce_result['control_id'] ?? null,
        ];
    }

    require_once realpath(__DIR__ . '/risk_versions.php');
    $scoring = function_exists('risk_fetch_scoring_row_for_li')
        ? risk_fetch_scoring_row_for_li($internal_risk_id)
        : [];
    $version_result = risk_version_create_from_existing(
        $internal_risk_id,
        [
            'risk_mode' => RISK_MODE_CONTROL_BASED,
            'calculation_method' => RISK_CALC_METHOD_CE_BASED,
            'scoring_mode' => RISK_VERSION_SCORING_MODE_CE_BASED,
            'scoring_source' => RISK_VERSION_SCORING_SOURCE_CONVERSION,
            'requires_ce_rebuild' => 0,
            'approval_status' => RISK_VERSION_APPROVAL_DRAFT,
            'current_likelihood' => isset($scoring['current_likelihood']) ? (int) $scoring['current_likelihood'] : null,
            'current_impact' => isset($scoring['current_impact']) ? (int) $scoring['current_impact'] : null,
            'target_likelihood' => isset($scoring['target_likelihood']) ? (int) $scoring['target_likelihood'] : null,
            'target_impact' => isset($scoring['target_impact']) ? (int) $scoring['target_impact'] : null,
        ],
        $user_id,
        'LI to CE conversion',
        RISK_VERSION_SOURCE_CONVERSION,
        true
    );

    risk_version_audit($internal_risk_id, TREATMENT_AUDIT_RISK_VERSION_CONVERTED, [
        'user_id' => $user_id,
        'control_id' => $ce_result['control_id'] ?? null,
        'risk_version_id' => $version_result['version_id'] ?? 0,
    ]);
    risk_version_audit($internal_risk_id, TREATMENT_AUDIT_SCORING_MODE_CHANGED, [
        'user_id' => $user_id,
        'old_mode' => RISK_VERSION_SCORING_MODE_HYBRID_IMPORT,
        'new_mode' => RISK_VERSION_SCORING_MODE_CE_BASED,
        'risk_version_id' => $version_result['version_id'] ?? 0,
    ]);

    return [
        'success' => true,
        'message' => 'Converted to CE-based scoring (new version created).',
        'version_id' => (int) ($version_result['version_id'] ?? 0),
        'control_id' => $ce_result['control_id'] ?? null,
    ];
}
