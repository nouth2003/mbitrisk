<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/risk_level_method.php';

function assert_eq(string $expected, string $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected '{$expected}', got '{$actual}'\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// Likelihood mapping (canonical names)
assert_eq('High', map_likelihood_to_level(5), 'likelihood 5 → High');
assert_eq('High', map_likelihood_to_level(4), 'likelihood 4 → High');
assert_eq('Medium', map_likelihood_to_level(3), 'likelihood 3 → Medium');
assert_eq('Low', map_likelihood_to_level(2), 'likelihood 2 → Low');
assert_eq('Low', map_likelihood_to_level(1), 'likelihood 1 → Low');
assert_eq('Insignificant', map_likelihood_to_level(0), 'likelihood 0 → Insignificant');

// Method normalization
assert_eq('score', risk_level_method_normalize('score') ?? '', 'normalize score');
assert_eq('likelihood', risk_level_method_normalize('LIKELIHOOD') ?? '', 'normalize likelihood');
assert_eq('hybrid', risk_level_method_normalize('hybrid') ?? '', 'normalize hybrid');
assert_eq('matrix_likelihood', risk_level_method_normalize('matrix') ?? '', 'normalize legacy matrix');
assert_eq('', risk_level_method_normalize('invalid') ?? '', 'reject invalid method');

// Hybrid normalize
assert_eq('hybrid', risk_level_method_normalize('HYBRID') ?? '', 'normalize HYBRID uppercase');

// Likelihood floor (exact match, canonical names)
assert_eq('High', map_likelihood_to_floor(5) ?? '', 'L=5 floor High');
assert_eq('Medium', map_likelihood_to_floor(4) ?? '', 'L=4 floor Medium');
assert_eq('Low', map_likelihood_to_floor(3) ?? '', 'L=3 floor Low');
assert_eq('', map_likelihood_to_floor(2) ?? '', 'L=2 no floor');

$bands = get_likelihood_risk_level_mapping();
if (count($bands) < 3) {
    fwrite(STDERR, "FAIL default likelihood mapping has fewer than 3 bands\n");
    exit(1);
}
echo "OK default likelihood mapping structure\n";

// SQL band helpers (no DB)
assert_eq('0=1', sql_likelihood_band_where('Very High', 'L'), 'Very High band empty in likelihood mode');
assert_eq('(L) >= 4', sql_likelihood_band_where('High', 'L'), 'High band');
assert_eq('(L) = 3', sql_likelihood_band_where('Medium', 'L'), 'Medium band');

echo "All risk level method tests passed.\n";
