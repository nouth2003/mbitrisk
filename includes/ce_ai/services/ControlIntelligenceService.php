<?php

class ControlIntelligenceService
{
    private const ENTITY_TYPE_CONTROL = 'control';

    private static $schemaChecked = false;

    public static function getControl(int $controlId): ?Control
    {
        if ($controlId <= 0) {
            return null;
        }

        self::ensureSchema();

        $row = null;

        if (function_exists('get_framework_control')) {
            require_once realpath(__DIR__ . '/../../governance.php');
            $row = get_framework_control($controlId);
        }

        if (!is_array($row) || $row === []) {
            $db = db_open();
            $stmt = $db->prepare('
                SELECT *
                FROM framework_controls
                WHERE id = :id AND deleted = 0
                LIMIT 1
            ');
            $stmt->bindValue(':id', $controlId, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            db_close($db);
        }

        if (!is_array($row) || $row === []) {
            $metricsOnly = self::getMetricsRow($controlId);
            if ($metricsOnly === null) {
                return null;
            }

            $control = new Control();
            $control->id = $controlId;
            $control->name = 'Control ' . $controlId;
            self::applyMetricsToControl($control, $metricsOnly);

            return $control;
        }

        $control = new Control();
        $control->id = $controlId;
        $control->name = trim((string) ($row['short_name'] ?? $row['long_name'] ?? ''));
        if ($control->name === '') {
            $control->name = 'Control ' . $controlId;
        }
        $control->description = self::nullableString($row['long_name'] ?? $row['supplemental_guidance'] ?? null);
        $control->owner = self::nullableString($row['control_owner_name'] ?? $row['control_owner'] ?? null);
        $control->category = self::nullableString($row['control_class_name'] ?? $row['control_class'] ?? null);

        $control->deScore = self::readFractionFromRow($row, ['de_l', 'de_i', 'ce_design_percent', 'design_effectiveness']);
        $control->oceScore = self::readFractionFromRow($row, ['oce_l', 'oce_i', 'operating_effectiveness']);
        $control->ceScore = self::readFractionFromRow($row, ['ce_l', 'ce_i']);

        $metrics = self::getMetricsRow($controlId);
        if (is_array($metrics)) {
            self::applyMetricsToControl($control, $metrics);
        }

        return $control;
    }

    /**
     * @param array<string, mixed> $metrics
     */
    private static function applyMetricsToControl(Control $control, array $metrics): void
    {
        if ($metrics['de_score'] !== null) {
            $control->deScore = (float) $metrics['de_score'];
        }
        if ($metrics['oce_score'] !== null) {
            $control->oceScore = (float) $metrics['oce_score'];
        }
        if ($metrics['ce_score'] !== null) {
            $control->ceScore = (float) $metrics['ce_score'];
        }
        if ($metrics['cost'] !== null) {
            $control->estimatedCost = (float) $metrics['cost'];
        }
        if ($metrics['risk_reduction'] !== null) {
            $control->riskReductionScore = (float) $metrics['risk_reduction'];
        }
        if (!empty($metrics['metadata']) && is_array($metrics['metadata'])) {
            $control->metadata = $metrics['metadata'];
        }
    }

    public static function saveMetrics(int $controlId, array $metrics): bool
    {
        if ($controlId <= 0) {
            return false;
        }

        self::ensureSchema();

        if (!table_exists('control_optimization_metrics')) {
            return false;
        }

        $source = in_array(($metrics['source'] ?? 'manual'), ['manual', 'ai', 'imported'], true)
            ? $metrics['source']
            : 'manual';

        $db = db_open();
        $stmt = $db->prepare('
            INSERT INTO control_optimization_metrics (
                entity_type,
                entity_id,
                cost,
                risk_reduction,
                ce_score,
                de_score,
                oce_score,
                source,
                metadata
            ) VALUES (
                :entity_type,
                :entity_id,
                :cost,
                :risk_reduction,
                :ce_score,
                :de_score,
                :oce_score,
                :source,
                :metadata
            )
            ON DUPLICATE KEY UPDATE
                cost = VALUES(cost),
                risk_reduction = VALUES(risk_reduction),
                ce_score = VALUES(ce_score),
                de_score = VALUES(de_score),
                oce_score = VALUES(oce_score),
                source = VALUES(source),
                metadata = VALUES(metadata),
                updated_at = CURRENT_TIMESTAMP
        ');

        $stmt->bindValue(':entity_type', self::ENTITY_TYPE_CONTROL, PDO::PARAM_STR);
        $stmt->bindValue(':entity_id', $controlId, PDO::PARAM_INT);
        $stmt->bindValue(':cost', self::nullableDecimal($metrics['cost'] ?? $metrics['estimated_cost'] ?? null));
        $stmt->bindValue(':risk_reduction', self::nullableDecimal($metrics['risk_reduction'] ?? $metrics['risk_reduction_score'] ?? null));
        $stmt->bindValue(':ce_score', self::nullableDecimal($metrics['ce_score'] ?? null));
        $stmt->bindValue(':de_score', self::nullableDecimal($metrics['de_score'] ?? null));
        $stmt->bindValue(':oce_score', self::nullableDecimal($metrics['oce_score'] ?? null));
        $stmt->bindValue(':source', $source, PDO::PARAM_STR);

        $metadata = $metrics['metadata'] ?? null;
        $metadataJson = is_array($metadata) ? json_encode($metadata) : null;
        $stmt->bindValue(':metadata', $metadataJson, $metadataJson === null ? PDO::PARAM_NULL : PDO::PARAM_STR);

        $ok = $stmt->execute();
        db_close($db);

        return (bool) $ok;
    }

    public static function getRiskControls(int $riskId): array
    {
        if ($riskId <= 0 || !table_exists('control_risk_coverage')) {
            return [];
        }

        self::ensureSchema();

        $db = db_open();
        $stmt = $db->prepare('
            SELECT crc.*, fc.short_name, fc.long_name
            FROM control_risk_coverage crc
            LEFT JOIN framework_controls fc ON fc.id = crc.control_id AND fc.deleted = 0
            WHERE crc.risk_id = :risk_id
            ORDER BY crc.id DESC
        ');
        $stmt->bindValue(':risk_id', $riskId, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);

        $out = [];
        foreach ($rows as $row) {
            $coverage = new ControlCoverage();
            $coverage->controlId = (int) ($row['control_id'] ?? 0);
            $coverage->riskId = (int) ($row['risk_id'] ?? 0);
            $coverage->effectiveness = isset($row['effectiveness']) ? (float) $row['effectiveness'] : null;
            $coverage->coverageType = (string) ($row['coverage_type'] ?? 'primary');
            $coverage->source = (string) ($row['source'] ?? 'manual');
            $coverage->confidenceScore = isset($row['confidence_score']) ? (float) $row['confidence_score'] : null;

            $control = self::getControl($coverage->controlId);
            $out[] = [
                'coverage' => $coverage,
                'control' => $control,
                'control_name' => $row['short_name'] ?? $row['long_name'] ?? null,
            ];
        }

        return $out;
    }

    public static function linkControlToRisk(int $controlId, int $riskId, array $coverage): bool
    {
        if ($controlId <= 0 || $riskId <= 0) {
            return false;
        }

        self::ensureSchema();

        if (!table_exists('control_risk_coverage')) {
            return false;
        }

        $coverageType = (string) ($coverage['coverage_type'] ?? $coverage['coverageType'] ?? 'primary');
        if (!in_array($coverageType, ['primary', 'secondary', 'compensating'], true)) {
            $coverageType = 'primary';
        }

        $source = (string) ($coverage['source'] ?? 'manual');
        if (!in_array($source, ['manual', 'ai', 'inferred', 'imported'], true)) {
            $source = 'manual';
        }

        $effectiveness = isset($coverage['effectiveness']) ? (float) $coverage['effectiveness'] : null;

        $confidenceScore = null;
        if (isset($coverage['confidence_score'])) {
            $confidenceScore = (float) $coverage['confidence_score'];
        } elseif (isset($coverage['confidenceScore'])) {
            $confidenceScore = (float) $coverage['confidenceScore'];
        } else {
            $confidenceScore = ce_ai_coverage_confidence_for_source($source);
        }

        $hasConfidenceColumn = function_exists('field_exists_in_table')
            && field_exists_in_table('confidence_score', 'control_risk_coverage');

        $db = db_open();

        if ($hasConfidenceColumn) {
            $stmt = $db->prepare('
                INSERT INTO control_risk_coverage (
                    control_id,
                    risk_id,
                    effectiveness,
                    coverage_type,
                    source,
                    confidence_score
                ) VALUES (
                    :control_id,
                    :risk_id,
                    :effectiveness,
                    :coverage_type,
                    :source,
                    :confidence_score
                )
                ON DUPLICATE KEY UPDATE
                    effectiveness = VALUES(effectiveness),
                    coverage_type = VALUES(coverage_type),
                    source = VALUES(source),
                    confidence_score = VALUES(confidence_score)
            ');
            $stmt->bindValue(':confidence_score', $confidenceScore, $confidenceScore === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        } else {
            $stmt = $db->prepare('
                INSERT INTO control_risk_coverage (
                    control_id,
                    risk_id,
                    effectiveness,
                    coverage_type,
                    source
                ) VALUES (
                    :control_id,
                    :risk_id,
                    :effectiveness,
                    :coverage_type,
                    :source
                )
                ON DUPLICATE KEY UPDATE
                    effectiveness = VALUES(effectiveness),
                    coverage_type = VALUES(coverage_type),
                    source = VALUES(source)
            ');
        }

        $stmt->bindValue(':control_id', $controlId, PDO::PARAM_INT);
        $stmt->bindValue(':risk_id', $riskId, PDO::PARAM_INT);
        $stmt->bindValue(':effectiveness', $effectiveness, $effectiveness === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':coverage_type', $coverageType, PDO::PARAM_STR);
        $stmt->bindValue(':source', $source, PDO::PARAM_STR);

        $ok = $stmt->execute();
        db_close($db);

        return (bool) $ok;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function getMetricsRow(int $controlId): ?array
    {
        if (!table_exists('control_optimization_metrics')) {
            return null;
        }

        $db = db_open();
        $stmt = $db->prepare('
            SELECT *
            FROM control_optimization_metrics
            WHERE entity_type = :entity_type AND entity_id = :entity_id
            LIMIT 1
        ');
        $stmt->bindValue(':entity_type', self::ENTITY_TYPE_CONTROL, PDO::PARAM_STR);
        $stmt->bindValue(':entity_id', $controlId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);

        if (!$row) {
            return null;
        }

        $metadata = null;
        if (!empty($row['metadata'])) {
            $decoded = json_decode((string) $row['metadata'], true);
            if (is_array($decoded)) {
                $metadata = $decoded;
            }
        }

        return [
            'cost' => $row['cost'] !== null ? (float) $row['cost'] : null,
            'risk_reduction' => $row['risk_reduction'] !== null ? (float) $row['risk_reduction'] : null,
            'ce_score' => $row['ce_score'] !== null ? (float) $row['ce_score'] : null,
            'de_score' => $row['de_score'] !== null ? (float) $row['de_score'] : null,
            'oce_score' => $row['oce_score'] !== null ? (float) $row['oce_score'] : null,
            'metadata' => $metadata,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $keys
     */
    private static function readFractionFromRow(array $row, array $keys): ?float
    {
        $values = [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $row) || $row[$key] === null || $row[$key] === '') {
                continue;
            }
            $value = (float) $row[$key];
            if ($value > 1.0) {
                $value = $value / 100.0;
            }
            if ($value < 0) {
                continue;
            }
            $values[] = $value;
        }

        if ($values === []) {
            return null;
        }

        return array_sum($values) / count($values);
    }

    private static function nullableString($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function nullableDecimal($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (float) $value;
    }

    public static function ensureSchema(): void
    {
        if (self::$schemaChecked) {
            return;
        }

        self::$schemaChecked = true;

        if (!function_exists('table_exists')) {
            return;
        }

        $db = db_open();

        try {
            if (!table_exists('control_optimization_metrics')) {
                $db->exec('
                    CREATE TABLE IF NOT EXISTS control_optimization_metrics (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        entity_type VARCHAR(50) NOT NULL,
                        entity_id INT NOT NULL,
                        cost DECIMAL(12,2) NULL,
                        risk_reduction DECIMAL(5,2) NULL,
                        ce_score DECIMAL(5,2) NULL,
                        de_score DECIMAL(5,2) NULL,
                        oce_score DECIMAL(5,2) NULL,
                        source ENUM("manual","ai","imported") DEFAULT "manual",
                        metadata JSON NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        UNIQUE KEY uniq_entity (entity_type, entity_id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ');
            }

            if (!table_exists('control_risk_coverage')) {
                $db->exec('
                    CREATE TABLE IF NOT EXISTS control_risk_coverage (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        control_id INT NOT NULL,
                        risk_id INT NOT NULL,
                        effectiveness DECIMAL(5,2) NULL,
                        coverage_type ENUM("primary","secondary","compensating") DEFAULT "primary",
                        source ENUM("manual","ai","inferred","imported") DEFAULT "manual",
                        confidence_score DECIMAL(5,2) NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        UNIQUE KEY uniq_control_risk (control_id, risk_id),
                        INDEX idx_risk (risk_id),
                        INDEX idx_control (control_id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ');
            } elseif (function_exists('field_exists_in_table') && !field_exists_in_table('confidence_score', 'control_risk_coverage')) {
                $db->exec('ALTER TABLE control_risk_coverage ADD COLUMN confidence_score DECIMAL(5,2) NULL');
            }
        } catch (Throwable $e) {
            write_debug_log('ControlIntelligenceService schema ensure failed: ' . $e->getMessage());
        }

        db_close($db);
    }
}
