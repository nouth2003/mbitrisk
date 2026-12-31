<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_control_suggestion_engine.php';

function ce_suggest_assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function ce_suggest_assert_float(float $expected, float $actual, string $label, float $eps = 0.0001): void
{
    if (abs($expected - $actual) > $eps) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// clamp
ce_suggest_assert_float(0.5, ce_suggest_clamp(0.5, 0.6), 'clamp within max');
ce_suggest_assert_float(0.6, ce_suggest_clamp(0.9, 0.6), 'clamp above max');
ce_suggest_assert_float(0.0, ce_suggest_clamp(-0.2, 0.5), 'clamp below zero');

// type heuristic — preventive boosts L
$prev = ce_suggest_type_heuristic(['preventive'], '');
ce_suggest_assert_float(0.1, $prev['boost_l'], 'preventive boost L');

// detective boosts I
$det = ce_suggest_type_heuristic(['detective'], '');
ce_suggest_assert_float(0.1, $det['boost_i'], 'detective boost I');

// context — IT security
$ctx = ce_suggest_context_adjustment(['risk_category' => 'it security', 'asset_type' => '']);
ce_suggest_assert_float(0.05, $ctx['adj_l'], 'IT security context L');

// context — manual process lowers L/I
$manual = ce_suggest_context_adjustment(['risk_category' => '', 'asset_type' => 'manual_process']);
ce_suggest_assert_float(-0.1, $manual['adj_l'], 'manual asset L');
ce_suggest_assert_float(-0.05, $manual['adj_i'], 'manual asset I');

// fallback DE-only when control_id invalid
$fb = ce_suggest_fallback_de_only(0, 'current');
ce_suggest_assert_true(($fb['source'] ?? '') === 'de_fallback', 'fallback source');
ce_suggest_assert_true(isset($fb['CE_L']) && isset($fb['CE_I']), 'fallback has CE pair');

// edge DE = 0 uses default 0.5 in resolve when no catalog
$de_zero = ce_suggest_resolve_de(0, 'current');
ce_suggest_assert_float(0.5, $de_zero['de'], 'missing control default DE 0.5');

// engine produces distinct L/I for preventive + manual context vs pure DE
$base_de = 0.6;
$type = ce_suggest_type_heuristic(['preventive'], 'Technical');
$ctx_adj = ce_suggest_context_adjustment(['risk_category' => '', 'asset_type' => 'manual']);
$oce_l = ce_suggest_clamp($base_de + $type['boost_l'] + $ctx_adj['adj_l'], $base_de);
$oce_i = ce_suggest_clamp($base_de + $type['boost_i'] + $ctx_adj['adj_i'], $base_de);
ce_suggest_assert_true(abs($oce_l - $base_de) > 0.001 || abs($oce_i - $base_de) > 0.001, 'heuristics change at least one axis');

// historical blend math
$hist_l = 0.4;
$hist_i = 0.3;
$blended_l = CE_SUGGEST_BASE_BLEND * 0.7 + CE_SUGGEST_HIST_BLEND * $hist_l;
$blended_i = CE_SUGGEST_BASE_BLEND * 0.7 + CE_SUGGEST_HIST_BLEND * $hist_i;
ce_suggest_assert_float(0.58, $blended_l, 'historical blend L');
ce_suggest_assert_float(0.54, $blended_i, 'historical blend I');

echo "All ce_control_suggestion_engine tests passed.\n";
