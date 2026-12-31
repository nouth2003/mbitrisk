<?php

class AIDecisionFeedbackHistory
{
    /** @var int */
    public $id = 0;

    /** @var int */
    public $riskId = 0;

    /** @var int|null */
    public $decisionId = null;

    /** @var string */
    public $selectedAction = '';

    /** @var int */
    public $targetControlId = 0;

    /** @var bool */
    public $matchesRecommendation = false;

    /** @var bool */
    public $matchesBestScenario = false;

    /** @var float|null */
    public $expectedAfterScore = null;

    /** @var float|null */
    public $actualAfterScore = null;

    /** @var float|null */
    public $deltaPct = null;

    /** @var float */
    public $decisionQualityScore = 0.0;

    /** @var array<string, mixed> */
    public $flags = [];

    /** @var string */
    public $createdAt = '';

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $item = new self();
        $item->id = (int) ($row['id'] ?? 0);
        $item->riskId = (int) ($row['risk_id'] ?? 0);
        $item->decisionId = isset($row['decision_id']) ? (int) $row['decision_id'] : null;
        $item->selectedAction = (string) ($row['selected_action'] ?? '');
        $item->targetControlId = (int) ($row['target_control_id'] ?? 0);
        $item->matchesRecommendation = (bool) ($row['matches_recommendation'] ?? false);
        $item->matchesBestScenario = (bool) ($row['matches_best_scenario'] ?? false);
        $item->expectedAfterScore = isset($row['expected_after_score']) ? (float) $row['expected_after_score'] : null;
        $item->actualAfterScore = isset($row['actual_after_score']) ? (float) $row['actual_after_score'] : null;
        $item->deltaPct = isset($row['delta_pct']) ? (float) $row['delta_pct'] : null;
        $item->decisionQualityScore = (float) ($row['decision_quality_score'] ?? 0.0);
        $flags = $row['flags'] ?? null;
        if (is_string($flags)) {
            $decoded = json_decode($flags, true);
            $item->flags = is_array($decoded) ? $decoded : [];
        } elseif (is_array($flags)) {
            $item->flags = $flags;
        }
        $item->createdAt = (string) ($row['created_at'] ?? '');

        return $item;
    }
}
