<?php

class AnthropicProvider implements AIProviderInterface
{
    private $api_key;
    private $url;
    private $model;
    private $last_request_time = 0;
    private $rate_limit_delay = 1;

    public function __construct($api_key, ?string $model = null, ?string $baseUrl = null)
    {
        $this->api_key = $api_key;
        $this->url = $baseUrl ?? 'https://api.anthropic.com/v1/messages';
        $this->model = $model ?? 'claude-3-7-sonnet-20250219';
    }

    public function getId(): string
    {
        return 'anthropic';
    }

    public function complete(array $messages, AICompletionOptions $options): AICompletionResult
    {
        $start = microtime(true);

        try {
            $result = $this->executeComplete($messages, $options);
            $text = isset($result['content'][0]['text']) ? (string) $result['content'][0]['text'] : '';

            if ($text === '') {
                throw new AIProviderException('Missing content in Anthropic response');
            }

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

        $system = is_null($options->system)
            ? "You are an expert on Governance, Risk Management and Compliance (GRC) and have been hired by an organization to help them improve their program using SimpleRisk as the GRC tool of choice. You are working with some people who are new to working with GRC."
            : $options->system;

        $data = [
            'model' => $this->model,
            'max_tokens' => $options->maxTokens,
            'system' => $system,
            'messages' => $messages,
        ];

        $headers = [
            'Content-Type: application/json',
            'x-api-key: ' . $this->api_key,
            'anthropic-version: 2023-06-01',
        ];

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

                if ($http_status !== 200) {
                    write_debug_log("Curl returned an HTTP status of {$http_status}");

                    if ($http_status === 400) {
                        $errorData = json_decode($response, true);
                        $message = is_array($errorData) ? ($errorData['error']['message'] ?? '') : '';
                        if (!empty($message)) {
                            write_debug_log('Anthropic API Error: 400');
                            throw new AIProviderException('Anthropic API Error: 400 - ' . $message);
                        }
                        write_debug_log('Anthropic API Error: 400 - Bad request for Anthropic API');
                        throw new AIProviderException('Anthropic API Error: 400 - Bad request for Anthropic API');
                    }

                    if ($http_status === 402) {
                        $message = 'Payment required: Please add credits to your Anthropic API account.';
                        set_alert(true, 'bad', $message);
                        write_debug_log('Anthropic API Error: 402 - Payment required for Anthropic API');
                        throw new AIProviderException('Anthropic API Error: 402 - Payment required for Anthropic API');
                    }

                    if ($http_status === 429) {
                        write_debug_log('Anthropic API Error: 429 - Rate limit hit for Anthropic API');
                        throw new AIProviderException('Anthropic API Error: 429 - Rate limit hit for Anthropic API');
                    }

                    if ($http_status === 529) {
                        write_debug_log('Anthropic API Error: 529 - The Anthropic API is overloaded');
                        throw new AIProviderException('Anthropic API Error: 529 - The Anthropic API is overloaded');
                    }

                    throw new AIProviderException('HTTP error: ' . $http_status);
                }

                $result = json_decode($response, true);
                if (!is_array($result)) {
                    throw new AIProviderException('Invalid JSON response from Anthropic provider');
                }

                return $result;
            } catch (AIProviderException $e) {
                if (($http_status === 429 || $http_status === 529) && $retries < $maxRetries) {
                    write_debug_log('Anthropic provider retry after HTTP ' . $http_status);
                    usleep(500000);
                    $retries++;
                    continue;
                }

                throw $e;
            }
        }

        throw new AIProviderException('Anthropic API request failed after retries');
    }

    public function callClaudeAPI($messages, $max_tokens = 300, $system = null)
    {
        $result = $this->complete($messages, new AICompletionOptions($max_tokens, $system));

        return [
            'content' => [
                ['text' => $result->text],
            ],
        ];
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

            $result = $this->callClaudeAPI($messages, 5);

            return isset($result['content'][0]['text']) && trim($result['content'][0]['text']) !== '';
        } catch (Throwable $e) {
            return false;
        }
    }

    private function rateLimit(): void
    {
        $current_time = microtime(true);
        $time_since_last_request = $current_time - $this->last_request_time;

        if ($time_since_last_request < $this->rate_limit_delay) {
            usleep((int) (($this->rate_limit_delay - $time_since_last_request) * 1000000));
        }

        $this->last_request_time = microtime(true);
    }
}
