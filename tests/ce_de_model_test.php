<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/ce_de_model.php';

function assert_eq($label, $expected, $actual): void
{
    if ($expected !== $actual && (string) $expected !== (string) $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . var_export($expected, true) . ' got ' . var_export($actual, true) . PHP_EOL);
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_float_eq($label, $expected, $actual, float $eps = 0.0001): void
{
    if (abs($expected - $actual) > $eps) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected} got {$actual}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// 1. Scalar DE only
assert_float_eq('scalar only', 0.6, ce_resolve_design_effectiveness([
    'design_effectiveness' => 0.6,
]));

// 2. DE_L/I only → average backfill
assert_float_eq('split average', 0.65, ce_resolve_design_effectiveness([
    'de_l' => 0.7,
    'de_i' => 0.6,
]));

// 3. Scalar takes precedence when axes are equal (legacy duplicate storage)
assert_float_eq('scalar wins default', 0.5, ce_resolve_design_effectiveness([
    'ce_design_percent' => 0.5,
    'de_l' => 0.5,
    'de_i' => 0.5,
]));

// 4. Advanced mode uses axis average
assert_float_eq('advanced split', 0.55, ce_resolve_design_effectiveness([
    'de_advanced' => '1',
    'ce_design_percent' => 0.5,
    'de_l' => 0.6,
    'de_i' => 0.5,
]));

// 5. Normalize default clears split
$norm = ce_de_normalize_control_save([
    'design_effectiveness' => 0.4,
    'de_l' => 0.8,
    'de_i' => 0.9,
    'de_advanced' => '0',
]);
assert_eq('normalize clears split keys', null, $norm['de_l'] ?? null);

echo "All ce_de_model tests passed.\n";
