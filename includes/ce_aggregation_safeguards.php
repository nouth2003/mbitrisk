<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Multiplicative CE aggregation safeguards.
 *
 * Strict pipeline (do not reorder):
 *   Raw CE_i
 *     → sanitize (clamp)
 *     → normalize (ceiling bucket)
 *     → correlation adjust (ρ)
 *     → dampening (weight_i)
 *     → multiplicative aggregation
 *     → CE_total cap
 */

/** Default upper bound after product aggregation (overestimation control). */
const CE_TOTAL_CAP_DEFAULT = 0.95;

/** Default correlation factor ρ ∈ (0, 1] — reduces independence bias. */
const CE_CORRELATION_FACTOR_DEFAULT = 0.7;

/** Default soft dampening alpha (diminishing returns by rank). */
const CE_DAMPENING_ALPHA_DEFAULT = 0.5;

/** Log when |CE_i_normalized − CE_i_input| reaches this threshold. */
const CE_BUCKET_JUMP_THRESHOLD_DEFAULT = 0.15;

/**
 * Resolve safeguard configuration (defaults ← env ← settings ← overrides).
 *
 * @param array<string, mixed> $overrides
 * @return array{
 *   CE_TOTAL_CAP: float,
 *   CORRELATION_FACTOR: float,
 *   DAMPENING_ALPHA: float,
 *   MAX_EFFECTIVE_CONTROLS: int|null,
 *   BUCKET_JUMP_THRESHOLD: float
 * }
 */
function ce_aggregation_safeguards_config(array $overrides = []): array
{
    $cfg = [
        'CE_TOTAL_CAP' => CE_TOTAL_CAP_DEFAULT,
        'CORRELATION_FACTOR' => CE_CORRELATION_FACTOR_DEFAULT,
        'DAMPENING_ALPHA' => CE_DAMPENING_ALPHA_DEFAULT,
        'MAX_EFFECTIVE_CONTROLS' => null,
        'BUCKET_JUMP_THRESHOLD' => CE_BUCKET_JUMP_THRESHOLD_DEFAULT,
    ];

    $env_map = [
        'CE_TOTAL_CAP' => 'CE_TOTAL_CAP',
        'CORRELATION_FACTOR' => 'CE_CORRELATION_FACTOR',
        'DAMPENING_ALPHA' => 'CE_DAMPENING_ALPHA',
        'MAX_EFFECTIVE_CONTROLS' => 'CE_MAX_EFFECTIVE_CONTROLS',
        'BUCKET_JUMP_THRESHOLD' => 'CE_BUCKET_JUMP_THRESHOLD',
    ];
    foreach ($env_map as $key => $env_name) {
        $env = getenv($env_name);
        if ($env !== false && $env !== '') {
            if ($key === 'MAX_EFFECTIVE_CONTROLS') {
                $cfg[$key] = (strtolower((string) $env) === 'null' || $env === '')
                    ? null
                    : max(1, (int) $env);
            } else {
                $cfg[$key] = (float) $env;
            }
        }
    }

    if (function_exists('get_setting')) {
        $settings_map = [
            'CE_TOTAL_CAP' => 'ce_total_cap',
            'CORRELATION_FACTOR' => 'ce_correlation_factor',
            'DAMPENING_ALPHA' => 'ce_dampening_alpha',
            'MAX_EFFECTIVE_CONTROLS' => 'ce_max_effective_controls',
            'BUCKET_JUMP_THRESHOLD' => 'ce_bucket_jump_threshold',
        ];
        foreach ($settings_map as $key => $setting) {
            $v = get_setting($setting);
            if ($v === null || $v === '' || $v === false) {
                continue;
            }
            if ($key === 'MAX_EFFECTIVE_CONTROLS') {
                if (strtolower((string) $v) === 'null') {
                    $cfg[$key] = null;
                } else {
                    $cfg[$key] = max(1, (int) $v);
                }
            } else {
                $cfg[$key] = (float) $v;
            }
        }
    }

    foreach ($overrides as $key => $value) {
        if (!array_key_exists($key, $cfg)) {
            continue;
        }
        if ($key === 'MAX_EFFECTIVE_CONTROLS') {
            $cfg[$key] = ($value === null || $value === '')
                ? null
                : max(1, (int) $value);
        } else {
            $cfg[$key] = (float) $value;
        }
    }

    $cfg['CE_TOTAL_CAP'] = max(0.0, min(1.0, (float) $cfg['CE_TOTAL_CAP']));
    $rho = (float) $cfg['CORRELATION_FACTOR'];
    // ρ ∈ (0, 1] — never allow 0 (would nullify all CE).
    $cfg['CORRELATION_FACTOR'] = max(1e-9, min(1.0, $rho));
    $cfg['DAMPENING_ALPHA'] = max(0.0, (float) $cfg['DAMPENING_ALPHA']);
    $cfg['BUCKET_JUMP_THRESHOLD'] = max(0.0, (float) $cfg['BUCKET_JUMP_THRESHOLD']);

    return $cfg;
}

/**
 * Log ceiling-bucket discontinuity when |normalized − input| ≥ threshold.
 *
 * @param mixed $ce_i_input
 */
function ce_aggregation_log_bucket_jump($ce_i_input, float $ce_i_normalized, float $threshold = CE_BUCKET_JUMP_THRESHOLD_DEFAULT): bool
{
    if (!is_numeric($ce_i_input)) {
        return false;
    }
    $input = (float) $ce_i_input;
    if (!is_finite($input)) {
        return false;
    }
    $delta = $ce_i_normalized - $input;
    if (abs($delta) < $threshold) {
        return false;
    }

    $details = [
        'CE_i_input' => $input,
        'CE_i_normalized' => $ce_i_normalized,
        'delta' => round($delta, 6),
        'threshold' => $threshold,
    ];

    if (!function_exists('log_event')) {
        $path = realpath(__DIR__ . '/event_log.php');
        if ($path !== false) {
            require_once $path;
        }
    }
    if (function_exists('log_event')) {
        log_event('CE_BUCKET_JUMP', $details);
    } elseif (function_exists('write_log')) {
        $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
        write_log(
            1,
            $uid,
            sprintf(
                'CE_BUCKET_JUMP input=%.4f normalized=%.4f delta=%.4f',
                $input,
                $ce_i_normalized,
                $delta
            ),
            'risk'
        );
    } else {
        error_log('[CE_BUCKET_JUMP] ' . json_encode($details));
    }

    return true;
}

/**
 * Soft dampening weight for rank index i (1-based), sorted descending.
 * weight_i = 1 / (1 + alpha × (i − 1))
 */
function ce_aggregation_dampening_weight(int $rank_index_1based, float $alpha): float
{
    if ($rank_index_1based < 1) {
        $rank_index_1based = 1;
    }
    $alpha = max(0.0, $alpha);

    return 1.0 / (1.0 + $alpha * (float) ($rank_index_1based - 1));
}

/**
 * Apply soft dampening: CE_eff = 1 − (1 − CE)^weight
 */
function ce_aggregation_apply_dampening(float $ce, float $weight): float
{
    $ce = max(0.0, min(1.0, $ce));
    $weight = max(0.0, $weight);
    if ($weight >= 1.0 - 1e-12) {
        return $ce;
    }
    if ($weight <= 1e-12) {
        return 0.0;
    }

    return max(0.0, min(1.0, 1.0 - ((1.0 - $ce) ** $weight)));
}

/**
 * Aggregate already-normalized CE_i values with correlation, dampening, and cap.
 *
 * Expected entry keys (per control):
 *   - CE_i_normalized (required)
 *   - CE_i_input (optional — for bucket-jump logging)
 *   - control_id (optional)
 *
 * @param array<int, array<string, mixed>|float> $entries
 * @param array<string, mixed> $options Config overrides (+ skip_bucket_jump_log)
 * @return array{
 *   CE_total: float,
 *   CE_total_raw: float,
 *   CE_total_capped: float,
 *   applied_controls_count: int,
 *   correlation_factor: float,
 *   dampening_applied: bool,
 *   CE_TOTAL_CAP: float,
 *   DAMPENING_ALPHA: float,
 *   MAX_EFFECTIVE_CONTROLS: int|null,
 *   effective_fractions: array<int, float>,
 *   details: array<int, array<string, mixed>>
 * }
 */
function ce_aggregate_product_safeguarded(array $entries, array $options = []): array
{
    $skip_jump_log = !empty($options['skip_bucket_jump_log']);
    unset($options['skip_bucket_jump_log']);
    $cfg = ce_aggregation_safeguards_config($options);

    $normalized = [];
    foreach ($entries as $idx => $entry) {
        if (is_numeric($entry)) {
            $input = (float) $entry;
            $norm = $input;
            if (function_exists('ce_sanitize_ce_i')) {
                $mapped = ce_sanitize_ce_i($entry);
                $input = is_numeric($mapped['CE_i_input']) ? (float) $mapped['CE_i_input'] : $input;
                $norm = (float) $mapped['CE_i_normalized'];
            }
            $normalized[] = [
                'control_id' => (int) $idx + 1,
                'CE_i_input' => $input,
                'CE_i_normalized' => $norm,
            ];
            continue;
        }
        if (!is_array($entry)) {
            continue;
        }
        if (!isset($entry['CE_i_normalized']) && !isset($entry['normalized']) && !isset($entry['ce'])) {
            continue;
        }
        $norm = (float) ($entry['CE_i_normalized'] ?? $entry['normalized'] ?? $entry['ce']);
        $norm = max(0.0, min(0.9, $norm));
        $input = $entry['CE_i_input'] ?? $entry['input'] ?? $norm;
        $normalized[] = [
            'control_id' => (int) ($entry['control_id'] ?? ($idx + 1)),
            'CE_i_input' => $input,
            'CE_i_normalized' => $norm,
            'meta' => $entry,
        ];
    }

    if ($normalized === []) {
        return [
            'CE_total' => 0.0,
            'CE_total_raw' => 0.0,
            'CE_total_capped' => 0.0,
            'applied_controls_count' => 0,
            'correlation_factor' => (float) $cfg['CORRELATION_FACTOR'],
            'dampening_applied' => false,
            'CE_TOTAL_CAP' => (float) $cfg['CE_TOTAL_CAP'],
            'DAMPENING_ALPHA' => (float) $cfg['DAMPENING_ALPHA'],
            'MAX_EFFECTIVE_CONTROLS' => $cfg['MAX_EFFECTIVE_CONTROLS'],
            'effective_fractions' => [],
            'details' => [],
        ];
    }

    $rho = (float) $cfg['CORRELATION_FACTOR'];
    $alpha = (float) $cfg['DAMPENING_ALPHA'];
    $jump_threshold = (float) $cfg['BUCKET_JUMP_THRESHOLD'];

    // Step: correlation adjust — adjusted_CE_i = ρ × CE_i_normalized
    $working = [];
    foreach ($normalized as $row) {
        if (!$skip_jump_log) {
            ce_aggregation_log_bucket_jump($row['CE_i_input'], (float) $row['CE_i_normalized'], $jump_threshold);
        }
        $adjusted = max(0.0, min(1.0, $rho * (float) $row['CE_i_normalized']));
        $working[] = [
            'control_id' => (int) $row['control_id'],
            'CE_i_input' => $row['CE_i_input'],
            'CE_i_normalized' => (float) $row['CE_i_normalized'],
            'CE_i_adjusted' => $adjusted,
            'meta' => $row['meta'] ?? null,
        ];
    }

    // Sort descending by adjusted CE for dampening rank (stable by control_id).
    usort($working, static function (array $a, array $b): int {
        $cmp = ($b['CE_i_adjusted'] <=> $a['CE_i_adjusted']);
        if ($cmp !== 0) {
            return $cmp;
        }

        return ((int) $a['control_id'] <=> (int) $b['control_id']);
    });

    // Optional hard cap: keep top-N only.
    $max_n = $cfg['MAX_EFFECTIVE_CONTROLS'];
    if ($max_n !== null && count($working) > (int) $max_n) {
        $working = array_slice($working, 0, (int) $max_n);
    }

    $dampening_applied = $alpha > 0.0 && count($working) > 1;
    $effective = [];
    $details = [];
    foreach ($working as $i => $row) {
        $rank = $i + 1;
        $weight = ce_aggregation_dampening_weight($rank, $alpha);
        $ce_eff = ce_aggregation_apply_dampening((float) $row['CE_i_adjusted'], $weight);
        $effective[] = $ce_eff;
        $details[] = [
            'control_id' => (int) $row['control_id'],
            'CE_i_input' => $row['CE_i_input'],
            'CE_i_normalized' => (float) $row['CE_i_normalized'],
            'CE_i_adjusted' => (float) $row['CE_i_adjusted'],
            'rank' => $rank,
            'weight' => round($weight, 6),
            'CE_i_effective' => $ce_eff,
        ];
    }

    // Multiplicative aggregation on effective CE.
    $product = 1.0;
    foreach ($effective as $ce_eff) {
        $product *= (1.0 - $ce_eff);
    }
    $ce_total_raw = max(0.0, min(1.0, 1.0 - $product));
    $ce_total_capped = min($ce_total_raw, (float) $cfg['CE_TOTAL_CAP']);

    return [
        'CE_total' => $ce_total_capped,
        'CE_total_raw' => $ce_total_raw,
        'CE_total_capped' => $ce_total_capped,
        'applied_controls_count' => count($effective),
        'correlation_factor' => $rho,
        'dampening_applied' => $dampening_applied,
        'CE_TOTAL_CAP' => (float) $cfg['CE_TOTAL_CAP'],
        'DAMPENING_ALPHA' => $alpha,
        'MAX_EFFECTIVE_CONTROLS' => $cfg['MAX_EFFECTIVE_CONTROLS'],
        'effective_fractions' => $effective,
        'details' => $details,
    ];
}

/**
 * Convenience: float-only product from raw CE_i inputs (full sanitize → safeguards).
 *
 * @param array<int, mixed> $raw_ce_values
 * @param array<string, mixed> $options
 */
function ce_aggregate_raw_ce_product(array $raw_ce_values, array $options = []): float
{
    if (!function_exists('ce_sanitize_ce_i')) {
        require_once __DIR__ . '/ce_scale.php';
    }
    $entries = [];
    foreach ($raw_ce_values as $i => $raw) {
        $mapped = ce_sanitize_ce_i($raw);
        $entries[] = [
            'control_id' => $i + 1,
            'CE_i_input' => $mapped['CE_i_input'],
            'CE_i_normalized' => $mapped['CE_i_normalized'],
        ];
    }
    $result = ce_aggregate_product_safeguarded($entries, $options);

    return (float) $result['CE_total'];
}
