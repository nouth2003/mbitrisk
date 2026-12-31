<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_scale.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

assert_true(ce_scale_level_from_percent(0.05) === 1, '5% → level 1 (Ineffective)');
assert_true(ce_scale_level_from_percent(0.10) === 1, '10% → level 1');
assert_true(ce_scale_level_from_percent(0.20) === 2, '20% → level 2 (Very Low)');
assert_true(ce_scale_level_from_percent(0.40) === 3, '40% → level 3 (Partial)');
assert_true(ce_scale_level_from_percent(0.60) === 4, '60% → level 4 (Largely Effective)');
assert_true(ce_scale_level_from_percent(0.85) === 5, '85% → level 5 (Highly Effective)');

$p2 = ce_scale_parse_input(72);
assert_true(abs($p2['percent'] - 0.72) < 1e-6 && $p2['level'] === 5, '72% → level 5');

$norm = ce_scale_normalize_dimension_input([
    'ce_level_l' => '4',
    'ce_authority_l' => 'level',
], 'likelihood');
assert_true(abs($norm['percent'] - 0.60) < 1e-6 && $norm['level'] === 4, 'level 4 select → 60% midpoint');

$norm2 = ce_scale_normalize_dimension_input([
    'effectiveness_likelihood' => '55',
    'ce_authority_l' => 'percent',
], 'likelihood');
assert_true(abs($norm2['percent'] - 0.55) < 1e-6 && $norm2['level'] === 4, '55% direct entry stays 55%, level 4');

assert_true(ce_scale_percent_from_level(5) === 0.85, 'level 5 midpoint 85%');
assert_true(ce_scale_requires_justification(0.80, false) === true, '>70% without evidence requires justification');
assert_true(ce_scale_requires_justification(0.80, true) === false, '>70% with evidence ok');

assert_true(ce_scale_is_deviant(0.55, 4) === false, '55% in level 4 range not deviant');
assert_true(ce_scale_is_deviant(0.55, 3) === true, '55% not in level 3 range');

echo "All CE scale logic tests passed.\n";
