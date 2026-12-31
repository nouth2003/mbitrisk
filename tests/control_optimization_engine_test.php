<?php

declare(strict_types=1);

/**
 * Control Optimization Engine — unit tests (minimal DB).
 *
 * Run: php tests/control_optimization_engine_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/control_optimization_engine.php';

$failures = 0;

function co_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

// Candidate pool size
$pool = control_opt_default_candidate_pool();
co_assert(count($pool) >= 10 && count($pool) <= CONTROL_OPT_MAX_CANDIDATE_POOL, 'default candidate pool size');

// Combinations
$c2 = control_opt_generate_combinations(array_slice($pool, 0, 5), 2);
co_assert(count($c2) === 10, 'C(5,2) combinations');

// Scoring prefers higher probability, fewer controls
$sim_good = [
    'probability_meeting_target' => 0.85,
    'residual_distribution' => ['p95' => 0.05],
    'downside_risk' => ['tail_risk_level' => 'low'],
];
$sim_ok = [
    'probability_meeting_target' => 0.82,
    'residual_distribution' => ['p95' => 0.05],
    'downside_risk' => ['tail_risk_level' => 'low'],
];
$candidate_a = [control_opt_normalize_candidate(['ce_l' => 0.2, 'ce_i' => 0.2, 'confidence' => 0.8], 'a')];
$candidate_b = [
    control_opt_normalize_candidate(['ce_l' => 0.15, 'ce_i' => 0.15, 'confidence' => 0.8], 'b1'),
    control_opt_normalize_candidate(['ce_l' => 0.15, 'ce_i' => 0.15, 'confidence' => 0.8], 'b2'),
];
$score_a = control_opt_score_combination($candidate_a, $sim_good, 0.04);
$score_b = control_opt_score_combination($candidate_b, $sim_ok, 0.04);
co_assert($score_a > $score_b, 'score prefers fewer controls at similar probability');

// In-memory search finds solution for weak baseline (targets must be achievable via CE pipeline)
$base_specs = [
    ['control_id' => 1, 'mean_l' => 0.35, 'mean_i' => 0.35, 'confidence' => 0.85],
];
$target_ce = ['L' => 0.55, 'I' => 0.55];
$res_target = (1.0 - 0.55) * (1.0 - 0.55);
$search = control_opt_search_in_memory(
    $base_specs,
    $target_ce,
    $res_target,
    0.35,
    0.35,
    0.20,
    [
        'probability_threshold' => 0.75,
        'max_controls' => 3,
        'iterations' => 400,
        'seed' => 42,
        'use_library' => false,
        'control_candidates' => [
            ['id' => 'strong_a', 'ce_l' => 0.45, 'ce_i' => 0.45, 'confidence' => 0.80],
            ['id' => 'strong_b', 'ce_l' => 0.40, 'ce_i' => 0.40, 'confidence' => 0.80],
        ],
    ]
);
co_assert(($search['status'] ?? '') === 'solution_found', 'in-memory search finds solution');
co_assert(!empty($search['solutions']), 'in-memory search returns solutions');

// Deterministic prune: weak single control should fail gap (against original stretch target)
$stretch_target = ['L' => 0.75, 'I' => 0.75];
$weak = [control_opt_normalize_candidate(['ce_l' => 0.05, 'ce_i' => 0.05, 'confidence' => 0.9], 'weak')];
$rows = [[
    'control_id' => 1,
    'effectiveness_likelihood' => 0.35,
    'effectiveness_impact' => 0.35,
]];
$det_weak = control_opt_evaluate_deterministic($rows, $weak, $stretch_target);
co_assert(empty($det_weak['deterministic_pass']), 'weak control pruned deterministically');

// Impact levels
co_assert(control_opt_impact_level(0.40, 0.40) === 'high', 'impact level high');
co_assert(control_opt_impact_level(0.10, 0.10) === 'low', 'impact level low');

echo $failures === 0 ? "\nAll control optimization tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
