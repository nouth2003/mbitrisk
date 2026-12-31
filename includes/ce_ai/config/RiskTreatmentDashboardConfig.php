<?php

class RiskTreatmentDashboardConfig
{
    public const VERSION = 'risk-treatment-dashboard-v1';

    /** Reduction spread (percentage points) above which high_variance is set. */
    public const HIGH_VARIANCE_THRESHOLD = 20.0;

    public const LOW_CONFIDENCE_THRESHOLD = 0.5;
}
