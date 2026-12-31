<?php

class PortfolioOptimizationResult
{
    /** @var float */
    public $budget = 0.0;

    /** @var ControlOptimizationScore[] */
    public $selectedControls = [];

    /** @var int[] */
    public $coveredRisks = [];

    /** @var float */
    public $totalCost = 0.0;

    /** @var float */
    public $estimatedRiskReduction = 0.0;

    /** @var float */
    public $coverageScore = 0.0;

    /** @var array<string, mixed> */
    public $metadata = [];

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $result = new self();
        $result->budget = (float) ($data['budget'] ?? 0.0);
        $result->totalCost = (float) ($data['total_cost'] ?? $data['totalCost'] ?? 0.0);
        $result->estimatedRiskReduction = (float) ($data['estimated_risk_reduction'] ?? $data['estimatedRiskReduction'] ?? 0.0);
        $result->coverageScore = (float) ($data['coverage_score'] ?? $data['coverageScore'] ?? 0.0);
        $result->coveredRisks = array_values(array_map('intval', (array) ($data['covered_risks'] ?? $data['coveredRisks'] ?? [])));
        $result->metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];

        $result->selectedControls = [];
        foreach ((array) ($data['selected_controls'] ?? $data['selectedControls'] ?? []) as $item) {
            if ($item instanceof ControlOptimizationScore) {
                $result->selectedControls[] = $item;
            } elseif (is_array($item)) {
                $result->selectedControls[] = ControlOptimizationScore::fromArray($item);
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'budget' => $this->budget,
            'selected_controls' => array_map(static function (ControlOptimizationScore $score): array {
                return $score->toArray();
            }, $this->selectedControls),
            'covered_risks' => $this->coveredRisks,
            'total_cost' => $this->totalCost,
            'estimated_risk_reduction' => $this->estimatedRiskReduction,
            'coverage_score' => $this->coverageScore,
            'metadata' => $this->metadata,
        ];
    }
}
