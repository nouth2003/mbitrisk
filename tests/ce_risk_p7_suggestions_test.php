<?php

declare(strict_types=1);

/**
 * P7 — Auto Control Mapping & CE Suggestion Engine (unit tests, minimal DB).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p7_suggestions_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_p7_control_suggestion_engine.php';

function p7_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

p7_assert(function_exists('ce_p7_suggest_controls'), 'ce_p7_suggest_controls exists');
p7_assert(function_exists('ce_p7_match_score'), 'ce_p7_match_score exists');
p7_assert(function_exists('ce_p7_suggest_ce_for_pattern'), 'ce_p7_suggest_ce_for_pattern exists');
p7_assert(function_exists('ce_p7_ghost_planned_rows'), 'ce_p7_ghost_planned_rows exists');
p7_assert(function_exists('ce_p7_simulate_ghost_impact'), 'ce_p7_simulate_ghost_impact exists');

$patterns = ce_p7_catalog_patterns();
p7_assert($patterns !== [], 'catalog has patterns');

$mfa = null;
foreach ($patterns as $p) {
    if (($p['pattern_id'] ?? '') === 'mfa') {
        $mfa = $p;
        break;
    }
}
p7_assert($mfa !== null, 'mfa pattern in catalog');

$ctx = [
    'risk_display_id' => 42,
    'text_blob' => 'unauthorized access weak authentication password login',
    'asset_type' => 'identity',
    'category' => 'access',
    'technology' => 'cloud',
    'cia' => ['C' => 3, 'I' => 3, 'A' => 0],
    'classic_l' => 4,
    'classic_i' => 5,
    'current_control_ids' => [],
    'planned_control_ids' => [],
    'low_maturity' => false,
    'scores' => ['current' => ['score_display' => 20]],
];

$match = ce_p7_match_score($mfa, $ctx);
p7_assert($match >= CE_P7_MATCH_THRESHOLD_DEFAULT, 'mfa matches weak auth context');

$ce = ce_p7_suggest_ce_for_pattern($mfa, $ctx);
p7_assert($ce['ce_l'] >= 0.40 && $ce['ce_l'] <= 0.90, 'preventive CE_L in realistic band');
p7_assert($ce['ce_i'] <= 0.90, 'CE_I capped at 90%');

$ce2 = ce_p7_suggest_ce_for_pattern($mfa, $ctx);
p7_assert($ce['ce_l'] === $ce2['ce_l'] && $ce['ce_i'] === $ce2['ce_i'], 'deterministic CE for same input');

$result = ce_p7_suggest_controls($ctx);
$suggestions = (array) ($result['suggested_controls'] ?? []);
p7_assert($suggestions !== [], 'suggestions returned for matching context');

foreach ($suggestions as $row) {
    p7_assert(($row['ce_l_suggested'] ?? 0) <= CE_P7_CE_MAX, 'no over-optimistic CE_L');
    p7_assert(($row['ce_i_suggested'] ?? 0) <= CE_P7_CE_MAX, 'no over-optimistic CE_I');
    p7_assert(trim((string) ($row['reasoning'] ?? '')) !== '', 'reasoning required');
}

$agg = (array) ($result['aggregated_projection'] ?? []);
p7_assert(isset($agg['ce_l_total_pct'], $agg['estimated_target_risk']), 'aggregated projection present');

$none = ce_p7_suggest_controls($ctx, []);
p7_assert(($none['active_suggestions'] ?? null) === [], 'explicit empty enabled => no active');

$ghost = ce_p7_ghost_planned_rows((array) ($result['active_suggestions'] ?? []));
p7_assert($ghost !== [], 'ghost rows for active suggestions');
p7_assert(!empty($ghost[0]['is_ghost_suggestion']), 'ghost flag set');

$gid = ce_p7_ghost_control_id('mfa');
p7_assert(ce_p7_is_ghost_control_id($gid), 'ghost id in reserved range');

fwrite(STDOUT, "\nAll P7 suggestion engine checks passed.\n");
