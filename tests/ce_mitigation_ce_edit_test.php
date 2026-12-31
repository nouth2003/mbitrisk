<?php

declare(strict_types=1);

/**
 * CE (L/I) cell editability uses user_can_edit + edit mode, not guard can_edit alone.
 */

require_once __DIR__ . '/../includes/ce_mitigation_controls_ui.php';

function ce_ce_edit_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $msg\n");
        exit(1);
    }
    fwrite(STDOUT, "OK $msg\n");
}

$base = [
    'mode' => 'edit',
    'user_can_edit' => true,
    'controls_readonly' => false,
    'controls_approval_locked' => false,
    'status' => 'current',
    'internal_id' => 0,
];

ce_ce_edit_assert(ce_mitigation_panel_can_edit_ce($base), 'edit + user_can_edit allows CE');

$view = $base;
$view['mode'] = 'view';
ce_ce_edit_assert(!ce_mitigation_panel_can_edit_ce($view), 'view mode blocks CE');

$readonly = $base;
$readonly['controls_readonly'] = true;
ce_ce_edit_assert(!ce_mitigation_panel_can_edit_ce($readonly), 'controls_readonly blocks CE');

$guardGap = $base;
$guardGap['can_edit'] = false;
ce_ce_edit_assert(ce_mitigation_panel_can_edit_ce($guardGap), 'can_edit=0 does not block when user_can_edit');

$row = ['control_id' => 1, 'row_editable' => false];
ce_ce_edit_assert(
    !ce_mitigation_row_allows_ce_edit($row, true, false),
    'row_editable=false blocks row CE'
);
ce_ce_edit_assert(
    ce_mitigation_row_allows_ce_edit(['control_id' => 1], true, false),
    'editable row allows CE when panel allows'
);

fwrite(STDOUT, "All ce_mitigation_ce_edit_test checks passed.\n");
