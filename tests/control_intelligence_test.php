<?php

declare(strict_types=1);

/**
 * Phase 3B — Control intelligence foundation tests.
 *
 * Run: docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/control_intelligence_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_ai/bootstrap.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_control_analysis.php';

function ci_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

ControlIntelligenceService::ensureSchema();

// Test 1 — migration tables exist
ci_assert(table_exists('control_optimization_metrics'), 'Test1: control_optimization_metrics exists');
ci_assert(table_exists('control_risk_coverage'), 'Test1: control_risk_coverage exists');

// Test 2 — Control DTO
$control = new Control();
$control->id = 42;
$control->name = 'Access Control Policy';
$control->description = 'Defines access management requirements';
$control->deScore = 0.8;
$control->oceScore = 0.7;
ci_assert($control->id === 42 && $control->name !== '', 'Test2: Control DTO created');

// Test 3 — save metrics insert/update
$testControlId = 424242;
ci_assert(
    ControlIntelligenceService::saveMetrics($testControlId, [
        'de_score' => 0.75,
        'oce_score' => 0.65,
        'ce_score' => 0.7,
        'risk_reduction' => 55,
        'estimated_cost' => 12000,
        'source' => 'manual',
        'metadata' => ['test' => 'phase3b'],
    ]),
    'Test3: saveMetrics insert'
);
ci_assert(
    ControlIntelligenceService::saveMetrics($testControlId, [
        'de_score' => 0.8,
        'oce_score' => 0.7,
        'risk_reduction' => 60,
        'source' => 'ai',
    ]),
    'Test3: saveMetrics update'
);

$loaded = ControlIntelligenceService::getControl($testControlId);
if ($loaded === null) {
  // framework control may not exist — metrics-only path still validated via DB
    $db = db_open();
    $stmt = $db->prepare('SELECT de_score, risk_reduction FROM control_optimization_metrics WHERE entity_type = "control" AND entity_id = :id');
    $stmt->bindValue(':id', $testControlId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    ci_assert(is_array($row) && (float) $row['de_score'] === 0.8, 'Test3: metrics persisted');
} else {
    ci_assert($loaded->deScore === 0.8, 'Test3: getControl reads saved metrics');
}

// Test 4 — risk coverage link
$testRiskId = 434343;
ci_assert(
    ControlIntelligenceService::linkControlToRisk($testControlId, $testRiskId, [
        'effectiveness' => 72.5,
        'coverage_type' => 'primary',
        'source' => 'manual',
    ]),
    'Test4: linkControlToRisk insert'
);

$coverages = ControlIntelligenceService::getRiskControls($testRiskId);
ci_assert(count($coverages) >= 1, 'Test4: getRiskControls returns linked coverage');
ci_assert(
    ($coverages[0]['coverage']->controlId ?? 0) === $testControlId,
    'Test4: coverage control id matches'
);

// Test 5 — invalid AI JSON rejected
$invalidRejected = false;
try {
    JsonResponseParser::parseControlAnalysis('{"category":"preventive"}');
} catch (AIProviderException $e) {
    $invalidRejected = true;
}
ci_assert($invalidRejected, 'Test5: invalid AI JSON rejected');

$valid = JsonResponseParser::parseControlAnalysis(json_encode([
    'category' => 'preventive',
    'DE' => 0.7,
    'OCE' => 0.6,
    'CE' => 0.65,
    'risk_reduction' => 75,
    'cost' => 5000,
    'coverage' => [
        ['risk_id' => 123, 'effectiveness' => 65],
    ],
]));
ci_assert($valid['de_score'] === 0.7 && $valid['risk_reduction'] === 75.0, 'Test5: valid AI JSON parsed');

// Test 6 — RBAC unauthorized
ci_assert(!ce_ai_control_intelligence_user_can_manage(0), 'Test6: unauthorized user cannot manage control intelligence');

echo "\nAll control intelligence tests passed.\n";
