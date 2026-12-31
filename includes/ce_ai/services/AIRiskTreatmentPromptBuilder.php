<?php

class AIRiskTreatmentPromptBuilder
{
    /**
     * @param array<string, mixed> $context
     * @return array<int, array<string, string>>
     */
    public static function build(array $context): array
    {
        return [
            ['role' => 'user', 'content' => self::buildPrompt($context)],
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function buildPrompt(array $context): string
    {
        $schema = json_encode([
            'recommended_action' => 'enhance_control|add_control|accept_risk|transfer_risk|monitor',
            'target_control_id' => 0,
            'confidence' => 0.0,
            'reasoning' => 'string',
            'supporting_data' => new stdClass(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $allowedControlIds = array_values(array_map('intval', (array) ($context['allowed_control_ids'] ?? [])));

        return implode("\n\n", [
            'You are a senior risk management expert in enterprise GRC.',
            'Recommend the best treatment for this risk using ONLY the provided intelligence data.',
            'Constraints:',
            '- Do not assume missing data.',
            '- Do not hallucinate controls or risk facts.',
            '- Use only control IDs from allowed_control_ids when setting target_control_id.',
            '- If uncertain, recommend monitor with low confidence.',
            'Allowed recommended_action values: enhance_control, add_control, accept_risk, transfer_risk, monitor.',
            'Return STRICT JSON only (no markdown fences): ' . $schema,
            'allowed_control_ids: ' . json_encode($allowedControlIds, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'Context JSON:',
            json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    public static function systemMessage(): string
    {
        return 'You are an enterprise GRC risk treatment advisor. Return ONLY valid JSON with no markdown or explanation outside JSON.';
    }
}
