<?php

class CrossRiskOptimizer
{
    private const WEIGHT_REUSE = 0.4;
    private const WEIGHT_IMPACT = 0.4;
    private const WEIGHT_EFFICIENCY = 0.2;

    /**
     * @param CrossRiskControlScore[] $controls
     * @return CrossRiskControlScore[]
     */
    public static function rank(array $controls): array
    {
        if ($controls === []) {
            return [];
        }

        $ranked = [];

        foreach ($controls as $control) {
            if ($control->coveredRiskCount <= 0) {
                continue;
            }

            $reuseScore = (float) $control->coveredRiskCount;
            $impactScore = $control->avgRiskReduction * $control->avgConfidence;
            $efficiency = $control->totalCost > 0 ? $impactScore / $control->totalCost : 0.0;

            $control->reuseScore = $reuseScore;
            $control->impactScore = round($impactScore, 4);
            $control->strategicScore = round(
                ($reuseScore * self::WEIGHT_REUSE)
                + ($impactScore * self::WEIGHT_IMPACT)
                + ($efficiency * self::WEIGHT_EFFICIENCY),
                4
            );
            $control->metadata['cost_efficiency'] = round($efficiency, 6);

            $ranked[] = $control;
        }

        usort($ranked, static function (CrossRiskControlScore $a, CrossRiskControlScore $b): int {
            $scoreCmp = $b->strategicScore <=> $a->strategicScore;
            if ($scoreCmp !== 0) {
                return $scoreCmp;
            }

            $reuseCmp = $b->reuseScore <=> $a->reuseScore;
            if ($reuseCmp !== 0) {
                return $reuseCmp;
            }

            return $a->controlId <=> $b->controlId;
        });

        return $ranked;
    }
}
