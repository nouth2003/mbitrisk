<?php

class ControlCoverage
{
    /** @var int */
    public $controlId = 0;

    /** @var int */
    public $riskId = 0;

    /** @var float|null */
    public $effectiveness = null;

    /** @var string */
    public $coverageType = 'primary';

    /** @var string */
    public $source = 'manual';

    /** @var float|null */
    public $confidenceScore = null;
}
