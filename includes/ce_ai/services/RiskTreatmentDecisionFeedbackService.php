<?php

class RiskTreatmentDecisionFeedbackService
{
    /**
     * Evaluate a human treatment decision against recommendation and simulation.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function evaluate(array $input): array
    {
        $riskId = (int) (($input['risk']['risk_id'] ?? $input['risk_id'] ?? 0));
        $decision = self::normalizeDecision((array) ($input['decision'] ?? []));
        $recommendation = self::normalizeRecommendation((array) ($input['recommendation'] ?? []));
        $simulation = (array) ($input['simulation'] ?? []);
        $actualOutcome = self::normalizeActualOutcome($input['actual_outcome'] ?? null);
        $bestScenario = self::normalizeScenarioKey($input['best_scenario'] ?? $simulation['best_scenario'] ?? $input['ranking']['best_scenario'] ?? null);

        $decisionSummary = [
            'selected_action' => $decision['selected_action'],
            'target_control_id' => $decision['target_control_id'],
            'decision_maker' => $decision['decision_maker'],
            'timestamp' => $decision['timestamp'],
        ];

        $decisionKey = [
            'action' => $decision['selected_action'],
            'target_control_id' => $decision['target_control_id'],
        ];

        $recommendationKey = [
            'action' => $recommendation['recommended_action'],
            'target_control_id' => $recommendation['target_control_id'],
        ];

        $matchesRecommendation = self::scenarioKeysMatch($decisionKey, $recommendationKey)
            && $recommendation['recommended_action'] !== '';

        $matchesBestScenario = $bestScenario !== null
            && self::scenarioKeysMatch($decisionKey, $bestScenario);

        $alignment = [
            'matches_recommendation' => $matchesRecommendation,
            'matches_best_scenario' => $bestScenario !== null ? $matchesBestScenario : false,
        ];

        $expectedAfter = isset($simulation['expected_after_risk_score'])
            ? (float) $simulation['expected_after_risk_score']
            : null;

        $hasActual = $actualOutcome !== null && $actualOutcome['after_risk_score'] !== null;
        $insufficientData = !$hasActual || $decision['selected_action'] === '';

        if (!$hasActual) {
            return self::incompletePayload(
                $riskId,
                $decisionSummary,
                $alignment,
                $expectedAfter,
                $matchesRecommendation
            );
        }

        $actualAfter = (float) $actualOutcome['after_risk_score'];
        $delta = $expectedAfter !== null ? round($actualAfter - $expectedAfter, 2) : null;
        $performanceStatus = self::resolvePerformanceStatus($expectedAfter, $actualAfter);

        $quality = self::buildDecisionQuality(
            $matchesBestScenario,
            $bestScenario !== null,
            $matchesRecommendation,
            $recommendation['confidence'],
            $expectedAfter,
            $actualAfter,
            $performanceStatus
        );

        $flags = [
            'recommendation_ignored' => $recommendation['recommended_action'] !== '' && !$matchesRecommendation,
            'underperformed' => $performanceStatus === 'worse_than_expected',
            'overperformed' => $performanceStatus === 'better_than_expected',
            'insufficient_data' => false,
        ];

        $learning = self::buildLearningSignals($flags, $quality['score'], $delta, $recommendation['confidence'], $performanceStatus);

        return [
            'risk_id' => $riskId,
            'decision_summary' => $decisionSummary,
            'alignment' => $alignment,
            'performance' => [
                'expected_after_risk_score' => $expectedAfter !== null ? round($expectedAfter, 2) : 0.0,
                'actual_after_risk_score' => round($actualAfter, 2),
                'delta' => $delta,
                'status' => $performanceStatus,
            ],
            'decision_quality' => $quality,
            'flags' => $flags,
            'learning_signals' => $learning,
        ];
    }

    /**
     * @param array<string, mixed> $decision
     * @return array{selected_action: string, target_control_id: int, decision_maker: string, timestamp: string}
     */
    private static function normalizeDecision(array $decision): array
    {
        return [
            'selected_action' => (string) ($decision['selected_action'] ?? $decision['action'] ?? ''),
            'target_control_id' => (int) ($decision['target_control_id'] ?? 0),
            'decision_maker' => (string) ($decision['decision_maker'] ?? ''),
            'timestamp' => (string) ($decision['timestamp'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $recommendation
     * @return array{recommended_action: string, target_control_id: int, confidence: float}
     */
    private static function normalizeRecommendation(array $recommendation): array
    {
        return [
            'recommended_action' => (string) ($recommendation['recommended_action'] ?? $recommendation['action'] ?? ''),
            'target_control_id' => (int) ($recommendation['target_control_id'] ?? 0),
            'confidence' => round((float) ($recommendation['confidence'] ?? 0.0), 2),
        ];
    }

    /**
     * @param mixed $actual
     * @return array{after_risk_score: float|null, measured_at: string}|null
     */
    private static function normalizeActualOutcome($actual): ?array
    {
        if (!is_array($actual)) {
            return null;
        }

        if (!isset($actual['after_risk_score']) || $actual['after_risk_score'] === '' || $actual['after_risk_score'] === null) {
            return [
                'after_risk_score' => null,
                'measured_at' => (string) ($actual['measured_at'] ?? ''),
            ];
        }

        return [
            'after_risk_score' => (float) $actual['after_risk_score'],
            'measured_at' => (string) ($actual['measured_at'] ?? ''),
        ];
    }

    /**
     * @param mixed $key
     * @return array{action: string, target_control_id: int}|null
     */
    private static function normalizeScenarioKey($key): ?array
    {
        if (!is_array($key)) {
            return null;
        }

        $action = (string) ($key['action'] ?? $key['selected_action'] ?? '');
        if ($action === '') {
            return null;
        }

        return [
            'action' => $action,
            'target_control_id' => (int) ($key['target_control_id'] ?? 0),
        ];
    }

    private static function resolvePerformanceStatus(?float $expectedAfter, float $actualAfter): string
    {
        if ($expectedAfter === null) {
            return 'unknown';
        }

        $tolerance = max(0.01, abs($expectedAfter) * RiskTreatmentDecisionFeedbackConfig::PERFORMANCE_TOLERANCE);

        if ($actualAfter < $expectedAfter - $tolerance) {
            return 'better_than_expected';
        }

        if ($actualAfter > $expectedAfter + $tolerance) {
            return 'worse_than_expected';
        }

        return 'as_expected';
    }

    /**
     * @return array{score: float, factors: array<int, string>}
     */
    private static function buildDecisionQuality(
        bool $matchesBest,
        bool $bestAvailable,
        bool $matchesRecommendation,
        float $recommendationConfidence,
        ?float $expectedAfter,
        float $actualAfter,
        string $performanceStatus
    ): array {
        $score = 0.0;
        $factors = [];

        if ($bestAvailable) {
            if ($matchesBest) {
                $score += 0.40;
                $factors[] = 'Human decision aligns with the best simulated scenario.';
            } else {
                $factors[] = 'Human decision differs from the best simulated scenario.';
            }
        }

        if ($matchesRecommendation) {
            $score += 0.20;
            $factors[] = 'Human decision matches the AI recommendation.';
        }

        if ($expectedAfter !== null) {
            $closeness = 1.0 - min(1.0, abs($actualAfter - $expectedAfter) / max(0.01, abs($expectedAfter)));
            $score += 0.30 * $closeness;
            $factors[] = sprintf('Outcome closeness to simulation: %.0f%%.', $closeness * 100.0);
        }

        if ($performanceStatus === 'better_than_expected') {
            $factors[] = 'Actual outcome exceeded simulation expectation (lower residual risk).';
        } elseif ($performanceStatus === 'worse_than_expected') {
            $factors[] = 'Actual outcome underperformed simulation expectation.';
        } elseif ($performanceStatus === 'as_expected') {
            $factors[] = 'Actual outcome within expected tolerance.';
        }

        $score += 0.10 * max(0.0, min(1.0, $recommendationConfidence));
        if ($recommendationConfidence > 0) {
            $factors[] = sprintf('Recommendation confidence was %.0f%%.', $recommendationConfidence * 100.0);
        }

        return [
            'score' => round(max(0.0, min(1.0, $score)), 2),
            'factors' => $factors,
        ];
    }

    /**
     * @param array{recommendation_ignored: bool, underperformed: bool, overperformed: bool, insufficient_data: bool} $flags
     * @return array{should_adjust_confidence: bool, should_review_model: bool, notes: string}
     */
    private static function buildLearningSignals(
        array $flags,
        float $qualityScore,
        ?float $delta,
        float $recommendationConfidence,
        string $performanceStatus
    ): array {
        $shouldAdjustConfidence = $flags['recommendation_ignored']
            && $recommendationConfidence >= 0.70;

        $shouldReviewModel = $performanceStatus === 'worse_than_expected'
            && $delta !== null
            && abs($delta) >= RiskTreatmentDecisionFeedbackConfig::MODEL_REVIEW_DELTA_THRESHOLD;

        $notes = [];
        if ($flags['recommendation_ignored']) {
            $notes[] = 'Human selected a different action than AI recommended.';
        }
        if ($flags['underperformed']) {
            $notes[] = 'Measured residual risk was higher than simulated expectation.';
        }
        if ($flags['overperformed']) {
            $notes[] = 'Measured residual risk was lower than simulated expectation.';
        }
        if ($shouldAdjustConfidence) {
            $notes[] = 'Consider recalibrating recommendation confidence thresholds.';
        }
        if ($shouldReviewModel) {
            $notes[] = 'Simulation model variance suggests review of effectiveness assumptions.';
        }
        if ($notes === []) {
            $notes[] = sprintf('Decision quality score %.2f; no immediate calibration action required.', $qualityScore);
        }

        return [
            'should_adjust_confidence' => $shouldAdjustConfidence,
            'should_review_model' => $shouldReviewModel,
            'notes' => implode(' ', $notes),
        ];
    }

    /**
     * @param array{selected_action: string, target_control_id: int, decision_maker: string, timestamp: string} $decisionSummary
     * @param array{matches_recommendation: bool, matches_best_scenario: bool} $alignment
     * @return array<string, mixed>
     */
    private static function incompletePayload(
        int $riskId,
        array $decisionSummary,
        array $alignment,
        ?float $expectedAfter,
        bool $matchesRecommendation
    ): array {
        return [
            'risk_id' => $riskId,
            'decision_summary' => $decisionSummary,
            'alignment' => $alignment,
            'performance' => [
                'expected_after_risk_score' => $expectedAfter !== null ? round($expectedAfter, 2) : 0.0,
                'actual_after_risk_score' => null,
                'delta' => null,
                'status' => 'unknown',
            ],
            'decision_quality' => [
                'score' => 0.0,
                'factors' => ['No outcome data available'],
            ],
            'flags' => [
                'recommendation_ignored' => !$matchesRecommendation && $decisionSummary['selected_action'] !== '',
                'underperformed' => false,
                'overperformed' => false,
                'insufficient_data' => true,
            ],
            'learning_signals' => [
                'should_adjust_confidence' => false,
                'should_review_model' => false,
                'notes' => 'Outcome data not yet available',
            ],
        ];
    }

    /**
     * @param array{action: string, target_control_id: int} $a
     * @param array{action: string, target_control_id: int} $b
     */
    private static function scenarioKeysMatch(array $a, array $b): bool
    {
        return $a['action'] === $b['action']
            && (int) $a['target_control_id'] === (int) $b['target_control_id'];
    }

    public static function logFeedback(int $riskId, array $feedback, array $decisionSummary): void
    {
        if (!ce_ai_decision_logging_enabled() || $riskId <= 0) {
            return;
        }

        DecisionLogService::logRiskTreatmentDecisionFeedback(
            $riskId,
            $decisionSummary['selected_action'] ?? '',
            (float) ($feedback['decision_quality']['score'] ?? 0.0),
            [
                'target_control_id' => (int) ($decisionSummary['target_control_id'] ?? 0),
                'decision_maker' => $decisionSummary['decision_maker'] ?? '',
                'alignment' => $feedback['alignment'] ?? [],
                'performance_status' => $feedback['performance']['status'] ?? 'unknown',
                'flags' => $feedback['flags'] ?? [],
                'learning_signals' => $feedback['learning_signals'] ?? [],
                'feedback_version' => RiskTreatmentDecisionFeedbackConfig::VERSION,
            ]
        );
    }
}
