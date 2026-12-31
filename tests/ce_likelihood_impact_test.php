<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/ce_likelihood_impact.php';
require_once __DIR__ . '/../includes/ce_de_ce_relationship.php';

function assert_true_li(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
    echo "OK: {$msg}\n";
}

$row = ce_row_apply_legacy_operating_ce([
    'effectiveness_likelihood' => 0.0,
    'effectiveness_impact' => 0.0,
    'ce_operating_percent' => 0.8,
]);
assert_true_li(abs($row['effectiveness_likelihood'] - 0.8) < 0.001, 'legacy operating fills CE_L');
assert_true_li(abs($row['effectiveness_impact'] - 0.8) < 0.001, 'legacy operating fills CE_I');

$row2 = ce_row_apply_legacy_operating_ce([
    'effectiveness_likelihood' => 0.6,
    'effectiveness_impact' => 0.0,
]);
assert_true_li(abs($row2['effectiveness_impact'] - 0.6) < 0.001, 'single-axis L copies to I');

$assess = ce_de_ce_row_assessment([
    'control_id' => 1,
    'ce_design_percent' => 0.5,
    'effectiveness_likelihood' => 0.8,
    'effectiveness_impact' => 0.4,
], 'current');
assert_true_li(abs($assess['effective_l'] - 0.4) < 0.001, 'effective_L = DE × CE_L');
assert_true_li(abs($assess['effective_i'] - 0.2) < 0.001, 'effective_I = DE × CE_I');
assert_true_li($assess['exceeds_l'] === true, 'CE_L > DE warns');
assert_true_li($assess['exceeds_i'] === false, 'CE_I <= DE ok');

echo "ce_likelihood_impact_test passed.\n";
