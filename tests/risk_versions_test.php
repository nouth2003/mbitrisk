<?php

declare(strict_types=1);

/**
 * Risk versioned architecture tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/risk_versions_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/risk_versions.php';
require_once dirname(__DIR__) . '/includes/risk_approval.php';
require_once dirname(__DIR__) . '/includes/risk_approval_ui.php';
require_once dirname(__DIR__) . '/includes/risk_strategy_guard.php';

function rv_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

// Approval status normalization
rv_assert(
    risk_version_normalize_approval('approved') === RISK_VERSION_APPROVAL_APPROVED,
    'normalize approved'
);
rv_assert(
    risk_version_normalize_approval('DRAFT') === RISK_VERSION_APPROVAL_DRAFT,
    'normalize draft'
);
rv_assert(
    risk_version_normalize_approval('REQUIRES_REAPPROVAL') === RISK_VERSION_APPROVAL_REQUIRES_REAPPROVAL,
    'normalize requires reapproval'
);

// Mutable vs approved
$draft = ['approval_status' => RISK_VERSION_APPROVAL_DRAFT];
$approved = ['approval_status' => RISK_VERSION_APPROVAL_APPROVED];
rv_assert(risk_version_is_mutable($draft), 'draft is mutable');
rv_assert(!risk_version_is_mutable($approved), 'approved is not mutable');
rv_assert(risk_version_is_approved($approved), 'approved detection');
rv_assert(!risk_version_is_approved($draft), 'draft not approved');

// Edit lock removed when versioning schema ready (function exists)
rv_assert(function_exists('risk_version_create_from_existing'), 'create_from_existing exists');
rv_assert(function_exists('approve_risk_version'), 'approve_risk_version exists');
rv_assert(function_exists('migrate_risks_to_versioned_model'), 'migration exists');

// Versioned model: no hard edit lock on approved risks
if (function_exists('risk_versions_schema_ready') && risk_versions_schema_ready()) {
    rv_assert(
        risk_approval_is_edit_locked(['approval_status' => RISK_APPROVAL_STATUS_APPROVED]) === false,
        'versioned: approved risk is not edit-locked'
    );
    rv_assert(risk_approval_guard_edit_or_fail(1001) === null, 'versioned: guard allows edits');
} else {
    fwrite(STDOUT, "SKIP: schema not ready (run database upgrade for integration tests)\n");
}

// Strategy guard still available alongside versioning
rv_assert(function_exists('strategy_guard_before_write'), 'strategy guard coexists');

// Source labels
rv_assert(function_exists('risk_version_source_label'), 'source label helper');
rv_assert(risk_version_source_label(RISK_VERSION_SOURCE_IMPORT) === 'Imported', 'import source label');

require_once dirname(__DIR__) . '/includes/risk_version_scoring.php';

// Scoring route contract
$route = risk_version_resolve_scoring_route(2930, [
    'scoring_mode' => RISK_VERSION_SCORING_MODE_HYBRID_IMPORT,
    'source' => 'IMPORT',
]);
rv_assert($route['route'] === 'li', 'hybrid import routes to LI');
rv_assert($route['scoring_mode'] === RISK_VERSION_SCORING_MODE_HYBRID_IMPORT, 'hybrid import mode');

$ce_route = risk_version_resolve_scoring_route(2930, [
    'scoring_mode' => RISK_VERSION_SCORING_MODE_CE_BASED,
    'calculation_method' => RISK_CALC_METHOD_CE_BASED,
]);
rv_assert(in_array($ce_route['route'], ['ce', 'li'], true), 'CE mode resolves route');

rv_assert(function_exists('convert_li_to_ce_version'), 'convert_li_to_ce_version exists');
rv_assert(function_exists('risk_version_overlay_li_from_version'), 'overlay helper exists');

require_once dirname(__DIR__) . '/includes/risk_version_submit.php';

rv_assert(function_exists('risk_version_submit_finalize_create'), 'submit finalize create exists');
rv_assert(function_exists('risk_version_submit_sync_from_live'), 'submit sync from live exists');
rv_assert(function_exists('risk_version_execute_scoring_contract'), 'scoring contract executor exists');
rv_assert(function_exists('risk_version_build_extended_fields'), 'extended fields builder exists');
rv_assert(defined('TREATMENT_AUDIT_SCORING_EXECUTED'), 'scoring_executed audit constant');
rv_assert(defined('TREATMENT_AUDIT_RISK_VERSION_UPDATED'), 'risk_version_updated audit constant');
rv_assert(defined('TREATMENT_AUDIT_CE_UPDATED'), 'ce_updated audit constant');
rv_assert(defined('TREATMENT_AUDIT_MITIGATION_UPDATED'), 'mitigation_updated audit constant');
rv_assert(function_exists('risk_version_submit_after_ce_change'), 'after_ce_change exists');
rv_assert(function_exists('risk_version_submit_after_mitigation_change'), 'after_mitigation_change exists');
rv_assert(function_exists('risk_version_submit_flush_queued_syncs'), 'flush queued syncs exists');
rv_assert(function_exists('persist_risk_scores_from_ce_impl'), 'persist impl exists');
rv_assert(function_exists('risk_version_submit_flush_or_fail'), 'flush_or_fail exists');
rv_assert(function_exists('risk_version_submit_batch_mode_start'), 'batch_mode_start exists');
rv_assert(function_exists('risk_version_compute_scoring_hash'), 'scoring hash exists');
rv_assert(defined('TREATMENT_AUDIT_SCORING_DRIFT_DETECTED'), 'scoring_drift_detected constant');

require_once dirname(__DIR__) . '/includes/risk_version_scoring_hash.php';
require_once dirname(__DIR__) . '/includes/risk_version_idempotency.php';
require_once dirname(__DIR__) . '/includes/risk_version_observability.php';
require_once dirname(__DIR__) . '/includes/risk_version_strict.php';
require_once dirname(__DIR__) . '/includes/risk_version_replay.php';
require_once dirname(__DIR__) . '/includes/risk_version_watchdog.php';
require_once dirname(__DIR__) . '/includes/risk_version_scoring_engine.php';
require_once dirname(__DIR__) . '/includes/risk_version_auto_heal.php';

rv_assert(function_exists('risk_version_collect_scoring_hash_payload'), 'scoring hash payload collector exists');
rv_assert(function_exists('risk_version_idempotency_execute'), 'idempotency execute exists');
rv_assert(function_exists('risk_version_replay_scoring'), 'replay scoring exists');
rv_assert(function_exists('risk_version_verify_all'), 'verify_all watchdog exists');
rv_assert(function_exists('risk_version_observability_snapshot'), 'observability snapshot exists');
rv_assert(defined('TREATMENT_AUDIT_HISTORICAL_DRIFT_DETECTED'), 'historical_drift_detected constant');
rv_assert(defined('TREATMENT_AUDIT_REQUEST_SUMMARY'), 'request_summary audit constant');
rv_assert(function_exists('risk_version_current_scoring_engine_version'), 'scoring engine version exists');
rv_assert(function_exists('risk_auto_heal_policy'), 'auto heal policy exists');
rv_assert(function_exists('risk_version_observability_check_alerts'), 'observability check_alerts exists');
rv_assert(defined('RISK_REQUEST_STATUS_PENDING'), 'idempotency PENDING status');
rv_assert(defined('RISK_REQUEST_STATUS_COMPLETED'), 'idempotency COMPLETED status');
rv_assert(defined('RISK_REQUEST_STATUS_FAILED'), 'idempotency FAILED status');

$policy = risk_auto_heal_policy();
rv_assert($policy['drift'] === 'alert', 'default drift policy is alert');
rv_assert($policy['mismatch'] === 'repair', 'default mismatch policy is repair');

$rid = risk_version_submit_request_id();
rv_assert(is_string($rid) && strlen($rid) > 10, 'request_id generated');
rv_assert(risk_version_submit_request_id() === $rid, 'request_id stable per request');

$hash = risk_version_compute_scoring_hash(1);
rv_assert(strlen($hash) === 64, 'scoring hash is sha256 hex');
$hash2 = risk_version_compute_scoring_hash(1);
rv_assert($hash === $hash2, 'scoring hash is deterministic for same inputs');

$payload = risk_version_collect_scoring_hash_payload(1);
rv_assert(isset($payload['scoring_mode']), 'hash payload includes scoring_mode');
rv_assert(array_key_exists('risk_meta', $payload), 'hash payload includes risk_meta');
rv_assert(array_key_exists('assets', $payload), 'hash payload includes assets');

risk_version_observability_increment('scoring_executions');
$snap = risk_version_observability_snapshot();
rv_assert(($snap['scoring_executions'] ?? 0) >= 1, 'observability increment works');
$rates = risk_version_observability_rates();
rv_assert(is_array($rates['current_minute']), 'observability rates returns minute bucket');

$extended = risk_version_build_extended_fields(1);
rv_assert(
    in_array($extended['scoring_mode'], [RISK_VERSION_SCORING_MODE_CE_BASED, RISK_VERSION_SCORING_MODE_LI_BASED], true),
    'extended fields scoring_mode is CE or LI'
);
rv_assert($extended['scoring_source'] === RISK_VERSION_SCORING_SOURCE_SYSTEM, 'extended fields scoring_source is SYSTEM');
rv_assert((int) $extended['requires_ce_rebuild'] === 0, 'manual submit requires_ce_rebuild is 0');

if (function_exists('risk_versions_schema_ready') && risk_versions_schema_ready()) {
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT r.id FROM risks r
         INNER JOIN risk_scoring rs ON rs.id = r.id
         LEFT JOIN risk_control_effectiveness rce ON rce.risk_id = r.id
         WHERE rce.id IS NULL
         ORDER BY r.id DESC LIMIT 1'
    );
    $stmt->execute();
    $li_risk_id = (int) $stmt->fetchColumn();
    db_close($db);

    if ($li_risk_id > 0) {
        $active_before = risk_version_get_active($li_risk_id);
        $sync = risk_version_submit_sync_from_live($li_risk_id, 0, 'Test LI sync');
        rv_assert(!empty($sync['success']), 'LI-only risk sync succeeds');
        $active_after = risk_version_get_active($li_risk_id);
        rv_assert($active_after !== null, 'LI risk has active version after sync');
        if ($active_before !== null) {
            rv_assert(
                (int) ($active_after['current_likelihood'] ?? 0) > 0 || (int) ($active_after['current_impact'] ?? 0) > 0,
                'LI risk version has current L/I after sync'
            );
        }
    } else {
        fwrite(STDOUT, "SKIP: no LI-only risk found for integration test\n");
    }

    if (function_exists('risk_request_log_schema_ready') && risk_request_log_schema_ready()) {
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT r.id FROM risks r
             INNER JOIN risk_versions v ON v.id = r.current_version_id
             ORDER BY r.id DESC LIMIT 1'
        );
        $stmt->execute();
        $test_risk_id = (int) $stmt->fetchColumn();
        db_close($db);

        if ($test_risk_id > 0) {
            $first = risk_version_submit_sync_from_live($test_risk_id, 0, 'Idempotency test');
            $second = risk_version_submit_sync_from_live($test_risk_id, 0, 'Idempotency test');
            rv_assert(!empty($first['success']), 'idempotency first sync succeeds');
            rv_assert(!empty($second['success']), 'idempotency second sync succeeds');
            rv_assert(!empty($second['idempotent_replay']), 'duplicate request returns cached result');
            rv_assert(
                (int) ($second['version_id'] ?? 0) === (int) ($first['version_id'] ?? 0),
                'idempotent replay preserves version_id'
            );

            $active = risk_version_get_active($test_risk_id);
            if ($active !== null) {
                $version_id = (int) $active['id'];
                $replay = risk_version_replay_scoring($version_id);
                rv_assert(!empty($replay['success']), 'replay scoring succeeds');
                rv_assert(array_key_exists('hash_match', $replay), 'replay returns hash_match');
                rv_assert(array_key_exists('drift_detected', $replay), 'replay returns drift_detected');
            }

            $watchdog = risk_version_verify_all(true);
            rv_assert(!empty($watchdog['success']), 'watchdog verify_all succeeds');
            rv_assert(isset($watchdog['checked']), 'watchdog returns checked count');
            rv_assert(isset($watchdog['policy']), 'watchdog returns heal policy');
            rv_assert(isset($watchdog['alerts']), 'watchdog returns alert check');

            $alerts = risk_version_observability_check_alerts();
            rv_assert(array_key_exists('ok', $alerts), 'check_alerts returns ok flag');

            if (function_exists('risk_request_log_state_columns_ready') && risk_request_log_state_columns_ready()) {
                $chaos_request_id = 'chaos-' . bin2hex(random_bytes(8));
                $chaos_action = 'chaos_test';
                $db = db_open();
                $stmt = $db->prepare(
                    'INSERT INTO risk_request_log
                        (request_id, risk_id, action_type, status, result_json, processed_at, updated_at)
                     VALUES (:rid, :risk_id, :action, :status, NULL, NOW(), NOW())'
                );
                $stmt->bindValue(':rid', $chaos_request_id, PDO::PARAM_STR);
                $stmt->bindValue(':risk_id', $test_risk_id, PDO::PARAM_INT);
                $stmt->bindValue(':action', $chaos_action, PDO::PARAM_STR);
                $stmt->bindValue(':status', RISK_REQUEST_STATUS_PENDING, PDO::PARAM_STR);
                $stmt->execute();
                db_close($db);

                $chaos_ran = false;
                $chaos_result = risk_version_idempotency_execute(
                    $chaos_request_id,
                    $test_risk_id,
                    $chaos_action,
                    static function () use (&$chaos_ran): array {
                        $chaos_ran = true;

                        return ['success' => true, 'version_id' => 0, 'created_new' => false, 'version_no' => 0];
                    }
                );
                rv_assert($chaos_ran, 'PENDING idempotency row re-executes');
                rv_assert(
                    ($chaos_result['idempotency_status'] ?? '') === RISK_REQUEST_STATUS_COMPLETED,
                    'PENDING recovery marks COMPLETED'
                );

                $chaos_cached = risk_version_idempotency_execute(
                    $chaos_request_id,
                    $test_risk_id,
                    $chaos_action,
                    static function (): array {
                        return ['success' => true, 'version_id' => 999, 'created_new' => true, 'version_no' => 99];
                    }
                );
                rv_assert(!empty($chaos_cached['idempotent_replay']), 'COMPLETED row returns cache');
                rv_assert((int) ($chaos_cached['version_id'] ?? -1) === 0, 'cached result not overwritten by retry');
            }
        }
    } else {
        fwrite(STDOUT, "SKIP: risk_request_log not ready (run upgrade 20260733-001 for idempotency tests)\n");
    }
}

fwrite(STDOUT, "All risk version tests passed.\n");
