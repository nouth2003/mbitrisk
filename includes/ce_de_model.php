<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/ce_design_operating.php');

/**
 * @param mixed $value
 */
function ce_de_parse_fraction($value): ?float
{
    if ($value === null || $value === '') {
        return null;
    }
    if (is_string($value) && trim($value) === '') {
        return null;
    }

    return ce_design_stored_percent_to_fraction($value);
}

/**
 * @param array<string, mixed> $row
 */
function ce_de_scalar_from_row(array $row): ?float
{
    if (array_key_exists('design_effectiveness', $row)
        && $row['design_effectiveness'] !== null
        && $row['design_effectiveness'] !== ''
    ) {
        return ce_de_parse_fraction($row['design_effectiveness']);
    }
    if (array_key_exists('ce_design_percent', $row)
        && $row['ce_design_percent'] !== null
        && $row['ce_design_percent'] !== ''
    ) {
        return ce_de_parse_fraction($row['ce_design_percent']);
    }

    return null;
}

/**
 * @param array<string, mixed> $row
 */
function ce_de_axis_from_row(array $row, string $axis): ?float
{
    if ($axis !== 'de_l' && $axis !== 'de_i') {
        return null;
    }
    if (!array_key_exists($axis, $row) || $row[$axis] === null || $row[$axis] === '') {
        return null;
    }

    return ce_de_parse_fraction($row[$axis]);
}

/**
 * Whether save payload explicitly requests axis-specific DE overrides.
 *
 * @param array<string, mixed> $input
 */
function ce_de_uses_advanced_split(array $input): bool
{
    foreach (['de_advanced', 'de_advanced_split', 'design_effectiveness_advanced'] as $key) {
        if (!array_key_exists($key, $input)) {
            continue;
        }
        $v = $input[$key];
        if ($v === '1' || $v === 1 || $v === true || $v === 'true' || $v === 'on') {
            return true;
        }
    }

    return false;
}

/**
 * Infer advanced split from stored catalog row (load/edit).
 *
 * @param array<string, mixed> $row
 */
function ce_de_row_has_advanced_split(array $row): bool
{
    $de_l = ce_de_axis_from_row($row, 'de_l');
    $de_i = ce_de_axis_from_row($row, 'de_i');
    if ($de_l === null && $de_i === null) {
        return false;
    }
    if ($de_l !== null && $de_i !== null && abs($de_l - $de_i) > 0.0001) {
        return true;
    }
    $scalar = ce_de_scalar_from_row($row);
    if ($scalar === null) {
        return $de_l !== null || $de_i !== null;
    }
    if ($de_l !== null && abs($de_l - $scalar) > 0.0001) {
        return true;
    }
    if ($de_i !== null && abs($de_i - $scalar) > 0.0001) {
        return true;
    }

    return false;
}

/**
 * Whether scoring should apply axis-specific DE (explicit flag or unequal L/I).
 *
 * @param array<string, mixed> $row
 */
function ce_de_scoring_uses_advanced_split(array $row): bool
{
    if (ce_de_uses_advanced_split($row)) {
        return true;
    }
    $de_l = ce_de_axis_from_row($row, 'de_l');
    $de_i = ce_de_axis_from_row($row, 'de_i');

    return $de_l !== null && $de_i !== null && abs($de_l - $de_i) > 0.0001;
}

/**
 * Single source of truth: resolved scalar Design Effectiveness (0–1) for scoring.
 *
 * @param array<string, mixed> $row
 */
function ce_resolve_design_effectiveness(array $row): float
{
    $scalar = ce_de_scalar_from_row($row);
    $de_l = ce_de_axis_from_row($row, 'de_l');
    $de_i = ce_de_axis_from_row($row, 'de_i');
    $advanced = ce_de_scoring_uses_advanced_split($row);

    if ($advanced) {
        if ($de_l !== null && $de_i !== null) {
            return max(0.0, min(1.0, ($de_l + $de_i) / 2.0));
        }
        if ($de_l !== null) {
            return $de_l;
        }
        if ($de_i !== null) {
            return $de_i;
        }
    }

    if ($scalar !== null) {
        return $scalar;
    }

    if ($de_l !== null && $de_i !== null) {
        return max(0.0, min(1.0, ($de_l + $de_i) / 2.0));
    }
    if ($de_l !== null) {
        return $de_l;
    }
    if ($de_i !== null) {
        return $de_i;
    }

    return 0.0;
}

/**
 * Normalize control save payload: scalar DE primary; DE_L/I only when advanced.
 *
 * @param array<string, mixed> $control
 * @return array<string, mixed>
 */
function ce_de_normalize_control_save(array $control): array
{
    $advanced = ce_de_uses_advanced_split($control);

    $scalar_raw = $control['design_effectiveness']
        ?? $control['ce_design_percent']
        ?? null;
    $scalar = ce_de_parse_fraction($scalar_raw);

    if ($advanced) {
        $de_l = array_key_exists('de_l', $control) ? ce_parse_design_percent_from_input($control['de_l']) : null;
        $de_i = array_key_exists('de_i', $control) ? ce_parse_design_percent_from_input($control['de_i']) : null;
        if ($scalar === null) {
            if ($de_l !== null && $de_i !== null) {
                $scalar = ($de_l + $de_i) / 2.0;
            } elseif ($de_l !== null) {
                $scalar = $de_l;
            } elseif ($de_i !== null) {
                $scalar = $de_i;
            }
        }
        if ($scalar !== null) {
            $control['ce_design_percent'] = $scalar;
            $control['design_effectiveness'] = $scalar;
        }
        if ($de_l !== null) {
            $control['de_l'] = $de_l;
        } else {
            unset($control['de_l']);
        }
        if ($de_i !== null) {
            $control['de_i'] = $de_i;
        } else {
            unset($control['de_i']);
        }
    } else {
        if ($scalar !== null) {
            $control['ce_design_percent'] = $scalar;
            $control['design_effectiveness'] = $scalar;
        }
        $control['de_l'] = null;
        $control['de_i'] = null;
        unset($control['de_l'], $control['de_i']);
    }

    return $control;
}

/**
 * API/output shape for DE fields on a control definition.
 *
 * @param array<string, mixed> $row
 * @return array{
 *   design_effectiveness: float,
 *   design_effectiveness_likelihood: float|null,
 *   design_effectiveness_impact: float|null,
 *   de_advanced: bool
 * }
 */
function ce_de_control_api_shape(array $row): array
{
    $de_l = ce_de_axis_from_row($row, 'de_l');
    $de_i = ce_de_axis_from_row($row, 'de_i');
    $advanced = ce_de_row_has_advanced_split($row);

    return [
        'design_effectiveness' => ce_resolve_design_effectiveness($row),
        'design_effectiveness_likelihood' => $advanced ? $de_l : null,
        'design_effectiveness_impact' => $advanced ? $de_i : null,
        'de_advanced' => $advanced,
    ];
}

/**
 * Safe backfill: populate ce_design_percent from de_l/de_i when scalar is empty.
 * Never overwrites an existing non-empty scalar DE.
 */
function ce_de_migrate_backfill_scalar_from_split(object $db): int
{
    if (!function_exists('field_exists_in_table')
        || !field_exists_in_table('ce_design_percent', 'framework_controls')
    ) {
        return 0;
    }

    $has_split = ce_design_has_split_de_columns();
    $select = 'id, ce_design_percent';
    if ($has_split) {
        $select .= ', de_l, de_i';
    }
    $stmt = $db->query("SELECT {$select} FROM framework_controls WHERE deleted = 0");
    if ($stmt === false) {
        return 0;
    }

    $update_scalar = $db->prepare(
        'UPDATE framework_controls SET ce_design_percent = :de WHERE id = :id'
    );
    $updated = 0;

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $existing = $row['ce_design_percent'] ?? null;
        if ($existing !== null && $existing !== '' && (float) $existing > 1e-6) {
            continue;
        }

        if (!$has_split) {
            continue;
        }

        $resolved = ce_resolve_design_effectiveness($row);
        if ($resolved <= 1e-6) {
            continue;
        }

        $update_scalar->bindValue(':de', $resolved);
        $update_scalar->bindValue(':id', (int) $row['id'], PDO::PARAM_INT);
        $update_scalar->execute();
        $updated++;
    }

    return $updated;
}
