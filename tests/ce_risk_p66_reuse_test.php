<?php

declare(strict_types=1);

/**
 * P6.6 — Control Reuse Intelligence Engine (unit tests, no DB writes).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p66_reuse_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_control_reuse_engine.php';

function p66_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

p66_assert(function_exists('ce_reuse_normalize'), 'ce_reuse_normalize exists');
p66_assert(function_exists('ce_reuse_score'), 'ce_reuse_score exists');
p66_assert(function_exists('ce_reuse_decide'), 'ce_reuse_decide exists');
p66_assert(function_exists('ce_reuse_check'), 'ce_reuse_check exists');
p66_assert(function_exists('ce_reuse_explain'), 'ce_reuse_explain exists');

$norm_a = ce_reuse_normalize('Access Control Policy');
$norm_b = ce_reuse_normalize('User Access Management Policy');
p66_assert(in_array('access', $norm_a['tokens'], true), 'normalize access token');
p66_assert(in_array('control', $norm_a['tokens'], true), 'normalize control token');
p66_assert(in_array('user', $norm_b['tokens'], true), 'normalize user token');

$jaccard = ce_reuse_jaccard($norm_a['tokens'], $norm_b['tokens']);
p66_assert($jaccard > 0.0 && $jaccard < 1.0, 'partial jaccard overlap');

$ce_hi = ce_reuse_ce_component(30, 20, 30, 20);
$ce_lo = ce_reuse_ce_component(30, 20, 80, 80);
p66_assert($ce_hi > $ce_lo, 'CE component drops with delta');

$score = ce_reuse_score(
    ['title' => 'Access Control Policy', 'ce_l' => 30, 'ce_i' => 20, 'tags' => ['access']],
    ['title' => 'Access Control Policy', 'ce_l' => 0.3, 'ce_i' => 0.2, 'tags' => ['access']]
);
p66_assert(($score['score'] ?? 0) >= 80, 'identical titles score high');

$decide_new = ce_reuse_decide([['score' => 40, 'target_type' => 'control', 'id' => 1]]);
p66_assert(($decide_new['decision'] ?? '') === 'new', 'low score => new');

$decide_suggest = ce_reuse_decide([['score' => 70, 'target_type' => 'control', 'id' => 2]]);
p66_assert(($decide_suggest['decision'] ?? '') === 'suggest', 'medium score => suggest');

$decide_reuse = ce_reuse_decide([['score' => 90, 'target_type' => 'control', 'id' => 3]]);
p66_assert(($decide_reuse['decision'] ?? '') === 'reuse', 'high score => reuse');
p66_assert(($decide_reuse['matched_control_id'] ?? 0) === 3, 'matched control id');

$explain = ce_reuse_explain(
    ['title' => 'Test'],
    $decide_reuse,
    [['id' => 3, 'target_type' => 'control', 'title' => 'Test Control']]
);
p66_assert(($explain['lines'] ?? []) !== [], 'explain lines present');

require_once dirname(__DIR__) . '/includes/control_proposal_engine.php';
$dup = ce_proposal_detect_duplicate('Access Control Policy', 30, 20);
p66_assert(isset($dup['matches']), 'P6.5 duplicate wrapper returns matches');
p66_assert(isset($dup['decision']), 'P6.5 duplicate wrapper returns decision');

if (ce_reuse_tables_ready()) {
    p66_assert(true, 'reuse tables present');
} else {
    fwrite(STDOUT, "SKIP: framework_controls / control_proposals not installed\n");
}

fwrite(STDOUT, "All P6.6 reuse tests passed.\n");
