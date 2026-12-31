<?php

class DecisionPatternDetector
{
    /**
     * @param AIDecisionFeedbackHistory[] $rows
     * @return array<int, array<string, mixed>>
     */
    public static function detect(array $rows): array
    {
        if (!ce_ai_risk_treatment_calibration_enabled() || $rows === []) {
            return [];
        }

        $patterns = [];

        $ignoredBetter = self::countPattern($rows, static function (AIDecisionFeedbackHistory $row): bool {
            return !empty($row->flags['recommendation_ignored'])
                && (!empty($row->flags['overperformed']) || $row->decisionQualityScore >= 0.70);
        });
        if ($ignoredBetter >= RiskTreatmentCalibrationConfig::PATTERN_MIN_FREQUENCY) {
            $patterns[] = [
                'type' => 'recommendation_ignored_better_outcome',
                'frequency' => $ignoredBetter,
                'severity' => self::severityFromFrequency($ignoredBetter),
                'impacted_controls' => self::impactedControls($rows, static function (AIDecisionFeedbackHistory $row): bool {
                    return !empty($row->flags['recommendation_ignored']);
                }),
                'explanation' => 'AI recommendations were ignored but human decisions produced equal or better outcomes — advisor may be too conservative.',
            ];
        }

        $followedWorse = self::countPattern($rows, static function (AIDecisionFeedbackHistory $row): bool {
            return $row->matchesRecommendation && !empty($row->flags['underperformed']);
        });
        if ($followedWorse >= RiskTreatmentCalibrationConfig::PATTERN_MIN_FREQUENCY) {
            $patterns[] = [
                'type' => 'recommendation_followed_worse_outcome',
                'frequency' => $followedWorse,
                'severity' => self::severityFromFrequency($followedWorse),
                'impacted_controls' => self::impactedControls($rows, static function (AIDecisionFeedbackHistory $row): bool {
                    return $row->matchesRecommendation && !empty($row->flags['underperformed']);
                }),
                'explanation' => 'Recommendations were followed but outcomes underperformed simulation — control effectiveness may be overestimated.',
            ];
        }

        $controlTypeIssues = self::detectControlTypeUnderperformance($rows);
        foreach ($controlTypeIssues as $issue) {
            $patterns[] = $issue;
        }

        $varianceRisks = self::detectHighVarianceRisks($rows);
        if ($varianceRisks !== null) {
            $patterns[] = $varianceRisks;
        }

        return $patterns;
    }

    /**
     * @param AIDecisionFeedbackHistory[] $rows
     * @param callable(AIDecisionFeedbackHistory): bool $predicate
     */
    private static function countPattern(array $rows, callable $predicate): int
    {
        $count = 0;
        foreach ($rows as $row) {
            if ($row->actualAfterScore === null) {
                continue;
            }
            if ($predicate($row)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param AIDecisionFeedbackHistory[] $rows
     * @param callable(AIDecisionFeedbackHistory): bool $predicate
     * @return array<int, int>
     */
    private static function impactedControls(array $rows, callable $predicate): array
    {
        $controls = [];
        foreach ($rows as $row) {
            if ($row->targetControlId <= 0 || !$predicate($row)) {
                continue;
            }
            $controls[$row->targetControlId] = ($controls[$row->targetControlId] ?? 0) + 1;
        }

        arsort($controls);

        return array_slice(array_map('intval', array_keys($controls)), 0, 10);
    }

    /**
     * @param AIDecisionFeedbackHistory[] $rows
     * @return array<int, array<string, mixed>>
     */
    private static function detectControlTypeUnderperformance(array $rows): array
    {
        $byType = [];

        foreach ($rows as $row) {
            if ($row->targetControlId <= 0 || empty($row->flags['underperformed'])) {
                continue;
            }
            $control = ControlIntelligenceService::getControl($row->targetControlId);
            $type = 'unknown';
            if ($control instanceof Control && $control->category) {
                $type = strtolower(trim($control->category));
            }
            if (!isset($byType[$type])) {
                $byType[$type] = 0;
            }
            $byType[$type]++;
        }

        $patterns = [];
        foreach ($byType as $type => $frequency) {
            if ($frequency < RiskTreatmentCalibrationConfig::PATTERN_MIN_FREQUENCY) {
                continue;
            }
            $patterns[] = [
                'type' => 'control_type_underperformance',
                'frequency' => $frequency,
                'severity' => self::severityFromFrequency($frequency),
                'impacted_controls' => [],
                'control_type' => $type,
                'explanation' => sprintf('Control type "%s" shows repeated underperformance vs simulation.', $type),
            ];
        }

        return $patterns;
    }

    /**
     * @param AIDecisionFeedbackHistory[] $rows
     * @return array<string, mixed>|null
     */
    private static function detectHighVarianceRisks(array $rows): ?array
    {
        $byRisk = [];

        foreach ($rows as $row) {
            if ($row->deltaPct === null) {
                continue;
            }
            if (!isset($byRisk[$row->riskId])) {
                $byRisk[$row->riskId] = [];
            }
            $byRisk[$row->riskId][] = $row->deltaPct;
        }

        $highVarianceRisks = [];
        foreach ($byRisk as $riskId => $deltas) {
            if (count($deltas) < RiskTreatmentCalibrationConfig::PATTERN_MIN_FREQUENCY) {
                continue;
            }
            $avg = array_sum($deltas) / count($deltas);
            $variance = 0.0;
            foreach ($deltas as $d) {
                $variance += ($d - $avg) ** 2;
            }
            $std = sqrt($variance / count($deltas));
            if ($std >= RiskTreatmentCalibrationConfig::LOW_VARIANCE_THRESHOLD) {
                $highVarianceRisks[] = (int) $riskId;
            }
        }

        if (count($highVarianceRisks) < RiskTreatmentCalibrationConfig::PATTERN_MIN_FREQUENCY) {
            return null;
        }

        return [
            'type' => 'high_variance_risks',
            'frequency' => count($highVarianceRisks),
            'severity' => 'medium',
            'impacted_controls' => [],
            'risk_ids' => array_slice($highVarianceRisks, 0, 10),
            'explanation' => 'Some risks show unstable outcome variance — modeling assumptions may need review.',
        ];
    }

    private static function severityFromFrequency(int $frequency): string
    {
        if ($frequency >= 10) {
            return 'high';
        }
        if ($frequency >= 5) {
            return 'medium';
        }

        return 'low';
    }
}
