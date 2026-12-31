<?php

class AIConfigRepository
{
    private const DEFAULT_PROVIDER = 'anthropic';
    private const DEFAULT_MODEL_ANTHROPIC = 'claude-3-7-sonnet-20250219';
    private const DEFAULT_URL_ANTHROPIC = 'https://api.anthropic.com/v1/messages';
    private const DEFAULT_URL_OPENAI = 'http://127.0.0.1:11434/v1/chat/completions';

    private static $consistencyChecked = false;

    public static function getActiveProvider(): string
    {
        $provider = get_setting('ai_provider', false, false);
        if ($provider !== false && $provider !== '') {
            return (string) $provider;
        }
        return self::DEFAULT_PROVIDER;
    }

    public static function getApiKey()
    {
        self::checkKeyConsistency();

        $key = get_setting('ai_api_key', false, false);
        if ($key !== false && $key !== '') {
            return $key;
        }
        return get_setting('anthropic_api_key', false, false);
    }

    public static function getModel(): string
    {
        $model = get_setting('ai_model', false, false);
        if ($model !== false && $model !== '') {
            return (string) $model;
        }
        if (self::getActiveProvider() === 'openai_compatible') {
            return 'llama3';
        }
        return self::DEFAULT_MODEL_ANTHROPIC;
    }

    public static function getBaseUrl(): string
    {
        $url = get_setting('ai_base_url', false, false);
        if ($url !== false && $url !== '') {
            return (string) $url;
        }
        if (self::getActiveProvider() === 'openai_compatible') {
            return self::DEFAULT_URL_OPENAI;
        }
        return self::DEFAULT_URL_ANTHROPIC;
    }

    public static function toArray(): array
    {
        self::checkKeyConsistency();

        return [
            'provider' => self::getActiveProvider(),
            'api_key' => self::getApiKey(),
            'model' => self::getModel(),
            'base_url' => self::getBaseUrl(),
        ];
    }

    public static function save(array $config): void
    {
        if (isset($config['provider'])) {
            update_setting('ai_provider', $config['provider']);
        }
        if (isset($config['api_key']) && $config['api_key'] !== '') {
            update_setting('ai_api_key', $config['api_key']);
            update_setting('anthropic_api_key', $config['api_key']);
        }
        if (isset($config['model'])) {
            update_setting('ai_model', $config['model']);
        }
        if (array_key_exists('base_url', $config)) {
            update_setting('ai_base_url', $config['base_url']);
        }
    }

    public static function clearApiKey(): void
    {
        delete_setting('ai_api_key');
        delete_setting('anthropic_api_key');
    }

    public static function hasApiKey(): bool
    {
        $key = self::getApiKey();
        return $key !== false && $key !== '';
    }

    public static function migrateFromLegacyIfNeeded(): void
    {
        static $ran = false;

        if ($ran) {
            return;
        }

        $ran = true;

        if (!function_exists('get_setting')) {
            return;
        }

        $provider = get_setting('ai_provider', false, false);
        if ($provider === false || $provider === '') {
            if (function_exists('update_or_insert_setting')) {
                update_or_insert_setting('ai_provider', 'anthropic');
            } elseif (function_exists('update_setting')) {
                update_setting('ai_provider', 'anthropic');
            }
        }

        $aiKey = get_setting('ai_api_key', false, false);
        $anthropicKey = get_setting('anthropic_api_key', false, false);

        if (($aiKey === false || $aiKey === '') && $anthropicKey !== false && $anthropicKey !== '') {
            if (function_exists('update_setting')) {
                update_setting('ai_api_key', $anthropicKey);
            }
        }
    }

    private static function checkKeyConsistency(): void
    {
        if (self::$consistencyChecked) {
            return;
        }

        self::$consistencyChecked = true;

        self::migrateFromLegacyIfNeeded();

        $aiKey = get_setting('ai_api_key', false, false);
        $anthropicKey = get_setting('anthropic_api_key', false, false);

        if (
            $aiKey !== false && $aiKey !== ''
            && $anthropicKey !== false && $anthropicKey !== ''
            && $aiKey !== $anthropicKey
        ) {
            write_debug_log('AI_CONFIG_WARNING: ai_api_key and anthropic_api_key differ — dual-read may return unexpected key');
        }
    }
}
