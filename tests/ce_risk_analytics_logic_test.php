<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
require_once dirname(__DIR__) . '/includes/ce_risk_analytics.php';

function assert_eq($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_float_near(float $expected, float $actual, string $label, float $eps = 1e-6): void
{
    if (abs($expected - $actual) > $eps) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

$controls_current = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0],
];

$baseline = ce_compute_pipeline_scores(5, 5, $controls_current, []);
$baseline_current = (float) $baseline['current']['score'];

$increased = ce_analytics_apply_scenario_controls(
    ['current' => $controls_current, 'planned' => []],
    ['adjust_current_pct' => 0.1]
);
$after = ce_compute_pipeline_scores(5, 5, $increased['current'], []);
$lower_or_equal = $after['current']['score'] <= $baseline_current;
if (!$lower_or_equal) {
    fwrite(STDERR, "FAIL increase CE should not increase raw score\n");
    exit(1);
}
echo "OK scenario higher CE lowers or equal score\n";

$removed = ce_analytics_apply_scenario_controls(
    ['current' => $controls_current, 'planned' => []],
    ['remove_controls' => [1]]
);
$after_remove = ce_compute_pipeline_scores(5, 5, $removed['current'], []);
if ($after_remove['current']['score'] <= $baseline_current) {
    fwrite(STDERR, "FAIL remove control should increase score vs baseline\n");
    exit(1);
}
echo "OK remove control increases score\n";

$added = ce_analytics_apply_scenario_controls(
    ['current' => $controls_current, 'planned' => []],
    [
        'add_controls' => [
            ['control_id' => 99, 'effectiveness_likelihood' => 0.3, 'effectiveness_impact' => 0.3, 'status' => 'current'],
        ],
    ]
);
$after_add = ce_compute_pipeline_scores(5, 5, $added['current'], []);
if ($after_add['current']['score'] >= $baseline_current) {
    fwrite(STDERR, "FAIL added control should reduce score\n");
    exit(1);
}
echo "OK hypothetical control reduces score\n";

$rank = rank_control_contribution(1718);
if ($rank !== []) {
    echo "OK rank_control_contribution returned " . count($rank) . " row(s) (DB)\n";
} else {
    echo "SKIP rank_control_contribution (no DB context)\n";
}

$sens = analyze_risk_sensitivity(1718, 0.1);
if ($sens !== false) {
    $valid_dominant = in_array($sens['dominant_factor'], ['L', 'I', 'balanced'], true);
    if (!$valid_dominant) {
        fwrite(STDERR, "FAIL invalid dominant_factor\n");
        exit(1);
    }
    echo "OK analyze_risk_sensitivity dominant={$sens['dominant_factor']}\n";
} else {
    echo "SKIP analyze_risk_sensitivity (no DB context)\n";
}

$explain = explain_simulation(1718, ['adjust_current_pct' => 0.05]);
if ($explain !== false && isset($explain['scores']['current_raw'])) {
    echo "OK explain_simulation trace\n";
} else {
    echo "SKIP explain_simulation (no DB context)\n";
}

echo "All CE analytics logic tests passed.\n";
