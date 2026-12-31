<?php

declare(strict_types=1);

/**
 * P6.6 Sprint B/C — CE change control.
 */

require_once __DIR__ . '/../includes/ce_change_control.php';

function ce_cc_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $msg\n");
        exit(1);
    }
    fwrite(STDOUT, "OK $msg\n");
}

ce_cc_assert(function_exists('ce_detect_change'), 'ce_detect_change exists');
ce_cc_assert(function_exists('ce_change_control_gate_upsert'), 'gate exists');
ce_cc_assert(function_exists('ce_change_enforce_mode'), 'enforce mode exists');
ce_cc_assert(ce_change_enforce_mode() === CE_CHANGE_ENFORCE_MODE_SOFT || ce_change_enforce_mode() !== '', 'enforce mode readable');

ce_cc_assert(!ce_detect_change(
    ['likelihood' => 0.5, 'impact' => 0.5],
    ['likelihood' => 0.5, 'impact' => 0.5]
), 'identical values → no change');

$old = ['likelihood' => 0.3, 'impact' => 0.3];
$new = ['likelihood' => 0.5, 'impact' => 0.3];
$metaUi = ['source' => CE_CHANGE_SOURCE_UI, 'justification' => ''];

$GLOBALS['ce_change_control_context_stack'] = [];
ce_change_control_push_context(['source' => CE_CHANGE_SOURCE_UI]);

// Simulate require justification on (test logic directly — settings may vary in DB)
$errMissing = ce_change_control_enforce_justification($old, $new, array_merge($metaUi, ['justification' => '']));
if (ce_change_require_justification()) {
    ce_cc_assert($errMissing !== null && $errMissing['code'] === 'CE_JUSTIFICATION_REQUIRED', 'missing justification detected');
} else {
    ce_cc_assert($errMissing === null, 'enforcement disabled in settings');
}

$errShort = ce_change_control_enforce_justification($old, $new, array_merge($metaUi, ['justification' => 'short']));
if (ce_change_require_justification()) {
    ce_cc_assert($errShort !== null && $errShort['code'] === 'CE_JUSTIFICATION_TOO_SHORT', 'short justification detected');
}

$errOk = ce_change_control_enforce_justification($old, $new, array_merge($metaUi, [
    'justification' => 'Updated after quarterly control test',
]));
ce_cc_assert($errOk === null, 'valid justification passes');

$errBypass = ce_change_control_enforce_justification($old, $new, [
    'source' => CE_CHANGE_SOURCE_IMPORT,
    'bypass_enforcement' => true,
    'justification' => '',
]);
ce_cc_assert($errBypass === null, 'import bypass skips enforcement');

$errSystem = ce_change_control_enforce_justification($old, $new, [
    'source' => CE_CHANGE_SOURCE_SYSTEM,
    'justification' => '',
]);
ce_cc_assert($errSystem === null, 'system source skips enforcement');

$suddenOld = ['likelihood' => 0.2, 'impact' => 0.2];
$suddenNew = ['likelihood' => 0.6, 'impact' => 0.2];
$errSudden = ce_change_control_enforce_justification($suddenOld, $suddenNew, array_merge($metaUi, [
    'justification' => 'Large increase after audit finding',
]));
if (ce_change_require_justification()) {
    ce_cc_assert($errSudden !== null && $errSudden['code'] === 'CE_SUDDEN_INCREASE', 'sudden increase flagged');
}

// Partial mode blocks UI only
$GLOBALS['ce_change_control_context_stack'] = [];
$error = ['code' => 'CE_JUSTIFICATION_REQUIRED', 'message' => 'test'];
ce_cc_assert(!ce_change_control_apply_enforcement($error, ['source' => CE_CHANGE_SOURCE_IMPORT]), 'import not blocked');
ce_cc_assert(!ce_change_control_apply_enforcement($error, ['source' => CE_CHANGE_SOURCE_SYSTEM]), 'system not blocked');

ce_change_control_pop_context();

ce_cc_assert(ce_change_control_status_context('planned') === 'target', 'planned → target');
ce_cc_assert(ce_change_control_fraction_to_log_percent(0.5) === 50.0, 'fraction to percent');

fwrite(STDOUT, "All ce_change_control_test checks passed.\n");
