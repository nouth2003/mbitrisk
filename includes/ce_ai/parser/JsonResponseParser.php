<?php

class JsonResponseParser
{
    public static function parse(string $jsonString): string
    {
        try {
            $data = self::parseLegacyDetailsMitigation($jsonString);

            return json_encode([
                'details' => trim($data['details'] ?? ''),
                'mitigation' => trim($data['mitigation'] ?? ''),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (AIProviderException $e) {
            return json_encode([
                'details' => '',
                'mitigation' => '',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }

    /**
     * @return array{details: string, mitigation: string}
     */
    public static function parseLegacyDetailsMitigation(string $jsonString): array
    {
        $jsonString = self::normalizeJsonString($jsonString);

        $decoded = json_decode($jsonString, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            if (isset($decoded['details']) || isset($decoded['mitigation'])) {
                return [
                    'details' => (string) ($decoded['details'] ?? ''),
                    'mitigation' => (string) ($decoded['mitigation'] ?? ''),
                ];
            }
        }

        $legacy = self::parseLegacyFields($jsonString);
        if ($legacy['details'] !== '' || $legacy['mitigation'] !== '') {
            return $legacy;
        }

        throw new AIProviderException('Invalid JSON: unable to extract details/mitigation fields');
    }

    /**
     * @return array{recommendations: array}
     */
    public static function parseStructuredRecommendations(string $jsonString): array
    {
        $jsonString = self::normalizeJsonString($jsonString);

        if (preg_match('/```json\s*(.*?)\s*```/s', $jsonString, $matches)) {
            $jsonString = trim($matches[1]);
        }

        $decoded = json_decode($jsonString, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new AIProviderException('Invalid JSON: structured recommendations payload is not valid JSON');
        }

        if (!isset($decoded['recommendations']) || !is_array($decoded['recommendations'])) {
            throw new AIProviderException('Invalid JSON: missing recommendations array');
        }

        return $decoded;
    }

    /**
     * @return array{
     *   control_category: string,
     *   de_score: float,
     *   oce_score: float,
     *   ce_score: float|null,
     *   risk_reduction: float,
     *   estimated_cost: float|null,
     *   coverage_candidates: array<int, array{risk_id: int, effectiveness: float|null}>
     * }
     */
    public static function parseControlAnalysis(string $jsonString): array
    {
        $jsonString = self::normalizeJsonString($jsonString);

        if (preg_match('/```json\s*(.*?)\s*```/s', $jsonString, $matches)) {
            $jsonString = trim($matches[1]);
        }

        $decoded = json_decode($jsonString, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new AIProviderException('Invalid JSON: control analysis payload is not valid JSON');
        }

        $category = self::pickString($decoded, ['category', 'control_category']);
        $de = self::pickFloat($decoded, ['de_score', 'DE', 'de']);
        $oce = self::pickFloat($decoded, ['oce_score', 'OCE', 'oce']);
        $riskReduction = self::pickFloat($decoded, ['risk_reduction', 'riskReduction', 'risk_reduction_score']);
        $ce = self::pickOptionalFloat($decoded, ['ce_score', 'CE', 'ce']);
        $cost = self::pickOptionalFloat($decoded, ['estimated_cost', 'cost']);

        if ($category === '') {
            throw new AIProviderException('Invalid JSON: missing category');
        }
        if ($de === null) {
            throw new AIProviderException('Invalid JSON: missing de_score');
        }
        if ($oce === null) {
            throw new AIProviderException('Invalid JSON: missing oce_score');
        }
        if ($riskReduction === null) {
            throw new AIProviderException('Invalid JSON: missing risk_reduction');
        }

        self::assertFractionRange($de, 'de_score');
        self::assertFractionRange($oce, 'oce_score');
        if ($ce !== null) {
            self::assertFractionRange($ce, 'ce_score');
        }
        self::assertPercentRange($riskReduction, 'risk_reduction');

        $calculatedCE = round(1 - ((1 - $de) * (1 - $oce)), 4);
        $ceMetadata = [];

        if ($ce === null) {
            $ce = $calculatedCE;
        } elseif (abs($ce - $calculatedCE) > AIControlAnalysisConfig::CE_TOLERANCE) {
            $ceMetadata = [
                'ce_corrected' => true,
                'ai_ce_original' => $ce,
                'calculated_ce' => $calculatedCE,
            ];
            $ce = $calculatedCE;
        }

        $coverageCandidates = [];
        $coverageRaw = $decoded['coverage'] ?? $decoded['coverage_candidates'] ?? [];
        if (is_array($coverageRaw)) {
            foreach ($coverageRaw as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $riskId = (int) ($item['risk_id'] ?? 0);
                $effectiveness = isset($item['effectiveness']) ? (float) $item['effectiveness'] : null;
                if ($effectiveness !== null) {
                    self::assertPercentRange($effectiveness, 'coverage.effectiveness');
                }
                $coverageCandidates[] = [
                    'risk_id' => $riskId,
                    'effectiveness' => $effectiveness,
                ];
            }
        }

        return [
            'control_category' => $category,
            'de_score' => $de,
            'oce_score' => $oce,
            'ce_score' => $ce,
            'risk_reduction' => $riskReduction,
            'estimated_cost' => $cost,
            'coverage_candidates' => $coverageCandidates,
            'ce_metadata' => $ceMetadata,
        ];
    }

    private static function pickString(array $decoded, array $keys): string
    {
        foreach ($keys as $key) {
            if (isset($decoded[$key]) && $decoded[$key] !== '') {
                return trim((string) $decoded[$key]);
            }
        }

        return '';
    }

    private static function pickFloat(array $decoded, array $keys): ?float
    {
        foreach ($keys as $key) {
            if (isset($decoded[$key]) && $decoded[$key] !== '' && is_numeric($decoded[$key])) {
                return (float) $decoded[$key];
            }
        }

        return null;
    }

    private static function pickOptionalFloat(array $decoded, array $keys): ?float
    {
        $value = self::pickFloat($decoded, $keys);

        return $value;
    }

    private static function assertFractionRange(float $value, string $field): void
    {
        if ($value < 0 || $value > 1) {
            throw new AIProviderException('Invalid JSON: ' . $field . ' must be between 0 and 1');
        }
    }

    private static function assertPercentRange(float $value, string $field): void
    {
        if ($value < 0 || $value > 100) {
            throw new AIProviderException('Invalid JSON: ' . $field . ' must be between 0 and 100');
        }
    }

    public static function parseLegacyFields(string $jsonString): array
    {
        $data = [
            'details' => '',
            'mitigation' => '',
        ];

        if (preg_match('/"details":\s*"([^"]+)"/', $jsonString, $matches)) {
            $data['details'] = str_replace('\n', "\n", $matches[1]);
        }
        if (preg_match('/"mitigation":\s*"([^"]+)"/', $jsonString, $matches)) {
            $data['mitigation'] = str_replace('\n', "\n", $matches[1]);
        }

        return $data;
    }

    private static function normalizeJsonString(string $jsonString): string
    {
        $jsonString = preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', function ($match) {
            return mb_convert_encoding(pack('H*', $match[1]), 'UTF-8', 'UCS-2BE');
        }, $jsonString);

        $jsonString = preg_replace('/[\x00-\x1F\x80-\xFF]/', '', $jsonString);

        return trim($jsonString);
    }

    /**
     * @param array<int, int> $allowedControlIds
     * @return array<string, mixed>
     */
    public static function parseRiskTreatment(string $jsonString, array $allowedControlIds = []): array
    {
        $jsonString = self::normalizeJsonString($jsonString);

        if (preg_match('/```json\s*(.*?)\s*```/s', $jsonString, $matches)) {
            $jsonString = trim($matches[1]);
        }

        $decoded = json_decode($jsonString, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new AIProviderException('Invalid JSON: risk treatment payload is not valid JSON');
        }

        $action = strtolower(trim((string) ($decoded['recommended_action'] ?? $decoded['recommendedAction'] ?? '')));
        if (!in_array($action, AIRiskTreatmentConfig::ALLOWED_ACTIONS, true)) {
            throw new AIProviderException('Invalid JSON: unsupported recommended_action');
        }

        $confidence = isset($decoded['confidence']) ? (float) $decoded['confidence'] : null;
        if ($confidence === null || $confidence < 0 || $confidence > 1) {
            throw new AIProviderException('Invalid JSON: confidence must be between 0 and 1');
        }

        $reasoning = trim((string) ($decoded['reasoning'] ?? ''));
        if ($reasoning === '') {
            throw new AIProviderException('Invalid JSON: missing reasoning');
        }

        $targetControlId = null;
        if (isset($decoded['target_control_id']) || isset($decoded['targetControlId'])) {
            $targetControlId = (int) ($decoded['target_control_id'] ?? $decoded['targetControlId']);
            if ($targetControlId <= 0) {
                $targetControlId = null;
            }
        }

        if ($action === 'enhance_control') {
            if ($targetControlId === null) {
                throw new AIProviderException('Invalid JSON: enhance_control requires target_control_id');
            }
            if ($allowedControlIds !== [] && !in_array($targetControlId, $allowedControlIds, true)) {
                throw new AIProviderException('Invalid JSON: target_control_id not in allowed controls');
            }
        } elseif ($targetControlId !== null && $allowedControlIds !== [] && !in_array($targetControlId, $allowedControlIds, true)) {
            throw new AIProviderException('Invalid JSON: target_control_id not in allowed controls');
        }

        $supportingData = $decoded['supporting_data'] ?? $decoded['supportingData'] ?? [];
        if (!is_array($supportingData)) {
            $supportingData = [];
        }

        return [
            'recommended_action' => $action,
            'target_control_id' => $targetControlId,
            'confidence' => round($confidence, 4),
            'reasoning' => $reasoning,
            'supporting_data' => $supportingData,
        ];
    }
}
