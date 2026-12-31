<?php

declare(strict_types=1);

/**
 * Manual Target L/I → Target CE migration unit tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_manual_target_to_ce_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/ce_manual_target_to_ce.php';
require_once $root . '/includes/ce_layered_3d_matrix.php';

$failures = 0;

function mt_assert(bool $ok, string $msg): void
{
    global $failures;
    if ($ok) {
        echo "PASS {$msg}\n";

        return;
    }
    $failures++;
    echo "FAIL {$msg}\n";
}

function mt_near(float $exp, float $got, string $msg, float $eps = 1e-6): void
{
    mt_assert(abs($exp - $got) <= $eps, "{$msg} (expected {$exp}, got {$got})");
}

// Mapping formula
$c = ce_manual_target_to_ce_compute(5, 5, 1, 1);
mt_near(0.8, $c['CE_L_target'], 'M1 L 5→1 ⇒ CE_L=0.8');
mt_near(0.8, $c['CE_I_target'], 'M1 I 5→1 ⇒ CE_I=0.8');
mt_assert(!$c['invalid_input'], 'M1 valid');

$c2 = ce_manual_target_to_ce_compute(5, 4, 4, 3);
mt_near(0.2, $c2['CE_L_target'], 'M2 L 5→4 ⇒ CE_L=0.2');
mt_near(0.25, $c2['CE_I_target'], 'M2 I 4→3 ⇒ CE_I=0.25');

// Consistency: snap(L0*(1-CE)) == Lt for integer ordinals
foreach ([[5, 1], [5, 4], [4, 2], [3, 3]] as [$l0, $lt]) {
    $r = ce_manual_target_to_ce_compute($l0, $l0, $lt, $lt);
    $cont = $l0 * (1.0 - $r['CE_L_target']);
    $snap = ce_snap_to_level($cont);
    mt_assert($snap === $lt, "M3 snap consistency L0={$l0} Lt={$lt} cont={$cont} snap={$snap}");
}

// Edge: Lt > L0
$bad = ce_manual_target_to_ce_compute(3, 3, 5, 5);
mt_near(0.0, $bad['CE_L_target'], 'M4 Lt>L0 ⇒ CE=0');
mt_assert($bad['invalid_input'], 'M4 invalid_input');

// Edge: L0 <= 0
$z = ce_manual_target_to_ce_compute(0, 0, 1, 1);
mt_near(0.0, $z['CE_L_target'], 'M5 L0=0 ⇒ CE=0');
mt_assert(in_array('L0_non_positive', $z['warnings'], true), 'M5 warning L0');

// Resolver priority
$stages = [
    'CE_L_current' => 0.25,
    'CE_I_current' => 0.25,
    'CE_L_target' => 0.6,
    'CE_I_target' => 0.5,
];
$planned = ce_resolve_target_ce_for_scoring([], $stages, 2);
mt_near(0.6, $planned['CE_L_target'], 'M6 planned pipeline wins');
mt_assert($planned['source'] === CE_MANUAL_TARGET_SOURCE_PLANNED, 'M6 source planned');

$migrated_row = [
    'ce_l_target' => 0.8,
    'ce_i_target' => 0.8,
    'ce_source' => CE_MANUAL_TARGET_SOURCE_MIGRATED,
];
$mig = ce_resolve_target_ce_for_scoring($migrated_row, $stages, 0);
mt_near(0.8, $mig['CE_L_target'], 'M7 migrated CE used when no planned');
mt_assert($mig['source'] === CE_MANUAL_TARGET_SOURCE_MIGRATED, 'M7 source migrated');

$mirror = ce_resolve_target_ce_for_scoring([], $stages, 0);
mt_near(0.25, $mirror['CE_L_target'], 'M8 mirror current CE');
mt_assert($mirror['source'] === 'mirrors_current_no_planned', 'M8 mirror source');

mt_assert(ce_manual_target_li_writes_disabled() === true, 'M9 manual Target L/I writes disabled by default');

echo $failures === 0 ? "\nAll manual Target→CE tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
