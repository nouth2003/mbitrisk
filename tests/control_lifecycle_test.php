<?php

declare(strict_types=1);

/**
 * Control Lifecycle Implementation Pack — unit tests (no DB required).
 */

require_once dirname(__DIR__) . '/includes/control_lifecycle.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';

function cl_assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function cl_assert_int(int $expected, int $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function cl_assert_float(float $expected, float $actual, string $label, float $eps = 0.0001): void
{
    if (abs($expected - $actual) > $eps) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// 1. Quick control created → no CE impact (OCE=0 contributes nothing when lifecycle aggregation uses OCE only)
cl_assert_true(control_lifecycle_enabled(), 'lifecycle enabled by default');

$row_oce_zero = [
    'control_id' => 1,
    'effectiveness_likelihood' => 0.0,
    'effectiveness_impact' => 0.0,
    'ce_design_percent' => 0.8,
    'de_l' => 0.8,
    'de_i' => 0.8,
];
cl_assert_float(0.0, ce_row_axis_aggregate_fraction($row_oce_zero, 'likelihood'), 'OCE=0 → no L aggregation');
cl_assert_float(0.0, ce_row_axis_aggregate_fraction($row_oce_zero, 'impact'), 'OCE=0 → no I aggregation');

// 2. Add control to risk → OCE = 0 (validate row flags)
$validation = control_lifecycle_validate_row([
    'ce_l' => 0.0,
    'ce_i' => 0.0,
    'de' => 0.5,
], ['lifecycle_status' => CL_LIFECYCLE_DRAFT]);
cl_assert_true($validation['oce_missing'], 'add control: OCE missing flag');
cl_assert_true($validation['draft'], 'add control: draft flag');
cl_assert_true($validation['de_without_oce'], 'DE without OCE highlighted');

// 3. Set OCE → CE updates (complementary product uses OCE fractions directly)
$row_oce_set = [
    'control_id' => 1,
    'effectiveness_likelihood' => 0.4,
    'effectiveness_impact' => 0.3,
];
cl_assert_float(0.4, ce_row_axis_aggregate_fraction($row_oce_set, 'likelihood'), 'OCE L used in aggregation');
cl_assert_float(0.3, ce_row_axis_aggregate_fraction($row_oce_set, 'impact'), 'OCE I used in aggregation');
$agg = ce_compute_aggregate_from_controls([$row_oce_set], 'likelihood');
cl_assert_float(0.4, $agg, 'single control CE_total L = OCE_L');

// 4. DE present but OCE missing → no CE change
cl_assert_float(0.0, ce_row_axis_aggregate_fraction($row_oce_zero, 'likelihood'), 'DE present, OCE missing → no L change');

// 5. completeness_score calculation
$partial = calculate_control_completeness([
    'control_owner' => 5,
    'desired_frequency' => 0,
    'evidence_required' => 0,
    'description' => 'Short',
    'family' => 0,
    'control_type_ids' => '',
    'ce_design_percent' => 0.5,
]);
cl_assert_int(40, $partial, 'partial completeness: owner+DE only');

$full = calculate_control_completeness([
    'control_owner' => 5,
    'desired_frequency' => 2,
    'evidence_required' => 1,
    'description' => 'A sufficiently long description for scoring.',
    'family' => 3,
    'control_type_ids' => '1',
    'ce_design_percent' => 0.75,
]);
cl_assert_true($full >= 80, 'full metadata → score >= 80');

// 6. governance_ready toggle (score threshold)
cl_assert_true($full >= 80, 'governance_ready threshold met');
cl_assert_true($partial < 80, 'governance_ready threshold not met for partial');

// suggest_OCE never auto-applies
$suggest = suggest_OCE(0, 0, 'current');
cl_assert_true(($suggest['auto_apply'] ?? true) === false, 'suggest_OCE auto_apply=false');
cl_assert_true(isset($suggest['OCE_L']) && isset($suggest['OCE_I']), 'suggest_OCE returns OCE pair');

echo "All control lifecycle tests passed.\n";
