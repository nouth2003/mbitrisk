<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_aggregation.php';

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

$c1 = ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5];
$c2 = ['control_id' => 2, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5];

// Safeguarded product (ρ=0.7 + soft dampening) — below naive complementary 0.75
$combined = ce_aggregation_product_combine([$c1, $c2], 'likelihood');
assert_true($combined > 0.0 && $combined < 0.75, 'product combine two 50% safeguarded');
assert_near($combined, 0.51225937804582, 'product combine two 50% value');

$simple = ce_build_aggregation_breakdown([$c1, $c2], 'likelihood');
assert_true($simple['mode'] === 'simple', 'no group uses simple mode');
assert_near($simple['total'], $combined, 'simple breakdown total');
assert_true(isset($simple['CE_total_raw'], $simple['correlation_factor'], $simple['dampening_applied']), 'breakdown meta fields');

// Phase 3-4: weighted groups — each group single 0.5 → 0.35 after ρ; equal weights → 0.35
$g1 = ['control_id' => 1, 'control_group' => 'Access', 'control_group_weight' => 0.5, 'effectiveness_likelihood' => 0.5];
$g2 = ['control_id' => 2, 'control_group' => 'Ops', 'control_group_weight' => 0.5, 'effectiveness_likelihood' => 0.5];
assert_near(ce_aggregation_weighted_group_total([$g1, $g2], 'likelihood'), 0.35, 'weighted group total');

$parsed = ce_control_group_parse_from_input(['control_group' => ' IAM ', 'control_group_weight' => '40']);
assert_true($parsed['control_group'] === 'IAM', 'trim control group');
assert_near((float) $parsed['control_group_weight'], 0.4, 'parse weight percent');

assert_true(function_exists('ce_compute_aggregate_from_controls_grouped'), 'grouped aggregate exists');

echo "All CE aggregation tests passed.\n";
