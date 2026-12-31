<?php

class RiskTreatmentSimulationConfig
{
    public const VERSION = 'risk-treatment-simulation-v1';

    public const ALLOWED_ACTIONS = [
        'enhance_control',
        'add_control',
        'accept_risk',
        'transfer_risk',
        'monitor',
    ];

    /** Moderate effectiveness gain (percentage points) for enhance_control. */
    public const ENHANCE_EFFECTIVENESS_GAIN_POINTS = 15.0;

    /** Fraction of impact reduced when transferring risk. */
    public const TRANSFER_IMPACT_REDUCTION = 0.35;

    /** Residual reduction when likelihood/impact unavailable for transfer_risk. */
    public const TRANSFER_RESIDUAL_FACTOR = 0.25;

    /** Maximum residual reduction fraction for monitor. */
    public const MONITOR_MAX_REDUCTION = 0.02;

    /** Base applicability of enhance_control gain to residual score. */
    public const ENHANCE_BASE_APPLICABILITY = 0.50;

    /** Base applicability for add_control. */
    public const ADD_BASE_APPLICABILITY = 0.40;

    public const PARETO_RANK1_MULTIPLIER = 1.20;
    public const PORTFOLIO_SELECTED_MULTIPLIER = 1.10;
    public const CROSS_RISK_TOP3_MULTIPLIER = 1.05;
}
