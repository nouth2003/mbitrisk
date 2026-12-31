<?php

class PortfolioOptimizer
{
    private const MISSING_COST_SENTINEL = 999999999.0;

    /**
     * @param ControlOptimizationScore[] $controls
     * @param array<int, int[]> $coverageMap control_id => risk_ids
     * @param float $budget
     * @param int[] $targetRiskIds
     */
    public static function optimize(
        array $controls,
        array $coverageMap,
        float $budget,
        array $targetRiskIds = []
    ): PortfolioOptimizationResult {
        $result = new PortfolioOptimizationResult();
        $result->budget = $budget;
        $result->metadata = [
            'candidate_count' => count($controls),
            'target_risk_count' => count($targetRiskIds),
        ];

        if ($budget <= 0 || $controls === []) {
            return $result;
        }

        $eligible = [];
        foreach ($controls as $control) {
            if (self::hasKnownCost($control)) {
                $eligible[] = $control;
            }
        }

        if ($eligible === []) {
            return $result;
        }

        $pareto = ParetoEngine::compute($eligible);

        $ranked = [];
        foreach ($pareto as $control) {
            $coverageCount = count(array_unique($coverageMap[$control->controlId] ?? []));
            if ($coverageCount <= 0) {
                $coverageCount = 1;
            }

            $cost = max((float) $control->cost, 0.01);
            $efficiency = ($control->riskReduction * $control->confidenceScore * $coverageCount) / $cost;

            if (ce_ai_risk_treatment_calibration_enabled()) {
                $efficiency *= RiskTreatmentCalibrationService::getControlFactor($control->controlId);
            }

            $ranked[] = [
                'control' => $control,
                'efficiency' => $efficiency,
                'coverage_count' => $coverageCount,
            ];
        }

        usort($ranked, static function (array $a, array $b): int {
            $effCmp = $b['efficiency'] <=> $a['efficiency'];
            if ($effCmp !== 0) {
                return $effCmp;
            }

            return $a['control']->controlId <=> $b['control']->controlId;
        });

        $selected = [];
        $totalCost = 0.0;
        $coveredRisks = [];

        foreach ($ranked as $item) {
            /** @var ControlOptimizationScore $control */
            $control = $item['control'];
            if ($totalCost + $control->cost > $budget) {
                continue;
            }

            $totalCost += $control->cost;
            $selected[] = $control;

            foreach (array_unique($coverageMap[$control->controlId] ?? []) as $riskId) {
                $coveredRisks[(int) $riskId] = true;
            }
        }

        $estimatedReduction = 0.0;
        $countedRisks = [];
        foreach ($selected as $control) {
            foreach (array_unique($coverageMap[$control->controlId] ?? []) as $riskId) {
                $riskId = (int) $riskId;
                if (isset($countedRisks[$riskId])) {
                    continue;
                }
                $countedRisks[$riskId] = true;
                $estimatedReduction += $control->riskReduction * $control->confidenceScore;
            }
        }

        $targetRiskIds = array_values(array_unique(array_filter(array_map('intval', $targetRiskIds))));
        $coverageDenominator = count($targetRiskIds);
        $coverageScore = $coverageDenominator > 0
            ? round(count($countedRisks) / $coverageDenominator, 4)
            : 0.0;

        $result->selectedControls = $selected;
        $result->coveredRisks = array_values(array_map('intval', array_keys($countedRisks)));
        sort($result->coveredRisks);
        $result->totalCost = round($totalCost, 2);
        $result->estimatedRiskReduction = round($estimatedReduction, 2);
        $result->coverageScore = $coverageScore;
        $result->metadata['selected_count'] = count($selected);
        $result->metadata['pareto_candidate_count'] = count($pareto);

        return $result;
    }

    private static function hasKnownCost(ControlOptimizationScore $control): bool
    {
        if (!empty($control->metadata['cost_missing'])) {
            return false;
        }

        if ($control->cost <= 0) {
            return false;
        }

        return $control->cost < self::MISSING_COST_SENTINEL;
    }
}
