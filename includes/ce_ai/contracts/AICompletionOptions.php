<?php

class AICompletionOptions
{
    public int $maxTokens;
    public ?string $system;

    public function __construct(int $maxTokens = 300, ?string $system = null)
    {
        $this->maxTokens = $maxTokens;
        $this->system = $system;
    }

    public static function withMaxTokens(int $maxTokens, ?string $system = null): self
    {
        return new self($maxTokens, $system);
    }
}
