<?php

class RiskTreatmentSimulationResult
{
    /** @var int */
    public $riskId = 0;

    /** @var string */
    public $scenario = 'monitor';

    /** @var int */
    public $targetControlId = 0;

    /** @var float */
    public $beforeRiskScore = 0.0;

    /** @var float */
    public $afterRiskScore = 0.0;

    /** @var float */
    public $riskReductionAbsolute = 0.0;

    /** @var float */
    public $riskReductionPercent = 0.0;

    /** @var float */
    public $confidence = 0.0;

    /** @var string */
    public $summary = '';

    /** @var array<int, string> */
    public $factors = [];

    /** @var array<int, string> */
    public $assumptions = [];

    /** @var bool */
    public $fallbackUsed = false;

    /**
     * @return array<string, mixed>
     */
    public function toScenarioPayload(): array
    {
        return [
            'action' => $this->scenario,
            'target_control_id' => $this->targetControlId,
            'before' => [
                'risk_score' => $this->beforeRiskScore,
            ],
            'after' => [
                'risk_score' => $this->afterRiskScore,
            ],
            'impact' => [
                'risk_reduction_absolute' => $this->riskReductionAbsolute,
                'risk_reduction_percent' => $this->riskReductionPercent,
            ],
            'confidence' => $this->confidence,
            'explanation' => [
                'summary' => $this->summary,
                'factors' => $this->factors,
            ],
            'assumptions' => $this->assumptions,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toSimulationPayload(): array
    {
        return [
            'simulation' => [
                'scenario' => $this->scenario,
                'target_control_id' => $this->targetControlId,
                'before' => [
                    'risk_score' => $this->beforeRiskScore,
                ],
                'after' => [
                    'risk_score' => $this->afterRiskScore,
                ],
                'impact' => [
                    'risk_reduction_absolute' => $this->riskReductionAbsolute,
                    'risk_reduction_percent' => $this->riskReductionPercent,
                ],
            ],
            'confidence' => $this->confidence,
            'explanation' => [
                'summary' => $this->summary,
                'factors' => $this->factors,
            ],
            'assumptions' => $this->assumptions,
        ];
    }
}
