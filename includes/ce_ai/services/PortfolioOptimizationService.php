<?php

class PortfolioOptimizationService
{
    /**
     * @param int[] $riskIds
     * @return array{controls: ControlOptimizationScore[], coverage_map: array<int, int[]>}
     */
    public static function getPortfolioCandidates(array $riskIds): array
    {
        $riskIds = array_values(array_unique(array_filter(array_map('intval', $riskIds))));
        $merged = [];
        $coverageMap = [];

        foreach ($riskIds as $riskId) {
            if ($riskId <= 0) {
                continue;
            }

            foreach (ControlOptimizationService::getControlsForRisk($riskId) as $score) {
                $controlId = $score->controlId;
                if ($controlId <= 0) {
                    continue;
                }

                if (!isset($coverageMap[$controlId])) {
                    $coverageMap[$controlId] = [];
                }
                if (!in_array($riskId, $coverageMap[$controlId], true)) {
                    $coverageMap[$controlId][] = $riskId;
                }

                if (!isset($merged[$controlId])) {
                    $merged[$controlId] = $score;
                }

                $merged[$controlId]->metadata['covered_risks'] = $coverageMap[$controlId];
                $merged[$controlId]->metadata['coverage_count'] = count($coverageMap[$controlId]);
            }
        }

        foreach ($coverageMap as $controlId => $risks) {
            sort($coverageMap[$controlId]);
            if (isset($merged[$controlId])) {
                $merged[$controlId]->metadata['covered_risks'] = $coverageMap[$controlId];
                $merged[$controlId]->metadata['coverage_count'] = count($coverageMap[$controlId]);
            }
        }

        $controls = array_values($merged);
        usort($controls, static function (ControlOptimizationScore $a, ControlOptimizationScore $b): int {
            return $a->controlId <=> $b->controlId;
        });

        return [
            'controls' => $controls,
            'coverage_map' => $coverageMap,
        ];
    }

    /**
     * @param int[] $riskIds
     */
    public static function optimize(array $riskIds, float $budget): PortfolioOptimizationResult
    {
        $riskIds = array_values(array_unique(array_filter(array_map('intval', $riskIds))));
        $candidates = self::getPortfolioCandidates($riskIds);

        return PortfolioOptimizer::optimize(
            $candidates['controls'],
            $candidates['coverage_map'],
            $budget,
            $riskIds
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function formatApiResponse(PortfolioOptimizationResult $result, array $coverageMap): array
    {
        $selectedControls = [];

        foreach ($result->selectedControls as $score) {
            $coveredRisks = $coverageMap[$score->controlId]
                ?? ($score->metadata['covered_risks'] ?? []);

            $selectedControls[] = [
                'control_id' => $score->controlId,
                'cost' => !empty($score->metadata['cost_missing']) ? null : $score->cost,
                'risk_reduction' => $score->riskReduction,
                'ce_score' => $score->ceScore,
                'confidence_score' => $score->confidenceScore,
                'covered_risks' => array_values(array_map('intval', $coveredRisks)),
            ];
        }

        return [
            'status' => 'ok',
            'budget' => $result->budget,
            'selected_controls' => $selectedControls,
            'summary' => [
                'selected_count' => count($result->selectedControls),
                'total_cost' => $result->totalCost,
                'estimated_risk_reduction' => $result->estimatedRiskReduction,
                'covered_risk_count' => count($result->coveredRisks),
                'coverage_score' => $result->coverageScore,
            ],
        ];
    }
}
