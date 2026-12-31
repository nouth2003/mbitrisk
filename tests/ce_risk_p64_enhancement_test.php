<?php

declare(strict_types=1);

/**
 * P6.4 — Control enhancement model (local vs global).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p64_enhancement_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_control_enhancement.php';

$failures = 0;

function p64_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

p64_assert(function_exists('ce_enhancement_normalize_scope'), 'normalize_scope exists');
p64_assert(function_exists('ce_enhancement_preview_global'), 'preview_global exists');
p64_assert(function_exists('ce_enhancement_submit_global_request'), 'submit_global_request exists');

p64_assert(ce_enhancement_normalize_scope('local') === CE_ENHANCEMENT_SCOPE_LOCAL, 'local scope');
p64_assert(ce_enhancement_normalize_scope('global') === CE_ENHANCEMENT_SCOPE_GLOBAL, 'global scope');
p64_assert(ce_enhancement_normalize_scope('invalid') === CE_ENHANCEMENT_SCOPE_LOCAL, 'invalid defaults local');

p64_assert(ce_enhancement_normalize_fraction(50) === 0.5, 'percent to fraction');
p64_assert(ce_enhancement_normalize_fraction(0.5) === 0.5, 'fraction unchanged');

$line = ce_enhancement_explain_line(1, 'WAF', CE_ENHANCEMENT_SCOPE_LOCAL, 0.5, 0.4, 0.8, 0.6, 0);
p64_assert(str_contains($line, 'WAF'), 'local explain mentions control');

$gline = ce_enhancement_explain_line(1, 'WAF', CE_ENHANCEMENT_SCOPE_GLOBAL, 0.5, 0.4, 0.8, 0.6, 12);
p64_assert(str_contains($gline, '12'), 'global explain mentions risk count');

if (function_exists('ce_enhancement_tables_ready') && ce_enhancement_tables_ready()) {
    p64_assert(true, 'P6.4 tables present');
} else {
    echo "SKIP: P6.4 tables not installed (run DB upgrade)\n";
}

echo $failures === 0 ? "\nAll P6.4 tests passed.\n" : "\n{$failures} failure(s).\n";
exit($failures > 0 ? 1 : 0);
