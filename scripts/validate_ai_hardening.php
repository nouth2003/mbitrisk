<?php
/**
 * AI production hardening v2 validation (offline unit checks).
 * Run: php scripts/validate_ai_hardening.php
 */

if (!function_exists('get_setting')) {
    function get_setting($name, $default = false, $use_cache = true)
    {
        return $default;
    }
}
if (!function_exists('update_setting')) {
    function update_setting($name, $value): void
    {
    }
}
if (!function_exists('write_debug_log')) {
    function write_debug_log($message): void
    {
    }
}
if (!function_exists('set_alert')) {
    function set_alert($show, $type, $message): void
    {
    }
}

require_once __DIR__ . '/../includes/ce_ai/contracts/AIProviderInterface.php';
require_once __DIR__ . '/../includes/ce_ai/contracts/AICompletionOptions.php';
require_once __DIR__ . '/../includes/ce_ai/contracts/AICompletionResult.php';
require_once __DIR__ . '/../includes/ce_ai/contracts/AIProviderException.php';
require_once __DIR__ . '/../includes/ce_ai/config/AIConfigRepository.php';
require_once __DIR__ . '/../includes/ce_ai/client/CurlRequestExecutor.php';
require_once __DIR__ . '/../includes/ce_ai/parser/HtmlResponseParser.php';
require_once __DIR__ . '/../includes/ce_ai/providers/OpenAICompatibleProvider.php';
require_once __DIR__ . '/../includes/ce_ai/helpers.php';
require_once __DIR__ . '/../includes/ce_ai/health.php';
require_once __DIR__ . '/../includes/ce_ai/services/RecommendationService.php';

$passed = 0;
$failed = 0;

function assert_true(bool $cond, string $name): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$name}\n";
    } else {
        $failed++;
        echo "FAIL: {$name}\n";
    }
}

// H1: Fallback loop protection
$ref = new ReflectionClass(RecommendationService::class);
$prop = $ref->getProperty('fallbackAttempted');
$prop->setAccessible(true);
$prop->setValue(null, true);
$threw = false;
try {
    RecommendationService::executeLegacyFallback('ctx');
} catch (RuntimeException $e) {
    $threw = $e->getMessage() === 'AI fallback already attempted';
}
$prop->setValue(null, false);
assert_true($threw, 'Task1: double fallback throws RuntimeException');

// H2: Curl retry only network
$curlSource = file_get_contents(__DIR__ . '/../includes/ce_ai/client/CurlRequestExecutor.php');
assert_true(strpos($curlSource, '$httpCode >= 500') === false, 'Task2: CurlRequestExecutor does not retry HTTP 5xx');
assert_true(strpos($curlSource, 'isNetworkError') !== false, 'Task2: CurlRequestExecutor has network error detection');

$anthropicSource = file_get_contents(__DIR__ . '/../includes/ce_ai/providers/AnthropicProvider.php');
assert_true(strpos($anthropicSource, '$maxRetries = 1') !== false, 'Task2: Anthropic provider max 1 retry');

$openaiSource = file_get_contents(__DIR__ . '/../includes/ce_ai/providers/OpenAICompatibleProvider.php');
assert_true(strpos($openaiSource, '$maxRetries = 1') !== false, 'Task2: OpenAI provider max 1 retry');

// H3: Logging privacy
$helpersSource = file_get_contents(__DIR__ . '/../includes/ce_ai/helpers.php');
assert_true(strpos($helpersSource, 'ce_ai_sanitize_log_error') !== false, 'Task3: error sanitization exists');
assert_true(strpos($helpersSource, 'substr($error_message, 0, 500)') !== false, 'Task3: error truncated to 500 chars');

$sanitized = ce_ai_sanitize_log_error("line1\nline2" . str_repeat('x', 600));
assert_true(strpos($sanitized, "\n") === false, 'Task3: newlines stripped from errors');
assert_true(strlen($sanitized) <= 500, 'Task3: error max 500 chars');

// H4: HTML sanitization
$tableHtml = '<table class="table"><tr><td>Test</td></tr></table>';
$sanitizedTable = HtmlResponseParser::sanitizeForDisplay($tableHtml);
assert_true(strpos($sanitizedTable, '<table class="table">') !== false, 'Task5/6: table with allowed class preserved');
assert_true(strpos($sanitizedTable, 'Test') !== false, 'Task6: table cell content preserved');

$unsafeHtml = '<script>alert(1)</script><div onclick="hack()" id="x" data-foo="bar" class="row" style="color:red">test</div>';
$sanitizedUnsafe = HtmlResponseParser::sanitizeForDisplay($unsafeHtml);
assert_true(stripos($sanitizedUnsafe, '<script') === false, 'Task6: script removed');
assert_true(stripos($sanitizedUnsafe, 'onclick') === false, 'Task6: onclick removed');
assert_true(stripos($sanitizedUnsafe, 'class=') === false, 'Task6: disallowed classes stripped');

// H5: OpenAI extractContent formats
$provider = new OpenAICompatibleProvider('key', 'test-model', 'http://127.0.0.1:1');
$method = (new ReflectionClass($provider))->getMethod('extractContent');
$method->setAccessible(true);

$fmt1 = $method->invoke($provider, ['choices' => [['message' => ['content' => 'hello']]]]);
$fmt2 = $method->invoke($provider, ['message' => ['content' => 'world']]);
$fmt3 = $method->invoke($provider, ['response' => 'ok']);
assert_true($fmt1 === 'hello' && $fmt2 === 'world' && $fmt3 === 'ok', 'Task5: all OpenAI response formats supported');

$emptyThrew = false;
try {
    $method->invoke($provider, ['choices' => []]);
} catch (AIProviderException $e) {
    $emptyThrew = true;
}
assert_true($emptyThrew, 'Task5: empty content throws AIProviderException');

// H6: Config migration
$configSource = file_get_contents(__DIR__ . '/../includes/ce_ai/config/AIConfigRepository.php');
assert_true(strpos($configSource, 'migrateFromLegacyIfNeeded') !== false, 'Task6: migration method present');
$upgradeSource = file_get_contents(__DIR__ . '/../includes/upgrade.php');
assert_true(strpos($upgradeSource, 'upgrade_from_20260745001') !== false, 'Task6: upgrade hook present');

// H7: Health check
$health = ce_ai_health_check();
assert_true(
    isset($health['provider'], $health['model'], $health['configured'], $health['last_status'])
    && !array_key_exists('api_key', $health),
    'Task8: health check returns safe fields'
);

// H8: Feature flag routing + no recursive fallback
$recSource = file_get_contents(__DIR__ . '/../includes/ce_ai/services/RecommendationService.php');
assert_true(strpos($recSource, 'generateLegacy') !== false, 'Task9: legacy path exists');
assert_true(strpos($recSource, 'generateWithProvider') !== false, 'Task9: new provider path exists');
assert_true(strpos($recSource, 'ask_anthropic_for_recommendations') === false, 'Task1: generateLegacy does not call ask_anthropic');
assert_true(strpos($recSource, 'self::generate(') === false, 'Task1: generateLegacy does not call generate()');

$aiSource = file_get_contents(__DIR__ . '/../includes/artificial_intelligence.php');
assert_true(strpos($aiSource, 'executeLegacyFallback') !== false, 'Task1: fallback uses executeLegacyFallback');

// H9: Bad config throws
require_once __DIR__ . '/../includes/ce_ai/AIProviderFactory.php';
$badConfigThrew = false;
try {
    AIProviderFactory::create('anthropic', ['api_key' => '']);
} catch (RuntimeException $e) {
    $badConfigThrew = true;
}
assert_true($badConfigThrew, 'Task3/9: empty API key rejected by factory');

echo "\nResults: {$passed} passed, {$failed} failed\n";

exit($failed > 0 ? 1 : 0);
