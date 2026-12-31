<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_implicit_controls.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_near(float $a, float $b, string $label, float $eps = 1e-6): void
{
    if (abs($a - $b) > $eps) {
        fwrite(STDERR, "FAIL {$label} (got {$a}, expected {$b})\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

$derived = ce_import_derive_ce_from_levels(5, 4, 3, 2);
assert_near($derived['el'], 0.4, 'derive CE L from 5→3');
assert_near($derived['ei'], 0.5, 'derive CE I from 4→2');
assert_true($derived['method'] === 'risk_reduction', 'derivation method');

$none = ce_import_derive_ce_from_levels(3, 3, 3, 3);
assert_near($none['el'], 0.0, 'no reduction L');
assert_near($none['ei'], 0.0, 'no reduction I');

$row = [
    'ce_el_fraction' => 0.65,
    'ce_ei_fraction' => 0.55,
    'ce_level_l' => 4,
    'ce_level_i' => 4,
];
$manual = ce_import_resolve_ce_values(0, $row);
assert_near($manual['el'], 0.65, 'manual CE L from import column');
assert_near($manual['ei'], 0.55, 'manual CE I from import column');
assert_true($manual['method'] === 'import_column', 'manual method');

$row2 = [
    'likelihood' => 5,
    'impact' => 5,
    'current_likelihood' => 2,
    'current_impact' => 3,
];
$from_row = ce_import_resolve_ce_values(0, $row2);
assert_near($from_row['el'], 0.6, 'resolve CE L from row scores');
assert_near($from_row['ei'], 0.4, 'resolve CE I from row scores');

assert_near(CE_IMPLICIT_DE_FRACTION, 1.0, 'implicit DE is 1.0');

echo "All implicit control tests passed.\n";
