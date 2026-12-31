<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_risk_control_snapshot.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_near(float $a, float $b, string $label, float $eps = 0.0001): void
{
    if (abs($a - $b) > $eps) {
        fwrite(STDERR, "FAIL {$label} (got {$a}, expected {$b})\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// CASE 1: CE normalization accepts 0–100 percent
assert_near(ce_snapshot_normalize_ce_fraction(75), 0.75, 'CASE 1: percent to fraction');
assert_near(ce_snapshot_normalize_ce_fraction(0.4), 0.4, 'CASE 1b: fraction unchanged');

// CASE 2: CE normalization clamps
assert_near(ce_snapshot_normalize_ce_fraction(150), 1.0, 'CASE 2: clamp high');
assert_near(ce_snapshot_normalize_ce_fraction(-5), 0.0, 'CASE 2b: clamp low');

// CASE 3: Mutation guard returns null without review_cycles module on invalid id
assert_true(ce_risk_current_controls_mutation_blocked(0) === null, 'CASE 3: no block for invalid risk id');

echo "All control snapshot unit tests passed.\n";
