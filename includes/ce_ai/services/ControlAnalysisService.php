<?php

class ControlAnalysisService
{
    /**
     * Analyze a control via AI and return structured metadata only (no production control writes).
     *
     * @return array<string, mixed>
     */
    public static function analyze(Control $control, ?AIProviderInterface $provider = null): array
    {
        $start = microtime(true);
        $provider = $provider ?? AIProviderFactory::createFromConfig();
        $messages = ControlDecompositionPromptBuilder::build($control);
        $options = new AICompletionOptions(
            2048,
            ControlDecompositionPromptBuilder::systemMessage()
        );

        try {
            $completion = $provider->complete($messages, $options);
            $processingTimeMs = (int) round((microtime(true) - $start) * 1000);

            return self::analyzeFromCompletion($control, $completion, $provider, $processingTimeMs);
        } catch (Throwable $e) {
            $processingTimeMs = (int) round((microtime(true) - $start) * 1000);
            self::recordFailureHistory($control, $provider, $e, null, $processingTimeMs);

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function analyzeFromCompletion(
        Control $control,
        AICompletionResult $completion,
        AIProviderInterface $provider,
        ?int $processingTimeMs = null
    ): array {
        $rawResponse = $completion->text;
        $model = $completion->model ?? AIConfigRepository::getModel();
        $inputSnapshot = ControlAnalysisHistoryService::buildInputSnapshot($control);
        $inputHash = ControlAnalysisHistoryService::generateInputHash($inputSnapshot);
        $metadata = [
            'provider' => $provider->getId(),
            'model' => $model,
            'analysis_version' => AIControlAnalysisConfig::ANALYSIS_VERSION,
            'prompt_version' => AIControlAnalysisConfig::PROMPT_VERSION,
            'input_snapshot' => $inputSnapshot,
            'input_hash' => $inputHash,
            'source' => 'ai',
        ];

        try {
            $parsed = JsonResponseParser::parseControlAnalysis($rawResponse);
            $formatted = self::formatAnalysisResponse($parsed, $provider->getId(), $model);
            $ceMetadata = is_array($formatted['ce_metadata'] ?? null) ? $formatted['ce_metadata'] : [];
            $correctionApplied = !empty($ceMetadata['ce_corrected']);
            $coverageSnapshot = $formatted['coverage_candidates'];

            $governance = [
                'analysis_status' => 'success',
                'correction_applied' => $correctionApplied,
                'coverage_snapshot' => $coverageSnapshot,
                'processing_time_ms' => $processingTimeMs,
            ];
            if (ce_ai_raw_analysis_storage_enabled()) {
                $governance['raw_response'] = $rawResponse;
            }

            $historyId = ControlAnalysisHistoryService::save($control->id, $formatted, $metadata, $governance);

            if ($historyId > 0) {
                $formatted['analysis_history_id'] = $historyId;
            }

            self::logControlAnalysis(
                $control->id,
                $provider->getId(),
                $model,
                $formatted,
                $historyId,
                $inputHash,
                'success',
                $processingTimeMs,
                $correctionApplied
            );

            return $formatted;
        } catch (Throwable $e) {
            self::recordFailureHistory($control, $provider, $e, $rawResponse, $processingTimeMs, $model, $inputSnapshot, $inputHash);

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $parsed
     * @return array<string, mixed>
     */
    private static function formatAnalysisResponse(array $parsed, string $providerId, string $model): array
    {
        $coverage = [];
        foreach ((array) ($parsed['coverage_candidates'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $coverage[] = [
                'risk_id' => (int) ($item['risk_id'] ?? 0),
                'effectiveness' => isset($item['effectiveness']) ? (float) $item['effectiveness'] : null,
                'confidence_score' => ce_ai_coverage_confidence_for_source('ai'),
            ];
        }

        $ceMetadata = is_array($parsed['ce_metadata'] ?? null) ? $parsed['ce_metadata'] : [];

        return [
            'control_category' => (string) ($parsed['control_category'] ?? $parsed['category'] ?? ''),
            'de_score' => (float) ($parsed['de_score'] ?? 0),
            'oce_score' => (float) ($parsed['oce_score'] ?? 0),
            'ce_score' => isset($parsed['ce_score']) ? (float) $parsed['ce_score'] : null,
            'risk_reduction' => (float) ($parsed['risk_reduction'] ?? 0),
            'estimated_cost' => isset($parsed['estimated_cost']) ? (float) $parsed['estimated_cost'] : null,
            'coverage_candidates' => $coverage,
            'ce_metadata' => $ceMetadata,
            'analysis_version' => AIControlAnalysisConfig::ANALYSIS_VERSION,
            'prompt_version' => AIControlAnalysisConfig::PROMPT_VERSION,
            'provider' => $providerId,
            'model' => $model,
        ];
    }

  /**
     * @param array<string, mixed>|null $inputSnapshot
     */
    private static function recordFailureHistory(
        Control $control,
        AIProviderInterface $provider,
        Throwable $error,
        ?string $rawResponse,
        ?int $processingTimeMs,
        ?string $model = null,
        ?array $inputSnapshot = null,
        ?string $inputHash = null
    ): void {
        if (!ce_ai_control_history_enabled()) {
            return;
        }

        try {
            $snapshot = $inputSnapshot ?? ControlAnalysisHistoryService::buildInputSnapshot($control);
            $hash = $inputHash ?? ControlAnalysisHistoryService::generateInputHash($snapshot);
            $resolvedModel = $model ?? AIConfigRepository::getModel();

            $governance = [
                'analysis_status' => 'failed',
                'error_message' => ce_ai_sanitize_log_error($error->getMessage()),
                'processing_time_ms' => $processingTimeMs,
            ];
            if (ce_ai_raw_analysis_storage_enabled() && $rawResponse !== null) {
                $governance['raw_response'] = $rawResponse;
            }

            ControlAnalysisHistoryService::saveFailure($control->id, [
                'provider' => $provider->getId(),
                'model' => $resolvedModel,
                'analysis_version' => AIControlAnalysisConfig::ANALYSIS_VERSION,
                'prompt_version' => AIControlAnalysisConfig::PROMPT_VERSION,
                'input_snapshot' => $snapshot,
                'input_hash' => $hash,
                'source' => 'ai',
            ], $governance);
        } catch (Throwable $logError) {
            write_debug_log('ControlAnalysisService failure history logging failed: ' . $logError->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $analysis
     */
    private static function logControlAnalysis(
        int $controlId,
        string $provider,
        string $model,
        array $analysis,
        int $historyId,
        string $inputHash,
        string $analysisStatus,
        ?int $processingTimeMs,
        bool $correctionApplied
    ): void {
        if (!ce_ai_decision_logging_enabled() || $controlId <= 0) {
            return;
        }

        $logMetadata = [
            'analysis_version' => $analysis['analysis_version'] ?? AIControlAnalysisConfig::ANALYSIS_VERSION,
            'prompt_version' => $analysis['prompt_version'] ?? AIControlAnalysisConfig::PROMPT_VERSION,
            'coverage_count' => count($analysis['coverage_candidates'] ?? []),
            'input_hash' => $inputHash,
            'analysis_status' => $analysisStatus,
            'processing_time_ms' => $processingTimeMs,
            'correction_applied' => $correctionApplied,
        ];

        if ($historyId > 0) {
            $logMetadata['analysis_history_id'] = $historyId;
        }

        DecisionLogService::logControlAiAnalyzed($controlId, $provider, $model, $logMetadata);
    }
}
