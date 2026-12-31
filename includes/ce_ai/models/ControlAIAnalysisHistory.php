<?php

class ControlAIAnalysisHistory
{
    /** @var int */
    public $id = 0;

    /** @var int */
    public $controlId = 0;

    /** @var string|null */
    public $provider = null;

    /** @var string|null */
    public $model = null;

    /** @var string|null */
    public $analysisVersion = null;

    /** @var string|null */
    public $promptVersion = null;

    /** @var string|null */
    public $inputHash = null;

    /** @var array|null */
    public $inputSnapshot = null;

    /** @var array */
    public $analysisResult = [];

    /** @var float|null */
    public $ceScore = null;

    /** @var float|null */
    public $riskReduction = null;

    /** @var float|null */
    public $confidenceScore = null;

    /** @var string */
    public $analysisStatus = 'success';

    /** @var string|null */
    public $rawResponse = null;

    /** @var string|null */
    public $errorMessage = null;

    /** @var bool */
    public $correctionApplied = false;

    /** @var array|null */
    public $coverageSnapshot = null;

    /** @var int|null */
    public $processingTimeMs = null;

    /** @var int|null */
    public $createdBy = null;

    /** @var string|null */
    public $createdAt = null;
}
