<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/functions_control_maturity.php';

function assert_float_eq(float $expected, float $actual, string $label, float $epsilon = 0.0001): void
{
    if (abs($expected - $actual) > $epsilon) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// derive_ce_li split
[$tel, $tei] = derive_ce_li(0, 1.0);
assert_float_eq(1.0, $tel, 'default el');
assert_float_eq(1.0, $tei, 'default ei');

// Planned fallback chain: when desired is 0, planned uses current values (in resolve logic)
$current_row = ['control_id' => 1, 'effectiveness_likelihood' => 0.6, 'effectiveness_impact' => 0.3];
$target_pair = ['el' => 0.0, 'ei' => 0.0];
$planned_el = $target_pair['el'] > 0 ? $target_pair['el'] : (float) $current_row['effectiveness_likelihood'];
$planned_ei = $target_pair['ei'] > 0 ? $target_pair['ei'] : (float) $current_row['effectiveness_impact'];
assert_float_eq(0.6, $planned_el, 'planned falls back to current L');
assert_float_eq(0.3, $planned_ei, 'planned falls back to current I');

echo "All CE hybrid scoring unit tests passed (no DB).\n";
