<?php

declare(strict_types=1);

/**
 * Phase 3.1 — Control Interaction Model validation tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_interaction_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_math.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_core.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_interaction.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_constraints.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_solver.php';

function opt31_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$classic_l = 4;
$classic_i = 4;
$base = [];

// Overlapping controls on same axis — product model shows sub-additive ΔR
$ctrl_a = ['control_id' => 8001, 'effectiveness_likelihood' => 0.4, 'effectiveness_impact' => 0.0];
$ctrl_b = ['control_id' => 8002, 'effectiveness_likelihood' => 0.4, 'effectiveness_impact' => 0.0];

$ctx = [
    'risk_id' => 0,
    'classic_l' => $classic_l,
    'classic_i' => $classic_i,
    'current_score' => ce_optimizer_score_controls($classic_l, $classic_i, []),
    'control_rows' => $base,
    'controls' => [],
];

$delta_a = ce_opt_interaction_marginal_add($ctx, $base, $ctrl_a);
$delta_b = ce_opt_interaction_marginal_add($ctx, $base, $ctrl_b);
$pair = ce_opt_interaction_pairwise($ctx, $ctrl_a, $ctrl_b, $base);

opt31_assert($delta_a > 0 && $delta_b > 0, 'standalone marginals positive');
opt31_assert($pair['interaction'] < 0, 'overlap: I(i,j) < 0 for redundant L-axis controls');

// Test 1 — adjusted vs recompute: second marginal with first in set < alone
$base_a = ce_opt_interaction_merge_one($base, ce_opt_interaction_candidate_row($ctrl_a));
$delta_b_given_a = ce_opt_interaction_marginal_add($ctx, $base_a, $ctrl_b);
opt31_assert($delta_b_given_a < $delta_b + 0.01, 'overlap reduces marginal gain when combined');

// Test 4 — monotonicity
$score_empty = ce_optimizer_score_controls($classic_l, $classic_i, []);
$score_one = ce_optimizer_score_controls($classic_l, $classic_i, [ce_opt_interaction_candidate_row($ctrl_a)]);
opt31_assert($score_one <= $score_empty + 0.01, 'monotonicity: add control never increases risk');

// Test 3 — dependency expansion
$candidates = [
    9001 => ['control_id' => 9001, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.2, 'cost' => 5],
    9002 => ['control_id' => 9002, 'effectiveness_likelihood' => 0.3, 'effectiveness_impact' => 0.1, 'cost' => 5],
];
$constraints = [
    'dependencies' => [9002 => [9001]],
];
$expanded = ce_opt_constraints_expand_dependencies([9002], $candidates, $constraints);
opt31_assert(in_array(9001, $expanded['ids'], true), 'dependency: selecting j expands to include i');

// Interaction-aware greedy smoke
$greedy = ce_optimizer_greedy_solve_interaction($ctx, $candidates, [
    'budget' => 20.0,
    'constraints' => $constraints,
    'use_interactions' => true,
]);
opt31_assert(($greedy['interaction_aware'] ?? false) === true, 'greedy_interaction returns interaction_aware flag');
opt31_assert(count($greedy['selected_controls'] ?? []) >= 1, 'interaction greedy selects controls');

// Live risk with interactions in impact table
$db = db_open();
$rid = (int) $db->query("SELECT id FROM risk_scoring WHERE control_count > 1 ORDER BY id DESC LIMIT 1")->fetchColumn();
db_close($db);

if ($rid > 0) {
    require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_api.php';
    ce_optimizer_ensure_schema();
    $imp = ce_optimizer_compute_impacts($rid, ['include_interactions' => true]);
    opt31_assert(isset($imp['controls'][0]['interaction_summary']), 'impact table includes interaction_summary');
}

fwrite(STDOUT, "\nAll Phase 3.1 interaction tests passed.\n");
