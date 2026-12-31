<?php

class AIProviderFactory
{
    public static function create(?string $providerId = null, ?array $config = null): AIProviderInterface
    {
        $config = $config ?? AIConfigRepository::toArray();
        $providerId = $providerId ?? ($config['provider'] ?? 'anthropic');

        self::validateConfig($providerId, $config);

        $apiKey = $config['api_key'] ?? '';
        $model = $config['model'] ?? null;
        $baseUrl = $config['base_url'] ?? null;

        switch ($providerId) {
            case 'openai_compatible':
                return new OpenAICompatibleProvider($apiKey, $model, $baseUrl);
            case 'anthropic':
                return new AnthropicProvider($apiKey, $model, $baseUrl);
            default:
                throw new RuntimeException('AI config invalid: unknown provider "' . $providerId . '"');
        }
    }

    public static function createFromConfig(): AIProviderInterface
    {
        return self::create(AIConfigRepository::getActiveProvider(), AIConfigRepository::toArray());
    }

    private static function validateConfig(string $providerId, array $config): void
    {
        $apiKey = $config['api_key'] ?? '';
        $baseUrl = $config['base_url'] ?? '';

        if ($providerId === 'anthropic') {
            if ($apiKey === false || $apiKey === '' || $apiKey === null) {
                throw new RuntimeException('AI config invalid: anthropic provider requires ai_api_key');
            }
            return;
        }

        if ($providerId === 'openai_compatible') {
            if ($baseUrl === false || $baseUrl === '' || $baseUrl === null) {
                throw new RuntimeException('AI config invalid: openai_compatible provider requires ai_base_url');
            }
            return;
        }

        throw new RuntimeException('AI config invalid: unknown provider "' . $providerId . '"');
    }
}
