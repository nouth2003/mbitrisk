<?php

class CrossRiskOptimizationService
{
    /**
     * @param int[]|null $riskIds
     * @return CrossRiskControlScore[]
     */
    public static function getRankedControls(?array $riskIds = null, int $limit = 20): array
    {
        $aggregated = CrossRiskAggregationService::aggregateControls($riskIds);
        if ($aggregated === []) {
            return [];
        }

        $scores = [];
        foreach ($aggregated as $item) {
            $score = self::buildScore($item);
            if ($score->coveredRiskCount > 0) {
                $scores[] = $score;
            }
        }

        $ranked = CrossRiskOptimizer::rank($scores);
        $limit = max(1, min(500, $limit));

        return array_slice($ranked, 0, $limit);
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function buildScore(array $item): CrossRiskControlScore
    {
        $metrics = is_array($item['metrics'] ?? null) ? $item['metrics'] : [];
        $coverages = is_array($item['coverages'] ?? null) ? $item['coverages'] : [];
        $riskIds = array_values(array_map('intval', (array) ($item['risk_ids'] ?? [])));

        $reductionValues = [];
        $confidenceValues = [];

        foreach ($coverages as $coverage) {
            if (!is_array($coverage)) {
                continue;
            }

            if (isset($coverage['confidence_score'])) {
                $confidenceValues[] = (float) $coverage['confidence_score'];
            }

            if (isset($metrics['risk_reduction']) && $metrics['risk_reduction'] !== null) {
                $reductionValues[] = (float) $metrics['risk_reduction'];
            } elseif (isset($coverage['effectiveness']) && $coverage['effectiveness'] !== null) {
                $reductionValues[] = (float) $coverage['effectiveness'];
            }
        }

        $avgRiskReduction = $reductionValues !== []
            ? array_sum($reductionValues) / count($reductionValues)
            : 0.0;

        $avgConfidence = $confidenceValues !== []
            ? array_sum($confidenceValues) / count($confidenceValues)
            : ce_ai_coverage_confidence_for_source('manual');

        $totalCost = isset($metrics['cost']) && $metrics['cost'] !== null
            ? (float) $metrics['cost']
            : 0.0;

        $score = new CrossRiskControlScore();
        $score->controlId = (int) ($item['control_id'] ?? 0);
        $score->riskIds = $riskIds;
        $score->coveredRiskCount = count($riskIds);
        $score->avgRiskReduction = round($avgRiskReduction, 2);
        $score->avgConfidence = round($avgConfidence, 4);
        $score->totalCost = $totalCost;
        $score->metadata = [
            'metrics_source' => $metrics['source'] ?? null,
            'ce_score' => $metrics['ce_score'] ?? null,
            'de_score' => $metrics['de_score'] ?? null,
            'cost_missing' => !isset($metrics['cost']) || $metrics['cost'] === null,
        ];

        return $score;
    }

    /**
     * @param CrossRiskControlScore[] $controls
     * @return array<string, mixed>
     */
    public static function formatApiResponse(array $controls, ?array $riskIds = null): array
    {
        $items = [];
        foreach ($controls as $control) {
            $items[] = [
                'control_id' => $control->controlId,
                'covered_risk_count' => $control->coveredRiskCount,
                'avg_risk_reduction' => $control->avgRiskReduction,
                'avg_confidence' => $control->avgConfidence,
                'reuse_score' => $control->reuseScore,
                'impact_score' => $control->impactScore,
                'strategic_score' => $control->strategicScore,
                'risk_ids' => $control->riskIds,
            ];
        }

        return [
            'status' => 'ok',
            'risk_scope' => $riskIds === null ? 'all' : array_values(array_map('intval', $riskIds)),
            'count' => count($items),
            'controls' => $items,
        ];
    }

    /**
     * @param int[]|null $riskIds
     * @param int $userId
     * @return int[]|null
     */
    public static function filterRiskIdsForUser(?array $riskIds, int $userId): ?array
    {
        if ($riskIds === null) {
            return null;
        }

        if (!function_exists('user_can_access_risk_in_scope')) {
            require_once realpath(__DIR__ . '/../../permissions.php');
        }

        $filtered = [];
        foreach (array_values(array_unique(array_filter(array_map('intval', $riskIds)))) as $riskId) {
            if ($riskId > 0 && user_can_access_risk_in_scope($userId, $riskId)) {
                $filtered[] = $riskId;
            }
        }

        return $filtered;
    }

    /**
     * @param CrossRiskControlScore[] $controls
     * @param int $userId
     * @return CrossRiskControlScore[]
     */
    public static function filterControlsForUser(array $controls, int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        require_once realpath(__DIR__ . '/../../rbac_unified.php');
        if (rbac_unified_is_system_admin($userId)) {
            return $controls;
        }

        if (!function_exists('user_can_access_risk_in_scope')) {
            require_once realpath(__DIR__ . '/../../permissions.php');
        }

        $filtered = [];
        foreach ($controls as $control) {
            if (rbac_can_access_control($userId, $control->controlId)) {
                $filtered[] = $control;
                continue;
            }

            foreach ($control->riskIds as $riskId) {
                if (user_can_access_risk_in_scope($userId, $riskId)) {
                    $filtered[] = $control;
                    break;
                }
            }
        }

        return $filtered;
    }
}
