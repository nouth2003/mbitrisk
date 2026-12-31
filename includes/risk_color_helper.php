<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * SSOT access layer for config/risk_colors.php.
 * Presentation only — does not affect scoring thresholds or calculation.
 */

/**
 * @return array<string, array{label: string, color: string}>
 */
function risk_color_default_levels(): array
{
    return [
        'low' => ['label' => 'Low', 'color' => '#00CD00'],
        'medium' => ['label' => 'Medium', 'color' => '#FFFF00'],
        'high' => ['label' => 'High', 'color' => '#FFA500'],
        'very_high' => ['label' => 'Very High', 'color' => '#FF0000'],
    ];
}

/**
 * @return list<string>
 */
function risk_color_level_keys(): array
{
    return ['low', 'medium', 'high', 'very_high'];
}

function risk_color_config_path(): string
{
    return realpath(__DIR__ . '/../config/risk_colors.php') ?: (__DIR__ . '/../config/risk_colors.php');
}

/**
 * @return array{levels: array<string, array{label: string, color: string}>}
 */
function get_risk_color_config(): array
{
    static $config = null;
    static $loaded_generation = -1;

    $generation = $GLOBALS['risk_color_config_generation'] ?? 0;
    if ($config !== null && $loaded_generation === $generation) {
        return $config;
    }

    $defaults = risk_color_default_levels();
    $path = risk_color_config_path();
    $raw = (is_readable($path)) ? include $path : [];
    if (!is_array($raw)) {
        $raw = [];
    }

    $levels = [];
    if (isset($raw['levels']) && is_array($raw['levels'])) {
        foreach (risk_color_level_keys() as $key) {
            $entry = is_array($raw['levels'][$key] ?? null) ? $raw['levels'][$key] : [];
            $levels[$key] = [
                'label' => (string) ($entry['label'] ?? $defaults[$key]['label']),
                'color' => (string) ($entry['color'] ?? $defaults[$key]['color']),
            ];
        }
    } else {
        foreach (risk_color_level_keys() as $key) {
            $levels[$key] = [
                'label' => $defaults[$key]['label'],
                'color' => (string) ($raw[$key] ?? $defaults[$key]['color']),
            ];
        }
    }

    $config = ['levels' => $levels];
    $loaded_generation = $generation;

    return $config;
}

function risk_color_invalidate_cache(): void
{
    $GLOBALS['risk_color_config_generation'] = ($GLOBALS['risk_color_config_generation'] ?? 0) + 1;
}

function risk_color_normalize_level_key(string $level): ?string
{
    $level = trim($level);
    if ($level === '') {
        return null;
    }

    $map = [
        'very_high' => 'very_high',
        'very high' => 'very_high',
        'veryhigh' => 'very_high',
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

    if (isset($map[$level])) {
        return $map[$level];
    }

    $snake = strtolower(str_replace([' ', '-'], '_', $level));
    if (isset($map[$snake])) {
        return $map[$snake];
    }

    if (isset(get_risk_color_config()['levels'][$snake])) {
        return $snake;
    }

    return null;
}

function get_risk_color_by_level(string $level): string
{
    $key = risk_color_normalize_level_key($level);

    if ($key === 'insignificant') {
        return '#FFFFFF';
    }

    if ($key === null) {
        return '#9E9E9E';
    }

    $color = get_risk_color_config()['levels'][$key]['color'] ?? '';

    return risk_color_helper_to_hex($color);
}

function get_risk_label(string $level): string
{
    $key = risk_color_normalize_level_key($level);

    if ($key === null || $key === 'insignificant') {
        return 'Insignificant';
    }

    return get_risk_color_config()['levels'][$key]['label'] ?? ucfirst(str_replace('_', ' ', $key));
}

/**
 * @return array<string, string>
 */
function risk_color_flat_palette(): array
{
    $palette = [];
    foreach (risk_color_level_keys() as $key) {
        $palette[$key] = get_risk_color_by_level($key);
    }

    return $palette;
}

function risk_color_key_from_level_index(int $index): ?string
{
    $keys = ['low', 'medium', 'high', 'very_high'];

    return $keys[$index] ?? null;
}

function get_likelihood_impact_scale_color(int $value): string
{
    $bands = [1 => 'low', 2 => 'low', 3 => 'medium', 4 => 'high', 5 => 'very_high'];

    return get_risk_color_by_level($bands[$value] ?? 'low');
}

function risk_color_save_level(string $key, string $color): bool
{
    if (!in_array($key, risk_color_level_keys(), true)) {
        return false;
    }

    $config = get_risk_color_config();
    $config['levels'][$key]['color'] = risk_color_helper_to_hex($color);

    $path = risk_color_config_path();
    $export = var_export($config, true);
    $php = "<?php\n\n/* This Source Code Form is subject to the terms of the Mozilla Public\n * License, v. 2.0. If a copy of the MPL was not distributed with this\n * file, You can obtain one at http://mozilla.org/MPL/2.0/. */\n\n/**\n * Single source of truth for risk level colors (P6.x).\n * Edit this file only — all PHP, admin UI, CSS, and JS read from here via risk_color_helper.php.\n */\nreturn {$export};\n";

    if (@file_put_contents($path, $php, LOCK_EX) === false) {
        return false;
    }

    risk_color_invalidate_cache();

    return true;
}

function risk_color_helper_to_hex(string $color): string
{
    $color = trim($color);
    if ($color === '' || strcasecmp($color, 'white') === 0) {
        return '#FFFFFF';
    }

    if ($color[0] === '#') {
        $hex = ltrim($color, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        return '#' . strtoupper($hex);
    }

    if (function_exists('convert_color_code')) {
        $hex = convert_color_code(strtolower($color));
        if ($hex !== '') {
            return '#' . strtoupper($hex);
        }
    }

    return '#9E9E9E';
}

/**
 * @return list<array{min: float, key: string, color: string, label: string}>
 */
function risk_color_score_bands_for_js(): array
{
    $bands = [];
    if (function_exists('get_risk_levels')) {
        foreach (array_reverse(get_risk_levels()) as $row) {
            $key = risk_color_normalize_level_key((string) ($row['name'] ?? ''));
            if ($key === null || $key === 'insignificant') {
                continue;
            }
            $bands[] = [
                'min' => (float) ($row['value'] ?? 0),
                'key' => $key,
                'color' => get_risk_color_by_level($key),
                'label' => get_risk_label($key),
            ];
        }
    }

    if ($bands === []) {
        foreach (risk_color_level_keys() as $key) {
            $bands[] = [
                'min' => match ($key) {
                    'low' => 0.0,
                    'medium' => 6.0,
                    'high' => 10.0,
                    'very_high' => 20.0,
                    default => 0.0,
                },
                'key' => $key,
                'color' => get_risk_color_by_level($key),
                'label' => get_risk_label($key),
            ];
        }
    }

    usort($bands, static fn ($a, $b) => $a['min'] <=> $b['min']);

    return $bands;
}

function get_risk_color_by_score_value(float $score): string
{
    if ($score <= 0) {
        return '#6C757D';
    }

    $match = get_risk_color_by_level('low');
    foreach (risk_color_score_bands_for_js() as $band) {
        if ($score >= $band['min']) {
            $match = $band['color'];
        }
    }

    return $match;
}

/**
 * @return array<string, mixed>
 */
function risk_color_js_payload(): array
{
    $config = get_risk_color_config();
    $map = [];
    foreach (risk_color_level_keys() as $key) {
        $map[$key] = get_risk_color_by_level($key);
    }
    $map['insignificant'] = '#FFFFFF';

    return [
        'levels' => $config['levels'],
        'map' => $map,
        'bands' => risk_color_score_bands_for_js(),
        'gradient' => [
            'low' => get_risk_color_by_level('low'),
            'medium' => get_risk_color_by_level('medium'),
            'high' => get_risk_color_by_level('high'),
            'very_high' => get_risk_color_by_level('very_high'),
        ],
    ];
}
