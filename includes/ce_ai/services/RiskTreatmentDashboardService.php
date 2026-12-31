<?php

class RiskTreatmentDashboardService
{
    /**
     * Build dashboard from pre-computed recommendation and simulation payloads.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function build(array $input): array
    {
        $riskId = (int) (($input['risk']['risk_id'] ?? $input['risk_id'] ?? 0));

        if (!self::hasRequiredData($input)) {
            return self::fallbackPayload($riskId);
        }

        $risk = (array) $input['risk'];
        $recommendation = self::normalizeRecommendation((array) $input['recommendation']);
        $simulation = (array) $input['simulation'];
        $scenarios = (array) ($simulation['scenarios'] ?? []);
        $ranking = (array) ($simulation['ranking'] ?? []);
        $baseline = (float) (($simulation['baseline']['risk_score'] ?? $risk['residual_risk_score'] ?? 0));

        $alignment = self::computeAlignment($recommendation, $ranking);
        $summary = self::buildSummary($baseline, $scenarios);
        $topScenarios = self::buildTopScenarios($scenarios, $ranking);
        $scenarioRows = self::buildScenarioRows($scenarios);
        $flags = self::buildFlags($recommendation, $scenarios, $ranking, $alignment);
        $insights = self::buildInsights($recommendation, $ranking, $topScenarios, $alignment, $flags, $summary);

        $payload = [
            'risk_id' => $riskId,
            'summary' => $summary,
            'recommendation_panel' => [
                'action' => $recommendation['action'],
                'target_control_id' => $recommendation['target_control_id'],
                'confidence' => $recommendation['confidence'],
                'reasoning' => $recommendation['reasoning'],
                'alignment' => $alignment,
            ],
            'top_scenarios' => $topScenarios,
            'scenarios' => $scenarioRows,
            'insights' => $insights,
            'flags' => $flags,
        ];

        $widgets = RiskTreatmentCalibrationService::buildDashboardWidgets();
        if ($widgets !== []) {
            $payload['calibration_widgets'] = $widgets;
        }

        return $payload;
    }

    /**
     * Orchestrate 3D recommendation + 3E comparison and build dashboard for a risk.
     */
    public static function buildForRisk(int $riskId): array
    {
        if ($riskId <= 0) {
            throw new InvalidArgumentException('risk_id is required');
        }

        $riskRow = self::loadRiskBlock($riskId);
        $comparison = RiskTreatmentSimulationService::compareScenariosForRisk($riskId);

        if ($comparison->fallbackUsed || $comparison->scenarios === []) {
            return self::fallbackPayload($riskId);
        }

        $recommendation = self::resolveRecommendation($riskId);
        if ($recommendation === null) {
            return self::fallbackPayload($riskId);
        }

        return self::build([
            'risk' => $riskRow,
            'recommendation' => $recommendation,
            'simulation' => $comparison->toPayload(),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function resolveRecommendation(int $riskId): ?array
    {
        if (!ce_ai_risk_treatment_enabled() || !AIConfigRepository::hasApiKey()) {
            return null;
        }

        try {
            $rec = AIRiskTreatmentService::recommend($riskId);

            return [
                'recommended_action' => $rec->recommendedAction,
                'target_control_id' => $rec->targetControlId ?? 0,
                'confidence' => $rec->confidence,
                'reasoning' => $rec->reasoning,
            ];
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadRiskBlock(int $riskId): array
    {
        if (!function_exists('get_risk_by_id')) {
            require_once realpath(__DIR__ . '/../../functions.php');
        }

        $row = get_risk_by_id($riskId);
        if (!is_array($row) || $row === []) {
            throw new RuntimeException('Risk not found');
        }

        $residual = $row['residual_risk'] ?? $row['current_risk'] ?? $row['calculated_risk'] ?? null;

        return [
            'risk_id' => $riskId,
            'risk_name' => (string) ($row['subject'] ?? ''),
            'inherent_risk_score' => isset($row['calculated_risk']) ? (float) $row['calculated_risk'] : null,
            'residual_risk_score' => $residual !== null ? (float) $residual : null,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function hasRequiredData(array $input): bool
    {
        if (!isset($input['risk']) || !is_array($input['risk'])) {
            return false;
        }

        if (!isset($input['recommendation']) || !is_array($input['recommendation'])) {
            return false;
        }

        if (!isset($input['simulation']) || !is_array($input['simulation'])) {
            return false;
        }

        $simulation = $input['simulation'];
        if (!isset($simulation['baseline']) || !is_array($simulation['baseline'])) {
            return false;
        }

        if (!isset($simulation['scenarios']) || !is_array($simulation['scenarios']) || $simulation['scenarios'] === []) {
            return false;
        }

        if (!isset($simulation['ranking']) || !is_array($simulation['ranking'])) {
            return false;
        }

        $baseline = $simulation['baseline']['risk_score'] ?? null;
        $residual = $input['risk']['residual_risk_score'] ?? null;

        if ($baseline === null && $residual === null) {
            return false;
        }

        $recommendation = self::normalizeRecommendation((array) $input['recommendation']);
        if ($recommendation['action'] === '') {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $recommendation
     * @return array{action: string, target_control_id: int, confidence: float, reasoning: string}
     */
    private static function normalizeRecommendation(array $recommendation): array
    {
        return [
            'action' => (string) ($recommendation['recommended_action'] ?? $recommendation['action'] ?? ''),
            'target_control_id' => (int) ($recommendation['target_control_id'] ?? 0),
            'confidence' => round((float) ($recommendation['confidence'] ?? 0.0), 2),
            'reasoning' => (string) ($recommendation['reasoning'] ?? ''),
        ];
    }

    /**
     * @param array{action: string, target_control_id: int, confidence: float, reasoning: string} $recommendation
     * @param array<string, mixed> $ranking
     * @return array{is_best: bool, is_most_efficient: bool, is_safest: bool}
     */
    private static function computeAlignment(array $recommendation, array $ranking): array
    {
        $recKey = [
            'action' => $recommendation['action'],
            'target_control_id' => $recommendation['target_control_id'],
        ];

        return [
            'is_best' => self::scenarioKeysMatch($recKey, $ranking['best_scenario'] ?? null),
            'is_most_efficient' => self::scenarioKeysMatch($recKey, $ranking['most_efficient'] ?? null),
            'is_safest' => self::scenarioKeysMatch($recKey, $ranking['safest'] ?? null),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $scenarios
     * @return array{current_risk_score: float, best_possible_risk_score: float, max_reduction_percent: float}
     */
    private static function buildSummary(float $baseline, array $scenarios): array
    {
        $bestAfter = $baseline;
        $maxReductionPercent = 0.0;

        foreach ($scenarios as $scenario) {
            if (!is_array($scenario)) {
                continue;
            }
            $after = (float) ($scenario['after']['risk_score'] ?? $baseline);
            if ($after < $bestAfter) {
                $bestAfter = $after;
            }
            $percent = (float) ($scenario['impact']['risk_reduction_percent'] ?? 0.0);
            if ($percent > $maxReductionPercent) {
                $maxReductionPercent = $percent;
            }
        }

        return [
            'current_risk_score' => round($baseline, 2),
            'best_possible_risk_score' => round($bestAfter, 2),
            'max_reduction_percent' => round($maxReductionPercent, 2),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $scenarios
     * @param array<string, mixed> $ranking
     * @return array<string, array<string, mixed>|null>
     */
    private static function buildTopScenarios(array $scenarios, array $ranking): array
    {
        return [
            'best' => self::lookupRankedScenario($scenarios, $ranking['best_scenario'] ?? null),
            'most_efficient' => self::lookupRankedScenario($scenarios, $ranking['most_efficient'] ?? null),
            'safest' => self::lookupRankedScenario($scenarios, $ranking['safest'] ?? null),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $scenarios
     * @return array<int, array<string, mixed>>
     */
    private static function buildScenarioRows(array $scenarios): array
    {
        $rows = [];

        foreach ($scenarios as $scenario) {
            if (!is_array($scenario)) {
                continue;
            }

            $rows[] = [
                'action' => (string) ($scenario['action'] ?? ''),
                'target_control_id' => (int) ($scenario['target_control_id'] ?? 0),
                'after_risk_score' => round((float) ($scenario['after']['risk_score'] ?? 0.0), 2),
                'risk_reduction_percent' => round((float) ($scenario['impact']['risk_reduction_percent'] ?? 0.0), 2),
                'confidence' => round((float) ($scenario['confidence'] ?? 0.0), 2),
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            return $a['after_risk_score'] <=> $b['after_risk_score'];
        });

        return $rows;
    }

    /**
     * @param array{action: string, target_control_id: int, confidence: float, reasoning: string} $recommendation
     * @param array<int, array<string, mixed>> $scenarios
     * @param array<string, mixed> $ranking
     * @param array{is_best: bool, is_most_efficient: bool, is_safest: bool} $alignment
     * @return array{recommendation_mismatch: bool, low_confidence: bool, high_variance: bool}
     */
    private static function buildFlags(array $recommendation, array $scenarios, array $ranking, array $alignment): array
    {
        $lowConfidence = $recommendation['confidence'] < RiskTreatmentDashboardConfig::LOW_CONFIDENCE_THRESHOLD;

        foreach ($scenarios as $scenario) {
            if (!is_array($scenario)) {
                continue;
            }
            if ((float) ($scenario['confidence'] ?? 1.0) < RiskTreatmentDashboardConfig::LOW_CONFIDENCE_THRESHOLD) {
                $lowConfidence = true;
                break;
            }
        }

        $percents = [];
        foreach ($scenarios as $scenario) {
            if (!is_array($scenario)) {
                continue;
            }
            $percents[] = (float) ($scenario['impact']['risk_reduction_percent'] ?? 0.0);
        }

        $highVariance = false;
        if (count($percents) >= 2) {
            $highVariance = (max($percents) - min($percents)) > RiskTreatmentDashboardConfig::HIGH_VARIANCE_THRESHOLD;
        }

        $recommendationMismatch = !$alignment['is_best']
            && !$alignment['is_most_efficient']
            && !$alignment['is_safest'];

        return [
            'recommendation_mismatch' => $recommendationMismatch,
            'low_confidence' => $lowConfidence,
            'high_variance' => $highVariance,
        ];
    }

    /**
     * @param array{is_best: bool, is_most_efficient: bool, is_safest: bool} $alignment
     * @param array{current_risk_score: float, best_possible_risk_score: float, max_reduction_percent: float} $summary
     * @param array{recommendation_mismatch: bool, low_confidence: bool, high_variance: bool} $flags
     * @param array{action: string, target_control_id: int, confidence: float, reasoning: string} $recommendation
     * @param array<string, mixed> $ranking
     * @param array<string, array<string, mixed>|null> $topScenarios
     * @return array{key_messages: array<int, string>, tradeoffs: array<int, string>}
     */
    private static function buildInsights(
        array $recommendation,
        array $ranking,
        array $topScenarios,
        array $alignment,
        array $flags,
        array $summary
    ): array {
        $keyMessages = [];
        $tradeoffs = [];

        $best = $topScenarios['best'] ?? null;
        if (is_array($best)) {
            $keyMessages[] = sprintf(
                'Best simulated outcome is %s (control %d) with residual risk %.2f.',
                str_replace('_', ' ', (string) $best['action']),
                (int) $best['target_control_id'],
                (float) $best['after_risk_score']
            );
        }

        $keyMessages[] = sprintf(
            'Current residual risk is %.2f; simulation shows up to %.1f%% reduction potential.',
            $summary['current_risk_score'],
            $summary['max_reduction_percent']
        );

        $keyMessages[] = sprintf(
            'AI recommends %s (control %d) at %.0f%% confidence.',
            str_replace('_', ' ', $recommendation['action']),
            $recommendation['target_control_id'],
            $recommendation['confidence'] * 100.0
        );

        if ($flags['recommendation_mismatch']) {
            $keyMessages[] = 'AI recommendation does not align with any top-ranked simulation scenario (best, most efficient, or safest).';
        } elseif ($alignment['is_best']) {
            $keyMessages[] = 'AI recommendation aligns with the best simulated risk outcome.';
        }

        $efficient = $topScenarios['most_efficient'] ?? null;
        $safest = $topScenarios['safest'] ?? null;

        if (is_array($efficient) && is_array($safest)
            && !self::scenarioKeysMatch($efficient, $safest)) {
            $tradeoffs[] = sprintf(
                'Most efficient scenario (%s, control %d) differs from safest (%s, control %d).',
                str_replace('_', ' ', (string) $efficient['action']),
                (int) $efficient['target_control_id'],
                str_replace('_', ' ', (string) $safest['action']),
                (int) $safest['target_control_id']
            );
        }

        if ($flags['high_variance']) {
            $tradeoffs[] = 'Scenario outcomes vary widely; compare cost, confidence, and operational impact before deciding.';
        }

        if ($flags['low_confidence']) {
            $tradeoffs[] = 'One or more confidence scores are below 50%; treat projections as indicative until data quality improves.';
        }

        if ($recommendation['reasoning'] !== '') {
            $keyMessages[] = 'AI reasoning: ' . $recommendation['reasoning'];
        }

        return [
            'key_messages' => $keyMessages,
            'tradeoffs' => $tradeoffs,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $scenarios
     * @param array<string, mixed>|null $rankKey
     * @return array{action: string, target_control_id: int, after_risk_score: float}|null
     */
    private static function lookupRankedScenario(array $scenarios, ?array $rankKey): ?array
    {
        if ($rankKey === null) {
            return null;
        }

        foreach ($scenarios as $scenario) {
            if (!is_array($scenario)) {
                continue;
            }
            if (!self::scenarioKeysMatch($scenario, $rankKey)) {
                continue;
            }

            return [
                'action' => (string) ($scenario['action'] ?? ''),
                'target_control_id' => (int) ($scenario['target_control_id'] ?? 0),
                'after_risk_score' => round((float) ($scenario['after']['risk_score'] ?? 0.0), 2),
            ];
        }

        return [
            'action' => (string) ($rankKey['action'] ?? ''),
            'target_control_id' => (int) ($rankKey['target_control_id'] ?? 0),
            'after_risk_score' => 0.0,
        ];
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed>|null $b
     */
    private static function scenarioKeysMatch(array $a, ?array $b): bool
    {
        if ($b === null) {
            return false;
        }

        return (string) ($a['action'] ?? '') === (string) ($b['action'] ?? '')
            && (int) ($a['target_control_id'] ?? 0) === (int) ($b['target_control_id'] ?? 0);
    }

    /**
     * @return array<string, mixed>
     */
    public static function fallbackPayload(int $riskId = 0): array
    {
        return [
            'risk_id' => $riskId,
            'summary' => null,
            'recommendation_panel' => null,
            'top_scenarios' => null,
            'scenarios' => [],
            'insights' => [
                'key_messages' => [],
                'tradeoffs' => [],
            ],
            'flags' => [
                'recommendation_mismatch' => true,
                'low_confidence' => true,
                'high_variance' => false,
            ],
        ];
    }

    public static function logDashboard(int $riskId, array $dashboard, bool $fallbackUsed = false): void
    {
        if (!ce_ai_decision_logging_enabled() || $riskId <= 0) {
            return;
        }

        DecisionLogService::logRiskTreatmentDashboard(
            $riskId,
            $dashboard['flags'] ?? [],
            [
                'fallback_used' => $fallbackUsed,
                'dashboard_version' => RiskTreatmentDashboardConfig::VERSION,
                'recommendation_mismatch' => (bool) ($dashboard['flags']['recommendation_mismatch'] ?? false),
            ]
        );
    }
}
