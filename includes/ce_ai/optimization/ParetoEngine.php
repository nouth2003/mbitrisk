<?php

class ParetoEngine
{
    /**
     * @param ControlOptimizationScore[] $controls
     * @return ControlOptimizationScore[]
     */
    public static function compute(array $controls): array
    {
        if ($controls === []) {
            return [];
        }

        $sorted = $controls;
        usort($sorted, static function (ControlOptimizationScore $a, ControlOptimizationScore $b): int {
            return $a->controlId <=> $b->controlId;
        });

        $frontier = [];
        $count = count($sorted);

        for ($i = 0; $i < $count; $i++) {
            $candidate = $sorted[$i];
            $dominated = false;

            for ($j = 0; $j < $count; $j++) {
                if ($i === $j) {
                    continue;
                }

                if (self::dominates($sorted[$j], $candidate)) {
                    $dominated = true;
                    break;
                }
            }

            if (!$dominated) {
                $frontier[] = $candidate;
            }
        }

        return self::dedupeEqualScores($frontier);
    }

    private static function dominates(ControlOptimizationScore $a, ControlOptimizationScore $b): bool
    {
        $costOk = $a->cost <= $b->cost;
        $riskOk = $a->riskReduction >= $b->riskReduction;
        $ceOk = $a->ceScore >= $b->ceScore;
        $confidenceOk = $a->confidenceScore >= $b->confidenceScore;

        if (!$costOk || !$riskOk || !$ceOk || !$confidenceOk) {
            return false;
        }

        return $a->cost < $b->cost
            || $a->riskReduction > $b->riskReduction
            || $a->ceScore > $b->ceScore
            || $a->confidenceScore > $b->confidenceScore;
    }

    /**
     * @param ControlOptimizationScore[] $controls
     * @return ControlOptimizationScore[]
     */
    private static function dedupeEqualScores(array $controls): array
    {
        $seen = [];
        $out = [];

        foreach ($controls as $control) {
            $key = self::scoreKey($control);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $control;
        }

        usort($out, static function (ControlOptimizationScore $a, ControlOptimizationScore $b): int {
            return $a->controlId <=> $b->controlId;
        });

        return $out;
    }

    private static function scoreKey(ControlOptimizationScore $control): string
    {
        return implode('|', [
            number_format($control->cost, 6, '.', ''),
            number_format($control->riskReduction, 6, '.', ''),
            number_format($control->ceScore, 6, '.', ''),
            number_format($control->confidenceScore, 6, '.', ''),
        ]);
    }
}
