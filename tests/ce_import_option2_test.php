<?php

declare(strict_types=1);

/**
 * P2.5 import Option 2: legacy CE→OCE, optional DE, preview CE via SSOT formula.
 * Run: php tests/ce_import_option2_test.php
 */

require_once dirname(__DIR__) . '/includes/ce_import_option2.php';
require_once dirname(__DIR__) . '/includes/ce_compute_ce.php';

function assert_eq($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_float_eq(float $expected, ?float $actual, string $label, float $eps = 1e-9): void
{
    if ($actual === null || abs($expected - $actual) > $eps) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got " . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// Mode detection: Direct Exposure `de` alone is NOT Option 2
assert_eq('LEGACY_CE', ce_import_detect_option2_mode(['de' => 'Direct Exposure', 'ce_likelihood' => 'CE Likelihood']), 'legacy headers');
assert_eq('NEW_OPTION_2', ce_import_detect_option2_mode(['design_effectiveness' => 'DE', 'oce_likelihood' => 'OCE_L']), 'option2 headers');
assert_eq('NEW_OPTION_2', ce_import_detect_option2_mode(['oce_l' => 'OCE_L', 'oce_i' => 'OCE_I']), 'oce-only headers');

// Case 1 — Legacy file: CE_L → OCE, DE null → preview CE = OCE
$legacy = ce_import_apply_option2_input_layer([
    'ce_likelihood' => 0.6,
    'ce_impact' => 0.6,
]);
assert_eq('LEGACY_CE', $legacy['mode'], 'case1 mode');
assert_eq(null, $legacy['design_effectiveness'], 'case1 DE null');
$preview = ce_import_preview_computed_ce_current($legacy['row']);
assert_float_eq(0.6, $preview['oce_l'], 'case1 OCE_L');
assert_float_eq(0.6, $preview['ce_l'], 'case1 CE_L = OCE (DE missing)');

// Case 2 — New file: DE=0.5, OCE_L=0.6 → CE_L = 1-(1-0.5)*(1-0.6) = 0.8
$enhanced = ce_import_apply_option2_input_layer([
    'design_effectiveness' => 0.5,
    'oce_likelihood' => 0.6,
    'oce_impact' => 0.6,
]);
assert_eq('NEW_OPTION_2', $enhanced['mode'], 'case2 mode');
assert_float_eq(0.5, $enhanced['design_effectiveness'], 'case2 DE');
assert_float_eq(0.6, (float) $enhanced['row']['ce_likelihood'], 'case2 OCE mapped to ce_likelihood');
$preview2 = ce_import_preview_computed_ce_current($enhanced['row']);
assert_float_eq(0.8, $preview2['ce_l'], 'case2 CE_L = 0.8');
assert_float_eq(0.6, $preview2['oce_l'], 'case2 OCE unchanged');

// Soft warning: DE high / OCE low
$warn = ce_import_apply_option2_input_layer([
    'design_effectiveness' => 0.9,
    'ce_likelihood' => 0.2,
    'ce_impact' => 0.2,
]);
$joined = implode(' | ', $warn['warnings']);
if (strpos($joined, 'Design strong but operation weak') === false) {
    fwrite(STDERR, "FAIL soft warning missing: {$joined}\n");
    exit(1);
}
echo "OK soft DE/OCE warning\n";

echo "All ce_import_option2 tests passed.\n";
