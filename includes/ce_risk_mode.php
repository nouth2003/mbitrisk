<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/** CE-only: operating CE drives risk; DE stored but ignored. */
const CE_RISK_MODE_CE_ONLY = 'CE_ONLY';

/** Advanced: Eff = DE × CE when DE > 0, else CE. */
const CE_RISK_MODE_DE_CE = 'DE_CE';

const CE_RISK_MODE_SETTING = 'risk_calculation_mode';

/**
 * Active risk calculation mode (default CE_ONLY).
 */
function ce_risk_mode_test_override(?string $mode): void
{
    if ($mode === null) {
        unset($GLOBALS['ce_risk_mode_test_override']);
        return;
    }
    $GLOBALS['ce_risk_mode_test_override'] = $mode === CE_RISK_MODE_DE_CE
        ? CE_RISK_MODE_DE_CE
        : CE_RISK_MODE_CE_ONLY;
}

function ce_risk_calculation_mode(): string
{
    if (isset($GLOBALS['ce_risk_mode_test_override'])) {
        return (string) $GLOBALS['ce_risk_mode_test_override'];
    }
    if (!function_exists('get_setting')) {
        return CE_RISK_MODE_CE_ONLY;
    }
    $v = trim((string) get_setting(CE_RISK_MODE_SETTING));
    if ($v === CE_RISK_MODE_DE_CE) {
        return CE_RISK_MODE_DE_CE;
    }

    return CE_RISK_MODE_CE_ONLY;
}

/**
 * Whether design effectiveness (DE) participates in scoring and DE UI.
 */
function ce_risk_mode_uses_de(): bool
{
    return ce_risk_calculation_mode() === CE_RISK_MODE_DE_CE;
}

/**
 * @return array<string, string>
 */
function ce_risk_mode_options(): array
{
    global $lang;

    return [
        CE_RISK_MODE_CE_ONLY => $lang['RiskCalculationModeCeOnly'] ?? 'CE only (simple)',
        CE_RISK_MODE_DE_CE => $lang['RiskCalculationModeDeCe'] ?? 'DE × CE (advanced)',
    ];
}

/**
 * Persist risk calculation mode.
 */
function ce_risk_mode_update(string $mode): bool
{
    $mode = $mode === CE_RISK_MODE_DE_CE ? CE_RISK_MODE_DE_CE : CE_RISK_MODE_CE_ONLY;
    if (!function_exists('update_or_insert_setting')) {
        return false;
    }

    return update_or_insert_setting(CE_RISK_MODE_SETTING, $mode);
}

/**
 * Effective fraction 0–1 from DE and CE fractions (0–1).
 */
function ce_risk_calculate_effectiveness_fraction(float $de_fraction, float $ce_fraction): float
{
    // ── Phase 2C SEMANTIC LOCK ──────────────────────────────────────────────
    // The canonical effectiveness is CE. Design Effectiveness NEVER reduces it.
    // The former DE×CE (and strict min(DE,CE)) audit-path formulas are removed so
    // no second CE definition can be reintroduced by flipping risk_calculation_mode.
    // $de_fraction is accepted for signature compatibility but intentionally unused.
    unset($de_fraction);

    return max(0.0, min(1.0, $ce_fraction));
}

/**
 * Effective percent 0–100 from DE and CE percents (0–100 or 0–1).
 *
 * @param mixed $de_percent
 * @param mixed $ce_percent
 */
function ce_risk_calculate_effectiveness_percent($de_percent, $ce_percent): float
{
    $de = ce_risk_percent_to_fraction($de_percent);
    $ce = ce_risk_percent_to_fraction($ce_percent);

    return ce_risk_calculate_effectiveness_fraction($de, $ce) * 100.0;
}

/**
 * @param mixed $value
 */
function ce_risk_percent_to_fraction($value): float
{
    if ($value === null || $value === '') {
        return 0.0;
    }
    $v = (float) $value;
    if ($v > 1.0) {
        return max(0.0, min(1.0, $v / 100.0));
    }

    return max(0.0, min(1.0, $v));
}

/**
 * Mitigation table column count (expand + control + … + status).
 */
function ce_mitigation_table_colspan(): int
{
    // expand + control + owner + DE [+ optional advanced] + OCE (L/I) + effective (L/I) + status
    return ce_risk_mode_uses_de() ? 9 : 8;
}

/**
 * Operating CE tooltip (mitigation / risk assessment).
 */
/**
 * Import: return DE percent only when DE_CE mode; else null (ignore DE columns).
 *
 * @param mixed $de_percent
 * @return float|null Percent 0–100 or null to skip
 */
function ce_risk_mode_import_de_percent($de_percent): ?float
{
    if (!ce_risk_mode_uses_de()) {
        return null;
    }
    if ($de_percent === null || $de_percent === '') {
        return null;
    }

    return round(ce_risk_percent_to_fraction($de_percent) * 100.0, 2);
}

function ce_risk_operating_ce_tooltip(string $dimension = 'likelihood'): string
{
    global $lang;
    if ($dimension === 'impact') {
        return $lang['CEOperatingCEITooltip']
            ?? 'Actual effectiveness of the control in reducing impact based on current operation.';
    }

    return $lang['CEOperatingCELTooltip']
        ?? 'Actual effectiveness of the control in reducing likelihood based on current operation.';
}
