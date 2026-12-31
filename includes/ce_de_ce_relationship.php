<?php


/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/risk_id_helper.php'));

require_once realpath(__DIR__ . '/ce_design_operating.php');
require_once realpath(__DIR__ . '/ce_risk_mode.php');

/** Audit / UI: operating CE exceeds design (DE). */
const CE_DE_EXCEEDS_DESIGN = 'exceeds_design';

/** Audit / UI: large gap DE − CE (under realisation). */
const CE_DE_LARGE_GAP = 'large_gap';

/**
 * Control-effectiveness scoring path active (operating CE rows; DE optional via risk mode).
 */
function ce_de_ce_relationship_enabled(): bool
{
    if (!function_exists('ce_design_model_enabled') || !ce_design_model_enabled()) {
        return false;
    }
    if (!function_exists('ce_design_has_columns') || !ce_design_has_columns()) {
        return false;
    }
    if (!function_exists('get_setting')) {
        return true;
    }
    if (!ce_risk_mode_uses_de()) {
        return true;
    }
    $v = get_setting('ce_de_ce_relationship');
    if ($v === null || $v === '') {
        return true;
    }

    return $v === '1' || $v === 'true';
}

/**
 * Strict cap: effective = MIN(DE, CE) instead of DE × CE.
 */
function ce_de_ce_strict_mode(): bool
{
    if (!function_exists('get_setting')) {
        return false;
    }
    $v = get_setting('ce_de_ce_strict_mode');

    return $v === '1' || $v === 'true';
}

/**
 * Gap threshold (0–1) for highlighting DE − CE when CE &lt; DE.
 */
function ce_de_ce_gap_warning_threshold(): float
{
    if (!function_exists('get_setting')) {
        return 0.15;
    }
    $v = get_setting('ce_de_ce_gap_warning_threshold');
    if ($v === null || $v === '' || !is_numeric($v)) {
        return 0.15;
    }
    $f = (float) $v;
    if ($f > 1.0) {
        $f = $f / 100.0;
    }

    return max(0.0, min(1.0, $f));
}

function ce_de_ce_require_justification_when_exceeds(): bool
{
    if (!function_exists('get_setting')) {
        return false;
    }
    $v = get_setting('ce_de_ce_require_justification');

    return $v === '1' || $v === 'true';
}

/** True when design effectiveness for a dimension is effectively zero (use CE only). */
function ce_de_ce_is_zero_de(float $de): bool
{
    return $de <= 1e-6;
}

/**
 * DE_L and DE_I for a control row (0–1 fractions).
 *
 * @param array<string, mixed> $row
 * @return array{de_l: float, de_i: float, legacy: float}
 */
function ce_de_ce_row_design_li(array $row, string $status = 'current'): array
{
    $control_id = (int) ($row['control_id'] ?? 0);
    $has_row_de = (array_key_exists('de_l', $row) && $row['de_l'] !== null && $row['de_l'] !== '')
        || (array_key_exists('de_i', $row) && $row['de_i'] !== null && $row['de_i'] !== '')
        || (isset($row['ce_design_percent']) && $row['ce_design_percent'] !== null && $row['ce_design_percent'] !== '');

    if ($has_row_de || !ce_design_has_split_de_columns()) {
        return ce_design_resolve_li_fractions($row, $control_id);
    }

    if ($control_id > 0) {
        if ($status === 'planned' && function_exists('ce_design_get_target_percent')) {
            $legacy = ce_design_get_target_percent($control_id);
            if ($legacy > 1e-6) {
                return ['de_l' => $legacy, 'de_i' => $legacy, 'legacy' => $legacy];
            }
        }

        return ce_design_get_control_li_fractions($control_id);
    }

    return ['de_l' => 0.0, 'de_i' => 0.0, 'legacy' => 0.0];
}

/**
 * Design effectiveness (DE) for one dimension, 0–1.
 *
 * @param array<string, mixed> $row
 */
function ce_de_ce_row_design_de_for_dimension(array $row, string $dimension, string $status = 'current'): float
{
    $li = ce_de_ce_row_design_li($row, $status);

    return ($dimension === 'impact') ? $li['de_i'] : $li['de_l'];
}

/**
 * Legacy combined DE (max of L/I) for backward-compatible callers.
 *
 * @param array<string, mixed> $row
 */
function ce_de_ce_row_design_de(array $row, string $status = 'current'): float
{
    $li = ce_de_ce_row_design_li($row, $status);

    return max($li['de_l'], $li['de_i']);
}

/**
 * Operating CE for dimension (before DE combination), with confidence.
 *
 * @param array<string, mixed> $row
 */
function ce_de_ce_row_operating_ce(array $row, string $dimension): float
{
    $key = ($dimension === 'impact') ? 'effectiveness_impact' : 'effectiveness_likelihood';
    $ce = isset($row[$key]) ? (float) $row[$key] : 0.0;
    if (function_exists('ce_row_effective_fraction')) {
        return ce_row_effective_fraction($ce, $row);
    }

    return max(0.0, min(1.0, $ce));
}

/**
 * Effective fraction 0–1: CE_ONLY → CE; DE_CE → DE×CE when DE&gt;0 else CE.
 */
function ce_de_ce_compute_effective(float $de, float $ce): float
{
    return ce_risk_calculate_effectiveness_fraction($de, $ce);
}

/**
 * Effective CE used in risk aggregation for one control + dimension.
 *
 * @param array<string, mixed> $row
 */
function ce_de_ce_row_effective_for_scoring(array $row, string $dimension, string $status = 'current'): float
{
    if (!ce_de_ce_relationship_enabled()) {
        return ce_de_ce_row_operating_ce($row, $dimension);
    }
    $de = ce_de_ce_row_design_de_for_dimension($row, $dimension, $status);
    $ce = ce_de_ce_row_operating_ce($row, $dimension);

    return ce_de_ce_compute_effective($de, $ce);
}

/**
 * @return array{
 *   de: float,
 *   de_l: float,
 *   de_i: float,
 *   ce_l: float,
 *   ce_i: float,
 *   effective_l: float,
 *   effective_i: float,
 *   de_zero: bool,
 *   de_zero_l: bool,
 *   de_zero_i: bool,
 *   exceeds_l: bool,
 *   exceeds_i: bool,
 *   large_gap_l: bool,
 *   large_gap_i: bool,
 *   deviation_l: float,
 *   deviation_i: float
 * }
 */
function ce_de_ce_row_assessment(array $row, string $status = 'current'): array
{
    $li = ce_de_ce_row_design_li($row, $status);
    $de_l = $li['de_l'];
    $de_i = $li['de_i'];
    $ce_l = ce_de_ce_row_operating_ce($row, 'likelihood');
    $ce_i = ce_de_ce_row_operating_ce($row, 'impact');
    $de_zero_l = ce_de_ce_is_zero_de($de_l);
    $de_zero_i = ce_de_ce_is_zero_de($de_i);
    $eff_l = ce_de_ce_compute_effective($de_l, $ce_l);
    $eff_i = ce_de_ce_compute_effective($de_i, $ce_i);
    $eps = 1e-6;
    $gap_thr = ce_de_ce_gap_warning_threshold();

    $check_de = ce_risk_mode_uses_de();
    $exceeds_l = $check_de && !$de_zero_l && $ce_l > $de_l + $eps;
    $exceeds_i = $check_de && !$de_zero_i && $ce_i > $de_i + $eps;
    $dev_l = $exceeds_l ? ($ce_l - $de_l) : max(0.0, $de_l - $ce_l);
    $dev_i = $exceeds_i ? ($ce_i - $de_i) : max(0.0, $de_i - $ce_i);

    return [
        'de' => max($de_l, $de_i),
        'de_l' => $de_l,
        'de_i' => $de_i,
        'ce_l' => $ce_l,
        'ce_i' => $ce_i,
        'effective_l' => $eff_l,
        'effective_i' => $eff_i,
        'de_zero' => $de_zero_l && $de_zero_i,
        'de_zero_l' => $de_zero_l,
        'de_zero_i' => $de_zero_i,
        'exceeds_l' => $exceeds_l,
        'exceeds_i' => $exceeds_i,
        'large_gap_l' => !$exceeds_l && ($de_l - $ce_l) >= $gap_thr,
        'large_gap_i' => !$exceeds_i && ($de_i - $ce_i) >= $gap_thr,
        'deviation_l' => $dev_l,
        'deviation_i' => $dev_i,
    ];
}

/**
 * Validate operating CE vs design; optional justification when CE &gt; DE.
 *
 * @param array<string, mixed> $values POST row values
 * @return array{
 *   warnings: string[],
 *   requires_de_justification_l: bool,
 *   requires_de_justification_i: bool,
 *   assessment: array
 * }
 */
function ce_de_ce_validate_row(int $control_id, float $el, float $ei, string $status, array $values = []): array
{
    $warnings = [];
    $row = [
        'control_id' => $control_id,
        'effectiveness_likelihood' => $el,
        'effectiveness_impact' => $ei,
    ];
    if (array_key_exists('de_l', $values)) {
        $row['de_l'] = $values['de_l'];
    }
    if (array_key_exists('de_i', $values)) {
        $row['de_i'] = $values['de_i'];
    }
    $assess = ce_de_ce_row_assessment($row, $status);
    $lang = $GLOBALS['lang'] ?? [];

    if ($assess['exceeds_l']) {
        $warnings[] = $lang['CEDeExceedsDesignLikelihood']
            ?? 'Operating effectiveness (Likelihood) exceeds design effectiveness.';
    }
    if ($assess['exceeds_i']) {
        $warnings[] = $lang['CEDeExceedsDesignImpact']
            ?? 'Operating effectiveness (Impact) exceeds design effectiveness.';
    }

    $require = ce_de_ce_require_justification_when_exceeds();
    $just_l = trim((string) ($values['ce_de_justification_l'] ?? $values['ce_justification_l'] ?? ''));
    $just_i = trim((string) ($values['ce_de_justification_i'] ?? $values['ce_justification_i'] ?? ''));

    return [
        'warnings' => $warnings,
        'requires_de_justification_l' => $require && $assess['exceeds_l'],
        'requires_de_justification_i' => $require && $assess['exceeds_i'],
        'assessment' => $assess,
        'has_de_justification_l' => $just_l !== '',
        'has_de_justification_i' => $just_i !== '',
    ];
}

/**
 * Phase 6: audit DE, CE, effective, deviation.
 */
function ce_de_ce_audit_log(
    int $internal_risk_id,
    int $control_id,
    string $status,
    string $dimension,
    float $de,
    float $operating_ce,
    float $effective_ce,
    string $justification = '',
    ?int $user_id = null
): void {
    if ($internal_risk_id <= 0 || $control_id <= 0) {
        return;
    }

    $user_id = $user_id ?? (int) ($_SESSION['uid'] ?? 0);
    $deviation = $operating_ce > $de ? ($operating_ce - $de) : max(0.0, $de - $operating_ce);
    $severity = CE_DE_EXCEEDS_DESIGN;
    if ($operating_ce <= $de && ($de - $operating_ce) >= ce_de_ce_gap_warning_threshold()) {
        $severity = CE_DE_LARGE_GAP;
    } elseif ($operating_ce <= $de) {
        $severity = 'ok';
    }

    $has_extended = function_exists('field_exists_in_table')
        && field_exists_in_table('design_percent', 'ce_effectiveness_audit_log');

    if (function_exists('table_exists') && table_exists('ce_effectiveness_audit_log')) {
        $db = db_open();
        if ($has_extended) {
            $stmt = $db->prepare(
                'INSERT INTO ce_effectiveness_audit_log
                    (risk_id, control_id, status, dimension, old_percent, new_percent, new_level,
                     deviation, severity, user_id, justification, design_percent, operating_percent,
                     effective_percent, de_deviation, created_at)
                 VALUES
                    (:risk_id, :control_id, :status, :dimension, :old_p, :new_p, 0,
                     :dev, :sev, :uid, :just, :de, :op, :eff, :de_dev, NOW())'
            );
            $stmt->bindValue(':de', $de);
            $stmt->bindValue(':op', $operating_ce);
            $stmt->bindValue(':eff', $effective_ce);
            $stmt->bindValue(':de_dev', $deviation);
        } else {
            $stmt = $db->prepare(
                'INSERT INTO ce_effectiveness_audit_log
                    (risk_id, control_id, status, dimension, old_percent, new_percent, new_level,
                     deviation, severity, user_id, justification, created_at)
                 VALUES
                    (:risk_id, :control_id, :status, :dimension, :old_p, :new_p, 0,
                     :dev, :sev, :uid, :just, NOW())'
            );
        }
        $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
        $stmt->bindValue(':status', $status === 'planned' ? 'planned' : 'current', PDO::PARAM_STR);
        $stmt->bindValue(':dimension', $dimension, PDO::PARAM_STR);
        $stmt->bindValue(':old_p', $de);
        $stmt->bindValue(':new_p', $effective_ce);
        $stmt->bindValue(':dev', $deviation);
        $stmt->bindValue(':sev', $severity, PDO::PARAM_STR);
        $stmt->bindValue(':uid', $user_id, PDO::PARAM_INT);
        $stmt->bindValue(':just', $justification !== '' ? $justification : null, $justification !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->execute();
        db_close($db);
    }

    if (function_exists('write_log')) {
        $display_risk_id = risk_get_display_id((int) $internal_risk_id);
        $msg = sprintf(
            'DE/CE %s control #%d %s: DE=%.1f%%, CE=%.1f%%, effective=%.1f%% (%s)',
            $status,
            $control_id,
            $dimension,
            $de * 100.0,
            $operating_ce * 100.0,
            $effective_ce * 100.0,
            $severity
        );
        if ($justification !== '') {
            $msg .= ' — ' . substr($justification, 0, 200);
        }
        write_log($display_risk_id, $user_id, $msg, 'risk');
    }
}
