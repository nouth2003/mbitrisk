<?php

declare(strict_types=1);

/**
 * Phase 3 Target mode lock + planned-only contracts.
 *
 * Standalone stubs — no full SimpleRisk bootstrap required.
 */

$root = dirname(__DIR__);

/** @var array<string, string> */
$GLOBALS['__p3lock_settings'] = [
    'ce_target_calculation_mode' => 'independent',
];

if (!function_exists('get_setting')) {
    function get_setting($name)
    {
        $key = (string) $name;

        return $GLOBALS['__p3lock_settings'][$key] ?? null;
    }
}

if (!function_exists('update_or_insert_setting')) {
    function update_or_insert_setting($name, $value): void
    {
        $GLOBALS['__p3lock_settings'][(string) $name] = (string) $value;
    }
}

require_once $root . '/includes/ce_control_library_db.php';
require_once $root . '/includes/ce_risk_scoring_v2.php';
require_once $root . '/includes/ce_risk_scoring.php';

$failures = 0;

function p3lock_assert(bool $ok, string $msg): void
{
    global $failures;
    if ($ok) {
        echo "PASS {$msg}\n";

        return;
    }
    $failures++;
    echo "FAIL {$msg}\n";
}

// 1) Mode force to independent
update_or_insert_setting(CE_P5_TARGET_MODE_SETTING, 'incremental');
p3lock_assert(ce_p5_target_calculation_mode() === 'independent', 'LOCK-01 incremental forced independent');
p3lock_assert((string) get_setting(CE_P5_TARGET_MODE_SETTING) === 'independent', 'LOCK-01b setting healed');

update_or_insert_setting(CE_P5_TARGET_MODE_SETTING, 'union');
p3lock_assert(ce_p5_target_calculation_mode() === 'independent', 'LOCK-02 union forced independent');

// Strict reject
$GLOBALS['ce_target_mode_strict'] = true;
update_or_insert_setting(CE_P5_TARGET_MODE_SETTING, 'union');
$threw = false;
try {
    ce_p5_target_calculation_mode();
} catch (InvalidArgumentException $e) {
    $threw = true;
}
unset($GLOBALS['ce_target_mode_strict']);
update_or_insert_setting(CE_P5_TARGET_MODE_SETTING, 'independent');
p3lock_assert($threw, 'LOCK-03 strict mode throws on non-independent');

// 2) Independent planned-only leg + no-planned mirrors current (V2 legs avoid full UI bootstrap)
$current = v2_compute_current_leg(5, 4, 0.5, 0.5, 0.0);
$mirror = ce_build_target_leg_independent(5, 4, 0.0, 0.0, false, $current);
p3lock_assert(($mirror['source'] ?? '') === 'mirrors_current_no_planned', 'LOCK-04 no planned mirrors current');
p3lock_assert(abs((float) $mirror['score'] - (float) $current['score']) < 1e-9, 'LOCK-04b Target score = Current');

$planned = v2_compute_target_leg(5, 4, 0.8, 0.8, 0.0);
p3lock_assert((float) ($planned['CE_L_target'] ?? $planned['CE_L'] ?? 0) === 0.8, 'LOCK-05 planned CE_L_target');
p3lock_assert(
    (float) $planned['score'] < (float) $current['score'],
    'LOCK-05b stronger planned Target score < Current'
);

// 3) DE change must not affect Target leg (Phase 3 v2)
$a = v2_compute_target_leg(5, 4, 0.2, 0.3, 0.0);
$b = v2_compute_target_leg(5, 4, 0.2, 0.3, 0.99);
p3lock_assert(abs((float) $a['score'] - (float) $b['score']) < 1e-9, 'LOCK-06 DE ignored on Target');
p3lock_assert(
    abs((float) ($a['continuous_I'] ?? 0) - (float) ($b['continuous_I'] ?? 0)) < 1e-9,
    'LOCK-06b continuous_I identical'
);

echo $failures === 0 ? "\nAll Phase 3 lock tests passed.\n" : "\n{$failures} Phase 3 lock test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
