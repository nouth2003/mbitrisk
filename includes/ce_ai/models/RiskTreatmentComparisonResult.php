<?php

class RiskTreatmentComparisonResult
{
    /** @var int */
    public $riskId = 0;

    /** @var float */
    public $baselineRiskScore = 0.0;

    /** @var array<int, array<string, mixed>> */
    public $scenarios = [];

    /** @var array<string, array<string, mixed>|null> */
    public $ranking = [
        'best_scenario' => null,
        'most_efficient' => null,
        'safest' => null,
    ];

    /** @var bool */
    public $fallbackUsed = false;

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'risk_id' => $this->riskId,
            'baseline' => [
                'risk_score' => $this->baselineRiskScore,
            ],
            'scenarios' => $this->scenarios,
            'ranking' => $this->ranking,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function fallback(int $riskId = 0): self
    {
        $result = new self();
        $result->riskId = $riskId;
        $result->baselineRiskScore = 0.0;
        $result->scenarios = [];
        $result->ranking = [
            'best_scenario' => null,
            'most_efficient' => null,
            'safest' => null,
        ];
        $result->fallbackUsed = true;

        return $result;
    }
}
