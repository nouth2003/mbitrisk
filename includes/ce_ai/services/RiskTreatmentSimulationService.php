<?php

class RiskTreatmentSimulationService
{
    /**
     * Build normalized simulation input from live risk intelligence data.
     *
     * @return array<string, mixed>
     */
    public static function buildSimulationContext(int $riskId, ?array $recommendedAction = null): array
    {
        if ($riskId <= 0) {
            throw new InvalidArgumentException('risk_id is required');
        }

        $raw = AIRiskTreatmentService::buildContext($riskId);
        $risk = self::normalizeRiskBlock((array) ($raw['risk'] ?? []), $riskId);

        $controls = [];
        foreach ((array) ($raw['controls'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $controls[] = self::normalizeControlRow($row);
        }

        $allowedControlIds = array_values(array_map('intval', (array) ($raw['allowed_control_ids'] ?? [])));

        $optimizationContext = [
            'pareto' => self::normalizeParetoList((array) ($raw['pareto_controls'] ?? [])),
            'portfolio' => self::normalizePortfolioList((array) ($raw['portfolio_controls'] ?? [])),
            'cross_risk' => self::normalizeCrossRiskList((array) ($raw['cross_risk_controls'] ?? [])),
        ];

        $action = self::normalizeRecommendedAction($recommendedAction);
        if ($action === null && isset($raw['recommended_action']) && is_array($raw['recommended_action'])) {
            $action = self::normalizeRecommendedAction($raw['recommended_action']);
        }

        return [
            'risk' => $risk,
            'controls' => $controls,
            'allowed_control_ids' => $allowedControlIds,
            'optimization_context' => $optimizationContext,
            'recommended_action' => $action ?? [
                'action' => 'monitor',
                'target_control_id' => 0,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function simulate(array $context): RiskTreatmentSimulationResult
    {
        $result = new RiskTreatmentSimulationResult();
        $result->riskId = (int) (($context['risk']['risk_id'] ?? 0));

        $risk = is_array($context['risk'] ?? null) ? $context['risk'] : [];
        $before = self::resolveResidualRiskScore($risk);
        if ($before === null) {
            return self::fallbackResult($result);
        }

        $recommended = self::normalizeRecommendedAction($context['recommended_action'] ?? null);
        if ($recommended === null) {
            return self::fallbackResult($result);
        }

        $action = (string) $recommended['action'];
        if (!in_array($action, RiskTreatmentSimulationConfig::ALLOWED_ACTIONS, true)) {
            return self::fallbackResult($result);
        }

        $allowedControlIds = array_values(array_map('intval', (array) ($context['allowed_control_ids'] ?? [])));
        $controls = self::indexControlsById((array) ($context['controls'] ?? []));
        $optimization = is_array($context['optimization_context'] ?? null)
            ? $context['optimization_context']
            : [];

        $targetControlId = (int) ($recommended['target_control_id'] ?? 0);
        $result->scenario = $action;
        $result->targetControlId = $targetControlId;
        $result->beforeRiskScore = round($before, 2);

        $confidence = 0.85;
        $factors = [];
        $assumptions = [];

        if (in_array($action, ['enhance_control', 'add_control'], true)) {
            if ($targetControlId <= 0) {
                $confidence -= 0.35;
                $factors[] = 'No target control specified for a control-based treatment action.';
            } elseif ($allowedControlIds !== [] && !in_array($targetControlId, $allowedControlIds, true)) {
                $confidence -= 0.40;
                $factors[] = 'Target control is outside allowed_control_ids.';
            }
        }

        $reductionFraction = 0.0;

        switch ($action) {
            case 'enhance_control':
                [$reductionFraction, $actionConfidence, $actionFactors, $actionAssumptions] = self::simulateEnhanceControl(
                    $targetControlId,
                    $controls,
                    $optimization,
                    $allowedControlIds
                );
                break;
            case 'add_control':
                [$reductionFraction, $actionConfidence, $actionFactors, $actionAssumptions] = self::simulateAddControl(
                    $targetControlId,
                    $controls,
                    $optimization,
                    $allowedControlIds
                );
                break;
            case 'transfer_risk':
                [$reductionFraction, $actionConfidence, $actionFactors, $actionAssumptions] = self::simulateTransferRisk($risk);
                break;
            case 'accept_risk':
                $reductionFraction = 0.0;
                $actionConfidence = 0.90;
                $actionFactors = ['Accepting risk leaves the residual score unchanged by definition.'];
                $actionAssumptions = ['No mitigation applied; residual risk remains at baseline.'];
                break;
            case 'monitor':
            default:
                $reductionFraction = RiskTreatmentSimulationConfig::MONITOR_MAX_REDUCTION * 0.5;
                $actionConfidence = 0.75;
                $actionFactors = ['Monitoring implies minimal direct risk reduction.'];
                $actionAssumptions = ['Ongoing observation only; no material control change assumed.'];
                break;
        }

        $confidence = min($confidence, $actionConfidence);
        $factors = array_merge($factors, $actionFactors);
        $assumptions = array_merge($assumptions, $actionAssumptions);

        $multiplier = self::optimizationMultiplier($targetControlId, $optimization);
        if ($multiplier > 1.0) {
            $factors[] = sprintf('Optimization context multiplier %.2f applied.', $multiplier);
        }
        $reductionFraction = min(0.95, max(0.0, $reductionFraction * $multiplier));

        $after = round(max(0.0, $before * (1.0 - $reductionFraction)), 2);
        $absolute = round($before - $after, 2);
        $percent = $before > 0 ? round(($absolute / $before) * 100.0, 2) : 0.0;

        $result->afterRiskScore = $after;
        $result->riskReductionAbsolute = $absolute;
        $result->riskReductionPercent = $percent;
        $result->confidence = round(max(0.0, min(1.0, $confidence)), 2);
        $result->factors = $factors;
        $result->assumptions = $assumptions;
        $result->summary = self::buildSummary($action, $before, $after, $absolute, $percent, $targetControlId);

        if ($result->confidence < 0.35) {
            $result->factors[] = 'Low confidence due to incomplete or inconsistent input data.';
        }

        return $result;
    }

    public static function simulateForRisk(int $riskId, ?array $recommendedAction = null): RiskTreatmentSimulationResult
    {
        $context = self::buildSimulationContext($riskId, $recommendedAction);
        $result = self::simulate($context);
        $result->riskId = $riskId;

        return $result;
    }

    /**
     * Simulate and compare all valid treatment scenarios for a risk context.
     *
     * @param array<string, mixed> $context
     */
    public static function compareScenarios(array $context): RiskTreatmentComparisonResult
    {
        $riskId = (int) (($context['risk']['risk_id'] ?? 0));
        $risk = is_array($context['risk'] ?? null) ? $context['risk'] : [];
        $baseline = self::resolveResidualRiskScore($risk);

        if ($baseline === null) {
            return RiskTreatmentComparisonResult::fallback($riskId);
        }

        $allowedControlIds = array_values(array_unique(array_map('intval', (array) ($context['allowed_control_ids'] ?? []))));
        $controlsIndexed = self::indexControlsById((array) ($context['controls'] ?? []));
        $actions = self::buildComparisonActions($allowedControlIds, $controlsIndexed);

        $comparison = new RiskTreatmentComparisonResult();
        $comparison->riskId = $riskId;
        $comparison->baselineRiskScore = round($baseline, 2);

        foreach ($actions as $actionSpec) {
            $scenarioContext = $context;
            $scenarioContext['recommended_action'] = $actionSpec;
            $simulation = self::simulate($scenarioContext);

            if ($simulation->fallbackUsed) {
                continue;
            }

            $comparison->scenarios[] = $simulation->toScenarioPayload();
        }

        $comparison->ranking = self::rankScenarios($comparison->scenarios, $controlsIndexed, $riskId);

        return $comparison;
    }

    public static function compareScenariosForRisk(int $riskId): RiskTreatmentComparisonResult
    {
        if ($riskId <= 0) {
            throw new InvalidArgumentException('risk_id is required');
        }

        $context = self::buildComparisonContext($riskId);

        return self::compareScenarios($context);
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildComparisonContext(int $riskId): array
    {
        $context = self::buildSimulationContext($riskId);
        unset($context['recommended_action']);

        return $context;
    }

    /**
     * @param array<int, int> $allowedControlIds
     * @param array<int, array<string, mixed>> $controlsIndexed
     * @return array<int, array{action: string, target_control_id: int}>
     */
    private static function buildComparisonActions(array $allowedControlIds, array $controlsIndexed): array
    {
        $actions = [];

        foreach ($allowedControlIds as $controlId) {
            if ($controlId <= 0) {
                continue;
            }

            if (isset($controlsIndexed[$controlId])) {
                $actions[] = [
                    'action' => 'enhance_control',
                    'target_control_id' => $controlId,
                ];
            }
        }

        foreach ($allowedControlIds as $controlId) {
            if ($controlId <= 0) {
                continue;
            }

            if (!self::isControlCurrentlyEffective($controlId, $controlsIndexed)) {
                $actions[] = [
                    'action' => 'add_control',
                    'target_control_id' => $controlId,
                ];
            }
        }

        $actions[] = ['action' => 'accept_risk', 'target_control_id' => 0];
        $actions[] = ['action' => 'transfer_risk', 'target_control_id' => 0];
        $actions[] = ['action' => 'monitor', 'target_control_id' => 0];

        return $actions;
    }

    /**
     * @param array<int, array<string, mixed>> $controlsIndexed
     */
    private static function isControlCurrentlyEffective(int $controlId, array $controlsIndexed): bool
    {
        if (!isset($controlsIndexed[$controlId])) {
            return false;
        }

        $effectiveness = self::normalizeFraction($controlsIndexed[$controlId]['effectiveness'] ?? null);

        return $effectiveness !== null && $effectiveness >= 0.40;
    }

    /**
     * @param array<int, array<string, mixed>> $scenarios
     * @param array<int, array<string, mixed>> $controlsIndexed
     * @return array<string, array<string, mixed>|null>
     */
    private static function rankScenarios(array $scenarios, array $controlsIndexed, int $riskId = 0): array
    {
        if ($scenarios === []) {
            return [
                'best_scenario' => null,
                'most_efficient' => null,
                'safest' => null,
            ];
        }

        $best = null;
        $safest = null;
        $mostEfficient = null;
        $bestAfter = null;
        $bestConfidence = null;
        $bestEfficiency = null;

        $bestAbsolute = null;

        foreach ($scenarios as $scenario) {
            $key = self::scenarioKey($scenario);
            $after = (float) ($scenario['after']['risk_score'] ?? 0);
            $action = (string) ($scenario['action'] ?? '');
            $targetControlId = (int) ($scenario['target_control_id'] ?? 0);

            if (ce_ai_risk_treatment_calibration_enabled()) {
                $multiplier = RiskTreatmentCalibrationService::getScenarioRankingMultiplier(
                    $targetControlId,
                    $action,
                    $riskId
                );
                if ($multiplier > 0 && $multiplier !== 1.0) {
                    $after = $after / $multiplier;
                }
            }

            $confidence = (float) ($scenario['confidence'] ?? 0);
            $absolute = (float) ($scenario['impact']['risk_reduction_absolute'] ?? 0);
            $cost = self::resolveControlCost($targetControlId, $controlsIndexed);

            if ($best === null || $after < $bestAfter || ($after === $bestAfter && $absolute > ($bestAbsolute ?? -1))) {
                $best = $key;
                $bestAfter = $after;
                $bestAbsolute = $absolute;
            }

            if ($safest === null || $confidence > $bestConfidence) {
                $safest = $key;
                $bestConfidence = $confidence;
            }

            if ($cost !== null && $cost > 0 && $absolute > 0) {
                $efficiency = $absolute / $cost;
                if ($mostEfficient === null || $efficiency > $bestEfficiency) {
                    $mostEfficient = $key;
                    $bestEfficiency = $efficiency;
                }
            }
        }

        if ($mostEfficient === null) {
            $bestAbsolute = null;
            foreach ($scenarios as $scenario) {
                $absolute = (float) ($scenario['impact']['risk_reduction_absolute'] ?? 0);
                $key = self::scenarioKey($scenario);
                if ($bestAbsolute === null || $absolute > $bestAbsolute) {
                    $mostEfficient = $key;
                    $bestAbsolute = $absolute;
                }
            }
        }

        return [
            'best_scenario' => $best,
            'most_efficient' => $mostEfficient,
            'safest' => $safest,
        ];
    }

    /**
     * @param array<string, mixed> $scenario
     * @return array{action: string, target_control_id: int}
     */
    private static function scenarioKey(array $scenario): array
    {
        return [
            'action' => (string) ($scenario['action'] ?? 'monitor'),
            'target_control_id' => (int) ($scenario['target_control_id'] ?? 0),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $controlsIndexed
     */
    private static function resolveControlCost(int $controlId, array $controlsIndexed): ?float
    {
        if ($controlId <= 0 || !isset($controlsIndexed[$controlId])) {
            return null;
        }

        if (!isset($controlsIndexed[$controlId]['cost']) || $controlsIndexed[$controlId]['cost'] === null) {
            return null;
        }

        $cost = (float) $controlsIndexed[$controlId]['cost'];

        return $cost > 0 ? $cost : null;
    }

    public static function logComparison(RiskTreatmentComparisonResult $comparison): void
    {
        if (!ce_ai_decision_logging_enabled() || $comparison->riskId <= 0) {
            return;
        }

        DecisionLogService::logRiskTreatmentCompared(
            $comparison->riskId,
            count($comparison->scenarios),
            $comparison->baselineRiskScore,
            $comparison->ranking,
            [
                'fallback_used' => $comparison->fallbackUsed,
                'simulation_version' => RiskTreatmentSimulationConfig::VERSION,
            ]
        );
    }

  /**
     * @param array<int, array<string, mixed>> $controls
     * @param array<string, mixed> $optimization
     * @param array<int, int> $allowedControlIds
     * @return array{0: float, 1: float, 2: array<int, string>, 3: array<int, string>}
     */
    private static function simulateEnhanceControl(
        int $targetControlId,
        array $controls,
        array $optimization,
        array $allowedControlIds
    ): array {
        $factors = [];
        $assumptions = [
            'Effectiveness improves with diminishing returns as headroom decreases.',
            'Residual reduction scales with effectiveness gain multiplied by coverage.',
        ];
        $confidence = 0.80;

        if ($targetControlId <= 0) {
            return [0.0, 0.25, $factors, $assumptions];
        }

        $control = $controls[$targetControlId] ?? null;
        if ($control === null) {
            $confidence = 0.30;
            $factors[] = 'Target control not found in provided controls list.';
            return [0.0, $confidence, $factors, $assumptions];
        }

        $effectiveness = self::normalizeFraction($control['effectiveness'] ?? null);
        $coverage = self::normalizeFraction($control['coverage'] ?? null);

        if ($effectiveness === null) {
            $confidence -= 0.25;
            $factors[] = 'Control effectiveness is missing; reduction estimate is conservative.';
            $effectiveness = 0.50;
            $assumptions[] = 'Assumed 50% effectiveness where data was missing.';
        }

        if ($coverage === null) {
            $confidence -= 0.20;
            $factors[] = 'Control coverage is missing; reduction estimate is conservative.';
            $coverage = 0.50;
            $assumptions[] = 'Assumed 50% coverage where data was missing.';
        } elseif ($coverage < 0.35) {
            $confidence -= 0.10;
            $factors[] = 'Low coverage limits treatment impact.';
        }

        $gainPoints = min(
            RiskTreatmentSimulationConfig::ENHANCE_EFFECTIVENESS_GAIN_POINTS,
            max(0.0, (100.0 - ($effectiveness * 100.0)) * 0.35)
        );
        $gain = $gainPoints / 100.0;
        $reduction = $gain * $coverage * RiskTreatmentSimulationConfig::ENHANCE_BASE_APPLICABILITY;

        $factors[] = sprintf(
            'Enhancing control %d: effectiveness gain %.0f pts with coverage %.0f%%.',
            $targetControlId,
            $gainPoints,
            $coverage * 100.0
        );

        if ($effectiveness < 0.40) {
            $confidence -= 0.10;
            $factors[] = 'Low baseline effectiveness increases uncertainty.';
        }

        return [$reduction, $confidence, $factors, $assumptions];
    }

    /**
     * @param array<int, array<string, mixed>> $controls
     * @param array<string, mixed> $optimization
     * @param array<int, int> $allowedControlIds
     * @return array{0: float, 1: float, 2: array<int, string>, 3: array<int, string>}
     */
    private static function simulateAddControl(
        int $targetControlId,
        array $controls,
        array $optimization,
        array $allowedControlIds
    ): array {
        $factors = [];
        $assumptions = [
            'New control impact estimated from average peer effectiveness and target coverage.',
        ];
        $confidence = 0.70;

        if ($targetControlId <= 0) {
            return [0.0, 0.25, $factors, $assumptions];
        }

        if ($allowedControlIds !== [] && !in_array($targetControlId, $allowedControlIds, true)) {
            $confidence -= 0.35;
            $factors[] = 'Cannot add a control outside allowed_control_ids.';
            return [0.0, $confidence, $factors, $assumptions];
        }

        if (isset($controls[$targetControlId])) {
            $confidence -= 0.15;
            $factors[] = 'Target control is already linked; add_control impact is treated as incremental reinforcement.';
        }

        $avgEffectiveness = self::averageEffectiveness($controls);
        if ($avgEffectiveness === null) {
            $confidence -= 0.20;
            $avgEffectiveness = 0.55;
            $assumptions[] = 'Assumed 55% average effectiveness because no peer controls had effectiveness data.';
        }

        $targetRow = $controls[$targetControlId] ?? null;
        $coverage = $targetRow !== null
            ? self::normalizeFraction($targetRow['coverage'] ?? null)
            : null;

        if ($coverage === null) {
            $confidence -= 0.15;
            $coverage = 0.60;
            $assumptions[] = 'Assumed 60% coverage for the added control.';
        }

        $reduction = $avgEffectiveness * $coverage * RiskTreatmentSimulationConfig::ADD_BASE_APPLICABILITY;
        $factors[] = sprintf(
            'Adding control %d: average effectiveness %.0f%% with coverage %.0f%%.',
            $targetControlId,
            $avgEffectiveness * 100.0,
            $coverage * 100.0
        );

        return [$reduction, $confidence, $factors, $assumptions];
    }

    /**
     * @param array<string, mixed> $risk
     * @return array{0: float, 1: float, 2: array<int, string>, 3: array<int, string>}
     */
    private static function simulateTransferRisk(array $risk): array
    {
        $factors = ['Transfer reduces impact exposure; residual risk decreases but not to zero.'];
        $assumptions = [];
        $confidence = 0.75;

        $likelihood = isset($risk['likelihood']) ? (float) $risk['likelihood'] : null;
        $impact = isset($risk['impact']) ? (float) $risk['impact'] : null;

        if ($likelihood !== null && $likelihood > 0 && $impact !== null && $impact > 0 && function_exists('calculate_risk')) {
            $likelihoodInt = (int) round($likelihood);
            $impactInt = (int) round($impact);
            $newImpactInt = max(1, (int) round($impactInt * (1.0 - RiskTreatmentSimulationConfig::TRANSFER_IMPACT_REDUCTION)));

            $beforeClassic = (float) calculate_risk($impactInt, $likelihoodInt);
            $afterClassic = (float) calculate_risk($newImpactInt, $likelihoodInt);

            if ($beforeClassic > 0 && $afterClassic < $beforeClassic) {
                $reduction = ($beforeClassic - $afterClassic) / $beforeClassic;
                $assumptions[] = sprintf(
                    'Classic score changes from %.2f to %.2f; impact reduced from %d to %d with likelihood %d.',
                    $beforeClassic,
                    $afterClassic,
                    $impactInt,
                    $newImpactInt,
                    $likelihoodInt
                );

                return [$reduction, $confidence, $factors, $assumptions];
            }
        }

        $confidence -= 0.15;
        $assumptions[] = 'Likelihood/impact unavailable; applied fixed residual reduction factor.';
        return [RiskTreatmentSimulationConfig::TRANSFER_RESIDUAL_FACTOR, $confidence, $factors, $assumptions];
    }

    /**
     * @param array<string, mixed> $optimization
     */
    private static function optimizationMultiplier(int $controlId, array $optimization): float
    {
        if ($controlId <= 0) {
            return 1.0;
        }

        $multiplier = 1.0;

        foreach ((array) ($optimization['pareto'] ?? []) as $row) {
            if (!is_array($row) || (int) ($row['control_id'] ?? 0) !== $controlId) {
                continue;
            }
            if ((int) ($row['rank'] ?? 0) === 1) {
                $multiplier *= RiskTreatmentSimulationConfig::PARETO_RANK1_MULTIPLIER;
            }
            break;
        }

        foreach ((array) ($optimization['portfolio'] ?? []) as $row) {
            if (!is_array($row) || (int) ($row['control_id'] ?? 0) !== $controlId) {
                continue;
            }
            if (!empty($row['selected'])) {
                $multiplier *= RiskTreatmentSimulationConfig::PORTFOLIO_SELECTED_MULTIPLIER;
            }
            break;
        }

        foreach ((array) ($optimization['cross_risk'] ?? []) as $row) {
            if (!is_array($row) || (int) ($row['control_id'] ?? 0) !== $controlId) {
                continue;
            }
            $rank = (int) ($row['rank'] ?? 0);
            if ($rank > 0 && $rank <= 3) {
                $multiplier *= RiskTreatmentSimulationConfig::CROSS_RISK_TOP3_MULTIPLIER;
            }
            break;
        }

        return $multiplier;
    }

    /**
     * @param array<string, mixed> $risk
     */
    private static function resolveResidualRiskScore(array $risk): ?float
    {
        foreach (['residual_risk_score', 'residual_risk', 'current_risk', 'calculated_risk'] as $key) {
            if (!isset($risk[$key]) || $risk[$key] === '' || $risk[$key] === null) {
                continue;
            }
            $value = (float) $risk[$key];
            if ($value >= 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $controls
     * @return array<int, array<string, mixed>>
     */
    private static function indexControlsById(array $controls): array
    {
        $indexed = [];
        foreach ($controls as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['control_id'] ?? 0);
            if ($id > 0) {
                $indexed[$id] = $row;
            }
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $controls
     */
    private static function averageEffectiveness(array $controls): ?float
    {
        $values = [];
        foreach ($controls as $row) {
            $fraction = self::normalizeFraction($row['effectiveness'] ?? null);
            if ($fraction !== null) {
                $values[] = $fraction;
            }
        }

        if ($values === []) {
            return null;
        }

        return array_sum($values) / count($values);
    }

    /**
     * @param array<string, mixed> $risk
     * @return array<string, mixed>
     */
    private static function normalizeRiskBlock(array $risk, int $riskId): array
    {
        $residual = $risk['residual_risk'] ?? $risk['current_risk'] ?? $risk['calculated_risk'] ?? null;
        $inherent = $risk['calculated_risk'] ?? null;

        $likelihood = $risk['current_likelihood'] ?? $risk['likelihood'] ?? null;
        $impact = $risk['current_impact'] ?? $risk['impact'] ?? null;

        return [
            'risk_id' => $riskId,
            'risk_name' => (string) ($risk['subject'] ?? $risk['risk_name'] ?? ''),
            'inherent_risk_score' => $inherent !== null ? (float) $inherent : null,
            'residual_risk_score' => $residual !== null ? (float) $residual : null,
            'likelihood' => $likelihood !== null ? (float) $likelihood : null,
            'impact' => $impact !== null ? (float) $impact : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalizeControlRow(array $row): array
    {
        $coverage = $row['coverage'] ?? null;
        if ($coverage === null) {
            if (isset($row['confidence_score'])) {
                $coverage = (float) $row['confidence_score'] * 100.0;
            } else {
                $coverage = self::coverageTypeDefault((string) ($row['coverage_type'] ?? 'primary'));
            }
        }

        return [
            'control_id' => (int) ($row['control_id'] ?? 0),
            'effectiveness' => isset($row['effectiveness']) ? (float) $row['effectiveness'] : null,
            'coverage' => (float) $coverage,
            'cost' => isset($row['cost']) ? (float) $row['cost'] : null,
            'linked_risks_count' => (int) ($row['linked_risks_count'] ?? $row['covered_risk_count'] ?? 1),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, int>>
     */
    private static function normalizeParetoList(array $rows): array
    {
        $out = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $controlId = (int) ($row['control_id'] ?? 0);
            if ($controlId <= 0) {
                continue;
            }
            $out[] = [
                'control_id' => $controlId,
                'rank' => (int) ($row['rank'] ?? $row['pareto_rank'] ?? ($index + 1)),
            ];
        }

        return $out;
    }

    /**
     * @param array<int, mixed> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function normalizePortfolioList(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $controlId = (int) ($row['control_id'] ?? 0);
            if ($controlId <= 0) {
                continue;
            }
            $selected = $row['selected'] ?? $row['portfolio_selected'] ?? true;
            $out[] = [
                'control_id' => $controlId,
                'selected' => (bool) $selected,
            ];
        }

        return $out;
    }

    /**
     * @param array<int, mixed> $rows
     * @return array<int, array<string, int>>
     */
    private static function normalizeCrossRiskList(array $rows): array
    {
        $out = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $controlId = (int) ($row['control_id'] ?? 0);
            if ($controlId <= 0) {
                continue;
            }
            $out[] = [
                'control_id' => $controlId,
                'rank' => (int) ($row['rank'] ?? $row['cross_risk_rank'] ?? ($index + 1)),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed>|null $recommendedAction
     * @return array{action: string, target_control_id: int}|null
     */
    private static function normalizeRecommendedAction(?array $recommendedAction): ?array
    {
        if ($recommendedAction === null) {
            return null;
        }

        $action = (string) ($recommendedAction['action'] ?? $recommendedAction['recommended_action'] ?? '');
        if ($action === '') {
            return null;
        }

        return [
            'action' => $action,
            'target_control_id' => (int) ($recommendedAction['target_control_id'] ?? 0),
        ];
    }

    private static function coverageTypeDefault(string $coverageType): float
    {
        switch ($coverageType) {
            case 'secondary':
                return 60.0;
            case 'compensating':
                return 40.0;
            case 'primary':
            default:
                return 85.0;
        }
    }

    private static function normalizeFraction($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $numeric = (float) $value;
        if ($numeric > 1.0) {
            return max(0.0, min(1.0, $numeric / 100.0));
        }

        return max(0.0, min(1.0, $numeric));
    }

    private static function buildSummary(
        string $action,
        float $before,
        float $after,
        float $absolute,
        float $percent,
        int $targetControlId
    ): string {
        if ($action === 'accept_risk') {
            return sprintf('Accepting risk leaves residual score unchanged at %.2f.', $before);
        }

        if ($action === 'monitor') {
            return sprintf('Monitoring yields minimal change: residual moves from %.2f to %.2f.', $before, $after);
        }

        $target = $targetControlId > 0 ? ' for control ' . $targetControlId : '';
        return sprintf(
            'Simulated %s%s reduces residual risk from %.2f to %.2f (%.2f absolute, %.1f%%).',
            str_replace('_', ' ', $action),
            $target,
            $before,
            $after,
            $absolute,
            $percent
        );
    }

    private static function fallbackResult(RiskTreatmentSimulationResult $result): RiskTreatmentSimulationResult
    {
        $result->fallbackUsed = true;
        $result->scenario = 'monitor';
        $result->targetControlId = 0;
        $result->beforeRiskScore = 0.0;
        $result->afterRiskScore = 0.0;
        $result->riskReductionAbsolute = 0.0;
        $result->riskReductionPercent = 0.0;
        $result->confidence = 0.0;
        $result->summary = 'Simulation could not be performed due to insufficient data.';
        $result->factors = [];
        $result->assumptions = [];

        return $result;
    }

    public static function logSimulation(RiskTreatmentSimulationResult $result): void
    {
        if (!ce_ai_decision_logging_enabled() || $result->riskId <= 0) {
            return;
        }

        DecisionLogService::logRiskTreatmentSimulated(
            $result->riskId,
            $result->scenario,
            $result->confidence,
            [
                'target_control_id' => $result->targetControlId,
                'before_risk_score' => $result->beforeRiskScore,
                'after_risk_score' => $result->afterRiskScore,
                'risk_reduction_absolute' => $result->riskReductionAbsolute,
                'risk_reduction_percent' => $result->riskReductionPercent,
                'fallback_used' => $result->fallbackUsed,
                'simulation_version' => RiskTreatmentSimulationConfig::VERSION,
            ]
        );
    }
}
