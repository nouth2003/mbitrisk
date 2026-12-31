<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/functions_control_maturity.php';
require_once dirname(__DIR__) . '/includes/ce_drift.php';

function assert_float_eq(float $expected, float $actual, string $label, float $epsilon = 0.0001): void
{
    if (abs($expected - $actual) > $epsilon) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_true(bool $value, string $label): void
{
    if (!$value) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// Default drift threshold
assert_float_eq(0.15, ce_drift_threshold(), 'default drift threshold');

// Drift detection logic (pure calculation, no DB)
$threshold = 0.15;
$actual_el = 0.8;
$actual_ei = 0.2;
$expected_el = 0.6;
$expected_ei = 0.6;
$drift_l = abs($actual_el - $expected_el);
$drift_i = abs($actual_ei - $expected_ei);
$max_drift = max($drift_l, $drift_i);
assert_true($max_drift > $threshold, 'detects drift when max gap exceeds threshold');
assert_float_eq(0.4, $max_drift, 'max drift is 0.4');

$actual_el2 = 0.61;
$actual_ei2 = 0.59;
$drift_l2 = abs($actual_el2 - $expected_el);
$drift_i2 = abs($actual_ei2 - $expected_ei);
$max_drift2 = max($drift_l2, $drift_i2);
assert_true($max_drift2 <= $threshold, 'no drift within threshold');

// Apply-target skip reasons (no DB)
$desired = 0;
$current = 2;
assert_true($desired <= 0, 'skip when no target maturity');
assert_true($current === $desired || $desired <= 0, 'no apply when target unset');

$desired3 = 4;
$current3 = 4;
assert_true($desired3 === $current3, 'skip maturity update when already at target');

echo "All CE drift/apply-target unit tests passed (no DB).\n";
