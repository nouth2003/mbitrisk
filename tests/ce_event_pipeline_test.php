<?php

declare(strict_types=1);

/**
 * P6.3.2C — event-driven CE pipeline tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_event_pipeline_test.php
 */

require_once dirname(__DIR__) . '/includes/ce_incremental_state_update.php';
require_once dirname(__DIR__) . '/includes/ce_event_metrics.php';
require_once dirname(__DIR__) . '/includes/ce_event_dispatcher.php';

function ep_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

ep_assert(function_exists('ce_emit_event'), 'ce_emit_event exists');
ep_assert(function_exists('ce_apply_control_delta_event'), 'ce_apply_control_delta_event exists');

$base = ['ce_current_l' => 0.0, 'ce_current_i' => 0.0, 'ce_target_l' => 0.0, 'ce_target_i' => 0.0];
$after_add = ce_apply_control_delta_event([
    'type' => 'ce.control.created',
    'axis' => 'both',
    'status' => 'current',
    'ce_l' => 0.2,
    'ce_i' => 0.1,
], $base);

ep_assert(abs($after_add['ce_current_l'] - 0.2) < 1e-5, 'product add L axis');
ep_assert(abs($after_add['ce_current_i'] - 0.1) < 1e-5, 'product add I axis');

$after_remove = ce_apply_control_delta_event([
    'type' => 'ce.control.deleted',
    'axis' => 'both',
    'status' => 'current',
    'old_ce_l' => 0.2,
    'old_ce_i' => 0.1,
], $after_add);

ep_assert(abs($after_remove['ce_current_l']) < 1e-5, 'product remove restores L');
ep_assert(abs($after_remove['ce_current_i']) < 1e-5, 'product remove restores I');

$chain = $base;
foreach ([0.1, 0.15, 0.2] as $ce) {
    $chain = ce_apply_control_delta_event([
        'type' => 'ce.control.created',
        'axis' => 'likelihood',
        'status' => 'current',
        'ce_l' => $ce,
    ], $chain);
}
$expected_l = 1.0 - (1.0 - 0.1) * (1.0 - 0.15) * (1.0 - 0.2);
ep_assert(abs($chain['ce_current_l'] - round($expected_l, 6)) < 1e-5, 'event chain product correctness');

$ghost = ce_simulate_event_projection(
    ['ce_current_l' => 0.3, 'ce_current_i' => 0.2, 'ce_target_l' => 0.35, 'ce_target_i' => 0.25],
    [['effectiveness_likelihood' => 0.1, 'effectiveness_impact' => 0.05]]
);
ep_assert(($ghost['projected_target_l'] ?? 0) > ($ghost['baseline_target_l'] ?? 0), 'P7 projection increases target L');

ce_event_metrics_reset();
$GLOBALS['ce_event_pending_dedup'] = [];
ep_assert(!ce_event_should_dedup(101, 'ce.control.updated'), 'dedup first event passes');
ep_assert(ce_event_should_dedup(101, 'ce.control.updated'), 'dedup second event within window');
ep_assert(!ce_event_should_dedup(102, 'ce.control.updated'), 'dedup isolated per risk');

$burst = 0;
$GLOBALS['ce_event_pending_dedup'] = [];
for ($i = 0; $i < 10; $i++) {
    if (!ce_event_should_dedup(500, 'ce.control.updated')) {
        $burst++;
    }
}
ep_assert($burst === 1, 'burst dedup: 10 events same risk → 1 passes');

if (function_exists('ce_event_pipeline_mode')) {
    require_once dirname(__DIR__) . '/includes/ce_event_state_cache.php';
    ep_assert(in_array(ce_event_pipeline_mode(), ['shadow', 'hybrid', 'full'], true), 'pipeline mode valid');
}

// Phase 4: incremental planned add on synced union must not double-count (0.65 + 0.3 → 0.755).
$double_add = ce_apply_control_delta_event([
    'type' => 'ce.control.created',
    'axis' => 'both',
    'status' => 'planned',
    'ce_l' => 0.3,
    'ce_i' => 0.3,
], ['ce_current_l' => 0.5, 'ce_current_i' => 0.5, 'ce_target_l' => 0.65, 'ce_target_i' => 0.65]);
ep_assert(abs($double_add['ce_target_l'] - 0.755) < 1e-5, 'incremental planned add on union shows double-count hazard');
ep_assert(abs($double_add['ce_target_l'] - 0.65) > 1e-5, 'incremental path is not SSOT for Phase 4 target union');

ep_assert(($after_add['dirty_flag'] ?? 1) === 0, 'event handler marks cache clean');

fwrite(STDOUT, "\nAll P6.3.2C event pipeline tests passed.\n");
