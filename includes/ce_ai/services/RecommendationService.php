<?php

class RecommendationService
{
    private static $fallbackAttempted = false;

    public static function generate($context_content)
    {
        self::$fallbackAttempted = false;

        if (!ce_ai_use_new_provider_layer()) {
            return self::generateLegacy($context_content);
        }

        return self::generateWithProvider($context_content);
    }

    public static function executeLegacyFallback($context_content)
    {
        if (self::$fallbackAttempted === true) {
            throw new RuntimeException('AI fallback already attempted');
        }

        self::$fallbackAttempted = true;

        return self::generateLegacy($context_content);
    }

    public static function generateLegacy($context_content)
    {
        $messages = RecommendationPromptBuilder::buildInitialMessages($context_content);
        $start = microtime(true);

        try {
            $anthropic_api_key = AIConfigRepository::getApiKey();

            $client = new ClaudeAPIClient($anthropic_api_key);

            $result = $client->callClaudeAPI($messages, 8192);

            if (isset($result['content'][0]['text'])) {
                $messages[] = [
                    'role' => 'assistant',
                    'content' => $result['content'][0]['text'],
                ];

                $messages[] = [
                    'role' => 'user',
                    'content' => RecommendationPromptBuilder::buildCritiqueUserMessage(),
                ];

                $result = $client->callClaudeAPI($messages, 8192);

                if (isset($result['content'][0]['text'])) {
                    $messages[] = [
                        'role' => 'assistant',
                        'content' => $result['content'][0]['text'],
                    ];

                    $messages[] = [
                        'role' => 'user',
                        'content' => RecommendationPromptBuilder::buildRefinementUserMessage(),
                    ];

                    $result = $client->callClaudeAPI($messages, 8192);
                }

                update_setting('ai_display_recommendations', $result['content'][0]['text']);

                log_ai_event([
                    'provider' => 'anthropic',
                    'model' => AIConfigRepository::getModel(),
                    'latency_ms' => round((microtime(true) - $start) * 1000, 2),
                    'status' => 'success',
                ]);

                self::logGeneratedRecommendation(
                    $result['content'][0]['text'],
                    'anthropic',
                    AIConfigRepository::getModel()
                );

                return $result['content'][0]['text'];
            }

            log_ai_event([
                'provider' => 'anthropic',
                'model' => AIConfigRepository::getModel(),
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
                'status' => 'error',
                'error_message' => 'Unexpected response format',
            ]);

            write_debug_log('Unexpected response format from legacy ClaudeAPIClient');

            return false;
        } catch (Throwable $e) {
            log_ai_event([
                'provider' => 'anthropic',
                'model' => AIConfigRepository::getModel(),
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
                'status' => 'error',
                'error_message' => $e->getMessage(),
            ]);

            write_debug_log('Error: ' . ce_ai_sanitize_log_error($e->getMessage()));

            return false;
        }
    }

    private static function generateWithProvider($context_content)
    {
        $messages = RecommendationPromptBuilder::buildInitialMessages($context_content);
        $options = AICompletionOptions::withMaxTokens(8192);
        $start = microtime(true);

        $provider = AIProviderFactory::createFromConfig();
        $format = $provider->getId() === 'openai_compatible' ? 'openai_compatible' : 'anthropic';

        $completion = $provider->complete($messages, $options);
        $text = SafeExtractionEngine::extractText($completion, $format);

        if ($text === '') {
            throw new AIProviderException('Unexpected response format: empty text from provider');
        }

        $messages[] = ['role' => 'assistant', 'content' => $text];
        $messages[] = ['role' => 'user', 'content' => RecommendationPromptBuilder::buildCritiqueUserMessage()];

        $completion = $provider->complete($messages, $options);
        $text = SafeExtractionEngine::extractText($completion, $format);

        if ($text !== '') {
            $messages[] = ['role' => 'assistant', 'content' => $text];
            $messages[] = ['role' => 'user', 'content' => RecommendationPromptBuilder::buildRefinementUserMessage()];

            $completion = $provider->complete($messages, $options);
            $text = SafeExtractionEngine::extractText($completion, $format);
        }

        if ($text === '') {
            throw new AIProviderException('Unexpected response format: empty text after refinement');
        }

        update_setting('ai_display_recommendations', $text);

        log_ai_event([
            'provider' => $provider->getId(),
            'model' => AIConfigRepository::getModel(),
            'latency_ms' => round((microtime(true) - $start) * 1000, 2),
            'status' => 'success',
        ]);

        self::logGeneratedRecommendation(
            $text,
            $provider->getId(),
            AIConfigRepository::getModel()
        );

        return $text;
    }

    private static function logGeneratedRecommendation(string $text, string $provider, string $model): void
    {
        if (!ce_ai_decision_logging_enabled()) {
            return;
        }

        $event = new AIDecisionEvent();
        $event->entityType = 'ai_recommendation';
        $event->entityId = null;
        $event->decisionType = 'ai_generated';
        $event->aiRecommendation = $text;
        $event->provider = $provider;
        $event->model = $model;
        $event->userId = (int) ($_SESSION['uid'] ?? 0) ?: null;

        $logId = DecisionLogService::log($event);
        if ($logId > 0 && function_exists('update_setting')) {
            update_setting('ai_last_recommendation_log_id', $logId);
        }
    }
}
