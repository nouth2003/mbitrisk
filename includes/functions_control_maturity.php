<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Map control_maturity lookup value (0–5) to normalized CE fraction (0–1).
 */
function normalize_control_maturity($value): float
{
    $map = [
        0 => 0.0,
        1 => 0.2,
        2 => 0.4,
        3 => 0.6,
        4 => 0.8,
        5 => 1.0,
    ];

    $key = is_numeric($value) ? (int) $value : 0;

    return $map[$key] ?? 0.0;
}

/**
 * Alias for get_framework_control() used by CE maturity autofill.
 *
 * @return array<string, mixed>
 */
function get_framework_control_by_id(int $control_id): array
{
    if (!function_exists('get_framework_control')) {
        require_once realpath(__DIR__ . '/governance.php');
    }

    $control = get_framework_control($control_id);

    return is_array($control) ? $control : [];
}

/**
 * Whether catalog maturity / mitigation_percent may seed virtual CE in scoring.
 * Phase 2+ CE engine uses explicit risk_control_effectiveness rows only.
 */
function ce_catalog_legacy_defaults_enabled(): bool
{
    return false;
}

/**
 * Default per-control CE from catalog maturity.
 *
 * @param string $mode current|target|planned
 */
function get_default_ce_from_control(int $control_id, string $mode = 'current'): float
{
    if (!ce_catalog_legacy_defaults_enabled()) {
        return 0.0;
    }

    $control = get_framework_control_by_id($control_id);

    if ($control === []) {
        return 0.0;
    }

    if ($mode === 'target' || $mode === 'planned') {
        $maturity = $control['desired_maturity'] ?? 0;
    } else {
        $maturity = $control['control_maturity'] ?? 0;
    }

    return normalize_control_maturity($maturity);
}

/**
 * Resolve control class label for CE L/I split (Technical, Operational, Management).
 */
function get_control_class(int $control_id): string
{
    if ($control_id <= 0) {
        return '';
    }

    $control = get_framework_control_by_id($control_id);

    if ($control === []) {
        return '';
    }

    $name = trim((string) ($control['control_class_name'] ?? ''));

    if ($name !== '') {
        return $name;
    }

    static $class_map = null;
    if ($class_map === null && function_exists('table_exists') && table_exists('control_class')) {
        $class_map = [];
        $db = db_open();
        $stmt = $db->query('SELECT value, name FROM control_class');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $class_map[(int) $row['value']] = (string) $row['name'];
        }
        db_close($db);
    }

    $value = (int) ($control['control_class'] ?? 0);

    return is_array($class_map) && isset($class_map[$value]) ? $class_map[$value] : '';
}

/**
 * Split base CE (from maturity) into Likelihood vs Impact by control class.
 * Only used for NEW / autofilled CE rows (Hybrid D P2).
 *
 * @return array{0: float, 1: float} [el, ei]
 */
function derive_ce_li(int $control_id, float $base_ce): array
{
    $base_ce = max(0.0, min(1.0, $base_ce));
    $class = get_control_class($control_id);

    switch ($class) {
        case 'Technical':
            $el = $base_ce;
            $ei = $base_ce * 0.3;
            break;
        case 'Operational':
            $el = $base_ce * 0.6;
            $ei = $base_ce * 0.6;
            break;
        case 'Management':
            $el = $base_ce * 0.4;
            $ei = $base_ce * 0.8;
            break;
        default:
            $el = $base_ce;
            $ei = $base_ce;
            break;
    }

    return [
        max(0.0, min(1.0, $el)),
        max(0.0, min(1.0, $ei)),
    ];
}

/**
 * Default L/I CE pair from catalog maturity + control class split.
 *
 * @param string $mode current|target|planned
 * @return array{el: float, ei: float}
 */
function get_default_ce_li_from_control(int $control_id, string $mode = 'current'): array
{
    $base = get_default_ce_from_control($control_id, $mode);
    [$el, $ei] = derive_ce_li($control_id, $base);

    return ['el' => $el, 'ei' => $ei];
}

/**
 * Optional Phase 3 migration: legacy maturity (0–5) → DE fraction (0–1).
 *
 * @param mixed $maturity
 */
function ce_legacy_maturity_to_de_fraction($maturity): float
{
    return normalize_control_maturity($maturity);
}

/**
 * Optional Phase 3 migration: legacy mitigation_percent (0–100) → CE fraction (0–1).
 *
 * @param mixed $mitigation_percent
 */
function ce_legacy_mitigation_percent_to_ce_fraction($mitigation_percent): float
{
    if (!is_numeric($mitigation_percent)) {
        return 0.0;
    }

    return max(0.0, min(1.0, ((float) $mitigation_percent) / 100.0));
}
