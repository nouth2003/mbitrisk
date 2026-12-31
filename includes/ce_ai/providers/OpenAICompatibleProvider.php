<?php

class OpenAICompatibleProvider implements AIProviderInterface
{
    private $api_key;
    private $url;
    private $model;

    public function __construct($api_key, ?string $model = null, ?string $baseUrl = null)
    {
        $this->api_key = $api_key;
        $this->url = $baseUrl ?? 'http://127.0.0.1:11434/v1/chat/completions';
        $this->model = $model ?? 'llama3';
    }

    public function getId(): string
    {
        return 'openai_compatible';
    }

    public function complete(array $messages, AICompletionOptions $options): AICompletionResult
    {
        $start = microtime(true);

        try {
            $result = $this->executeComplete($messages, $options);
            $text = $this->extractContent($result);

            log_ai_event([
                'provider' => $this->getId(),
                'model' => $this->model,
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
                'status' => 'success',
            ]);

            return new AICompletionResult($text, $result, $this->model, $this->getId());
        } catch (Throwable $e) {
            log_ai_event([
                'provider' => $this->getId(),
                'model' => $this->model,
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
                'status' => 'error',
                'error_message' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    private function executeComplete(array $messages, AICompletionOptions $options): array
    {
        $retries = 0;
        $maxRetries = 1;
        $http_status = 0;

        $payloadMessages = $messages;

        if (!is_null($options->system) && $options->system !== '') {
            array_unshift($payloadMessages, [
                'role' => 'system',
                'content' => $options->system,
            ]);
        }

        $data = [
            'model' => $this->model,
            'messages' => $payloadMessages,
            'max_tokens' => $options->maxTokens,
        ];

        $headers = ['Content-Type: application/json'];
        if (!empty($this->api_key)) {
            $headers[] = 'Authorization: Bearer ' . $this->api_key;
        }

        while ($retries <= $maxRetries) {
            try {
                $http = CurlRequestExecutor::post(
                    $this->url,
                    $headers,
                    json_encode($data),
                    5,
                    30,
                    true
                );

                $response = $http['response'];
                $http_status = $http['http_code'];

                if ($http_status >= 400) {
                    write_debug_log("OpenAI-compatible API returned HTTP status {$http_status}");

                    if ($http_status === 429 || $http_status === 503) {
                        throw new AIProviderException('HTTP error: ' . $http_status);
                    }

                    throw new AIProviderException('HTTP error: ' . $http_status);
                }

                $result = json_decode($response, true);
                if (!is_array($result)) {
                    throw new AIProviderException('Invalid JSON response from OpenAI-compatible provider');
                }

                return $result;
            } catch (AIProviderException $e) {
                if (($http_status === 429 || $http_status === 503) && $retries < $maxRetries) {
                    write_debug_log('OpenAI-compatible provider retry after HTTP ' . $http_status);
                    usleep(500000);
                    $retries++;
                    continue;
                }

                throw $e;
            }
        }

        throw new AIProviderException('OpenAI-compatible API request failed after retries');
    }

    /**
     * @throws AIProviderException
     */
    private function extractContent(array $response): string
    {
        if (isset($response['choices'][0]['message']['content'])) {
            $text = trim((string) $response['choices'][0]['message']['content']);
            if ($text !== '') {
                return $text;
            }
        }

        if (isset($response['message']['content'])) {
            $text = trim((string) $response['message']['content']);
            if ($text !== '') {
                return $text;
            }
        }

        if (isset($response['response'])) {
            $text = trim((string) $response['response']);
            if ($text !== '') {
                return $text;
            }
        }

        throw new AIProviderException('Missing content in OpenAI-compatible response');
    }

    public function test(): bool
    {
        try {
            $messages = [
                [
                    'role' => 'user',
                    'content' => 'Return only OK',
                ],
            ];

            $result = $this->complete($messages, AICompletionOptions::withMaxTokens(5));

            return trim($result->text) !== '';
        } catch (Throwable $e) {
            return false;
        }
    }
}
