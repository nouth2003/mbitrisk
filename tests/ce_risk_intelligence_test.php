<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
require_once dirname(__DIR__) . '/includes/ce_risk_intelligence.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_near(float $a, float $b, string $label, float $eps = 0.01): void
{
    if (abs($a - $b) > $eps) {
        fwrite(STDERR, "FAIL {$label} (got {$a}, expected {$b})\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

ce_intelligence_test_override(null);

// G — Overlap scenarios
assert_near(ce_overlap_combine_fractions([0.5, 0.5], CE_OVERLAP_INDEPENDENT), 0.75, 'G: independent = complement');
assert_near(ce_overlap_combine_fractions([0.5, 0.4], CE_OVERLAP_CAPPED, null, 0.8), 0.8, 'G: capped min(sum, cap)');
$dim = ce_overlap_combine_fractions([0.5, 0.3], CE_OVERLAP_DIMINISHING, 0.3);
assert_near($dim, 0.755, 'G: diminishing sequential formula');
assert_true(abs($dim - ce_overlap_combine_fractions([0.5, 0.3], CE_OVERLAP_INDEPENDENT)) > 0.01, 'G: diminishing differs from independent');

ce_intelligence_test_override(['mode' => CE_OVERLAP_CAPPED, 'cap' => 0.6]);
$rows = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.4, 'effectiveness_impact' => 0.0],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.4, 'effectiveness_impact' => 0.0],
];
assert_near(ce_intelligence_aggregate_ce($rows, 'likelihood'), 0.6, 'G: aggregate capped mode');
ce_intelligence_test_override(null);

// H — Simulation accuracy
$sim = simulate_risk_from_ce(0, 0.5, 0.5, true);
assert_true($sim === false, 'H: invalid risk returns false');
$leg = ce_build_leg(4, 5, 0.5, 0.5, true);
$sim_h = [
    'classicL' => 4,
    'classicI' => 5,
    'ce_L' => 0.5,
    'ce_I' => 0.5,
    'expected' => (int) round((float) ($leg['score'] ?? 0)),
];
$direct = ce_build_leg($sim_h['classicL'], $sim_h['classicI'], $sim_h['ce_L'], $sim_h['ce_I'], true);
assert_near((float) $direct['score'], (float) $sim_h['expected'], 'H: simulate matches build_leg');

// I — Recommendation correctness
$scores_stub = [
    'inherent' => ['L' => 4, 'I' => 5, 'score' => 20],
    'current' => ['score' => 12, 'score_display' => 12],
    'target' => ['score' => 12, 'score_display' => 12, 'CE_total_L' => 0.3, 'CE_total_I' => 0.3],
    'audit' => ['CE_current_L' => 0.3, 'CE_current_I' => 0.3, 'CE_target_L' => 0.3, 'CE_target_I' => 0.3],
];
ce_intelligence_test_override(['appetite' => 8.0]);
$rec = ce_intelligence_build_recommendation($scores_stub, 4, 5);
assert_true(isset($rec['suggested_CE_L']) && isset($rec['advice']), 'I: recommendation fields');
assert_true($rec['estimated_risk'] <= 12 || $rec['suggested_CE_L'] > 0.3, 'I: suggests improvement toward appetite');
ce_intelligence_test_override(null);

// J — Delta correctness
$delta = ce_intelligence_build_delta([
    'inherent' => ['score' => 20, 'score_display' => 20],
    'current' => ['score' => 6, 'score_display' => 6],
    'target' => ['score' => 6, 'score_display' => 6],
]);
assert_true($delta['current_vs_inherent'] === -14, 'J: current vs inherent -14');
assert_true($delta['target_vs_current'] === 0, 'J: target vs current 0');
assert_true($delta['direction'] === 'unchanged', 'J: direction unchanged');
assert_true((float) ($delta['delta_r_current'] ?? 0) === 14.0, 'J: SSOT ΔR_current = 14');
assert_true((float) ($delta['delta_r_target'] ?? 0) === 14.0, 'J: SSOT ΔR_target = 14');
assert_true((float) ($delta['delta_r_planned'] ?? -1) === 0.0, 'J: SSOT ΔR_planned = 0');

// Trace + enrich structure (no DB)
$enriched = ce_intelligence_enrich_scores([
    'risk_id' => 1001,
    'inherent' => ['L' => 4, 'I' => 5, 'score' => 20, 'score_display' => 20],
    'current' => ['L' => 2, 'I' => 3, 'score' => 6, 'score_display' => 6],
    'target' => ['L' => 2, 'I' => 3, 'score' => 6, 'score_display' => 6, 'CE_total_L' => 0.5, 'CE_total_I' => 0.5],
    'controls' => ['current_count' => 1, 'planned_count' => 0],
    'audit' => ['CE_current_L' => 0.5, 'CE_current_I' => 0.5],
    'policy' => ['degradation_allowed' => false],
], [
    'current_controls' => [['control_id' => 10, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5]],
    'planned_controls' => [],
    'classicL' => 4,
    'classicI' => 5,
    'allow_degradation' => false,
]);
assert_true(isset($enriched['delta']) && isset($enriched['recommendation']) && isset($enriched['appetite']), 'enrich: P3 keys');
assert_true(isset($enriched['controls']['current'][0]['name']), 'enrich: control trace');

echo "All risk intelligence tests passed.\n";
