<?php

class ControlOptimizationService
{
    private const MISSING_COST_SENTINEL = 999999999.0;

    /**
     * @return ControlOptimizationScore[]
     */
    public static function getControlsForRisk(int $riskId): array
    {
        if ($riskId <= 0) {
            return [];
        }

        ControlIntelligenceService::ensureSchema();

        $rows = ControlIntelligenceService::getRiskControls($riskId);
        $scores = [];

        foreach ($rows as $row) {
            $coverage = $row['coverage'] ?? null;
            if (!$coverage instanceof ControlCoverage) {
                continue;
            }

            $control = $row['control'] ?? null;
            $score = self::buildScoreFromCoverage($coverage, $control);
            if ($score->controlId > 0) {
                $scores[] = $score;
            }
        }

        usort($scores, static function (ControlOptimizationScore $a, ControlOptimizationScore $b): int {
            return $a->controlId <=> $b->controlId;
        });

        return $scores;
    }

    /**
     * @return array<string, mixed>
     */
    public static function computeParetoForRisk(int $riskId): array
    {
        $candidates = self::getControlsForRisk($riskId);
        $pareto = ParetoEngine::compute($candidates);

        return [
            'risk_id' => $riskId,
            'candidate_count' => count($candidates),
            'pareto_count' => count($pareto),
            'pareto_controls' => array_map(static function (ControlOptimizationScore $score): array {
                return self::formatParetoControl($score);
            }, $pareto),
        ];
    }

    /**
     * @param int[] $riskIds
     * @return array<string, mixed>
     */
    public static function getPortfolioPareto(array $riskIds): array
    {
        $merged = [];
        foreach ($riskIds as $riskId) {
            $riskId = (int) $riskId;
            if ($riskId <= 0) {
                continue;
            }
            foreach (self::getControlsForRisk($riskId) as $score) {
                $merged[$score->controlId] = $score;
            }
        }

        $candidates = array_values($merged);
        $pareto = ParetoEngine::compute($candidates);

        return [
            'risk_ids' => array_values(array_unique(array_map('intval', $riskIds))),
            'candidate_count' => count($candidates),
            'pareto_count' => count($pareto),
            'pareto_controls' => array_map(static function (ControlOptimizationScore $score): array {
                return self::formatParetoControl($score);
            }, $pareto),
        ];
    }

    /**
     * @param Control|null $control
     */
    private static function buildScoreFromCoverage(ControlCoverage $coverage, $control): ControlOptimizationScore
    {
        $effectiveness = $coverage->effectiveness;
        $metricsCost = null;
        $metricsRiskReduction = null;
        $metricsCe = null;
        $metricsDe = null;
        $metadata = [];

        if ($control instanceof Control) {
            $metricsCost = $control->estimatedCost;
            $metricsRiskReduction = $control->riskReductionScore;
            $metricsCe = $control->ceScore;
            $metricsDe = $control->deScore;
            if (is_array($control->metadata)) {
                $metadata = $control->metadata;
            }
        }

        $cost = $metricsCost;
        if ($cost === null) {
            $cost = self::MISSING_COST_SENTINEL;
            $metadata['cost_missing'] = true;
        }

        $riskReduction = $metricsRiskReduction;
        if ($riskReduction === null && $effectiveness !== null) {
            $riskReduction = (float) $effectiveness;
        }
        if ($riskReduction === null) {
            $riskReduction = 0.0;
        }

        $ceScore = $metricsCe;
        if ($ceScore === null && $effectiveness !== null) {
            $ceScore = (float) $effectiveness;
            if ($ceScore > 1.0) {
                $ceScore = $ceScore / 100.0;
            }
        }
        if ($ceScore === null) {
            $ceScore = 0.0;
        }

        $deScore = $metricsDe ?? 0.0;

        $confidence = $coverage->confidenceScore;
        if ($confidence === null) {
            $confidence = ce_ai_coverage_confidence_for_source((string) $coverage->source);
        }

        $score = new ControlOptimizationScore();
        $score->controlId = $coverage->controlId;
        $score->cost = (float) $cost;
        $score->riskReduction = (float) $riskReduction;
        $score->ceScore = (float) $ceScore;
        $score->deScore = (float) $deScore;
        $score->confidenceScore = (float) $confidence;
        $score->metadata = array_merge($metadata, [
            'risk_id' => $coverage->riskId,
            'coverage_type' => $coverage->coverageType,
            'coverage_source' => $coverage->source,
            'effectiveness' => $effectiveness,
        ]);

        if (ce_ai_risk_treatment_calibration_enabled()) {
            $factor = RiskTreatmentCalibrationService::getControlFactor($score->controlId);
            $score->riskReduction = RiskTreatmentCalibrationService::applyToOptimizationValue(
                $score->riskReduction,
                $score->controlId
            );
            $score->confidenceScore = min(1.0, $score->confidenceScore * $factor);
            $score->metadata['calibration_factor'] = $factor;
        }

        return $score;
    }

    /**
     * @return array<string, mixed>
     */
    private static function formatParetoControl(ControlOptimizationScore $score): array
    {
        $formatted = [
            'control_id' => $score->controlId,
            'cost' => $score->metadata['cost_missing'] ?? false ? null : $score->cost,
            'risk_reduction' => $score->riskReduction,
            'ce_score' => $score->ceScore,
            'confidence_score' => $score->confidenceScore,
        ];

        if ($score->deScore > 0) {
            $formatted['de_score'] = $score->deScore;
        }

        return $formatted;
    }
}
