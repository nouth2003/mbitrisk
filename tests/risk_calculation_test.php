<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/risk_calculation.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
require_once dirname(__DIR__) . '/includes/risk_li_audit.php';

function assert_float_eq(float $expected, float $actual, string $label, float $eps = 0.001): void
{
    if (abs($expected - $actual) > $eps) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function rv_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

// Canonical formula
assert_float_eq(25.0, calculateRisk(5, 5), 'calculateRisk 5×5');
assert_float_eq(12.0, calculateRisk(3, 4), 'calculateRisk 3×4');
assert_float_eq(0.0, calculateRisk(0, 5), 'calculateRisk invalid L');

// No normalization in display scale
assert_float_eq(20.0, ce_score_to_display_scale(20.0), 'display scale passthrough 20');
assert_float_eq(25.0, ce_score_to_display_scale(30.0), 'display scale clamp max 25');

// Heatmap helper uses raw scale
assert_float_eq(20.0, calculate_risk_score(4, 5), 'calculate_risk_score 4×5');

// Legacy detection
assert_float_eq(1.0, risk_score_may_be_legacy_normalized(8.0) ? 1.0 : 0.0, 'legacy detect 8');
assert_float_eq(0.0, risk_score_may_be_legacy_normalized(15.0) ? 1.0 : 0.0, 'legacy reject 15');

// Risk level bands (1–25 matrix)
assert_float_eq(1.0, riskLevel(20.0) === 'Rất cao' ? 1.0 : 0.0, 'riskLevel 20');
assert_float_eq(1.0, riskLevel(12.0) === 'Cao' ? 1.0 : 0.0, 'riskLevel 12');
assert_float_eq(1.0, riskLevel(5.0) === 'Trung bình' ? 1.0 : 0.0, 'riskLevel 5');
assert_float_eq(1.0, riskLevel(4.0) === 'Thấp' ? 1.0 : 0.0, 'riskLevel 4');

rv_assert(function_exists('risk_calculation_get_scores_bulk'), 'bulk scores helper exists');
rv_assert(function_exists('compare_scores_consistency'), 'compare_scores_consistency exists');
rv_assert(function_exists('risk_calculation_strip_import_score_injection'), 'strip import score injection exists');
rv_assert(function_exists('risk_calculation_refresh_after_li_update'), 'refresh after LI update exists');
rv_assert(function_exists('risk_calculation_persist_risks_score_cache'), 'risks score cache helper exists');
rv_assert(function_exists('risk_calculation_version_guard'), 'version guard exists');
rv_assert(function_exists('risk_li_audit_log_write'), 'L/I audit log write exists');
rv_assert(defined('RISK_CALCULATION_VERSION') && RISK_CALCULATION_VERSION === 'v1', 'RISK_CALCULATION_VERSION is v1');

$import_row = ['likelihood' => 3, 'impact' => 4, 'calculated_risk' => 99, 'mitigation_percent' => 50];
$rejected = risk_calculation_strip_import_score_injection($import_row);
rv_assert(in_array('calculated_risk', $rejected, true), 'strip rejects calculated_risk');
rv_assert(in_array('mitigation_percent', $rejected, true), 'strip rejects mitigation_percent');
rv_assert(!array_key_exists('calculated_risk', $import_row), 'calculated_risk removed from row');

rv_assert(function_exists('risk_ssot_residual_risk_sql_expr'), 'ssot residual sql expr exists');
$expr = risk_ssot_residual_risk_sql_expr('a');
rv_assert(strpos($expr, 'mitigation_percent') === false, 'ssot expr has no mitigation_percent');

echo "All risk calculation tests passed.\n";
