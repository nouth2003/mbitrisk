<?php

declare(strict_types=1);

/**
 * Phase 3C.3 — Cross-risk optimizer tests.
 *
 * Run: docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/cross_risk_optimizer_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_ai/bootstrap.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_cross_risk_optimization.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_control_analysis.php';

function cross_risk_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

function cross_risk_build_score(
    int $controlId,
    array $riskIds,
    float $avgRiskReduction,
    float $avgConfidence,
    float $totalCost
): CrossRiskControlScore {
    $score = new CrossRiskControlScore();
    $score->controlId = $controlId;
    $score->riskIds = $riskIds;
    $score->coveredRiskCount = count($riskIds);
    $score->avgRiskReduction = $avgRiskReduction;
    $score->avgConfidence = $avgConfidence;
    $score->totalCost = $totalCost;

    return $score;
}

ControlIntelligenceService::ensureSchema();
update_setting('ai_cross_risk_optimization_enabled', '1');

// Test 1 — aggregation works
$aggControlA = 99001;
$aggControlB = 99002;
$aggRisk1 = 99011;
$aggRisk2 = 99012;
$aggRisk3 = 99013;

ControlIntelligenceService::saveMetrics($aggControlA, [
    'cost' => 10000,
    'risk_reduction' => 80,
    'ce_score' => 0.85,
    'source' => 'manual',
]);
ControlIntelligenceService::saveMetrics($aggControlB, [
    'cost' => 15000,
    'risk_reduction' => 70,
    'ce_score' => 0.75,
    'source' => 'manual',
]);
ControlIntelligenceService::linkControlToRisk($aggControlA, $aggRisk1, [
    'effectiveness' => 80,
    'source' => 'manual',
    'confidence_score' => 0.9,
]);
ControlIntelligenceService::linkControlToRisk($aggControlA, $aggRisk2, [
    'effectiveness' => 80,
    'source' => 'manual',
    'confidence_score' => 0.9,
]);
ControlIntelligenceService::linkControlToRisk($aggControlA, $aggRisk3, [
    'effectiveness' => 80,
    'source' => 'manual',
    'confidence_score' => 0.9,
]);
ControlIntelligenceService::linkControlToRisk($aggControlB, $aggRisk1, [
    'effectiveness' => 70,
    'source' => 'manual',
    'confidence_score' => 0.8,
]);

$aggregated = CrossRiskAggregationService::aggregateControls([$aggRisk1, $aggRisk2, $aggRisk3]);
cross_risk_assert(isset($aggregated[$aggControlA]), 'Test1: aggregation groups multi-risk control');
cross_risk_assert(count($aggregated[$aggControlA]['risk_ids']) === 3, 'Test1: aggregation collects three risks');

// Test 2 — multi-risk control ranks higher
$multi = cross_risk_build_score(1, [101, 102, 103], 78, 0.88, 50000);
$single = cross_risk_build_score(2, [101], 78, 0.88, 50000);
$rankedMulti = CrossRiskOptimizer::rank([$single, $multi]);
cross_risk_assert($rankedMulti[0]->controlId === 1, 'Test2: multi-risk control ranks higher');

// Test 3 — single-risk control lower score
cross_risk_assert($rankedMulti[1]->controlId === 2, 'Test3: single-risk control ranks lower');
cross_risk_assert($rankedMulti[0]->strategicScore > $rankedMulti[1]->strategicScore, 'Test3: strategic score higher for multi-risk');

// Test 4 — missing cost handled (efficiency = 0)
$missingCost = cross_risk_build_score(3, [201, 202], 75, 0.9, 0);
$knownCost = cross_risk_build_score(4, [201], 75, 0.9, 10000);
$rankedCost = CrossRiskOptimizer::rank([$missingCost, $knownCost]);
$missingEfficiency = null;
foreach ($rankedCost as $row) {
    if ($row->controlId === 3) {
        $missingEfficiency = $row->metadata['cost_efficiency'] ?? null;
    }
}
cross_risk_assert($missingEfficiency === 0.0, 'Test4: missing cost yields zero efficiency');

// Test 5 — sorting correct
$low = cross_risk_build_score(5, [301], 50, 0.5, 10000);
$high = cross_risk_build_score(6, [302, 303, 304], 90, 0.95, 20000);
$rankedSort = CrossRiskOptimizer::rank([$low, $high]);
cross_risk_assert($rankedSort[0]->controlId === 6, 'Test5: highest strategic score sorted first');

// Test 6 — limit param works
$limited = CrossRiskOptimizationService::getRankedControls([$aggRisk1, $aggRisk2, $aggRisk3], 1);
cross_risk_assert(count($limited) === 1, 'Test6: limit parameter respected');

// Test 7 — RBAC enforced
cross_risk_assert(!ce_ai_control_intelligence_user_can_view(0), 'Test7: unauthorized user cannot view cross-risk optimization');
cross_risk_assert(ce_ai_control_intelligence_user_can_manage(1) || !ce_ai_control_intelligence_user_can_view(1), 'Test7: view/manage RBAC helpers callable');

// Test 8 — empty dataset safe
$emptyRanked = CrossRiskOptimizationService::getRankedControls([999999991, 999999992], 20);
cross_risk_assert($emptyRanked === [], 'Test8: empty dataset returns empty ranking');

// Test 9 — API schema validation
$apiPayload = ce_ai_build_cross_risk_api_response([$aggRisk1, $aggRisk2, $aggRisk3], 5);
cross_risk_assert(($apiPayload['status'] ?? '') === 'ok', 'Test9: API status ok');
cross_risk_assert(isset($apiPayload['controls']) && is_array($apiPayload['controls']), 'Test9: API controls array present');
if ($apiPayload['controls'] !== []) {
    $first = $apiPayload['controls'][0];
    cross_risk_assert(
        isset($first['control_id'], $first['covered_risk_count'], $first['strategic_score'], $first['risk_ids']),
        'Test9: API control item schema valid'
    );
}

$dto = CrossRiskControlScore::fromArray([
    'control_id' => 77,
    'covered_risk_count' => 2,
    'risk_ids' => [1, 2],
    'avg_risk_reduction' => 70,
    'avg_confidence' => 0.8,
    'strategic_score' => 55.5,
]);
cross_risk_assert($dto->toArray()['control_id'] === 77, 'DTO fromArray/toArray roundtrip');

echo "\nAll cross-risk optimizer tests passed.\n";
