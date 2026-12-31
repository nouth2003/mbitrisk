<?php

class AIRiskTreatmentService
{
    /**
     * @return RiskTreatmentRecommendation
     */
    public static function recommend(int $riskId, ?AIProviderInterface $provider = null): RiskTreatmentRecommendation
    {
        if ($riskId <= 0) {
            throw new InvalidArgumentException('risk_id is required');
        }

        $provider = $provider ?? AIProviderFactory::createFromConfig();
        $context = self::buildContext($riskId);
        $messages = AIRiskTreatmentPromptBuilder::build($context);
        $options = new AICompletionOptions(
            2048,
            AIRiskTreatmentPromptBuilder::systemMessage()
        );

        $completion = $provider->complete($messages, $options);

        return self::recommendFromCompletion($riskId, $completion, $provider, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function recommendFromCompletion(
        int $riskId,
        AICompletionResult $completion,
        AIProviderInterface $provider,
        array $context
    ): RiskTreatmentRecommendation {
        $allowedControlIds = array_values(array_map('intval', (array) ($context['allowed_control_ids'] ?? [])));
        $model = $completion->model ?? AIConfigRepository::getModel();
        $fallbackUsed = false;

        try {
            $parsed = JsonResponseParser::parseRiskTreatment($completion->text, $allowedControlIds);
        } catch (Throwable $e) {
            $parsed = self::fallbackRecommendation();
            $fallbackUsed = true;
        }

        $recommendation = RiskTreatmentRecommendation::fromArray(array_merge($parsed, [
            'risk_id' => $riskId,
        ]));

        $recommendation->metadata = [
            'provider' => $provider->getId(),
            'model' => $model,
            'prompt_version' => AIRiskTreatmentConfig::PROMPT_VERSION,
            'fallback_used' => $fallbackUsed,
        ];

        self::logRecommendation($recommendation, $provider->getId(), $model);

        if (ce_ai_risk_treatment_calibration_enabled()) {
            $rawConfidence = $recommendation->confidence;
            $recommendation->confidence = RiskTreatmentCalibrationService::applyToConfidence(
                $rawConfidence,
                $recommendation->recommendedAction,
                $recommendation->targetControlId
            );
            $recommendation->metadata['calibration_applied'] = true;
            $recommendation->metadata['raw_confidence'] = $rawConfidence;
            $recommendation->metadata['calibration_factor'] = RiskTreatmentCalibrationService::getGlobalConfidenceFactor();
        }

        return $recommendation;
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildContext(int $riskId): array
    {
        $risk = self::loadRiskSummary($riskId);
        $controls = [];
        $allowedControlIds = [];
        $history = [];

        $riskControls = ControlIntelligenceService::getRiskControls($riskId);
        foreach ($riskControls as $row) {
            $coverage = $row['coverage'] ?? null;
            $control = $row['control'] ?? null;
            if (!$coverage instanceof ControlCoverage) {
                continue;
            }

            $controlId = $coverage->controlId;
            if ($controlId <= 0) {
                continue;
            }

            $allowedControlIds[] = $controlId;
            $controls[] = [
                'control_id' => $controlId,
                'name' => $row['control_name'] ?? ($control instanceof Control ? $control->name : null),
                'effectiveness' => $coverage->effectiveness,
                'confidence_score' => $coverage->confidenceScore,
                'coverage_type' => $coverage->coverageType,
                'source' => $coverage->source,
                'ce_score' => $control instanceof Control ? $control->ceScore : null,
                'risk_reduction' => $control instanceof Control ? $control->riskReductionScore : null,
                'cost' => $control instanceof Control ? $control->estimatedCost : null,
            ];

            if (ce_ai_control_history_enabled()) {
                $latest = ControlAnalysisHistoryService::findLatest($controlId);
                if ($latest instanceof ControlAIAnalysisHistory) {
                    $history[] = [
                        'control_id' => $controlId,
                        'analysis_status' => $latest->analysisStatus,
                        'ce_score' => $latest->ceScore,
                        'risk_reduction' => $latest->riskReduction,
                        'created_at' => $latest->createdAt,
                    ];
                }
            }
        }

        $allowedControlIds = array_values(array_unique($allowedControlIds));

        $paretoControls = [];
        if (ce_ai_pareto_optimization_enabled()) {
            $pareto = ControlOptimizationService::computeParetoForRisk($riskId);
            foreach ((array) ($pareto['pareto_controls'] ?? []) as $index => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $paretoControls[] = array_merge($item, ['pareto_rank' => $index + 1]);
            }
        }

        $portfolioControls = [];
        if (ce_ai_portfolio_optimization_enabled()) {
            $defaultBudget = (float) (get_setting('ai_risk_treatment_portfolio_budget', false, false) ?: 0);
            if ($defaultBudget > 0) {
                $portfolio = PortfolioOptimizationService::optimize([$riskId], $defaultBudget);
                $portfolioControls = (array) ($portfolio['pareto_controls'] ?? $portfolio['selected_controls'] ?? []);
            }
        }

        $crossRiskControls = [];
        if (ce_ai_cross_risk_optimization_enabled()) {
            $ranked = CrossRiskOptimizationService::getRankedControls([$riskId], 20);
            foreach ($ranked as $index => $score) {
                if (!$score instanceof CrossRiskControlScore) {
                    continue;
                }
                if (!in_array($riskId, $score->riskIds, true)) {
                    continue;
                }
                $crossRiskControls[] = [
                    'control_id' => $score->controlId,
                    'strategic_score' => $score->strategicScore,
                    'reuse_score' => $score->reuseScore,
                    'impact_score' => $score->impactScore,
                    'cross_risk_rank' => $index + 1,
                    'covered_risk_count' => $score->coveredRiskCount,
                ];
            }
        }

        return [
            'risk' => $risk,
            'controls' => $controls,
            'pareto_controls' => $paretoControls,
            'portfolio_controls' => $portfolioControls,
            'cross_risk_controls' => $crossRiskControls,
            'history' => $history,
            'allowed_control_ids' => $allowedControlIds,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadRiskSummary(int $riskId): array
    {
        if (!function_exists('get_risk_by_id')) {
            require_once realpath(__DIR__ . '/../../functions.php');
        }

        $row = get_risk_by_id($riskId);
        if (!is_array($row) || $row === []) {
            throw new RuntimeException('Risk not found');
        }

        return [
            'risk_id' => $riskId,
            'subject' => (string) ($row['subject'] ?? ''),
            'status' => (string) ($row['status'] ?? ''),
            'submission_date' => $row['submission_date'] ?? null,
            'calculated_risk' => isset($row['calculated_risk']) ? (float) $row['calculated_risk'] : null,
            'residual_risk' => isset($row['residual_risk']) ? (float) $row['residual_risk'] : null,
            'current_risk' => isset($row['current_risk']) ? (float) $row['current_risk'] : null,
            'owner' => $row['owner'] ?? null,
            'manager' => $row['manager'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function fallbackRecommendation(): array
    {
        return [
            'recommended_action' => 'monitor',
            'target_control_id' => null,
            'confidence' => 0.0,
            'reasoning' => 'AI response invalid',
            'supporting_data' => [],
        ];
    }

    private static function logRecommendation(
        RiskTreatmentRecommendation $recommendation,
        string $provider,
        string $model
    ): void {
        if (!ce_ai_decision_logging_enabled()) {
            return;
        }

        DecisionLogService::logRiskTreatmentRecommended(
            $recommendation->riskId,
            $recommendation->recommendedAction,
            $recommendation->confidence,
            $provider,
            $model,
            [
                'target_control_id' => $recommendation->targetControlId,
                'fallback_used' => !empty($recommendation->metadata['fallback_used']),
                'prompt_version' => AIRiskTreatmentConfig::PROMPT_VERSION,
            ]
        );
    }
}
