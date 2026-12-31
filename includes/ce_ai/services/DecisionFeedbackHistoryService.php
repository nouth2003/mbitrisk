<?php

class DecisionFeedbackHistoryService
{
    private static $schemaChecked = false;

    /**
     * @param array<string, mixed> $feedback
     * @param array<string, mixed> $input
     */
    public static function record(int $riskId, array $feedback, array $input = []): int
    {
        if ($riskId <= 0) {
            return 0;
        }

        self::ensureSchema();
        if (!table_exists('ai_decision_feedback_history')) {
            return 0;
        }

        $summary = (array) ($feedback['decision_summary'] ?? []);
        $alignment = (array) ($feedback['alignment'] ?? []);
        $performance = (array) ($feedback['performance'] ?? []);
        $decision = (array) ($input['decision'] ?? []);

        $expected = isset($performance['expected_after_risk_score'])
            ? (float) $performance['expected_after_risk_score']
            : null;
        $actual = isset($performance['actual_after_risk_score']) && $performance['actual_after_risk_score'] !== null
            ? (float) $performance['actual_after_risk_score']
            : null;

        $deltaPct = null;
        if ($expected !== null && $actual !== null && $expected != 0.0) {
            $deltaPct = round((($actual - $expected) / abs($expected)) * 100.0, 2);
        }

        $db = db_open();
        $stmt = $db->prepare('
            INSERT INTO ai_decision_feedback_history (
                risk_id,
                decision_id,
                selected_action,
                target_control_id,
                matches_recommendation,
                matches_best_scenario,
                expected_after_score,
                actual_after_score,
                delta_pct,
                decision_quality_score,
                flags
            ) VALUES (
                :risk_id,
                :decision_id,
                :selected_action,
                :target_control_id,
                :matches_recommendation,
                :matches_best_scenario,
                :expected_after_score,
                :actual_after_score,
                :delta_pct,
                :decision_quality_score,
                :flags
            )
        ');

        $decisionId = isset($decision['decision_id']) ? (int) $decision['decision_id'] : null;
        if ($decisionId !== null && $decisionId <= 0) {
            $decisionId = null;
        }

        $stmt->bindValue(':risk_id', $riskId, PDO::PARAM_INT);
        $stmt->bindValue(':decision_id', $decisionId, $decisionId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':selected_action', (string) ($summary['selected_action'] ?? ''), PDO::PARAM_STR);
        $stmt->bindValue(':target_control_id', (int) ($summary['target_control_id'] ?? 0), PDO::PARAM_INT);
        $stmt->bindValue(':matches_recommendation', !empty($alignment['matches_recommendation']) ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':matches_best_scenario', !empty($alignment['matches_best_scenario']) ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':expected_after_score', $expected, $expected === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':actual_after_score', $actual, $actual === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':delta_pct', $deltaPct, $deltaPct === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':decision_quality_score', (float) ($feedback['decision_quality']['score'] ?? 0.0), PDO::PARAM_STR);
        $stmt->bindValue(':flags', json_encode((array) ($feedback['flags'] ?? [])), PDO::PARAM_STR);
        $stmt->execute();

        $id = (int) $db->lastInsertId();
        db_close($db);

        return $id;
    }

    /**
     * @return AIDecisionFeedbackHistory[]
     */
    public static function getRecent(int $limit = 500, ?int $riskId = null): array
    {
        self::ensureSchema();
        if (!table_exists('ai_decision_feedback_history')) {
            return [];
        }

        $limit = max(1, min(5000, $limit));
        $db = db_open();

        if ($riskId !== null && $riskId > 0) {
            $stmt = $db->prepare('
                SELECT *
                FROM ai_decision_feedback_history
                WHERE risk_id = :risk_id
                ORDER BY created_at DESC, id DESC
                LIMIT ' . (int) $limit . '
            ');
            $stmt->bindValue(':risk_id', $riskId, PDO::PARAM_INT);
        } else {
            $stmt = $db->prepare('
                SELECT *
                FROM ai_decision_feedback_history
                ORDER BY created_at DESC, id DESC
                LIMIT ' . (int) $limit . '
            ');
        }

        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        db_close($db);

        $items = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $items[] = AIDecisionFeedbackHistory::fromRow($row);
            }
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    public static function aggregateStats(?int $riskId = null, ?int $controlId = null, ?string $action = null): array
    {
        $rows = self::getRecent(2000, $riskId);
        $filtered = [];

        foreach ($rows as $row) {
            if ($controlId !== null && $controlId > 0 && $row->targetControlId !== $controlId) {
                continue;
            }
            if ($action !== null && $action !== '' && $row->selectedAction !== $action) {
                continue;
            }
            if ($row->actualAfterScore === null) {
                continue;
            }
            $filtered[] = $row;
        }

        $count = count($filtered);
        if ($count === 0) {
            return [
                'sample_count' => 0,
                'accuracy_rate' => 0.0,
                'alignment_rate' => 0.0,
                'avg_delta_pct' => 0.0,
                'delta_variance' => 0.0,
                'underperform_rate' => 0.0,
                'avg_quality_score' => 0.0,
            ];
        }

        $matchRec = 0;
        $matchBest = 0;
        $underperform = 0;
        $qualitySum = 0.0;
        $deltas = [];

        foreach ($filtered as $row) {
            if ($row->matchesRecommendation) {
                $matchRec++;
            }
            if ($row->matchesBestScenario) {
                $matchBest++;
            }
            if (!empty($row->flags['underperformed'])) {
                $underperform++;
            }
            $qualitySum += $row->decisionQualityScore;
            if ($row->deltaPct !== null) {
                $deltas[] = $row->deltaPct;
            }
        }

        $avgDelta = $deltas !== [] ? array_sum($deltas) / count($deltas) : 0.0;
        $variance = 0.0;
        if (count($deltas) > 1) {
            foreach ($deltas as $d) {
                $variance += ($d - $avgDelta) ** 2;
            }
            $variance = sqrt($variance / count($deltas));
        }

        return [
            'sample_count' => $count,
            'accuracy_rate' => round($matchRec / $count, 4),
            'alignment_rate' => round($matchBest / $count, 4),
            'avg_delta_pct' => round($avgDelta, 2),
            'delta_variance' => round($variance, 2),
            'underperform_rate' => round($underperform / $count, 4),
            'avg_quality_score' => round($qualitySum / $count, 2),
        ];
    }

    public static function ensureSchema(): void
    {
        if (self::$schemaChecked) {
            return;
        }

        self::$schemaChecked = true;

        if (!function_exists('table_exists') || table_exists('ai_decision_feedback_history')) {
            return;
        }

        $db = db_open();
        try {
            $db->exec('
                CREATE TABLE IF NOT EXISTS ai_decision_feedback_history (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    risk_id INT NOT NULL,
                    decision_id INT NULL,
                    selected_action VARCHAR(50) NOT NULL,
                    target_control_id INT NOT NULL DEFAULT 0,
                    matches_recommendation TINYINT(1) NOT NULL DEFAULT 0,
                    matches_best_scenario TINYINT(1) NOT NULL DEFAULT 0,
                    expected_after_score DECIMAL(12,2) NULL,
                    actual_after_score DECIMAL(12,2) NULL,
                    delta_pct DECIMAL(8,2) NULL,
                    decision_quality_score DECIMAL(5,2) NOT NULL DEFAULT 0,
                    flags JSON NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_risk (risk_id),
                    INDEX idx_created (created_at),
                    INDEX idx_control (target_control_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ');
        } finally {
            db_close($db);
        }
    }
}
