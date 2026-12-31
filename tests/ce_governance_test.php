<?php

declare(strict_types=1);

/**
 * P6.6 Sprint E + F.1 — CE governance (reason, evidence, basis).
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ce_governance.php';
require_once __DIR__ . '/../includes/ce_change_control.php';

function ce_gov_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $msg\n");
        exit(1);
    }
    fwrite(STDOUT, "OK $msg\n");
}

ce_gov_assert(function_exists('ce_list_change_reasons'), 'ce_list_change_reasons exists');
ce_gov_assert(function_exists('ce_get_reason'), 'ce_get_reason exists');
ce_gov_assert(function_exists('ce_get_reason_by_id'), 'ce_get_reason_by_id exists');
ce_gov_assert(function_exists('ce_change_control_enforce_reason_evidence'), 'enforce reason exists');

$errMissing = ce_change_control_enforce_reason_evidence([
    'source' => CE_CHANGE_SOURCE_UI,
    'reason_id' => 0,
]);
if (ce_change_require_reason() && ce_change_reasons_table_exists()) {
    ce_gov_assert($errMissing !== null && ($errMissing['code'] ?? '') === 'CE_REASON_REQUIRED', 'missing reason blocked');
} else {
    ce_gov_assert($errMissing === null, 'reason enforcement skipped when disabled or no table');
}

$errBypass = ce_change_control_enforce_reason_evidence([
    'source' => CE_CHANGE_SOURCE_SYSTEM,
    'reason_id' => 0,
]);
ce_gov_assert($errBypass === null, 'system source bypasses reason');

$errImport = ce_change_control_enforce_reason_evidence([
    'source' => CE_CHANGE_SOURCE_IMPORT,
    'reason_id' => 0,
]);
ce_gov_assert($errImport === null, 'import source bypasses governance');

$testReason = ce_get_reason_by_code('RISK_REASSESSMENT');
if ($testReason !== null) {
    $errNoEv = ce_change_control_enforce_reason_evidence([
        'source' => CE_CHANGE_SOURCE_UI,
        'reason_id' => (int) $testReason['id'],
        'evidence_url' => '',
        'basis_likelihood' => '',
        'basis_impact' => '',
    ]);
    ce_gov_assert($errNoEv === null, 'RISK_REASSESSMENT does not require evidence or basis when requires_basis=0');
}

$testReasonEv = ce_get_reason_by_code('TEST_RESULT');
if ($testReasonEv !== null && ce_change_require_reason()) {
    $errEv = ce_change_control_enforce_reason_evidence([
        'source' => CE_CHANGE_SOURCE_UI,
        'reason_id' => (int) $testReasonEv['id'],
        'evidence_url' => '',
        'basis_likelihood' => 'MFA rollout completed',
        'basis_impact' => 'Encryption limits blast radius',
    ]);
    ce_gov_assert($errEv !== null && ($errEv['code'] ?? '') === 'CE_EVIDENCE_REQUIRED', 'TEST_RESULT requires evidence');

    $errBasis = ce_change_control_enforce_reason_evidence([
        'source' => CE_CHANGE_SOURCE_UI,
        'reason_id' => (int) $testReasonEv['id'],
        'evidence_url' => 'https://example.com/test.pdf',
        'basis_likelihood' => '',
        'basis_impact' => '',
    ]);
    if (!empty($testReasonEv['requires_basis'])) {
        ce_gov_assert($errBasis !== null && ($errBasis['code'] ?? '') === 'CE_BASIS_REQUIRED', 'TEST_RESULT requires basis when requires_basis=1');
    }
}

$errOk = ce_change_control_enforce_reason_evidence([
    'source' => CE_CHANGE_SOURCE_UI,
    'reason_id' => $testReasonEv ? (int) $testReasonEv['id'] : 1,
    'evidence_url' => 'https://example.com/audit-report.pdf',
    'basis_likelihood' => 'Control tested quarterly',
    'basis_impact' => 'Residual impact reduced after patch',
]);
if ($testReasonEv !== null && ce_change_require_reason()) {
    ce_gov_assert($errOk === null, 'evidence + basis satisfies TEST_RESULT');
}

ce_gov_assert(ce_change_control_api_error_key('CE_REASON_REQUIRED') === 'ce_reason_required', 'API error key reason');
ce_gov_assert(ce_change_control_api_error_key('CE_EVIDENCE_REQUIRED') === 'ce_evidence_required', 'API error key evidence');
ce_gov_assert(ce_change_control_api_error_key('CE_BASIS_REQUIRED') === 'ce_basis_required', 'API error key basis');

if (function_exists('table_exists') && table_exists('ce_change_log') && function_exists('ce_log_change')) {
    $test_risk = 1;
    $test_control = 999991;
    $before = 0;
    $db = db_open();
    $stmt = $db->prepare('SELECT COUNT(*) FROM ce_change_log WHERE risk_id = :r AND control_id = :c');
    $stmt->execute([':r' => $test_risk, ':c' => $test_control]);
    $before = (int) $stmt->fetchColumn();
    db_close($db);

    ce_log_change([
        'risk_id' => $test_risk,
        'control_id' => $test_control,
        'old_l' => 50.0,
        'new_l' => 40.0,
        'old_i' => 50.0,
        'new_i' => 30.0,
        'context' => 'current',
        'user_id' => 0,
        'justification' => 'test multi log 1',
        'reason_id' => $testReasonEv ? (int) $testReasonEv['id'] : null,
        'evidence_url' => 'https://example.com/a',
        'basis_likelihood' => 'Basis L one',
        'basis_impact' => 'Basis I one',
        'source' => CE_CHANGE_SOURCE_UI,
    ]);
    ce_log_change([
        'risk_id' => $test_risk,
        'control_id' => $test_control,
        'old_l' => 40.0,
        'new_l' => 30.0,
        'old_i' => 30.0,
        'new_i' => 20.0,
        'context' => 'current',
        'user_id' => 0,
        'justification' => 'test multi log 2',
        'reason_id' => $testReasonEv ? (int) $testReasonEv['id'] : null,
        'evidence_url' => 'https://example.com/b',
        'basis_likelihood' => 'Basis L two',
        'basis_impact' => 'Basis I two',
        'source' => CE_CHANGE_SOURCE_UI,
    ]);

    $db = db_open();
    $stmt = $db->prepare('SELECT COUNT(*) FROM ce_change_log WHERE risk_id = :r AND control_id = :c');
    $stmt->execute([':r' => $test_risk, ':c' => $test_control]);
    $after = (int) $stmt->fetchColumn();
    db_close($db);

    ce_gov_assert($after >= $before + 2, 'multiple CE changes append log rows (no overwrite)');
}

fwrite(STDOUT, "All ce_governance tests passed.\n");
