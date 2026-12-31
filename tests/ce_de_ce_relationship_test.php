<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_de_ce_relationship.php';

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

assert_near(ce_de_ce_compute_effective(0.5, 0.2), 0.1, 'DE x CE');
assert_near(ce_de_ce_compute_effective(0.5, 0.8), 0.4, 'DE x CE high CE');
assert_near(ce_de_ce_compute_effective(0.0, 0.8), 0.8, 'DE zero uses CE only');
assert_near(ce_de_ce_compute_effective(0.0, 1.0), 1.0, 'DE zero with max CE');

$row = [
    'control_id' => 1,
    'de_l' => 0.5,
    'de_i' => 0.5,
    'effectiveness_likelihood' => 0.4,
    'effectiveness_impact' => 0.6,
];

$assess = ce_de_ce_row_assessment($row);
assert_near($assess['effective_l'], 0.2, 'assessment effective L');
assert_near($assess['effective_i'], 0.3, 'assessment effective I');
assert_true($assess['exceeds_i'], 'CE impact exceeds DE');

$split_row = [
    'control_id' => 3,
    'de_l' => 0.6,
    'de_i' => 0.4,
    'effectiveness_likelihood' => 0.5,
    'effectiveness_impact' => 0.5,
];
$split_assess = ce_de_ce_row_assessment($split_row);
assert_near($split_assess['effective_l'], 0.3, 'split DE_L x CE_L');
assert_near($split_assess['effective_i'], 0.2, 'split DE_I x CE_I');

$legacy_row = [
    'control_id' => 4,
    'ce_design_percent' => 0.7,
    'effectiveness_likelihood' => 0.5,
    'effectiveness_impact' => 0.5,
];
$legacy_assess = ce_de_ce_row_assessment($legacy_row);
assert_near($legacy_assess['de_l'], 0.7, 'legacy fills DE_L');
assert_near($legacy_assess['de_i'], 0.7, 'legacy fills DE_I');

$zero_de_row = [
    'control_id' => 2,
    'de_l' => 0.0,
    'de_i' => 0.0,
    'effectiveness_likelihood' => 0.9,
    'effectiveness_impact' => 0.85,
];
$zero_assess = ce_de_ce_row_assessment($zero_de_row);
assert_true($zero_assess['de_zero_l'] && $zero_assess['de_zero_i'], 'DE zero flags per axis');
assert_near($zero_assess['effective_l'], 0.9, 'DE zero effective L uses CE');
assert_near($zero_assess['effective_i'], 0.85, 'DE zero effective I uses CE');
assert_near(ce_de_ce_row_effective_for_scoring($zero_de_row, 'likelihood'), 0.9, 'scoring L passthrough when DE_L zero');

if (function_exists('ce_de_ce_relationship_enabled') && ce_de_ce_relationship_enabled()) {
    require_once dirname(__DIR__) . '/includes/ce_aggregation.php';
    $c = ['control_id' => 1, 'de_l' => 0.5, 'de_i' => 0.5, 'effectiveness_likelihood' => 0.5, 'status' => 'current'];
    assert_near(ce_aggregation_row_fraction($c, 'likelihood'), 0.25, 'aggregation uses effective');
    $c_zero = ['control_id' => 2, 'de_l' => 0.0, 'de_i' => 0.0, 'effectiveness_likelihood' => 0.9, 'status' => 'current'];
    assert_near(ce_aggregation_row_fraction($c_zero, 'likelihood'), 0.9, 'aggregation CE when DE_L zero');
    echo "OK integration with aggregation enabled\n";
} else {
    echo "OK integration skipped (DB columns not present in CLI)\n";
}

echo "All DE/CE relationship tests passed.\n";
