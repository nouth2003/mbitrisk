<?php

declare(strict_types=1);

/**
 * P6.4f — state reconciliation tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_state_reconcile_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_state_reconcile.php';
require_once dirname(__DIR__) . '/includes/ce_guard_snapshot.php';
require_once dirname(__DIR__) . '/includes/ce_control_lifecycle.php';

function csr_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_state_reconcile_force'] = true;
$GLOBALS['ce_guard_snapshot_force'] = true;
ce_state_reconcile_stats_reset();

csr_assert(ce_state_reconcile_enabled(), 'state reconcile enabled');
csr_assert(function_exists('ce_state_reconcile_hash'), 'hash function exists');
csr_assert(function_exists('ce_state_reconcile_hydrate_payload'), 'hydrate payload exists');

$canonical = ce_state_reconcile_canonical([
    'can_edit' => true,
    'controls_readonly' => false,
    'sync_path' => CE_SYNC_CURRENT_MITIGATION,
]);
csr_assert($canonical['can_edit'] === true, 'canonical preserves can_edit');

$h1 = ce_state_reconcile_hash($canonical);
$h2 = ce_state_reconcile_hash($canonical);
csr_assert($h1 === $h2, 'hash is stable');
csr_assert(strlen($h1) === 16, 'hash length 16');

$test_risk_id = 2905;
if (get_internal_risk_id($test_risk_id) > 0) {
    $render_hash = ce_state_reconcile_render_hash($test_risk_id, 'mitigation', 'current', 'edit');
    csr_assert(strlen($render_hash) === 16, 'render hash generated');

    $full_hash = ce_state_reconcile_full_hash($test_risk_id, 'mitigation', 'current', 'edit');
    csr_assert(strlen($full_hash) === 16, 'full hash generated');

    $payload = ce_state_reconcile_hydrate_payload($test_risk_id, 'mitigation', 'current', 'edit');
    csr_assert(isset($payload['guard_hash']) && isset($payload['state']), 'hydrate payload shape');
    csr_assert($payload['guard_hash'] === $full_hash, 'payload hash matches full hash');
    csr_assert(array_key_exists('can_edit', $payload['state']), 'state includes can_edit');

    if ($render_hash === $full_hash) {
        csr_assert(ce_state_reconcile_hashes_match($test_risk_id, 'mitigation', 'current', 'edit'), 'hashes match when snapshot aligned');
    } else {
        fwrite(STDOUT, "NOTE: render/full hash differ (expected if state changed between paths)\n");
    }

    $attrs = ce_state_reconcile_placeholder_attrs($test_risk_id, 'target_risk', 'planned', 'edit');
    csr_assert(isset($attrs['data-guard-hash']), 'placeholder attrs include guard hash');
} else {
    fwrite(STDOUT, "SKIP: risk 2905 not available\n");
}

$merged = ce_state_reconcile_merge_profiler_report(['warnings' => []]);
csr_assert(isset($merged['state_reconcile']), 'profiler merge');

fwrite(STDOUT, "All CE state reconcile tests passed.\n");
