<?php

class ControlAnalysisDiffService
{
    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @return array<string, mixed>
     */
    public static function compare(array $old, array $new): array
    {
        $ceBefore = isset($old['ce_score']) ? (float) $old['ce_score'] : null;
        $ceAfter = isset($new['ce_score']) ? (float) $new['ce_score'] : null;
        $rrBefore = isset($old['risk_reduction']) ? (float) $old['risk_reduction'] : null;
        $rrAfter = isset($new['risk_reduction']) ? (float) $new['risk_reduction'] : null;

        $oldCorrection = self::wasCorrectionApplied($old);
        $newCorrection = self::wasCorrectionApplied($new);

        return [
            'ce_change' => [
                'before' => $ceBefore,
                'after' => $ceAfter,
                'delta' => ($ceBefore !== null && $ceAfter !== null) ? round($ceAfter - $ceBefore, 4) : null,
            ],
            'risk_reduction_change' => [
                'before' => $rrBefore,
                'after' => $rrAfter,
                'delta' => ($rrBefore !== null && $rrAfter !== null) ? round($rrAfter - $rrBefore, 2) : null,
            ],
            'coverage_changes' => self::diffCoverage(
                self::normalizeCoverage($old),
                self::normalizeCoverage($new)
            ),
            'correction_changed' => $oldCorrection !== $newCorrection,
        ];
    }

    /**
     * @param array<string, mixed> $analysis
     */
    private static function wasCorrectionApplied(array $analysis): bool
    {
        if (isset($analysis['correction_applied'])) {
            return (bool) $analysis['correction_applied'];
        }

        $ceMetadata = is_array($analysis['ce_metadata'] ?? null) ? $analysis['ce_metadata'] : [];

        return !empty($ceMetadata['ce_corrected']);
    }

    /**
     * @param array<string, mixed> $analysis
     * @return array<int, array<string, mixed>>
     */
    private static function normalizeCoverage(array $analysis): array
    {
        $items = $analysis['coverage_snapshot'] ?? $analysis['coverage_candidates'] ?? [];
        $indexed = [];

        foreach ((array) $items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $riskId = (int) ($item['risk_id'] ?? 0);
            if ($riskId <= 0) {
                continue;
            }
            $indexed[$riskId] = [
                'risk_id' => $riskId,
                'effectiveness' => isset($item['effectiveness']) ? (float) $item['effectiveness'] : null,
                'confidence_score' => isset($item['confidence_score']) ? (float) $item['confidence_score'] : null,
            ];
        }

        ksort($indexed);

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $old
     * @param array<int, array<string, mixed>> $new
     * @return array<int, array<string, mixed>>
     */
    private static function diffCoverage(array $old, array $new): array
    {
        $changes = [];

        foreach ($new as $riskId => $item) {
            if (!isset($old[$riskId])) {
                $changes[] = [
                    'risk_id' => $riskId,
                    'change' => 'added',
                    'after' => $item['effectiveness'] ?? null,
                ];
                continue;
            }

            $before = $old[$riskId]['effectiveness'] ?? null;
            $after = $item['effectiveness'] ?? null;
            if ($before !== $after) {
                $changes[] = [
                    'risk_id' => $riskId,
                    'change' => 'effectiveness_changed',
                    'before' => $before,
                    'after' => $after,
                ];
            }
        }

        foreach ($old as $riskId => $item) {
            if (!isset($new[$riskId])) {
                $changes[] = [
                    'risk_id' => $riskId,
                    'change' => 'removed',
                    'before' => $item['effectiveness'] ?? null,
                ];
            }
        }

        return $changes;
    }
}
