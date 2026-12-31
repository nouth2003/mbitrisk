<?php

declare(strict_types=1);

/**
 * Target Gap Engine — unit assertions (residual GAP_total model).
 *
 * Run: php tests/ce_target_gap_engine_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_target_gap_engine.php';

$failures = 0;

function tg_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

function tg_assert_near(float $a, float $b, string $label, float $eps = 1e-6): void
{
    tg_assert(abs($a - $b) <= $eps, $label);
}

// Status classification (axis + residual total)
tg_assert(ce_target_gap_classify_status(0.0, 0.0, 0.0) === 'on_track', 'zero gap → on_track');
tg_assert(ce_target_gap_classify_status(0.03, 0.02, 0.03) === 'under_control', 'small gap → under_control');
tg_assert(ce_target_gap_classify_status(0.10, 0.08, 0.10) === 'at_risk', 'medium gap → at_risk');
tg_assert(ce_target_gap_classify_status(0.20, 0.05, 0.20) === 'critical_gap', 'large gap → critical_gap');

// Combined CE scalar (display only — not used for GAP_total)
$total = ce_target_gap_ce_total_scalar(0.5, 0.5);
tg_assert($total > 0.7 && $total < 0.8, 'combined CE scalar in expected range');

// Case 1: CE_current = 0.5, CE_target = 0.8 → significant residual gap
$case1 = ce_target_gap_compute_residual_gap(0.5, 0.5, 0.8, 0.8);
tg_assert_near(0.25, $case1['current'], 'case1 residual_current = 0.25');
tg_assert_near(0.04, $case1['target'], 'case1 residual_target = 0.04');
tg_assert_near(0.21, $case1['total'], 'case1 GAP_total = 0.21 (significant)');
tg_assert($case1['total'] > 0.15, 'case1 GAP_total is significant');
tg_assert_near(0.84, $case1['total_pct'], 'case1 GAP_total_pct ≈ 84%');

// Case 2: CE_current == CE_target → GAP_total = 0
$case2 = ce_target_gap_compute_residual_gap(0.6, 0.4, 0.6, 0.4);
tg_assert_near(0.0, $case2['total'], 'case2 equal CE → GAP_total = 0');
tg_assert_near(0.0, $case2['total_pct'], 'case2 equal CE → GAP_total_pct = 0');

// Case 3: CE_current > CE_target → GAP_total clamped to 0
$case3 = ce_target_gap_compute_residual_gap(0.9, 0.9, 0.5, 0.5);
tg_assert_near(0.0, $case3['total'], 'case3 current exceeds target → GAP_total = 0');
tg_assert($case3['total'] >= 0.0, 'case3 GAP_total >= 0');

// GAP_total always non-negative
$case4 = ce_target_gap_compute_residual_gap(0.0, 0.0, 1.0, 1.0);
tg_assert($case4['total'] >= 0.0, 'GAP_total always >= 0');

// Linear CE subtraction would give 0.75 - 0.96 = -0.21 (wrong); residual model differs
$linear_wrong = ce_target_gap_ce_total_scalar(0.5, 0.5) - ce_target_gap_ce_total_scalar(0.8, 0.8);
$residual_right = ce_target_gap_compute_residual_gap(0.5, 0.5, 0.8, 0.8)['total'];
tg_assert(abs($linear_wrong - $residual_right) > 0.1, 'residual GAP_total differs from linear CE subtraction');

echo $failures === 0 ? "\nAll target gap engine tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures > 0 ? 1 : 0);
