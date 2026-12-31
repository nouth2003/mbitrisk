<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Qualitative Control Effectiveness scale (percent ↔ level ↔ label).
 *
 * PRIMARY storage for percent: effectiveness_likelihood / effectiveness_impact (0–1).
 * OPTIONAL audit field: ce_level_l / ce_level_i (1–5).
 *
 * Sync: percent is source of truth for risk math; level is always reconciled to match scale
 * unless input mode routes through level-first mapping.
 */

/** ce_source values (DB ENUM + VARCHAR). */
const CE_SOURCE_MANUAL_PERCENT = 'manual_percent';
const CE_SOURCE_MAPPED_FROM_LEVEL = 'mapped_from_level';
const CE_SOURCE_CALCULATED = 'calculated';
const CE_SOURCE_MATURITY = 'maturity';
const CE_SOURCE_INFERRED = 'inferred';
/** Legacy alias — treated as manual_percent in reconcile/display. */
const CE_SOURCE_MANUAL_LEGACY = 'manual';

/** Allowed ce_input_mode setting values. */
const CE_INPUT_MODE_FLEXIBLE = 'flexible';
const CE_INPUT_MODE_STRICT_LEVEL = 'strict_level';
const CE_INPUT_MODE_STRICT_PERCENT = 'strict_percent';

/** Fraction delta above which percent vs scale(level) is "deviant" before reconcile. */
const CE_SCALE_DEVIATION_EPSILON = 0.001;

/**
 * Epsilon for CE_i sanitization before multiplicative aggregation.
 * Prevents CE_i = 0 (no contribution / floor issues) and CE_i = 1 (product collapse).
 */
const CE_I_SANITIZE_EPSILON = 0.01;

/**
 * Discrete CE_i levels used in multiplicative aggregation (ceiling buckets).
 * Never includes 1.0 — max is 0.9 (CEScaleLevel5Label).
 *
 * @var array<int, float>
 */
const CE_I_AGGREGATION_LEVELS = [
    1 => 0.1,
    2 => 0.3,
    3 => 0.5,
    4 => 0.7,
    5 => 0.9,
];

/** CE above this fraction may require evidence / justification (default 70%). */
const CE_SCALE_HIGH_CE_DEFAULT = 0.70;

/** Months without CE update before flagged stale. */
const CE_SCALE_STALE_MONTHS_DEFAULT = 12;

/** Assessment basis values (stored in ce_source_l / ce_source_i when supported). */
const CE_BASIS_TESTED = 'tested';
const CE_BASIS_SELF = 'self_assessed';
const CE_BASIS_ASSUMED = 'assumed';

/**
 * @return array<int, array{label: string, percent: float, range_min: float, range_max: float, exclusive_min: bool}>
 */
function ce_scale_default_definitions(): array
{
    return [
        1 => [
            'label' => 'Ineffective',
            'percent' => 0.05,
            'range_min' => 0.0,
            'range_max' => 0.10,
            'exclusive_min' => false,
        ],
        2 => [
            'label' => 'Very Low',
            'percent' => 0.20,
            'range_min' => 0.10,
            'range_max' => 0.30,
            'exclusive_min' => true,
        ],
        3 => [
            'label' => 'Partial',
            'percent' => 0.40,
            'range_min' => 0.30,
            'range_max' => 0.50,
            'exclusive_min' => true,
        ],
        4 => [
            'label' => 'Largely Effective',
            'percent' => 0.60,
            'range_min' => 0.50,
            'range_max' => 0.70,
            'exclusive_min' => true,
        ],
        5 => [
            'label' => 'Highly Effective',
            'percent' => 0.85,
            'range_min' => 0.70,
            'range_max' => 1.0,
            'exclusive_min' => true,
        ],
    ];
}

/**
 * @return array<int, array{label: string, percent: float}>
 */
function ce_scale_get_definitions(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $defaults = ce_scale_default_definitions();
    if (function_exists('get_setting')) {
        $raw = get_setting('ce_scale_json');
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $merged = [];
                foreach ($defaults as $level => $def) {
                    $row = $decoded[(string) $level] ?? $decoded[$level] ?? null;
                    if (is_array($row)) {
                        $merged[$level] = [
                            'label' => (string) ($row['label'] ?? $def['label']),
                            'percent' => max(0.0, min(1.0, (float) ($row['percent'] ?? $def['percent']))),
                            'range_min' => isset($row['range_min']) ? (float) $row['range_min'] : $def['range_min'],
                            'range_max' => isset($row['range_max']) ? (float) $row['range_max'] : $def['range_max'],
                            'exclusive_min' => isset($row['exclusive_min']) ? (bool) $row['exclusive_min'] : $def['exclusive_min'],
                        ];
                    } else {
                        $merged[$level] = $def;
                    }
                }
                $cached = $merged;

                return $cached;
            }
        }
    }

    $cached = $defaults;

    return $cached;
}

function ce_scale_percent_from_level(int $level): ?float
{
    $defs = ce_scale_get_definitions();
    if (!isset($defs[$level])) {
        return null;
    }

    return (float) $defs[$level]['percent'];
}

function ce_scale_label_from_level(int $level): string
{
    global $lang;
    $key = 'CEScaleLevel' . $level . 'Label';
    if (!empty($lang[$key])) {
        return (string) $lang[$key];
    }
    $defs = ce_scale_get_definitions();

    return (string) ($defs[$level]['label'] ?? '');
}

/**
 * Map stored percent to qualitative level using defined range bands.
 */
function ce_scale_level_from_percent(float $percent): int
{
    $percent = max(0.0, min(1.0, $percent));
    $defs = ce_scale_get_definitions();
    ksort($defs);

    foreach ($defs as $level => $def) {
        $min = (float) ($def['range_min'] ?? 0.0);
        $max = (float) ($def['range_max'] ?? 1.0);
        $exclusive = !empty($def['exclusive_min']);
        $above_min = $exclusive ? ($percent > $min + CE_SCALE_DEVIATION_EPSILON) : ($percent >= $min - CE_SCALE_DEVIATION_EPSILON);
        $below_max = $percent <= $max + CE_SCALE_DEVIATION_EPSILON;
        if ($above_min && $below_max) {
            return (int) $level;
        }
    }

    return 5;
}

/**
 * @return array{min: float, max: float, exclusive_min: bool}|null
 */
function ce_scale_get_level_range(int $level): ?array
{
    $defs = ce_scale_get_definitions();
    if (!isset($defs[$level])) {
        return null;
    }
    $def = $defs[$level];

    return [
        'min' => (float) ($def['range_min'] ?? 0.0),
        'max' => (float) ($def['range_max'] ?? 1.0),
        'exclusive_min' => !empty($def['exclusive_min']),
    ];
}

function ce_scale_percent_in_level_range(float $percent, int $level): bool
{
    $range = ce_scale_get_level_range($level);
    if ($range === null) {
        return false;
    }
    $percent = max(0.0, min(1.0, $percent));
    $above_min = $range['exclusive_min']
        ? ($percent > $range['min'] + CE_SCALE_DEVIATION_EPSILON)
        : ($percent >= $range['min'] - CE_SCALE_DEVIATION_EPSILON);

    return $above_min && $percent <= $range['max'] + CE_SCALE_DEVIATION_EPSILON;
}

function ce_scale_high_ce_threshold(): float
{
    if (function_exists('get_setting')) {
        $v = get_setting('ce_high_justification_threshold');
        if ($v !== null && $v !== '' && is_numeric($v)) {
            $f = (float) $v;
            if ($f > 1.0) {
                $f /= 100.0;
            }

            return max(0.0, min(1.0, $f));
        }
    }

    return CE_SCALE_HIGH_CE_DEFAULT;
}

function ce_scale_stale_months(): int
{
    if (function_exists('get_setting')) {
        $v = get_setting('ce_stale_months');
        if ($v !== null && $v !== '' && is_numeric($v)) {
            return max(1, (int) $v);
        }
    }

    return CE_SCALE_STALE_MONTHS_DEFAULT;
}

/**
 * @param string|null $updated_at DB datetime
 */
function ce_scale_is_stale(?string $updated_at, ?int $months = null): bool
{
    if ($updated_at === null || trim($updated_at) === '' || $updated_at === '0000-00-00 00:00:00') {
        return true;
    }
    $months = $months ?? ce_scale_stale_months();
    $ts = strtotime($updated_at);
    if ($ts === false) {
        return true;
    }
    $cutoff = strtotime('-' . $months . ' months');

    return $ts < $cutoff;
}

function ce_scale_guidance_text(): string
{
    global $lang;
    if (!empty($lang['CEScaleGuidance'])) {
        return (string) $lang['CEScaleGuidance'];
    }

    return "0–10% → Not implemented or ineffective\n"
        . "10–30% → Weak / inconsistent\n"
        . "30–50% → Partially implemented\n"
        . "50–70% → Mostly effective\n"
        . ">70% → Strong and reliable";
}

function ce_scale_format_combined_display(float $ce_l, float $ce_i, ?int $level_l = null, ?int $level_i = null): string
{
    global $lang;
    $avg = ($ce_l + $ce_i) / 2.0;
    $avg_pct = number_format($avg * 100.0, 1);
    $avg_label = ce_scale_label_from_level(ce_scale_level_from_percent($avg));
    $l_pct = number_format($ce_l * 100.0, 1);
    $i_pct = number_format($ce_i * 100.0, 1);

    $dual = sprintf(
        $lang['CEScaleCombinedFormat'] ?? 'CE: %1$s%% (L: %2$s%% | I: %3$s%%)',
        $avg_pct,
        $l_pct,
        $i_pct
    );

    return $dual . ' (' . $avg_label . ')';
}

/**
 * Parse Excel / import / free-text CE value to percent + level.
 *
 * @return array{percent: float, level: int|null, error?: string}
 */
function ce_scale_parse_input($value): array
{
    if ($value === null || $value === '') {
        return ['percent' => 0.0, 'level' => null];
    }

    if (is_numeric($value)) {
        $num = (float) $value;
        if ($num > 1.0 && $num <= 100.0) {
            $num /= 100.0;
        }
        $percent = max(0.0, min(1.0, $num));
        $level = ce_scale_level_from_percent($percent);

        return ['percent' => $percent, 'level' => $level];
    }

    $text = mb_strtolower(trim((string) $value), 'UTF-8');
    $defs = ce_scale_get_definitions();

    foreach ($defs as $level => $def) {
        $label = mb_strtolower((string) $def['label'], 'UTF-8');
        if ($text === $label || $text === (string) $level) {
            return [
                'percent' => (float) $def['percent'],
                'level' => (int) $level,
            ];
        }
    }

    $aliases = [
        'ineffective' => 1, 'not implemented' => 1, 'kém' => 1, 'kem' => 1,
        'very low' => 2, 'yeu' => 2, 'yếu' => 2, 'weak' => 2,
        'partial' => 3, 'partially effective' => 3, 'trung binh' => 3, 'trung bình' => 3, 'medium' => 3,
        'largely effective' => 4, 'mostly effective' => 4, 'kha' => 4, 'khá' => 4, 'fairly good' => 4,
        'highly effective' => 5, 'strong' => 5, 'tot' => 5, 'tốt' => 5, 'good' => 5, 'excellent' => 5,
    ];
    if (isset($aliases[$text])) {
        $level = (int) $aliases[$text];

        return [
            'percent' => (float) ce_scale_percent_from_level($level),
            'level' => $level,
        ];
    }

    return ['percent' => 0.0, 'level' => null, 'error' => 'unrecognized_ce_value'];
}

/**
 * Active CE dual-input mode (settings.ce_input_mode).
 */
function ce_input_mode(): string
{
    if (!function_exists('get_setting')) {
        return CE_INPUT_MODE_FLEXIBLE;
    }
    $mode = strtolower(trim((string) get_setting('ce_input_mode')));

    return in_array($mode, [CE_INPUT_MODE_FLEXIBLE, CE_INPUT_MODE_STRICT_LEVEL, CE_INPUT_MODE_STRICT_PERCENT], true)
        ? $mode
        : CE_INPUT_MODE_FLEXIBLE;
}

/**
 * Thresholds requiring justification (settings, fraction 0–1).
 *
 * @return array{low: float, high: float}
 */
function ce_scale_justification_thresholds(): array
{
    $low = 0.1;
    $high = 0.9;
    if (function_exists('get_setting')) {
        $l = get_setting('ce_justification_low');
        $h = get_setting('ce_justification_high');
        if ($l !== null && $l !== '' && is_numeric($l)) {
            $low = (float) $l;
            if ($low > 1.0) {
                $low /= 100.0;
            }
        }
        if ($h !== null && $h !== '' && is_numeric($h)) {
            $high = (float) $h;
            if ($high > 1.0) {
                $high /= 100.0;
            }
        }
    }

    return ['low' => max(0.0, min(1.0, $low)), 'high' => max(0.0, min(1.0, $high))];
}

function ce_scale_requires_justification(float $percent, bool $has_evidence = false): bool
{
    if ($has_evidence) {
        return false;
    }

    return $percent > ce_scale_high_ce_threshold() + CE_SCALE_DEVIATION_EPSILON;
}

/**
 * True when stored percent does not match canonical percent for the given level.
 */
function ce_scale_is_deviant(float $percent, int $level): bool
{
    return !ce_scale_percent_in_level_range($percent, $level);
}

/**
 * Tooltip text for a qualitative level.
 */
function ce_scale_level_tooltip(int $level): string
{
    $label = ce_scale_label_from_level($level);
    $pct = ce_scale_percent_from_level($level);
    $range = ce_scale_get_level_range($level);
    if ($pct === null || $range === null) {
        return '';
    }
    $min_p = number_format($range['min'] * 100.0, 0);
    $max_p = number_format($range['max'] * 100.0, 0);
    $mid_p = number_format($pct * 100.0, 0);

    return sprintf('Level %s (%s): %s–%s%%, midpoint %s%%', $level, $label, $min_p, $max_p, $mid_p);
}

/**
 * Reconcile one dimension — enforces percent ↔ level consistency (single source of truth).
 *
 * @param array<string, mixed> $values POST row: effectiveness_* (0–100), ce_level_*, ce_authority_l|i
 * @param string $dimension likelihood|impact
 * @return array{
 *   percent: float,
 *   level: int,
 *   source: string,
 *   was_deviant: bool,
 *   requires_justification: bool,
 *   authority: string
 * }
 */
function ce_scale_reconcile_dimension_input(array $values, string $dimension): array
{
    $is_l = ($dimension !== 'impact');
    $level_key = $is_l ? 'ce_level_l' : 'ce_level_i';
    $pct_key = $is_l ? 'effectiveness_likelihood' : 'effectiveness_impact';
    $authority_key = $is_l ? 'ce_authority_l' : 'ce_authority_i';
    $just_key = $is_l ? 'ce_justification_l' : 'ce_justification_i';

    $mode = ce_input_mode();
    $authority = strtolower(trim((string) ($values[$authority_key] ?? '')));
    if (!in_array($authority, ['percent', 'level'], true)) {
        $authority = '';
    }

    $level_raw = $values[$level_key] ?? null;
    $has_level = $level_raw !== null && $level_raw !== '';
    $level_input = $has_level ? (int) $level_raw : 0;

    $percent_frac = 0.0;
    $has_percent = false;
    if (isset($values[$pct_key]) && $values[$pct_key] !== '') {
        $parsed = ce_scale_parse_input($values[$pct_key]);
        $percent_frac = $parsed['percent'];
        $has_percent = true;
    }

    $was_deviant = false;
    if ($has_level && $has_percent && $level_input >= 1 && $level_input <= 5) {
        $was_deviant = ce_scale_is_deviant($percent_frac, $level_input);
    }

    if ($mode === CE_INPUT_MODE_STRICT_LEVEL) {
        $authority = $has_level ? 'level' : ($has_percent ? 'percent' : '');
    } elseif ($mode === CE_INPUT_MODE_STRICT_PERCENT) {
        $authority = $has_percent ? 'percent' : ($has_level ? 'level' : '');
    } else {
        if ($authority === '') {
            if ($has_level && (!$has_percent || $was_deviant)) {
                $authority = 'level';
            } elseif ($has_percent) {
                $authority = 'percent';
            }
        }
    }

    $source = CE_SOURCE_CALCULATED;
    $level = 1;
    $percent = 0.0;

    if ($authority === 'level' && $has_level && $level_input >= 1 && $level_input <= 5) {
        $level = $level_input;
        $canonical = ce_scale_percent_from_level($level);
        $percent = $canonical ?? 0.0;
        $source = CE_SOURCE_MAPPED_FROM_LEVEL;
    } elseif ($has_percent) {
        $percent = max(0.0, min(1.0, $percent_frac));
        $level = ce_scale_level_from_percent($percent);
        $source = CE_SOURCE_MANUAL_PERCENT;
    } elseif ($has_level && $level_input >= 1 && $level_input <= 5) {
        $level = $level_input;
        $percent = ce_scale_percent_from_level($level) ?? 0.0;
        $source = CE_SOURCE_MAPPED_FROM_LEVEL;
    } else {
        return [
            'percent' => 0.0,
            'level' => ce_scale_level_from_percent(0.0),
            'source' => CE_SOURCE_CALCULATED,
            'was_deviant' => false,
            'requires_justification' => false,
            'authority' => '',
            'justification' => '',
        ];
    }

    $canonical = ce_scale_percent_from_level($level);
    $level = max(1, min(5, $level));

    $justification = trim((string) ($values[$just_key] ?? ''));

    if ($authority === 'level' || ($source === CE_SOURCE_MAPPED_FROM_LEVEL && $canonical !== null)) {
        $percent = $canonical ?? $percent;
        $level = ce_scale_level_from_percent($percent);
    } else {
        $level = ce_scale_level_from_percent($percent);
    }

    return [
        'percent' => $percent,
        'level' => $level,
        'source' => $source,
        'was_deviant' => $was_deviant,
        'requires_justification' => ce_scale_requires_justification($percent),
        'authority' => $authority,
        'justification' => $justification,
    ];
}

/**
 * Row-level ce_source summary from per-dimension sources.
 */
function ce_scale_summarize_row_source(string $source_l, string $source_i): string
{
    $order = [
        CE_SOURCE_MAPPED_FROM_LEVEL => 3,
        CE_SOURCE_MANUAL_PERCENT => 2,
        CE_SOURCE_MANUAL_LEGACY => 2,
        CE_SOURCE_CALCULATED => 1,
        CE_SOURCE_MATURITY => 0,
        CE_SOURCE_INFERRED => 0,
    ];
    $best = CE_SOURCE_CALCULATED;
    $best_rank = -1;
    foreach ([$source_l, $source_i] as $s) {
        $rank = $order[$s] ?? 1;
        if ($rank > $best_rank) {
            $best_rank = $rank;
            $best = $s;
        }
    }

    return $best;
}

/**
 * Normalize one dimension from POST / API (delegates to reconcile).
 *
 * @return array{percent: float, level: int|null, source?: string, was_deviant?: bool, requires_justification?: bool, justification?: string}
 */
function ce_scale_normalize_dimension_input(array $values, string $dimension): array
{
    $r = ce_scale_reconcile_dimension_input($values, $dimension);

    return [
        'percent' => $r['percent'],
        'level' => $r['level'],
        'source' => $r['source'],
        'was_deviant' => $r['was_deviant'],
        'requires_justification' => $r['requires_justification'],
        'justification' => $r['justification'],
    ];
}

/**
 * Export format for one CE fraction.
 *
 * @param float $percent 0–1
 * @param int|null $level stored level if any
 * @param string $format percent|level|label
 */
function ce_scale_format_for_export(float $percent, ?int $level, string $format = 'percent'): string
{
    $format = strtolower($format);
    if ($format === 'level') {
        $lvl = $level ?? ce_scale_level_from_percent($percent);

        return (string) $lvl;
    }
    if ($format === 'label') {
        $lvl = $level ?? ce_scale_level_from_percent($percent);
        $label = ce_scale_label_from_level($lvl);

        return $label !== '' ? $label : (string) $lvl;
    }

    return (string) round($percent, 4);
}

/**
 * Default export format from settings.
 */
function ce_scale_export_format(): string
{
    if (!function_exists('get_setting')) {
        return 'percent';
    }
    $fmt = get_setting('ce_export_format');

    return in_array($fmt, ['percent', 'level', 'label'], true) ? $fmt : 'percent';
}

/**
 * Render view-mode cell: percent + optional qualitative label.
 */
function ce_scale_format_display(float $percent, ?int $level = null): string
{
    $pct_str = number_format($percent * 100.0, 1) . '%';
    if ($level === null || $level <= 0) {
        $level = ce_scale_level_from_percent($percent);
    }
    $label = ce_scale_label_from_level($level);
    if ($label === '') {
        return $pct_str;
    }

    return $pct_str . ' (' . $label . ')';
}

/**
 * Sanitize and ceiling-map a per-control CE_i for multiplicative aggregation.
 *
 * Steps:
 *  1. Clamp invalid/null → 0.1; finite inputs into [0, 1]
 *  2. Epsilon clamp: [ε, 1−ε] with ε = CE_I_SANITIZE_EPSILON
 *  3. Ceiling bucket onto {0.1, 0.3, 0.5, 0.7, 0.9} (never 1.0)
 *
 * Use CE_i_normalized only in CE_total = 1 − Π(1 − CE_i_normalized).
 *
 * @param mixed $ce_i Raw CE_i from user/system (fraction 0–1, or null/invalid)
 * @return array{
 *   CE_i_input: mixed,
 *   CE_i_sanitized: float,
 *   CE_i_normalized: float,
 *   CE_i_label: string
 * }
 */
function ce_sanitize_ce_i($ce_i): array
{
    $default_normalized = (float) CE_I_AGGREGATION_LEVELS[1];
    $default_label = 'CEScaleLevel1Label';

    if ($ce_i === null || $ce_i === '' || !is_numeric($ce_i)) {
        ce_sanitize_ce_i_log_extreme($ce_i, true);

        return [
            'CE_i_input' => $ce_i,
            'CE_i_sanitized' => $default_normalized,
            'CE_i_normalized' => $default_normalized,
            'CE_i_label' => $default_label,
        ];
    }

    $input = (float) $ce_i;
    if (!is_finite($input)) {
        ce_sanitize_ce_i_log_extreme($ce_i, true);

        return [
            'CE_i_input' => $ce_i,
            'CE_i_sanitized' => $default_normalized,
            'CE_i_normalized' => $default_normalized,
            'CE_i_label' => $default_label,
        ];
    }

    // Step 1 — clamp to [0, 1] then epsilon-sanitize away from 0 and 1.
    $clamped = max(0.0, min(1.0, $input));
    ce_sanitize_ce_i_log_extreme($clamped, false);

    $epsilon = CE_I_SANITIZE_EPSILON;
    $sanitized = min(max($clamped, $epsilon), 1.0 - $epsilon);

    // Step 2 — ceiling map onto discrete effectiveness scale (no standard rounding).
    [$normalized, $label] = ce_sanitize_ce_i_ceiling_bucket($sanitized);

    // Discontinuity monitoring (logging only — does not alter values).
    if (!function_exists('ce_aggregation_log_bucket_jump')) {
        require_once __DIR__ . '/ce_aggregation_safeguards.php';
    }
    ce_aggregation_log_bucket_jump($input, $normalized);

    return [
        'CE_i_input' => $input,
        'CE_i_sanitized' => $sanitized,
        'CE_i_normalized' => $normalized,
        'CE_i_label' => $label,
    ];
}

/**
 * Convenience: CE_i_normalized float for product aggregation.
 *
 * @param mixed $ce_i
 */
function ce_sanitize_ce_i_normalized($ce_i): float
{
    return (float) ce_sanitize_ce_i($ce_i)['CE_i_normalized'];
}

/**
 * Ceiling bucket: round UP to the nearest discrete CE scale level.
 *
 *  ≤ 0.1        → 0.1 / CEScaleLevel1Label
 *  0.1 < x ≤ 0.3 → 0.3 / CEScaleLevel2Label
 *  0.3 < x ≤ 0.5 → 0.5 / CEScaleLevel3Label
 *  0.5 < x ≤ 0.7 → 0.7 / CEScaleLevel4Label
 *  > 0.7         → 0.9 / CEScaleLevel5Label
 *
 * @return array{0: float, 1: string}
 */
function ce_sanitize_ce_i_ceiling_bucket(float $ce_sanitized): array
{
    if ($ce_sanitized <= 0.1) {
        return [0.1, 'CEScaleLevel1Label'];
    }
    if ($ce_sanitized <= 0.3) {
        return [0.3, 'CEScaleLevel2Label'];
    }
    if ($ce_sanitized <= 0.5) {
        return [0.5, 'CEScaleLevel3Label'];
    }
    if ($ce_sanitized <= 0.7) {
        return [0.7, 'CEScaleLevel4Label'];
    }

    return [0.9, 'CEScaleLevel5Label'];
}

/**
 * Log extreme CE_i inputs that force epsilon/floor/ceiling behavior.
 *
 * @param mixed $ce_i
 */
function ce_sanitize_ce_i_log_extreme($ce_i, bool $invalid): void
{
    if ($invalid) {
        $msg = 'CE_i sanitize: invalid/null input defaulted to 0.1 (CEScaleLevel1Label)';
    } elseif (!is_numeric($ce_i)) {
        return;
    } else {
        $v = (float) $ce_i;
        if ($v >= 0.95) {
            $msg = sprintf('CE_i sanitize: extreme high input %.4f (will map ≤ 0.9)', $v);
        } elseif ($v <= 0.05) {
            $msg = sprintf('CE_i sanitize: extreme low input %.4f (will map ≥ 0.1)', $v);
        } else {
            return;
        }
    }

    // Emit once per request at most, to the PHP error log only. Writing every
    // extreme CE_i value to the audit_log table via write_log() floods the DB
    // during bulk scoring (e.g. risk import + pending-approvals page loads) and
    // saturates the server. error_log() is buffered and far cheaper.
    static $emitted = [];
    $key = md5($msg);
    if (isset($emitted[$key])) {
        return;
    }
    $emitted[$key] = true;

    error_log('[CE_SANITIZE] ' . $msg);
}
