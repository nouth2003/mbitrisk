<?php

declare(strict_types=1);

/**
 * P3 control library normalization — pure-logic tests (no DB).
 * Run: php tests/ce_control_normalization_test.php
 */

require_once dirname(__DIR__) . '/includes/ce_control_normalization.php';
require_once dirname(__DIR__) . '/includes/ce_compute_ce.php';

function assert_eq($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// Name normalize
assert_eq('access control', ce_p3_normalize_control_name('  Access Control  '), 'normalize name');
assert_eq('', ce_p3_normalize_control_name('   '), 'empty name');

// DE conflict detection
assert_true(!ce_p3_de_values_conflict(null, 0.5), 'no conflict when existing null');
assert_true(!ce_p3_de_values_conflict(0.5, null), 'no conflict when incoming null');
assert_true(!ce_p3_de_values_conflict(0.5, 0.5), 'no conflict when equal');
assert_true(!ce_p3_de_values_conflict(0.5, 0.50005), 'no conflict within eps');
assert_true(ce_p3_de_values_conflict(0.7, 0.5), 'conflict 0.7 vs 0.5');

// Case 3 — Legacy: DE missing → CE = OCE
$legacy = ce_compute_control_effectiveness(0.0, 0.6, 0.4);
assert_eq(0.6, $legacy['likelihood'], 'legacy CE_L = OCE_L when DE=0');
assert_eq(0.4, $legacy['impact'], 'legacy CE_I = OCE_I when DE=0');

// Shared definition DE update affects CE for every instance mathematically
$de = 0.5;
$oce_a = 0.6; // risk A
$oce_b = 0.2; // risk B
$ce_a = ce_compute_control_effectiveness($de, $oce_a, $oce_a);
$ce_b = ce_compute_control_effectiveness($de, $oce_b, $oce_b);
assert_eq(0.8, $ce_a['likelihood'], 'shared DE: risk A CE');
assert_eq(0.6, $ce_b['likelihood'], 'shared DE: risk B CE');

// After DE update 0.5 → 0.7, both instances recompute from same DE
$de2 = 0.7;
$ce_a2 = ce_compute_control_effectiveness($de2, $oce_a, $oce_a);
$ce_b2 = ce_compute_control_effectiveness($de2, $oce_b, $oce_b);
// CE_A = 1-(1-0.7)*(1-0.6) = 1-0.3*0.4 = 0.88
assert_eq(0.88, $ce_a2['likelihood'], 'DE update affects risk A');
// CE_B = 1-(1-0.7)*(1-0.2) = 1-0.3*0.8 = 0.76
assert_eq(0.76, $ce_b2['likelihood'], 'DE update affects risk B');

echo "All ce_control_normalization tests passed.\n";
