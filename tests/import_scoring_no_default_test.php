<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Regression: NO DEFAULT FALLBACK for import scoring (CE / L/I).
 *
 * Run: php tests/import_scoring_no_default_test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/ce_import_helper.php';
require_once $root . '/includes/risk_import_li_hybrid.php';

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

// Case 1: valid L/I only → explicit extract equals input (never invent 4)
$row_li = [
    'current_likelihood' => 2,
    'current_impact' => 3,
    'target_likelihood' => 1,
    'target_impact' => 2,
];
$ex = risk_import_hybrid_extract_explicit_legs($row_li);
assert_true($ex['has_current'] === true, 'Case1: has_current');
assert_true($ex['current'][0] === 2 && $ex['current'][1] === 3, 'Case1: current equals input 2/3');
assert_true($ex['current'][0] !== 4 && $ex['current'][1] !== 4, 'Case1: not default 4');

// Case 2: partial CE + valid L/I → CE invalid; AUTO must treat as LI candidate
$row_partial_ce = [
    'oce_l' => 0.5,
    // missing oce_i
    'current_likelihood' => 3,
    'current_impact' => 4,
];
$norm = ce_import_normalize_ce_input($row_partial_ce);
assert_true($norm['ce_detected'] === true, 'Case2: CE detected');
assert_true($norm['ce_valid'] === false, 'Case2: CE invalid');
$asserted = ce_import_assert_normalized_ce($norm);
assert_true($asserted['ok'] === false, 'Case2: assert rejects partial CE');
assert_true(
    str_contains((string) $asserted['reason'], 'invalid_ce') || str_contains((string) $asserted['reason'], 'partial'),
    'Case2: reason mentions invalid/partial CE'
);
$ex2 = risk_import_hybrid_extract_explicit_legs($row_partial_ce);
assert_true($ex2['has_current'] === true && $ex2['current'][0] === 3 && $ex2['current'][1] === 4, 'Case2: L/I remains usable');

// Case 3: invalid CE in CE-mode sense → assert fails, no current payload
$row_bad_ce = ['oce_l' => 0.5, 'oce_i' => ''];
$norm3 = ce_import_normalize_ce_input($row_bad_ce);
$assert3 = ce_import_assert_normalized_ce($norm3);
assert_true($assert3['ok'] === false, 'Case3: invalid CE not ok');
assert_true($assert3['current'] === null, 'Case3: no normalized current (no default)');

// Case 4: empty row → no explicit L/I, no CE
$row_empty = [];
$norm4 = ce_import_normalize_ce_input($row_empty);
$ex4 = risk_import_hybrid_extract_explicit_legs($row_empty);
assert_true($norm4['ce_valid'] === false && $norm4['ce_detected'] === false, 'Case4: no CE');
assert_true($ex4['has_current'] === false, 'Case4: no current L/I → skip update');

// Zero CE must not count as presence / must not become default score path
$zero = ce_import_normalize_ce_input(['oce_l' => 0, 'oce_i' => 0]);
assert_true($zero['ce_detected'] === false, 'Zero CE not detected');
assert_true($zero['ce_valid'] === false, 'Zero CE not valid');

// Finite range guard on assert
$fake = [
    'ce_detected' => true,
    'ce_valid' => true,
    'ok' => true,
    'current' => ['l' => NAN, 'i' => 0.5],
    'target' => null,
];
$nan_assert = ce_import_assert_normalized_ce($fake);
assert_true($nan_assert['ok'] === false, 'NaN CE rejected');

// CE mode transition: invalid CE + valid L/I must remain usable for CE_FALLBACK_LI
$row_ce_mode_fb = [
    'oce_l' => 0.5,
    'current_likelihood' => 2,
    'current_impact' => 3,
];
$norm_fb = ce_import_normalize_ce_input($row_ce_mode_fb);
$ex_fb = risk_import_hybrid_extract_explicit_legs($row_ce_mode_fb);
assert_true($norm_fb['ce_valid'] === false, 'CE-mode fallback: CE invalid');
assert_true($ex_fb['has_current'] === true, 'CE-mode fallback: L/I valid for fallback');
assert_true($ex_fb['current'][0] === 2 && $ex_fb['current'][1] === 3, 'CE-mode fallback: L/I = 2/3');

// Case: valid CE only (oce_l/oce_i, no L/I) → must be usable for CE persist / score compute
if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}
require_once $root . '/includes/import/RiskModelEngine.php';
$row_ce_only = [
    'oce_l' => 0.49,
    'oce_i' => 0.35,
    'target_ce_l' => 0.22,
    'target_ce_i' => 0.18,
];
$norm_ce_only = ce_import_normalize_ce_input($row_ce_only);
$assert_ce_only = ce_import_assert_normalized_ce($norm_ce_only);
$ex_ce_only = risk_import_hybrid_extract_explicit_legs($row_ce_only);
assert_true($norm_ce_only['ce_detected'] === true, 'CE-only: ce_detected');
assert_true($norm_ce_only['ce_valid'] === true, 'CE-only: ce_valid');
assert_true($assert_ce_only['ok'] === true, 'CE-only: assert ok');
assert_true($ex_ce_only['has_current'] === false, 'CE-only: no L/I legs');
assert_true(abs(($assert_ce_only['current']['l'] ?? 0) - 0.49) < 0.0001, 'CE-only: oce_l=0.49');
assert_true(abs(($assert_ce_only['current']['i'] ?? 0) - 0.35) < 0.0001, 'CE-only: oce_i=0.35');

// Preview score math (same contract processCeImport expects after OCE write): current + target must compute
$de_preview = 12.0; // inherent DE stand-in (import may supply DE or classic L/I)
$preview = RiskModelEngine::computeRiskScores(
    $de_preview,
    max(0.49, 0.35),
    max(0.22, 0.18),
    [
        'ce_current_l' => 0.49,
        'ce_current_i' => 0.35,
        'ce_target_l' => 0.22,
        'ce_target_i' => 0.18,
        'current_source' => 'decomposed',
        'target_source' => 'decomposed',
    ]
);
assert_true($preview['current_risk'] !== null, 'CE-only: current score MUST be computed');
assert_true($preview['residual_risk'] !== null, 'CE-only: target score MUST be computed when target CE exists');
assert_true((float) $preview['current_risk'] > 0.0, 'CE-only: current score > 0');
assert_true((float) $preview['residual_risk'] > 0.0, 'CE-only: target score > 0');
// processCeImport contract: ce_valid ⇒ applied=true (enforced in ImportService)

if ($failed > 0) {
    echo "\n{$failed} failure(s)\n";
    exit(1);
}

echo "\nAll import scoring no-default regression tests passed.\n";
exit(0);
