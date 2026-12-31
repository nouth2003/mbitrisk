<?php

class DecisionLogService
{
    private static $schemaChecked = false;

    public static function log(AIDecisionEvent $event): int
    {
        if (!ce_ai_decision_logging_enabled()) {
            return 0;
        }

        self::ensureSchema();

        if (!table_exists('decision_log')) {
            return 0;
        }

        $db = db_open();

        $stmt = $db->prepare('
            INSERT INTO decision_log (
                entity_type,
                entity_id,
                decision_type,
                before_state,
                after_state,
                ai_recommendation,
                user_action,
                user_id,
                provider,
                model,
                metadata
            ) VALUES (
                :entity_type,
                :entity_id,
                :decision_type,
                :before_state,
                :after_state,
                :ai_recommendation,
                :user_action,
                :user_id,
                :provider,
                :model,
                :metadata
            )
        ');

        $stmt->bindValue(':entity_type', $event->entityType, PDO::PARAM_STR);
        $stmt->bindValue(':entity_id', $event->entityId, $event->entityId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':decision_type', $event->decisionType, PDO::PARAM_STR);
        $stmt->bindValue(':before_state', self::encodeJson($event->beforeState), $event->beforeState === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':after_state', self::encodeJson($event->afterState), $event->afterState === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':ai_recommendation', $event->aiRecommendation, $event->aiRecommendation === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':user_action', $event->userAction, $event->userAction === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':user_id', $event->userId, $event->userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':provider', $event->provider, $event->provider === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':model', $event->model, $event->model === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':metadata', self::encodeJson($event->metadata), $event->metadata === null ? PDO::PARAM_NULL : PDO::PARAM_STR);

        $stmt->execute();

        $id = (int) $db->lastInsertId();
        db_close($db);

        return $id;
    }

    public static function getForEntity(string $entityType, int $entityId): array
    {
        if (!table_exists('decision_log')) {
            return [];
        }

        $db = db_open();
        $stmt = $db->prepare('
            SELECT *
            FROM decision_log
            WHERE entity_type = :entity_type
              AND entity_id = :entity_id
            ORDER BY created_at DESC, id DESC
        ');
        $stmt->bindValue(':entity_type', $entityType, PDO::PARAM_STR);
        $stmt->bindValue(':entity_id', $entityId, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);

        return self::hydrateRows($rows);
    }

    public static function getRecent(int $limit = 50): array
    {
        if (!table_exists('decision_log')) {
            return [];
        }

        $limit = max(1, min(500, $limit));

        $db = db_open();
        $stmt = $db->prepare('
            SELECT *
            FROM decision_log
            ORDER BY created_at DESC, id DESC
            LIMIT ' . (int) $limit . '
        ');
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);

        return self::hydrateRows($rows);
    }

    public static function findById(int $id): ?array
    {
        if ($id <= 0 || !table_exists('decision_log')) {
            return null;
        }

        $db = db_open();
        $stmt = $db->prepare('SELECT * FROM decision_log WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);

        if (!$row) {
            return null;
        }

        $rows = self::hydrateRows([$row]);

        return $rows[0] ?? null;
    }

    public static function logControlAiAnalyzed(int $controlId, string $provider, string $model, array $metadata = []): int
    {
        if ($controlId <= 0) {
            return 0;
        }

        $event = new AIDecisionEvent();
        $event->entityType = 'control';
        $event->entityId = $controlId;
        $event->decisionType = 'control_ai_analyzed';
        $event->provider = $provider;
        $event->model = $model;
        $event->userId = (int) ($_SESSION['uid'] ?? 0) ?: null;
        $event->metadata = array_merge([
            'control_id' => $controlId,
            'provider' => $provider,
            'model' => $model,
            'analysis_version' => AIControlAnalysisConfig::ANALYSIS_VERSION,
            'prompt_version' => AIControlAnalysisConfig::PROMPT_VERSION,
            'coverage_count' => 0,
            'input_hash' => null,
            'analysis_history_id' => null,
            'analysis_status' => 'success',
            'processing_time_ms' => null,
            'correction_applied' => false,
        ], $metadata);

        return self::log($event);
    }

    public static function logControlParetoGenerated(int $riskId, int $candidateCount, int $paretoCount): int
    {
        if ($riskId <= 0) {
            return 0;
        }

        $event = new AIDecisionEvent();
        $event->entityType = 'risk';
        $event->entityId = $riskId;
        $event->decisionType = 'control_pareto_generated';
        $event->userId = (int) ($_SESSION['uid'] ?? 0) ?: null;
        $event->metadata = [
            'risk_id' => $riskId,
            'candidate_count' => $candidateCount,
            'pareto_count' => $paretoCount,
        ];

        return self::log($event);
    }

    /**
     * @param int[] $riskIds
     */
    public static function logControlPortfolioOptimizationGenerated(
        array $riskIds,
        int $candidateCount,
        int $selectedCount,
        float $budget
    ): int {
        $riskIds = array_values(array_unique(array_filter(array_map('intval', $riskIds))));
        if ($riskIds === []) {
            return 0;
        }

        $event = new AIDecisionEvent();
        $event->entityType = 'risk_portfolio';
        $event->entityId = null;
        $event->decisionType = 'control_portfolio_optimization_generated';
        $event->userId = (int) ($_SESSION['uid'] ?? 0) ?: null;
        $event->metadata = [
            'risk_count' => count($riskIds),
            'risk_ids' => $riskIds,
            'candidate_controls' => $candidateCount,
            'selected_controls' => $selectedCount,
            'budget' => $budget,
        ];

        return self::log($event);
    }

    public static function logControlCrossRiskOptimizationGenerated(
        int $controlCount,
        int $riskScope,
        int $topK
    ): int {
        $event = new AIDecisionEvent();
        $event->entityType = 'risk_portfolio';
        $event->entityId = null;
        $event->decisionType = 'control_cross_risk_optimization_generated';
        $event->userId = (int) ($_SESSION['uid'] ?? 0) ?: null;
        $event->metadata = [
            'control_count' => $controlCount,
            'risk_scope' => $riskScope,
            'top_k' => $topK,
        ];

        return self::log($event);
    }

    public static function logRiskTreatmentRecommended(
        int $riskId,
        string $action,
        float $confidence,
        string $provider,
        string $model,
        array $metadata = []
    ): int {
        if ($riskId <= 0) {
            return 0;
        }

        $event = new AIDecisionEvent();
        $event->entityType = 'risk';
        $event->entityId = $riskId;
        $event->decisionType = 'risk_treatment_recommended';
        $event->provider = $provider;
        $event->model = $model;
        $event->userId = (int) ($_SESSION['uid'] ?? 0) ?: null;
        $event->metadata = array_merge([
            'risk_id' => $riskId,
            'action' => $action,
            'confidence' => $confidence,
            'provider' => $provider,
        ], $metadata);

        return self::log($event);
    }

    public static function logRiskTreatmentSimulated(
        int $riskId,
        string $scenario,
        float $confidence,
        array $metadata = []
    ): int {
        if ($riskId <= 0) {
            return 0;
        }

        $event = new AIDecisionEvent();
        $event->entityType = 'risk';
        $event->entityId = $riskId;
        $event->decisionType = 'risk_treatment_simulated';
        $event->userId = (int) ($_SESSION['uid'] ?? 0) ?: null;
        $event->beforeState = isset($metadata['before_risk_score'])
            ? ['risk_score' => $metadata['before_risk_score']]
            : null;
        $event->afterState = isset($metadata['after_risk_score'])
            ? ['risk_score' => $metadata['after_risk_score']]
            : null;
        $event->metadata = array_merge([
            'risk_id' => $riskId,
            'scenario' => $scenario,
            'confidence' => $confidence,
        ], $metadata);

        return self::log($event);
    }

    public static function logRiskTreatmentCompared(
        int $riskId,
        int $scenarioCount,
        float $baselineRiskScore,
        array $ranking,
        array $metadata = []
    ): int {
        if ($riskId <= 0) {
            return 0;
        }

        $event = new AIDecisionEvent();
        $event->entityType = 'risk';
        $event->entityId = $riskId;
        $event->decisionType = 'risk_treatment_compared';
        $event->userId = (int) ($_SESSION['uid'] ?? 0) ?: null;
        $event->beforeState = ['risk_score' => $baselineRiskScore];
        $event->metadata = array_merge([
            'risk_id' => $riskId,
            'scenario_count' => $scenarioCount,
            'ranking' => $ranking,
        ], $metadata);

        return self::log($event);
    }

    public static function logRiskTreatmentDashboard(
        int $riskId,
        array $flags,
        array $metadata = []
    ): int {
        if ($riskId <= 0) {
            return 0;
        }

        $event = new AIDecisionEvent();
        $event->entityType = 'risk';
        $event->entityId = $riskId;
        $event->decisionType = 'risk_treatment_dashboard_generated';
        $event->userId = (int) ($_SESSION['uid'] ?? 0) ?: null;
        $event->metadata = array_merge([
            'risk_id' => $riskId,
            'flags' => $flags,
        ], $metadata);

        return self::log($event);
    }

    public static function logRiskTreatmentDecisionFeedback(
        int $riskId,
        string $selectedAction,
        float $qualityScore,
        array $metadata = []
    ): int {
        if ($riskId <= 0) {
            return 0;
        }

        $event = new AIDecisionEvent();
        $event->entityType = 'risk';
        $event->entityId = $riskId;
        $event->decisionType = 'risk_treatment_decision_feedback';
        $event->userAction = $selectedAction !== '' ? $selectedAction : null;
        $event->userId = (int) ($_SESSION['uid'] ?? 0) ?: null;
        $event->metadata = array_merge([
            'risk_id' => $riskId,
            'selected_action' => $selectedAction,
            'decision_quality_score' => $qualityScore,
        ], $metadata);

        return self::log($event);
    }

    private static function ensureSchema(): void
    {
        if (self::$schemaChecked) {
            return;
        }

        self::$schemaChecked = true;

        if (!function_exists('table_exists') || table_exists('decision_log')) {
            return;
        }

        $db = db_open();
        try {
            $db->exec('
                CREATE TABLE IF NOT EXISTS decision_log (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    entity_type VARCHAR(50) NOT NULL,
                    entity_id INT NULL,
                    decision_type VARCHAR(50) NOT NULL,
                    before_state JSON NULL,
                    after_state JSON NULL,
                    ai_recommendation TEXT NULL,
                    user_action VARCHAR(50) NULL,
                    user_id INT NULL,
                    provider VARCHAR(50) NULL,
                    model VARCHAR(100) NULL,
                    metadata JSON NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_entity(entity_type, entity_id),
                    INDEX idx_created(created_at),
                    INDEX idx_decision_type(decision_type)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ');
        } catch (Throwable $e) {
            write_debug_log('DecisionLogService schema ensure failed: ' . $e->getMessage());
        }
        db_close($db);
    }

  /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function hydrateRows(array $rows): array
    {
        $out = [];

        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) ($row['id'] ?? 0),
                'entity_type' => (string) ($row['entity_type'] ?? ''),
                'entity_id' => isset($row['entity_id']) ? (int) $row['entity_id'] : null,
                'decision_type' => (string) ($row['decision_type'] ?? ''),
                'before_state' => self::decodeJson($row['before_state'] ?? null),
                'after_state' => self::decodeJson($row['after_state'] ?? null),
                'ai_recommendation' => $row['ai_recommendation'] ?? null,
                'user_action' => $row['user_action'] ?? null,
                'user_id' => isset($row['user_id']) ? (int) $row['user_id'] : null,
                'provider' => $row['provider'] ?? null,
                'model' => $row['model'] ?? null,
                'metadata' => self::decodeJson($row['metadata'] ?? null),
                'created_at' => $row['created_at'] ?? null,
            ];
        }

        return $out;
    }

    private static function encodeJson(?array $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return json_encode($value);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decodeJson($value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_array($value)) {
            return $value;
        }

        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : null;
    }
}
