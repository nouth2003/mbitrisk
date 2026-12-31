<?php

declare(strict_types=1);

/**
 * TEST SUITE: Risk Calculation – Stateful Consistency & Control Inheritance
 *
 * Run:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_stateful_consistency_test.php
 *   php tests/ce_risk_stateful_consistency_test.php
 *
 * @see docs/risk-management/CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_risk_scoring.php';
require_once $root . '/includes/ce_risk_calculation_flow.php';
require_once $root . '/includes/ce_risk_controls_engine.php';
require_once $root . '/includes/ce_target_policy.php';
require_once $root . '/includes/ce_pipeline.php';

$failures = 0;
$warnings = 0;

function t_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

function t_assert_near(float $a, float $b, string $label, float $eps = 0.001): void
{
    t_assert(abs($a - $b) <= $eps, "{$label} (got {$a}, expected {$b})");
}

function t_warn(bool $cond, string $label): void
{
    global $warnings;
    if ($cond) {
        echo "WARN-OK: {$label}\n";

        return;
    }
    echo "WARN: {$label}\n";
    $warnings++;
}

/**
 * Default production path: layered lifecycle (get_risk_scores branch).
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array<string, mixed>
 */
function run_layered_pipeline(
    int $l0,
    int $i0,
    array $current_controls,
    array $planned_controls,
    ?bool $allow_degradation = null
): array {
    $allow_degradation = $allow_degradation ?? ce_target_degradation_allowed();

    $inherent = ce_build_leg($l0, $i0, 0.0, 0.0, false);
    $has_current = $current_controls !== [];
    $has_planned = $planned_controls !== [];

    $ce_cur_l = $has_current ? ce_compute_aggregate_from_controls($current_controls, 'likelihood') : 0.0;
    $ce_cur_i = $has_current ? ce_compute_aggregate_from_controls($current_controls, 'impact') : 0.0;

    if (!$has_current) {
        $current = array_merge($inherent, ['source' => 'inherent_no_controls']);
    } else {
        $current = ce_build_leg($l0, $i0, $ce_cur_l, $ce_cur_i, true);
        $current['source'] = 'layered_3d_matrix';
    }

    $incr_l = $has_planned
        ? ce_compute_incremental_axis_detail($current_controls, $planned_controls, 'likelihood', $allow_degradation)
        : ce_incremental_axis_detail_empty();
    $incr_i = $has_planned
        ? ce_compute_incremental_axis_detail($current_controls, $planned_controls, 'impact', $allow_degradation)
        : ce_incremental_axis_detail_empty();

    $target = ce_build_target_leg_layered_on_current(
        $l0,
        $i0,
        $current,
        $ce_cur_l,
        $ce_cur_i,
        (float) $incr_l['incremental'],
        (float) $incr_i['incremental'],
        $has_planned,
        (bool) $incr_l['ignored_weaker'],
        (bool) $incr_i['ignored_weaker'],
        $allow_degradation
    );

    return [
        'inherent' => $inherent,
        'current' => $current,
        'target' => $target,
        'ce_current_L' => $ce_cur_l,
        'ce_current_I' => $ce_cur_i,
        'incr_L' => $incr_l,
        'incr_I' => $incr_i,
        'audit' => [
            'CE_current_L' => $ce_cur_l,
            'CE_current_I' => $ce_cur_i,
            'CE_incremental_L' => (float) $incr_l['incremental'],
            'CE_incremental_I' => (float) $incr_i['incremental'],
            'CE_target_L' => (float) ($target['CE_total_L'] ?? $target['CE_L'] ?? 0),
            'CE_target_I' => (float) ($target['CE_total_I'] ?? $target['CE_I'] ?? 0),
        ],
    ];
}

/** @return array<int, array<string, mixed>> */
function ctrl(int $id, float $el, ?float $ei = null): array
{
    $row = [
        'id' => $id,
        'control_id' => $id,
        'effectiveness_likelihood' => $el,
    ];
    if ($ei !== null) {
        $row['effectiveness_impact'] = $ei;
    }

    return $row;
}

/** Single control row producing aggregate CE = $fraction on one axis. */
function ctrl_uniform(int $id, float $fraction): array
{
    return ctrl($id, $fraction, $fraction);
}

function assert_global_invariants(array $r, string $ctx): void
{
    $inh = (float) $r['inherent']['score'];
    $cur = (float) $r['current']['score'];
    $tgt = (float) $r['target']['score'];
    $ce_cur_l = (float) $r['ce_current_L'];
    $ce_tgt_l = (float) ($r['target']['CE_total_L'] ?? $r['target']['CE_L'] ?? 0);
    $ce_inc_l = (float) ($r['incr_L']['incremental'] ?? 0);

    t_assert($cur <= $inh + 0.0001, "{$ctx} invariant: current ≤ inherent");
    t_assert($tgt <= $cur + 0.0001, "{$ctx} invariant: target ≤ current");
    if (abs($ce_inc_l) < 1e-9) {
        t_assert_near($tgt, $cur, "{$ctx} invariant: ΔCE=0 → target = current");
        t_assert_near($ce_tgt_l, $ce_cur_l, "{$ctx} invariant: ΔCE=0 → CE_target = CE_current");
    }
    t_assert($tgt >= 1.0, "{$ctx} invariant: risk floor ≥ 1");
    t_assert($ce_tgt_l <= 1.0 + 1e-9 && $ce_tgt_l >= 0.0, "{$ctx} invariant: CE capped [0,1]");
}

// ---------------------------------------------------------------------------
ce_target_degradation_test_override(false);

echo "\n=== TEST 01 — Baseline (No Control) ===\n";
$r01 = run_layered_pipeline(5, 5, [], []);
t_assert_near($r01['inherent']['score'], 25.0, 'TEST01 inherent = 25');
t_assert_near($r01['current']['score'], 25.0, 'TEST01 current = 25');
t_assert_near($r01['target']['score'], 25.0, 'TEST01 target = 25');
t_assert_near($r01['target']['score'], $r01['current']['score'], 'TEST01 target == current');
assert_global_invariants($r01, 'TEST01');

echo "\n=== TEST 02 — Current Reduction Only ===\n";
// Aggregate CE_L = CE_I = 50% (one control at 50%, not two × 50% → 75%)
$cur02 = [ctrl_uniform(1, 0.5)];
$r02 = run_layered_pipeline(5, 5, $cur02, []);
t_assert_near($r02['inherent']['score'], 25.0, 'TEST02 inherent = 25');
t_assert_near($r02['current']['score'], 9.0, 'TEST02 current = 9 (L=3,I=3)');
t_assert_near($r02['target']['score'], 9.0, 'TEST02 target = 9');
t_assert_near($r02['target']['score'], $r02['current']['score'], 'TEST02 target == current');
// Stateful: no recompute from inherent when Δ=0
t_assert_near(
    (float) $r02['target']['continuous_L'],
    (float) $r02['current']['continuous_L'],
    'TEST02 target continuous L == current (not L0 recomputed)'
);
assert_global_invariants($r02, 'TEST02');

echo "\n=== TEST 03 — Add Target Control (Normal Case) ===\n";
$cur03 = [ctrl_uniform(1, 0.5)];
$current03 = ce_build_leg(5, 5, 0.5, 0.5, true);
t_assert_near($current03['score'], 9.0, 'TEST03 current baseline = 9');
// ΔCE +20% on both axes (layered incremental)
$target03 = ce_build_target_leg_layered_on_current(5, 5, $current03, 0.5, 0.5, 0.2, 0.2, true);
$ce_tgt_l_03 = (float) ($target03['CE_total_L'] ?? $target03['CE_L']);
t_assert($ce_tgt_l_03 > 0.5 + 1e-9, 'TEST03 target CE_L > current CE_L');
t_assert($target03['score'] < $current03['score'], 'TEST03 target score < current (monotonic decrease)');
$r03 = run_layered_pipeline(5, 5, $cur03, [ctrl_uniform(3, 0.2)]);
t_assert($r03['target']['score'] <= $r03['current']['score'], 'TEST03 pipeline: target ≤ current');
assert_global_invariants($r03, 'TEST03');

echo "\n=== TEST 04 — ΔCE = 0 BUT Target Changes (BUG DETECTION) ===\n";
$cur04 = [ctrl_uniform(1, 0.5)];
$plan04 = [ctrl_uniform(1, 0.5)];
$r04 = run_layered_pipeline(5, 5, $cur04, $plan04);
t_assert_near((float) $r04['incr_L']['incremental'], 0.0, 'TEST04 incremental L = 0');
t_assert_near((float) $r04['incr_I']['incremental'], 0.0, 'TEST04 incremental I = 0');
t_assert_near($r04['target']['score'], $r04['current']['score'], 'TEST04 target == current when Δ=0');
$ce_tgt_04 = (float) ($r04['target']['CE_total_L'] ?? $r04['target']['CE_L']);
t_assert_near($ce_tgt_04, $r04['ce_current_L'], 'TEST04 CE_target == CE_current when Δ=0');
// Simulate buggy recompute-from-inherent-with-wrong-CE (must NOT match production)
$buggy_ce = 0.75;
$buggy_leg = ce_build_leg(5, 5, $buggy_ce, $buggy_ce, true);
t_assert(
    abs($buggy_leg['score'] - $r04['current']['score']) > 0.5,
    'TEST04 buggy example (CE=75% on inherent) differs from correct current=9'
);
t_assert_near($r04['target']['score'], 9.0, 'TEST04 correct target stays 9 (not buggy 1)');
assert_global_invariants($r04, 'TEST04');

echo "\n=== TEST 05 — Target Risk > Current Risk (degradation OFF) ===\n";
$cur05 = [ctrl(1, 0.5, 0.5)];
$plan05_weak = [ctrl(1, 0.4, 0.5)]; // weaker L
$r05 = run_layered_pipeline(5, 5, $cur05, $plan05_weak, false);
t_assert($r05['target']['score'] <= $r05['current']['score'] + 1e-9, 'TEST05 target ≤ current (weaker planned clamped)');
t_assert((bool) $r05['incr_L']['ignored_weaker'], 'TEST05 weaker planned flagged ignored');
assert_global_invariants($r05, 'TEST05');

echo "\n=== TEST 06 — Control Inheritance Validation ===\n";
$cur06 = [ctrl(1, 0.3, 0.2), ctrl(2, 0.25, 0.15)];
$plan06 = [ctrl(3, 0.2, 0.1)];
$merged06 = ce_p5_merge_target_controls($cur06, $plan06);
$merged_ids = array_map(static fn (array $r): int => (int) ($r['control_id'] ?? 0), $merged06);
sort($merged_ids);
t_assert($merged_ids === [1, 2, 3], 'TEST06 merged set = [C1,C2,C3]');
t_assert(count($merged06) === 3, 'TEST06 no loss of current controls');
// Scoring path must include new planned control
$r06 = run_layered_pipeline(5, 5, $cur06, $plan06);
t_assert($r06['target']['score'] <= $r06['current']['score'], 'TEST06 target improves or matches with C3 added');
assert_global_invariants($r06, 'TEST06');

echo "\n=== TEST 07 — Double Counting Control (BUG) ===\n";
$cur07 = [ctrl_uniform(1, 0.5), ctrl_uniform(2, 0.5)];
$plan07 = [ctrl_uniform(1, 0.5), ctrl_uniform(2, 0.5)];
$r07 = run_layered_pipeline(5, 5, $cur07, $plan07);
t_assert_near($r07['ce_current_L'], 0.75, 'TEST07 CE_current_L = 0.75 (two controls @ 50%)');
$ce_tgt_07 = (float) ($r07['target']['CE_total_L'] ?? $r07['target']['CE_L']);
t_assert_near($ce_tgt_07, $r07['ce_current_L'], 'TEST07 no CE inflation when same controls repeated');
t_assert_near($r07['target']['score'], $r07['current']['score'], 'TEST07 target == current (no duplicate contribution)');
$merged07 = ce_p5_merge_target_controls($cur07, []);
t_assert(count($merged07) === 2, 'TEST07 unique control count preserved in merge');
assert_global_invariants($r07, 'TEST07');

echo "\n=== TEST 08 — Stateful Calculation (base = current) ===\n";
$current08 = ce_build_leg(5, 5, 0.5, 0.5, true);
$target08 = ce_build_target_leg_layered_on_current(5, 5, $current08, 0.5, 0.5, 0.2, 0.2, true);
$cur_cont_l = (float) $current08['continuous_L'];
$expected_stateful = $cur_cont_l * (1.0 - 0.2);
t_assert_near((float) $target08['continuous_L'], $expected_stateful, 'TEST08 layered uses L_current × (1−ΔCE)');
// Bug pattern: apply ΔCE directly to L₀ instead of L_current
$wrong_apply_delta_to_l0 = 5.0 * (1.0 - 0.2);
t_assert(
    abs((float) $target08['continuous_L'] - $wrong_apply_delta_to_l0) > 1e-6,
    'TEST08 does NOT apply ΔCE to inherent L₀ (stateful: base = L_current)'
);
t_assert(
    ($target08['layered_model'] ?? '') === '3d_matrix_lifecycle',
    'TEST08 uses layered lifecycle model'
);
$r08 = run_layered_pipeline(5, 5, [ctrl_uniform(1, 0.5)], [ctrl_uniform(3, 0.2)]);
assert_global_invariants($r08, 'TEST08');

echo "\n=== TEST 09 — Partial CE Change (L only) ===\n";
$current09 = ce_build_leg(5, 5, 0.5, 0.5, true);
t_assert((int) $current09['L'] === 3 && (int) $current09['I'] === 3, 'TEST09 current L=3, I=3');
$target09 = ce_build_target_leg_layered_on_current(5, 5, $current09, 0.5, 0.5, 0.2, 0.0, true);
t_assert((float) $target09['continuous_L'] < (float) $current09['continuous_L'], 'TEST09 target L < current L');
t_assert_near((float) $target09['continuous_I'], (float) $current09['continuous_I'], 'TEST09 target I == current I');
t_assert_near((float) ($target09['CE_incremental_I'] ?? 0), 0.0, 'TEST09 ΔCE_I = 0');
$r09 = run_layered_pipeline(5, 5, [ctrl_uniform(1, 0.5)], [ctrl(3, 0.2)]);
assert_global_invariants($r09, 'TEST09');

echo "\n=== TEST 10 — Extreme CE Saturation ===\n";
$cur10 = [ctrl(1, 0.8, 0.8), ctrl(2, 0.8, 0.8)];
$plan10 = [ctrl(3, 0.3, 0.3)];
$r10 = run_layered_pipeline(5, 5, $cur10, $plan10);
$ce_tgt_l_10 = (float) ($r10['target']['CE_total_L'] ?? $r10['target']['CE_L']);
$ce_tgt_i_10 = (float) ($r10['target']['CE_total_I'] ?? $r10['target']['CE_I']);
t_assert($ce_tgt_l_10 <= 1.0 + 1e-9, 'TEST10 CE_L capped at 1');
t_assert($ce_tgt_i_10 <= 1.0 + 1e-9, 'TEST10 CE_I capped at 1');
t_assert((int) $r10['target']['L'] >= 1 && (int) $r10['target']['I'] >= 1, 'TEST10 risk floor L,I ≥ 1');
t_assert($r10['target']['score'] >= 1.0, 'TEST10 score ≥ 1');
assert_global_invariants($r10, 'TEST10');

echo "\n=== TEST 11 — Missing Target Input ===\n";
$cur11 = [ctrl(1, 0.5, 0.5)];
$r11 = run_layered_pipeline(5, 5, $cur11, []);
t_assert_near($r11['target']['score'], $r11['current']['score'], 'TEST11 no planned → target = current');
t_assert($r11['target']['source'] === 'no_planned_matches_current' || !isset($r11['target']['source']), 'TEST11 source indicates no planned');
assert_global_invariants($r11, 'TEST11');

echo "\n=== TEST 12 — AI Explanation Consistency ===\n";
$scores12 = [
    'inherent' => $r04['inherent'],
    'current' => $r04['current'],
    'target' => $r04['target'],
    'audit' => $r04['audit'],
];
$explain12 = ce_build_risk_calculation_explain($scores12);
t_assert_near((float) $explain12['planned']['CE_incremental_L'], 0.0, 'TEST12 explain ΔCE_L = 0');
t_assert_near((float) $explain12['target']['score'], (float) $explain12['current']['score'], 'TEST12 explain target score = current');
$notes12 = (array) ($explain12['planned']['notes'] ?? []);
$claims_reduction = false;
foreach ($notes12 as $note) {
    if (is_string($note) && (stripos($note, 'lower') !== false || stripos($note, 'reduc') !== false)) {
        $claims_reduction = true;
    }
}
t_assert(!$claims_reduction, 'TEST12 explain does not claim reduction when ΔCE=0');
t_assert_near((float) $explain12['target']['CE_total_L'], (float) $explain12['current']['CE_L'], 'TEST12 explain CE total = current CE');

echo "\n=== GLOBAL INVARIANTS (cross-pipeline sweep) ===\n";
$sweep = [
    run_layered_pipeline(5, 5, [], []),
    run_layered_pipeline(5, 5, [ctrl(1, 0.5, 0.5)], []),
    run_layered_pipeline(4, 4, [ctrl(1, 0.3, 0.3)], [ctrl(2, 0.2, 0.2)]),
];
foreach ($sweep as $i => $row) {
    assert_global_invariants($row, 'SWEEP#' . ($i + 1));
}

echo "\n=== OPTIONAL: Phase 4 — union Target path permanently rejected ===\n";
$cur_u = [ctrl(1, 0.5, 0.5), ctrl(2, 0.5, 0.5)];
$tar_u = [ctrl(3, 0.2, 0.2)];
$union_dead = false;
try {
    ce_p5_build_target_leg_union(5, 5, $cur_u, $tar_u);
} catch (LogicException $e) {
    $union_dead = true;
}
t_assert($union_dead, 'P5 union target leg permanently rejected (phase4_unified only)');
$pipe_u = compute_ce_pipeline_stages($cur_u, $tar_u);
// Future posture: 1-(1-0.5)*(1-0.5)*(1-0.2)=0.8
t_assert_near((float) $pipe_u['CE_L_target'], 0.8, 'P5 Target CE = current∪planned future posture');

// ---------------------------------------------------------------------------
echo "\n";
if ($failures === 0) {
    echo "All stateful consistency tests passed ({$warnings} warning(s)).\n";
    exit(0);
}

echo "{$failures} test(s) FAILED, {$warnings} warning(s).\n";
exit(1);
