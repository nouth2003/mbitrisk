<?php

declare(strict_types=1);

/**
 * P6.5 — Control Proposal & Promotion Engine (unit tests, no DB writes).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p65_proposals_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/control_proposal_engine.php';

function p65_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

p65_assert(function_exists('ce_proposal_validate'), 'ce_proposal_validate exists');
p65_assert(function_exists('ce_proposal_detect_duplicate'), 'ce_proposal_detect_duplicate exists');
p65_assert(function_exists('ce_proposal_promote'), 'ce_proposal_promote exists');
p65_assert(function_exists('ce_proposal_create_library_control_from_row'), 'ce_proposal_create_library_control_from_row exists');
p65_assert(function_exists('ce_proposal_find_linkable_control_by_title'), 'ce_proposal_find_linkable_control_by_title exists');

p65_assert(ce_proposal_synthetic_control_id(42) === CE_PROPOSAL_CONTROL_ID_BASE + 42, 'synthetic id');
p65_assert(ce_proposal_is_synthetic_control_id(ce_proposal_synthetic_control_id(1)), 'is synthetic');
p65_assert(ce_proposal_id_from_synthetic(ce_proposal_synthetic_control_id(7)) === 7, 'from synthetic');

$valid = ce_proposal_validate([
    'title' => 'Test WAF Proposal',
    'ce_likelihood' => 30,
    'ce_impact' => 20,
]);
p65_assert(!empty($valid['ok']), 'valid proposal passes');

$invalid = ce_proposal_validate(['title' => '', 'ce_likelihood' => 150]);
p65_assert(empty($invalid['ok']), 'invalid CE rejected');
p65_assert(isset($invalid['errors']), 'validation errors present');

$rows = [
    [
        'control_id' => ce_proposal_synthetic_control_id(3),
        'name' => 'Prop A',
        'source' => 'target',
        'delta_risk' => 2,
    ],
];
$enriched = ce_proposal_enrich_contributions($rows);
p65_assert(($enriched[0]['source'] ?? '') === 'proposed', 'enrich sets proposed source');
p65_assert(str_contains((string) ($enriched[0]['name'] ?? ''), '(Proposed)'), 'enrich appends Proposed label');

$planned = ce_proposal_merge_into_planned_controls(0, [['control_id' => 1]]);
p65_assert(count($planned) === 1, 'merge no-op without risk id rows');

p65_assert(ce_proposal_status_badge_class(CE_PROPOSAL_STATUS_APPROVED) === 'success', 'badge approved');
p65_assert(ce_proposal_normalize_fraction(50) === 0.5, 'normalize percent');

$pli = ce_proposal_ce_li_fractions_from_row(['ce_likelihood' => 0.3, 'ce_impact' => 0.0]);
p65_assert(abs($pli['el'] - 0.3) < 1e-6 && abs($pli['ei']) < 1e-6, 'proposal L/I fractions preserved');

if (ce_proposal_tables_ready()) {
    p65_assert(true, 'P6.5 tables present');
} else {
    fwrite(STDOUT, "SKIP: P6.5 tables not installed (run DB upgrade)\n");
}

fwrite(STDOUT, "All P6.5 proposal tests passed.\n");
