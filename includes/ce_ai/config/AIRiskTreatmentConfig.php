<?php

class AIRiskTreatmentConfig
{
    public const PROMPT_VERSION = 'risk-treatment-v1';

    public const ALLOWED_ACTIONS = [
        'enhance_control',
        'add_control',
        'accept_risk',
        'transfer_risk',
        'monitor',
    ];
}
