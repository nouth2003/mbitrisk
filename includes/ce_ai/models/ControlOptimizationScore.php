<?php

class ControlOptimizationScore
{
    /** @var int */
    public $controlId = 0;

    /** @var float */
    public $cost = 0.0;

    /** @var float */
    public $riskReduction = 0.0;

    /** @var float */
    public $ceScore = 0.0;

    /** @var float */
    public $deScore = 0.0;

    /** @var float */
    public $confidenceScore = 0.5;

    /** @var array<string, mixed> */
    public $metadata = [];

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $score = new self();
        $score->controlId = (int) ($data['control_id'] ?? $data['controlId'] ?? 0);
        $score->cost = (float) ($data['cost'] ?? 0.0);
        $score->riskReduction = (float) ($data['risk_reduction'] ?? $data['riskReduction'] ?? 0.0);
        $score->ceScore = (float) ($data['ce_score'] ?? $data['ceScore'] ?? 0.0);
        $score->deScore = (float) ($data['de_score'] ?? $data['deScore'] ?? 0.0);
        $score->confidenceScore = (float) ($data['confidence_score'] ?? $data['confidenceScore'] ?? 0.5);
        $score->metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];

        return $score;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'control_id' => $this->controlId,
            'cost' => $this->cost,
            'risk_reduction' => $this->riskReduction,
            'ce_score' => $this->ceScore,
            'de_score' => $this->deScore,
            'confidence_score' => $this->confidenceScore,
            'metadata' => $this->metadata,
        ];
    }
}
