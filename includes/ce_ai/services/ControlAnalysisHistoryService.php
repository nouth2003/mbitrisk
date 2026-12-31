<?php

class ControlAnalysisHistoryService
{
    private static $schemaChecked = false;

    public static function save(int $controlId, array $analysis, array $metadata, array $governance = []): int
    {
        if (!ce_ai_control_history_enabled() || $controlId <= 0) {
            return 0;
        }

        self::ensureSchema();

        if (!table_exists('control_ai_analysis_history')) {
            return 0;
        }

        $inputSnapshot = is_array($metadata['input_snapshot'] ?? null)
            ? $metadata['input_snapshot']
            : self::buildInputSnapshotFromControlId($controlId);

        $inputHash = (string) ($metadata['input_hash'] ?? self::generateInputHash($inputSnapshot));

        $confidenceScore = self::resolveConfidenceScore($analysis, $metadata);
        $analysisStatus = (string) ($governance['analysis_status'] ?? 'success');
        $correctionApplied = !empty($governance['correction_applied']);
        $coverageSnapshot = is_array($governance['coverage_snapshot'] ?? null)
            ? $governance['coverage_snapshot']
            : (is_array($analysis['coverage_candidates'] ?? null) ? $analysis['coverage_candidates'] : null);

        $rawResponse = null;
        if (ce_ai_raw_analysis_storage_enabled() && isset($governance['raw_response'])) {
            $rawResponse = (string) $governance['raw_response'];
        }

        $errorMessage = isset($governance['error_message'])
            ? (string) $governance['error_message']
            : null;

        $processingTimeMs = isset($governance['processing_time_ms'])
            ? (int) $governance['processing_time_ms']
            : null;

        $resultPayload = $analysis !== [] ? $analysis : ['analysis_status' => $analysisStatus];

        $db = db_open();
        $stmt = $db->prepare('
            INSERT INTO control_ai_analysis_history (
                control_id,
                provider,
                model,
                analysis_version,
                prompt_version,
                input_hash,
                input_snapshot,
                analysis_result,
                ce_score,
                risk_reduction,
                confidence_score,
                source,
                created_by,
                analysis_status,
                raw_response,
                error_message,
                correction_applied,
                coverage_snapshot,
                processing_time_ms
            ) VALUES (
                :control_id,
                :provider,
                :model,
                :analysis_version,
                :prompt_version,
                :input_hash,
                :input_snapshot,
                :analysis_result,
                :ce_score,
                :risk_reduction,
                :confidence_score,
                :source,
                :created_by,
                :analysis_status,
                :raw_response,
                :error_message,
                :correction_applied,
                :coverage_snapshot,
                :processing_time_ms
            )
        ');

        $createdBy = (int) ($_SESSION['uid'] ?? 0);

        $stmt->bindValue(':control_id', $controlId, PDO::PARAM_INT);
        $stmt->bindValue(':provider', $metadata['provider'] ?? $analysis['provider'] ?? null);
        $stmt->bindValue(':model', $metadata['model'] ?? $analysis['model'] ?? null);
        $stmt->bindValue(':analysis_version', $metadata['analysis_version'] ?? $analysis['analysis_version'] ?? null);
        $stmt->bindValue(':prompt_version', $metadata['prompt_version'] ?? $analysis['prompt_version'] ?? null);
        $stmt->bindValue(':input_hash', $inputHash, PDO::PARAM_STR);
        $stmt->bindValue(':input_snapshot', json_encode($inputSnapshot), PDO::PARAM_STR);
        $stmt->bindValue(':analysis_result', json_encode($resultPayload), PDO::PARAM_STR);
        $stmt->bindValue(':ce_score', self::nullableDecimal($analysis['ce_score'] ?? null));
        $stmt->bindValue(':risk_reduction', self::nullableDecimal($analysis['risk_reduction'] ?? null));
        $stmt->bindValue(':confidence_score', $confidenceScore, $confidenceScore === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':source', (string) ($metadata['source'] ?? 'ai'), PDO::PARAM_STR);
        $stmt->bindValue(':created_by', $createdBy > 0 ? $createdBy : null, $createdBy > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':analysis_status', $analysisStatus, PDO::PARAM_STR);
        $stmt->bindValue(':raw_response', $rawResponse, $rawResponse === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':error_message', $errorMessage, $errorMessage === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':correction_applied', $correctionApplied ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':coverage_snapshot', $coverageSnapshot === null ? null : json_encode($coverageSnapshot), $coverageSnapshot === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':processing_time_ms', $processingTimeMs, $processingTimeMs === null ? PDO::PARAM_NULL : PDO::PARAM_INT);

        $stmt->execute();
        $id = (int) $db->lastInsertId();
        db_close($db);

        return $id;
    }

    /**
     * Persist a failed analysis attempt without suppressing the original error.
     */
    public static function saveFailure(int $controlId, array $metadata, array $governance): int
    {
        try {
            return self::save($controlId, [], $metadata, array_merge($governance, [
                'analysis_status' => 'failed',
            ]));
        } catch (Throwable $e) {
            write_debug_log('ControlAnalysisHistoryService::saveFailure failed: ' . $e->getMessage());

            return 0;
        }
    }

    public static function getForControl(int $controlId, int $limit = 20): array
    {
        if ($controlId <= 0 || !table_exists('control_ai_analysis_history')) {
            return [];
        }

        self::ensureSchema();

        $limit = max(1, min(100, $limit));

        $db = db_open();
        $stmt = $db->prepare('
            SELECT *
            FROM control_ai_analysis_history
            WHERE control_id = :control_id
            ORDER BY created_at DESC, id DESC
            LIMIT ' . (int) $limit . '
        ');
        $stmt->bindValue(':control_id', $controlId, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);

        return self::hydrateRows($rows);
    }

    public static function findLatest(int $controlId): ?ControlAIAnalysisHistory
    {
        $rows = self::getForControl($controlId, 1);

        return $rows[0] ?? null;
    }

    public static function findById(int $historyId, int $controlId = 0): ?ControlAIAnalysisHistory
    {
        if ($historyId <= 0 || !table_exists('control_ai_analysis_history')) {
            return null;
        }

        self::ensureSchema();

        $db = db_open();
        $sql = 'SELECT * FROM control_ai_analysis_history WHERE id = :id';
        if ($controlId > 0) {
            $sql .= ' AND control_id = :control_id';
        }
        $sql .= ' LIMIT 1';

        $stmt = $db->prepare($sql);
        $stmt->bindValue(':id', $historyId, PDO::PARAM_INT);
        if ($controlId > 0) {
            $stmt->bindValue(':control_id', $controlId, PDO::PARAM_INT);
        }
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);

        if (!$row) {
            return null;
        }

        $items = self::hydrateRows([$row]);

        return $items[0] ?? null;
    }

    public static function compare(int $controlId, int $historyIdA, int $historyIdB): array
    {
        $a = self::findById($historyIdA, $controlId);
        $b = self::findById($historyIdB, $controlId);

        if ($a === null || $b === null) {
            throw new RuntimeException('One or both history records were not found for this control');
        }

        $legacy = [
            'ce_change' => [
                'before' => $a->ceScore,
                'after' => $b->ceScore,
                'delta' => ($a->ceScore !== null && $b->ceScore !== null) ? round($b->ceScore - $a->ceScore, 4) : null,
            ],
            'risk_reduction_change' => [
                'before' => $a->riskReduction,
                'after' => $b->riskReduction,
                'delta' => ($a->riskReduction !== null && $b->riskReduction !== null) ? round($b->riskReduction - $a->riskReduction, 2) : null,
            ],
            'model_changed' => ($a->model ?? '') !== ($b->model ?? ''),
            'prompt_changed' => ($a->promptVersion ?? '') !== ($b->promptVersion ?? ''),
        ];

        if (!ce_ai_analysis_diff_enabled()) {
            return $legacy;
        }

        $oldAnalysis = self::historyToDiffPayload($a);
        $newAnalysis = self::historyToDiffPayload($b);
        $diff = ControlAnalysisDiffService::compare($oldAnalysis, $newAnalysis);

        return array_merge($legacy, [
            'metrics' => [
                'ce_change' => $diff['ce_change'],
                'risk_reduction_change' => $diff['risk_reduction_change'],
            ],
            'coverage_diff' => $diff['coverage_changes'],
            'governance' => [
                'model_changed' => $legacy['model_changed'],
                'prompt_changed' => $legacy['prompt_changed'],
                'correction_changed' => $diff['correction_changed'],
                'analysis_status_before' => $a->analysisStatus,
                'analysis_status_after' => $b->analysisStatus,
            ],
        ]);
    }

    /**
     * @param array<string, mixed>|Control $input
     */
    public static function generateInputHash($input): string
    {
        if ($input instanceof Control) {
            $normalized = self::buildInputSnapshot($input);
        } else {
            $normalized = self::normalizeInputSnapshot((array) $input);
        }

        return hash('sha256', json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function buildInputSnapshot(Control $control): array
    {
        return self::normalizeInputSnapshot([
            'control_id' => $control->id,
            'control_name' => $control->name,
            'control_description' => $control->description,
            'existing_metadata' => $control->metadata,
        ]);
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private static function normalizeInputSnapshot(array $snapshot): array
    {
        ksort($snapshot);

        return [
            'control_id' => (int) ($snapshot['control_id'] ?? 0),
            'control_name' => (string) ($snapshot['control_name'] ?? ''),
            'control_description' => $snapshot['control_description'] ?? null,
            'existing_metadata' => $snapshot['existing_metadata'] ?? null,
        ];
    }

    private static function buildInputSnapshotFromControlId(int $controlId): array
    {
        $control = ControlIntelligenceService::getControl($controlId);
        if ($control instanceof Control) {
            return self::buildInputSnapshot($control);
        }

        return self::normalizeInputSnapshot([
            'control_id' => $controlId,
            'control_name' => 'Control ' . $controlId,
            'control_description' => null,
            'existing_metadata' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function historyToDiffPayload(ControlAIAnalysisHistory $history): array
    {
        $payload = $history->analysisResult;
        if ($history->coverageSnapshot !== null) {
            $payload['coverage_snapshot'] = $history->coverageSnapshot;
        }
        $payload['correction_applied'] = $history->correctionApplied;
        if ($history->ceScore !== null) {
            $payload['ce_score'] = $history->ceScore;
        }
        if ($history->riskReduction !== null) {
            $payload['risk_reduction'] = $history->riskReduction;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $analysis
     * @param array<string, mixed> $metadata
     */
    private static function resolveConfidenceScore(array $analysis, array $metadata): ?float
    {
        if (isset($metadata['confidence_score'])) {
            return (float) $metadata['confidence_score'];
        }

        $scores = [];
        foreach ((array) ($analysis['coverage_candidates'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['confidence_score'])) {
                $scores[] = (float) $item['confidence_score'];
            }
        }

        if ($scores === []) {
            return $analysis === [] ? null : ce_ai_coverage_confidence_for_source('ai');
        }

        return round(array_sum($scores) / count($scores), 2);
    }

    private static function nullableDecimal($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (float) $value;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, ControlAIAnalysisHistory>
     */
    private static function hydrateRows(array $rows): array
    {
        $out = [];

        foreach ($rows as $row) {
            $item = new ControlAIAnalysisHistory();
            $item->id = (int) ($row['id'] ?? 0);
            $item->controlId = (int) ($row['control_id'] ?? 0);
            $item->provider = $row['provider'] ?? null;
            $item->model = $row['model'] ?? null;
            $item->analysisVersion = $row['analysis_version'] ?? null;
            $item->promptVersion = $row['prompt_version'] ?? null;
            $item->inputHash = $row['input_hash'] ?? null;
            $item->inputSnapshot = self::decodeJson($row['input_snapshot'] ?? null);
            $item->analysisResult = self::decodeJson($row['analysis_result'] ?? null) ?? [];
            $item->ceScore = isset($row['ce_score']) ? (float) $row['ce_score'] : null;
            $item->riskReduction = isset($row['risk_reduction']) ? (float) $row['risk_reduction'] : null;
            $item->confidenceScore = isset($row['confidence_score']) ? (float) $row['confidence_score'] : null;
            $item->analysisStatus = (string) ($row['analysis_status'] ?? 'success');
            $item->rawResponse = $row['raw_response'] ?? null;
            $item->errorMessage = $row['error_message'] ?? null;
            $item->correctionApplied = !empty($row['correction_applied']);
            $item->coverageSnapshot = self::decodeJson($row['coverage_snapshot'] ?? null);
            $item->processingTimeMs = isset($row['processing_time_ms']) ? (int) $row['processing_time_ms'] : null;
            $item->createdBy = isset($row['created_by']) ? (int) $row['created_by'] : null;
            $item->createdAt = $row['created_at'] ?? null;
            $out[] = $item;
        }

        return $out;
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

    public static function ensureSchema(): void
    {
        if (self::$schemaChecked) {
            self::ensureGovernanceColumns();

            return;
        }

        self::$schemaChecked = true;

        if (function_exists('table_exists') && table_exists('control_ai_analysis_history')) {
            self::ensureGovernanceColumns();

            return;
        }

        $db = db_open();
        try {
            $db->exec('
                CREATE TABLE IF NOT EXISTS control_ai_analysis_history (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    control_id INT NOT NULL,
                    provider VARCHAR(50) NULL,
                    model VARCHAR(100) NULL,
                    analysis_version VARCHAR(50) NULL,
                    prompt_version VARCHAR(100) NULL,
                    input_hash VARCHAR(128) NULL,
                    input_snapshot JSON NULL,
                    analysis_result JSON NOT NULL,
                    ce_score DECIMAL(5,4) NULL,
                    risk_reduction DECIMAL(5,2) NULL,
                    confidence_score DECIMAL(5,2) NULL,
                    source VARCHAR(50) DEFAULT "ai",
                    created_by INT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    analysis_status VARCHAR(30) DEFAULT "success",
                    raw_response LONGTEXT NULL,
                    error_message TEXT NULL,
                    correction_applied BOOLEAN DEFAULT FALSE,
                    coverage_snapshot JSON NULL,
                    processing_time_ms INT NULL,
                    INDEX idx_control (control_id),
                    INDEX idx_created (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ');
        } catch (Throwable $e) {
            write_debug_log('ControlAnalysisHistoryService schema ensure failed: ' . $e->getMessage());
        }
        db_close($db);
    }

    private static function ensureGovernanceColumns(): void
    {
        if (!function_exists('field_exists_in_table') || !table_exists('control_ai_analysis_history')) {
            return;
        }

        $db = db_open();
        $columns = [
            'analysis_status' => 'ALTER TABLE control_ai_analysis_history ADD COLUMN analysis_status VARCHAR(30) DEFAULT "success"',
            'raw_response' => 'ALTER TABLE control_ai_analysis_history ADD COLUMN raw_response LONGTEXT NULL',
            'error_message' => 'ALTER TABLE control_ai_analysis_history ADD COLUMN error_message TEXT NULL',
            'correction_applied' => 'ALTER TABLE control_ai_analysis_history ADD COLUMN correction_applied BOOLEAN DEFAULT FALSE',
            'coverage_snapshot' => 'ALTER TABLE control_ai_analysis_history ADD COLUMN coverage_snapshot JSON NULL',
            'processing_time_ms' => 'ALTER TABLE control_ai_analysis_history ADD COLUMN processing_time_ms INT NULL',
        ];

        try {
            foreach ($columns as $field => $sql) {
                if (!field_exists_in_table($field, 'control_ai_analysis_history')) {
                    $db->exec($sql);
                }
            }
        } catch (Throwable $e) {
            write_debug_log('ControlAnalysisHistoryService governance columns ensure failed: ' . $e->getMessage());
        }
        db_close($db);
    }
}
