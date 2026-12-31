<?php

declare(strict_types=1);

/**
 * Hybrid map_hybrid() checks against live risk_levels thresholds (requires DB).
 * Run: php tests/risk_level_method_hybrid_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';

function hybrid_assert_eq(string $expected, string $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected '{$expected}', got '{$actual}'\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

$levels = get_risk_levels();
$by_name = [];
foreach ($levels as $level) {
    $by_name[$level['name']] = (float) $level['value'];
}

// Typical CE thresholds: Very High 20, High 12, Medium 4, Low 2 (from DB)
hybrid_assert_eq('High', map_hybrid(null, 5, 8), 'L=5 (floor High) + score 8 → at least High');
hybrid_assert_eq('Very High', map_hybrid(null, 5, 25), 'L=5 + score 25 → Very High from score');
hybrid_assert_eq('Very High', map_hybrid(null, 1, 22), 'L=1 (no floor) + score 22 → Very High from score');

$score5 = map_score_to_level(5);
$hybrid_l4_s5 = map_hybrid(null, 4, 5);
$expected_l4_s5 = max_severity($score5, map_likelihood_to_floor(4));
hybrid_assert_eq($expected_l4_s5, $hybrid_l4_s5, 'L=4 floor Medium + score 5 matches max(score, floor)');

hybrid_assert_eq('High', max_severity('Low', 'High'), 'max_severity Low vs High');
hybrid_assert_eq('Low', max_severity('Low', null), 'max_severity Low vs null');

echo "All hybrid integration tests passed.\n";

