<?php

declare(strict_types=1);

/**
 * P6.1b — Control lifecycle pipeline (unit tests, no DB writes).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p61b_lifecycle_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/control_proposal_engine.php';

function p61b_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

p61b_assert(function_exists('ce_proposal_activate_on_risk'), 'ce_proposal_activate_on_risk exists');
p61b_assert(function_exists('ce_proposal_group_lifecycle_for_risk'), 'ce_proposal_group_lifecycle_for_risk exists');
p61b_assert(function_exists('ce_proposal_lifecycle_explain_context'), 'ce_proposal_lifecycle_explain_context exists');

$draft = ce_proposal_lifecycle_bucket(['status' => CE_PROPOSAL_STATUS_DRAFT]);
p61b_assert($draft === 'proposed', 'draft → proposed bucket');

$approved = ce_proposal_lifecycle_bucket(['status' => CE_PROPOSAL_STATUS_APPROVED]);
p61b_assert($approved === 'approved', 'approved → approved bucket');

$active = ce_proposal_lifecycle_bucket([
    'status' => CE_PROPOSAL_STATUS_APPROVED,
    'activation_status' => CE_PROPOSAL_ACTIVATION_ACTIVE,
]);
p61b_assert($active === 'active', 'activation_status active → active bucket');

$ctx = ce_proposal_lifecycle_explain_context(0, 9, 4);
p61b_assert(is_array($ctx), 'explain context array');

if (ce_proposal_lifecycle_ready()) {
    p61b_assert(true, 'lifecycle schema columns present');
} else {
    fwrite(STDOUT, "SKIP: lifecycle schema not installed (run DB upgrade to 20260614-001)\n");
}

fwrite(STDOUT, "All P6.1b lifecycle tests passed.\n");
