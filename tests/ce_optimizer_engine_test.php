<?php

declare(strict_types=1);

/**
 * Phase 3 — Control Optimization Engine validation tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_engine_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_math.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_core.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_simulation.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_solver.php';

function opt3_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

// ── Test 3 — Boundaries ──────────────────────────────────────────────────────
opt3_assert(ce_opt_math_marginal_factor(0.0) === 0.0, 'boundary CE=0 → factor 0');
opt3_assert(ce_opt_math_estimate_delta_r(10.0, 0.0) === 0.0, 'boundary CE=0 → ΔR 0');

$controls_one = [
    ['control_id' => 1, 'effectiveness_likelihood' => 1.0, 'effectiveness_impact' => 1.0],
];
$agg = ce_opt_math_aggregate_ce($controls_one, 'likelihood');
opt3_assert($agg >= 0.999, 'boundary CE=1 → aggregate ≈ 1');

// ── Test 1 — Consistency (simulated R matches engine recompute) ─────────────
$classic_l = 4;
$classic_i = 4;
$ctrl_a = ['control_id' => 9001, 'effectiveness_likelihood' => 0.3, 'effectiveness_impact' => 0.2];
$ctrl_b = ['control_id' => 9002, 'effectiveness_likelihood' => 0.4, 'effectiveness_impact' => 0.0];
$set = [$ctrl_a, $ctrl_b];

$ctx = [
    'risk_id' => 0,
    'classic_l' => $classic_l,
    'classic_i' => $classic_i,
    'current_score' => ce_optimizer_score_controls($classic_l, $classic_i, $set),
    'control_rows' => $set,
    'controls' => [],
];

$sim_remove = ce_optimizer_simulate_remove($ctx, [9001]);
$without_a = ce_optimizer_score_controls($classic_l, $classic_i, [$ctrl_b]);
opt3_assert(
    abs($sim_remove['new_score'] - $without_a) < 0.01,
    'consistency: simulate_remove matches engine recompute'
);

$sim_add = ce_optimizer_simulate_add(['classic_l' => $classic_l, 'classic_i' => $classic_i, 'current_score' => ce_optimizer_score_controls($classic_l, $classic_i, [$ctrl_a]), 'control_rows' => [$ctrl_a], 'controls' => []], [$ctrl_b]);
$with_both = ce_optimizer_score_controls($classic_l, $classic_i, $set);
opt3_assert(
    abs($sim_add['new_score'] - $with_both) < 0.01,
    'consistency: simulate_add matches engine recompute'
);

// ── Test 2 — Monotonicity (adding control does not increase risk) ────────────
$baseline_empty = ce_optimizer_score_controls($classic_l, $classic_i, []);
$with_ctrl = ce_optimizer_score_controls($classic_l, $classic_i, [$ctrl_a]);
opt3_assert($with_ctrl <= $baseline_empty + 0.01, 'monotonicity: adding control does not increase risk');

// ── Greedy solver smoke test ─────────────────────────────────────────────────
$greedy_ctx = [
    'classic_l' => 3,
    'classic_i' => 3,
    'current_score' => ce_optimizer_score_controls(3, 3, []),
    'control_rows' => [],
    'controls' => [],
];
$candidates = [
    101 => ['control_id' => 101, 'effectiveness_likelihood' => 0.25, 'effectiveness_impact' => 0.25, 'cost' => 5.0],
    102 => ['control_id' => 102, 'effectiveness_likelihood' => 0.15, 'effectiveness_impact' => 0.15, 'cost' => 3.0],
];
$greedy = ce_optimizer_greedy_solve($greedy_ctx, $candidates, ['budget' => 6.0]);
opt3_assert(count($greedy['selected_controls']) >= 1, 'greedy solver picks at least one control');
opt3_assert((float) $greedy['optimized_score'] <= (float) $greedy['baseline_score'] + 0.01, 'greedy reduces or maintains risk');

// ── Live risk smoke (if data exists) ─────────────────────────────────────────
$db = db_open();
$rid = (int) $db->query("SELECT id FROM risk_scoring WHERE control_count > 0 ORDER BY id DESC LIMIT 1")->fetchColumn();
db_close($db);

if ($rid > 0) {
    $impacts = ce_optimizer_compute_impacts($rid);
    opt3_assert(is_array($impacts) && isset($impacts['controls']), 'live impact API path for risk ' . $rid);
    opt3_assert(count($impacts['controls']) > 0, 'live risk has control impacts');
    foreach ($impacts['controls'] as $row) {
        opt3_assert(isset($row['delta_r'], $row['roi'], $row['ce_scalar']), 'impact row has required fields');
    }
}

fwrite(STDOUT, "\nAll Phase 3 optimizer tests passed.\n");
