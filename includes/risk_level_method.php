<?php


require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Risk level determination: score, likelihood, hybrid, or matrix-based.
 *
 * Canonical level names match `risk_levels.name` (e.g. High, Medium, Low).
 * UI callers should use get_risk_level_by_method() for display labels.
 */

define('RISK_LEVEL_METHOD_SCORE', 'score');
define('RISK_LEVEL_METHOD_LIKELIHOOD', 'likelihood');
define('RISK_LEVEL_METHOD_HYBRID', 'hybrid');
define('RISK_LEVEL_METHOD_MATRIX_LIKELIHOOD', 'matrix_likelihood');
define('RISK_LEVEL_METHOD_MATRIX_IMPACT', 'matrix_impact');
define('RISK_LEVEL_METHOD_MATRIX_COMBINED', 'matrix_combined');
/** @deprecated Use RISK_LEVEL_METHOD_MATRIX_LIKELIHOOD */
define('RISK_LEVEL_METHOD_MATRIX', 'matrix');
define('RISK_LEVEL_METHOD_SETTING', 'risk_level_method');

/**
 * Valid methods for risk_level_method setting.
 *
 * @return string[]
 */
function risk_level_method_allowed_values()
{
    return [
        RISK_LEVEL_METHOD_SCORE,
        RISK_LEVEL_METHOD_LIKELIHOOD,
        RISK_LEVEL_METHOD_HYBRID,
        RISK_LEVEL_METHOD_MATRIX_LIKELIHOOD,
        RISK_LEVEL_METHOD_MATRIX_IMPACT,
        RISK_LEVEL_METHOD_MATRIX_COMBINED,
    ];
}

/**
 * Normalize and validate a risk level method value.
 *
 * @param mixed $method
 * @return string|null Valid method or null
 */
function risk_level_method_normalize($method)
{
    $method = is_string($method) ? strtolower(trim($method)) : '';

    if ($method === RISK_LEVEL_METHOD_MATRIX) {
        return RISK_LEVEL_METHOD_MATRIX_LIKELIHOOD;
    }

    return in_array($method, risk_level_method_allowed_values(), true) ? $method : null;
}

/**
 * Current risk level determination method (defaults to score).
 */
function get_risk_level_method_setting()
{
    if (isset($GLOBALS['_risk_level_method_override'])) {
        $override = risk_level_method_normalize($GLOBALS['_risk_level_method_override']);
        if ($override !== null) {
            return $override;
        }
    }

    $method = get_setting(RISK_LEVEL_METHOD_SETTING, RISK_LEVEL_METHOD_SCORE);
    $normalized = risk_level_method_normalize($method);

    return $normalized ?? RISK_LEVEL_METHOD_SCORE;
}

/**
 * Run a callback while temporarily forcing the active risk level method (admin preview).
 *
 * @template T
 * @param string|null $method
 * @param callable(): T $callback
 * @return T
 */
function with_risk_level_method_override($method, callable $callback)
{
    $previous = $GLOBALS['_risk_level_method_override'] ?? null;
    $normalized = $method !== null ? risk_level_method_normalize($method) : null;

    if ($normalized !== null) {
        $GLOBALS['_risk_level_method_override'] = $normalized;
    } else {
        unset($GLOBALS['_risk_level_method_override']);
    }

    try {
        return $callback();
    } finally {
        if ($previous !== null) {
            $GLOBALS['_risk_level_method_override'] = $previous;
        } else {
            unset($GLOBALS['_risk_level_method_override']);
        }
    }
}

/**
 * Persist risk level method and audit the change.
 *
 * @param string $method score|likelihood|hybrid|matrix
 * @return bool
 */
function update_risk_level_method($method)
{
    $method = risk_level_method_normalize($method);
    if ($method === null) {
        return false;
    }

    $old_method = get_risk_level_method_setting();
    if ($old_method === $method) {
        return true;
    }

    update_setting(RISK_LEVEL_METHOD_SETTING, $method);

    if (!function_exists('risk_matrix_invalidate_cache')) {
        $matrix_path = realpath(__DIR__ . '/risk_matrix.php');
        if ($matrix_path) {
            require_once $matrix_path;
        }
    }
    if (function_exists('risk_matrix_invalidate_cache')) {
        risk_matrix_invalidate_cache();
    }

    if (!isset($_SESSION['user'])) {
        $_SESSION['user'] = 'System User';
    }
    if (!isset($_SESSION['uid'])) {
        $_SESSION['uid'] = -1;
    }

    $risk_id = 1000;
    $message = 'Risk level determination method was changed from "' . $old_method . '" to "' . $method . '" by user "' . $_SESSION['user'] . '".';
    write_log($risk_id, $_SESSION['uid'], $message);

    return true;
}

/**
 * Default likelihood → level bands (extensible via settings later).
 *
 * Each row: min_likelihood (inclusive) => canonical risk_levels.name
 *
 * @return array<int, array{min: int, name: string}>
 */
function get_likelihood_risk_level_mapping()
{
    $mapping = [
        ['min' => 4, 'name' => 'High'],
        ['min' => 3, 'name' => 'Medium'],
        ['min' => 1, 'name' => 'Low'],
    ];

    /**
     * Future: read JSON from settings `likelihood_risk_level_mapping` and merge/override.
     * Example stored value: [{"min":4,"name":"High"},{"min":3,"name":"Medium"},{"min":1,"name":"Low"}]
     */
    if (!function_exists('get_setting')) {
        return $mapping;
    }

    $custom = get_setting('likelihood_risk_level_mapping', '', false);
    if ($custom !== '' && $custom !== false) {
        $decoded = json_decode($custom, true);
        if (is_array($decoded) && $decoded !== []) {
            $parsed = [];
            foreach ($decoded as $row) {
                if (!is_array($row) || !isset($row['min'], $row['name'])) {
                    continue;
                }
                $parsed[] = [
                    'min' => (int) $row['min'],
                    'name' => (string) $row['name'],
                ];
            }
            if ($parsed !== []) {
                usort($parsed, static function ($a, $b) {
                    return $b['min'] <=> $a['min'];
                });
                $mapping = $parsed;
            }
        }
    }

    return $mapping;
}

/**
 * Likelihood → minimum severity floor (hybrid mode only).
 *
 * Each row: exact likelihood value => canonical risk_levels.name (minimum level).
 * Likelihood does not set the final level; it only prevents a lower score-based level.
 *
 * @return array<int, array{likelihood: int, name: string}>
 */
function get_likelihood_risk_level_floor_mapping()
{
    $mapping = [
        ['likelihood' => 5, 'name' => 'High'],
        ['likelihood' => 4, 'name' => 'Medium'],
        ['likelihood' => 3, 'name' => 'Low'],
    ];

    if (!function_exists('get_setting')) {
        return $mapping;
    }

    $custom = get_setting('likelihood_risk_level_floor_mapping', '', false);
    if ($custom !== '' && $custom !== false) {
        $decoded = json_decode($custom, true);
        if (is_array($decoded) && $decoded !== []) {
            $parsed = [];
            foreach ($decoded as $row) {
                if (!is_array($row) || !isset($row['likelihood'], $row['name'])) {
                    continue;
                }
                $parsed[] = [
                    'likelihood' => (int) $row['likelihood'],
                    'name' => (string) $row['name'],
                ];
            }
            if ($parsed !== []) {
                usort($parsed, static function ($a, $b) {
                    return $b['likelihood'] <=> $a['likelihood'];
                });
                $mapping = $parsed;
            }
        }
    }

    return $mapping;
}

/**
 * Minimum severity floor from likelihood (hybrid). Null = no floor.
 *
 * @param mixed $likelihood
 * @return string|null Canonical risk_levels.name
 */
function map_likelihood_to_floor($likelihood)
{
    $likelihood = (int) round((float) $likelihood);

    foreach (get_likelihood_risk_level_floor_mapping() as $row) {
        if ($likelihood === (int) $row['likelihood']) {
            return $row['name'];
        }
    }

    return null;
}

/**
 * Return the more severe of two canonical level names.
 *
 * @param string|null $level1
 * @param string|null $level2
 * @return string
 */
function max_severity($level1, $level2)
{
    if ($level2 === null || $level2 === '') {
        return ($level1 !== null && $level1 !== '') ? $level1 : 'Insignificant';
    }

    if ($level1 === null || $level1 === '') {
        return $level2;
    }

    return severity_rank($level2) > severity_rank($level1) ? $level2 : $level1;
}

/**
 * Return the most severe canonical level from a list (layered 3D evaluation).
 *
 * @param array<int, string|null> $levels
 */
function max_severity_list(array $levels)
{
    $max = null;

    foreach ($levels as $level) {
        if ($level === null || $level === '') {
            continue;
        }

        if ($max === null) {
            $max = $level;
            continue;
        }

        if (severity_rank($level) > severity_rank($max)) {
            $max = $level;
        }
    }

    return $max ?? 'Insignificant';
}

/**
 * Layered 3D risk level: MAX(likelihood matrix, impact matrix) at the given score.
 * Score is the axis input to both matrices, not a separate risk_levels threshold layer.
 *
 * @param mixed $impact
 * @param mixed $likelihood
 * @param mixed $score
 * @return string Canonical risk_levels.name
 */
function map_risk_level_layered($impact, $likelihood, $score)
{
    return get_risk_level_layered_breakdown($impact, $likelihood, $score)['final'];
}

/**
 * Per-layer breakdown for layered (3D) evaluation (audit / preview UI).
 *
 * @param mixed $impact
 * @param mixed $likelihood
 * @param mixed $score
 * @return array{
 *   score: float,
 *   likelihood_level: string,
 *   impact_level: string,
 *   final: string,
 *   likelihood_display: string,
 *   impact_display: string,
 *   final_display: string,
 *   final_color: string,
 *   winning_layer: string
 * }
 */
function get_risk_level_layered_breakdown($impact, $likelihood, $score)
{
    if (!function_exists('map_matrix')) {
        require_once realpath(__DIR__ . '/risk_matrix.php');
    }

    $score = is_numeric($score) ? (float) $score : 0.0;

    $likelihood_level = map_matrix(RISK_MATRIX_DIMENSION_LIKELIHOOD, $likelihood, $score);
    $impact_level = map_matrix(RISK_MATRIX_DIMENSION_IMPACT, $impact, $score);
    $final = max_severity_list([$likelihood_level, $impact_level]);

    $winning_layer = severity_rank($impact_level) > severity_rank($likelihood_level)
        ? 'impact'
        : 'likelihood';

    return [
        'score' => $score,
        'likelihood_level' => $likelihood_level,
        'impact_level' => $impact_level,
        'final' => $final,
        'winning_layer' => $winning_layer,
        'likelihood_display' => resolve_risk_level_display_label($likelihood_level),
        'impact_display' => resolve_risk_level_display_label($impact_level),
        'final_display' => resolve_risk_level_display_label($final),
        'final_color' => get_risk_color_from_canonical_level($final),
    ];
}

/**
 * Cell color for a canonical risk level name (ignores active method setting).
 */
function get_risk_color_from_canonical_level(string $canonical_name)
{
    if (!function_exists('getRiskColor')) {
        require_once realpath(__DIR__ . '/risk_color_config.php');
    }

    return getRiskColor($canonical_name);
}

/**
 * Map likelihood (1–5) to canonical risk level name.
 *
 * @param mixed $likelihood
 * @return string Canonical name (High, Medium, Low, Insignificant)
 */
function map_likelihood_to_level($likelihood)
{
    $likelihood = (int) round((float) $likelihood);

    if ($likelihood < 1) {
        return 'Insignificant';
    }

    foreach (get_likelihood_risk_level_mapping() as $band) {
        if ($likelihood >= $band['min']) {
            return $band['name'];
        }
    }

    return 'Low';
}

/**
 * Map numeric risk score to canonical risk level name (score thresholds from DB).
 *
 * @param mixed $score
 * @return string
 */
function map_score_to_level($score)
{
    if ($score === '' || $score === null) {
        return '';
    }

    if (!function_exists('ce_risk_batch_level_by_score')) {
        require_once realpath(__DIR__ . '/ce_risk_data_batch.php');
    }
    if (ce_risk_batch_enabled()) {
        return ce_risk_batch_level_by_score($score);
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT name FROM `risk_levels` WHERE value<=:risk ORDER BY value DESC LIMIT 1');
    $stmt->bindParam(':risk', $score, PDO::PARAM_STR);
    $stmt->execute();
    $array = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!empty($array['name'])) {
        return $array['name'];
    }

    return 'Insignificant';
}

/**
 * Cached severity rank (risk_levels.value) per canonical level name.
 *
 * @return array<string, float>
 */
function get_risk_level_severity_rank_map()
{
    static $map = null;

    if ($map !== null) {
        return $map;
    }

    $map = ['Insignificant' => -1.0];

    if (!function_exists('get_risk_levels')) {
        return $map;
    }

    foreach (get_risk_levels() as $level) {
        $name = $level['name'] ?? '';
        if ($name !== '') {
            $map[$name] = (float) ($level['value'] ?? 0);
        }
    }

    return $map;
}

/**
 * Numeric severity rank from DB threshold ordering (higher = more severe).
 *
 * @param string $level_name Canonical risk_levels.name
 */
function severity_rank($level_name)
{
    $map = get_risk_level_severity_rank_map();

    return $map[$level_name] ?? -1.0;
}

/**
 * Hybrid: score thresholds from DB, with likelihood as a minimum severity floor only.
 *
 * @param mixed $impact
 * @param mixed $likelihood
 * @param mixed $score
 * @return string Canonical risk_levels.name
 */
function map_hybrid($impact, $likelihood, $score)
{
    unset($impact);

    $score_level = map_score_to_level($score);
    if ($score_level === '') {
        $score_level = 'Insignificant';
    }

    $floor_level = map_likelihood_to_floor($likelihood);

    return max_severity($score_level, $floor_level);
}

/**
 * Grouped matrix rules from DB (risk_matrix table).
 *
 * @return array<int, array{likelihood: int, rules: array<int, array{min_score: float, name: string}>}>
 */
function get_matrix_risk_level_rules($dimension = 'likelihood')
{
    if (!function_exists('risk_matrix_get_grouped_rules')) {
        require_once realpath(__DIR__ . '/risk_matrix.php');
    }

    return risk_matrix_get_grouped_rules($dimension);
}

/**
 * Risk level from likelihood × score matrix (canonical risk_levels.name).
 *
 * @param mixed $likelihood
 * @param mixed $score
 * @return string
 */
function map_matrix_risk_level($likelihood, $score)
{
    if (!function_exists('map_matrix')) {
        require_once realpath(__DIR__ . '/risk_matrix.php');
    }

    return map_matrix(RISK_MATRIX_DIMENSION_LIKELIHOOD, $likelihood, $score);
}

/**
 * Canonical risk level for the configured determination method.
 *
 * @param mixed $impact
 * @param mixed $likelihood
 * @param mixed $score
 * @return string
 */
function get_risk_level($impact, $likelihood, $score)
{
    switch (get_risk_level_method_setting()) {
        case RISK_LEVEL_METHOD_LIKELIHOOD:
            return map_likelihood_to_level($likelihood);
        case RISK_LEVEL_METHOD_HYBRID:
            return map_hybrid($impact, $likelihood, $score);
        case RISK_LEVEL_METHOD_MATRIX_LIKELIHOOD:
            if (!function_exists('map_matrix')) {
                require_once realpath(__DIR__ . '/risk_matrix.php');
            }

            return map_matrix(RISK_MATRIX_DIMENSION_LIKELIHOOD, $likelihood, $score);
        case RISK_LEVEL_METHOD_MATRIX_IMPACT:
            if (!function_exists('map_matrix')) {
                require_once realpath(__DIR__ . '/risk_matrix.php');
            }

            return map_matrix(RISK_MATRIX_DIMENSION_IMPACT, $impact, $score);
        case RISK_LEVEL_METHOD_MATRIX_COMBINED:
            return map_risk_level_layered($impact, $likelihood, $score);
        case RISK_LEVEL_METHOD_SCORE:
        default:
            return map_score_to_level($score);
    }
}

/**
 * @see get_risk_level()
 */
function get_risk_level_canonical_by_method($impact, $likelihood, $score)
{
    return get_risk_level($impact, $likelihood, $score);
}

/**
 * Resolve canonical level name to the same label format as get_risk_level_name().
 *
 * @param string $canonical_name
 * @return string
 */
function resolve_risk_level_display_label($canonical_name)
{
    global $lang;

    if ($canonical_name === '') {
        return '';
    }

    if ($canonical_name === 'Insignificant') {
        return $lang['Insignificant'] ?? 'Insignificant';
    }

    $display = get_risk_level_display_name($canonical_name);

    return ($display !== null && $display !== '') ? $display : $canonical_name;
}

/**
 * Risk level label for UI/API using the configured determination method.
 *
 * @param mixed $impact
 * @param mixed $likelihood
 * @param mixed $score
 * @return string Display label (matches get_risk_level_name() format)
 */
function get_risk_level_by_method($impact, $likelihood, $score)
{
    $canonical = get_risk_level_canonical_by_method($impact, $likelihood, $score);

    return resolve_risk_level_display_label($canonical);
}

/**
 * Score-only color lookup (risk_levels thresholds). Used internally for score-based mode.
 *
 * @param mixed $score
 * @return string
 */
function get_risk_color_from_score_threshold($score)
{
    if (!function_exists('ce_risk_batch_color_by_score')) {
        require_once realpath(__DIR__ . '/ce_risk_data_batch.php');
    }
    if (ce_risk_batch_enabled()) {
        return ce_risk_batch_color_by_score($score);
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM `risk_levels` WHERE value<=:value ORDER BY value DESC LIMIT 1');
    $stmt->bindParam(':value', $score, PDO::PARAM_STR, 4);
    $stmt->execute();
    $array = $stmt->fetch();
    db_close($db);

    if (!$array || empty($array['name'])) {
        return getRiskColor('insignificant');
    }

    return getRiskColor((string) $array['name']);
}

/**
 * Risk cell color for the configured determination method.
 *
 * @param mixed $impact
 * @param mixed $likelihood
 * @param mixed $score
 * @return string
 */
function get_risk_color_by_method($impact, $likelihood, $score)
{
    if (get_risk_level_method_setting() === RISK_LEVEL_METHOD_SCORE) {
        return get_risk_color_from_score_threshold($score);
    }

    return get_risk_color_from_canonical_level(get_risk_level($impact, $likelihood, $score));
}

/**
 * Metadata for one cell on the Classic Risk Formula heatmap (score + color + optional layered tooltip).
 *
 * @param mixed $impact
 * @param mixed $likelihood
 * @param mixed $score When null, uses calculate_risk_score($impact, $likelihood) when available.
 * @return array{
 *   score: float|int|string,
 *   canonical: string,
 *   display: string,
 *   color: string,
 *   title: string,
 *   method: string
 * }
 */
function get_classic_risk_formula_cell($impact, $likelihood, $score = null)
{
    $impact = is_numeric($impact) ? (int) $impact : 0;
    $likelihood = is_numeric($likelihood) ? (int) $likelihood : 0;

    if ($score === null || $score === '') {
        $score = function_exists('calculate_risk_score')
            ? calculate_risk_score($impact, $likelihood)
            : ($impact >= 1 && $likelihood >= 1 ? $impact * $likelihood : 0);
    }
    $score = is_numeric($score) ? (float) $score : 0.0;

    $method = get_risk_level_method_setting();
    $canonical = get_risk_level($impact, $likelihood, $score);
    $display = resolve_risk_level_display_label($canonical);
    $color = get_risk_color_from_canonical_level($canonical);

    $title = $display !== '' ? $display : $canonical;
    if ($method === RISK_LEVEL_METHOD_MATRIX_COMBINED && function_exists('get_risk_level_layered_breakdown')) {
        $layers = get_risk_level_layered_breakdown($impact, $likelihood, $score);
        $title = sprintf(
            'Score %s | L matrix: %s | I matrix: %s → %s',
            $score,
            $layers['likelihood_display'] ?? $layers['likelihood_level'],
            $layers['impact_display'] ?? $layers['impact_level'],
            $layers['final_display'] ?? $layers['final']
        );
    } elseif ($method === RISK_LEVEL_METHOD_MATRIX_LIKELIHOOD) {
        $title = sprintf('L %d, score %s → %s', $likelihood, $score, $display !== '' ? $display : $canonical);
    } elseif ($method === RISK_LEVEL_METHOD_MATRIX_IMPACT) {
        $title = sprintf('I %d, score %s → %s', $impact, $score, $display !== '' ? $display : $canonical);
    } else {
        $title = sprintf('I %d, L %d, score %s → %s', $impact, $likelihood, $score, $display !== '' ? $display : $canonical);
    }

    return [
        'score' => $score,
        'canonical' => $canonical,
        'display' => $display,
        'color' => $color,
        'title' => $title,
        'method' => $method,
    ];
}

/**
 * Normalize likelihood/impact from a risk row (numeric id or "[n] Label" from reporting SQL).
 *
 * @param mixed $value
 * @return int|null
 */
function coerce_risk_scoring_dimension($value)
{
    if ($value === null || $value === '') {
        return null;
    }
    if (is_numeric($value)) {
        return (int) $value;
    }
    if (is_string($value) && preg_match('/^\[(\d+)\]/', trim($value), $matches)) {
        return (int) $matches[1];
    }

    return null;
}

/**
 * Whether impact/likelihood are sufficient for the active risk-level method (not score-only).
 *
 * @param mixed $impact
 * @param mixed $likelihood
 */
function risk_level_has_valid_scoring_axes($impact, $likelihood)
{
    $impact = coerce_risk_scoring_dimension($impact);
    $likelihood = coerce_risk_scoring_dimension($likelihood);

    switch (get_risk_level_method_setting()) {
        case RISK_LEVEL_METHOD_LIKELIHOOD:
        case RISK_LEVEL_METHOD_HYBRID:
        case RISK_LEVEL_METHOD_MATRIX_LIKELIHOOD:
            return $likelihood !== null && (int) $likelihood >= 1;
        case RISK_LEVEL_METHOD_MATRIX_IMPACT:
            return $impact !== null && (int) $impact >= 1;
        case RISK_LEVEL_METHOD_MATRIX_COMBINED:
            return ($likelihood !== null && (int) $likelihood >= 1)
                || ($impact !== null && (int) $impact >= 1);
        case RISK_LEVEL_METHOD_SCORE:
        default:
            return false;
    }
}

/**
 * Prefer a primary L/I value; fall back when missing or below the 1–5 scale.
 *
 * @param mixed $primary
 * @param mixed $fallback
 * @return int|null
 */
function resolve_risk_scoring_leg_dimension($primary, $fallback)
{
    $value = coerce_risk_scoring_dimension($primary);
    if ($value !== null && $value >= 1) {
        return $value;
    }

    $fallbackValue = coerce_risk_scoring_dimension($fallback);
    if ($fallbackValue !== null && $fallbackValue >= 1) {
        return $fallbackValue;
    }

    return $value ?? $fallbackValue;
}

/**
 * Impact, likelihood, and score for a scoring leg (inherent / current / target).
 *
 * @param array|float|int|string|null $source Risk row or numeric score only
 * @param string $which inherent|current|target|residual
 * @param array<int, array<string, mixed>>|null $bulk_cache Prefetched get_risk_scores() payloads
 * @return array{0: mixed, 1: mixed, 2: mixed}
 */
function resolve_risk_level_scoring_inputs($source, string $which = 'inherent', ?array $bulk_cache = null)
{
    if (!is_array($source)) {
        return [null, null, $source];
    }

    $classicImpact = $source['CLASSIC_impact_value'] ?? $source['CLASSIC_impact'] ?? null;
    $classicLikelihood = $source['CLASSIC_likelihood_value'] ?? $source['CLASSIC_likelihood'] ?? null;

    $risk_id = (int) ($source['id'] ?? 0);
    $skip_ssot_for_denorm = empty($GLOBALS['risk_score_debug_recompute'])
        && (
            (isset($source['risk_score_current']) && $source['risk_score_current'] !== '' && $source['risk_score_current'] !== null)
            || (isset($source['risk_score_target']) && $source['risk_score_target'] !== '' && $source['risk_score_target'] !== null)
            || (isset($source['current_risk']) && $source['current_risk'] !== '' && $source['current_risk'] !== null)
            || (isset($source['residual_risk_new']) && $source['residual_risk_new'] !== '' && $source['residual_risk_new'] !== null)
        );
    if ($risk_id > 0 && !$skip_ssot_for_denorm) {
        if (!function_exists('risk_calculation_ssot_leg_scores')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $display_id = risk_normalize_to_display_id($risk_id);
        $legs = risk_calculation_ssot_leg_scores($display_id, $bulk_cache);
        $package = is_array($legs['scores'] ?? null) ? $legs['scores'] : null;

        if ($package !== null) {
            switch ($which) {
                case 'current':
                    $leg = (array) ($package['current'] ?? []);
                    return [
                        (int) ($leg['I'] ?? resolve_risk_scoring_leg_dimension($source['current_impact'] ?? null, $classicImpact)),
                        (int) ($leg['L'] ?? resolve_risk_scoring_leg_dimension($source['current_likelihood'] ?? null, $classicLikelihood)),
                        $legs['current'] ?? $source['current_risk'] ?? null,
                    ];
                case 'target':
                case 'residual':
                    $leg = (array) ($package['target'] ?? []);
                    return [
                        (int) ($leg['I'] ?? resolve_risk_scoring_leg_dimension(
                            $source['target_impact'] ?? $source['current_impact'] ?? null,
                            $classicImpact
                        )),
                        (int) ($leg['L'] ?? resolve_risk_scoring_leg_dimension(
                            $source['target_likelihood'] ?? $source['current_likelihood'] ?? null,
                            $classicLikelihood
                        )),
                        $legs['target'] ?? $source['residual_risk_new'] ?? $source['target_risk'] ?? null,
                    ];
                default:
                    $leg = (array) ($package['inherent'] ?? []);
                    return [
                        (int) ($leg['I'] ?? coerce_risk_scoring_dimension($classicImpact)),
                        (int) ($leg['L'] ?? coerce_risk_scoring_dimension($classicLikelihood)),
                        $legs['inherent'] ?? $source['calculated_risk'] ?? null,
                    ];
            }
        }
    }

    switch ($which) {
        case 'current':
            $score = (isset($source['current_risk']) && is_numeric($source['current_risk']) && (float) $source['current_risk'] > 0)
                ? $source['current_risk']
                : ($source['calculated_risk'] ?? $source['inherent_score'] ?? null);

            return [
                resolve_risk_scoring_leg_dimension($source['current_impact'] ?? null, $classicImpact),
                resolve_risk_scoring_leg_dimension($source['current_likelihood'] ?? null, $classicLikelihood),
                $score,
            ];
        case 'target':
            $score = $source['target_risk_score']
                ?? $source['target_risk']
                ?? $source['target_risk_stored']
                ?? $source['residual_risk_new']
                ?? null;

            return [
                resolve_risk_scoring_leg_dimension(
                    $source['target_impact'] ?? $source['current_impact'] ?? null,
                    $classicImpact
                ),
                resolve_risk_scoring_leg_dimension(
                    $source['target_likelihood'] ?? $source['current_likelihood'] ?? null,
                    $classicLikelihood
                ),
                $score,
            ];
        case 'residual':
            $score = $source['residual_risk']
                ?? $source['residual_score']
                ?? $source['target_risk']
                ?? $source['target_risk_stored']
                ?? $source['residual_risk_new']
                ?? null;

            return [
                resolve_risk_scoring_leg_dimension(
                    $source['target_impact'] ?? $source['current_impact'] ?? null,
                    $classicImpact
                ),
                resolve_risk_scoring_leg_dimension(
                    $source['target_likelihood'] ?? $source['current_likelihood'] ?? null,
                    $classicLikelihood
                ),
                $score,
            ];
        default:
            return [
                coerce_risk_scoring_dimension($classicImpact),
                coerce_risk_scoring_dimension($classicLikelihood),
                $source['calculated_risk'] ?? $source['inherent_score'] ?? $source['score'] ?? null,
            ];
    }
}

/**
 * Resolve inherent/current/target scores for datatable rows (aligned value + level/color).
 *
 * @param array<string, mixed> $risk
 * @param array<int, array<string, mixed>>|null $bulk_cache Prefetched get_risk_scores() payloads
 * @return array{inherent: mixed, current: mixed, target: mixed, row: array<string, mixed>}
 */
function resolve_risk_datatable_scoring_row(array $risk, ?array $bulk_cache = null): array
{
    $risk_id = (int) ($risk['id'] ?? 0);
    if ($risk_id > 0) {
        if (!function_exists('risk_calculation_apply_ssot_to_risk_row')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $ssot = risk_calculation_apply_ssot_to_risk_row($risk, $bulk_cache);
        if ($ssot['current'] !== null || $ssot['target'] !== null || $ssot['inherent'] !== null) {
            return [
                'inherent' => $ssot['inherent'] ?? $risk['calculated_risk'] ?? null,
                'current' => $ssot['current'],
                'target' => $ssot['target'],
                'row' => $risk,
            ];
        }
    }

    $inherent = $risk['calculated_risk'] ?? null;

    $current = $risk['current_risk'] ?? null;
    if ($current === null || $current === '' || (is_numeric($current) && (float) $current <= 0)) {
        if (isset($risk['scoring_method']) && (int) $risk['scoring_method'] === 1
            && !empty($risk['current_likelihood']) && !empty($risk['current_impact'])) {
            if (!function_exists('calculate_risk_score')) {
                require_once realpath(__DIR__ . '/risk_scoring.php');
            }
            $current = calculate_risk_score((int) $risk['current_impact'], (int) $risk['current_likelihood']);
        } else {
            $current = $inherent;
        }
    }

    $target = $risk['target_risk_score'] ?? $risk['target_risk'] ?? $risk['residual_risk_new'] ?? null;
    if ($target === null || $target === '' || (is_numeric($target) && (float) $target <= 0)) {
        if (isset($risk['scoring_method']) && (int) $risk['scoring_method'] === 1
            && !empty($risk['target_likelihood']) && !empty($risk['target_impact'])) {
            if (!function_exists('calculate_risk_score')) {
                require_once realpath(__DIR__ . '/risk_scoring.php');
            }
            $target = calculate_risk_score((int) $risk['target_impact'], (int) $risk['target_likelihood']);
        } else {
            $target = $current;
        }
    }

    $row = $risk;
    $row['current_risk'] = $current;
    $row['residual_risk_new'] = $target;
    $row['target_risk'] = $target;

    return [
        'inherent' => $inherent,
        'current' => $current,
        'target' => $target,
        'row' => $row,
    ];
}

/**
 * Normalize datatable scoring leg names (column id → resolve key).
 */
function normalize_risk_datatable_scoring_leg(string $which): string
{
    switch (strtolower($which)) {
        case 'current':
        case 'current_risk':
            return 'current';
        case 'residual':
        case 'residual_risk_new':
        case 'target':
        case 'target_risk':
            return 'target';
        default:
            return 'inherent';
    }
}

/**
 * Scoring leg name for get_risk_level_name_for_scoring / get_risk_color_for_scoring.
 */
function get_risk_datatable_scoring_level_leg(string $which): string
{
    return normalize_risk_datatable_scoring_leg($which);
}

/**
 * HTML cell for datatable inherent/current/target risk (level + score badge).
 *
 * @param array<string, mixed> $risk
 * @param array<string, mixed>|null $scoring Pre-resolved row from resolve_risk_datatable_scoring_row()
 */
function render_risk_datatable_scoring_cell_html(array $risk, string $which, ?array $scoring = null): string
{
    global $escaper;

    if ($scoring === null) {
        $scoring = resolve_risk_datatable_scoring_row($risk);
    }

    $leg = normalize_risk_datatable_scoring_leg($which);
    $value = $scoring[$leg] ?? null;
    if ($value === null || $value === '') {
        return '';
    }

    $level_leg = get_risk_datatable_scoring_level_leg($which);
    $levels = get_risk_levels();
    $color = get_risk_color_from_levels_for_scoring($scoring['row'], $levels, $level_leg, $value);
    $level = get_risk_level_name_from_levels_for_scoring($scoring['row'], $levels, $level_leg, $value);

    return "<div class='" . $escaper->escapeHtml($color) . "'><div class='risk-cell-holder' style='position:relative;font-size:12px;'>"
        . $escaper->escapeHtml($level) . " <span class=\"risk-color\" style=\"background-color:"
        . $escaper->escapeHtml($color) . " !important;width:30px !important;height:20px !important;font-size:12px;display:flex;align-items:center;justify-content:center;\">"
        . $escaper->escapeHtml($value) . "</span></div></div>";
}

/**
 * Plain-text filter/sort label for datatable risk score columns.
 *
 * @param array<string, mixed> $risk
 * @param array<string, mixed>|null $scoring
 */
function get_risk_datatable_scoring_filter_text(array $risk, string $which, ?array $scoring = null): string
{
    if ($scoring === null) {
        $scoring = resolve_risk_datatable_scoring_row($risk);
    }

    $leg = normalize_risk_datatable_scoring_leg($which);
    $value = $scoring[$leg] ?? null;
    if ($value === null || $value === '') {
        return '';
    }

    $level_leg = get_risk_datatable_scoring_level_leg($which);
    $level = get_risk_level_name_from_levels_for_scoring($scoring['row'], get_risk_levels(), $level_leg, $value);

    return "[{$value}] {$level}";
}

/**
 * Level label from a risk row (or score) and scoring leg.
 *
 * @param array|float|int|string|null $source
 * @param string $which
 * @return string
 */
function get_risk_level_name_for_scoring($source, string $which = 'inherent', ?array $bulk_cache = null)
{
    [$impact, $likelihood, $score] = resolve_risk_level_scoring_inputs($source, $which, $bulk_cache);

    if (function_exists('get_risk_level_name_from_levels') && function_exists('get_risk_levels')) {
        return get_risk_level_name_from_levels($score, get_risk_levels(), $impact, $likelihood);
    }

    return get_risk_level_by_method($impact, $likelihood, $score);
}

/**
 * Cell color from a risk row (or score) and scoring leg.
 *
 * @param array|float|int|string|null $source
 * @param string $which
 * @return string
 */
function get_risk_color_for_scoring($source, string $which = 'inherent', ?array $bulk_cache = null)
{
    [$impact, $likelihood, $score] = resolve_risk_level_scoring_inputs($source, $which, $bulk_cache);

    if (function_exists('get_risk_color_from_levels') && function_exists('get_risk_levels')) {
        return get_risk_color_from_levels($score, get_risk_levels(), $impact, $likelihood);
    }

    return get_risk_color_by_method($impact, $likelihood, $score);
}

/**
 * Badge HTML for admin/report risk score cells (matches delete_risks.php).
 *
 * @param mixed $value
 */
function render_risk_score_badge_html($value, string $color): string
{
    global $escaper;

    if ($value === null || $value === '') {
        return '';
    }

    $bg = $escaper->escapeHtml($color);
    $display = $escaper->escapeHtml($value);

    return "<span class='badge' style='background-color: {$bg}; color: #000; border: 1px solid #000;"
        . " display: inline-block; min-width: 4.5rem; text-align: center; font-size: 0.875rem; font-weight: 400;'>"
        . "{$display}</span>";
}

/**
 * Level label using preloaded risk_levels (batch reporting).
 *
 * @param array|float|int|string|null $source
 * @param array $levels
 * @param string $which
 * @return string
 */
function get_risk_level_name_from_levels_for_scoring($source, array $levels, string $which = 'inherent', $score_override = null)
{
    [$impact, $likelihood, $score] = resolve_risk_level_scoring_inputs($source, $which);
    if ($score_override !== null && $score_override !== '') {
        return get_risk_level_name_from_levels($score_override, $levels, null, null);
    }

    return get_risk_level_name_from_levels($score, $levels, $impact, $likelihood);
}

/**
 * Cell color using preloaded risk_levels (batch reporting).
 *
 * @param array|float|int|string|null $source
 * @param array $levels
 * @param string $which
 * @param mixed $score_override When set, use this score with L/I from $source
 * @return string
 */
function get_risk_color_from_levels_for_scoring($source, array $levels, string $which = 'inherent', $score_override = null)
{
    [$impact, $likelihood, $score] = resolve_risk_level_scoring_inputs($source, $which);
    if ($score_override !== null && $score_override !== '') {
        return get_risk_color_from_levels($score_override, $levels, null, null);
    }

    return get_risk_color_from_levels($score, $levels, $impact, $likelihood);
}

/**
 * Level/color from get_risk_scores() package (inherent|current|target).
 *
 * @param array $scores Return value of get_risk_scores()
 * @param string $bucket inherent|current|target
 * @return array{level: string, color: string}
 */
function get_risk_level_display_from_scores_package(array $scores, string $bucket)
{
    if (!isset($scores[$bucket]) || !is_array($scores[$bucket])) {
        return ['level' => '', 'color' => 'white'];
    }

    $leg = $scores[$bucket];
    $impact = $leg['I'] ?? null;
    $likelihood = $leg['L'] ?? null;
    $score = $leg['score_display'] ?? ($leg['score'] ?? 0);

    return [
        'level' => get_risk_level_by_method($impact, $likelihood, $score),
        'color' => get_risk_color_by_method($impact, $likelihood, $score),
    ];
}

/**
 * Whether the active setting uses likelihood-only bands (no score override).
 */
function risk_level_method_uses_likelihood()
{
    return get_risk_level_method_setting() === RISK_LEVEL_METHOD_LIKELIHOOD;
}

/**
 * Whether the active setting is hybrid (likelihood + score threshold override).
 */
function risk_level_method_uses_hybrid()
{
    return get_risk_level_method_setting() === RISK_LEVEL_METHOD_HYBRID;
}

/**
 * Whether the active setting uses any matrix mode.
 */
function risk_level_method_uses_any_matrix()
{
    return in_array(get_risk_level_method_setting(), [
        RISK_LEVEL_METHOD_MATRIX_LIKELIHOOD,
        RISK_LEVEL_METHOD_MATRIX_IMPACT,
        RISK_LEVEL_METHOD_MATRIX_COMBINED,
    ], true);
}

/**
 * Whether the active setting uses the likelihood × score matrix.
 */
function risk_level_method_uses_matrix()
{
    return risk_level_method_uses_any_matrix();
}

function risk_level_method_uses_matrix_likelihood()
{
    $method = get_risk_level_method_setting();

    return $method === RISK_LEVEL_METHOD_MATRIX_LIKELIHOOD
        || $method === RISK_LEVEL_METHOD_MATRIX_COMBINED;
}

function risk_level_method_uses_matrix_impact()
{
    $method = get_risk_level_method_setting();

    return $method === RISK_LEVEL_METHOD_MATRIX_IMPACT
        || $method === RISK_LEVEL_METHOD_MATRIX_COMBINED;
}

function risk_level_method_uses_matrix_combined()
{
    return get_risk_level_method_setting() === RISK_LEVEL_METHOD_MATRIX_COMBINED;
}

/** Layered 3D = combined matrix mode (score + likelihood + impact). */
function risk_level_method_uses_matrix_layered()
{
    return risk_level_method_uses_matrix_combined();
}

/**
 * Whether grouping/filtering should use score→name conversion (score-only mode).
 */
function risk_level_method_uses_score_only_grouping()
{
    return get_risk_level_method_setting() === RISK_LEVEL_METHOD_SCORE;
}

/**
 * Escape a value for use inside a single-quoted SQL string literal.
 */
function risk_level_sql_quote($value)
{
    return str_replace("'", "''", (string) $value);
}

/**
 * SQL expression for integer likelihood on risk_scoring (inherent / current / target).
 */
function sql_likelihood_expression_for_scoring(string $scoring = 'inherent', string $alias = 'scoring')
{
    $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'scoring';

    switch ($scoring) {
        case 'current':
            if (function_exists('field_exists_in_table') && field_exists_in_table('current_likelihood', 'risk_scoring')) {
                return "CAST(IFNULL(NULLIF({$alias}.current_likelihood, 0), {$alias}.CLASSIC_likelihood) AS SIGNED)";
            }
            break;
        case 'target':
        case 'residual':
            if (function_exists('field_exists_in_table') && field_exists_in_table('target_likelihood', 'risk_scoring')) {
                $classic = "{$alias}.CLASSIC_likelihood";
                $current = (function_exists('field_exists_in_table') && field_exists_in_table('current_likelihood', 'risk_scoring'))
                    ? "IFNULL(NULLIF({$alias}.current_likelihood, 0), {$classic})"
                    : $classic;

                return "CAST(IFNULL(NULLIF({$alias}.target_likelihood, 0), {$current}) AS SIGNED)";
            }
            break;
    }

    return "CAST(IFNULL(NULLIF({$alias}.CLASSIC_likelihood, 0), 0) AS SIGNED)";
}

/**
 * SQL expression for integer impact on risk_scoring (inherent / current / target).
 */
function sql_impact_expression_for_scoring(string $scoring = 'inherent', string $alias = 'scoring')
{
    $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'scoring';

    switch ($scoring) {
        case 'current':
            if (function_exists('field_exists_in_table') && field_exists_in_table('current_impact', 'risk_scoring')) {
                return "CAST(IFNULL(NULLIF({$alias}.current_impact, 0), {$alias}.CLASSIC_impact) AS SIGNED)";
            }
            break;
        case 'target':
        case 'residual':
            if (function_exists('field_exists_in_table') && field_exists_in_table('target_impact', 'risk_scoring')) {
                $classic = "{$alias}.CLASSIC_impact";
                $current = (function_exists('field_exists_in_table') && field_exists_in_table('current_impact', 'risk_scoring'))
                    ? "IFNULL(NULLIF({$alias}.current_impact, 0), {$classic})"
                    : $classic;

                return "CAST(IFNULL(NULLIF({$alias}.target_impact, 0), {$current}) AS SIGNED)";
            }
            break;
    }

    return "CAST(IFNULL(NULLIF({$alias}.CLASSIC_impact, 0), 0) AS SIGNED)";
}

/**
 * SQL expression for the numeric score column by scoring leg.
 */
function sql_score_expression_for_scoring(string $scoring = 'inherent', string $alias = 'scoring')
{
    $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'scoring';

    switch ($scoring) {
        case 'current':
            return "IF(`{$alias}`.`current_risk` > 0, `{$alias}`.`current_risk`, `{$alias}`.`calculated_risk`)";
        case 'target':
        case 'residual':
            if (function_exists('ce_target_risk_column')) {
                $col = ce_target_risk_column();
            } else {
                require_once realpath(__DIR__ . '/ce_risk_scoring.php');
                $col = ce_target_risk_column();
            }

            return "IF(`{$alias}`.`{$col}` > 0, `{$alias}`.`{$col}`, IF(`{$alias}`.`current_risk` > 0, `{$alias}`.`current_risk`, `{$alias}`.`calculated_risk`))";
        default:
            return "`{$alias}`.`calculated_risk`";
    }
}

/**
 * SQL CASE: likelihood integer → canonical risk_levels.name (from mapping defaults).
 */
function sql_case_likelihood_to_canonical_name(string $likelihood_sql)
{
    $parts = ["WHEN ({$likelihood_sql}) < 1 OR ({$likelihood_sql}) IS NULL THEN 'Insignificant'"];

    foreach (get_likelihood_risk_level_mapping() as $band) {
        $name = risk_level_sql_quote($band['name']);
        $min = (int) $band['min'];
        if ($min >= 4) {
            $parts[] = "WHEN ({$likelihood_sql}) >= {$min} THEN '{$name}'";
        } elseif ($min === 3) {
            $parts[] = "WHEN ({$likelihood_sql}) = 3 THEN '{$name}'";
        } else {
            $parts[] = "WHEN ({$likelihood_sql}) >= {$min} AND ({$likelihood_sql}) < 3 THEN '{$name}'";
        }
    }

    $parts[] = "ELSE 'Low'";

    return 'CASE ' . implode(' ', $parts) . ' END';
}

/**
 * risk_levels.value for a score using configured thresholds.
 */
function sql_score_threshold_value_expression(string $score_column_expr)
{
    return "IFNULL((SELECT value FROM `risk_levels` WHERE value <= ({$score_column_expr}) ORDER BY value DESC LIMIT 1), 0)";
}

/**
 * risk_levels.value for the likelihood band canonical name (likelihood-only mode).
 */
function sql_likelihood_threshold_value_expression(string $likelihood_column_expr)
{
    $canonical = sql_case_likelihood_to_canonical_name($likelihood_column_expr);

    return "IFNULL((SELECT value FROM `risk_levels` WHERE name = ({$canonical}) ORDER BY value DESC LIMIT 1), 0)";
}

/**
 * SQL CASE: likelihood → floor canonical name, or NULL (hybrid).
 */
function sql_case_likelihood_to_floor_canonical_name(string $likelihood_column_expr)
{
    $whens = [];

    foreach (get_likelihood_risk_level_floor_mapping() as $row) {
        $likelihood = (int) $row['likelihood'];
        $name = risk_level_sql_quote($row['name']);
        $whens[] = "WHEN ({$likelihood_column_expr}) = {$likelihood} THEN '{$name}'";
    }

    if ($whens === []) {
        return 'NULL';
    }

    return 'CASE ' . implode(' ', $whens) . ' ELSE NULL END';
}

/**
 * risk_levels.value for hybrid likelihood floor (0 when no floor applies).
 */
function sql_likelihood_floor_threshold_value_expression(string $likelihood_column_expr)
{
    $canonical = sql_case_likelihood_to_floor_canonical_name($likelihood_column_expr);

    return "IFNULL((SELECT value FROM `risk_levels` WHERE name = ({$canonical}) ORDER BY value DESC LIMIT 1), 0)";
}

/**
 * Higher of score threshold and likelihood floor values (hybrid severity).
 */
function sql_hybrid_threshold_value_expression(string $likelihood_column_expr, string $score_column_expr)
{
    $score_val = sql_score_threshold_value_expression($score_column_expr);
    $floor_val = sql_likelihood_floor_threshold_value_expression($likelihood_column_expr);

    return "GREATEST({$score_val}, {$floor_val})";
}

/**
 * Canonical risk_levels.name from hybrid score + likelihood columns.
 */
function sql_hybrid_canonical_name_expression(string $likelihood_column_expr, string $score_column_expr)
{
    $hybrid_val = sql_hybrid_threshold_value_expression($likelihood_column_expr, $score_column_expr);

    return "IFNULL((SELECT name FROM `risk_levels` WHERE value = {$hybrid_val} ORDER BY value DESC LIMIT 1), 'Insignificant')";
}

/**
 * Display label SQL for hybrid columns (uses DB thresholds + likelihood mapping).
 */
function sql_hybrid_risk_level_display_from_columns(string $score_column_expr, string $likelihood_column_expr)
{
    global $lang;

    $insignificant = risk_level_sql_quote($lang['Insignificant'] ?? 'Insignificant');
    $hybrid_val = sql_hybrid_threshold_value_expression($likelihood_column_expr, $score_column_expr);

    return "IFNULL((SELECT IF(display_name='', name, display_name) FROM `risk_levels` WHERE value = {$hybrid_val} ORDER BY value DESC LIMIT 1), '{$insignificant}')";
}

/**
 * SQL CASE: matrix canonical level from axis value + score columns.
 */
function sql_case_matrix_canonical_name(string $value_column_expr, string $score_column_expr, string $dimension = 'likelihood')
{
    $whens = [];

    foreach (get_matrix_risk_level_rules($dimension) as $band) {
        $axis_value = (int) ($band['value'] ?? $band['likelihood'] ?? 0);

        foreach ($band['rules'] as $rule) {
            $min_score = (float) $rule['min_score'];
            $name = risk_level_sql_quote($rule['name']);

            if ($min_score > 0) {
                $whens[] = "WHEN ({$value_column_expr}) = {$axis_value} AND ({$score_column_expr}) >= {$min_score} THEN '{$name}'";
            }
        }

        $fallback = end($band['rules']);
        if (is_array($fallback) && isset($fallback['name'])) {
            $fallback_name = risk_level_sql_quote($fallback['name']);
            $whens[] = "WHEN ({$value_column_expr}) = {$axis_value} THEN '{$fallback_name}'";
        }
    }

    if ($whens === []) {
        return "'Insignificant'";
    }

    return 'CASE ' . implode(' ', $whens) . " ELSE 'Insignificant' END";
}

/**
 * Higher-severity canonical name from two canonical name expressions.
 */
function sql_max_severity_canonical_from_expressions(string $canonical_expr_a, string $canonical_expr_b)
{
    $val_a = "IFNULL((SELECT value FROM `risk_levels` WHERE name = ({$canonical_expr_a}) ORDER BY value DESC LIMIT 1), 0)";
    $val_b = "IFNULL((SELECT value FROM `risk_levels` WHERE name = ({$canonical_expr_b}) ORDER BY value DESC LIMIT 1), 0)";

    return "IFNULL((SELECT name FROM `risk_levels` WHERE value = GREATEST({$val_a}, {$val_b}) ORDER BY value DESC LIMIT 1), 'Insignificant')";
}

/**
 * @param string[] $canonical_exprs
 */
function sql_max_severity_canonical_from_list(array $canonical_exprs)
{
    $canonical_exprs = array_values(array_filter($canonical_exprs, static function ($expr) {
        return $expr !== '';
    }));

    if ($canonical_exprs === []) {
        return "'Insignificant'";
    }

    $result = $canonical_exprs[0];
    $count = count($canonical_exprs);

    for ($i = 1; $i < $count; $i++) {
        $result = sql_max_severity_canonical_from_expressions($result, $canonical_exprs[$i]);
    }

    return $result;
}

/**
 * Canonical level from score thresholds only (SQL).
 */
function sql_score_canonical_name_expression(string $score_column_expr)
{
    $score_val = sql_score_threshold_value_expression($score_column_expr);

    return "IFNULL((SELECT name FROM `risk_levels` WHERE value = {$score_val} ORDER BY value DESC LIMIT 1), 'Insignificant')";
}

/**
 * Layered 3D: MAX(likelihood matrix, impact matrix) at the row score.
 */
function sql_layered_canonical_name_expression(
    string $likelihood_column_expr,
    string $impact_column_expr,
    string $score_column_expr
) {
    return sql_max_severity_canonical_from_list([
        sql_case_matrix_canonical_name($likelihood_column_expr, $score_column_expr, 'likelihood'),
        sql_case_matrix_canonical_name($impact_column_expr, $score_column_expr, 'impact'),
    ]);
}

/**
 * Canonical matrix level for the active matrix method setting.
 */
function sql_active_matrix_canonical_name_expression(
    string $likelihood_column_expr,
    string $score_column_expr,
    ?string $impact_column_expr = null
) {
    if (risk_level_method_uses_matrix_combined() && $impact_column_expr !== null) {
        return sql_layered_canonical_name_expression(
            $likelihood_column_expr,
            $impact_column_expr,
            $score_column_expr
        );
    }

    if (risk_level_method_uses_matrix_impact() && $impact_column_expr !== null) {
        return sql_case_matrix_canonical_name($impact_column_expr, $score_column_expr, 'impact');
    }

    return sql_case_matrix_canonical_name($likelihood_column_expr, $score_column_expr, 'likelihood');
}

/**
 * Display label SQL for matrix likelihood + score columns.
 */
function sql_matrix_risk_level_display_from_columns(string $score_column_expr, string $likelihood_column_expr, ?string $impact_column_expr = null)
{
    global $lang;

    $insignificant = risk_level_sql_quote($lang['Insignificant'] ?? 'Insignificant');
    $canonical = sql_active_matrix_canonical_name_expression($likelihood_column_expr, $score_column_expr, $impact_column_expr);

    return "
        CASE
            WHEN ({$canonical}) = 'Insignificant' THEN '{$insignificant}'
            ELSE IFNULL(
                (SELECT IF(display_name = '', name, display_name) FROM `risk_levels` WHERE name = ({$canonical}) LIMIT 1),
                '{$insignificant}'
            )
        END
    ";
}

/**
 * SQL WHERE: matrix canonical level matches a band name.
 */
function sql_matrix_band_where(
    string $canonical_level,
    string $likelihood_column_expr,
    string $score_column_expr,
    ?string $impact_column_expr = null
) {
    $canonical_sql = risk_level_sql_quote($canonical_level);
    $name_expr = sql_active_matrix_canonical_name_expression($likelihood_column_expr, $score_column_expr, $impact_column_expr);

    return "({$name_expr}) = '{$canonical_sql}'";
}

/**
 * SQL WHERE: hybrid canonical level matches a band name.
 */
function sql_hybrid_band_where(string $canonical_level, string $likelihood_column_expr, string $score_column_expr)
{
    $canonical_sql = risk_level_sql_quote($canonical_level);
    $name_expr = sql_hybrid_canonical_name_expression($likelihood_column_expr, $score_column_expr);

    return "({$name_expr}) = '{$canonical_sql}'";
}

/**
 * SQL WHERE fragment for a canonical risk_levels.name band (likelihood mode).
 */
function sql_likelihood_band_where(string $canonical_level, string $likelihood_sql)
{
    switch ($canonical_level) {
        case 'Very High':
            return '0=1';
        case 'High':
            return "({$likelihood_sql}) >= 4";
        case 'Medium':
            return "({$likelihood_sql}) = 3";
        case 'Low':
            return "({$likelihood_sql}) IN (1, 2)";
        case 'Insignificant':
            return "(({$likelihood_sql}) < 1 OR ({$likelihood_sql}) IS NULL)";
        default:
            return '0=1';
    }
}

/**
 * SQL CASE mapping a likelihood column to risk level display labels (pie / GROUP BY).
 *
 * @param string $column_expr Column or expression holding likelihood (e.g. `score`)
 */
function sql_case_likelihood_column_to_display_labels(string $column_expr = 'score')
{
    $high = risk_level_sql_quote(resolve_risk_level_display_label('High'));
    $medium = risk_level_sql_quote(resolve_risk_level_display_label('Medium'));
    $low = risk_level_sql_quote(resolve_risk_level_display_label('Low'));
    $insignificant = risk_level_sql_quote(resolve_risk_level_display_label('Insignificant'));

    return "
        CASE
            WHEN ({$column_expr}) >= 4 THEN '{$high}'
            WHEN ({$column_expr}) = 3 THEN '{$medium}'
            WHEN ({$column_expr}) IN (1, 2) THEN '{$low}'
            ELSE '{$insignificant}'
        END
    ";
}

/**
 * SQL expression for inherent risk level display name (dynamic reports / export).
 */
function sql_inherent_risk_level_display_expression(string $scoring_alias = 'b')
{
    global $lang;

    $scoring_alias = preg_replace('/[^a-zA-Z0-9_]/', '', $scoring_alias) ?: 'b';
    $insignificant = risk_level_sql_quote($lang['Insignificant'] ?? 'Insignificant');

    if (risk_level_method_uses_score_only_grouping()) {
        return "IFNULL((SELECT IF(display_name='', name, display_name) FROM `risk_levels` WHERE value-{$scoring_alias}.calculated_risk<=0.00001 ORDER BY value DESC LIMIT 1), '{$insignificant}')";
    }

    if (risk_level_method_uses_hybrid()) {
        $likelihood_sql = sql_likelihood_expression_for_scoring('inherent', $scoring_alias);

        return sql_hybrid_risk_level_display_from_columns("{$scoring_alias}.calculated_risk", $likelihood_sql);
    }

    if (risk_level_method_uses_any_matrix()) {
        $likelihood_sql = sql_likelihood_expression_for_scoring('inherent', $scoring_alias);
        $impact_sql = sql_impact_expression_for_scoring('inherent', $scoring_alias);

        return sql_matrix_risk_level_display_from_columns("{$scoring_alias}.calculated_risk", $likelihood_sql, $impact_sql);
    }

    $likelihood_sql = sql_likelihood_expression_for_scoring('inherent', $scoring_alias);

    return sql_case_likelihood_column_to_display_labels($likelihood_sql);
}

/**
 * SQL CASE for target-risk dashboard pie labels (likelihood mode).
 */
function sql_case_target_risk_pie_by_likelihood(string $likelihood_sql)
{
    return "
        CASE
            WHEN ({$likelihood_sql}) < 1 OR ({$likelihood_sql}) IS NULL THEN 'No Risk'
            WHEN ({$likelihood_sql}) = 1 THEN 'Low Risk'
            WHEN ({$likelihood_sql}) = 2 THEN 'Medium Risk'
            WHEN ({$likelihood_sql}) = 3 THEN 'High Risk'
            WHEN ({$likelihood_sql}) >= 4 THEN 'Critical Risk'
        END
    ";
}

/**
 * SQL CASE for target-risk dashboard pie bucket labels.
 *
 * @param string $ce_target_col Column on risk_scoring for stored target score
 */
function sql_target_risk_pie_name_case(string $ce_target_col)
{
    $target_likelihood_sql = sql_likelihood_expression_for_scoring('target', 'rs');
    $target_score_sql = sql_score_expression_for_scoring('target', 'rs');

    if (risk_level_method_uses_likelihood()) {
        return sql_case_target_risk_pie_by_likelihood($target_likelihood_sql);
    }

    if (risk_level_method_uses_hybrid()) {
        $hybrid_canonical = sql_hybrid_canonical_name_expression($target_likelihood_sql, $target_score_sql);

        return "
            CASE
                WHEN ({$hybrid_canonical}) = 'Insignificant' THEN 'No Risk'
                WHEN ({$hybrid_canonical}) = 'Low' THEN 'Low Risk'
                WHEN ({$hybrid_canonical}) = 'Medium' THEN 'Medium Risk'
                WHEN ({$hybrid_canonical}) = 'High' THEN 'High Risk'
                ELSE 'Critical Risk'
            END
        ";
    }

    if (risk_level_method_uses_any_matrix()) {
        $target_impact_sql = sql_impact_expression_for_scoring('target', 'rs');
        $matrix_canonical = sql_active_matrix_canonical_name_expression($target_likelihood_sql, $target_score_sql, $target_impact_sql);

        return "
            CASE
                WHEN ({$matrix_canonical}) = 'Insignificant' THEN 'No Risk'
                WHEN ({$matrix_canonical}) = 'Low' THEN 'Low Risk'
                WHEN ({$matrix_canonical}) = 'Medium' THEN 'Medium Risk'
                WHEN ({$matrix_canonical}) = 'High' THEN 'High Risk'
                ELSE 'Critical Risk'
            END
        ";
    }

    return "
        CASE
            WHEN rs.`{$ce_target_col}` IS NULL OR rs.`{$ce_target_col}` = 0 THEN 'No Risk'
            WHEN rs.`{$ce_target_col}` <= 5 THEN 'Low Risk'
            WHEN rs.`{$ce_target_col}` <= 10 THEN 'Medium Risk'
            WHEN rs.`{$ce_target_col}` <= 15 THEN 'High Risk'
            WHEN rs.`{$ce_target_col}` > 15 THEN 'Critical Risk'
        END
    ";
}

/**
 * Whether a risk row is excluded by graphical report severity checkboxes.
 *
 * @param mixed $score
 * @param mixed $likelihood
 * @param array $risk_severity POSTed severity flags (very_high, high, …)
 * @param array $risk_levels Rows from get_risk_levels() ordered by value ASC
 * @param mixed $impact Optional impact (required for layered / impact matrix modes)
 */
function risk_row_excluded_by_severity_checkbox($score, $likelihood, array $risk_severity, array $risk_levels, $impact = null)
{
    $method = get_risk_level_method_setting();

    if ($method === RISK_LEVEL_METHOD_LIKELIHOOD
        || $method === RISK_LEVEL_METHOD_HYBRID
        || risk_level_method_uses_any_matrix()) {
        $impact_for_level = (risk_level_method_uses_matrix_layered() || $method === RISK_LEVEL_METHOD_MATRIX_IMPACT)
            ? $impact
            : null;
        $canonical = get_risk_level($impact_for_level, $likelihood, $score);
        $checkbox_key = [
            'Very High' => 'very_high',
            'High' => 'high',
            'Medium' => 'medium',
            'Low' => 'low',
            'Insignificant' => 'insignificant',
        ][$canonical] ?? null;

        if ($checkbox_key === null) {
            return false;
        }

        return !isset($risk_severity[$checkbox_key]);
    }

    $low = $risk_levels[0]['value'];
    $medium = $risk_levels[1]['value'];
    $high = $risk_levels[2]['value'];
    $very_high = $risk_levels[3]['value'];

    if (!isset($risk_severity['very_high']) && $score >= $very_high) {
        return true;
    }
    if (!isset($risk_severity['high']) && $score < $very_high && $score >= $high) {
        return true;
    }
    if (!isset($risk_severity['medium']) && $score < $high && $score >= $medium) {
        return true;
    }
    if (!isset($risk_severity['low']) && $score < $medium && $score >= $low) {
        return true;
    }
    if (!isset($risk_severity['insignificant']) && $score < $low) {
        return true;
    }

    return false;
}

/**
 * Count open risks in a canonical level band (likelihood mode).
 */
function get_risk_count_of_risk_level_by_likelihood($risk_level, $scoring = 'inherent', $owner_id = null)
{
    $db = db_open();

    $likelihood_sql = sql_likelihood_expression_for_scoring($scoring, 'scoring');
    $band_where = sql_likelihood_band_where($risk_level, $likelihood_sql);

    $separation_query_where = '';
    $separation_query_from = '';

    if (team_separation_extra()) {
        require_once realpath(__DIR__ . '/../extras/separation/index.php');
        $separation_query_where = ' AND ' . get_user_teams_query('rsk');
        $separation_query_from = "
            LEFT JOIN `risk_to_team` rtt ON `rsk`.`id` = `rtt`.`risk_id`
            LEFT JOIN `risk_to_additional_stakeholder` rtas ON `rsk`.`id` = `rtas`.`risk_id`
        ";
    }

    $owner_filter_sql = '';
    if ($owner_id !== null && is_numeric($owner_id) && (int) $owner_id > 0) {
        // "My" reports show only risks owned by this user.
        $owner_filter_sql = ' AND rsk.owner = ' . (int) $owner_id;
        $separation_query_where = '';
        $separation_query_from = '';
    }

    $sql = "
        SELECT
            COUNT(distinct `rsk`.`id`)
        FROM
            `risk_scoring` scoring
            LEFT JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
            {$separation_query_from}
        WHERE
            `rsk`.`status` != 'Closed'
            {$separation_query_where}
            {$owner_filter_sql}
            AND {$band_where}
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute();
    $count = $stmt->fetchColumn();
    db_close($db);

    return $count;
}

/**
 * Count open risks in a canonical level band (matrix mode).
 */
function get_risk_count_of_risk_level_by_matrix($risk_level, $scoring = 'inherent', $owner_id = null)
{
    $db = db_open();

    $likelihood_sql = sql_likelihood_expression_for_scoring($scoring, 'scoring');
    $impact_sql = sql_impact_expression_for_scoring($scoring, 'scoring');
    $score_sql = sql_score_expression_for_scoring($scoring, 'scoring');
    $band_where = sql_matrix_band_where($risk_level, $likelihood_sql, $score_sql, $impact_sql);

    $separation_query_where = '';
    $separation_query_from = '';

    if (team_separation_extra()) {
        require_once realpath(__DIR__ . '/../extras/separation/index.php');
        $separation_query_where = ' AND ' . get_user_teams_query('rsk');
        $separation_query_from = "
            LEFT JOIN `risk_to_team` rtt ON `rsk`.`id` = `rtt`.`risk_id`
            LEFT JOIN `risk_to_additional_stakeholder` rtas ON `rsk`.`id` = `rtas`.`risk_id`
        ";
    }

    $owner_filter_sql = '';
    if ($owner_id !== null && is_numeric($owner_id) && (int) $owner_id > 0) {
        // "My" reports show only risks owned by this user.
        $owner_filter_sql = ' AND rsk.owner = ' . (int) $owner_id;
        $separation_query_where = '';
        $separation_query_from = '';
    }

    $sql = "
        SELECT
            COUNT(distinct `rsk`.`id`)
        FROM
            `risk_scoring` scoring
            LEFT JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
            {$separation_query_from}
        WHERE
            `rsk`.`status` != 'Closed'
            {$separation_query_where}
            {$owner_filter_sql}
            AND {$band_where}
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute();
    $count = $stmt->fetchColumn();
    db_close($db);

    return $count;
}

/**
 * Count open risks in a canonical level band (hybrid mode).
 */
function get_risk_count_of_risk_level_by_hybrid($risk_level, $scoring = 'inherent', $owner_id = null)
{
    $db = db_open();

    $likelihood_sql = sql_likelihood_expression_for_scoring($scoring, 'scoring');
    $score_sql = sql_score_expression_for_scoring($scoring, 'scoring');
    $band_where = sql_hybrid_band_where($risk_level, $likelihood_sql, $score_sql);

    $separation_query_where = '';
    $separation_query_from = '';

    if (team_separation_extra()) {
        require_once realpath(__DIR__ . '/../extras/separation/index.php');
        $separation_query_where = ' AND ' . get_user_teams_query('rsk');
        $separation_query_from = "
            LEFT JOIN `risk_to_team` rtt ON `rsk`.`id` = `rtt`.`risk_id`
            LEFT JOIN `risk_to_additional_stakeholder` rtas ON `rsk`.`id` = `rtas`.`risk_id`
        ";
    }

    $owner_filter_sql = '';
    if ($owner_id !== null && is_numeric($owner_id) && (int) $owner_id > 0) {
        // "My" reports show only risks owned by this user.
        $owner_filter_sql = ' AND rsk.owner = ' . (int) $owner_id;
        $separation_query_where = '';
        $separation_query_from = '';
    }

    $sql = "
        SELECT
            COUNT(distinct `rsk`.`id`)
        FROM
            `risk_scoring` scoring
            LEFT JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
            {$separation_query_from}
        WHERE
            `rsk`.`status` != 'Closed'
            {$separation_query_where}
            {$owner_filter_sql}
            AND {$band_where}
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute();
    $count = $stmt->fetchColumn();
    db_close($db);

    return $count;
}
