<?php

class ControlDecompositionPromptBuilder
{
    public static function build(Control $control): array
    {
        $payload = [
            'control_id' => $control->id,
            'name' => $control->name,
            'description' => $control->description,
            'category' => $control->category,
            'owner' => $control->owner,
            'de_score' => $control->deScore,
            'oce_score' => $control->oceScore,
            'ce_score' => $control->ceScore,
            'estimated_cost' => $control->estimatedCost,
            'risk_reduction' => $control->riskReductionScore,
        ];

        $user = 'Analyze the following control and return ONLY JSON matching this schema exactly:'
            . "\n"
            . '{"category":"preventive|detective|corrective|compensating","DE":0.0,"OCE":0.0,"CE":0.0,"risk_reduction":0,"cost":0,"coverage":[{"risk_id":0,"effectiveness":0}]}'
            . "\n\n"
            . "Rules:\n"
            . "- DE, OCE, CE must be between 0 and 1.\n"
            . "- risk_reduction must be between 0 and 100.\n"
            . "- cost is estimated annual cost in USD.\n"
            . "- coverage is an array of risks this control may protect (risk_id and effectiveness 0-100).\n"
            . "- Return JSON only. No markdown fences.\n\n"
            . "Control data:\n"
            . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            ['role' => 'user', 'content' => $user],
        ];
    }

    public static function systemMessage(): string
    {
        return 'You are a GRC control intelligence analyst. Return ONLY valid JSON with no markdown, preamble, or explanation.';
    }
}
