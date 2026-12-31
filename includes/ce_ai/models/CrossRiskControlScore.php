<?php

class CrossRiskControlScore
{
    /** @var int */
    public $controlId = 0;

    /** @var int */
    public $coveredRiskCount = 0;

    /** @var int[] */
    public $riskIds = [];

    /** @var float */
    public $avgRiskReduction = 0.0;

    /** @var float */
    public $avgConfidence = 0.0;

    /** @var float */
    public $totalCost = 0.0;

    /** @var float */
    public $reuseScore = 0.0;

    /** @var float */
    public $impactScore = 0.0;

    /** @var float */
    public $strategicScore = 0.0;

    /** @var array<string, mixed> */
    public $metadata = [];

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $score = new self();
        $score->controlId = (int) ($data['control_id'] ?? $data['controlId'] ?? 0);
        $score->coveredRiskCount = (int) ($data['covered_risk_count'] ?? $data['coveredRiskCount'] ?? 0);
        $score->riskIds = array_values(array_map('intval', (array) ($data['risk_ids'] ?? $data['riskIds'] ?? [])));
        $score->avgRiskReduction = (float) ($data['avg_risk_reduction'] ?? $data['avgRiskReduction'] ?? 0.0);
        $score->avgConfidence = (float) ($data['avg_confidence'] ?? $data['avgConfidence'] ?? 0.0);
        $score->totalCost = (float) ($data['total_cost'] ?? $data['totalCost'] ?? 0.0);
        $score->reuseScore = (float) ($data['reuse_score'] ?? $data['reuseScore'] ?? 0.0);
        $score->impactScore = (float) ($data['impact_score'] ?? $data['impactScore'] ?? 0.0);
        $score->strategicScore = (float) ($data['strategic_score'] ?? $data['strategicScore'] ?? 0.0);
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
            'covered_risk_count' => $this->coveredRiskCount,
            'risk_ids' => $this->riskIds,
            'avg_risk_reduction' => $this->avgRiskReduction,
            'avg_confidence' => $this->avgConfidence,
            'total_cost' => $this->totalCost,
            'reuse_score' => $this->reuseScore,
            'impact_score' => $this->impactScore,
            'strategic_score' => $this->strategicScore,
            'metadata' => $this->metadata,
        ];
    }
}
