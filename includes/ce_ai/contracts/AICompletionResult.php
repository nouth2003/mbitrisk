<?php

class AICompletionResult
{
    public string $text;
    public array $raw;
    public ?string $model;
    public ?string $provider;

    public function __construct(string $text, array $raw = [], ?string $model = null, ?string $provider = null)
    {
        $this->text = $text;
        $this->raw = $raw;
        $this->model = $model;
        $this->provider = $provider;
    }
}
