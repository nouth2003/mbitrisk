<?php

class Control
{
    /** @var int */
    public $id = 0;

    /** @var string */
    public $name = '';

    /** @var string|null */
    public $description = null;

    /** @var float|null */
    public $deScore = null;

    /** @var float|null */
    public $oceScore = null;

    /** @var float|null */
    public $ceScore = null;

    /** @var float|null */
    public $estimatedCost = null;

    /** @var float|null */
    public $riskReductionScore = null;

    /** @var string|null */
    public $owner = null;

    /** @var string|null */
    public $category = null;

    /** @var array|null */
    public $metadata = null;
}
