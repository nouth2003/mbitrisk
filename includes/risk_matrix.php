<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Configurable risk matrix (risk_matrix table): likelihood or impact × score.
 */

define('RISK_MATRIX_DIMENSION_LIKELIHOOD', 'likelihood');
define('RISK_MATRIX_DIMENSION_IMPACT', 'impact');
define('RISK_MATRIX_VALUE_MIN', 1);
define('RISK_MATRIX_VALUE_MAX', 5);
/** @deprecated Use RISK_MATRIX_VALUE_MIN */
define('RISK_MATRIX_LIKELIHOOD_MIN', RISK_MATRIX_VALUE_MIN);
/** @deprecated Use RISK_MATRIX_VALUE_MAX */
define('RISK_MATRIX_LIKELIHOOD_MAX', RISK_MATRIX_VALUE_MAX);

/**
 * @return string[]
 */
function risk_matrix_allowed_dimensions()
{
    return [RISK_MATRIX_DIMENSION_LIKELIHOOD, RISK_MATRIX_DIMENSION_IMPACT];
}

function risk_matrix_normalize_dimension($dimension)
{
    $dimension = is_string($dimension) ? strtolower(trim($dimension)) : '';

    return in_array($dimension, risk_matrix_allowed_dimensions(), true)
        ? $dimension
        : RISK_MATRIX_DIMENSION_LIKELIHOOD;
}

function risk_matrix_uses_extended_schema()
{
    static $flag = null;

    if ($flag !== null) {
        return $flag;
    }

    if (!function_exists('field_exists_in_table') || !risk_matrix_table_exists()) {
        $flag = false;

        return $flag;
    }

    $flag = field_exists_in_table('dimension', 'risk_matrix')
        && (field_exists_in_table('value', 'risk_matrix') || field_exists_in_table('likelihood', 'risk_matrix'));

    return $flag;
}

/**
 * @return array<int, array{value: int, likelihood: int, rules: array<int, array{min_score: float, name: string}>}>
 */
function risk_matrix_default_rules_grouped($dimension = RISK_MATRIX_DIMENSION_LIKELIHOOD)
{
    unset($dimension);

    $bands = [
        [
            'value' => 5,
            'rules' => [
                ['min_score' => 20, 'name' => 'Very High'],
                ['min_score' => 10, 'name' => 'High'],
                ['min_score' => 0, 'name' => 'Medium'],
            ],
        ],
        [
            'value' => 4,
            'rules' => [
                ['min_score' => 20, 'name' => 'Very High'],
                ['min_score' => 12, 'name' => 'High'],
                ['min_score' => 0, 'name' => 'Medium'],
            ],
        ],
        [
            'value' => 3,
            'rules' => [
                ['min_score' => 12, 'name' => 'High'],
                ['min_score' => 6, 'name' => 'Medium'],
                ['min_score' => 0, 'name' => 'Low'],
            ],
        ],
        [
            'value' => 2,
            'rules' => [
                ['min_score' => 8, 'name' => 'Medium'],
                ['min_score' => 0, 'name' => 'Low'],
            ],
        ],
        [
            'value' => 1,
            'rules' => [
                ['min_score' => 4, 'name' => 'Medium'],
                ['min_score' => 0, 'name' => 'Low'],
            ],
        ],
    ];

    foreach ($bands as &$band) {
        $band['likelihood'] = $band['value'];
    }
    unset($band);

    return $bands;
}

function risk_matrix_invalidate_cache()
{
    $GLOBALS['_risk_matrix_grouped_cache'] = [];
    $GLOBALS['_risk_matrix_rows_cache'] = null;
}

function risk_matrix_table_exists()
{
    if (!function_exists('table_exists')) {
        return false;
    }

    return table_exists('risk_matrix');
}

/**
 * @return array<int, array<string, mixed>>
 */
function risk_matrix_fetch_all_rows()
{
    if (!risk_matrix_table_exists()) {
        return [];
    }

    if (isset($GLOBALS['_risk_matrix_rows_cache']) && is_array($GLOBALS['_risk_matrix_rows_cache'])) {
        return $GLOBALS['_risk_matrix_rows_cache'];
    }

    $db = db_open();

    if (risk_matrix_uses_extended_schema()) {
        $stmt = $db->prepare('
            SELECT id, dimension, value, min_score, risk_level, sort_order, created_at
            FROM `risk_matrix`
            ORDER BY dimension ASC, value DESC, min_score DESC, sort_order ASC, id ASC
        ');
    } else {
        $stmt = $db->prepare('
            SELECT id, likelihood AS value, min_score, risk_level, sort_order, created_at
            FROM `risk_matrix`
            ORDER BY value DESC, min_score DESC, sort_order ASC, id ASC
        ');
    }

    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as &$row) {
        if (!isset($row['dimension'])) {
            $row['dimension'] = RISK_MATRIX_DIMENSION_LIKELIHOOD;
        }
        $row['likelihood'] = (int) ($row['value'] ?? $row['likelihood'] ?? 0);
        $row['value'] = (int) ($row['value'] ?? $row['likelihood'] ?? 0);
    }
    unset($row);

    $GLOBALS['_risk_matrix_rows_cache'] = $rows;

    return $rows;
}

/**
 * Rules for one dimension value (min_score DESC).
 *
 * @param string|int $dimensionOrLikelihood dimension name, or likelihood int (legacy)
 * @param int|null   $value               row value 1–5 when first arg is dimension
 * @return array<int, array{id?: int, min_score: float, risk_level: string, sort_order?: int}>
 */
function get_matrix_rules($dimensionOrLikelihood, $value = null)
{
    if ($value === null && is_numeric($dimensionOrLikelihood) && !in_array((string) $dimensionOrLikelihood, risk_matrix_allowed_dimensions(), true)) {
        $value = (int) $dimensionOrLikelihood;
        $dimension = RISK_MATRIX_DIMENSION_LIKELIHOOD;
    } else {
        $dimension = risk_matrix_normalize_dimension($dimensionOrLikelihood);
        $value = (int) $value;
    }

    $out = [];

    foreach (risk_matrix_fetch_all_rows() as $row) {
        if (risk_matrix_normalize_dimension($row['dimension'] ?? RISK_MATRIX_DIMENSION_LIKELIHOOD) !== $dimension) {
            continue;
        }
        if ((int) $row['value'] !== $value) {
            continue;
        }
        $out[] = [
            'id' => (int) $row['id'],
            'min_score' => (float) $row['min_score'],
            'risk_level' => (string) $row['risk_level'],
            'sort_order' => (int) $row['sort_order'],
        ];
    }

    usort($out, static function ($a, $b) {
        return ((float) $b['min_score']) <=> ((float) $a['min_score']);
    });

    return $out;
}

/**
 * Pick canonical level for score using the highest matching min_score threshold.
 *
 * @param array<int, array{min_score: float, risk_level?: string, name?: string}> $rules
 */
function map_matrix_pick_level_from_rules(array $rules, float $score)
{
    $best_level = null;
    $best_min = -1.0;

    foreach ($rules as $rule) {
        if (!is_array($rule) || !isset($rule['min_score'])) {
            continue;
        }

        $min_score = (float) $rule['min_score'];
        $level = (string) ($rule['risk_level'] ?? $rule['name'] ?? '');
        if ($level === '' || $score < $min_score) {
            continue;
        }

        if ($min_score >= $best_min) {
            $best_min = $min_score;
            $best_level = $level;
        }
    }

    if ($best_level !== null) {
        return $best_level;
    }

    return $rules !== [] ? 'Low' : 'Insignificant';
}

/**
 * Map score to canonical level for a matrix dimension and axis value.
 *
 * @param string $dimension likelihood|impact
 * @param mixed  $value     1–5
 * @param mixed  $score
 */
function map_matrix($dimension, $value, $score)
{
    $dimension = risk_matrix_normalize_dimension($dimension);
    $value = (int) round((float) $value);
    $score = is_numeric($score) ? (float) $score : 0.0;

    if ($value < RISK_MATRIX_VALUE_MIN) {
        return 'Insignificant';
    }

    $rules = get_matrix_rules($dimension, $value);
    if ($rules !== []) {
        return map_matrix_pick_level_from_rules($rules, $score);
    }

    foreach (risk_matrix_get_grouped_rules($dimension) as $band) {
        $band_value = (int) ($band['value'] ?? $band['likelihood'] ?? 0);
        if ($band_value !== $value) {
            continue;
        }

        $picked = map_matrix_pick_level_from_rules($band['rules'] ?? [], $score);
        if ($picked !== 'Insignificant' || ($band['rules'] ?? []) !== []) {
            return $picked;
        }
    }

    return 'Insignificant';
}

/**
 * Grouped rules for matrix mode / SQL generation.
 *
 * @return array<int, array{value: int, likelihood: int, rules: array<int, array{min_score: float, name: string}>}>
 */
function risk_matrix_get_grouped_rules($dimension = RISK_MATRIX_DIMENSION_LIKELIHOOD)
{
    $dimension = risk_matrix_normalize_dimension($dimension);

    if (!isset($GLOBALS['_risk_matrix_grouped_cache']) || !is_array($GLOBALS['_risk_matrix_grouped_cache'])) {
        $GLOBALS['_risk_matrix_grouped_cache'] = [];
    }

    if (isset($GLOBALS['_risk_matrix_grouped_cache'][$dimension])) {
        return $GLOBALS['_risk_matrix_grouped_cache'][$dimension];
    }

    $rows = risk_matrix_fetch_all_rows();
    $has_dimension_rows = false;

    foreach ($rows as $row) {
        if (risk_matrix_normalize_dimension($row['dimension'] ?? RISK_MATRIX_DIMENSION_LIKELIHOOD) === $dimension) {
            $has_dimension_rows = true;
            break;
        }
    }

    if (!risk_matrix_table_exists() || $rows === [] || !$has_dimension_rows) {
        $grouped = risk_matrix_default_rules_grouped($dimension);
        $GLOBALS['_risk_matrix_grouped_cache'][$dimension] = $grouped;

        return $grouped;
    }

    $by_value = [];

    foreach ($rows as $row) {
        if (risk_matrix_normalize_dimension($row['dimension'] ?? RISK_MATRIX_DIMENSION_LIKELIHOOD) !== $dimension) {
            continue;
        }
        $axis_value = (int) $row['value'];
        if (!isset($by_value[$axis_value])) {
            $by_value[$axis_value] = [];
        }
        $by_value[$axis_value][] = [
            'min_score' => (float) $row['min_score'],
            'name' => (string) $row['risk_level'],
        ];
    }

    krsort($by_value, SORT_NUMERIC);

    $grouped = [];
    foreach ($by_value as $axis_value => $rules) {
        usort($rules, static function ($a, $b) {
            return $b['min_score'] <=> $a['min_score'];
        });
        $grouped[] = [
            'value' => (int) $axis_value,
            'likelihood' => (int) $axis_value,
            'rules' => $rules,
        ];
    }

    $GLOBALS['_risk_matrix_grouped_cache'][$dimension] = $grouped;

    return $grouped;
}

/**
 * @param array<int, array{min_score: mixed, risk_level: string}> $rules
 * @return array{valid: bool, errors: string[]}
 */
function validate_risk_matrix_rules_for_value($dimension, $value, array $rules)
{
    global $lang;

    $errors = [];
    $dimension = risk_matrix_normalize_dimension($dimension);
    $value = (int) $value;
    $dim_label = $dimension === RISK_MATRIX_DIMENSION_IMPACT
        ? ($lang['RiskMatrixDimensionImpact'] ?? 'Impact')
        : ($lang['RiskMatrixDimensionLikelihood'] ?? 'Likelihood');

    if ($value < RISK_MATRIX_VALUE_MIN || $value > RISK_MATRIX_VALUE_MAX) {
        $errors[] = str_replace(
            ['{dimension}', '{value}'],
            [$dim_label, (string) $value],
            $lang['RiskMatrixInvalidValue'] ?? '{dimension} value must be between 1 and 5.'
        );

        return ['valid' => false, 'errors' => $errors];
    }

    if ($rules === []) {
        $errors[] = str_replace(
            ['{dimension}', '{value}'],
            [$dim_label, (string) $value],
            $lang['RiskMatrixValueRequiresRule'] ?? '{dimension} {value} must have at least one rule.'
        );

        return ['valid' => false, 'errors' => $errors];
    }

    $valid_levels = risk_matrix_valid_risk_level_names();
    $seen_scores = [];
    $has_zero = false;

    foreach ($rules as $index => $rule) {
        if (!is_array($rule) || !isset($rule['min_score'], $rule['risk_level'])) {
            $errors[] = ($lang['RiskMatrixInvalidRuleRow'] ?? 'Invalid rule at row') . ' ' . ($index + 1);
            continue;
        }

        if (!is_numeric($rule['min_score'])) {
            $errors[] = str_replace(
                ['{dimension}', '{value}'],
                [$dim_label, (string) $value],
                $lang['RiskMatrixInvalidMinScoreForValue'] ?? '{dimension} {value}: min_score must be numeric.'
            );
            continue;
        }

        $min_score = round((float) $rule['min_score'], 4);
        $level = trim((string) $rule['risk_level']);

        if ($level === '' || !in_array($level, $valid_levels, true)) {
            $errors[] = str_replace(
                ['{dimension}', '{value}'],
                [$dim_label, (string) $value],
                $lang['RiskMatrixInvalidRiskLevelForValue'] ?? '{dimension} {value}: invalid risk level.'
            );
        }

        $score_key = (string) $min_score;
        if (isset($seen_scores[$score_key])) {
            $errors[] = str_replace(
                ['{dimension}', '{value}'],
                [$dim_label, (string) $value],
                $lang['RiskMatrixDuplicateMinScoreForValue'] ?? '{dimension} {value}: duplicate min_score.'
            );
        }
        $seen_scores[$score_key] = true;

        if (abs($min_score) < 0.00001) {
            $has_zero = true;
        }
    }

    if (!$has_zero) {
        $errors[] = str_replace(
            ['{dimension}', '{value}'],
            [$dim_label, (string) $value],
            $lang['RiskMatrixRequiresZeroRuleForValue'] ?? '{dimension} {value} must include a rule with min_score = 0.'
        );
    }

    return ['valid' => $errors === [], 'errors' => $errors];
}

/** @deprecated Use validate_risk_matrix_rules_for_value() */
function validate_risk_matrix_rules_for_likelihood($likelihood, array $rules)
{
    return validate_risk_matrix_rules_for_value(RISK_MATRIX_DIMENSION_LIKELIHOOD, $likelihood, $rules);
}

/**
 * @param array<int|string, array<int, array{min_score: mixed, risk_level: string}>>|null $rules_by_value
 * @return array{valid: bool, errors: string[]}
 */
function validate_risk_matrix_full($rules_by_value = null, $dimension = null)
{
    $errors = [];
    $dimensions = $dimension !== null
        ? [risk_matrix_normalize_dimension($dimension)]
        : risk_matrix_allowed_dimensions();

    foreach ($dimensions as $dim) {
        if ($rules_by_value === null) {
            for ($value = RISK_MATRIX_VALUE_MAX; $value >= RISK_MATRIX_VALUE_MIN; $value--) {
                $result = validate_risk_matrix_rules_for_value($dim, $value, get_matrix_rules($dim, $value));
                $errors = array_merge($errors, $result['errors']);
            }
            continue;
        }

        for ($value = RISK_MATRIX_VALUE_MAX; $value >= RISK_MATRIX_VALUE_MIN; $value--) {
            $rules = $rules_by_value[$value] ?? $rules_by_value[(string) $value] ?? [];
            $result = validate_risk_matrix_rules_for_value($dim, $value, is_array($rules) ? $rules : []);
            $errors = array_merge($errors, $result['errors']);
        }
    }

    return ['valid' => $errors === [], 'errors' => $errors];
}

/**
 * @return string[]
 */
function risk_matrix_valid_risk_level_names()
{
    $names = ['Insignificant'];

    if (function_exists('get_risk_levels')) {
        foreach (get_risk_levels() as $level) {
            if (!empty($level['name'])) {
                $names[] = (string) $level['name'];
            }
        }
    }

    return array_values(array_unique($names));
}

/**
 * Replace all rules for a dimension value.
 *
 * @param array<int, array{min_score: mixed, risk_level: string}> $rules
 */
function save_risk_matrix_rules_for_value($dimension, $value, array $rules)
{
    $dimension = risk_matrix_normalize_dimension($dimension);
    $value = (int) $value;
    $validation = validate_risk_matrix_rules_for_value($dimension, $value, $rules);

    if (!$validation['valid']) {
        return ['success' => false, 'errors' => $validation['errors']];
    }

    usort($rules, static function ($a, $b) {
        return (float) $b['min_score'] <=> (float) $a['min_score'];
    });

    $db = db_open();
    $old_rules = get_matrix_rules($dimension, $value);

    if (risk_matrix_uses_extended_schema()) {
        $delete = $db->prepare('DELETE FROM `risk_matrix` WHERE dimension = :dimension AND value = :value');
        $delete->bindParam(':dimension', $dimension, PDO::PARAM_STR);
        $delete->bindParam(':value', $value, PDO::PARAM_INT);
        $delete->execute();

        $insert = $db->prepare('
            INSERT INTO `risk_matrix` (dimension, value, min_score, risk_level, sort_order)
            VALUES (:dimension, :value, :min_score, :risk_level, :sort_order)
        ');
    } else {
        $delete = $db->prepare('DELETE FROM `risk_matrix` WHERE likelihood = :value');
        $delete->bindParam(':value', $value, PDO::PARAM_INT);
        $delete->execute();

        $insert = $db->prepare('
            INSERT INTO `risk_matrix` (likelihood, min_score, risk_level, sort_order)
            VALUES (:value, :min_score, :risk_level, :sort_order)
        ');
    }

    $sort_order = 0;
    foreach ($rules as $rule) {
        $min_score = (float) $rule['min_score'];
        $risk_level = (string) $rule['risk_level'];
        if (risk_matrix_uses_extended_schema()) {
            $insert->bindParam(':dimension', $dimension, PDO::PARAM_STR);
        }
        $insert->bindParam(':value', $value, PDO::PARAM_INT);
        $insert->bindParam(':min_score', $min_score);
        $insert->bindParam(':risk_level', $risk_level, PDO::PARAM_STR);
        $insert->bindParam(':sort_order', $sort_order, PDO::PARAM_INT);
        $insert->execute();
        $sort_order++;
    }

    db_close($db);
    risk_matrix_invalidate_cache();

    risk_matrix_audit_log(
        'update',
        'Risk matrix rules for ' . $dimension . ' ' . $value . ' were replaced.',
        json_encode($old_rules),
        json_encode(get_matrix_rules($dimension, $value))
    );

    return ['success' => true, 'errors' => []];
}

/** @deprecated Use save_risk_matrix_rules_for_value() */
function save_risk_matrix_rules_for_likelihood($likelihood, array $rules)
{
    return save_risk_matrix_rules_for_value(RISK_MATRIX_DIMENSION_LIKELIHOOD, $likelihood, $rules);
}

/**
 * @param array<string, array<int|string, array<int, array{min_score: mixed, risk_level: string}>>>|array<int|string, array<int, array{min_score: mixed, risk_level: string}>> $payload
 */
function save_risk_matrix_rules_bulk(array $payload, $dimension = RISK_MATRIX_DIMENSION_LIKELIHOOD)
{
    $dimension = risk_matrix_normalize_dimension($dimension);
    $all_errors = [];

    for ($value = RISK_MATRIX_VALUE_MAX; $value >= RISK_MATRIX_VALUE_MIN; $value--) {
        $rules = $payload[$value] ?? $payload[(string) $value] ?? null;

        if ($rules === null) {
            continue;
        }

        $result = save_risk_matrix_rules_for_value($dimension, $value, is_array($rules) ? $rules : []);
        if (!$result['success']) {
            $all_errors = array_merge($all_errors, $result['errors']);
        }
    }

    if ($all_errors !== []) {
        return ['success' => false, 'errors' => $all_errors];
    }

    $full = validate_risk_matrix_full(null, $dimension);
    if (!$full['valid']) {
        return ['success' => false, 'errors' => $full['errors']];
    }

    return ['success' => true, 'errors' => []];
}

function delete_risk_matrix_rule($id)
{
    $id = (int) $id;
    if ($id < 1) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM `risk_matrix` WHERE id = :id');
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        db_close($db);

        return false;
    }

    $del = $db->prepare('DELETE FROM `risk_matrix` WHERE id = :id');
    $del->bindParam(':id', $id, PDO::PARAM_INT);
    $del->execute();
    db_close($db);

    risk_matrix_invalidate_cache();

    risk_matrix_audit_log(
        'delete',
        'Risk matrix rule #' . $id . ' was deleted.',
        json_encode($row),
        ''
    );

    return true;
}

function risk_matrix_audit_log($action, $message, $old_value = '', $new_value = '')
{
    if (!function_exists('write_log')) {
        return;
    }

    if (!isset($_SESSION['user'])) {
        $_SESSION['user'] = 'System User';
    }
    if (!isset($_SESSION['uid'])) {
        $_SESSION['uid'] = -1;
    }

    $detail = ' [' . $action . ']';
    if ($old_value !== '' || $new_value !== '') {
        $detail .= ' old=' . $old_value . ' new=' . $new_value;
    }

    write_log(1000, $_SESSION['uid'], $message . $detail . ' by user "' . $_SESSION['user'] . '".');
}

/**
 * Layered 3D preview: score + likelihood matrix + impact matrix → final.
 *
 * @param mixed $likelihood
 * @param mixed $impact
 * @param mixed $score
 */
function risk_matrix_layered_preview($likelihood, $impact, $score)
{
    if (!function_exists('get_risk_level_layered_breakdown')) {
        require_once realpath(__DIR__ . '/risk_level_method.php');
    }

    return array_merge(
        ['success' => true],
        get_risk_level_layered_breakdown($impact, $likelihood, $score)
    );
}

/**
 * Preview matrix result for UI.
 *
 * @return array{canonical: string, display: string, color: string}
 */
function risk_matrix_preview($dimension, $value, $score = null)
{
    if ($score === null && func_num_args() === 2) {
        $score = $value;
        $value = $dimension;
        $dimension = RISK_MATRIX_DIMENSION_LIKELIHOOD;
    }

    if (!function_exists('get_risk_color_by_method')) {
        require_once realpath(__DIR__ . '/risk_level_method.php');
    }

    $canonical = map_matrix($dimension, $value, $score);
    $display = function_exists('resolve_risk_level_display_label')
        ? resolve_risk_level_display_label($canonical)
        : $canonical;

    $likelihood = risk_matrix_normalize_dimension($dimension) === RISK_MATRIX_DIMENSION_LIKELIHOOD
        ? (int) $value
        : null;
    $impact = risk_matrix_normalize_dimension($dimension) === RISK_MATRIX_DIMENSION_IMPACT
        ? (int) $value
        : null;

    $color = function_exists('get_risk_color_by_method')
        ? get_risk_color_by_method($impact, $likelihood, $score)
        : 'white';

    return [
        'canonical' => $canonical,
        'display' => $display,
        'color' => $color,
    ];
}

/**
 * Seed default matrix rows (upgrade / empty table).
 */
function risk_matrix_seed_defaults($db = null, $dimension = RISK_MATRIX_DIMENSION_LIKELIHOOD)
{
    $close = false;
    if ($db === null) {
        $db = db_open();
        $close = true;
    }

    $dimension = risk_matrix_normalize_dimension($dimension);

    if (risk_matrix_uses_extended_schema()) {
        $check = $db->prepare('SELECT COUNT(*) FROM `risk_matrix` WHERE dimension = :dimension');
        $check->bindParam(':dimension', $dimension, PDO::PARAM_STR);
        $check->execute();
        if ((int) $check->fetchColumn() > 0) {
            if ($close) {
                db_close($db);
            }

            return;
        }

        $insert = $db->prepare('
            INSERT INTO `risk_matrix` (dimension, value, min_score, risk_level, sort_order)
            VALUES (:dimension, :value, :min_score, :risk_level, :sort_order)
        ');
    } else {
        if ($dimension !== RISK_MATRIX_DIMENSION_LIKELIHOOD) {
            if ($close) {
                db_close($db);
            }

            return;
        }

        $check = $db->query('SELECT COUNT(*) FROM `risk_matrix`');
        if ($check && (int) $check->fetchColumn() > 0) {
            if ($close) {
                db_close($db);
            }

            return;
        }

        $insert = $db->prepare('
            INSERT INTO `risk_matrix` (likelihood, min_score, risk_level, sort_order)
            VALUES (:value, :min_score, :risk_level, :sort_order)
        ');
    }

    foreach (risk_matrix_default_rules_grouped($dimension) as $band) {
        $axis_value = (int) $band['value'];
        $sort_order = 0;
        foreach ($band['rules'] as $rule) {
            $min_score = (float) $rule['min_score'];
            $risk_level = (string) $rule['name'];
            if (risk_matrix_uses_extended_schema()) {
                $insert->bindParam(':dimension', $dimension, PDO::PARAM_STR);
            }
            $insert->bindParam(':value', $axis_value, PDO::PARAM_INT);
            $insert->bindParam(':min_score', $min_score);
            $insert->bindParam(':risk_level', $risk_level, PDO::PARAM_STR);
            $insert->bindParam(':sort_order', $sort_order, PDO::PARAM_INT);
            $insert->execute();
            $sort_order++;
        }
    }

    if ($close) {
        db_close($db);
    }

    risk_matrix_invalidate_cache();
}

/**
 * API / admin JSON payload.
 */
function risk_matrix_api_get_payload($dimension = null, $value = null)
{
    if ($value === null && $dimension !== null && is_numeric($dimension)) {
        $value = (int) $dimension;
        $dimension = RISK_MATRIX_DIMENSION_LIKELIHOOD;
    } elseif ($dimension !== null) {
        $dimension = risk_matrix_normalize_dimension($dimension);
    }

    $levels = function_exists('get_risk_levels') ? get_risk_levels() : [];
    $level_options = [];
    foreach ($levels as $level) {
        $level_options[] = [
            'name' => $level['name'],
            'display_name' => $level['display_name'] !== '' ? $level['display_name'] : $level['name'],
            'color' => $level['color'] ?? '',
        ];
    }

    if ($dimension !== null && $value !== null) {
        $dimension = risk_matrix_normalize_dimension($dimension);
        $value = (int) $value;

        return [
            'success' => true,
            'dimension' => $dimension,
            'value' => $value,
            'likelihood' => $value,
            'rules' => get_matrix_rules($dimension, $value),
            'risk_levels' => $level_options,
        ];
    }

    $matrix_by_dimension = [];
    foreach (risk_matrix_allowed_dimensions() as $dim) {
        $grouped = [];
        for ($v = RISK_MATRIX_VALUE_MAX; $v >= RISK_MATRIX_VALUE_MIN; $v--) {
            $grouped[] = [
                'dimension' => $dim,
                'value' => $v,
                'likelihood' => $v,
                'rules' => get_matrix_rules($dim, $v),
            ];
        }
        $matrix_by_dimension[$dim] = $grouped;
    }

    $thresholds_by_dimension = [];
    foreach (risk_matrix_allowed_dimensions() as $dim) {
        $thresholds_by_dimension[$dim] = risk_matrix_collect_threshold_columns($matrix_by_dimension[$dim] ?? []);
    }

    return [
        'success' => true,
        'dimensions' => risk_matrix_allowed_dimensions(),
        'matrix' => $matrix_by_dimension[RISK_MATRIX_DIMENSION_LIKELIHOOD],
        'matrix_by_dimension' => $matrix_by_dimension,
        'threshold_columns' => $thresholds_by_dimension,
        'level_colors' => risk_matrix_level_color_map(),
        'risk_levels' => $level_options,
        'validation' => validate_risk_matrix_full(),
        'validation_by_dimension' => [
            RISK_MATRIX_DIMENSION_LIKELIHOOD => validate_risk_matrix_full(null, RISK_MATRIX_DIMENSION_LIKELIHOOD),
            RISK_MATRIX_DIMENSION_IMPACT => validate_risk_matrix_full(null, RISK_MATRIX_DIMENSION_IMPACT),
        ],
    ];
}

/**
 * Sorted unique min_score columns for grid editor (highest first).
 *
 * @param array<int, array{rules?: array<int, array{min_score: mixed}>}> $groups
 * @return float[]
 */
function risk_matrix_collect_threshold_columns(array $groups)
{
    $scores = [];

    foreach ($groups as $group) {
        foreach ($group['rules'] ?? [] as $rule) {
            if (!isset($rule['min_score'])) {
                continue;
            }
            $min = round((float) $rule['min_score'], 4);
            $scores[(string) $min] = $min;
        }
    }

    if (!isset($scores['0'])) {
        $scores['0'] = 0.0;
    }

    $values = array_values($scores);
    rsort($values, SORT_NUMERIC);

    return $values;
}

/**
 * @return array<string, string> canonical level name → color
 */
function risk_matrix_level_color_map()
{
    $map = ['Insignificant' => '#e9ecef'];

    if (!function_exists('get_risk_levels')) {
        return $map;
    }

    foreach (get_risk_levels() as $level) {
        $name = $level['name'] ?? '';
        if ($name !== '') {
            $map[$name] = $level['color'] ?? '#dee2e6';
        }
    }

    return $map;
}

/***************************************
 * FUNCTION: DISPLAY RISK MATRIX ADMIN *
 ***************************************/
function display_risk_matrix_admin_settings(array $options = [])
{
    global $lang;
    global $escaper;

    $embed = !empty($options['embed']);
    $show_title = $options['show_title'] ?? !$embed;
    $show_layered = $options['show_layered'] ?? true;
    $split_layered_layout = $show_layered;

    $risk_levels = function_exists('get_risk_levels') ? get_risk_levels() : [];
    $validation = validate_risk_matrix_full();

    if (!defined('IN_SIMPLERISK')) {
        define('IN_SIMPLERISK', true);
    }
    if (!function_exists('get_csrf_token')) {
        require_once realpath(__DIR__ . '/csrf.php');
    }
    $matrix_csrf_token = get_csrf_token();

    $wrapper_class = $embed ? 'risk-matrix-embed' : 'card-body border mb-3';
    $admin_extra_class = $split_layered_layout ? ' risk-matrix-compact' : '';

    echo "
        <div class='{$wrapper_class}{$admin_extra_class}' id='risk-matrix-admin'>
    ";

    if ($show_title) {
        echo "
            <h4 class='page-title mb-2'>{$escaper->escapeHtml($lang['RiskMatrixAdminTitle'])}</h4>
            <p class='form-text'>{$escaper->escapeHtml($lang['RiskMatrixAdminHelp'])}</p>
        ";
    } else {
        echo "
            <p class='form-text small mb-2'>{$escaper->escapeHtml($lang['RiskMatrixAdminHelp'])}</p>
        ";
    }

    $hide_matrix_toolbar_preview = !empty($options['hide_toolbar_preview']);

    if ($split_layered_layout) {
        echo "
            <div class='row risk-matrix-split-row g-3 align-items-start mb-0'>
                <div class='col-12 risk-matrix-rules-col'>
        ";
    }

    echo "
            <div class='card border " . ($split_layered_layout ? 'mb-0 h-100' : 'mb-3') . "' id='risk-matrix-rules-section'>
                <div class='card-body'>
                    <h5 class='card-title mb-2'>{$escaper->escapeHtml($lang['RiskMatrixGridEditorTitle'] ?? 'Matrix rules')}</h5>
            <ul class='nav nav-tabs mb-3' id='risk-matrix-dimension-tabs' role='tablist'>
                <li class='nav-item' role='presentation'>
                    <button class='nav-link active' type='button' data-dimension='likelihood' id='risk-matrix-tab-likelihood'>
                        {$escaper->escapeHtml($lang['RiskMatrixTabLikelihood'] ?? ($lang['RiskMatrixDimensionLikelihood'] ?? 'Likelihood'))}
                    </button>
                </li>
                <li class='nav-item' role='presentation'>
                    <button class='nav-link' type='button' data-dimension='impact' id='risk-matrix-tab-impact'>
                        {$escaper->escapeHtml($lang['RiskMatrixTabImpact'] ?? ($lang['RiskMatrixDimensionImpact'] ?? 'Impact'))}
                    </button>
                </li>
            </ul>
            <input type='hidden' id='risk-matrix-csrf-token' value='{$escaper->escapeHtml($matrix_csrf_token)}'/>
            <div id='risk-matrix-validation' class='mb-2'></div>
            <div id='risk-matrix-save-feedback' class='mb-2' style='display:none'></div>
            <div class='d-flex flex-wrap align-items-center gap-2 mb-2'>
                <button type='button' class='btn btn-submit btn-sm' id='risk-matrix-save-all'>{$escaper->escapeHtml($lang['RiskMatrixSaveAll'])}</button>
                <button type='button' class='btn btn-outline-secondary btn-sm' id='risk-matrix-add-column'>{$escaper->escapeHtml($lang['RiskMatrixAddThresholdColumn'] ?? 'Add score column')}</button>
    ";
    if (!$hide_matrix_toolbar_preview) {
        echo "
                <div class='d-flex align-items-center gap-1 ms-auto'>
                    <label class='form-label mb-0 small' id='risk-matrix-preview-axis-label'>{$escaper->escapeHtml($lang['RiskMatrixPreviewLikelihood'])}</label>
                    <select id='risk-matrix-preview-v' class='form-select form-select-sm' style='width:4rem'>
        ";
        for ($v = RISK_MATRIX_VALUE_MAX; $v >= RISK_MATRIX_VALUE_MIN; $v--) {
            echo "<option value='{$v}'>{$v}</option>";
        }
        echo "
                    </select>
                    <label class='form-label mb-0 small'>{$escaper->escapeHtml($lang['RiskMatrixPreviewScore'])}</label>
                    <input type='number' step='any' min='0' id='risk-matrix-preview-score' class='form-control form-control-sm' style='width:5rem' value='15'/>
                    <button type='button' class='btn btn-outline-secondary btn-sm' id='risk-matrix-preview-btn'>{$escaper->escapeHtml($lang['RiskMatrixPreview'])}</button>
                    <span id='risk-matrix-preview-result' class='small fw-bold'></span>
                </div>
        ";
    }
    echo "
            </div>
            <div class='risk-matrix-grid-scroll'>
                <table class='table table-bordered table-sm risk-matrix-grid-table mb-0' id='risk-matrix-grid-table'>
                    <thead class='risk-matrix-grid-thead'></thead>
                    <tbody class='risk-matrix-grid-tbody'></tbody>
                </table>
            </div>
            <p class='form-text small mt-2 mb-0'>{$escaper->escapeHtml($lang['RiskMatrixGridHelp'] ?? 'Rows are likelihood/impact values (1–5). Columns are score thresholds (≥). Click a cell to set the risk level. Each row must include a column with min score 0.')}</p>
                </div>
            </div>
    ";

    if ($show_layered) {
        if ($split_layered_layout) {
            echo "
                </div>
                <div class='col-12 risk-matrix-layered-col'>
            ";
        }

        echo "
            <div id='risk-matrix-layered-section' class='card border mb-0 h-100'>
                <div class='card-body'>
                    <h5 class='card-title'>{$escaper->escapeHtml($lang['RiskMatrixLayeredPreviewTitle'] ?? '3D layered preview')}</h5>
                    <p class='form-text small'>{$escaper->escapeHtml($lang['RiskMatrixLayeredPreviewHelp'] ?? 'Shows likelihood matrix, impact matrix, and final level (MAX of both).')}</p>
                    <div class='d-flex flex-column gap-2'>
                        <div>
                            <label class='form-label small mb-1'>{$escaper->escapeHtml($lang['RiskMatrixPreviewLikelihood'])}</label>
                            <select id='risk-matrix-layered-l' class='form-select form-select-sm'>
        ";
        for ($v = RISK_MATRIX_VALUE_MAX; $v >= RISK_MATRIX_VALUE_MIN; $v--) {
            echo "<option value='{$v}'>{$v}</option>";
        }
        echo "
                            </select>
                        </div>
                        <div>
                            <label class='form-label small mb-1'>{$escaper->escapeHtml($lang['RiskMatrixDimensionImpact'] ?? 'Impact')}</label>
                            <select id='risk-matrix-layered-i' class='form-select form-select-sm'>
        ";
        for ($v = RISK_MATRIX_VALUE_MAX; $v >= RISK_MATRIX_VALUE_MIN; $v--) {
            echo "<option value='{$v}'>{$v}</option>";
        }
        echo "
                            </select>
                        </div>
                        <div>
                            <label class='form-label small mb-1'>{$escaper->escapeHtml($lang['RiskMatrixPreviewScore'])}</label>
                            <input type='number' step='any' min='0' id='risk-matrix-layered-score' class='form-control form-control-sm' value='15'/>
                        </div>
                        <div>
                            <button type='button' class='btn btn-secondary btn-sm w-100' id='risk-matrix-layered-preview-btn'>{$escaper->escapeHtml($lang['RiskMatrixLayeredPreview'] ?? 'Preview all layers')}</button>
                        </div>
                    </div>
                    <p class='small text-muted mb-1' id='risk-matrix-layered-score-label'></p>
                    <div id='risk-matrix-layered-winner-note' class='alert alert-warning py-2 small mt-2 mb-0' style='display:none'></div>
                    <table class='table table-sm table-bordered w-100 mt-2 mb-0' id='risk-matrix-layered-result' style='display:none'>
                        <thead>
                            <tr>
                                <th>{$escaper->escapeHtml($lang['RiskMatrixLayerLikelihood'] ?? 'Likelihood matrix')}</th>
                                <th>{$escaper->escapeHtml($lang['RiskMatrixDimensionImpact'] ?? 'Impact matrix')}</th>
                                <th>{$escaper->escapeHtml($lang['RiskMatrixLayerFinal'] ?? 'Final level')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td id='rm-layer-likelihood'></td>
                                <td id='rm-layer-impact'></td>
                                <td id='rm-layer-final' class='fw-bold'></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        ";

        if ($split_layered_layout) {
            echo "
                </div>
            </div>
            ";
        }
    }

    echo "
        </div>
    ";

    $validation_json = json_encode($validation);
    $likelihood_label = $escaper->escapeJs($lang['RiskMatrixDimensionLikelihood'] ?? 'Likelihood');
    $impact_label = $escaper->escapeJs($lang['RiskMatrixDimensionImpact'] ?? 'Impact');
    $score_gte = $escaper->escapeJs($lang['RiskMatrixScoreGte'] ?? 'Score ≥');
    $empty_cell = $escaper->escapeJs($lang['RiskMatrixEmptyCell'] ?? '—');
    $tooltip_tpl = $escaper->escapeJs($lang['RiskMatrixCellTooltip'] ?? '{axis} {value} + Score ≥ {score} → {level}');
    $saved_ok = $escaper->escapeJs($lang['RiskMatrixSaveSuccess'] ?? 'Matrix saved successfully.');
    $saved_err = $escaper->escapeJs($lang['RiskMatrixSaveFailed'] ?? 'Could not save matrix.');
    $validation_ok_likelihood = $escaper->escapeJs(
        str_replace(
            '{dimension}',
            $lang['RiskMatrixDimensionLikelihood'] ?? 'Likelihood',
            $lang['RiskMatrixValidationOkDimension'] ?? 'Matrix validation passed for all {dimension} levels (1–5).'
        )
    );
    $validation_ok_impact = $escaper->escapeJs(
        str_replace(
            '{dimension}',
            $lang['RiskMatrixDimensionImpact'] ?? 'Impact',
            $lang['RiskMatrixValidationOkDimension'] ?? 'Matrix validation passed for all {dimension} levels (1–5).'
        )
    );

    $split_layout_css = $split_layered_layout ? "
        @media (min-width: 992px) {
            .risk-matrix-split-row > .risk-matrix-rules-col {
                flex: 0 0 70%;
                max-width: 70%;
            }
            .risk-matrix-split-row > .risk-matrix-layered-col {
                flex: 0 0 30%;
                max-width: 30%;
            }
        }
        .risk-matrix-layered-col .card-body { font-size: 0.9rem; }
        #risk-matrix-layered-result th, #risk-matrix-layered-result td { font-size: 0.75rem; padding: 0.35rem; }
        .risk-matrix-compact #risk-matrix-rules-section .card-title { font-size: 1rem; }
        .risk-matrix-compact .risk-matrix-grid-scroll { overflow-x: auto; max-height: min(65vh, 480px); }
        .risk-matrix-compact .risk-matrix-grid-table {
            table-layout: fixed;
            width: 100%;
            min-width: 0;
        }
        .risk-matrix-compact .risk-matrix-grid-thead th {
            font-size: 0.65rem;
            padding: 0.2rem 0.1rem;
            white-space: normal;
            line-height: 1.15;
        }
        .risk-matrix-compact .risk-matrix-grid-table .rm-row-label,
        .risk-matrix-compact .risk-matrix-grid-thead .rm-corner {
            font-size: 0.7rem;
            padding: 0.15rem;
            line-height: 1.1;
        }
        .risk-matrix-compact .risk-matrix-grid-table td.rm-grid-cell,
        .risk-matrix-compact .risk-matrix-grid-table th.rm-threshold-col,
        .risk-matrix-compact .risk-matrix-grid-table .rm-row-label,
        .risk-matrix-compact .risk-matrix-grid-thead .rm-corner {
            min-width: 0;
            width: auto;
            max-width: none;
            overflow: hidden;
        }
        .risk-matrix-compact .rm-grid-select {
            font-size: 0.62rem;
            font-weight: 600;
            padding: 0.15rem 0.05rem;
            line-height: 1.2;
        }
        .risk-matrix-compact .rm-threshold-input {
            width: 100%;
            max-width: 100%;
            font-size: 0.62rem;
            padding: 1px 2px;
            box-sizing: border-box;
        }
        .risk-matrix-compact .rm-threshold-wrap {
            width: 100%;
            max-width: 100%;
        }
        .risk-matrix-compact .rm-threshold-label { font-size: 0.58rem; }
        .risk-matrix-compact .rm-threshold-wrap { gap: 0; }
        .risk-matrix-compact #risk-matrix-rules-section .nav-tabs .nav-link {
            font-size: 0.8rem;
            padding: 0.35rem 0.5rem;
        }
        .risk-matrix-compact #risk-matrix-rules-section .form-text { font-size: 0.7rem; }
    " : '';

    echo "
        <style>
        {$split_layout_css}
        .risk-matrix-grid-scroll { overflow: auto; max-height: min(70vh, 520px); border: 1px solid #dee2e6; border-radius: 4px; }
        .risk-matrix-grid-table {
            border-collapse: separate;
            border-spacing: 0;
            table-layout: fixed;
            width: 100%;
        }
        .risk-matrix-grid-table col.rm-col-equal { width: 1%; }
        .risk-matrix-grid-thead th {
            position: sticky; top: 0; z-index: 3; background: #f8f9fa;
            text-align: center; vertical-align: middle; font-size: 0.8rem;
        }
        .risk-matrix-grid-thead th.rm-threshold-col { white-space: nowrap; }
        .risk-matrix-grid-thead .rm-corner {
            white-space: normal;
            word-break: break-word;
            hyphens: auto;
            line-height: 1.15;
            padding: 0.25rem 0.15rem;
        }
        .risk-matrix-grid-table .rm-row-label {
            position: sticky; left: 0; z-index: 2; background: #f8f9fa;
            font-weight: 600; text-align: center;
            min-width: 0;
            max-width: none;
        }
        .risk-matrix-grid-thead .rm-corner {
            position: sticky; left: 0; top: 0; z-index: 4; background: #e9ecef;
            min-width: 0;
            max-width: none;
        }
        .risk-matrix-grid-table td.rm-grid-cell,
        .risk-matrix-grid-table th.rm-threshold-col,
        .risk-matrix-grid-table .rm-row-label,
        .risk-matrix-grid-thead .rm-corner {
            padding: 0;
            min-width: 0;
            max-width: none;
            width: auto;
            vertical-align: middle;
            overflow: hidden;
            box-sizing: border-box;
        }
        .risk-matrix-grid-table tr.rm-grid-row:hover .rm-row-label { background: #e7f1ff; }
        .risk-matrix-grid-table td.rm-grid-cell.rm-col-hover,
        .risk-matrix-grid-table th.rm-col-hover { background: #e7f1ff !important; }
        .risk-matrix-grid-table tr.rm-grid-row.rm-row-hover .rm-grid-cell { box-shadow: inset 0 0 0 1px rgba(13,110,253,0.25); }
        .rm-grid-select {
            width: 100%;
            max-width: 100%;
            border: none;
            background: transparent;
            font-size: 0.8rem;
            font-weight: 600;
            text-align: center;
            padding: 0.5rem 0.1rem;
            cursor: pointer;
            color: #212529;
            box-sizing: border-box;
        }
        .rm-grid-select:focus { outline: 2px solid #0d6efd; outline-offset: -2px; }
        .rm-threshold-input {
            width: 100%;
            max-width: 100%;
            text-align: center;
            font-size: 0.8rem;
            border: 1px solid #ced4da;
            border-radius: 3px;
            padding: 2px 4px;
            box-sizing: border-box;
        }
        .rm-threshold-wrap {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 2px;
            width: 100%;
            max-width: 100%;
            box-sizing: border-box;
        }
        .rm-threshold-label { font-size: 0.7rem; color: #6c757d; }
        </style>
        <script>
        (function() {
            var apiUrl = '../api/risk_matrix.php';
            var activeDimension = 'likelihood';
            var matrixByDimension = { likelihood: [], impact: [] };
            var thresholdColumns = { likelihood: [0], impact: [0] };
            var riskLevels = [];
            var levelColors = {};
            var likelihoodLabel = '{$likelihood_label}';
            var impactLabel = '{$impact_label}';
            var compactGrid = document.getElementById('risk-matrix-admin') &&
                document.getElementById('risk-matrix-admin').classList.contains('risk-matrix-compact');
            var levelShortLabels = {
                'Very High': 'VH',
                'High': 'H',
                'Medium': 'M',
                'Low': 'L',
                'Insignificant': 'Ins'
            };

            function levelOptionLabel(rl) {
                var name = rl.name || '';
                if (compactGrid && levelShortLabels[name]) {
                    return levelShortLabels[name];
                }
                return rl.display_name || rl.name || '';
            }

            function axisLabel() {
                return activeDimension === 'impact' ? impactLabel : likelihoodLabel;
            }

            function cornerAxisLabel() {
                if (compactGrid) {
                    return activeDimension === 'impact' ? 'I' : 'L';
                }
                return axisLabel();
            }

            function matrixState() {
                return matrixByDimension[activeDimension] || [];
            }

            function setMatrixState(data) {
                matrixByDimension[activeDimension] = data;
            }

            function thresholdCols() {
                return thresholdColumns[activeDimension] || [0];
            }

            function setThresholdCols(cols) {
                thresholdColumns[activeDimension] = cols.slice().sort(function(a, b) { return b - a; });
            }

            function scoreKey(n) {
                return String(parseFloat(n).toFixed(4));
            }

            function ensureGroups() {
                var state = matrixState();
                for (var v = 5; v >= 1; v--) {
                    if (!state.find(function(g) { return (g.value != null ? g.value : g.likelihood) === v; })) {
                        state.push({ dimension: activeDimension, value: v, likelihood: v, rules: [] });
                    }
                }
                state.sort(function(a, b) {
                    return (b.value != null ? b.value : b.likelihood) - (a.value != null ? a.value : a.likelihood);
                });
                setMatrixState(state);
            }

            function getGroup(V) {
                return matrixState().find(function(g) {
                    return (g.value != null ? g.value : g.likelihood) === V;
                });
            }

            function ruleAt(group, minScore) {
                var key = scoreKey(minScore);
                return (group.rules || []).find(function(r) {
                    return scoreKey(r.min_score) === key;
                });
            }

            function setRuleAt(group, minScore, level) {
                if (!group.rules) group.rules = [];
                var key = scoreKey(minScore);
                var idx = group.rules.findIndex(function(r) { return scoreKey(r.min_score) === key; });
                if (!level || level === '') {
                    if (idx >= 0) group.rules.splice(idx, 1);
                    return;
                }
                var row = { min_score: parseFloat(minScore), risk_level: level };
                if (idx >= 0) group.rules[idx] = row;
                else group.rules.push(row);
                group.rules.sort(function(a, b) { return b.min_score - a.min_score; });
            }

            function recalcThresholdColumns() {
                var scores = {};
                matrixState().forEach(function(g) {
                    (g.rules || []).forEach(function(r) {
                        scores[scoreKey(r.min_score)] = parseFloat(r.min_score);
                    });
                });
                scores[scoreKey(0)] = 0;
                var cols = Object.keys(scores).map(function(k) { return scores[k]; });
                cols.sort(function(a, b) { return b - a; });
                setThresholdCols(cols);
            }

            function levelColor(name) {
                return levelColors[name] || '#e9ecef';
            }

            function cellTooltip(V, minScore, levelName) {
                var disp = levelName || '{$empty_cell}';
                return '{$tooltip_tpl}'
                    .replace('{axis}', axisLabel())
                    .replace('{value}', V)
                    .replace('{score}', minScore)
                    .replace('{level}', disp);
            }

            function validationOkMessage() {
                return activeDimension === 'impact' ? '{$validation_ok_impact}' : '{$validation_ok_likelihood}';
            }

            function matrixCsrfToken() {
                var el = document.getElementById('risk-matrix-csrf-token');
                return el ? el.value : '';
            }

            function showValidation(v) {
                var el = document.getElementById('risk-matrix-validation');
                if (!v || v.valid) {
                    el.innerHTML = '<div class=\"alert alert-success py-2 mb-0\">' + validationOkMessage() + '</div>';
                    return;
                }
                var html = '<div class=\"alert alert-warning py-2 mb-0\"><ul class=\"mb-0 small\">';
                (v.errors || []).forEach(function(err) {
                    html += '<li>' + $('<div>').text(err).html() + '</li>';
                });
                html += '</ul></div>';
                el.innerHTML = html;
            }

            function showSaveFeedback(ok, errors) {
                var el = $('#risk-matrix-save-feedback');
                el.show();
                if (ok) {
                    el.html('<div class=\"alert alert-success py-2 mb-0\">{$saved_ok}</div>');
                } else {
                    var msg = (errors && errors.length) ? errors.join('<br>') : '{$saved_err}';
                    el.html('<div class=\"alert alert-danger py-2 mb-0\">' + msg + '</div>');
                }
            }

            function renderGrid() {
                ensureGroups();
                recalcThresholdColumns();
                var cols = thresholdCols();
                var table = $('#risk-matrix-grid-table');
                var thead = table.find('thead');
                var tbody = table.find('tbody');
                thead.empty();
                tbody.empty();

                table.find('colgroup').remove();
                var colgroup = $('<colgroup></colgroup>');
                var colCount = 1 + cols.length;
                var colWidthPct = (100 / colCount).toFixed(4) + '%';
                for (var c = 0; c < colCount; c++) {
                    colgroup.append($('<col class=\"rm-col-equal\" />').attr('style', 'width:' + colWidthPct));
                }
                table.prepend(colgroup);

                var headerRow = $('<tr></tr>');
                var cornerTh = $('<th class=\"rm-corner\"></th>').text(cornerAxisLabel());
                if (compactGrid) {
                    cornerTh.attr('title', axisLabel());
                }
                headerRow.append(cornerTh);
                cols.forEach(function(minScore, colIdx) {
                    var th = $('<th class=\"rm-threshold-col\" data-col=\"' + colIdx + '\"></th>');
                    var wrap = $('<div class=\"rm-threshold-wrap\"></div>');
                    wrap.append('<span class=\"rm-threshold-label\">{$score_gte}</span>');
                    var inp = $('<input type=\"number\" step=\"any\" min=\"0\" class=\"rm-threshold-input\" data-col=\"' + colIdx + '\"/>');
                    inp.val(minScore);
                    wrap.append(inp);
                    th.append(wrap);
                    headerRow.append(th);
                });
                thead.append(headerRow);

                for (var V = 5; V >= 1; V--) {
                    var group = getGroup(V);
                    var tr = $('<tr class=\"rm-grid-row\" data-v=\"' + V + '\"></tr>');
                    tr.append('<th class=\"rm-row-label\">' + V + '</th>');
                    cols.forEach(function(minScore, colIdx) {
                        var rule = ruleAt(group, minScore);
                        var level = rule ? rule.risk_level : '';
                        var td = $('<td class=\"rm-grid-cell\" data-v=\"' + V + '\" data-col=\"' + colIdx + '\" data-min=\"' + minScore + '\"></td>');
                        var sel = $('<select class=\"rm-grid-select\" title=\"\"></select>');
                        sel.append($('<option value=\"\">{$empty_cell}</option>'));
                        riskLevels.forEach(function(rl) {
                            var opt = $('<option></option>').attr('value', rl.name).text(levelOptionLabel(rl));
                            if (compactGrid && (rl.display_name || rl.name)) {
                                opt.attr('title', rl.display_name || rl.name);
                            }
                            sel.append(opt);
                        });
                        sel.val(level);
                        var bg = level ? levelColor(level) : '#fff';
                        td.css('background-color', bg);
                        sel.attr('title', cellTooltip(V, minScore, level));
                        td.append(sel);
                        tr.append(td);
                    });
                    tbody.append(tr);
                }

                $('#risk-matrix-preview-axis-label').text(axisLabel());
            }

            function syncGridToState() {
                ensureGroups();
                var cols = thresholdCols();
                $('.rm-grid-select').each(function() {
                    var td = $(this).closest('td');
                    var V = parseInt(td.data('v'), 10);
                    var minScore = parseFloat(td.data('min'));
                    var group = getGroup(V);
                    if (!group) return;
                    setRuleAt(group, minScore, $(this).val());
                });
            }

            function applyThresholdColumnRename(colIdx, newMin) {
                newMin = parseFloat(newMin);
                if (isNaN(newMin) || newMin < 0) return;
                var cols = thresholdCols();
                var oldMin = cols[colIdx];
                if (oldMin === undefined) return;
                matrixState().forEach(function(group) {
                    var rule = ruleAt(group, oldMin);
                    if (rule) {
                        rule.min_score = newMin;
                    }
                });
                recalcThresholdColumns();
                renderGrid();
            }

            function loadMatrix() {
                $.getJSON(apiUrl, function(data) {
                    if (!data.success) return;
                    if (data.matrix_by_dimension) matrixByDimension = data.matrix_by_dimension;
                    if (data.threshold_columns) thresholdColumns = data.threshold_columns;
                    riskLevels = data.risk_levels || [];
                    levelColors = data.level_colors || {};
                    var validation = data.validation_by_dimension && data.validation_by_dimension[activeDimension]
                        ? data.validation_by_dimension[activeDimension] : data.validation;
                    showValidation(validation);
                    renderGrid();
                });
            }

            window.riskMatrixSetDimension = function(dim) {
                syncGridToState();
                activeDimension = dim;
                $('#risk-matrix-dimension-tabs .nav-link').removeClass('active');
                $('#risk-matrix-tab-' + dim).addClass('active');
                renderGrid();
            };

            $('#risk-matrix-dimension-tabs button').on('click', function() {
                syncGridToState();
                $('#risk-matrix-dimension-tabs .nav-link').removeClass('active');
                $(this).addClass('active');
                activeDimension = $(this).data('dimension');
                renderGrid();
                $.getJSON(apiUrl, function(data) {
                    if (data.validation_by_dimension) {
                        showValidation(data.validation_by_dimension[activeDimension]);
                    }
                });
            });

            $(document).on('change', '.rm-grid-select', function() {
                var td = $(this).closest('td');
                var V = parseInt(td.data('v'), 10);
                var minScore = parseFloat(td.data('min'));
                var group = getGroup(V);
                var val = $(this).val();
                setRuleAt(group, minScore, val);
                var bg = val ? levelColor(val) : '#fff';
                td.css('background-color', bg);
                $(this).attr('title', cellTooltip(V, minScore, val));
            });

            $(document).on('change', '.rm-threshold-input', function() {
                var colIdx = parseInt($(this).data('col'), 10);
                applyThresholdColumnRename(colIdx, $(this).val());
            });

            $(document).on('mouseenter', '.rm-grid-cell', function() {
                var col = $(this).data('col');
                $('.rm-col-hover').removeClass('rm-col-hover');
                $('th.rm-threshold-col[data-col=\"' + col + '\"], td.rm-grid-cell[data-col=\"' + col + '\"]').addClass('rm-col-hover');
                $(this).closest('tr').addClass('rm-row-hover');
            }).on('mouseleave', '.rm-grid-cell', function() {
                $('.rm-col-hover').removeClass('rm-col-hover');
                $('.rm-grid-row').removeClass('rm-row-hover');
            });

            $('#risk-matrix-add-column').on('click', function() {
                syncGridToState();
                var cols = thresholdCols();
                var next = cols.length ? Math.max(0, Math.floor(cols[cols.length - 1] / 2)) : 10;
                if (cols.indexOf(next) >= 0) next = next + 1;
                cols.push(next);
                cols.push(0);
                setThresholdCols(Array.from(new Set(cols)));
                renderGrid();
            });

            $('#risk-matrix-save-all').on('click', function() {
                syncGridToState();
                var payload = {};
                matrixState().forEach(function(g) {
                    var V = g.value != null ? g.value : g.likelihood;
                    payload[V] = (g.rules || []).map(function(r) {
                        return { min_score: parseFloat(r.min_score), risk_level: r.risk_level };
                    });
                });
                var btn = $(this).prop('disabled', true);
                $.ajax({
                    url: apiUrl,
                    method: 'POST',
                    contentType: 'application/json',
                    headers: { 'X-CSRF-Token': matrixCsrfToken() },
                    data: JSON.stringify({ dimension: activeDimension, matrix: payload }),
                    success: function(data) {
                        if (!data || data.success === false) {
                            showSaveFeedback(false, (data && data.errors && data.errors.length) ? data.errors : ['{$saved_err}']);
                            return;
                        }
                        showSaveFeedback(true);
                        if (data.matrix_by_dimension) matrixByDimension = data.matrix_by_dimension;
                        if (data.threshold_columns) thresholdColumns = data.threshold_columns;
                        if (data.validation_by_dimension) {
                            showValidation(data.validation_by_dimension[activeDimension]);
                        }
                        renderGrid();
                    },
                    error: function(xhr) {
                        var msg = '{$saved_err}';
                        if (xhr.responseJSON) {
                            if (xhr.responseJSON.errors && xhr.responseJSON.errors.length) {
                                showSaveFeedback(false, xhr.responseJSON.errors);
                                return;
                            }
                            if (xhr.responseJSON.message) {
                                msg = xhr.responseJSON.message;
                            }
                        }
                        showSaveFeedback(false, [msg]);
                    },
                    complete: function() { btn.prop('disabled', false); }
                });
            });

            var layeredWinnerNoteTpl = " . json_encode($lang['RiskMatrixLayeredWinnerNote'] ?? 'Final level is {final} because the {layer} is highest (MAX of likelihood and impact matrix rules).') . ";
            var layeredScoreLabelTpl = " . json_encode($lang['RiskMatrixLayeredScoreInput'] ?? 'Risk score (L × I): {score}') . ";

            $('#risk-matrix-layered-preview-btn').on('click', function() {
                var L = $('#risk-matrix-layered-l').val();
                var I = $('#risk-matrix-layered-i').val();
                var score = $('#risk-matrix-layered-score').val();
                $.getJSON(apiUrl, { preview_layered: 1, likelihood: L, impact: I, score: score }, function(data) {
                    if (!data.success) return;
                    $('#risk-matrix-layered-result').show();
                    $('#risk-matrix-layered-score-label').text(
                        layeredScoreLabelTpl.replace('{score}', data.score != null ? data.score : score)
                    );
                    var layerLabels = {
                        likelihood: " . json_encode($lang['RiskMatrixLayerLikelihood'] ?? 'Likelihood matrix') . ",
                        impact: " . json_encode($lang['RiskMatrixDimensionImpact'] ?? 'Impact matrix') . "
                    };
                    $('#rm-layer-likelihood').text(data.likelihood_display || data.likelihood_level).toggleClass('fw-bold table-warning', data.winning_layer === 'likelihood');
                    $('#rm-layer-impact').text(data.impact_display || data.impact_level).toggleClass('fw-bold table-warning', data.winning_layer === 'impact');
                    $('#rm-layer-final').text(data.final_display || data.final).css('color', data.final_color || '');
                    var note = $('#risk-matrix-layered-winner-note');
                    if (data.winning_layer && data.final_display) {
                        var layerName = layerLabels[data.winning_layer] || data.winning_layer;
                        note.text(layeredWinnerNoteTpl.replace('{final}', data.final_display || data.final).replace('{layer}', layerName)).show();
                    } else {
                        note.hide();
                    }
                });
            });

            $('#risk-matrix-preview-btn').on('click', function() {
                var V = $('#risk-matrix-preview-v').val();
                var score = $('#risk-matrix-preview-score').val();
                $.getJSON(apiUrl, { preview: 1, dimension: activeDimension, value: V, score: score }, function(data) {
                    if (data.success && data.preview) {
                        $('#risk-matrix-preview-result').text(data.preview.display).css('color', data.preview.color);
                    }
                });
            });

            showValidation({$validation_json});
            loadMatrix();
        })();
        </script>
    ";
}
