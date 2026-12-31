<?php

declare(strict_types=1);

/**
 * Phase 3B.3 — AI analysis governance tests (mock provider, no live AI).
 *
 * Run: docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/control_ai_governance_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_ai/bootstrap.php';

class MockGovernanceAnalysisProvider implements AIProviderInterface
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

function cag_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

function cag_valid_payload(): string
{
    return json_encode([
        'category' => 'preventive',
        'DE' => 0.7,
        'OCE' => 0.6,
        'CE' => 0.88,
        'risk_reduction' => 75,
        'cost' => 5000,
        'coverage' => [
            ['risk_id' => 123, 'effectiveness' => 70],
            ['risk_id' => 456, 'effectiveness' => 55],
        ],
    ]);
}

function cag_make_control(int $controlId = 96001): Control
{
    $control = new Control();
    $control->id = $controlId;
    $control->name = 'Governance Test Control';
    $control->description = 'Control used for governance tests';
    $control->metadata = ['phase' => '3b3'];

    return $control;
}

function cag_analyze(string $payload, int $controlId = 96001, int $processingTimeMs = 42): array
{
    $control = cag_make_control($controlId);
    $provider = new MockGovernanceAnalysisProvider($payload);
    $completion = $provider->complete([], new AICompletionOptions(256));

    return ControlAnalysisService::analyzeFromCompletion($control, $completion, $provider, $processingTimeMs);
}

ControlAnalysisHistoryService::ensureSchema();

// Test 1 — migration columns exist
cag_assert((bool) field_exists_in_table('analysis_status', 'control_ai_analysis_history'), 'Test1: analysis_status column exists');
cag_assert((bool) field_exists_in_table('raw_response', 'control_ai_analysis_history'), 'Test1: raw_response column exists');
cag_assert((bool) field_exists_in_table('error_message', 'control_ai_analysis_history'), 'Test1: error_message column exists');
cag_assert((bool) field_exists_in_table('correction_applied', 'control_ai_analysis_history'), 'Test1: correction_applied column exists');
cag_assert((bool) field_exists_in_table('coverage_snapshot', 'control_ai_analysis_history'), 'Test1: coverage_snapshot column exists');
cag_assert((bool) field_exists_in_table('processing_time_ms', 'control_ai_analysis_history'), 'Test1: processing_time_ms column exists');

update_setting('ai_control_analysis_history_enabled', '1');
update_setting('ai_raw_analysis_storage_enabled', '1');
update_setting('ai_analysis_diff_enabled', '1');
update_setting('ai_decision_log_enabled', '0');

$testControlId = 96001;

// Test 2 — successful analysis stores raw_response
$result = cag_analyze(cag_valid_payload(), $testControlId, 125);
cag_assert(!empty($result['analysis_history_id']), 'Test2: successful analysis creates history');

$db = db_open();
$stmt = $db->prepare('SELECT raw_response, analysis_status FROM control_ai_analysis_history WHERE id = :id');
$stmt->bindValue(':id', (int) $result['analysis_history_id'], PDO::PARAM_INT);
$stmt->execute();
$successRow = $stmt->fetch(PDO::FETCH_ASSOC);
db_close($db);

cag_assert(
    is_array($successRow)
    && ($successRow['analysis_status'] ?? '') === 'success'
    && !empty($successRow['raw_response']),
    'Test2: raw_response stored for successful analysis'
);

// Test 3 — failed AI response stores analysis_status=failed
$beforeFailedCount = ControlAnalysisRetentionService::countForControl($testControlId);
$failed = false;
try {
    cag_analyze('{"category":"preventive"}', $testControlId, 88);
} catch (AIProviderException $e) {
    $failed = true;
}
cag_assert($failed, 'Test3: invalid AI response throws exception');

$latestFailed = ControlAnalysisHistoryService::findLatest($testControlId);
cag_assert(
    $latestFailed instanceof ControlAIAnalysisHistory
    && $latestFailed->analysisStatus === 'failed'
    && !empty($latestFailed->errorMessage),
    'Test3: failed analysis stored with analysis_status=failed'
);
cag_assert(
    ControlAnalysisRetentionService::countForControl($testControlId) > $beforeFailedCount,
    'Test3: failed attempt added to history'
);

// Test 4 — processing time stored
cag_assert(
    $latestFailed->processingTimeMs !== null && $latestFailed->processingTimeMs > 0,
    'Test4: processing_time_ms > 0 on failed record'
);
$successHistory = ControlAnalysisHistoryService::findById((int) $result['analysis_history_id'], $testControlId);
cag_assert(
    $successHistory instanceof ControlAIAnalysisHistory
    && $successHistory->processingTimeMs === 125,
    'Test4: processing_time_ms stored on success record'
);

// Test 5 — coverage snapshot stored
cag_assert(
    is_array($successHistory->coverageSnapshot)
    && count($successHistory->coverageSnapshot) === 2,
    'Test5: coverage snapshot stored'
);

// Test 6 — diff engine detects CE changed
$oldAnalysis = [
    'ce_score' => 0.75,
    'risk_reduction' => 60,
    'coverage_snapshot' => [
        ['risk_id' => 123, 'effectiveness' => 60, 'confidence_score' => 0.5],
    ],
    'correction_applied' => false,
];
$newAnalysis = [
    'ce_score' => 0.88,
    'risk_reduction' => 75,
    'coverage_snapshot' => [
        ['risk_id' => 123, 'effectiveness' => 60, 'confidence_score' => 0.5],
    ],
    'correction_applied' => true,
];
$diff = ControlAnalysisDiffService::compare($oldAnalysis, $newAnalysis);
cag_assert(
    isset($diff['ce_change']['delta']) && abs((float) $diff['ce_change']['delta'] - 0.13) < 0.0001,
    'Test6: diff engine detects CE changed'
);
cag_assert($diff['correction_changed'] === true, 'Test6: diff engine detects correction changed');

// Test 7 — diff engine detects coverage added
$oldCoverage = [
    'ce_score' => 0.75,
    'risk_reduction' => 60,
    'coverage_snapshot' => [
        ['risk_id' => 123, 'effectiveness' => 60, 'confidence_score' => 0.5],
    ],
];
$newCoverage = [
    'ce_score' => 0.75,
    'risk_reduction' => 60,
    'coverage_snapshot' => [
        ['risk_id' => 123, 'effectiveness' => 60, 'confidence_score' => 0.5],
        ['risk_id' => 456, 'effectiveness' => 80, 'confidence_score' => 0.5],
    ],
];
$coverageDiff = ControlAnalysisDiffService::compare($oldCoverage, $newCoverage);
$added = false;
foreach ($coverageDiff['coverage_changes'] as $change) {
    if (($change['change'] ?? '') === 'added' && (int) ($change['risk_id'] ?? 0) === 456) {
        $added = true;
    }
}
cag_assert($added, 'Test7: diff engine detects coverage added');

// Test 8 — retention service count works
$count = ControlAnalysisRetentionService::countForControl($testControlId);
cag_assert($count >= 2, 'Test8: retention service countForControl works');
cag_assert(ControlAnalysisRetentionService::getRetentionDays() === 365, 'Test8: default retention days is 365');

// Test 9 — feature flag disabled: no raw response storage
update_setting('ai_raw_analysis_storage_enabled', '0');
$noRawResult = cag_analyze(cag_valid_payload(), 96002, 50);
$db = db_open();
$stmt = $db->prepare('SELECT raw_response FROM control_ai_analysis_history WHERE id = :id');
$stmt->bindValue(':id', (int) $noRawResult['analysis_history_id'], PDO::PARAM_INT);
$stmt->execute();
$noRawRow = $stmt->fetch(PDO::FETCH_ASSOC);
db_close($db);
cag_assert(
    is_array($noRawRow) && ($noRawRow['raw_response'] === null || $noRawRow['raw_response'] === ''),
    'Test9: raw response not stored when feature disabled'
);
update_setting('ai_raw_analysis_storage_enabled', '1');

echo "\nAll control AI governance tests passed.\n";
