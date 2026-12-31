<?php

interface AIProviderInterface
{
    public function getId(): string;

    public function test(): bool;

    /**
     * @param array $messages
     * @param AICompletionOptions $options
     * @return AICompletionResult
     */
    public function complete(array $messages, AICompletionOptions $options): AICompletionResult;
}
