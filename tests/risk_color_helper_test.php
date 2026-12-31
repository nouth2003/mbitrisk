<?php

declare(strict_types=1);

/**
 * SSOT risk color helper tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/risk_color_helper_test.php
 */

require_once dirname(__DIR__) . '/includes/risk_color_helper.php';

function rch_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$expected = [
    'very_high' => '#FF0000',
    'high' => '#FFA500',
    'medium' => '#FFFF00',
    'low' => '#00CD00',
];

$config = get_risk_color_config();
rch_assert(isset($config['levels']['low']['color']), 'config has levels structure');

foreach ($expected as $key => $hex) {
    rch_assert(get_risk_color_by_level($key) === $hex, "get_risk_color_by_level({$key})");
    rch_assert(get_risk_label($key) !== '', "get_risk_label({$key})");
}

rch_assert(get_risk_color_by_level('Very High') === $expected['very_high'], 'canonical Very High');
rch_assert(get_likelihood_impact_scale_color(1) === $expected['low'], 'L/I scale 1');
rch_assert(get_likelihood_impact_scale_color(5) === $expected['very_high'], 'L/I scale 5');

$payload = risk_color_js_payload();
rch_assert(isset($payload['map']['low']), 'JS payload map');
rch_assert(isset($payload['gradient']['very_high']), 'JS payload gradient');

fwrite(STDOUT, "All risk color helper tests passed.\n");
