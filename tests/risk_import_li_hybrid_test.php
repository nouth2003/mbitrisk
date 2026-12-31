<?php
/* Hybrid LI import validation smoke tests */

declare(strict_types=1);

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/risk_import_li_hybrid.php';

function assert_true(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "OK: {$msg}\n";
}

$row_mitigate = [
    'likelihood' => 4,
    'impact' => 4,
    'current_likelihood' => 3,
    'current_impact' => 3,
    'target_likelihood' => 2,
    'target_impact' => 2,
    'treatment_strategy' => 'mitigate',
];
$r = risk_import_hybrid_validate_row($row_mitigate);
assert_true($r['valid'], 'mitigate valid target <= current');
assert_true($r['legs']['target'] === [2, 2], 'mitigate legs');

$row_avoid_bad = [
    'likelihood' => 4,
    'impact' => 4,
    'current_likelihood' => 3,
    'current_impact' => 3,
    'target_likelihood' => 2,
    'target_impact' => 2,
    'treatment_strategy' => 'avoid',
];
$r2 = risk_import_hybrid_validate_row($row_avoid_bad);
assert_true(!$r2['valid'], 'avoid rejects explicit target != 1,1');

$row_avoid_ok = [
    'likelihood' => 4,
    'impact' => 4,
    'current_likelihood' => 3,
    'current_impact' => 3,
    'treatment_strategy' => 'avoid',
];
$r3 = risk_import_hybrid_validate_row($row_avoid_ok);
assert_true($r3['valid'], 'avoid accepts missing target');
assert_true($r3['legs']['target'] === [1, 1], 'avoid forces 1,1');

$row_accept = [
    'likelihood' => 4,
    'impact' => 4,
    'current_likelihood' => 3,
    'current_impact' => 3,
    'treatment_strategy' => 'accept',
];
$r4 = risk_import_hybrid_validate_row($row_accept);
assert_true($r4['valid'], 'accept defaults target to current');
assert_true($r4['legs']['target'] === [3, 3], 'accept target = current');

$row_accept_lower = [
    'likelihood' => 4,
    'impact' => 4,
    'current_likelihood' => 2,
    'current_impact' => 2,
    'target_likelihood' => 1,
    'target_impact' => 1,
    'treatment_strategy' => 'accept',
];
$r5 = risk_import_hybrid_validate_row($row_accept_lower);
assert_true($r5['valid'], 'accept with lower target reclassified to mitigate');
assert_true($r5['strategy'] === 'mitigate', 'strategy changed to mitigate');
assert_true($r5['legs']['target'] === [1, 1], 'target preserved as 1,1');

$row_transfer_higher = [
    'likelihood' => 4,
    'impact' => 4,
    'current_likelihood' => 2,
    'current_impact' => 2,
    'target_likelihood' => 3,
    'target_impact' => 3,
    'treatment_strategy' => 'transfer',
];
$r6 = risk_import_hybrid_validate_row($row_transfer_higher);
assert_true(!$r6['valid'], 'transfer with higher target still rejected');

echo "All hybrid import tests passed.\n";
