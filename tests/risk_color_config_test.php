<?php

declare(strict_types=1);

/**
 * P6.x — centralized risk color palette tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/risk_color_config_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';

function rc_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$expected = [
    
    'very_high' => '#FF0000',
    'high'      => '#FFA500',
    'medium'    => '#FFFF00',
    'low'       => '#00CD00',
];

foreach ($expected as $key => $hex) {
    rc_assert(getRiskColor($key) === $hex, "palette key {$key}");
}

rc_assert(getRiskColor('Very High') === $expected['very_high'], 'canonical Very High');
rc_assert(getRiskColor('Critical Risk') === $expected['very_high'], 'appetite Critical Risk');
rc_assert(getRiskColor('No Risk') === '#FFFFFF', 'appetite No Risk / insignificant');

$jsMap = risk_color_map_for_js();
rc_assert($jsMap['very_high'] === $expected['very_high'], 'JS map very_high');
rc_assert(isset($jsMap['insignificant']), 'JS map includes insignificant');

fwrite(STDOUT, "All risk color config tests passed.\n");
