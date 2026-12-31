<?php

class RiskTreatmentDecisionFeedbackConfig
{
    public const VERSION = 'risk-treatment-decision-feedback-v1';

    /** Performance tolerance as fraction of expected after-risk score (±5%). */
    public const PERFORMANCE_TOLERANCE = 0.05;

    /** Delta above which model review is suggested. */
    public const MODEL_REVIEW_DELTA_THRESHOLD = 1.0;
}
