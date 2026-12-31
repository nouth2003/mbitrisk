<?php

declare(strict_types=1);

/**
 * P6.3.4 — anti-cascade guard tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_guard_test.php
 */

require_once dirname(__DIR__) . '/includes/ce_guard.php';
require_once dirname(__DIR__) . '/includes/ce_profiler.php';

function cg_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_guard_force'] = true;
$GLOBALS['ce_profiler_force_cli'] = true;
$GLOBALS['ce_guard_mode_override'] = CE_GUARD_MODE_MEMOIZE;

ce_guard_reset();
ce_profiler_start_request(['context' => 'edit_target', 'force' => true, 'request_id' => 'guard_test']);

$calls = 0;
$result = ce_guard_wrap('get_risk_scores', static function () use (&$calls) {
    $calls++;

    return ['risk_id' => 1001, 'ok' => true];
}, [1001, false], CE_PROFILER_TAG_CE_CORE);

for ($i = 0; $i < 10; $i++) {
    $r2 = ce_guard_wrap('get_risk_scores', static function () use (&$calls) {
        $calls++;

        return ['risk_id' => 1001, 'ok' => false];
    }, [1001, false], CE_PROFILER_TAG_CE_CORE);
    cg_assert($r2['ok'] === true, 'memo returns first result on repeat call');
}

cg_assert($calls === 1, 'memoize prevents repeated execution (1 compute for 11 wraps)');

$registry = ce_guard_build_report();
cg_assert(($registry['call_counts']['get_risk_scores'] ?? 0) === 11, 'registry still tracks call count');
cg_assert(count($registry['cascade_flags']) >= 1, 'cascade flag emitted');

// Forbidden P7 in edit context (memoize blocks execution)
$p7_calls = 0;
$p7 = ce_guard_wrap('ce_p7_load_risk_context', static function () use (&$p7_calls) {
    $p7_calls++;

    return ['scores' => []];
}, [2905], CE_PROFILER_TAG_P7);
cg_assert($p7 === false, 'P7 blocked in edit_target under memoize mode');
cg_assert($p7_calls === 0, 'P7 body not executed in edit context');

// field_exists memo
$db_hits = 0;
$memo_fn = static function () use (&$db_hits) {
    $db_hits++;

    return 1;
};
ce_guard_reset();
ce_profiler_start_request(['context' => 'test', 'force' => true]);
for ($i = 0; $i < 20; $i++) {
    ce_guard_wrap('field_exists_in_table', $memo_fn, ['manual_override_current', 'risk_scoring'], CE_PROFILER_TAG_DB);
}
cg_assert($db_hits === 1, 'field_exists_in_table memoized per field/table pair');

// Strict mode throws
$GLOBALS['ce_guard_mode_override'] = CE_GUARD_MODE_STRICT;
ce_guard_reset();
ce_profiler_start_request(['context' => 'test', 'force' => true]);
$threw = false;
try {
    for ($i = 0; $i < 5; $i++) {
        ce_guard_wrap('get_risk_scores', static fn () => ['x' => $i], [1, false]);
    }
} catch (RuntimeException $e) {
    $threw = strpos($e->getMessage(), 'Anti-Cascade Guard') !== false;
}
cg_assert($threw, 'strict mode throws after soft threshold');

$report = ce_profiler_flush();
cg_assert(isset($report['top_repeaters']), 'profiler report includes top_repeaters');
cg_assert(isset($report['cascade_flags']), 'profiler report includes cascade_flags');

fwrite(STDOUT, "All CE guard tests passed.\n");
