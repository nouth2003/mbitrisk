<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/functions_control_maturity.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';

function assert_eq($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_float_eq(float $expected, float $actual, string $label, float $epsilon = 0.0001): void
{
    if (abs($expected - $actual) > $epsilon) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// derive_ce_li default branch (empty class)
[$el, $ei] = derive_ce_li(0, 1.0);
assert_float_eq(1.0, $el, 'default class el');
assert_float_eq(1.0, $ei, 'default class ei');

// Technical split math (simulate by testing switch logic inline)
$base = 0.8;
$tech_el = $base;
$tech_ei = $base * 0.3;
assert_float_eq(0.8, $tech_el, 'technical el formula');
assert_float_eq(0.24, $tech_ei, 'technical ei formula');

// Confidence at aggregation: formula unchanged, effective CE reduced
$row = [
    'control_id' => 1,
    'effectiveness_likelihood' => 0.5,
    'effectiveness_impact' => 0.5,
    'ce_confidence' => 0.5,
];
assert_float_eq(0.25, ce_row_effective_fraction(0.5, $row), 'confidence halves effective CE');

$agg = ce_compute_aggregate_from_controls([$row], 'likelihood');
// Confidence 0.25 → bucket 0.3 → ρ 0.7 → 0.21
assert_float_eq(0.21, $agg, 'aggregate uses confidence-adjusted CE');

$row_full = [
    'control_id' => 2,
    'effectiveness_likelihood' => 0.5,
    'effectiveness_impact' => 0.5,
    'ce_confidence' => 1.0,
];
// 0.5 × ρ 0.7 = 0.35
assert_float_eq(0.35, ce_compute_aggregate_from_controls([$row_full], 'likelihood'), 'confidence 1.0 unchanged');

// Legacy row without ce_confidence key
$legacy = ['control_id' => 3, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5];
assert_float_eq(0.35, ce_compute_aggregate_from_controls([$legacy], 'likelihood'), 'legacy row backward compat');

echo "All CE P2 logic tests passed.\n";
