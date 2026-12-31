<?php

declare(strict_types=1);

/**
 * L/I → CE migration — OCE derivation and snap fidelity tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_li_to_ce_migration_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_li_to_ce_migration.php';
require_once dirname(__DIR__) . '/includes/ce_layered_3d_matrix.php';

function clm_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function clm_assert_float(float $expected, float $actual, string $label, float $eps = 1e-4): void
{
    clm_assert(abs($expected - $actual) <= $eps, "{$label} (expected {$expected}, got {$actual})");
}

// Edge: L0 = 0 path → CE = 0
$linear = ce_li_migration_derive_oce_linear(0, 5, 3, 2);
clm_assert_float(0.0, $linear['oce_l'], 'L0=0 → OCE_L=0');

// Lc > L0 → clamp CE = 0
$linear2 = ce_li_migration_derive_oce_linear(3, 4, 5, 2);
clm_assert_float(0.0, $linear2['oce_l'], 'Lc > L0 → OCE_L=0');

// Lc = L0 → OCE = 0
$oce_same = ce_li_migration_derive_oce(4, 4, 4, 4);
clm_assert_float(0.0, $oce_same['oce_l'], 'Lc = L0 → OCE_L=0');
clm_assert_float(0.0, $oce_same['oce_i'], 'Ic = I0 → OCE_I=0');

// Snap-aware: verify rebuild matches discrete L/I
$cases = [
    [5, 5, 3, 3],
    [5, 4, 2, 2],
    [5, 5, 1, 1],
    [4, 3, 2, 2],
    [3, 3, 1, 1],
];

foreach ($cases as [$l0, $i0, $lc, $ic]) {
    $oce = ce_li_migration_derive_oce($l0, $i0, $lc, $ic);
    if (!function_exists('ce_build_leg')) {
        require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
    }
    $leg = ce_build_leg($l0, $i0, $oce['oce_l'], $oce['oce_i'], true);
    clm_assert((int) $leg['L'] === $lc, "snap L {$l0}/{$lc} oce={$oce['oce_l']}");
    clm_assert((int) $leg['I'] === $ic, "snap I {$i0}/{$ic} oce={$oce['oce_i']}");
}

clm_assert(function_exists('ce_li_migration_run'), 'ce_li_migration_run exists');
clm_assert(function_exists('ce_li_migration_audit_drift'), 'audit exists');

if (ce_li_migration_schema_ready()) {
    $pseudo = ce_li_migration_get_or_create_pseudo_control();
    clm_assert($pseudo > 0, 'pseudo control id > 0');
} else {
    fwrite(STDOUT, "SKIP: ce_migrated column not present (upgrade 20260745-001)\n");
}

fwrite(STDOUT, "All L/I → CE migration tests passed.\n");
