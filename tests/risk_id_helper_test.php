<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/risk_id_helper.php';

function risk_id_helper_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

// Phase 5 regression: canonical ids only — no offset remap
risk_id_helper_assert(risk_get_display_id(1) === 1, 'display id from internal 1');
risk_id_helper_assert(risk_get_display_id(5447) === 5447, 'display id from internal 5447');
risk_id_helper_assert(risk_get_display_id(0) === 0, 'display id from internal 0');
risk_id_helper_assert(risk_parse_input_id(1) === 1, 'parse canonical id 1');
risk_id_helper_assert(risk_parse_input_id(5447) === 5447, 'parse canonical id 5447');
risk_id_helper_assert(risk_parse_input_id('1001') === 1001, 'parse string 1001');
risk_id_helper_assert(risk_parse_input_id(1001) === 1001, 'legacy offset id 1001 is NOT remapped to 1');
risk_id_helper_assert(risk_parse_input_id(1001) !== 1, 'must not remap 1001 to 1');
risk_id_helper_assert(risk_parse_input_id(0) === 0, 'parse zero');
risk_id_helper_assert(risk_parse_input_id(-5) === 0, 'parse negative to zero');
risk_id_helper_assert(risk_normalize_to_display_id(5) === 5, 'normalize canonical id');
risk_id_helper_assert(risk_normalize_to_display_id(1001) === 1001, 'normalize does not subtract offset');

risk_id_helper_assert(risk_parse_api_risk_id('42') === 42, 'api parse integer string');
risk_id_helper_assert(risk_parse_api_risk_id('1001') === 1001, 'api parse 1001 unchanged');
risk_id_helper_assert(risk_parse_api_risk_id('abc') === 0, 'api reject non-integer');
risk_id_helper_assert(risk_parse_api_risk_id('') === 0, 'api reject empty');
risk_id_helper_assert(risk_parse_api_risk_id(null) === 0, 'api reject null');

risk_id_helper_assert(
    risk_sql_display_id_expr('risk_id') === 'risk_id',
    'sql display expr'
);
risk_id_helper_assert(
    risk_sql_risks_id_display_expr('r') === 'r.id',
    'sql risks id expr'
);

risk_id_helper_assert(risk_is_display_id(1), 'positive id is display id');
risk_id_helper_assert(risk_is_display_id(1001), 'id 1001 is a valid numeric display id');
risk_id_helper_assert(!risk_is_display_id(0), 'zero is not display id');
risk_id_helper_assert(risk_is_valid_display_risk_id(1), 'valid display risk 1');
risk_id_helper_assert(risk_is_valid_display_risk_id(1001), 'id 1001 is valid display risk id');
risk_id_helper_assert(!risk_is_valid_display_risk_id(0), 'zero is not valid display risk');
risk_id_helper_assert(risk_coerce_to_internal_id(1001) === 1001, 'coerce does not remap legacy offset');
risk_id_helper_assert(risk_coerce_to_internal_id(5) === 5, 'coerce canonical unchanged');

risk_id_helper_assert(function_exists('risk_assert_canonical_id'), 'runtime guard exists');
risk_id_helper_assert(function_exists('risk_observability_log'), 'observability log exists');
risk_id_helper_assert(function_exists('risk_api_require_risk_id'), 'api require exists');
risk_id_helper_assert(risk_id_audit_strict_enabled() === true, 'audit strict default on');
risk_id_helper_assert(RISK_ID_SUSPICIOUS_THRESHOLD === 10000000, 'suspicious threshold');
risk_id_helper_assert(!function_exists('risk_legacy_offset_input_detected'), 'no legacy detection');
risk_id_helper_assert(!defined('RISK_LEGACY_OFFSET_DETECT'), 'no legacy offset constant');

if (defined('CE_RISK_DISPLAY_ID_OFFSET')) {
    fwrite(STDERR, "FAIL: CE_RISK_DISPLAY_ID_OFFSET must not be defined after Phase 5\n");
    exit(1);
}

echo "risk_id_helper_test: OK\n";
