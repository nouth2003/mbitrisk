<?php

class AIDecisionEvent
{
    /** @var string */
    public $entityType = '';

    /** @var int|null */
    public $entityId = null;

    /** @var string */
    public $decisionType = '';

    /** @var array|null */
    public $beforeState = null;

    /** @var array|null */
    public $afterState = null;

    /** @var string|null */
    public $aiRecommendation = null;

    /** @var string|null */
    public $userAction = null;

    /** @var int|null */
    public $userId = null;

    /** @var string|null */
    public $provider = null;

    /** @var string|null */
    public $model = null;

    /** @var array|null */
    public $metadata = null;
}
