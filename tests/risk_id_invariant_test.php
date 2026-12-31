<?php

declare(strict_types=1);

/**
 * Risk ID invariants — non-negotiable regression suite.
 *
 * @critical
 * @do-not-modify
 *
 * CI blocks deletion or gutting of this file (see scripts/check_risk_id_invariant_guard.sh).
 * Any intentional change requires architecture review per ADR-001.
 */

require_once __DIR__ . '/../includes/risk_id_helper.php';

function risk_id_invariant_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "INVARIANT FAIL: {$message}\n");
        exit(1);
    }
}

// --- Core identity (no offset remap) ---
risk_id_invariant_assert(risk_parse_input_id(1) === 1, 'INVARIANT: parse id 1');
risk_id_invariant_assert(risk_parse_input_id(1001) === 1001, 'INVARIANT: 1001 is not remapped to 1');
risk_id_invariant_assert(risk_parse_input_id(1001) !== 1, 'INVARIANT: must never remap 1001 to 1');

// --- API contract ---
risk_id_invariant_assert(risk_parse_api_risk_id('123') === 123, 'INVARIANT: api digit string 123');
risk_id_invariant_assert(risk_parse_api_risk_id('abc') === 0, 'INVARIANT: api reject non-integer string');
risk_id_invariant_assert(risk_parse_api_risk_id('12.3') === 0, 'INVARIANT: api reject decimal string');

// --- Display mapping is identity ---
risk_id_invariant_assert(risk_get_display_id(5447) === 5447, 'INVARIANT: display id identity');

// --- Legacy surface must not exist (Phase 7) ---
risk_id_invariant_assert(!function_exists('risk_legacy_offset_input_detected'), 'INVARIANT: no legacy detection');
risk_id_invariant_assert(!function_exists('risk_warn_if_legacy_offset_input'), 'INVARIANT: no legacy warn');
risk_id_invariant_assert(!defined('RISK_LEGACY_OFFSET_DETECT'), 'INVARIANT: no legacy offset constant');
risk_id_invariant_assert(!function_exists('risk_id_strict_legacy_reject'), 'INVARIANT: no strict legacy flag');

// --- Safety helpers remain ---
risk_id_invariant_assert(function_exists('risk_assert_canonical_id'), 'INVARIANT: canonical guard exists');
risk_id_invariant_assert(function_exists('risk_parse_api_risk_id'), 'INVARIANT: api parser exists');

if (defined('CE_RISK_DISPLAY_ID_OFFSET')) {
    fwrite(STDERR, "INVARIANT FAIL: CE_RISK_DISPLAY_ID_OFFSET must not exist\n");
    exit(1);
}

echo "risk_id_invariant_test: OK\n";
