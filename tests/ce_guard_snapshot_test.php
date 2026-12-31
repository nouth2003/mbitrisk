<?php

declare(strict_types=1);

/**
 * P6.4e — guard snapshot tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_guard_snapshot_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_guard_snapshot.php';
require_once dirname(__DIR__) . '/includes/ce_guard.php';
require_once dirname(__DIR__) . '/includes/ce_control_lifecycle.php';
require_once dirname(__DIR__) . '/includes/ce_render_safe.php';

function cgs_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_guard_snapshot_force'] = true;
ce_guard_snapshot_stats_reset();

cgs_assert(ce_guard_snapshot_enabled(), 'guard snapshot enabled with force');
cgs_assert(function_exists('ce_guard_snapshot_load'), 'ce_guard_snapshot_load exists');
cgs_assert(function_exists('ce_guard_from_snapshot'), 'ce_guard_from_snapshot exists');
cgs_assert(function_exists('ce_guard_resolve_ui_for_render'), 'ce_guard_resolve_ui_for_render exists');

$mitigation_path = ce_control_lifecycle_resolve_sync_path(CE_TAB_MITIGATION, CE_STATUS_CURRENT);
cgs_assert($mitigation_path === CE_SYNC_CURRENT_MITIGATION, 'lifecycle resolve sync path mitigation (not bypassed)');

$target_path = ce_control_lifecycle_resolve_sync_path(CE_TAB_TARGET_RISK, CE_STATUS_PLANNED);
cgs_assert($target_path === CE_SYNC_PLANNED_TARGET, 'lifecycle resolve sync path target planned');

$forbidden = ce_control_lifecycle_resolve_sync_path(CE_TAB_TARGET_RISK, CE_STATUS_CURRENT);
cgs_assert($forbidden === CE_SYNC_FORBIDDEN_TARGET_CURRENT, 'lifecycle forbidden target current');

$test_risk_id = 2905;
$internal = get_internal_risk_id($test_risk_id);
if ($internal > 0) {
    $GLOBALS['ce_light_render'] = true;
    $GLOBALS['ce_render_safe_mode'] = true;

    $guard = ce_guard_snapshot_load($test_risk_id);
    cgs_assert(isset($guard['user_can_edit']), 'snapshot has user_can_edit');
    cgs_assert(array_key_exists('is_locked', $guard), 'snapshot has is_locked');
    cgs_assert(array_key_exists('has_mitigation', $guard), 'snapshot has has_mitigation');

    $cached = ce_guard_snapshot_get($test_risk_id);
    cgs_assert($cached === ce_guard_snapshot_get($test_risk_id), 'snapshot request cache');

    $flags_edit = ce_guard_from_snapshot($guard, 'mitigation', 'current', 'edit');
    cgs_assert(isset($flags_edit['can_edit_mitigation']), 'flags include can_edit_mitigation');
    cgs_assert(isset($flags_edit['can_edit_target']), 'flags include can_edit_target');
    cgs_assert(isset($flags_edit['controls_locked']), 'flags include controls_locked');
    cgs_assert($flags_edit['sync_path'] === CE_SYNC_CURRENT_MITIGATION, 'mitigation flags sync path');

    $flags_target = ce_guard_from_snapshot($guard, 'target_risk', 'planned', 'edit');
    cgs_assert($flags_target['sync_path'] === CE_SYNC_PLANNED_TARGET, 'target planned flags sync path');
    cgs_assert(empty($flags_target['controls_readonly']), 'target planned not readonly');

    $flags_readonly = ce_guard_from_snapshot($guard, 'target_risk', 'current', 'edit');
    cgs_assert(!empty($flags_readonly['controls_readonly']), 'target current is readonly by design');
    cgs_assert(empty($flags_readonly['can_edit']), 'target current cannot edit');

    $resolved = ce_guard_resolve_ui_for_render($test_risk_id, 'mitigation', 'current', 'edit');
    cgs_assert(is_array($resolved), 'ce_guard_resolve_ui_for_render returns array in render-safe');

    $stats = ce_guard_snapshot_stats();
    cgs_assert(($stats['preload_queries'] ?? 0) >= 2, 'snapshot uses lightweight queries');

    $merged = ce_guard_snapshot_merge_profiler_report(['warnings' => []]);
    cgs_assert(isset($merged['guard_snapshot']), 'profiler merge adds guard_snapshot');
} else {
    fwrite(STDOUT, "SKIP: risk 2905 not available\n");
}

fwrite(STDOUT, "All CE guard snapshot tests passed.\n");
