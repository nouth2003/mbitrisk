<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/risk_level_method.php';
require_once dirname(__DIR__) . '/includes/risk_matrix.php';

function matrix_assert_eq(string $expected, string $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected '{$expected}', got '{$actual}'\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

matrix_assert_eq('matrix_likelihood', risk_level_method_normalize('matrix') ?? '', 'normalize legacy matrix → matrix_likelihood');

// Likelihood dimension (map_matrix + legacy wrapper)
matrix_assert_eq('Very High', map_matrix(RISK_MATRIX_DIMENSION_LIKELIHOOD, 5, 25), 'L5 score25 → Very High');
matrix_assert_eq('Very High', map_matrix_risk_level(5, 20), 'L5 score20 → Very High');
matrix_assert_eq('High', map_matrix_risk_level(5, 15), 'L5 score15 → High');
matrix_assert_eq('High', map_matrix_risk_level(5, 10), 'L5 score10 → High');
matrix_assert_eq('Medium', map_matrix_risk_level(5, 8), 'L5 score8 → Medium');
matrix_assert_eq('Medium', map_matrix_risk_level(5, 0), 'L5 score0 → Medium');

matrix_assert_eq('Very High', map_matrix_risk_level(4, 22), 'L4 score22 → Very High');
matrix_assert_eq('High', map_matrix_risk_level(4, 12), 'L4 score12 → High');
matrix_assert_eq('Medium', map_matrix_risk_level(4, 8), 'L4 score8 → Medium');

matrix_assert_eq('High', map_matrix_risk_level(3, 15), 'L3 score15 → High');
matrix_assert_eq('High', map_matrix_risk_level(3, 12), 'L3 score12 → High');
matrix_assert_eq('Medium', map_matrix_risk_level(3, 8), 'L3 score8 → Medium');
matrix_assert_eq('Medium', map_matrix_risk_level(3, 6), 'L3 score6 → Medium');
matrix_assert_eq('Low', map_matrix_risk_level(3, 2), 'L3 score2 → Low');

matrix_assert_eq('Medium', map_matrix_risk_level(2, 10), 'L2 score10 → Medium');
matrix_assert_eq('Medium', map_matrix_risk_level(2, 8), 'L2 score8 → Medium');
matrix_assert_eq('Low', map_matrix_risk_level(2, 3), 'L2 score3 → Low');

matrix_assert_eq('Medium', map_matrix_risk_level(1, 6), 'L1 score6 → Medium');
matrix_assert_eq('Medium', map_matrix_risk_level(1, 4), 'L1 score4 → Medium');
matrix_assert_eq('Low', map_matrix_risk_level(1, 2), 'L1 score2 → Low');

matrix_assert_eq('Insignificant', map_matrix_risk_level(0, 10), 'L0 → Insignificant');

// Impact dimension uses same default rules when DB empty
matrix_assert_eq('Very High', map_matrix(RISK_MATRIX_DIMENSION_IMPACT, 5, 25), 'I5 score25 → Very High');
matrix_assert_eq('Low', map_matrix(RISK_MATRIX_DIMENSION_IMPACT, 3, 2), 'I3 score2 → Low');

// Layered 3D: MAX(likelihood matrix, impact matrix) — matrix rules only
require_once dirname(__DIR__) . '/includes/functions.php';

matrix_assert_eq('High', map_risk_level_layered(2, 3, 15), 'layered L3 I2 score15 → High (likelihood matrix)');
matrix_assert_eq('High', map_risk_level_layered(2, 5, 15), 'layered L2 I5 score15 → High (impact matrix)');
matrix_assert_eq('Medium', map_risk_level_layered(2, 5, 8), 'layered L5 I2 score8 → Medium (likelihood matrix)');

$breakdown = get_risk_level_layered_breakdown(5, 2, 10);
matrix_assert_eq('Medium', $breakdown['likelihood_level'], 'layered L2 I5 score10 likelihood matrix');
matrix_assert_eq(
    max_severity_list([
        map_matrix(RISK_MATRIX_DIMENSION_LIKELIHOOD, 2, 10),
        map_matrix(RISK_MATRIX_DIMENSION_IMPACT, 5, 10),
    ]),
    $breakdown['final'],
    'layered L2 I5 score10 = MAX(L,I) matrices only'
);

$breakdown_low_score = get_risk_level_layered_breakdown(5, 5, 5);
matrix_assert_eq(
    max_severity_list([
        map_matrix(RISK_MATRIX_DIMENSION_LIKELIHOOD, 5, 5),
        map_matrix(RISK_MATRIX_DIMENSION_IMPACT, 5, 5),
    ]),
    $breakdown_low_score['final'],
    'layered L5 I5 score5 matches MAX(matrix L, matrix I)'
);

echo "All matrix risk level tests passed.\n";
