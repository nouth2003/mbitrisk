<?php

class CrossRiskAggregationService
{
    /**
     * @param int[]|null $riskIds
     * @return array<int, array<string, mixed>>
     */
    public static function aggregateControls(?array $riskIds = null): array
    {
        if (!table_exists('control_risk_coverage')) {
            return [];
        }

        ControlIntelligenceService::ensureSchema();

        $riskIds = $riskIds === null
            ? null
            : array_values(array_unique(array_filter(array_map('intval', $riskIds))));

        if ($riskIds !== null && $riskIds === []) {
            return [];
        }

        $db = db_open();

        if ($riskIds === null) {
            $stmt = $db->query('
                SELECT control_id, risk_id, effectiveness, confidence_score, source, coverage_type
                FROM control_risk_coverage
                ORDER BY control_id ASC, risk_id ASC
            ');
        } else {
            $placeholders = implode(',', array_fill(0, count($riskIds), '?'));
            $stmt = $db->prepare('
                SELECT control_id, risk_id, effectiveness, confidence_score, source, coverage_type
                FROM control_risk_coverage
                WHERE risk_id IN (' . $placeholders . ')
                ORDER BY control_id ASC, risk_id ASC
            ');
            foreach ($riskIds as $index => $riskId) {
                $stmt->bindValue($index + 1, $riskId, PDO::PARAM_INT);
            }
            $stmt->execute();
        }

        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        db_close($db);

        $aggregated = [];

        foreach ($rows as $row) {
            $controlId = (int) ($row['control_id'] ?? 0);
            $riskId = (int) ($row['risk_id'] ?? 0);
            if ($controlId <= 0 || $riskId <= 0) {
                continue;
            }

            if (!isset($aggregated[$controlId])) {
                $aggregated[$controlId] = [
                    'control_id' => $controlId,
                    'risk_ids' => [],
                    'coverages' => [],
                    'metrics' => self::loadMetrics($controlId),
                ];
            }

            if (!in_array($riskId, $aggregated[$controlId]['risk_ids'], true)) {
                $aggregated[$controlId]['risk_ids'][] = $riskId;
            }

            $confidence = isset($row['confidence_score'])
                ? (float) $row['confidence_score']
                : ce_ai_coverage_confidence_for_source((string) ($row['source'] ?? 'manual'));

            $aggregated[$controlId]['coverages'][] = [
                'risk_id' => $riskId,
                'effectiveness' => isset($row['effectiveness']) ? (float) $row['effectiveness'] : null,
                'confidence_score' => $confidence,
                'coverage_type' => (string) ($row['coverage_type'] ?? 'primary'),
                'source' => (string) ($row['source'] ?? 'manual'),
            ];
        }

        foreach ($aggregated as $controlId => $item) {
            sort($aggregated[$controlId]['risk_ids']);
            $aggregated[$controlId]['covered_risk_count'] = count($aggregated[$controlId]['risk_ids']);
        }

        ksort($aggregated);

        return $aggregated;
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadMetrics(int $controlId): array
    {
        if (!table_exists('control_optimization_metrics')) {
            return [];
        }

        $db = db_open();
        $stmt = $db->prepare('
            SELECT cost, risk_reduction, ce_score, de_score, oce_score, source, metadata
            FROM control_optimization_metrics
            WHERE entity_type = "control" AND entity_id = :entity_id
            LIMIT 1
        ');
        $stmt->bindValue(':entity_id', $controlId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);

        if (!$row) {
            return [];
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
            'source' => $row['source'] ?? null,
            'metadata' => $metadata,
        ];
    }
}
