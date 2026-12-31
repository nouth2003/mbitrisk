<?php

declare(strict_types=1);

/**
 * Phase 3 Target CE contract tests (no DE; planned OCE only; L/I split).
 */

$root = dirname(__DIR__);
require_once $root . '/includes/ce_risk_scoring_v2.php';

$failures = 0;

function p3_assert(bool $cond, string $msg): void
{
    global $failures;
    if ($cond) {
        echo "PASS {$msg}\n";

        return;
    }
    $failures++;
    echo "FAIL {$msg}\n";
}

function p3_near(float $expected, float $actual, string $msg, float $eps = 1e-6): void
{
    p3_assert(abs($expected - $actual) <= $eps, $msg . " (expected {$expected}, got {$actual})");
}

// 1) No planned controls → Target CE = 0 aggregate; package mirrors current via builder semantics.
$empty = ce_compute_target_ce_from_controls([]);
p3_near(0.0, (float) $empty['CE_L_target'], 'P3-01 no planned CE_L_target=0');
p3_near(0.0, (float) $empty['CE_I_target'], 'P3-01 no planned CE_I_target=0');
p3_assert(($empty['source'] ?? '') === 'planned_controls_only', 'P3-01 source planned_controls_only');

$pkg_empty = v2_build_scores_package(1, 1, [
    'CLASSIC_likelihood' => 5,
    'CLASSIC_impact' => 4,
    'de_current' => 0.0,
    'de_target' => 0.9,
], [
    'current' => [
        ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5],
    ],
    'planned' => [],
]);
p3_near((float) $pkg_empty['current']['score'], (float) $pkg_empty['target']['score'], 'P3-01b no planned Target=Current');
p3_assert(($pkg_empty['target']['source'] ?? '') === 'v2_target_mirrors_current_no_planned', 'P3-01b source mirrors current');

// 2) Planned controls exist → Target risk < Current risk (stronger planned CE)
$pkg_strong = v2_build_scores_package(1, 1, [
    'CLASSIC_likelihood' => 5,
    'CLASSIC_impact' => 4,
    'de_current' => 0.0,
    'de_target' => 0.0,
], [
    'current' => [
        ['control_id' => 1, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.2],
    ],
    'planned' => [
        ['control_id' => 2, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5],
    ],
]);
p3_assert(
    (float) $pkg_strong['target']['score'] < (float) $pkg_strong['current']['score'],
    'P3-02 planned stronger ⇒ Target < Current'
);
p3_near(0.5, (float) $pkg_strong['CE_L_target'], 'P3-02 CE_L_target from planned');
p3_near(0.5, (float) $pkg_strong['CE_I_target'], 'P3-02 CE_I_target from planned');

// 3) High DE + OCE_planned=0 → Target CE = 0 (DE must not invent Target CE)
$pkg_de = v2_build_scores_package(1, 1, [
    'CLASSIC_likelihood' => 5,
    'CLASSIC_impact' => 4,
    'de_current' => 0.0,
    'de_target' => 0.9,
], [
    'current' => [
        ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5],
    ],
    'planned' => [
        ['control_id' => 2, 'effectiveness_likelihood' => 0.0, 'effectiveness_impact' => 0.0],
    ],
]);
p3_near(0.0, (float) $pkg_de['CE_L_target'], 'P3-03 CE_L_target=0 with zero planned OCE');
p3_near(0.0, (float) $pkg_de['CE_I_target'], 'P3-03 CE_I_target=0 with zero planned OCE');
p3_near(20.0, (float) $pkg_de['target']['score'], 'P3-03 Target=Inherent when planned OCE=0 (DE ignored)');

// 4) Remove a planned control → Target CE decreases
$two = ce_compute_target_ce_from_controls([
    ['control_id' => 1, 'effectiveness_likelihood' => 0.4, 'effectiveness_impact' => 0.3],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.1],
]);
$one = ce_compute_target_ce_from_controls([
    ['control_id' => 1, 'effectiveness_likelihood' => 0.4, 'effectiveness_impact' => 0.3],
]);
p3_assert((float) $one['CE_L_target'] < (float) $two['CE_L_target'], 'P3-04 remove planned decreases CE_L_target');
p3_assert((float) $one['CE_I_target'] < (float) $two['CE_I_target'], 'P3-04 remove planned decreases CE_I_target');

// Guard: DE must not appear in Target CE path
$leg = v2_compute_target_leg(5, 4, 0.2, 0.3, 0.99);
p3_near(0.0, (float) ($leg['DE'] ?? -1), 'P3-05 target leg DE forced 0');
p3_near(4.0, (float) $leg['continuous_L'], 'P3-05 continuous_L = L0*(1-CE_L)');
p3_near(2.8, (float) $leg['continuous_I'], 'P3-05 continuous_I = I0*(1-CE_I) without DE');

echo $failures === 0 ? "\nAll Phase 3 Target CE tests passed.\n" : "\n{$failures} Phase 3 Target CE test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
