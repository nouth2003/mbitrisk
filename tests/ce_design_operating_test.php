<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_design_operating.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

assert_true(function_exists('ce_design_get_control_percent'), 'ce_design_get_control_percent exists');
assert_true(function_exists('ce_scoring_resolve_controls'), 'ce_scoring_resolve_controls exists');

$norm = ce_design_normalize_source('maturity');
assert_true($norm === CE_SOURCE_INHERITED, 'maturity maps to inherited');

$norm2 = ce_design_normalize_source('manual_percent');
assert_true($norm2 === CE_SOURCE_MANUAL, 'manual_percent maps to manual');

$row = ['effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.3, 'ce_design_percent' => 0.9];
$op = ce_operating_fraction_for_dimension($row, 'likelihood');
assert_true(abs($op - 0.5) < 1e-6, 'scoring uses EL not design');

echo "All CE design/operating tests passed.\n";
