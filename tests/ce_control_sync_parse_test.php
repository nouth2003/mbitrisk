<?php

declare(strict_types=1);

/**
 * P6.5a — control sync ID parsing tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_control_sync_parse_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_control_lifecycle.php';

function assert_eq_array(array $expected, array $actual, string $label): void
{
    sort($expected);
    sort($actual);
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . json_encode($expected) . ", got " . json_encode($actual) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

$_POST = [
    'control_ids_json' => '[101,102,103]',
    'ce_status' => 'current',
    'tab_context' => 'mitigation',
];
assert_eq_array([101, 102, 103], ce_control_lifecycle_parse_sync_control_ids(), 'control_ids_json');

$_POST = [
    'control_ids' => ['5', '9'],
    'ce_status' => 'current',
    'tab_context' => 'mitigation',
];
assert_eq_array([5, 9], ce_control_lifecycle_parse_sync_control_ids(), 'control_ids array');

$_POST = [
    'control_ids_present' => '1',
    'control_ids' => [],
    'ce_status' => 'planned',
    'tab_context' => 'target_risk',
];
assert_eq_array([], ce_control_lifecycle_parse_sync_control_ids(), 'explicit empty clear');

$_POST = [
    'mitigation_controls' => [44, 55],
    'ce_status' => 'current',
    'tab_context' => 'mitigation',
];
assert_eq_array([44, 55], ce_control_lifecycle_parse_sync_control_ids(), 'mitigation_controls fallback');

$_POST = [
    'target_controls' => [77],
    'ce_status' => 'planned',
    'tab_context' => 'target_risk',
];
assert_eq_array([77], ce_control_lifecycle_parse_sync_control_ids(), 'target_controls planned path');

echo "All ce_control_sync_parse_test checks passed.\n";
