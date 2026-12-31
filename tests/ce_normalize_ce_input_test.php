<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_likelihood_impact.php';

function assert_ce_eq($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// Option 3: scalar current
$scalar = normalizeCeInput(['ce_current' => 0.6]);
assert_ce_eq('scalar', $scalar['current']['source'], 'scalar current source');
assert_ce_eq(0.6, $scalar['current']['ce_likelihood'], 'scalar current L');
assert_ce_eq(0.6, $scalar['current']['ce_impact'], 'scalar current I');
assert_ce_eq(null, $scalar['target'], 'no target');

// Option 2: decomposed current
$decomposed = normalizeCeInput(['ce_likelihood' => 0.5, 'ce_impact' => 0.7]);
assert_ce_eq('decomposed', $decomposed['current']['source'], 'decomposed source');
assert_ce_eq(0.5, $decomposed['current']['ce_likelihood'], 'decomposed L');
assert_ce_eq(0.7, $decomposed['current']['ce_impact'], 'decomposed I');

// Option 2: one side only → symmetric fill
$one_side = normalizeCeInput(['ce_likelihood' => 40]);
assert_ce_eq(0.4, $one_side['current']['ce_likelihood'], 'one side L');
assert_ce_eq(0.4, $one_side['current']['ce_impact'], 'one side I filled');

// Target: scalar + decomposed
$target_scalar = normalizeCeInput(['ce_target' => 0.25]);
assert_ce_eq(0.25, $target_scalar['target']['ce_likelihood'], 'target scalar L');
assert_ce_eq('scalar', $target_scalar['target']['source'], 'target scalar source');

$target_li = normalizeCeInput(['ce_target_likelihood' => 0.3, 'ce_target_impact' => 0.8]);
assert_ce_eq(0.3, $target_li['target']['ce_likelihood'], 'target L');
assert_ce_eq(0.8, $target_li['target']['ce_impact'], 'target I');
assert_ce_eq('decomposed', $target_li['target']['source'], 'target decomposed source');

// UI row: effectiveness_* + scalar fallback
$ui_row = normalizeCeInput(['ce_current' => 0.55]);
assert_ce_eq(0.55, $ui_row['current']['ce_likelihood'], 'ui scalar maps to canonical L');

echo "All normalizeCeInput tests passed.\n";
