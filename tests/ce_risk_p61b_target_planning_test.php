<?php

declare(strict_types=1);

/**
 * P6.1b — Target planning preview, validation, explain.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p61b_target_planning_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_risk_target_planning.php';

$failures = 0;

function p61b_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

p61b_assert(function_exists('ce_target_planning_preview'), 'ce_target_planning_preview exists');

$compare = ce_target_planning_compare(9, 4, 0.5, 0.5, 0.7, 0.6);
p61b_assert(($compare['status'] ?? '') === 'improvement_valid', 'comparison valid improvement');
p61b_assert(($compare['reduction'] ?? 0) === -5, 'comparison reduction -5');

$flat = ce_target_planning_compare(9, 9, 0.5, 0.5, 0.5, 0.5);
p61b_assert(($flat['status'] ?? '') === 'no_improvement', 'comparison no improvement');

$sim = ce_risk_simulate_from_ce_fractions(4, 4, 0.5, 0.5);
p61b_assert(isset($sim['score']) && $sim['score'] >= 1, 'simulate from CE fractions');

$scores_stub = [
    'risk_id' => 2903,
    'internal_id' => 1903,
    'inherent' => ['L' => 4, 'I' => 4],
    'current' => ['score' => 9, 'score_display' => 9],
    'target' => ['source' => 'layered_3d_matrix'],
    'audit' => ['CE_current_L' => 0.5, 'CE_current_I' => 0.5],
    'controls' => ['current' => [], 'planned' => []],
];
$validation = ce_target_planning_validate_preview($scores_stub, 0.5, 0.5, 9, null);
p61b_assert(!empty($validation['warnings']), 'no improvement yields warning');

$explain = ce_target_planning_explain(
    $scores_stub,
    ['current_score' => 9, 'target_score' => 4],
    ['blocked_messages' => []],
    0.7,
    0.6
);
p61b_assert(str_contains((string) ($explain['narrative'] ?? ''), '9'), 'explain mentions scores');

$conf = ce_target_planning_confidence_score($scores_stub, [], 0.5, 0.5, 0.7, 0.6);
p61b_assert(($conf['score'] ?? 0) > 0, 'confidence score positive');

$live_id = 2903;
if (function_exists('get_risk_scores') && get_risk_scores($live_id) !== false) {
    $preview = ce_target_planning_preview($live_id);
    p61b_assert(is_array($preview) && isset($preview['preview']['score']), 'live preview for risk 2903');
}

echo $failures === 0 ? "\nAll P6.1b tests passed.\n" : "\n{$failures} failure(s).\n";
exit($failures > 0 ? 1 : 0);
