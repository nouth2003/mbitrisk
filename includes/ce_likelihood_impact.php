<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Normalize a raw CE cell value to fraction 0–1.
 */
function ce_normalize_fraction_value($value): ?float
{
    if ($value === null || $value === '') {
        return null;
    }

    if (!function_exists('ce_scale_parse_input')) {
        require_once __DIR__ . '/ce_scale.php';
    }

    if (is_numeric($value)) {
        $num = (float) $value;
        if ($num > 1.0 && $num <= 100.0) {
            $num /= 100.0;
        }

        return max(0.0, min(1.0, $num));
    }

    $parsed = ce_scale_parse_input($value);
    if (isset($parsed['error'])) {
        return null;
    }

    return isset($parsed['percent']) ? max(0.0, min(1.0, (float) $parsed['percent'])) : null;
}

/**
 * Resolve one CE side (current or target) from import/UI row input.
 *
 * Option 2: ce_likelihood / ce_impact (or target_* variants) — decomposed CE.
 * Option 3: ce_current / ce_target scalar — symmetric fallback.
 *
 * @param array<string, mixed> $input
 * @return array{ce_likelihood: float, ce_impact: float, source: string}|null
 */
function ce_normalize_ce_side(array $input, bool $is_target): ?array
{
    if ($is_target) {
        $likelihood_keys = [
            'target_ce_l', 'oce_target_l', 'ce_target_likelihood', 'ce_target_l', 'ce_planned_likelihood',
        ];
        $impact_keys = [
            'target_ce_i', 'oce_target_i', 'ce_target_impact', 'ce_target_i', 'ce_planned_impact',
        ];
        $scalar_keys = ['ce_target', 'ce_target_percent', 'target_ce', 'residual_ce', 'oce_target'];
    } else {
        $likelihood_keys = [
            'oce_l', 'ce_likelihood', 'ce_el_fraction', 'ce_l', 'effectiveness_likelihood',
        ];
        $impact_keys = [
            'oce_i', 'ce_impact', 'ce_ei_fraction', 'ce_i', 'effectiveness_impact',
        ];
        $scalar_keys = ['ce_current', 'ce_operating_percent', 'oce_current'];
    }

    $ce_l = null;
    $ce_i = null;
    $had_explicit_l = false;
    $had_explicit_i = false;

    foreach ($likelihood_keys as $key) {
        if (!isset($input[$key]) || $input[$key] === '') {
            continue;
        }
        $ce_l = ce_normalize_fraction_value($input[$key]);
        $had_explicit_l = $ce_l !== null;
        break;
    }

    foreach ($impact_keys as $key) {
        if (!isset($input[$key]) || $input[$key] === '') {
            continue;
        }
        $ce_i = ce_normalize_fraction_value($input[$key]);
        $had_explicit_i = $ce_i !== null;
        break;
    }

    if ($had_explicit_l && !$had_explicit_i && $ce_l !== null) {
        $ce_i = $ce_l;
    } elseif ($had_explicit_i && !$had_explicit_l && $ce_i !== null) {
        $ce_l = $ce_i;
    }

    if ($ce_l !== null || $ce_i !== null) {
        return [
            'ce_likelihood' => (float) ($ce_l ?? $ce_i),
            'ce_impact' => (float) ($ce_i ?? $ce_l),
            'source' => ($had_explicit_l || $had_explicit_i) ? 'decomposed' : 'scalar',
        ];
    }

    foreach ($scalar_keys as $key) {
        if (!isset($input[$key]) || $input[$key] === '') {
            continue;
        }
        $scalar = ce_normalize_fraction_value($input[$key]);
        if ($scalar === null) {
            continue;
        }

        return [
            'ce_likelihood' => $scalar,
            'ce_impact' => $scalar,
            'source' => 'scalar',
        ];
    }

    return null;
}

/**
 * Canonical CE normalization for import rows and mitigation POST groups.
 *
 * @param array<string, mixed> $input
 * @return array{
 *   current: array{ce_likelihood: float, ce_impact: float, source: string}|null,
 *   target: array{ce_likelihood: float, ce_impact: float, source: string}|null
 * }
 */
function normalizeCeInput(array $input): array
{
    return [
        'current' => ce_normalize_ce_side($input, false),
        'target' => ce_normalize_ce_side($input, true),
    ];
}

/**
 * Split CE columns (ce_likelihood / ce_impact) present on risk_control_effectiveness.
 */
function ce_li_has_split_columns(): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $cached = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_likelihood', 'risk_control_effectiveness')
        && field_exists_in_table('ce_impact', 'risk_control_effectiveness');

    return $cached;
}

/**
 * Canonical Control Effectiveness (CE) for likelihood (0–1).
 *
 * Phase 2C SEMANTIC LOCK: CE is the stored effectiveness value directly
 * (ce_likelihood, falling back to effectiveness_likelihood). Design
 * Effectiveness is NOT combined here — it is informational metadata only.
 *
 * @param array<string, mixed> $row
 */
function ce_row_control_effectiveness_likelihood(array $row): float
{
    if (ce_li_has_split_columns() && isset($row['ce_likelihood']) && $row['ce_likelihood'] !== null && $row['ce_likelihood'] !== '') {
        return max(0.0, min(1.0, (float) $row['ce_likelihood']));
    }

    return isset($row['effectiveness_likelihood']) ? max(0.0, min(1.0, (float) $row['effectiveness_likelihood'])) : 0.0;
}

/**
 * Canonical Control Effectiveness (CE) for impact (0–1). See _likelihood variant.
 *
 * @param array<string, mixed> $row
 */
function ce_row_control_effectiveness_impact(array $row): float
{
    if (ce_li_has_split_columns() && isset($row['ce_impact']) && $row['ce_impact'] !== null && $row['ce_impact'] !== '') {
        return max(0.0, min(1.0, (float) $row['ce_impact']));
    }

    return isset($row['effectiveness_impact']) ? max(0.0, min(1.0, (float) $row['effectiveness_impact'])) : 0.0;
}

/**
 * @deprecated Phase 2C: "OCE" is no longer a runtime concept. Thin alias for
 * ce_row_control_effectiveness_likelihood(); kept so existing callers resolve to
 * the single canonical CE value. Do not use in new code.
 *
 * @param array<string, mixed> $row
 */
function ce_row_operating_ce_likelihood(array $row): float
{
    return ce_row_control_effectiveness_likelihood($row);
}

/**
 * @deprecated Phase 2C: alias for ce_row_control_effectiveness_impact(). See above.
 *
 * @param array<string, mixed> $row
 */
function ce_row_operating_ce_impact(array $row): float
{
    return ce_row_control_effectiveness_impact($row);
}

/**
 * Resolve scalar Design Effectiveness (0–1) for Option 2 CE = f(DE, OCE).
 *
 * Missing DE defaults to 0 so CE ≈ OCE (stored effectiveness unchanged).
 * Explicit design_effectiveness / ce_design_percent / de_l|de_i take precedence.
 *
 * @param array<string, mixed> $row
 */
function ce_row_design_effectiveness_fraction(array $row): float
{
    if (!function_exists('ce_resolve_design_effectiveness')) {
        require_once __DIR__ . '/ce_de_model.php';
    }

    return ce_resolve_design_effectiveness($row);
}

/**
 * Normalize a control row's CE columns into a consistent shape.
 *
 * Phase 2C: the legacy `ce_operating_percent` asymmetric axis-spread has been
 * REMOVED (it silently mutated CE when one axis was 0). This now only clamps the
 * canonical CE values and mirrors them across the column aliases — no hidden
 * transformation. Retained (not renamed) to avoid churn across many callers.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function ce_row_apply_legacy_operating_ce(array $row): array
{
    $el = ce_row_control_effectiveness_likelihood($row);
    $ei = ce_row_control_effectiveness_impact($row);

    $row['effectiveness_likelihood'] = $el;
    $row['effectiveness_impact'] = $ei;
    $row['ce_likelihood'] = $el;
    $row['ce_impact'] = $ei;

    return $row;
}

/**
 * Sync ce_likelihood / ce_impact with effectiveness_* after upsert fractions.
 */
function ce_li_sync_row_fractions(float $ce_l, float $ce_i): array
{
    $ce_l = max(0.0, min(1.0, $ce_l));
    $ce_i = max(0.0, min(1.0, $ce_i));

    return [
        'effectiveness_likelihood' => $ce_l,
        'effectiveness_impact' => $ce_i,
        'ce_likelihood' => $ce_l,
        'ce_impact' => $ce_i,
    ];
}
