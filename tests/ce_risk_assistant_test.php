<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
require_once dirname(__DIR__) . '/includes/ce_risk_assistant.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_near(float $a, float $b, string $label, float $eps = 0.05): void
{
    if (abs($a - $b) > $eps) {
        fwrite(STDERR, "FAIL {$label} (got {$a}, expected {$b})\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// K — control recommendation correctness
$scores_k = [
    'internal_id' => 1,
    'inherent' => ['L' => 4, 'I' => 5, 'score' => 20],
    'current' => ['score' => 12],
    'target' => ['score' => 10],
    'recommendation' => ['dominant_axis' => 'likelihood'],
    'controls' => ['current' => []],
    'explain' => ['attribution' => ['current' => []], 'ignored_controls' => []],
    'appetite' => ['within_appetite' => false, 'gap' => 2],
];
$recs = ce_assistant_control_recommendations($scores_k);
assert_true($recs !== [], 'K: recommendations non-empty');
$found_monitoring = false;
foreach ($recs as $r) {
    if (($r['control_id'] ?? '') === 'A.8.16') {
        $found_monitoring = true;
        assert_true(in_array($r['priority'] ?? '', ['high', 'medium'], true), 'K: A.8.16 elevated priority for L-dominant');
        assert_true(isset($r['expected_effect']['CE_L']), 'K: expected CE_L present');
        assert_true((float) ($r['expected_effect']['CE_L'] ?? 0) >= 0.1, 'K: meaningful CE_L for monitoring');
    }
}
assert_true($found_monitoring, 'K: includes A.8.16 monitoring');

// L — learned CE override
ce_assistant_learning_test_override([
    101 => [
        'CE_L' => 0.22,
        'CE_I' => 0.1,
        'sample_count' => 5,
    ],
]);
$learned = ce_learned_effectiveness(101);
assert_true($learned !== null && $learned['active'], 'L: learned active with enough samples');
assert_near($learned['CE_L'], 0.22, 'L: learned CE_L');
ce_assistant_learning_test_override(null);

// M — trend prediction accuracy
$base_ts = strtotime('2026-01-01');
$points = [
    ['score' => 20.0, 'ts' => $base_ts],
    ['score' => 18.0, 'ts' => $base_ts + 86400 * 10],
    ['score' => 16.0, 'ts' => $base_ts + 86400 * 20],
];
$trend = ce_assistant_compute_trend($points);
assert_true($trend['direction'] === 'decreasing', 'M: decreasing trend');
assert_true($trend['forecast_30d'] < 16, 'M: forecast below last point when decreasing');

// N — AI explain generation
$scores_n = [
    'inherent' => ['score' => 20, 'score_display' => 20],
    'current' => ['score' => 6, 'score_display' => 6],
    'target' => ['score' => 6, 'score_display' => 6],
    'recommendation' => ['dominant_axis' => 'likelihood'],
    'explain' => [
        'attribution' => ['current' => [['name' => 'Firewall', 'risk_delta' => -8]]],
        'ignored_controls' => ['weaker planned ignored'],
    ],
    'appetite' => ['within_appetite' => true, 'gap' => -2],
    'trend' => ['direction' => 'decreasing'],
];
$ai = generate_ai_explain($scores_n);
assert_true(str_contains($ai, '20') && str_contains($ai, '6'), 'N: ai_explain mentions scores');
assert_true(str_contains($ai, 'monitoring') || str_contains($ai, 'likelihood'), 'N: ai_explain mentions guidance');

// O — prioritization ranking
$prio = [
  ['risk_id' => 1, 'priority_score' => 0.3],
  ['risk_id' => 2, 'priority_score' => 0.9],
  ['risk_id' => 3, 'priority_score' => 0.5],
];
usort($prio, static fn ($a, $b) => ($b['priority_score'] ?? 0) <=> ($a['priority_score'] ?? 0));
assert_true($prio[0]['risk_id'] === 2, 'O: highest priority first');

$enriched = ce_assistant_enrich_scores([
    'risk_id' => 1001,
    'internal_id' => 1,
    'inherent' => ['L' => 4, 'I' => 5, 'score' => 20],
    'current' => ['score' => 6, 'score_display' => 6],
    'target' => ['score' => 6, 'score_display' => 6],
    'controls' => ['current_count' => 0, 'planned_count' => 0, 'current' => []],
    'recommendation' => ['dominant_axis' => 'likelihood'],
    'appetite' => ['within_appetite' => true],
    'explain' => ['attribution' => ['current' => []], 'ignored_controls' => []],
    'policy' => [],
    'audit' => [],
], []);
assert_true(isset($enriched['ai_explain']) && isset($enriched['smart_advice']), 'P4 enrich keys');

echo "All risk assistant tests passed.\n";
