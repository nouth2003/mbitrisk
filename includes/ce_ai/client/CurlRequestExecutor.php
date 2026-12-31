<?php

class CurlRequestExecutor
{
    /**
     * @return array{response: string, http_code: int}
     */
    public static function post(
        string $url,
        array $headers,
        string $body,
        int $connectTimeout = 5,
        int $timeout = 30,
        bool $retryOnNetworkError = true
    ): array {
        $attempt = 0;
        $maxAttempts = $retryOnNetworkError ? 2 : 1;
        $lastException = null;

        while ($attempt < $maxAttempts) {
            $attempt++;

            try {
                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
                curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $connectTimeout);
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

                $response = curl_exec($ch);
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

                if (curl_errno($ch)) {
                    $error = curl_error($ch);
                    curl_close($ch);
                    throw new AIProviderException('Network error: ' . $error);
                }

                curl_close($ch);

                if ($response === false || $response === '') {
                    throw new AIProviderException('Empty response from provider');
                }

                return [
                    'response' => $response,
                    'http_code' => $httpCode,
                ];
            } catch (AIProviderException $e) {
                $lastException = $e;

                if (self::isNetworkError($e) && $attempt < $maxAttempts) {
                    usleep(200000);
                    continue;
                }

                throw $e;
            }
        }

        throw $lastException ?? new AIProviderException('Request failed after retries');
    }

    private static function isNetworkError(AIProviderException $e): bool
    {
        return strpos($e->getMessage(), 'Network error:') === 0;
    }
}
