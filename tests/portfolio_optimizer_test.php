<?php

declare(strict_types=1);

/**
 * Phase 3C.2 — Portfolio optimizer tests.
 *
 * Run: docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/portfolio_optimizer_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_ai/bootstrap.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_portfolio_optimization.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_control_analysis.php';

function portfolio_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

function portfolio_score(
    int $controlId,
    float $cost,
    float $riskReduction,
    float $ceScore = 0.8,
    float $confidence = 1.0,
    array $metadata = []
): ControlOptimizationScore {
    $score = new ControlOptimizationScore();
    $score->controlId = $controlId;
    $score->cost = $cost;
    $score->riskReduction = $riskReduction;
    $score->ceScore = $ceScore;
    $score->confidenceScore = $confidence;
    $score->metadata = $metadata;

    return $score;
}

ControlIntelligenceService::ensureSchema();

// Test 1 — DTO creation
$dto = PortfolioOptimizationResult::fromArray([
    'budget' => 100000,
    'total_cost' => 45000,
    'estimated_risk_reduction' => 72,
    'coverage_score' => 0.75,
    'covered_risks' => [1, 2, 3],
    'selected_controls' => [
        [
            'control_id' => 10,
            'cost' => 45000,
            'risk_reduction' => 72,
            'ce_score' => 0.85,
            'confidence_score' => 0.9,
        ],
    ],
]);
portfolio_assert($dto->budget === 100000.0, 'Test1: DTO budget parsed');
portfolio_assert(count($dto->selectedControls) === 1, 'Test1: DTO selected controls hydrated');
portfolio_assert($dto->toArray()['coverage_score'] === 0.75, 'Test1: DTO toArray works');

// Test 2 — Optimizer class exists
portfolio_assert(class_exists('PortfolioOptimizer'), 'Test2: PortfolioOptimizer class exists');
portfolio_assert(method_exists(PortfolioOptimizer::class, 'optimize'), 'Test2: optimize method exists');

// Test 3 — budget constraint respected (select by efficiency)
$budgetControls = [
    portfolio_score(1, 50, 60, 0.8, 1.0),
    portfolio_score(2, 80, 90, 0.9, 1.0),
];
$budgetCoverage = [1 => [101], 2 => [101]];
$budgetResult = PortfolioOptimizer::optimize($budgetControls, $budgetCoverage, 100, [101]);
portfolio_assert(count($budgetResult->selectedControls) === 1, 'Test3: only one control fits budget');
portfolio_assert($budgetResult->selectedControls[0]->controlId === 1, 'Test3: higher efficiency control selected first');
portfolio_assert($budgetResult->totalCost <= 100, 'Test3: budget constraint respected');

// Test 4 — multi-risk coverage preferred
$multiA = portfolio_score(10, 100, 70, 0.8, 1.0);
$multiB = portfolio_score(11, 100, 70, 0.8, 1.0);
$multiCoverage = [
    10 => [1, 2, 3],
    11 => [1],
];
$multiRanked = PortfolioOptimizer::optimize([$multiA, $multiB], $multiCoverage, 100, [1, 2, 3]);
portfolio_assert(
    $multiRanked->selectedControls[0]->controlId === 10,
    'Test4: multi-risk control preferred over single-risk control'
);

// Test 5 — dominated controls removed
$paretoDominated = [
    portfolio_score(20, 100, 90, 0.9, 1.0),
    portfolio_score(21, 200, 70, 0.8, 0.8),
];
$paretoCoverage = [20 => [201], 21 => [201]];
$paretoResult = PortfolioOptimizer::optimize($paretoDominated, $paretoCoverage, 500, [201]);
portfolio_assert(count($paretoResult->selectedControls) === 1, 'Test5: dominated control removed before selection');
portfolio_assert($paretoResult->selectedControls[0]->controlId === 20, 'Test5: non-dominated control selected');

// Test 6 — missing cost ignored
$missingCost = portfolio_score(30, 999999999, 95, 0.9, 1.0, ['cost_missing' => true]);
$knownCost = portfolio_score(31, 100, 60, 0.7, 1.0);
$missingCoverage = [30 => [301], 31 => [301]];
$missingResult = PortfolioOptimizer::optimize([$missingCost, $knownCost], $missingCoverage, 500, [301]);
portfolio_assert(count($missingResult->selectedControls) === 1, 'Test6: missing cost control ignored');
portfolio_assert($missingResult->selectedControls[0]->controlId === 31, 'Test6: known-cost control selected');

// Test 7 — zero budget returns empty
$zeroResult = PortfolioOptimizer::optimize([portfolio_score(40, 50, 80)], [40 => [401]], 0, [401]);
portfolio_assert($zeroResult->selectedControls === [], 'Test7: zero budget returns empty portfolio');
portfolio_assert($zeroResult->totalCost === 0.0, 'Test7: zero budget total cost is zero');

// Test 8 — RBAC unauthorized denied
portfolio_assert(!ce_ai_control_intelligence_user_can_manage(0), 'Test8: unauthorized user cannot manage portfolio optimization');

// Test 9 — API schema validation
$testControlA = 98001;
$testControlB = 98002;
$testRisk1 = 98011;
$testRisk2 = 98012;
$testRisk3 = 98013;

ControlIntelligenceService::saveMetrics($testControlA, [
    'cost' => 50000,
    'risk_reduction' => 80,
    'ce_score' => 0.85,
    'de_score' => 0.8,
    'source' => 'manual',
]);
ControlIntelligenceService::saveMetrics($testControlB, [
    'cost' => 120000,
    'risk_reduction' => 92,
    'ce_score' => 0.91,
    'de_score' => 0.85,
    'source' => 'manual',
]);
ControlIntelligenceService::linkControlToRisk($testControlA, $testRisk1, [
    'effectiveness' => 82,
    'source' => 'manual',
    'confidence_score' => 0.9,
]);
ControlIntelligenceService::linkControlToRisk($testControlA, $testRisk2, [
    'effectiveness' => 82,
    'source' => 'manual',
    'confidence_score' => 0.9,
]);
ControlIntelligenceService::linkControlToRisk($testControlA, $testRisk3, [
    'effectiveness' => 82,
    'source' => 'manual',
    'confidence_score' => 0.9,
]);
ControlIntelligenceService::linkControlToRisk($testControlB, $testRisk1, [
    'effectiveness' => 90,
    'source' => 'manual',
    'confidence_score' => 0.7,
]);

update_setting('ai_portfolio_optimization_enabled', '1');
$apiPayload = ce_ai_build_portfolio_api_response([$testRisk1, $testRisk2, $testRisk3], 500000);
portfolio_assert(($apiPayload['status'] ?? '') === 'ok', 'Test9: API payload status ok');
portfolio_assert(isset($apiPayload['budget'], $apiPayload['selected_controls'], $apiPayload['summary']), 'Test9: API schema keys present');
portfolio_assert(isset(
    $apiPayload['summary']['selected_count'],
    $apiPayload['summary']['total_cost'],
    $apiPayload['summary']['estimated_risk_reduction'],
    $apiPayload['summary']['covered_risk_count']
), 'Test9: summary schema valid');

echo "\nAll portfolio optimizer tests passed.\n";
