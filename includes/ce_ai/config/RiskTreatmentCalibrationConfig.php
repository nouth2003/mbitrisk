<?php

class RiskTreatmentCalibrationConfig
{
    public const VERSION = 'risk-treatment-calibration-v1';

    public const MIN_SAMPLE_COUNT = 3;

    public const FACTOR_MIN = 0.7;
    public const FACTOR_MAX = 1.2;

    public const HIGH_ACCURACY_THRESHOLD = 0.80;
    public const LOW_VARIANCE_THRESHOLD = 5.0;
    public const HIGH_UNDERPERFORM_RATE = 0.30;

    public const PATTERN_MIN_FREQUENCY = 2;
}
