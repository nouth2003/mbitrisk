<?php

declare(strict_types=1);

/**
 * Phase 3B.1 — Control AI integration tests (mock provider, no live API).
 *
 * Run: docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/control_ai_integration_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_ai/bootstrap.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_control_analysis.php';

class MockControlAnalysisProvider implements AIProviderInterface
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

function cai_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

function cai_base_payload(array $overrides = []): array
{
    return array_merge([
        'category' => 'preventive',
        'risk_reduction' => 75,
        'cost' => 5000,
        'coverage' => [
            ['risk_id' => 123, 'effectiveness' => 70],
        ],
    ], $overrides);
}

function cai_analyze_json(array $payload, int $controlId = 9001): array
{
    $control = new Control();
    $control->id = $controlId;
    $control->name = 'Integration Test Control';

    $provider = new MockControlAnalysisProvider(json_encode($payload));
    $completion = $provider->complete([], new AICompletionOptions(256));

    return ControlAnalysisService::analyzeFromCompletion($control, $completion, $provider);
}

update_setting('ai_decision_log_enabled', '1');
ControlIntelligenceService::ensureSchema();

// Test 1 — AI missing CE: calculated 0.88
$result1 = cai_analyze_json(cai_base_payload([
    'DE' => 0.7,
    'OCE' => 0.6,
]));
cai_assert(abs((float) $result1['ce_score'] - 0.88) < 0.0001, 'Test1: missing CE calculated as 0.88');

// Test 2 — AI CE incorrect: ce_corrected=true
$result2 = cai_analyze_json(cai_base_payload([
    'DE' => 0.7,
    'OCE' => 0.6,
    'CE' => 0.5,
]));
cai_assert(!empty($result2['ce_metadata']['ce_corrected']), 'Test2: incorrect CE corrected');
cai_assert(abs((float) $result2['ce_score'] - 0.88) < 0.0001, 'Test2: CE overridden to calculated value');

// Test 3 — AI CE valid: no correction
$result3 = cai_analyze_json(cai_base_payload([
    'DE' => 0.7,
    'OCE' => 0.6,
    'CE' => 0.87,
]));
cai_assert(empty($result3['ce_metadata']['ce_corrected']), 'Test3: valid CE not corrected');

// Test 4 — coverage confidence for AI source
$coverage = $result1['coverage_candidates'][0] ?? [];
cai_assert(
    isset($coverage['confidence_score']) && abs((float) $coverage['confidence_score'] - 0.5) < 0.0001,
    'Test4: AI coverage confidence is 0.5'
);
cai_assert(ce_ai_coverage_confidence_for_source('manual') === 1.0, 'Test4: manual confidence is 1.0');

// Test 5 — RBAC scope unauthorized
cai_assert(!rbac_can_access_control(0, 9001), 'Test5: unauthorized user blocked from control scope');

// Test 6 — decision log metadata versioning
$logId = DecisionLogService::logControlAiAnalyzed(9001, 'mock', 'mock-model', [
    'analysis_version' => AIControlAnalysisConfig::ANALYSIS_VERSION,
    'prompt_version' => AIControlAnalysisConfig::PROMPT_VERSION,
    'corrected_ce' => true,
    'coverage_count' => 1,
]);
cai_assert($logId > 0, 'Test6: decision log entry created');
$logRow = DecisionLogService::findById($logId);
cai_assert(
    is_array($logRow)
    && ($logRow['metadata']['analysis_version'] ?? '') === AIControlAnalysisConfig::ANALYSIS_VERSION
    && ($logRow['metadata']['prompt_version'] ?? '') === AIControlAnalysisConfig::PROMPT_VERSION,
    'Test6: decision log metadata includes versions'
);

cai_assert(
    ($result1['analysis_version'] ?? '') === AIControlAnalysisConfig::ANALYSIS_VERSION
    && ($result1['prompt_version'] ?? '') === AIControlAnalysisConfig::PROMPT_VERSION,
    'Test6: analysis response includes version metadata'
);

echo "\nAll control AI integration tests passed.\n";
