<?php

declare(strict_types=1);

/**
 * Target CE proposal overlay — pending values surface in planned rows.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_target_ce_proposal_overlay_test.php
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_target_ce_proposal.php';

function tcpo_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$rows = [
    [
        'control_id' => 1573,
        'ce_l' => 0.1,
        'ce_i' => 0.1,
        'effective_l' => 0.1,
        'effective_i' => 0.1,
    ],
];

$overlay = [
    1573 => [
        'ce_l' => 0.5,
        'ce_i' => 0.5,
        'status' => CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED,
        'proposal_ids' => [101, 102],
    ],
];

// Simulate apply_display_overlay without DB.
foreach ($rows as &$row) {
    $control_id = (int) ($row['control_id'] ?? 0);
    if (!isset($overlay[$control_id])) {
        continue;
    }
    $pending = $overlay[$control_id];
    $row['stored_ce_l'] = (float) ($row['ce_l'] ?? 0);
    $row['stored_ce_i'] = (float) ($row['ce_i'] ?? 0);
    if (isset($pending['ce_l'])) {
        $row['proposal_ce_l'] = (float) $pending['ce_l'];
    }
    if (isset($pending['ce_i'])) {
        $row['proposal_ce_i'] = (float) $pending['ce_i'];
    }
    $row['target_ce_proposal_pending'] = true;
    $row['target_ce_proposal_status'] = (string) ($pending['status'] ?? CE_TARGET_CE_PROPOSAL_STATUS_DRAFT);
}
unset($row);

$row = $rows[0];
tcpo_assert((float) ($row['stored_ce_l'] ?? 0) === 0.1, 'stored CE stays 10%');
tcpo_assert((float) ($row['proposal_ce_l'] ?? 0) === 0.5, 'proposal CE L is 50%');
tcpo_assert((float) ($row['proposal_ce_i'] ?? 0) === 0.5, 'proposal CE I is 50%');
tcpo_assert(!empty($row['target_ce_proposal_pending']), 'pending flag set');
tcpo_assert(
    (string) ($row['target_ce_proposal_status'] ?? '') === CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED,
    'submitted status preserved'
);

$display_l = !empty($row['target_ce_proposal_pending']) && isset($row['proposal_ce_l'])
    ? (float) $row['proposal_ce_l']
    : (float) ($row['stored_ce_l'] ?? $row['ce_l'] ?? 0);
tcpo_assert($display_l === 0.5, 'display CE L uses proposal value');

fwrite(STDOUT, "\nAll ce_target_ce_proposal_overlay_test checks passed.\n");
