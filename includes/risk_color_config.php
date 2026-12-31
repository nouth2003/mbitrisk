<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Centralized risk level color resolution (P6.x).
 * Reads palette from config/risk_colors.php via risk_color_helper.php (SSOT).
 * Presentation only — does not affect scoring thresholds or calculation.
 */

require_once realpath(__DIR__ . '/risk_color_helper.php');

/**
 * @return array<string, string>
 */
function risk_color_canonical_to_key_map(): array
{
    return [
        'very_high' => 'very_high',
        'very high' => 'very_high',
        'Very High' => 'very_high',
        'Critical Risk' => 'very_high',
        'high' => 'high',
        'High' => 'high',
        'High Risk' => 'high',
        'medium' => 'medium',
        'Medium' => 'medium',
        'Medium Risk' => 'medium',
        'low' => 'low',
        'Low' => 'low',
        'Low Risk' => 'low',
        'insignificant' => 'insignificant',
        'Insignificant' => 'insignificant',
        'No Risk' => 'insignificant',
    ];
}

/**
 * @return string|null Palette key (very_high, high, medium, low, insignificant)
 */
function risk_color_normalize_key(string $level): ?string
{
    return risk_color_normalize_level_key($level);
}

/**
 * @return array<string, string>
 */
function risk_color_palette(): array
{
    return risk_color_flat_palette();
}

/**
 * Normalize a color value to a #RRGGBB hex string for charts and inline styles.
 */
function risk_color_to_hex(string $color): string
{
    return risk_color_helper_to_hex($color);
}

/**
 * @return string|null
 */
function risk_color_canonical_name_for_key(?string $key): ?string
{
    $map = [
        'very_high' => 'Very High',
        'high' => 'High',
        'medium' => 'Medium',
        'low' => 'Low',
        'insignificant' => 'Insignificant',
    ];

    return ($key !== null && isset($map[$key])) ? $map[$key] : null;
}

/**
 * Resolve a chart/UI label (canonical English or localized display_name) to risk_levels.name.
 */
function risk_level_canonical_name_from_label(string $label): string
{
    $label = trim($label);
    if ($label === '') {
        return 'Insignificant';
    }

    $key = risk_color_normalize_key($label);
    if ($key !== null) {
        $canonical = risk_color_canonical_name_for_key($key);
        if ($canonical !== null) {
            return $canonical;
        }
    }

    global $lang;
    foreach (['Insignificant', $lang['Insignificant'] ?? ''] as $insignificant_label) {
        if ($insignificant_label !== '' && strcasecmp($label, (string) $insignificant_label) === 0) {
            return 'Insignificant';
        }
    }

    if (function_exists('ce_risk_batch_enabled') && ce_risk_batch_enabled()) {
        if (!function_exists('ce_risk_batch_risk_levels')) {
            require_once realpath(__DIR__ . '/ce_risk_data_batch.php');
        }
        ce_risk_batch_risk_levels();
        foreach ($GLOBALS['ce_risk_batch_levels_by_name'] ?? [] as $name => $row) {
            if (!is_array($row)) {
                continue;
            }
            $display = trim((string) ($row['display_name'] ?? ''));
            if (strcasecmp($label, (string) $name) === 0
                || ($display !== '' && strcasecmp($label, $display) === 0)) {
                return (string) $name;
            }
        }
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT name FROM `risk_levels`
         WHERE name = :label OR display_name = :label2
         ORDER BY value DESC LIMIT 1'
    );
    $stmt->bindValue(':label', $label, PDO::PARAM_STR);
    $stmt->bindValue(':label2', $label, PDO::PARAM_STR);
    $stmt->execute();
    $name = $stmt->fetchColumn();
    db_close($db);

    if (is_string($name) && $name !== '') {
        return $name;
    }

    return 'Insignificant';
}

/**
 * Pie chart slice color from a grouped level label (not aggregate MAX score/L/I).
 */
function get_risk_color_from_level_label(string $label): string
{
    if (!function_exists('get_risk_color_from_canonical_level')) {
        require_once realpath(__DIR__ . '/risk_level_method.php');
    }

    return get_risk_color_from_canonical_level(risk_level_canonical_name_from_label($label));
}

/**
 * Single source of truth for risk level colors (delegates to config/risk_colors.php).
 *
 * @param string $level Canonical name, palette key, or appetite label (e.g. Critical Risk)
 */
function getRiskColor($level): string
{
    return get_risk_color_by_level((string) $level);
}

/**
 * Map for window.RISK_COLOR_MAP (Chart.js / frontend).
 *
 * @return array<string, string>
 */
function risk_color_map_for_js(): array
{
    $payload = risk_color_js_payload();

    return $payload['map'];
}

/**
 * Sync risk_levels.color from the active palette (upgrade / admin).
 *
 * @param PDO|\CeProfilerPdoProxy $db
 */
function risk_color_sync_database($db): void
{
    $canonical = [
        'Very High' => 'very_high',
        'High' => 'high',
        'Medium' => 'medium',
        'Low' => 'low',
    ];

    $stmt = $db->prepare('UPDATE `risk_levels` SET `color` = :color WHERE `name` = :name');
    foreach ($canonical as $name => $key) {
        $hex = get_risk_color_by_level($key);
        $stmt->execute([':color' => $hex, ':name' => $name]);
    }

    unset($GLOBALS['ce_risk_batch_levels_by_name'], $GLOBALS['ce_risk_batch_levels']);
    if (function_exists('ce_risk_batch_reset')) {
        ce_risk_batch_reset();
    }
}
