<?php

declare(strict_types=1);

/**
 * Risk lifecycle mapping tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/risk_lifecycle_test.php
 */

require_once dirname(__DIR__) . '/includes/risk_lifecycle.php';

function rl_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$status_map = [
    'New' => 'draft',
    'Imported' => 'draft',
    'Untreated' => 'draft',
    'Mgmt Reviewed' => 'approved',
    'Mitigation Planned' => 'active',
    'Treated' => 'treated',
    'Closed' => 'closed',
    'Reopened' => 'reopened',
];

foreach ($status_map as $status => $expected) {
    rl_assert(derive_lifecycle_stage($status) === $expected, "derive {$status}");
    rl_assert(map_status_to_lifecycle($status) === $expected, "map {$status}");
}

rl_assert(derive_lifecycle_stage('Unknown') === 'draft', 'unknown status defaults to draft');
rl_assert(lifecycle_stage_label('draft') === 'Draft', 'label draft');
rl_assert(lifecycle_stage_label('submitted') === 'Submitted', 'label submitted');

fwrite(STDOUT, "All risk lifecycle tests passed.\n");
