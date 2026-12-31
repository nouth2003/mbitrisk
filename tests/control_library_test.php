<?php

declare(strict_types=1);

/**
 * Control Library — unit tests (no DB required for catalog).
 *
 * Run: php tests/control_library_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/control_library.php';

$failures = 0;

function cl_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

$all = get_all_controls();
cl_assert(count($all) >= 30 && count($all) <= 55, 'catalog size 30-55 controls');

$access = get_controls_by_domain('Access Control');
cl_assert(count($access) >= 5, 'Access Control domain filter');

$mfa = get_controls_by_tag('mfa');
cl_assert(count($mfa) >= 1, 'MFA tag filter');

$iso = get_controls_by_framework('ISO27001');
cl_assert(count($iso) >= 15, 'ISO27001 framework filter');

$ctrl = control_library_get_by_id('NIST_MFA');
cl_assert($ctrl !== null && ($ctrl['name'] ?? '') !== '', 'lookup NIST_MFA');

$candidate = control_library_to_optimizer_candidate($ctrl);
cl_assert(($candidate['library'] ?? false) === true, 'optimizer candidate library flag');
cl_assert(($candidate['ce_l'] ?? 0) > 0, 'optimizer candidate has ce_l');

$preventive = control_library_ce_from_type('preventive', 0.20, 0.20);
$detective = control_library_ce_from_type('detective', 0.20, 0.20);
$corrective = control_library_ce_from_type('corrective', 0.20, 0.20);
cl_assert($preventive['ce_l'] > $corrective['ce_l'], 'preventive > corrective on L');
cl_assert($corrective['ce_i'] > $preventive['ce_i'], 'corrective > preventive on I');

$for_risk = get_controls_for_risk([
    'subject' => 'Unauthorized access and weak authentication on cloud systems',
    'confidentiality_impact' => 4,
]);
cl_assert(count($for_risk) >= 1, 'risk keyword matching returns controls');
$has_auth = false;
foreach ($for_risk as $row) {
    foreach ((array) ($row['tags'] ?? []) as $tag) {
        if (str_contains((string) $tag, 'auth')) {
            $has_auth = true;
        }
    }
}
cl_assert($has_auth, 'auth-related risk gets auth controls');

$explain = control_library_explain($ctrl);
cl_assert(strlen($explain) > 20, 'control explanation generated');

echo $failures === 0 ? "\nAll control library tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
