<?php

declare(strict_types=1);

/**
 * Phase 3E — deterministic risk treatment simulation tests.
 *
 * Run: docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/ai_risk_treatment_simulation_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_ai/bootstrap.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_risk_treatment_simulation.php';

function arts_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

/**
 * @return array<string, mixed>
 */
function arts_sample_context(): array
{
    return [
        'risk' => [
            'risk_id' => 99601,
            'risk_name' => 'Data breach exposure',
            'inherent_risk_score' => 16.0,
            'residual_risk_score' => 12.0,
            'likelihood' => 4.0,
            'impact' => 4.0,
        ],
        'controls' => [
            [
                'control_id' => 99610,
                'effectiveness' => 60.0,
                'coverage' => 80.0,
                'cost' => 5000.0,
                'linked_risks_count' => 3,
            ],
        ],
        'allowed_control_ids' => [99610, 99611],
        'optimization_context' => [
            'pareto' => [
                ['control_id' => 99610, 'rank' => 1],
            ],
            'portfolio' => [
                ['control_id' => 99610, 'selected' => true],
            ],
            'cross_risk' => [
                ['control_id' => 99610, 'rank' => 2],
            ],
        ],
        'recommended_action' => [
            'action' => 'enhance_control',
            'target_control_id' => 99610,
        ],
    ];
}

update_setting('ai_risk_treatment_simulation_enabled', '1');

arts_assert(class_exists('RiskTreatmentSimulationService'), 'Test1: service exists');
arts_assert(class_exists('RiskTreatmentSimulationResult'), 'Test1b: result model exists');

$enhance = RiskTreatmentSimulationService::simulate(arts_sample_context());
arts_assert($enhance->scenario === 'enhance_control', 'Test2: enhance_control scenario');
arts_assert($enhance->beforeRiskScore === 12.0, 'Test2: baseline residual used');
arts_assert($enhance->afterRiskScore < $enhance->beforeRiskScore, 'Test2: residual decreases');
arts_assert($enhance->riskReductionAbsolute > 0, 'Test2: positive absolute reduction');
arts_assert($enhance->confidence > 0.5, 'Test2: reasonable confidence');

$acceptContext = arts_sample_context();
$acceptContext['recommended_action'] = ['action' => 'accept_risk', 'target_control_id' => 0];
$accept = RiskTreatmentSimulationService::simulate($acceptContext);
arts_assert($accept->afterRiskScore === $accept->beforeRiskScore, 'Test3: accept_risk unchanged');
arts_assert($accept->riskReductionAbsolute === 0.0, 'Test3: zero reduction');

$transferContext = arts_sample_context();
$transferContext['recommended_action'] = ['action' => 'transfer_risk', 'target_control_id' => 0];
$transfer = RiskTreatmentSimulationService::simulate($transferContext);
arts_assert($transfer->afterRiskScore < $transfer->beforeRiskScore, 'Test4: transfer reduces risk');
arts_assert($transfer->afterRiskScore > 0, 'Test4: transfer does not zero risk');

$invalidContext = arts_sample_context();
unset($invalidContext['risk']['residual_risk_score']);
$invalidContext['risk']['residual_risk'] = null;
$invalidContext['risk']['current_risk'] = null;
$invalidContext['risk']['calculated_risk'] = null;
$fallback = RiskTreatmentSimulationService::simulate($invalidContext);
arts_assert($fallback->fallbackUsed === true, 'Test5: fallback on missing residual');
arts_assert($fallback->confidence === 0.0, 'Test5: zero confidence fallback');

$disallowedContext = arts_sample_context();
$disallowedContext['recommended_action'] = ['action' => 'add_control', 'target_control_id' => 99999];
$disallowed = RiskTreatmentSimulationService::simulate($disallowedContext);
arts_assert($disallowed->confidence < $enhance->confidence, 'Test6: disallowed control lowers confidence');

$payload = ce_ai_format_risk_treatment_simulation_response($enhance);
arts_assert(isset($payload['simulation']['impact']['risk_reduction_percent']), 'Test7: API payload shape');
arts_assert($payload['status'] === 'ok', 'Test7: ok status');

update_setting('ai_decision_log_enabled', '1');
$beforeCount = 0;
if (function_exists('table_exists') && (bool) table_exists('decision_log')) {
    $db = db_open();
    $beforeCount = (int) $db->query('SELECT COUNT(*) FROM decision_log WHERE decision_type = "risk_treatment_simulated"')->fetchColumn();
    db_close($db);
}

RiskTreatmentSimulationService::logSimulation($enhance);

if (function_exists('table_exists') && (bool) table_exists('decision_log')) {
    $db = db_open();
    $afterCount = (int) $db->query('SELECT COUNT(*) FROM decision_log WHERE decision_type = "risk_treatment_simulated"')->fetchColumn();
    db_close($db);
    arts_assert($afterCount === $beforeCount + 1, 'Test8: decision log entry created');
}

update_setting('ai_risk_treatment_simulation_enabled', '0');
arts_assert(!ce_ai_risk_treatment_simulation_enabled(), 'Test9: feature flag disabled');

echo "\nAll risk treatment simulation tests passed.\n";

// --- Multi-scenario comparison (Phase 3E.2) ---

update_setting('ai_risk_treatment_simulation_enabled', '1');

$compareContext = arts_sample_context();
unset($compareContext['recommended_action']);
$compareContext['allowed_control_ids'] = [99610, 99611];
$compareContext['controls'][0]['cost'] = 5000.0;

$comparison = RiskTreatmentSimulationService::compareScenarios($compareContext);
arts_assert($comparison->baselineRiskScore === 12.0, 'Test10: comparison baseline');
arts_assert(count($comparison->scenarios) >= 5, 'Test10: multiple scenarios generated');

$actions = array_map(static function (array $s): string {
    return (string) $s['action'];
}, $comparison->scenarios);
arts_assert(in_array('accept_risk', $actions, true), 'Test10: includes accept_risk');
arts_assert(in_array('transfer_risk', $actions, true), 'Test10: includes transfer_risk');
arts_assert(in_array('monitor', $actions, true), 'Test10: includes monitor');
arts_assert(in_array('enhance_control', $actions, true), 'Test10: includes enhance_control');
arts_assert(in_array('add_control', $actions, true), 'Test10: includes add_control for unlinked allowed id');

arts_assert($comparison->ranking['best_scenario'] !== null, 'Test11: best scenario ranked');
arts_assert($comparison->ranking['safest'] !== null, 'Test11: safest scenario ranked');
arts_assert($comparison->ranking['most_efficient'] !== null, 'Test11: most efficient ranked');

$bestAction = (string) ($comparison->ranking['best_scenario']['action'] ?? '');
arts_assert($bestAction !== '', 'Test11: best scenario has action');

$comparePayload = ce_ai_format_risk_treatment_comparison_response($comparison);
arts_assert(isset($comparePayload['scenarios']) && isset($comparePayload['ranking']), 'Test12: comparison API payload');

$fallbackCompare = RiskTreatmentSimulationService::compareScenarios([
    'risk' => ['risk_id' => 99699],
    'controls' => [],
    'allowed_control_ids' => [],
    'optimization_context' => ['pareto' => [], 'portfolio' => [], 'cross_risk' => []],
]);
arts_assert($fallbackCompare->fallbackUsed === true, 'Test13: comparison fallback on missing baseline');
arts_assert($fallbackCompare->scenarios === [], 'Test13: empty scenarios on fallback');

update_setting('ai_decision_log_enabled', '1');
$beforeCompared = 0;
if (function_exists('table_exists') && (bool) table_exists('decision_log')) {
    $db = db_open();
    $beforeCompared = (int) $db->query('SELECT COUNT(*) FROM decision_log WHERE decision_type = "risk_treatment_compared"')->fetchColumn();
    db_close($db);
}
RiskTreatmentSimulationService::logComparison($comparison);
if (function_exists('table_exists') && (bool) table_exists('decision_log')) {
    $db = db_open();
    $afterCompared = (int) $db->query('SELECT COUNT(*) FROM decision_log WHERE decision_type = "risk_treatment_compared"')->fetchColumn();
    db_close($db);
    arts_assert($afterCompared === $beforeCompared + 1, 'Test14: comparison decision log entry');
}

echo "\nAll risk treatment comparison tests passed.\n";
