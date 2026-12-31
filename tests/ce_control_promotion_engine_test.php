<?php

declare(strict_types=1);

/**
 * P6.3 — control promotion engine (validation & determinism, no DB writes).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_control_promotion_engine_test.php
 */

require_once dirname(__DIR__) . '/includes/ce_control_promotion_engine.php';

function cp_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

cp_assert(function_exists('ce_promote_controls'), 'ce_promote_controls exists');

$bad_ce = ce_promotion_validate_ce_values(1.5, 0.2);
cp_assert(empty($bad_ce['ok']) && ($bad_ce['error'] ?? '') === 'ce_out_of_range', 'rejects CE out of range');

$ok_ce = ce_promotion_validate_ce_values(0.15, 0.10);
cp_assert(!empty($ok_ce['ok']), 'accepts valid CE fractions');

cp_assert(ce_promotion_normalize_source('p7') === CE_PROMOTION_SOURCE_P7, 'normalizes p7 source');
cp_assert(ce_promotion_normalize_source('portfolio') === CE_PROMOTION_SOURCE_PORTFOLIO, 'normalizes portfolio source');

$preserved = ce_promotion_preserve_control_id('A.8.16');
cp_assert($preserved === 'A.8.16', 'preserves ISO control_id string');

$controls = [
    ['control_id' => 'B.1.2', 'ce_l' => 0.1],
    ['control_id' => 'A.8.16', 'ce_l' => 0.2],
    ['control_id' => 42, 'ce_l' => 0.3],
];
$sorted = ce_promotion_sort_controls($controls);
$keys = array_map('ce_promotion_control_sort_key', $sorted);
cp_assert($keys === ['42', 'A.8.16', 'B.1.2'], 'deterministic control_id ASC sort');

$p7 = ce_promotion_payload_from_p7_row([
    'library_control_id' => 0,
    'framework_ref' => 'A.5.1',
    'name' => 'Access policy',
    'ce_l_pct' => 15,
    'ce_i_pct' => 10,
    'reasoning' => 'test',
]);
cp_assert($p7['control_id'] === 'A.5.1', 'P7 payload preserves framework_ref');
cp_assert(abs($p7['ce_l'] - 0.15) < 0.001 && abs($p7['ce_i'] - 0.10) < 0.001, 'P7 payload converts pct to fractions');

$portfolio = ce_promotion_payload_from_portfolio_row([
    'control_id' => 'A.8.16',
    'ce' => 0.25,
    'cost' => 10,
]);
cp_assert($portfolio['control_id'] === 'A.8.16', 'portfolio payload preserves ISO id');
cp_assert(abs($portfolio['ce_l'] - 0.25) < 0.001, 'portfolio payload carries CE forward');

$no_risk = ce_promote_controls(['action' => 'approve', 'controls' => [['control_id' => 'A.1']]]);
cp_assert(empty($no_risk['ok']) && ($no_risk['error'] ?? '') === 'invalid_risk', 'rejects missing risk_id');
cp_assert(($no_risk['meta']['ce_recomputed'] ?? true) === false, 'meta.ce_recomputed is false');

$no_controls = ce_promote_controls(['risk_id' => 1, 'action' => 'approve', 'controls' => []]);
cp_assert(empty($no_controls['ok']) && ($no_controls['error'] ?? '') === 'no_controls', 'rejects empty controls');

cp_assert(ce_promotion_is_forbidden('A.8.16', ['A.8.16', 5]), 'forbidden list matches ISO ref');

fwrite(STDOUT, "\nAll P6.3 control promotion tests passed.\n");
