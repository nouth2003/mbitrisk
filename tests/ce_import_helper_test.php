<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Unit tests for CE import helper + normalize (no DB required).
 *
 * Run: php tests/ce_import_helper_test.php
 *
 * Expected CE test row (integration, when DB available):
 *   external_id=TEST-001, subject=Test Risk,
 *   oce_l=0.5, oce_i=0.5, target_ce_l=0.2, target_ce_i=0.2
 * First import → 1 risk + SYN-IMPORT-CUR-{id} + SYN-IMPORT-TGT-{id}
 * Re-import   → still 1 risk, controls updated in place
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/ce_import_helper.php';
require_once $root . '/includes/ce_likelihood_impact.php';

$failed = 0;

function assert_true(bool $cond, string $msg): void
{
    global $failed;
    if (!$cond) {
        echo "FAIL: {$msg}\n";
        $failed++;
    } else {
        echo "OK:   {$msg}\n";
    }
}

assert_true(ce_import_clamp_ce(0) === CE_IMPORT_CE_MIN, 'CE=0 clamps to 0.01');
assert_true(ce_import_clamp_ce(1) === CE_IMPORT_CE_MAX, 'CE=1 clamps to 0.99');
assert_true(abs((ce_import_clamp_ce(50) ?? 0) - 0.5) < 0.0001, 'CE=50% → 0.5');
assert_true(ce_import_clamp_ce(null) === null, 'null stays null');

$row_li = ['likelihood' => 3, 'impact' => 4];
assert_true(ce_import_is_ce_based_row($row_li) === false, 'L/I-only row is not CE-based');

$test_row = [
    'external_id' => 'TEST-001',
    'subject' => 'Test Risk',
    'oce_l' => 0.5,
    'oce_i' => 0.5,
    'target_ce_l' => 0.2,
    'target_ce_i' => 0.2,
];
assert_true(ce_import_is_ce_based_row($test_row) === true, 'TEST-001 row is CE-based');

$norm = ce_import_normalize_ce_input($test_row);
assert_true($norm['ok'] === true, 'normalize ok');
assert_true($norm['is_ce_based'] === true, 'normalize is_ce_based');
assert_true(abs(($norm['current']['l'] ?? 0) - 0.5) < 0.0001, 'current.l=0.5');
assert_true(abs(($norm['current']['i'] ?? 0) - 0.5) < 0.0001, 'current.i=0.5');
assert_true(abs(($norm['target']['l'] ?? 0) - 0.2) < 0.0001, 'target.l=0.2');
assert_true(abs(($norm['target']['i'] ?? 0) - 0.2) < 0.0001, 'target.i=0.2');

$row_mapped = ['ce_likelihood' => 0.2, 'ce_impact' => 0.3];
assert_true(ce_import_is_ce_based_row($row_mapped) === true, 'mapped ce_likelihood is CE-based');

$php_norm = normalizeCeInput(['oce_l' => 0.25, 'oce_i' => 0.35, 'target_ce_l' => 0.55]);
assert_true($php_norm['current'] !== null, 'normalizeCeInput reads oce_l');
assert_true($php_norm['target'] !== null, 'normalizeCeInput reads target_ce_l');

assert_true(
    ce_import_synthetic_control_number(42, 'current') === 'SYN-IMPORT-CUR-42',
    'current control_number key'
);
assert_true(
    ce_import_synthetic_control_number(42, 'target') === 'SYN-IMPORT-TGT-42',
    'target control_number key'
);

assert_true(ce_import_pipeline_enabled() === true, 'CE import pipeline enabled by default');

$excel_syn = [
    'control_number' => 'SYN-IMPORT-CUR-99',
    'short_name' => '[SYN] Imported Current Control #99',
    'is_implicit' => 1,
];
$legacy_implicit = [
    'control_number' => 'IMPLICIT-1999',
    'short_name' => 'Legacy mitigation #1999',
    'is_implicit' => 1,
];
$real_ctrl = [
    'control_number' => 'AC-1',
    'short_name' => 'Access Control Policy',
    'is_implicit' => 0,
];
assert_true(ce_import_is_synthetic_control_row($excel_syn) === true, 'SYN-IMPORT is excel synthetic');
assert_true(ce_import_is_synthetic_control_row($legacy_implicit) === false, 'legacy implicit is NOT excel synthetic');
assert_true(ce_import_is_synthetic_control_row($real_ctrl) === false, 'real control is not synthetic');

$partial = ['oce_l' => 0.5];
$partial_norm = ce_import_normalize_ce_input($partial);
assert_true($partial_norm['ce_detected'] === true, 'partial oce_l is detected');
assert_true($partial_norm['ce_valid'] === false, 'partial oce_l is NOT valid CE');
assert_true(ce_import_is_ce_based_row($partial) === false, 'partial CE is not CE-based');

$zero_row = ['oce_l' => 0, 'oce_i' => 0, 'oce_l_empty' => '', 'ce_likelihood' => ''];
assert_true(ce_import_is_ce_based_row(['oce_l' => 0, 'oce_i' => 0]) === false, 'zero CE values are not CE-based');
assert_true(ce_import_is_ce_based_row(['oce_l' => '', 'oce_i' => '']) === false, 'empty CE values are not CE-based');

$target_only = ['target_ce_l' => 0.2, 'target_ce_i' => 0.2];
$target_only_norm = ce_import_normalize_ce_input($target_only);
assert_true($target_only_norm['ce_valid'] === false, 'target-only CE is invalid without current');

$partial_target = ['oce_l' => 0.5, 'oce_i' => 0.5, 'target_ce_l' => 0.2];
$partial_target_norm = ce_import_normalize_ce_input($partial_target);
assert_true($partial_target_norm['ce_valid'] === false, 'partial target CE invalidates row');

// --- RCE invariant helpers (contract; no DB required for zero/invalid ids) ---
assert_true(
    function_exists('ce_import_assert_rce_invariant'),
    'ce_import_assert_rce_invariant exists'
);
assert_true(
    function_exists('ce_import_count_current_rce'),
    'ce_import_count_current_rce exists'
);
assert_true(
    function_exists('ce_import_rce_row_exists'),
    'ce_import_rce_row_exists exists'
);

$inv0 = ce_import_assert_rce_invariant(0);
assert_true($inv0['ok'] === false, 'invariant fails for risk_id=0');
assert_true(($inv0['reason'] ?? '') === 'missing_current_rce', 'risk_id=0 reason=missing_current_rce');
assert_true((int) ($inv0['rce_count'] ?? -1) === 0, 'risk_id=0 rce_count=0');

assert_true(ce_import_count_current_rce(0) === 0, 'count_current_rce(0)=0');
assert_true(ce_import_rce_row_exists(0, 1, 'current') === false, 'rce_row_exists(0,*)=false');

// Contract: upsert failure must not surface as applied (return 0).
// Inspect source for CRITICAL path + return 0 (guards against regressions that ignore $ok).
$helper_src = file_get_contents($root . '/includes/ce_import_helper.php');
assert_true(
    is_string($helper_src)
        && strpos($helper_src, '[CE IMPORT CRITICAL] RCE upsert failed') !== false
        && strpos($helper_src, 'returning 0 (not applied)') !== false,
    'upsert failure logs CRITICAL and returns 0'
);
assert_true(
    is_string($helper_src)
        && strpos($helper_src, 'persist_risk_scores_from_ce_impl') !== false
        && strpos($helper_src, 'bypass_lifecycle') !== false,
    'pipeline uses sync persist_impl and bypass_lifecycle'
);

if ($failed > 0) {
    echo "\n{$failed} failure(s)\n";
    exit(1);
}

echo "\nAll ce_import_helper tests passed.\n";
echo "Integration expectation for TEST-001:\n";
echo "  1st import → 1 risk + 2 synthetic controls\n";
echo "  2nd import → same risk updated, controls upserted (no duplicates)\n";
exit(0);
