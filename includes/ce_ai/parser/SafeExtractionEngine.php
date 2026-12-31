<?php

class SafeExtractionEngine
{
    public static function extractText(AICompletionResult $result, string $format = 'auto'): string
    {
        if ($result->text !== '') {
            return $result->text;
        }

        $raw = $result->raw;

        if ($format === 'anthropic' || $format === 'auto') {
            if (isset($raw['content'][0]['text'])) {
                return (string) $raw['content'][0]['text'];
            }
        }

        if ($format === 'openai_compatible' || $format === 'auto') {
            if (isset($raw['choices'][0]['message']['content'])) {
                return (string) $raw['choices'][0]['message']['content'];
            }
        }

        return '';
    }

    public static function extractJson(string $raw, array $requiredKeys = []): ?array
    {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return self::validateRequiredKeys($decoded, $requiredKeys);
        }

        if (preg_match('/```json\s*(.*?)\s*```/s', $raw, $matches)) {
            $decoded = json_decode($matches[1], true);
            if (is_array($decoded)) {
                return self::validateRequiredKeys($decoded, $requiredKeys);
            }
        }

        if (preg_match('/\{.*\}/s', $raw, $matches)) {
            $decoded = json_decode($matches[0], true);
            if (is_array($decoded)) {
                return self::validateRequiredKeys($decoded, $requiredKeys);
            }
        }

        $legacy = JsonResponseParser::parseLegacyFields($raw);
        if (!empty($legacy['details']) || !empty($legacy['mitigation'])) {
            return $legacy;
        }

        return null;
    }

    private static function validateRequiredKeys(array $data, array $requiredKeys): ?array
    {
        foreach ($requiredKeys as $key) {
            if (!array_key_exists($key, $data)) {
                return null;
            }
        }
        return $data;
    }
}
