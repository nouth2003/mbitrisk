<?php

declare(strict_types=1);

/**
 * Phase 3B.2 — Control analysis history tests (mock data, no live AI).
 *
 * Run: docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/control_analysis_history_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_ai/bootstrap.php';

class MockHistoryAnalysisProvider implements AIProviderInterface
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

function cah_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

function cah_sample_analysis(array $overrides = []): array
{
    return array_merge([
        'control_category' => 'preventive',
        'de_score' => 0.7,
        'oce_score' => 0.6,
        'ce_score' => 0.88,
        'risk_reduction' => 75.0,
        'estimated_cost' => 5000.0,
        'coverage_candidates' => [
            ['risk_id' => 123, 'effectiveness' => 70.0, 'confidence_score' => 0.5],
        ],
        'ce_metadata' => ['ce_corrected' => false],
        'analysis_version' => AIControlAnalysisConfig::ANALYSIS_VERSION,
        'prompt_version' => AIControlAnalysisConfig::PROMPT_VERSION,
        'provider' => 'anthropic',
        'model' => 'claude-3-7-sonnet',
    ], $overrides);
}

function cah_sample_snapshot(int $controlId, string $name = 'History Test Control', ?string $description = 'Defines access requirements'): array
{
    return [
        'control_id' => $controlId,
        'control_name' => $name,
        'control_description' => $description,
        'existing_metadata' => ['source' => 'test'],
    ];
}

function cah_analyze_mock(int $controlId = 95001): array
{
    $control = new Control();
    $control->id = $controlId;
    $control->name = 'History Test Control';
    $control->description = 'Defines access requirements';
    $control->metadata = ['source' => 'test'];

    $payload = json_encode([
        'category' => 'preventive',
        'DE' => 0.7,
        'OCE' => 0.6,
        'CE' => 0.88,
        'risk_reduction' => 75,
        'cost' => 5000,
        'coverage' => [
            ['risk_id' => 123, 'effectiveness' => 70],
        ],
    ]);

    $provider = new MockHistoryAnalysisProvider($payload);
    $completion = $provider->complete([], new AICompletionOptions(256));

    return ControlAnalysisService::analyzeFromCompletion($control, $completion, $provider);
}

ControlAnalysisHistoryService::ensureSchema();

// Test 1 — migration table exists
cah_assert(table_exists('control_ai_analysis_history'), 'Test1: control_ai_analysis_history table exists');

$testControlId = 95001;
$metadata = [
    'provider' => 'anthropic',
    'model' => 'claude-3-7-sonnet',
    'analysis_version' => AIControlAnalysisConfig::ANALYSIS_VERSION,
    'prompt_version' => AIControlAnalysisConfig::PROMPT_VERSION,
    'input_snapshot' => cah_sample_snapshot($testControlId),
    'input_hash' => ControlAnalysisHistoryService::generateInputHash(cah_sample_snapshot($testControlId)),
];

// Test 6 — feature disabled: no insert
update_setting('ai_control_analysis_history_enabled', '0');

$db = db_open();
$beforeCount = (int) $db->query('SELECT COUNT(*) FROM control_ai_analysis_history')->fetchColumn();
db_close($db);

$disabledId = ControlAnalysisHistoryService::save($testControlId, cah_sample_analysis(), $metadata);
cah_assert($disabledId === 0, 'Test6: feature disabled returns 0');

$db = db_open();
$afterDisabledCount = (int) $db->query('SELECT COUNT(*) FROM control_ai_analysis_history')->fetchColumn();
db_close($db);
cah_assert($beforeCount === $afterDisabledCount, 'Test6: feature disabled performs no insert');

// Test 2 & 7 — feature enabled: insert history
update_setting('ai_control_analysis_history_enabled', '1');

$historyId = ControlAnalysisHistoryService::save($testControlId, cah_sample_analysis(), $metadata);
cah_assert($historyId > 0, 'Test2: save history inserts analysis');
cah_assert($historyId > 0, 'Test7: feature enabled inserts history');

$db = db_open();
$stmt = $db->prepare('SELECT ce_score, risk_reduction, input_hash FROM control_ai_analysis_history WHERE id = :id');
$stmt->bindValue(':id', $historyId, PDO::PARAM_INT);
$stmt->execute();
$row = $stmt->fetch(PDO::FETCH_ASSOC);
db_close($db);

cah_assert(is_array($row) && abs((float) $row['ce_score'] - 0.88) < 0.0001, 'Test2: ce_score persisted');
cah_assert((string) $row['input_hash'] === (string) $metadata['input_hash'], 'Test2: input_hash persisted');

// Test 3 — findLatest retrieval
$latest = ControlAnalysisHistoryService::findLatest($testControlId);
cah_assert($latest instanceof ControlAIAnalysisHistory && $latest->id === $historyId, 'Test3: findLatest returns newest record');

// Test 4 — same input produces same hash
$snapshotA = cah_sample_snapshot($testControlId);
$hashA1 = ControlAnalysisHistoryService::generateInputHash($snapshotA);
$hashA2 = ControlAnalysisHistoryService::generateInputHash($snapshotA);
cah_assert($hashA1 === $hashA2, 'Test4: same input produces same hash');

// Test 5 — different control produces different hash
$snapshotB = cah_sample_snapshot($testControlId + 1, 'Different Control');
$hashB = ControlAnalysisHistoryService::generateInputHash($snapshotB);
cah_assert($hashA1 !== $hashB, 'Test5: different control produces different hash');

// Compare endpoint data shape
$historyIdB = ControlAnalysisHistoryService::save(
    $testControlId,
    cah_sample_analysis(['ce_score' => 0.92, 'risk_reduction' => 80.0, 'model' => 'claude-4-opus']),
    array_merge($metadata, ['model' => 'claude-4-opus'])
);
cah_assert($historyIdB > 0, 'compare setup: second history row saved');

$comparison = ControlAnalysisHistoryService::compare($testControlId, $historyId, $historyIdB);
cah_assert(isset($comparison['ce_change']['delta']) && abs((float) $comparison['ce_change']['delta'] - 0.04) < 0.0001, 'compare: ce delta calculated');
cah_assert($comparison['model_changed'] === true, 'compare: model_changed detected');

// Test 8 — decision log contains analysis_history_id when history + logging enabled
update_setting('ai_decision_log_enabled', '1');
update_setting('ai_control_analysis_history_enabled', '1');

$analysisResult = cah_analyze_mock($testControlId);
cah_assert(!empty($analysisResult['analysis_history_id']), 'Test8: analyzeFromCompletion returns analysis_history_id');

$db = db_open();
$stmt = $db->prepare('
    SELECT metadata
    FROM decision_log
    WHERE entity_type = "control"
      AND entity_id = :control_id
      AND decision_type = "control_ai_analyzed"
    ORDER BY id DESC
    LIMIT 1
');
$stmt->bindValue(':control_id', $testControlId, PDO::PARAM_INT);
$stmt->execute();
$logRow = $stmt->fetch(PDO::FETCH_ASSOC);
db_close($db);

$logMetadata = json_decode((string) ($logRow['metadata'] ?? ''), true);
cah_assert(
    is_array($logMetadata)
    && !empty($logMetadata['analysis_history_id'])
    && !empty($logMetadata['input_hash'])
    && !empty($logMetadata['provider'])
    && !empty($logMetadata['model']),
    'Test8: decision log contains analysis_history_id and trace metadata'
);

echo "\nAll control analysis history tests passed.\n";
