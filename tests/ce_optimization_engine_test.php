<?php

declare(strict_types=1);

/**
 * P6.2c — incremental CE optimization engine tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimization_engine_test.php
 */

require_once dirname(__DIR__) . '/includes/ce_optimization_engine.php';

function opt_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function opt_near(float $a, float $b, string $label, float $eps = 1e-4): void
{
    if (abs($a - $b) > $eps) {
        fwrite(STDERR, "FAIL: {$label} (got {$a}, expected {$b})\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function opt_selected_ids(array $result): array
{
    $ids = [];
    foreach ($result['selected_controls'] ?? [] as $row) {
        $ids[] = (int) ($row['control_id'] ?? 0);
    }
    sort($ids);

    return $ids;
}

// Case 1 — simple budget: B beats A on efficiency
$r1 = ce_optimize_controls_incremental([
    'mode' => 'budget',
    'budget' => 10.0,
    'current_controls' => [],
    'candidate_controls' => [
        ['control_id' => 1, 'ce' => 0.3, 'cost' => 10.0, 'applies_to' => 'likelihood'],
        ['control_id' => 2, 'ce' => 0.2, 'cost' => 5.0, 'applies_to' => 'likelihood'],
    ],
]);
opt_assert(opt_selected_ids($r1) === [2], 'case1 picks B (better efficiency)');

// Case 2 — combination effect: second marginal < raw CE
$gain_a = ce_opt_engine_marginal_gain([], ['control_id' => 10, 'ce' => 0.5, 'cost' => 1, 'applies_to' => 'likelihood']);
$gain_b_after_a = ce_opt_engine_marginal_gain(
    [ce_opt_engine_candidate_to_row(['control_id' => 10, 'ce' => 0.5, 'applies_to' => 'likelihood'])],
    ['control_id' => 11, 'ce' => 0.5, 'cost' => 1, 'applies_to' => 'likelihood']
);
opt_near((float) $gain_a['delta_ce'], 0.5, 'case2 first marginal = 0.5');
opt_near((float) $gain_b_after_a['delta_ce'], 0.25, 'case2 second marginal = 0.25 not 0.5');
$r2 = ce_optimize_controls_incremental([
    'mode' => 'budget',
    'budget' => 100.0,
    'constraints' => ['max_controls' => 2],
    'current_controls' => [],
    'candidate_controls' => [
        ['control_id' => 10, 'ce' => 0.5, 'cost' => 10.0, 'applies_to' => 'likelihood'],
        ['control_id' => 11, 'ce' => 0.5, 'cost' => 10.0, 'applies_to' => 'likelihood'],
    ],
]);
opt_near((float) $r2['optimized_ce_raw'], 0.75, 'case2 combined CE = 0.75');

// Case 3 — degrading control excluded
$r3 = ce_optimize_controls_incremental([
    'mode' => 'ranking',
    'current_controls' => [
        ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0],
    ],
    'candidate_controls' => [
        ['control_id' => 1, 'ce' => 0.3, 'cost' => 5.0, 'applies_to' => 'likelihood'],
    ],
]);
$excluded_reasons = array_column($r3['excluded_controls'] ?? [], 'reason');
opt_assert(in_array('degrading', $excluded_reasons, true), 'case3 degrading control excluded');

// Case 4 — target mode minimal cost
$r4 = ce_optimize_controls_incremental([
    'mode' => 'target',
    'target_ce' => 0.7,
    'current_controls' => [],
    'candidate_controls' => [
        ['control_id' => 20, 'ce' => 0.5, 'cost' => 20.0, 'applies_to' => 'likelihood'],
        ['control_id' => 21, 'ce' => 0.4, 'cost' => 8.0, 'applies_to' => 'likelihood'],
        ['control_id' => 22, 'ce' => 0.35, 'cost' => 5.0, 'applies_to' => 'likelihood'],
    ],
]);
opt_assert((float) $r4['optimized_ce_raw'] >= 0.7 - 1e-4, 'case4 reaches target CE');
opt_assert(opt_selected_ids($r4) === [20, 21], 'case4 minimal cost set 20+21');
opt_near((float) $r4['total_cost'], 28.0, 'case4 total cost 28');

// Case 5 — saturation warning
$r5 = ce_optimize_controls_incremental([
    'mode' => 'ranking',
    'current_controls' => [
        ['control_id' => 99, 'effectiveness_likelihood' => 0.88, 'effectiveness_impact' => 0.0],
    ],
    'candidate_controls' => [
        ['control_id' => 100, 'ce' => 0.05, 'cost' => 1.0, 'applies_to' => 'likelihood'],
    ],
]);
opt_assert(!empty($r5['meta']['saturated']), 'case5 saturated baseline flagged');

// Case 6 — order independence
$cands = [
    ['control_id' => 30, 'ce' => 0.3, 'cost' => 6.0, 'applies_to' => 'likelihood'],
    ['control_id' => 31, 'ce' => 0.25, 'cost' => 5.0, 'applies_to' => 'likelihood'],
    ['control_id' => 32, 'ce' => 0.2, 'cost' => 4.0, 'applies_to' => 'likelihood'],
];
$params6 = [
    'mode' => 'budget',
    'budget' => 12.0,
    'current_controls' => [],
    'candidate_controls' => $cands,
];
$r6a = ce_optimize_controls_incremental($params6);
$shuffled = [$cands[2], $cands[0], $cands[1]];
$params6['candidate_controls'] = $shuffled;
$r6b = ce_optimize_controls_incremental($params6);
opt_assert(opt_selected_ids($r6a) === opt_selected_ids($r6b), 'case6 order independent selection');
opt_near((float) $r6a['optimized_ce_raw'], (float) $r6b['optimized_ce_raw'], 'case6 same optimized CE');

// Uses incremental_detail path
$detail = ce_opt_engine_marginal_gain(
    [],
    ['control_id' => 40, 'ce' => 0.25, 'cost' => 1, 'applies_to' => 'likelihood'],
    ['explain' => true, 'metric' => 'likelihood']
);
opt_assert(isset($detail['detail_L']), 'explain includes incremental_detail');

// Benchmark smoke
$bench = ce_optimize_controls_incremental_benchmark([
    'mode' => 'ranking',
    'current_controls' => [],
    'candidate_controls' => $cands,
], 20);
opt_assert(($bench['per_run_ms'] ?? 0) >= 0, 'benchmark runs');

fwrite(STDOUT, "\nAll P6.2c optimization engine tests passed.\n");
