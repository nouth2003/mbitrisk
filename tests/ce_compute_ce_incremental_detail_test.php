<?php

declare(strict_types=1);

/**
 * Product-based ce_compute_ce_incremental_detail / ce_product_marginal_decompose tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_compute_ce_incremental_detail_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_compute_ce.php';

function inc_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function inc_near(float $a, float $b, string $label, float $eps = 1e-6): void
{
    if (abs($a - $b) > $eps) {
        fwrite(STDERR, "FAIL: {$label} (got {$a}, expected {$b})\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function inc_sum_normalized(array $result): float
{
    $sum = 0.0;
    foreach ($result['details'] as $row) {
        $sum += (float) ($row['normalized_contribution'] ?? 0);
    }

    return $sum;
}

function inc_assert_decompose(array $fractions, float $expected_total, array $expected_per_control, string $label): void
{
    $result = ce_product_marginal_decompose_fractions($fractions);
    inc_near((float) $result['ce_total'], $expected_total, "{$label} ce_total");
    inc_near(inc_sum_normalized($result), $expected_total, "{$label} sum normalized");
    inc_assert(count($result['details']) === count($expected_per_control), "{$label} detail count");
    foreach ($expected_per_control as $i => $expected) {
        $got = (float) ($result['details'][$i]['normalized_contribution'] ?? -1);
        inc_near($got, $expected, "{$label} contribution[{$i}]", 1e-4);
    }
}

// Case 1 — single control
inc_assert_decompose([0.6], 0.6, [0.6], 'case1');

// Case 2 — symmetric
inc_assert_decompose([0.5, 0.5], 0.75, [0.375, 0.375], 'case2');

// Case 3 — dominant control (0.91 raw → policy clamp 0.90)
$result3 = ce_product_marginal_decompose_fractions([0.9, 0.1]);
inc_near((float) $result3['ce_total'], 0.9, 'case3 ce_total');
inc_near(inc_sum_normalized($result3), 0.9, 'case3 sum normalized');
inc_assert(
    (float) $result3['details'][0]['normalized_contribution']
    > (float) $result3['details'][1]['normalized_contribution'],
    'case3 first dominates'
);

// Case 4 — zero control
inc_assert_decompose([0.0, 0.5], 0.5, [0.0, 0.5], 'case4');

// Case 5 — many small controls
$fractions5 = array_fill(0, 10, 0.1);
$result5 = ce_product_marginal_decompose_fractions($fractions5);
$expected5 = round(1.0 - pow(0.9, 10), 4);
inc_near((float) $result5['ce_total'], $expected5, 'case5 ce_total');
inc_near(inc_sum_normalized($result5), (float) $result5['ce_total'], 'case5 sum normalized', 1e-4);

// Case 6 — edge near 1
$result6 = ce_product_marginal_decompose_fractions([0.999999, 0.2]);
inc_assert(is_finite((float) $result6['ce_total']), 'case6 finite ce_total');
inc_near(inc_sum_normalized($result6), (float) $result6['ce_total'], 'case6 sum normalized', 1e-5);

// Order independence
$rev = ce_product_marginal_decompose_fractions([0.3, 0.5, 0.2]);
$fwd = ce_product_marginal_decompose_fractions([0.5, 0.2, 0.3]);
inc_near((float) $rev['ce_total'], (float) $fwd['ce_total'], 'order independence ce_total');

// ce_compute_ce_incremental_detail — backward-compatible scalar + details
$detail = ce_compute_ce_incremental_detail(
    [],
    [['control_id' => 11, 'effectiveness_likelihood' => 0.25, 'effectiveness_impact' => 0.0]],
    'likelihood',
    false
);
inc_near((float) $detail['incremental'], 0.25, 'incremental_detail scalar');
inc_near((float) $detail['ce_total'], 0.25, 'incremental_detail ce_total');
inc_near(inc_sum_normalized($detail), 0.25, 'incremental_detail sum normalized');

// Weaker planned ignored
$cur = [['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0]];
$weak = [['control_id' => 1, 'effectiveness_likelihood' => 0.3, 'effectiveness_impact' => 0.0]];
$weak_detail = ce_compute_ce_incremental_detail($cur, $weak, 'likelihood', false);
inc_near((float) $weak_detail['incremental'], 0.0, 'weaker planned incremental 0');
inc_assert(!empty($weak_detail['ignored_weaker']), 'weaker planned flagged');

// Matches ce_compute_ce product on merged set
$multi_cur = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.4, 'effectiveness_impact' => 0.0],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.3, 'effectiveness_impact' => 0.0],
];
$multi_plan = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.6, 'effectiveness_impact' => 0.0],
    ['control_id' => 3, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.0],
];
$multi_detail = ce_compute_ce_incremental_detail($multi_cur, $multi_plan, 'likelihood', false);
$merge = ce_incremental_merge_planned_controls($multi_cur, $multi_plan, 'likelihood', false);
$expected_ce = (float) ce_compute_ce($merge['merged_controls'], 'likelihood', ['mode' => 'product']);
inc_near((float) $multi_detail['ce_total'], $expected_ce, 'merged ce_total matches ce_compute_ce');
inc_near(inc_sum_normalized($multi_detail), $expected_ce, 'merged sum normalized');

fwrite(STDOUT, "\nAll ce_compute_ce_incremental_detail tests passed.\n");
