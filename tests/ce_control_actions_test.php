<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_control_actions.php';

function assert_eq($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

assert_eq(['planned', 'in_progress'], ce_control_actions_open_statuses(), 'open statuses');

assert_eq(0, ce_fraction_to_maturity_level(0.0), 'fraction 0 -> level 0');
assert_eq(1, ce_fraction_to_maturity_level(0.2), 'fraction 0.2 -> level 1');
assert_eq(2, ce_fraction_to_maturity_level(0.55), 'fraction 0.55 -> level 2');
assert_eq(3, ce_fraction_to_maturity_level(0.65), 'fraction 0.65 -> level 3');
assert_eq(5, ce_fraction_to_maturity_level(1.0), 'fraction 1 -> level 5');
assert_eq(5, ce_fraction_to_maturity_level(1.5), 'fraction clamped above 1');

echo "All CE control actions unit tests passed.\n";
