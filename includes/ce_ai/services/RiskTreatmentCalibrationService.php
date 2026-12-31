<?php

class RiskTreatmentCalibrationService
{
    /**
     * Global confidence adjustment factor ∈ [0.7, 1.2].
     */
    public static function getGlobalConfidenceFactor(): float
    {
        if (!ce_ai_risk_treatment_calibration_enabled()) {
            return 1.0;
        }

        return self::computeFactorFromStats(DecisionFeedbackHistoryService::aggregateStats());
    }

    /**
     * Per-action confidence factor.
     */
    public static function getActionFactor(string $action): float
    {
        if (!ce_ai_risk_treatment_calibration_enabled() || $action === '') {
            return 1.0;
        }

        return self::computeFactorFromStats(
            DecisionFeedbackHistoryService::aggregateStats(null, null, $action)
        );
    }

    /**
     * Per-control optimization / confidence factor.
     */
    public static function getControlFactor(int $controlId): float
    {
        if (!ce_ai_risk_treatment_calibration_enabled() || $controlId <= 0) {
            return 1.0;
        }

        return self::computeFactorFromStats(
            DecisionFeedbackHistoryService::aggregateStats(null, $controlId)
        );
    }

    /**
     * Per-risk factor for simulation ranking penalties.
     */
    public static function getRiskFactor(int $riskId): float
    {
        if (!ce_ai_risk_treatment_calibration_enabled() || $riskId <= 0) {
            return 1.0;
        }

        return self::computeFactorFromStats(
            DecisionFeedbackHistoryService::aggregateStats($riskId)
        );
    }

    public static function applyToConfidence(float $baseConfidence, ?string $action = null, ?int $controlId = null): float
    {
        if (!ce_ai_risk_treatment_calibration_enabled()) {
            return $baseConfidence;
        }

        $factor = self::getGlobalConfidenceFactor();
        if ($action !== null && $action !== '') {
            $factor = ($factor + self::getActionFactor($action)) / 2.0;
        }
        if ($controlId !== null && $controlId > 0) {
            $factor = ($factor + self::getControlFactor($controlId)) / 2.0;
        }

        $factor = self::clampFactor($factor);

        return round(max(0.0, min(1.0, $baseConfidence * $factor)), 2);
    }

    public static function applyToOptimizationValue(float $rawValue, int $controlId, ?string $action = null): float
    {
        if (!ce_ai_risk_treatment_calibration_enabled()) {
            return $rawValue;
        }

        $factor = self::getControlFactor($controlId);
        if ($action !== null && $action !== '') {
            $factor = ($factor + self::getActionFactor($action)) / 2.0;
        }

        return $rawValue * self::clampFactor($factor);
    }

    /**
     * Penalty multiplier for scenario ranking (values < 1 worsen ranked position).
     */
    public static function getScenarioRankingMultiplier(int $controlId, string $action, int $riskId = 0): float
    {
        if (!ce_ai_risk_treatment_calibration_enabled()) {
            return 1.0;
        }

        $factor = self::getControlFactor($controlId);
        if ($action !== '') {
            $factor = ($factor + self::getActionFactor($action)) / 2.0;
        }
        if ($riskId > 0) {
            $factor = ($factor + self::getRiskFactor($riskId)) / 2.0;
        }

        return self::clampFactor($factor);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getInsightsPayload(): array
    {
        if (!ce_ai_risk_treatment_calibration_enabled()) {
            return [
                'summary' => [
                    'total_decisions' => 0,
                    'alignment_rate' => 0.0,
                    'avg_quality_score' => 0.0,
                ],
                'calibration' => [
                    'global_confidence_factor' => 1.0,
                    'per_control_type' => new stdClass(),
                ],
                'patterns' => [],
                'risk_hotspots' => [],
            ];
        }

        DecisionFeedbackHistoryService::ensureSchema();
        $rows = DecisionFeedbackHistoryService::getRecent(2000);
        $globalStats = DecisionFeedbackHistoryService::aggregateStats();
        $patterns = DecisionPatternDetector::detect($rows);

        return [
            'summary' => [
                'total_decisions' => count($rows),
                'alignment_rate' => $globalStats['alignment_rate'],
                'avg_quality_score' => $globalStats['avg_quality_score'],
            ],
            'calibration' => [
                'global_confidence_factor' => self::getGlobalConfidenceFactor(),
                'per_control_type' => self::buildPerControlTypeFactors($rows),
            ],
            'patterns' => $patterns,
            'risk_hotspots' => self::buildRiskHotspots($rows),
        ];
    }

    /**
     * @param AIDecisionFeedbackHistory[] $rows
     * @return array<string, float>
     */
    private static function buildPerControlTypeFactors(array $rows): array
    {
        $byType = [];

        foreach ($rows as $row) {
            if ($row->targetControlId <= 0) {
                continue;
            }
            $type = self::resolveControlType($row->targetControlId);
            if (!isset($byType[$type])) {
                $byType[$type] = [];
            }
            $byType[$type][] = $row;
        }

        $factors = [];
        foreach ($byType as $type => $typeRows) {
            $controlIds = array_unique(array_map(static function (AIDecisionFeedbackHistory $r): int {
                return $r->targetControlId;
            }, $typeRows));
            $sum = 0.0;
            $n = 0;
            foreach ($controlIds as $controlId) {
                $sum += self::getControlFactor((int) $controlId);
                $n++;
            }
            $factors[$type] = $n > 0 ? round($sum / $n, 3) : 1.0;
        }

        return $factors;
    }

    /**
     * @param AIDecisionFeedbackHistory[] $rows
     * @return array<int, array<string, mixed>>
     */
    private static function buildRiskHotspots(array $rows): array
    {
        $byRisk = [];

        foreach ($rows as $row) {
            if ($row->deltaPct === null) {
                continue;
            }
            if (!isset($byRisk[$row->riskId])) {
                $byRisk[$row->riskId] = [];
            }
            $byRisk[$row->riskId][] = abs($row->deltaPct);
        }

        $hotspots = [];
        foreach ($byRisk as $riskId => $deltas) {
            $avg = array_sum($deltas) / count($deltas);
            $hotspots[] = [
                'risk_id' => (int) $riskId,
                'avg_delta_pct' => round($avg, 2),
                'sample_count' => count($deltas),
            ];
        }

        usort($hotspots, static function (array $a, array $b): int {
            return $b['avg_delta_pct'] <=> $a['avg_delta_pct'];
        });

        return array_slice($hotspots, 0, 10);
    }

    private static function resolveControlType(int $controlId): string
    {
        $control = ControlIntelligenceService::getControl($controlId);
        if ($control instanceof Control && $control->category !== null && $control->category !== '') {
            return strtolower(trim($control->category));
        }

        return 'unknown';
    }

    /**
     * @param array<string, mixed> $stats
     */
    public static function computeFactorFromStats(array $stats): float
    {
        $count = (int) ($stats['sample_count'] ?? 0);
        if ($count < RiskTreatmentCalibrationConfig::MIN_SAMPLE_COUNT) {
            return 1.0;
        }

        $factor = 1.0;
        $accuracy = (float) ($stats['accuracy_rate'] ?? 0.0);
        $variance = (float) ($stats['delta_variance'] ?? 0.0);
        $underperform = (float) ($stats['underperform_rate'] ?? 0.0);
        $alignment = (float) ($stats['alignment_rate'] ?? 0.0);

        if ($accuracy >= RiskTreatmentCalibrationConfig::HIGH_ACCURACY_THRESHOLD
            && $variance < RiskTreatmentCalibrationConfig::LOW_VARIANCE_THRESHOLD) {
            $factor += 0.10;
        }

        if ($underperform > RiskTreatmentCalibrationConfig::HIGH_UNDERPERFORM_RATE) {
            $factor -= 0.15;
        }

        if ($alignment < 0.50) {
            $factor -= 0.05;
        }

        if ($accuracy < 0.50) {
            $factor -= 0.10;
        }

        return self::clampFactor($factor);
    }

    public static function clampFactor(float $factor): float
    {
        return round(
            max(RiskTreatmentCalibrationConfig::FACTOR_MIN, min(RiskTreatmentCalibrationConfig::FACTOR_MAX, $factor)),
            3
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildDashboardWidgets(): array
    {
        if (!ce_ai_risk_treatment_calibration_enabled()) {
            return [];
        }

        DecisionFeedbackHistoryService::ensureSchema();
        $rows = DecisionFeedbackHistoryService::getRecent(500);
        $globalStats = DecisionFeedbackHistoryService::aggregateStats();

        $matchCount = 0;
        $withOutcome = 0;
        $qualityByMonth = [];

        foreach ($rows as $row) {
            if ($row->actualAfterScore === null) {
                continue;
            }
            $withOutcome++;
            if ($row->matchesRecommendation) {
                $matchCount++;
            }
            $month = substr($row->createdAt, 0, 7);
            if ($month === '') {
                continue;
            }
            if (!isset($qualityByMonth[$month])) {
                $qualityByMonth[$month] = ['sum' => 0.0, 'count' => 0];
            }
            $qualityByMonth[$month]['sum'] += $row->decisionQualityScore;
            $qualityByMonth[$month]['count']++;
        }

        $trends = [];
        ksort($qualityByMonth);
        foreach ($qualityByMonth as $month => $bucket) {
            $trends[] = [
                'period' => $month,
                'avg_quality_score' => round($bucket['sum'] / max(1, $bucket['count']), 2),
            ];
        }

        return [
            'decision_quality_trends' => $trends,
            'ai_human_alignment' => [
                'match_rate' => $withOutcome > 0 ? round($matchCount / $withOutcome, 4) : 0.0,
                'sample_count' => $withOutcome,
            ],
            'model_reliability' => [
                'global_confidence_factor' => self::getGlobalConfidenceFactor(),
                'calibration_version' => RiskTreatmentCalibrationConfig::VERSION,
            ],
            'top_risk_deviations' => self::buildRiskHotspots($rows),
        ];
    }
}
