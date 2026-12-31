<?php

declare(strict_types=1);

/**
 * Phase 3C.1 — Pareto frontier engine tests.
 *
 * Run: docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/pareto_engine_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_ai/bootstrap.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_optimization.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_control_analysis.php';

function pareto_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

function pareto_score(
    int $controlId,
    float $cost,
    float $riskReduction,
    float $ceScore = 0.8,
    float $confidence = 0.5
): ControlOptimizationScore {
    $score = new ControlOptimizationScore();
    $score->controlId = $controlId;
    $score->cost = $cost;
    $score->riskReduction = $riskReduction;
    $score->ceScore = $ceScore;
    $score->confidenceScore = $confidence;

    return $score;
}

ControlIntelligenceService::ensureSchema();

// Test 1 — ParetoEngine class exists
pareto_assert(class_exists('ParetoEngine'), 'Test1: ParetoEngine class exists');
pareto_assert(method_exists(ParetoEngine::class, 'compute'), 'Test1: ParetoEngine::compute exists');

// Test 2 — dominated control removed
$dominatedInput = [
    pareto_score(1, 100, 90, 0.9, 0.9),
    pareto_score(2, 200, 70, 0.8, 0.8),
];
$dominatedResult = ParetoEngine::compute($dominatedInput);
pareto_assert(count($dominatedResult) === 1, 'Test2: only one non-dominated control remains');
pareto_assert($dominatedResult[0]->controlId === 1, 'Test2: dominated control removed (A remains)');

// Test 3 — tradeoff controls remain
$tradeoffInput = [
    pareto_score(10, 100, 60, 0.7, 0.6),
    pareto_score(11, 300, 90, 0.9, 0.8),
];
$tradeoffResult = ParetoEngine::compute($tradeoffInput);
pareto_assert(count($tradeoffResult) === 2, 'Test3: tradeoff controls both remain on frontier');

// Test 4 — equal controls produce one deterministic result
$equalInput = [
    pareto_score(20, 150, 75, 0.85, 0.7),
    pareto_score(21, 150, 75, 0.85, 0.7),
];
$equalResult = ParetoEngine::compute($equalInput);
pareto_assert(count($equalResult) === 1, 'Test4: equal controls deduplicated to one result');
pareto_assert($equalResult[0]->controlId === 20, 'Test4: lowest control_id kept deterministically');

// Test 5 — ControlOptimizationService reads DB data
$testControlId = 97001;
$testRiskId = 97002;

ControlIntelligenceService::saveMetrics($testControlId, [
    'cost' => 5000,
    'risk_reduction' => 80,
    'ce_score' => 0.85,
    'de_score' => 0.8,
    'source' => 'manual',
]);
ControlIntelligenceService::linkControlToRisk($testControlId, $testRiskId, [
    'effectiveness' => 82,
    'coverage_type' => 'primary',
    'source' => 'manual',
    'confidence_score' => 0.9,
]);

$loaded = ControlOptimizationService::getControlsForRisk($testRiskId);
pareto_assert(count($loaded) >= 1, 'Test5: service loads controls for risk');
$matched = null;
foreach ($loaded as $item) {
    if ($item->controlId === $testControlId) {
        $matched = $item;
        break;
    }
}
pareto_assert($matched instanceof ControlOptimizationScore, 'Test5: linked control found');
pareto_assert(abs($matched->cost - 5000.0) < 0.01, 'Test5: cost loaded from metrics');
pareto_assert(abs($matched->riskReduction - 80.0) < 0.01, 'Test5: risk_reduction loaded from metrics');

update_setting('ai_pareto_optimization_enabled', '1');
$paretoForRisk = ControlOptimizationService::computeParetoForRisk($testRiskId);
pareto_assert(($paretoForRisk['pareto_count'] ?? 0) >= 1, 'Test5: computeParetoForRisk returns frontier');

// Test 6 — RBAC unauthorized rejected
pareto_assert(!ce_ai_control_intelligence_user_can_manage(0), 'Test6: unauthorized user cannot manage optimization');

// Test 7 — API response schema
$apiPayload = ce_ai_build_pareto_api_response($testRiskId, $paretoForRisk);
pareto_assert(($apiPayload['status'] ?? '') === 'ok', 'Test7: API payload status ok');
pareto_assert(isset($apiPayload['risk_id'], $apiPayload['count'], $apiPayload['pareto_controls']), 'Test7: API payload schema keys present');
pareto_assert(is_array($apiPayload['pareto_controls']), 'Test7: pareto_controls is array');
if ($apiPayload['pareto_controls'] !== []) {
    $first = $apiPayload['pareto_controls'][0];
    pareto_assert(
        isset($first['control_id'], $first['risk_reduction'], $first['ce_score'], $first['confidence_score']),
        'Test7: pareto control item schema valid'
    );
}

// DTO helpers
$dto = ControlOptimizationScore::fromArray([
    'control_id' => 99,
    'cost' => 1000,
    'risk_reduction' => 55,
    'ce_score' => 0.77,
    'confidence_score' => 0.6,
]);
pareto_assert($dto->toArray()['control_id'] === 99, 'DTO fromArray/toArray roundtrip');

echo "\nAll Pareto engine tests passed.\n";
