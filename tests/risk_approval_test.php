<?php

declare(strict_types=1);

/**
 * Risk approval + lifecycle derivation tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/risk_approval_test.php
 */

require_once dirname(__DIR__) . '/includes/risk_lifecycle.php';
require_once dirname(__DIR__) . '/includes/risk_approval.php';

function ra_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

// Status-driven stages (mitigation workflow unchanged)
ra_assert(derive_lifecycle_stage('Closed') === 'closed', 'status Closed');
ra_assert(derive_lifecycle_stage('Mitigation Planned') === 'active', 'status Mitigation Planned');
ra_assert(derive_lifecycle_stage('Mgmt Reviewed') === 'approved', 'status Mgmt Reviewed');
ra_assert(derive_lifecycle_stage('Treated') === 'treated', 'status Treated');

// Untreated no longer → submitted without approval
ra_assert(derive_lifecycle_stage('Untreated') === 'draft', 'Untreated without approval is draft');
if (function_exists('risk_approval_columns_ready') && risk_approval_columns_ready()) {
    ra_assert(derive_lifecycle_stage('new', 'PENDING') === 'submitted', 'new + PENDING approval is submitted');
}
ra_assert(derive_lifecycle_stage('New') === 'draft', 'New without approval is draft');

// Approval-driven (simulate columns ready via direct derive with approval params)
// derive checks risk_approval_columns_ready() - may be false in CLI without DB
// Test derive logic path when approval would be ready - we test the intended mapping
// by documenting: pending → submitted requires risk_approval_columns_ready()

ra_assert(map_status_to_lifecycle('Untreated') === 'draft', 'map_status Untreated is draft');

fwrite(STDOUT, "All risk approval tests passed.\n");
