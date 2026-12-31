<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P2.5 — Import input-layer helpers for Option 2 (DE + OCE → CE at runtime).
 *
 * Import NEVER computes CE for persistence.
 * Import stores OCE (+ optional control Design Effectiveness).
 * CE is computed later by the scoring engine (SSOT).
 */

/**
 * Detect Option 2 enhanced Excel vs legacy CE-only headers/mapping.
 *
 * Note: Direct Exposure field is also named `de` in this codebase — that alone
 * does NOT indicate Option 2. Option 2 is detected via design_effectiveness / OCE columns.
 *
 * @param array<string, mixed> $headers_or_mapping Headers list or field=>column mapping
 */
function ce_import_detect_option2_mode(array $headers_or_mapping): string
{
    $tokens = [];
    foreach ($headers_or_mapping as $key => $value) {
        $tokens[] = is_string($key) ? $key : '';
        if (is_string($value)) {
            $tokens[] = $value;
        } elseif (is_array($value)) {
            foreach ($value as $v) {
                if (is_string($v)) {
                    $tokens[] = $v;
                }
            }
        }
    }

    $joined = ' ' . mb_strtolower(implode(' | ', $tokens)) . ' ';

    $has_design = (bool) preg_match(
        '/\b(design_effectiveness|design effectiveness|control design|ce_design|oce_design|de_control|control_de)\b/u',
        $joined
    );
    $has_oce = (bool) preg_match(
        '/\b(oce_l|oce_i|oce_likelihood|oce_impact|oce likelihood|oce impact|operational effectiveness)\b/u',
        $joined
    );

    if ($has_design || $has_oce) {
        return 'NEW_OPTION_2';
    }

    return 'LEGACY_CE';
}

/**
 * Normalize an import fraction cell to [0,1] or null.
 *
 * @param mixed $value
 */
function ce_import_normalize_fraction($value): ?float
{
    if (!function_exists('ce_normalize_fraction_value')) {
        require_once __DIR__ . '/ce_likelihood_impact.php';
    }

    return ce_normalize_fraction_value($value);
}

/**
 * Map OCE aliases into the canonical ce_likelihood / ce_impact fields used by normalizeCeInput().
 * Also extracts optional control Design Effectiveness (never Direct Exposure `de`).
 *
 * @param array<string, mixed> $row
 * @return array{
 *   row: array<string, mixed>,
 *   mode: string,
 *   design_effectiveness: float|null,
 *   design_effectiveness_l: float|null,
 *   design_effectiveness_i: float|null,
 *   warnings: string[]
 * }
 */
function ce_import_apply_option2_input_layer(array $row): array
{
    $warnings = [];
    $mode = ce_import_detect_option2_mode($row);

    // Remap dedicated OCE columns → legacy CE keys (semantic: store as OCE).
    $oce_l_keys = ['oce_likelihood', 'oce_l', 'oce_current_likelihood', 'operational_effectiveness_l'];
    $oce_i_keys = ['oce_impact', 'oce_i', 'oce_current_impact', 'operational_effectiveness_i'];
    $oce_tgt_l_keys = ['oce_target_likelihood', 'oce_target_l', 'oce_planned_likelihood'];
    $oce_tgt_i_keys = ['oce_target_impact', 'oce_target_i', 'oce_planned_impact'];

    foreach ($oce_l_keys as $key) {
        if (isset($row[$key]) && $row[$key] !== '' && $row[$key] !== null
            && (!isset($row['ce_likelihood']) || $row['ce_likelihood'] === '')
        ) {
            $row['ce_likelihood'] = $row[$key];
            $mode = 'NEW_OPTION_2';
            break;
        }
    }
    foreach ($oce_i_keys as $key) {
        if (isset($row[$key]) && $row[$key] !== '' && $row[$key] !== null
            && (!isset($row['ce_impact']) || $row['ce_impact'] === '')
        ) {
            $row['ce_impact'] = $row[$key];
            $mode = 'NEW_OPTION_2';
            break;
        }
    }
    foreach ($oce_tgt_l_keys as $key) {
        if (isset($row[$key]) && $row[$key] !== '' && $row[$key] !== null
            && (!isset($row['ce_target_likelihood']) || $row['ce_target_likelihood'] === '')
        ) {
            $row['ce_target_likelihood'] = $row[$key];
            $mode = 'NEW_OPTION_2';
            break;
        }
    }
    foreach ($oce_tgt_i_keys as $key) {
        if (isset($row[$key]) && $row[$key] !== '' && $row[$key] !== null
            && (!isset($row['ce_target_impact']) || $row['ce_target_impact'] === '')
        ) {
            $row['ce_target_impact'] = $row[$key];
            $mode = 'NEW_OPTION_2';
            break;
        }
    }

    $de_l = null;
    $de_i = null;
    $de_scalar = null;

    if (isset($row['design_effectiveness_l']) && $row['design_effectiveness_l'] !== '' && $row['design_effectiveness_l'] !== null) {
        $de_l = ce_import_normalize_fraction($row['design_effectiveness_l']);
        $mode = 'NEW_OPTION_2';
    } elseif (isset($row['de_l']) && $row['de_l'] !== '' && $row['de_l'] !== null
        && (!isset($row['design_effectiveness']) || $row['design_effectiveness'] === '')
    ) {
        // Only treat de_l as control DE when design_effectiveness plumbing is in use
        // (avoid colliding with other unrelated fields). Prefer explicit fields.
        $de_l = null;
    }

    if (isset($row['design_effectiveness_i']) && $row['design_effectiveness_i'] !== '' && $row['design_effectiveness_i'] !== null) {
        $de_i = ce_import_normalize_fraction($row['design_effectiveness_i']);
        $mode = 'NEW_OPTION_2';
    }

    if (isset($row['design_effectiveness']) && $row['design_effectiveness'] !== '' && $row['design_effectiveness'] !== null) {
        $de_scalar = ce_import_normalize_fraction($row['design_effectiveness']);
        $mode = 'NEW_OPTION_2';
    } elseif (isset($row['ce_design_percent']) && $row['ce_design_percent'] !== '' && $row['ce_design_percent'] !== null) {
        $de_scalar = ce_import_normalize_fraction($row['ce_design_percent']);
        $mode = 'NEW_OPTION_2';
    }

    if ($de_scalar === null && ($de_l !== null || $de_i !== null)) {
        $de_scalar = max($de_l ?? 0.0, $de_i ?? 0.0);
    }
    if ($de_l === null && $de_scalar !== null) {
        $de_l = $de_scalar;
    }
    if ($de_i === null && $de_scalar !== null) {
        $de_i = $de_scalar;
    }

    if ($de_scalar !== null) {
        $row['design_effectiveness'] = $de_scalar;
        $row['ce_design_percent'] = $de_scalar;
    }
    if ($de_l !== null) {
        $row['design_effectiveness_l'] = $de_l;
    }
    if ($de_i !== null) {
        $row['design_effectiveness_i'] = $de_i;
    }

    // Info only when file looks Option-2-aware but DE cell is empty (not every legacy row).
    $has_oce_value = (
        (isset($row['ce_likelihood']) && $row['ce_likelihood'] !== '' && $row['ce_likelihood'] !== null)
        || (isset($row['ce_impact']) && $row['ce_impact'] !== '' && $row['ce_impact'] !== null)
        || (isset($row['oce_likelihood']) && $row['oce_likelihood'] !== '' && $row['oce_likelihood'] !== null)
        || (isset($row['oce_impact']) && $row['oce_impact'] !== '' && $row['oce_impact'] !== null)
    );
    if ($mode === 'NEW_OPTION_2' && $de_scalar === null && $has_oce_value) {
        $warnings[] = 'Design Effectiveness (DE) not provided — OCE will be used as CE at runtime (legacy-compatible).';
    }

    // Soft inconsistency warnings (never reject).
    if ($de_scalar !== null) {
        $oce_l = ce_import_normalize_fraction($row['ce_likelihood'] ?? $row['oce_likelihood'] ?? null);
        $oce_i = ce_import_normalize_fraction($row['ce_impact'] ?? $row['oce_impact'] ?? null);
        if ($oce_l !== null && $de_scalar > 0.8 && $oce_l < 0.3) {
            $warnings[] = 'Design strong but operation weak (likelihood)';
        }
        if ($oce_i !== null && $de_scalar > 0.8 && $oce_i < 0.3) {
            $warnings[] = 'Design strong but operation weak (impact)';
        }
        if ($oce_l !== null && $de_scalar < 0.3 && $oce_l > 0.7) {
            $warnings[] = 'Operation high but design weak (unstable control, likelihood)';
        }
        if ($oce_i !== null && $de_scalar < 0.3 && $oce_i > 0.7) {
            $warnings[] = 'Operation high but design weak (unstable control, impact)';
        }
    }

    return [
        'row' => $row,
        'mode' => $mode,
        'design_effectiveness' => $de_scalar,
        'design_effectiveness_l' => $de_l,
        'design_effectiveness_i' => $de_i,
        'warnings' => $warnings,
    ];
}

/**
 * Preview-only: compute CE fractions from OCE (+ optional control DE) using Option 2.
 * Does not mutate stored OCE fields.
 *
 * @param array<string, mixed> $row
 * @return array{ce_l: float|null, ce_i: float|null, oce_l: float|null, oce_i: float|null, de: float|null}
 */
function ce_import_preview_computed_ce_current(array $row): array
{
    if (!function_exists('normalizeCeInput')) {
        require_once __DIR__ . '/ce_likelihood_impact.php';
    }

    $norm = normalizeCeInput($row)['current'];
    if ($norm === null) {
        return ['ce_l' => null, 'ce_i' => null, 'oce_l' => null, 'oce_i' => null, 'de' => null];
    }

    $oce_l = (float) $norm['ce_likelihood'];
    $oce_i = (float) $norm['ce_impact'];
    $de = null;
    if (isset($row['design_effectiveness']) && $row['design_effectiveness'] !== '' && $row['design_effectiveness'] !== null) {
        $de = ce_import_normalize_fraction($row['design_effectiveness']);
    } elseif (isset($row['ce_design_percent']) && $row['ce_design_percent'] !== '' && $row['ce_design_percent'] !== null) {
        $de = ce_import_normalize_fraction($row['ce_design_percent']);
    }

    // Phase 2C SEMANTIC LOCK: CE is the stored effectiveness value directly.
    // DE is informational metadata and is NOT combined into CE.
    return [
        'ce_l' => max(0.0, min(1.0, $oce_l)),
        'ce_i' => max(0.0, min(1.0, $oce_i)),
        'oce_l' => $oce_l,
        'oce_i' => $oce_i,
        'de' => $de,
    ];
}

/**
 * Preview-only target CE from planned OCE + optional DE.
 *
 * @param array<string, mixed> $row
 * @return array{ce_l: float|null, ce_i: float|null, oce_l: float|null, oce_i: float|null, de: float|null}
 */
function ce_import_preview_computed_ce_target(array $row): array
{
    if (!function_exists('normalizeCeInput')) {
        require_once __DIR__ . '/ce_likelihood_impact.php';
    }

    $norm = normalizeCeInput($row)['target'];
    if ($norm === null) {
        return ['ce_l' => null, 'ce_i' => null, 'oce_l' => null, 'oce_i' => null, 'de' => null];
    }

    $oce_l = (float) $norm['ce_likelihood'];
    $oce_i = (float) $norm['ce_impact'];
    $de = null;
    if (isset($row['design_effectiveness']) && $row['design_effectiveness'] !== '' && $row['design_effectiveness'] !== null) {
        $de = ce_import_normalize_fraction($row['design_effectiveness']);
    } elseif (isset($row['ce_design_percent']) && $row['ce_design_percent'] !== '' && $row['ce_design_percent'] !== null) {
        $de = ce_import_normalize_fraction($row['ce_design_percent']);
    }

    // Phase 2C SEMANTIC LOCK: CE is the stored effectiveness value directly.
    // DE is informational metadata and is NOT combined into CE.
    return [
        'ce_l' => max(0.0, min(1.0, $oce_l)),
        'ce_i' => max(0.0, min(1.0, $oce_i)),
        'oce_l' => $oce_l,
        'oce_i' => $oce_i,
        'de' => $de,
    ];
}

/**
 * Persist optional control Design Effectiveness onto the control definition
 * (framework_controls). Does NOT write computed CE.
 *
 * Conflict policy (P3 Option 1): keep existing DE, do not silently overwrite.
 *
 * @return array{ok:bool, conflict:bool, warning:?string}
 */
function ce_import_persist_control_design_effectiveness(int $control_id, ?float $de, ?float $de_l = null, ?float $de_i = null): array
{
    if ($control_id <= 0) {
        return ['ok' => false, 'conflict' => false, 'warning' => null];
    }
    if ($de === null && $de_l === null && $de_i === null) {
        return ['ok' => false, 'conflict' => false, 'warning' => null];
    }

    if (!function_exists('ce_p3_apply_definition_de')) {
        require_once __DIR__ . '/ce_control_normalization.php';
    }

    $result = ce_p3_apply_definition_de($control_id, $de, $de_l, $de_i, false);

    return [
        'ok' => (bool) $result['applied'],
        'conflict' => (bool) $result['conflict'],
        'warning' => $result['warning'] ?? null,
    ];
}
