<?php

declare(strict_types=1);

/**
 * Phase 3D — AI risk treatment advisor tests (mock provider, no live AI).
 *
 * Run: docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/ai_risk_treatment_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_ai/bootstrap.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_risk_treatment.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_control_analysis.php';

class MockRiskTreatmentProvider implements AIProviderInterface
{
    /** @var string */
    private $responseText;

    public function __construct(string $responseText)
    {
        $this->responseText = $responseText;
    }

    public function getId(): string
    {
        return 'mock';
    }

    public function test(): bool
    {
        return true;
    }

    public function complete(array $messages, AICompletionOptions $options): AICompletionResult
    {
        return new AICompletionResult($this->responseText, [], 'mock-model', 'mock');
    }
}

function art_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

function art_sample_context(int $riskId = 99501): array
{
    return [
        'risk' => [
            'risk_id' => $riskId,
            'subject' => 'Test Risk',
            'status' => 'Open',
            'calculated_risk' => 12.5,
        ],
        'controls' => [
            [
                'control_id' => 99510,
                'name' => 'Access Control',
                'effectiveness' => 65,
                'confidence_score' => 0.8,
            ],
        ],
        'pareto_controls' => [
            ['control_id' => 99510, 'pareto_rank' => 1, 'risk_reduction' => 80],
        ],
        'portfolio_controls' => [],
        'cross_risk_controls' => [
            ['control_id' => 99510, 'cross_risk_rank' => 2, 'strategic_score' => 70],
        ],
        'history' => [],
        'allowed_control_ids' => [99510],
    ];
}

function art_valid_payload(array $overrides = []): string
{
    return json_encode(array_merge([
        'recommended_action' => 'enhance_control',
        'target_control_id' => 99510,
        'confidence' => 0.82,
        'reasoning' => 'Control exists but effectiveness is low while Pareto-optimal.',
        'supporting_data' => [
            'pareto_rank' => 1,
            'cross_risk_rank' => 2,
        ],
    ], $overrides));
}

ControlIntelligenceService::ensureSchema();
update_setting('ai_risk_treatment_enabled', '1');
update_setting('ai_decision_log_enabled', '1');

// Test 1 — service exists
art_assert(class_exists('AIRiskTreatmentService'), 'Test1: AIRiskTreatmentService exists');
art_assert(method_exists(AIRiskTreatmentService::class, 'recommend'), 'Test1: recommend method exists');

// Test 2 — valid response parsing
$provider = new MockRiskTreatmentProvider(art_valid_payload());
$completion = $provider->complete([], new AICompletionOptions(256));
$valid = AIRiskTreatmentService::recommendFromCompletion(99501, $completion, $provider, art_sample_context());
art_assert($valid->recommendedAction === 'enhance_control', 'Test2: valid action parsed');
art_assert($valid->targetControlId === 99510, 'Test2: valid target control parsed');
art_assert(abs($valid->confidence - 0.82) < 0.0001, 'Test2: confidence parsed');

// Test 3 — invalid AI response fallback
$invalidProvider = new MockRiskTreatmentProvider('{"recommended_action":"delete_everything"}');
$invalidCompletion = $invalidProvider->complete([], new AICompletionOptions(256));
$fallback = AIRiskTreatmentService::recommendFromCompletion(99501, $invalidCompletion, $invalidProvider, art_sample_context());
art_assert($fallback->recommendedAction === 'monitor', 'Test3: invalid response falls back to monitor');
art_assert($fallback->confidence === 0.0, 'Test3: fallback confidence is zero');
art_assert(!empty($fallback->metadata['fallback_used']), 'Test3: fallback flag set');

// Test 4 — RBAC enforced
art_assert(!ce_ai_risk_treatment_user_can_view(0), 'Test4: unauthorized user cannot view treatment advisor');

// Test 5 — feature flag off
update_setting('ai_risk_treatment_enabled', '0');
art_assert(!ce_ai_risk_treatment_enabled(), 'Test5: feature flag disabled');
update_setting('ai_risk_treatment_enabled', '1');

// Test 6 — API schema validation
$apiPayload = ce_ai_format_risk_treatment_response($valid);
art_assert(($apiPayload['status'] ?? '') === 'ok', 'Test6: API status ok');
art_assert(isset($apiPayload['risk_id'], $apiPayload['recommendation']), 'Test6: API schema keys present');
art_assert(isset(
    $apiPayload['recommendation']['recommended_action'],
    $apiPayload['recommendation']['confidence'],
    $apiPayload['recommendation']['reasoning']
), 'Test6: recommendation schema valid');

// Test 7 — decision log triggered
$beforeCount = 0;
if (table_exists('decision_log')) {
    $db = db_open();
    $beforeCount = (int) $db->query('SELECT COUNT(*) FROM decision_log WHERE decision_type = "risk_treatment_recommended"')->fetchColumn();
    db_close($db);
}
$logProvider = new MockRiskTreatmentProvider(art_valid_payload(['confidence' => 0.77]));
$logCompletion = $logProvider->complete([], new AICompletionOptions(256));
AIRiskTreatmentService::recommendFromCompletion(99502, $logCompletion, $logProvider, art_sample_context(99502));
if (table_exists('decision_log')) {
    $db = db_open();
    $afterCount = (int) $db->query('SELECT COUNT(*) FROM decision_log WHERE decision_type = "risk_treatment_recommended"')->fetchColumn();
    db_close($db);
    art_assert($afterCount > $beforeCount, 'Test7: decision log entry created');
} else {
    art_assert(true, 'Test7: decision log table unavailable skipped');
}

// Test 8 — no hallucinated control IDs
$hallucinatedProvider = new MockRiskTreatmentProvider(art_valid_payload(['target_control_id' => 99999999]));
$hallucinatedCompletion = $hallucinatedProvider->complete([], new AICompletionOptions(256));
$hallucinated = AIRiskTreatmentService::recommendFromCompletion(99501, $hallucinatedCompletion, $hallucinatedProvider, art_sample_context());
art_assert($hallucinated->recommendedAction === 'monitor', 'Test8: hallucinated control ID rejected');
art_assert(!empty($hallucinated->metadata['fallback_used']), 'Test8: fallback used for hallucinated control');

// Test 9 — confidence within [0,1]
try {
    JsonResponseParser::parseRiskTreatment(art_valid_payload(['confidence' => 1.5]), [99510]);
    art_assert(false, 'Test9: confidence above 1 rejected');
} catch (AIProviderException $e) {
    art_assert(true, 'Test9: confidence above 1 rejected');
}
$bounded = JsonResponseParser::parseRiskTreatment(art_valid_payload(['confidence' => 0.55]), [99510]);
art_assert($bounded['confidence'] >= 0 && $bounded['confidence'] <= 1, 'Test9: valid confidence accepted');

echo "\nAll AI risk treatment advisor tests passed.\n";
