<?php

declare(strict_types=1);

/**
 * Recommendation engine uses ce_control_library (DB) scoring — not static catalogs.
 *
 * Run: php tests/ce_control_library_recommendation_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/ce_control_library_db.php';

function rec_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "OK: {$msg}\n";
}

$control = [
    'control_id' => 'ISO27001-A.5.1',
    'title' => 'Information security policies',
    'domain' => 'Access Control',
    'control_class' => 'Technical',
    'threat_ids' => [17, 19],
    'threats' => [
        ['id' => 17, 'name' => 'Unauthorized Access'],
        ['id' => 19, 'name' => 'Data Breach'],
    ],
    'cia' => ['C' => 'high', 'I' => 'medium', 'A' => 'low'],
    'tags' => ['access', 'policy'],
];

$risk = [
    'threat_ids' => [17, 42],
    'cia' => ['C' => 'high', 'I' => 'medium', 'A' => 'high'],
    'domain' => 'Access Control',
    'control_class' => 'Technical',
    'keywords' => ['access', 'cloud'],
];

$match = ce_control_library_score_control($control, $risk);
rec_assert((float) $match['score'] === 130.0, 'score weights: threats*50 + CIA + domain + class + tag');
rec_assert(($match['explanation']['matched_threats'][0] ?? '') === 'Unauthorized Access', 'matched threat name present');
rec_assert(!empty($match['explanation']['domain_match']), 'domain match explained');
rec_assert(in_array('Matched 1 threat', $match['explanation']['summary'], true), 'summary includes matched threats');
rec_assert(in_array('Aligned with Confidentiality: High', $match['explanation']['summary'], true), 'summary includes CIA alignment');
rec_assert(in_array('Same domain: Access Control', $match['explanation']['summary'], true), 'summary includes domain');

$ai = ce_control_library_ai_input_from_top([
    array_merge($control, ['score' => $match['score'], 'ai_summary' => 'Policy baseline', 'explanation' => $match['explanation']]),
]);
rec_assert(($ai[0]['title'] ?? '') === 'Information security policies', 'AI input carries title');
rec_assert(($ai[0]['summary'] ?? '') === 'Policy baseline', 'AI input carries summary');

echo "All recommendation scoring tests passed.\n";
