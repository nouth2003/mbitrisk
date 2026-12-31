<?php

declare(strict_types=1);

/**
 * Phase 3.2 — UI/engine consistency validation.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_ui_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_core.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_simulation.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_explain.php';

function ui3_assert(bool $c, string $m): void
{
    if (!$c) {
        fwrite(STDERR, "FAIL: $m\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: $m\n");
}

$db = db_open();
$stmt = $db->query(
    "SELECT r.id FROM risks r
     INNER JOIN mitigations m ON m.risk_id = r.id
     LIMIT 1"
);
$row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
db_close($db);

if (!$row) {
    fwrite(STDOUT, "SKIP: no CE_BASED risk with mitigation for live UI test\n");
    exit(0);
}

$risk_id = (int) $row['id'];

$impact = ce_optimizer_compute_impacts($risk_id, ['include_interactions' => true]);
ui3_assert(is_array($impact) && !empty($impact['controls']), 'impact loads for live risk');

$explained = ce_optimizer_explain_impact_payload($impact);
$first = $explained['controls'][0] ?? null;
ui3_assert(is_array($first) && isset($first['explain']['tooltip']), 'impact rows include explain tooltips');
ui3_assert(isset($first['explain']['drivers']), 'impact rows include interaction drivers');

$ctx = ce_optimizer_load_context($risk_id);
ui3_assert(is_array($ctx), 'context loads');
$baseline = (float) ($ctx['current_score'] ?? 0);

$controls = (array) ($ctx['controls'] ?? []);
if (count($controls) >= 1) {
    $remove_id = (int) ($controls[0]['control_id'] ?? 0);
    $sim = ce_optimizer_run_simulation($risk_id, ['remove_controls' => [$remove_id]]);
    ui3_assert(is_array($sim), 'simulate returns payload');
    ui3_assert(
        abs((float) $sim['baseline_score'] - $baseline) < 0.05,
        'simulate baseline matches engine context (UI consistency)'
    );
    ui3_assert(isset($sim['new_score'], $sim['delta']), 'simulate returns score delta for sandbox UI');
}

$summary = $first['explain'] ?? [];
ui3_assert(
    isset($summary['base_delta_r'], $summary['final_delta_r']),
    'explainability: per-control base and final delta present'
);

fwrite(STDOUT, "\nPhase 3.2 UI consistency tests passed (risk $risk_id).\n");
