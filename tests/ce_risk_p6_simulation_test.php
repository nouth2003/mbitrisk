<?php

declare(strict_types=1);

/**
 * P6 — simulation engine, sensitivity, ranking, scenarios, AI explain.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p6_simulation_test.php
 */

require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
require_once dirname(__DIR__) . '/includes/ce_risk_simulation.php';

$failures = 0;

function p6_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

ce_target_degradation_test_override(false);

$scores_stub = [
    'inherent' => ['L' => 5, 'I' => 5, 'score' => 25],
    'current' => ['L' => 3, 'I' => 3, 'score' => 9],
    'target' => ['L' => 2, 'I' => 2, 'score' => 4, 'CE_total_L' => 0.55, 'CE_total_I' => 0.55],
    'audit' => [
        'CE_current_L' => 0.5,
        'CE_current_I' => 0.5,
        'CE_target_L' => 0.55,
        'CE_target_I' => 0.55,
    ],
    'delta' => ['inherent_score' => 25, 'current_score' => 9, 'target_score' => 4],
    'explain' => ['ignored_controls' => ['Planned CE 30% < current 50% → ignored']],
    'policy' => ['degradation_allowed' => false],
];

$controls = [
    ['control_id' => 39, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5],
    ['control_id' => 37, 'effectiveness_likelihood' => 0.1, 'effectiveness_impact' => 0.1],
];

$di = ce_risk_build_decision_intelligence($scores_stub, $controls, []);
p6_assert(isset($di['presets']['current']), 'P6-A presets include current');
p6_assert(isset($di['sensitivity']) && $di['sensitivity'] !== [], 'P6-A sensitivity non-empty');

$sens = ce_risk_sensitivity_analysis($scores_stub, 20);
p6_assert($sens !== [] && ($sens[0]['delta'] ?? 0) <= 0, 'P6-B sensitivity improves reduce score');

$rank = ce_risk_control_contribution_ranking($scores_stub, $controls);
p6_assert(count($rank['ranking']) === 2, 'P6-C ranking has 2 controls');
p6_assert((int) ($rank['ranking'][0]['risk_delta'] ?? 0) >= (int) ($rank['ranking'][1]['risk_delta'] ?? 0), 'P6-C ranking sorted desc');

$scenarios = ce_risk_build_whatif_scenarios($scores_stub);
p6_assert(count($scenarios) === 3, 'P6-D three scenarios');
$fail_sc = null;
foreach ($scenarios as $s) {
    if (($s['id'] ?? '') === 'control_failure') {
        $fail_sc = $s;
    }
}
p6_assert($fail_sc !== null && (int) $fail_sc['score'] > 9, 'P6-D failure scenario increases risk');

$options = ce_risk_build_recommendation_options($scores_stub, 5, 5);
p6_assert(count($options) === 3, 'P6-E three recommendation options');
p6_assert((float) ($options[0]['CE_L'] ?? 0) >= 0.5, 'P6-E moderate option non-degradation L');

$sim = ce_risk_simulate_request($scores_stub, 0.3, 0.3);
p6_assert($sim !== false && (float) ($sim['simulated']['ce_L'] ?? 0) >= 0.5, 'P6-F simulate clamps weak CE');
$sim_ok = ce_risk_simulate_request($scores_stub, 0.7, 0.6);
p6_assert($sim_ok !== false && (int) ($sim_ok['simulated']['score'] ?? 99) < 9, 'P6-F improved CE lowers score');

$ai = ce_risk_build_ai_explain_sections($scores_stub, $di);
p6_assert(str_contains((string) ($ai['sections']['summary'] ?? ''), 'inherent'), 'P6-G AI summary mentions inherent');
p6_assert(str_contains((string) ($ai['sections']['what_does_not_work'] ?? ''), 'ignored'), 'P6-G AI notes ignored controls');

$leg = ce_risk_simulate_from_ce_fractions(5, 5, 1.0, 1.0);
p6_assert($leg['score'] >= 1 && $leg['L'] >= 1 && $leg['I'] >= 1, 'P6-H 100% CE floor score >= 1');

ce_target_degradation_test_override(null);

echo $failures === 0 ? "\nAll P6 simulation tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures > 0 ? 1 : 0);
