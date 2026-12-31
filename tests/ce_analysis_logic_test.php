<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
require_once dirname(__DIR__) . '/includes/ce_analysis.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

$current = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0, 'status' => 'current'],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0, 'status' => 'current'],
];

$baseline = ce_recompute_from_controls(5, 5, $current, []);
$baseline_target = (float) $baseline['target']['score'];

$scaled = ce_analysis_apply_scenario($current, [], [
    'type' => 'scale_all',
    'value' => 0.1,
]);
$after_scale = ce_recompute_from_controls(5, 5, $scaled['current'], []);
assert_true($after_scale['target']['score'] <= $baseline_target, 'scale_all lowers target score');

$removed = ce_analysis_apply_scenario($current, [], [
    'type' => 'remove_control',
    'control_id' => 1,
]);
$after_remove = ce_recompute_from_controls(5, 5, $removed['current'], []);
assert_true($after_remove['target']['score'] >= $baseline_target, 'remove_control raises target score');

$added = ce_analysis_apply_scenario($current, [], [
    'type' => 'add_control',
    'control' => [
        'control_id' => -1,
        'effectiveness_likelihood' => 0.3,
        'effectiveness_impact' => 0.3,
        'status' => 'current',
    ],
]);
$after_add = ce_recompute_from_controls(5, 5, $added['current'], []);
assert_true($after_add['target']['score'] <= $baseline_target, 'add_control lowers target score');

$sim = ce_simulate_scenarios(1718, [
    ['name' => 'test_scale', 'type' => 'scale_all', 'value' => 0.05],
]);
if ($sim !== []) {
    assert_true(isset($sim[0]['delta_score']), 'simulate returns delta_score');
    echo "OK ce_simulate_scenarios (DB)\n";
} else {
    echo "SKIP ce_simulate_scenarios (no risk in DB)\n";
}

$rank = ce_rank_control_contribution(1718);
if ($rank !== []) {
    assert_true(isset($rank[0]['rank']), 'rank has rank field');
    echo "OK ce_rank_control_contribution (DB)\n";
} else {
    echo "SKIP ce_rank_control_contribution (no risk in DB)\n";
}

$sens = ce_analyze_sensitivity(1718, 0.1);
if ($sens !== false) {
    assert_true(isset($sens['dominant']), 'sensitivity has dominant');
    echo "OK ce_analyze_sensitivity (DB)\n";
} else {
    echo "SKIP ce_analyze_sensitivity (no risk in DB)\n";
}

echo "All CE analysis logic tests passed.\n";
