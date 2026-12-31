<?php

class RiskTreatmentRecommendation
{
    /** @var int */
    public $riskId = 0;

    /** @var string */
    public $recommendedAction = 'monitor';

    /** @var int|null */
    public $targetControlId = null;

    /** @var string */
    public $reasoning = '';

    /** @var float */
    public $confidence = 0.0;

    /** @var array<string, mixed> */
    public $supportingData = [];

    /** @var array<string, mixed> */
    public $metadata = [];

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $item = new self();
        $item->riskId = (int) ($data['risk_id'] ?? $data['riskId'] ?? 0);
        $item->recommendedAction = (string) ($data['recommended_action'] ?? $data['recommendedAction'] ?? 'monitor');
        $item->targetControlId = isset($data['target_control_id']) || isset($data['targetControlId'])
            ? (int) ($data['target_control_id'] ?? $data['targetControlId'])
            : null;
        if ($item->targetControlId !== null && $item->targetControlId <= 0) {
            $item->targetControlId = null;
        }
        $item->reasoning = (string) ($data['reasoning'] ?? '');
        $item->confidence = (float) ($data['confidence'] ?? 0.0);
        $item->supportingData = is_array($data['supporting_data'] ?? $data['supportingData'] ?? null)
            ? $data['supporting_data'] ?? $data['supportingData']
            : [];
        $item->metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];

        return $item;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'risk_id' => $this->riskId,
            'recommended_action' => $this->recommendedAction,
            'target_control_id' => $this->targetControlId,
            'reasoning' => $this->reasoning,
            'confidence' => $this->confidence,
            'supporting_data' => $this->supportingData,
            'metadata' => $this->metadata,
        ];
    }
}
