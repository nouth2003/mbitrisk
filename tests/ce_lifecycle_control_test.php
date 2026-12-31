<?php

declare(strict_types=1);

/**
 * P6.6 Sprint D — CE lifecycle control + approval workflow.
 */

require_once __DIR__ . '/../includes/ce_lifecycle_control.php';
require_once __DIR__ . '/../includes/ce_change_control.php';

function ce_lc_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $msg\n");
        exit(1);
    }
    fwrite(STDOUT, "OK $msg\n");
}

ce_lc_assert(function_exists('ce_get_lifecycle_status'), 'ce_get_lifecycle_status exists');
ce_lc_assert(function_exists('ce_lifecycle_can_edit_ce'), 'ce_lifecycle_can_edit_ce exists');
ce_lc_assert(function_exists('ce_lifecycle_control_gate'), 'ce_lifecycle_control_gate exists');

$draftCurrent = ce_lifecycle_can_edit_ce(CE_LIFECYCLE_DRAFT, 'current');
ce_lc_assert(!empty($draftCurrent['allow']), 'draft allows current CE edit');

$draftTarget = ce_lifecycle_can_edit_ce(CE_LIFECYCLE_DRAFT, 'target');
ce_lc_assert(!empty($draftTarget['allow']), 'draft allows target CE edit');

$reviewCurrent = ce_lifecycle_can_edit_ce(CE_LIFECYCLE_UNDER_REVIEW, 'current');
ce_lc_assert(empty($reviewCurrent['allow']) && ($reviewCurrent['code'] ?? '') === 'CE_LOCKED_UNDER_REVIEW', 'under_review locks current');

$reviewTarget = ce_lifecycle_can_edit_ce(CE_LIFECYCLE_UNDER_REVIEW, 'target');
ce_lc_assert(!empty($reviewTarget['allow']), 'under_review allows target');

$approvedCurrent = ce_lifecycle_can_edit_ce(CE_LIFECYCLE_APPROVED, 'current');
ce_lc_assert(empty($approvedCurrent['allow']), 'approved locks current');

$finalizedTarget = ce_lifecycle_can_edit_ce(CE_LIFECYCLE_FINALIZED, 'target');
ce_lc_assert(empty($finalizedTarget['allow']) && ($finalizedTarget['code'] ?? '') === 'CE_FINALIZED_LOCK', 'finalized locks all');

$old = ['likelihood' => 0.3, 'impact' => 0.3];
$new = ['likelihood' => 0.5, 'impact' => 0.3];
$meta = [
    'source' => CE_CHANGE_SOURCE_UI,
    'context' => 'current',
    'justification' => 'Quarterly test adjustment',
    'user_id' => 1,
];

$gateNoChange = ce_lifecycle_control_gate(1, 1, $old, $old, $meta, 'current');
ce_lc_assert($gateNoChange === null, 'no CE delta skips gate');

$gateDraft = ce_lifecycle_control_gate(1, 1, $old, $new, $meta, 'current');
ce_lc_assert($gateDraft === null, 'draft risk allows change (no DB)');

$err = ce_lifecycle_format_gate_error([
    'code' => 'CE_PENDING_APPROVAL',
    'message' => 'Submitted',
    'request_id' => 42,
]);
ce_lc_assert(!empty($err['pending_approval']) && (int) $err['request_id'] === 42, 'format pending approval payload');

$badge = ce_lifecycle_badge_html(CE_LIFECYCLE_UNDER_REVIEW, false);
ce_lc_assert(strpos($badge, 'Under review') !== false, 'lifecycle badge renders');

$pendingBadge = ce_lifecycle_badge_html(CE_LIFECYCLE_DRAFT, true);
ce_lc_assert(strpos($pendingBadge, 'Pending approval') !== false, 'pending approval badge renders');

fwrite(STDOUT, "All ce_lifecycle_control tests passed.\n");
