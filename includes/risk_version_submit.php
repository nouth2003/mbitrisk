<?php


require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Version-first manual risk submission orchestrator (20260730-001).
 *
 * All create/update entry points must finalize through this module so scoring
 * runs via risk_version_resolve_scoring_route() and results sync back to versions.
 */

require_once realpath(__DIR__ . '/risk_versions.php');
require_once realpath(__DIR__ . '/risk_version_scoring.php');
require_once realpath(__DIR__ . '/risk_treatment_audit.php');
require_once realpath(__DIR__ . '/risk_version_scoring_hash.php');
require_once realpath(__DIR__ . '/risk_version_idempotency.php');
require_once realpath(__DIR__ . '/risk_version_observability.php');
require_once realpath(__DIR__ . '/risk_version_strict.php');
require_once realpath(__DIR__ . '/risk_version_scoring_engine.php');

/**
 * Extended scoring fields for manual submit (CE if CE rows exist, else LI).
 *
 * @return array<string, mixed>
 */
function risk_version_build_extended_fields(int $internal_risk_id, $db = null): array
{
    $ce_exists = risk_version_ce_data_exists($internal_risk_id, $db);
    $snapshot = risk_version_snapshot_from_risk($internal_risk_id, $db);

    // CE rows can exist for reporting even when the risk's canonical scoring
    // method is LI-based. The scoring mode must follow the risk's calculation
    // method; otherwise a CE_BASED mode resolved onto an LI route is flagged
    // as an ambiguous scoring source and aborts the request in strict mode.
    $scoring_mode = $ce_exists ? RISK_VERSION_SCORING_MODE_CE_BASED : RISK_VERSION_SCORING_MODE_LI_BASED;
    if (function_exists('risk_calculation_method_is_li_based')
        && risk_calculation_method_is_li_based($internal_risk_id)) {
        $scoring_mode = RISK_VERSION_SCORING_MODE_LI_BASED;
    }

    return [
        'scoring_mode' => $scoring_mode,
        'scoring_source' => RISK_VERSION_SCORING_SOURCE_SYSTEM,
        'requires_ce_rebuild' => 0,
        'initial_likelihood' => $snapshot['initial_likelihood'] ?? null,
        'initial_impact' => $snapshot['initial_impact'] ?? null,
        'residual_likelihood' => $snapshot['residual_likelihood'] ?? null,
        'residual_impact' => $snapshot['residual_impact'] ?? null,
    ];
}

/**
 * Copy computed L/I legs from risk_scoring onto the active version row.
 */
function risk_version_refresh_scores_on_version(int $internal_risk_id, int $version_id, $db = null): void
{
    if ($internal_risk_id <= 0 || $version_id <= 0 || !risk_versions_schema_ready()) {
        return;
    }

    if (!table_exists('risk_scoring')) {
        return;
    }

    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    $stmt = $db->prepare(
        'SELECT current_likelihood, current_impact, target_likelihood, target_impact,
                CLASSIC_likelihood, CLASSIC_impact
         FROM risk_scoring WHERE id = :id LIMIT 1'
    );
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $scoring = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $sets = [];
    $params = [':id' => $version_id];
    foreach (['current_likelihood', 'current_impact', 'target_likelihood', 'target_impact'] as $col) {
        if (array_key_exists($col, $scoring) && $scoring[$col] !== null && $scoring[$col] !== '') {
            $sets[] = "{$col} = :{$col}";
            $params[":{$col}"] = (int) $scoring[$col];
        }
    }

    if ($sets !== []) {
        $stmt = $db->prepare('UPDATE risk_versions SET ' . implode(', ', $sets) . ' WHERE id = :id');
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
    }

    $extended = [
        'initial_likelihood' => isset($scoring['CLASSIC_likelihood']) && $scoring['CLASSIC_likelihood'] !== ''
            ? (int) $scoring['CLASSIC_likelihood'] : null,
        'initial_impact' => isset($scoring['CLASSIC_impact']) && $scoring['CLASSIC_impact'] !== ''
            ? (int) $scoring['CLASSIC_impact'] : null,
        'residual_likelihood' => isset($scoring['current_likelihood']) && $scoring['current_likelihood'] !== ''
            ? (int) $scoring['current_likelihood'] : null,
        'residual_impact' => isset($scoring['current_impact']) && $scoring['current_impact'] !== ''
            ? (int) $scoring['current_impact'] : null,
    ];
    risk_version_apply_extended_fields($version_id, $extended, $db);

    if ($own_db) {
        db_close($db);
    }
}

/**
 * Central scoring contract execution (CE OR LI, strict — no silent fallback).
 *
 * @return array{route: string, scoring_mode: string, success: bool}
 */
function risk_version_execute_scoring_contract(int $internal_risk_id, int $user_id = 0, ?array $audit_ctx = null): array
{
    if ($internal_risk_id <= 0) {
        throw new RuntimeException('Invalid scoring route');
    }

    $ctx = risk_version_get_scoring_context($internal_risk_id);
    $route_info = risk_version_resolve_scoring_route($internal_risk_id, $ctx);
    $route = $route_info['route'] ?? '';

    if (!function_exists('ce_get_risk_scores_compute')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $display_id = risk_get_display_id((int) $internal_risk_id);

    risk_version_submit_begin_scoring_contract();
    try {
        if ($route === 'ce') {
            ce_get_risk_scores_compute($display_id);
            persist_risk_scores_from_ce($display_id);
        } elseif ($route === 'li') {
            risk_version_compute_li_scores($internal_risk_id, $display_id, $ctx);
        } else {
            throw new RuntimeException('Invalid scoring route');
        }
    } finally {
        risk_version_submit_end_scoring_contract();
    }

    $audit_ctx = is_array($audit_ctx) ? $audit_ctx : risk_version_submit_current_audit_context();
    risk_version_observability_increment('scoring_executions');
    risk_version_audit($internal_risk_id, TREATMENT_AUDIT_SCORING_EXECUTED, array_merge([
        'risk_version_id' => $ctx['risk_version_id'] ?? null,
        'version_no' => $ctx['version_no'] ?? null,
        'route' => $route,
        'scoring_mode' => $route_info['scoring_mode'] ?? null,
        'user_id' => $user_id,
        'request_id' => risk_version_submit_request_id(),
        'trigger_event_id' => $audit_ctx['trigger_event_id'] ?? null,
    ], $audit_ctx));

    return [
        'route' => $route,
        'scoring_mode' => (string) ($route_info['scoring_mode'] ?? ''),
        'success' => true,
    ];
}

/**
 * Ensure risks.current_version_id matches the active version (optional auto-repair).
 */
function risk_version_assert_integrity(int $internal_risk_id, bool $auto_repair = false): void
{
    if ($internal_risk_id <= 0 || !risk_versions_schema_ready()) {
        return;
    }

    if (!field_exists_in_table('current_version_id', 'risks')) {
        return;
    }

    $db = db_open();
    $active = risk_version_get_active($internal_risk_id, $db);
    if ($active === null) {
        db_close($db);

        return;
    }

    $stmt = $db->prepare('SELECT current_version_id FROM risks WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $current_version_id = (int) $stmt->fetchColumn();
    $active_id = (int) $active['id'];

    if ($current_version_id === $active_id) {
        db_close($db);

        return;
    }

    if ($auto_repair) {
        $stmt = $db->prepare('UPDATE risks SET current_version_id = :vid WHERE id = :id');
        $stmt->bindValue(':vid', $active_id, PDO::PARAM_INT);
        $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);

        return;
    }

    db_close($db);
    throw new RuntimeException('Risk version integrity mismatch for risk ' . $internal_risk_id);
}

/**
 * Diff live risk state vs active version for version-layer writes.
 *
 * @return array<string, mixed>
 */
function risk_version_submit_collect_live_changes(int $internal_risk_id): array
{
    $snapshot = risk_version_snapshot_from_risk($internal_risk_id);
    $active = risk_version_get_active($internal_risk_id);

    $version_keys = [
        'description', 'current_likelihood', 'current_impact', 'target_likelihood', 'target_impact',
        'treatment_strategy', 'risk_mode', 'calculation_method',
    ];

    $changes = [];
    foreach ($version_keys as $key) {
        $snap_val = $snapshot[$key] ?? null;
        $active_val = $active[$key] ?? null;
        if ($active === null || $snap_val != $active_val) {
            $changes[$key] = $snap_val;
        }
    }

    return $changes;
}

/**
 * Apply version changes, run scoring contract, persist scores, sync legacy tables.
 *
 * @param array<string, mixed> $changes
 * @return array{success: bool, version_id: int, created_new: bool, version_no: int, message?: string, skipped?: bool}
 */
function risk_version_submit_apply_changes(
    int $internal_risk_id,
    array $changes,
    int $user_id = 0,
    ?string $reason = null,
    bool $finalize_after = true
): array {
    if ($internal_risk_id <= 0 || !risk_versions_schema_ready()) {
        return ['success' => true, 'version_id' => 0, 'created_new' => false, 'version_no' => 0, 'skipped' => true];
    }

    return risk_version_idempotency_execute(
        risk_version_submit_request_id(),
        $internal_risk_id,
        'apply_changes',
        static function () use ($internal_risk_id, $changes, $user_id, $reason, $finalize_after): array {
            return risk_version_submit_apply_changes_impl($internal_risk_id, $changes, $user_id, $reason, $finalize_after);
        }
    );
}

/**
 * @param array<string, mixed> $changes
 * @return array{success: bool, version_id: int, created_new: bool, version_no: int, message?: string, skipped?: bool}
 */
function risk_version_submit_apply_changes_impl(
    int $internal_risk_id,
    array $changes,
    int $user_id = 0,
    ?string $reason = null,
    bool $finalize_after = true
): array {
    if ($internal_risk_id <= 0 || !risk_versions_schema_ready()) {
        return ['success' => true, 'version_id' => 0, 'created_new' => false, 'version_no' => 0, 'skipped' => true];
    }

    $changes = array_merge($changes, risk_version_build_extended_fields($internal_risk_id));

    $result = risk_version_create_from_existing(
        $internal_risk_id,
        $changes,
        $user_id,
        $reason ?? 'Risk updated',
        RISK_VERSION_SOURCE_USER_EDIT
    );

    if (!empty($result['created_new'])) {
        risk_version_observability_increment('version_forks');
    }

    if (empty($result['success'])) {
        return $result;
    }

    $audit_ctx = risk_version_submit_current_audit_context();
    risk_version_execute_scoring_contract($internal_risk_id, $user_id, $audit_ctx);

    $version_id = (int) $result['version_id'];
    if ($finalize_after) {
        risk_version_submit_finalize_version_scores($internal_risk_id, $version_id, $user_id);
    }

    if (empty($result['created_new'])) {
        risk_version_audit($internal_risk_id, TREATMENT_AUDIT_RISK_VERSION_UPDATED, [
            'risk_version_id' => $version_id,
            'version_no' => (int) ($result['version_no'] ?? 0),
            'user_id' => $user_id,
            'request_id' => risk_version_submit_request_id(),
            'trigger_event_id' => $audit_ctx['trigger_event_id'] ?? null,
            'change_diff' => $changes,
        ]);
    }

    return $result;
}

/**
 * Finalize a newly created risk after legacy risk + risk_scoring rows exist.
 *
 * @return array{success: bool, version_id: int, created_new: bool, version_no: int, message?: string}
 */
function risk_version_submit_finalize_create(int $internal_risk_id, int $user_id = 0, bool $finalize_after = true): array
{
    if ($internal_risk_id <= 0 || !risk_versions_schema_ready()) {
        return ['success' => true, 'version_id' => 0, 'created_new' => false, 'version_no' => 0, 'skipped' => true];
    }

    return risk_version_idempotency_execute(
        risk_version_submit_request_id(),
        $internal_risk_id,
        'finalize_create',
        static function () use ($internal_risk_id, $user_id, $finalize_after): array {
            return risk_version_submit_finalize_create_impl($internal_risk_id, $user_id, $finalize_after);
        }
    );
}

/**
 * @return array{success: bool, version_id: int, created_new: bool, version_no: int, message?: string}
 */
function risk_version_submit_finalize_create_impl(int $internal_risk_id, int $user_id = 0, bool $finalize_after = true): array
{
    if ($internal_risk_id <= 0 || !risk_versions_schema_ready()) {
        return ['success' => true, 'version_id' => 0, 'created_new' => false, 'version_no' => 0, 'skipped' => true];
    }

    risk_version_assert_integrity($internal_risk_id, true);

    $active = risk_version_get_active($internal_risk_id);
    if ($active === null) {
        $snapshot = risk_version_snapshot_from_risk($internal_risk_id);
        $overrides = array_merge($snapshot, risk_version_build_extended_fields($internal_risk_id));
        $version_id = risk_version_create_initial(
            $internal_risk_id,
            $user_id,
            RISK_VERSION_SOURCE_USER_EDIT,
            $overrides
        );

        if ($version_id <= 0) {
            return ['success' => false, 'version_id' => 0, 'created_new' => false, 'version_no' => 0, 'message' => 'Failed to create initial version'];
        }

        $result = ['success' => true, 'version_id' => $version_id, 'created_new' => true, 'version_no' => 1];
    } else {
        $result = [
            'success' => true,
            'version_id' => (int) $active['id'],
            'created_new' => false,
            'version_no' => (int) ($active['version_no'] ?? 1),
        ];
    }

    risk_version_execute_scoring_contract($internal_risk_id, $user_id, risk_version_submit_current_audit_context());

    $version_id = (int) $result['version_id'];
    if ($finalize_after) {
        risk_version_submit_finalize_version_scores($internal_risk_id, $version_id, $user_id);
    }

    return $result;
}

/**
 * Sync active version from live tables after legacy writes (details/score/update API).
 *
 * @return array{success: bool, version_id: int, created_new: bool, version_no: int, message?: string, skipped?: bool}
 */
function risk_version_submit_sync_from_live(int $internal_risk_id, int $user_id = 0, ?string $reason = null, bool $finalize_after = true): array
{
    if ($internal_risk_id <= 0 || !risk_versions_schema_ready()) {
        return ['success' => true, 'version_id' => 0, 'created_new' => false, 'version_no' => 0, 'skipped' => true];
    }

    $request_id = risk_version_submit_request_id();
    $action = 'sync_from_live';

    return risk_version_idempotency_execute(
        $request_id,
        $internal_risk_id,
        $action,
        static function () use ($internal_risk_id, $user_id, $reason, $finalize_after): array {
            return risk_version_submit_sync_from_live_impl($internal_risk_id, $user_id, $reason, $finalize_after);
        }
    );
}

/**
 * @return array{success: bool, version_id: int, created_new: bool, version_no: int, message?: string, skipped?: bool}
 */
function risk_version_submit_sync_from_live_impl(int $internal_risk_id, int $user_id = 0, ?string $reason = null, bool $finalize_after = true): array
{
    if ($internal_risk_id <= 0 || !risk_versions_schema_ready()) {
        return ['success' => true, 'version_id' => 0, 'created_new' => false, 'version_no' => 0, 'skipped' => true];
    }

    $active = risk_version_get_active($internal_risk_id);
    if ($active === null) {
        return risk_version_submit_finalize_create($internal_risk_id, $user_id, $finalize_after);
    }

    $changes = risk_version_submit_collect_live_changes($internal_risk_id);

    if ($changes === []) {
        $audit_ctx = risk_version_submit_current_audit_context();
        risk_version_execute_scoring_contract($internal_risk_id, $user_id, $audit_ctx);
        $version_id = (int) $active['id'];
        if ($finalize_after) {
            risk_version_submit_finalize_version_scores($internal_risk_id, $version_id, $user_id);
        }

        return [
            'success' => true,
            'version_id' => $version_id,
            'created_new' => false,
            'version_no' => (int) ($active['version_no'] ?? 1),
        ];
    }

    return risk_version_submit_apply_changes($internal_risk_id, $changes, $user_id, $reason, $finalize_after);
}

// ---------------------------------------------------------------------------
// CE / mitigation orchestration (debounced per-request sync)
// ---------------------------------------------------------------------------

/** @var bool */
$GLOBALS['_risk_version_submit_in_contract'] = false;

/** @var array<int, array<string, mixed>> */
$GLOBALS['_risk_version_submit_sync_queue'] = [];

/** @var array<int, true> */
$GLOBALS['_risk_version_submit_ce_dirty'] = [];

/** @var array<int, true> */
$GLOBALS['_risk_version_submit_ce_flushed'] = [];

/** @var bool */
$GLOBALS['_risk_version_submit_batch_mode'] = false;

/** @var int */
$GLOBALS['_risk_version_submit_batch_depth'] = 0;

/** @var array<string, mixed> */
$GLOBALS['_risk_version_submit_audit_context'] = [];

/** @var string|null */
$GLOBALS['_risk_version_submit_request_id'] = null;

function risk_version_submit_request_id(): string
{
    if (empty($GLOBALS['_risk_version_submit_request_id'])) {
        $GLOBALS['_risk_version_submit_request_id'] = sprintf(
            '%s-%s',
            date('YmdHis'),
            bin2hex(random_bytes(8))
        );
    }

    return (string) $GLOBALS['_risk_version_submit_request_id'];
}

/**
 * @return array<string, mixed>
 */
function risk_version_submit_current_audit_context(): array
{
    return is_array($GLOBALS['_risk_version_submit_audit_context'] ?? null)
        ? $GLOBALS['_risk_version_submit_audit_context']
        : [];
}

function risk_version_submit_set_audit_context(array $ctx): void
{
    $GLOBALS['_risk_version_submit_audit_context'] = $ctx;
}

function risk_version_submit_is_cli_context(): bool
{
    return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
}

function risk_version_submit_requires_explicit_flush(): bool
{
    return risk_version_submit_is_cli_context() || !empty($GLOBALS['_risk_version_submit_batch_mode']);
}

function risk_version_submit_batch_mode_start(): void
{
    $GLOBALS['_risk_version_submit_batch_mode'] = true;
    $GLOBALS['_risk_version_submit_batch_depth'] = (int) ($GLOBALS['_risk_version_submit_batch_depth'] ?? 0) + 1;
}

function risk_version_submit_batch_mode_end(): array
{
    $depth = (int) ($GLOBALS['_risk_version_submit_batch_depth'] ?? 1) - 1;
    if ($depth <= 0) {
        $GLOBALS['_risk_version_submit_batch_mode'] = false;
        $GLOBALS['_risk_version_submit_batch_depth'] = 0;

        return risk_version_submit_flush_or_fail();
    }

    $GLOBALS['_risk_version_submit_batch_depth'] = $depth;

    return [];
}

function risk_version_submit_begin_scoring_contract(): void
{
    $GLOBALS['_risk_version_submit_in_contract'] = true;
}

function risk_version_submit_end_scoring_contract(): void
{
    $GLOBALS['_risk_version_submit_in_contract'] = false;
}

function risk_version_submit_in_scoring_contract(): bool
{
    return !empty($GLOBALS['_risk_version_submit_in_contract']);
}

function risk_version_submit_mark_ce_dirty(int $internal_risk_id): void
{
    if ($internal_risk_id > 0) {
        $GLOBALS['_risk_version_submit_ce_dirty'][$internal_risk_id] = true;
    }
}

function risk_version_submit_note_ce_flushed(int $internal_risk_id): void
{
    if ($internal_risk_id > 0) {
        $GLOBALS['_risk_version_submit_ce_flushed'][$internal_risk_id] = true;
        unset($GLOBALS['_risk_version_submit_ce_dirty'][$internal_risk_id]);
    }
}

function risk_version_submit_has_pending_queue(): bool
{
    return !empty($GLOBALS['_risk_version_submit_sync_queue']);
}

/**
 * Discard pending version sync queue and CE-dirty flags (e.g. after failed mutation).
 */
function risk_version_submit_rollback(): void
{
    $GLOBALS['_risk_version_submit_sync_queue'] = [];
    $GLOBALS['_risk_version_submit_ce_dirty'] = [];
}

function risk_version_submit_register_shutdown_flush(): void
{
    static $registered = false;
    if ($registered) {
        return;
    }
    $registered = true;

    if (risk_version_submit_requires_explicit_flush()) {
        register_shutdown_function(static function (): void {
            risk_version_submit_shutdown_guard_pending_queue();
            risk_version_submit_guard_unflushed_ce_mutations(true);
        });

        return;
    }

    register_shutdown_function(static function (): void {
        risk_version_submit_flush_queued_syncs();
        risk_version_submit_guard_unflushed_ce_mutations(false);
    });
}

function risk_version_submit_shutdown_guard_pending_queue(): void
{
    if (!risk_version_submit_has_pending_queue()) {
        return;
    }

    $count = count($GLOBALS['_risk_version_submit_sync_queue']);
    $message = 'Pending version sync queue not flushed (' . $count . ' risk(s)). Call risk_version_submit_flush_or_fail().';

    if (risk_version_submit_is_cli_context()) {
        throw new RuntimeException($message);
    }

    risk_version_submit_log_critical($message);
}

/**
 * Mandatory flush — throws in CLI when queue or CE-dirty flags remain.
 *
 * @return array<int, array<string, mixed>>
 */
function risk_version_submit_flush_or_fail(): array
{
    $results = risk_version_submit_flush_queued_syncs();

    if (risk_version_submit_has_pending_queue()) {
        throw new RuntimeException('Version sync flush incomplete: queue not empty after flush');
    }

    risk_version_submit_guard_unflushed_ce_mutations(risk_version_submit_is_cli_context());

    return $results;
}

/**
 * Persist scoring hash and detect drift (hash computed in risk_version_scoring_hash.php).
 */
function risk_version_persist_scoring_hash(int $internal_risk_id, int $version_id, ?array $version_row = null, ?string $hash_before = null): string
{
    if ($internal_risk_id <= 0 || $version_id <= 0) {
        return '';
    }

    if ($version_row === null) {
        $version_row = risk_version_get_by_id($version_id) ?? [];
    }

    $stored_before = (string) ($version_row['scoring_hash'] ?? $hash_before ?? '');
    $computed = risk_version_compute_scoring_hash($internal_risk_id, $version_row);

    if ($stored_before !== '' && $stored_before !== $computed) {
        risk_version_audit($internal_risk_id, TREATMENT_AUDIT_SCORING_DRIFT_DETECTED, [
            'risk_version_id' => $version_id,
            'version_no' => (int) ($version_row['version_no'] ?? 0),
            'request_id' => risk_version_submit_request_id(),
            'hash_before' => $stored_before,
            'hash_after' => $computed,
        ]);
        risk_strict_drift(
            'Scoring drift detected for risk ' . $internal_risk_id . ' version ' . $version_id,
            $internal_risk_id
        );
    }

    if (field_exists_in_table('scoring_hash', 'risk_versions')) {
        $db = db_open();
        $stmt = $db->prepare('UPDATE risk_versions SET scoring_hash = :hash WHERE id = :id');
        $stmt->bindValue(':hash', $computed, PDO::PARAM_STR);
        $stmt->bindValue(':id', $version_id, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);
    }

    risk_version_persist_scoring_engine_version($version_id);

    return $computed;
}

function risk_version_submit_finalize_version_scores(int $internal_risk_id, int $version_id, int $user_id = 0, ?string $hash_before = null): void
{
    risk_version_refresh_scores_on_version($internal_risk_id, $version_id);

    $version_row = risk_version_get_by_id($version_id);
    if ($version_row) {
        risk_version_sync_to_risk_tables($internal_risk_id, $version_row);
        risk_version_persist_scoring_hash($internal_risk_id, $version_id, $version_row, $hash_before);
    }

    risk_version_submit_validate_post_flush($internal_risk_id, $version_id);
    risk_version_assert_integrity($internal_risk_id, true);
}

function risk_version_submit_validate_post_flush(int $internal_risk_id, int $version_id): void
{
    if ($internal_risk_id <= 0 || $version_id <= 0 || !risk_versions_schema_ready()) {
        return;
    }

    $version_row = risk_version_get_by_id($version_id);
    if ($version_row === null || !table_exists('risk_scoring')) {
        return;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT current_likelihood, current_impact, target_likelihood, target_impact
         FROM risk_scoring WHERE id = :id LIMIT 1'
    );
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $scoring = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $mismatches = [];
    foreach (['current_likelihood', 'current_impact', 'target_likelihood', 'target_impact'] as $col) {
        $v = $version_row[$col] ?? null;
        $s = $scoring[$col] ?? null;
        if ($v !== null && $s !== null && (int) $v !== (int) $s) {
            $mismatches[$col] = ['version' => (int) $v, 'risk_scoring' => (int) $s];
        }
    }

    if ($mismatches !== []) {
        $msg = 'Post-flush score mismatch for risk ' . $internal_risk_id . ': ' . json_encode($mismatches);
        if (risk_strict_mode()) {
            risk_strict_violation($msg, $internal_risk_id);
        } else {
            risk_version_submit_log_critical($msg);
        }
        $db = db_open();
        $sets = [];
        $params = [':id' => $version_id];
        foreach ($mismatches as $col => $pair) {
            $sets[] = "{$col} = :{$col}";
            $params[":{$col}"] = (int) $pair['risk_scoring'];
        }
        if ($sets !== []) {
            $stmt = $db->prepare('UPDATE risk_versions SET ' . implode(', ', $sets) . ' WHERE id = :id');
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value, PDO::PARAM_INT);
            }
            $stmt->execute();
        }
        db_close($db);
    }

    $expected_mode = risk_version_build_extended_fields($internal_risk_id)['scoring_mode'] ?? '';
    $actual_mode = (string) ($version_row['scoring_mode'] ?? '');
    if ($expected_mode !== '' && $actual_mode !== '' && $expected_mode !== $actual_mode) {
        $msg = 'Post-flush scoring_mode mismatch for risk ' . $internal_risk_id
            . ': version=' . $actual_mode . ' expected=' . $expected_mode;
        risk_strict_violation($msg, $internal_risk_id);
    }

    if (!empty($GLOBALS['_risk_version_submit_ce_dirty'][$internal_risk_id])) {
        $msg = 'Post-flush CE-dirty flag still set for risk ' . $internal_risk_id;
        risk_strict_violation($msg, $internal_risk_id);
    }
}

/** @var array<string, array<int, array<string, mixed>>> */
$GLOBALS['_risk_version_submit_audit_buffer'] = $GLOBALS['_risk_version_submit_audit_buffer'] ?? [];

function risk_version_submit_buffer_audit_event(string $request_id, array $event): void
{
    if ($request_id === '') {
        return;
    }
    if (!isset($GLOBALS['_risk_version_submit_audit_buffer'][$request_id])) {
        $GLOBALS['_risk_version_submit_audit_buffer'][$request_id] = [];
    }
    $GLOBALS['_risk_version_submit_audit_buffer'][$request_id][] = $event;
}

function risk_version_submit_emit_audit_summary(string $request_id, int $internal_risk_id, int $user_id = 0): void
{
    $events = $GLOBALS['_risk_version_submit_audit_buffer'][$request_id] ?? [];
    if (count($events) <= 1) {
        return;
    }

    $types = array_column($events, 'type');
    // Dual audit: raw events already written via risk_version_audit(); summary is additive for UI.
    risk_version_audit($internal_risk_id, TREATMENT_AUDIT_REQUEST_SUMMARY, [
        'request_id' => $request_id,
        'user_id' => $user_id,
        'event_count' => count($events),
        'event_types' => array_values(array_unique($types)),
        'events' => $events,
        'raw_events_preserved' => true,
    ]);
    unset($GLOBALS['_risk_version_submit_audit_buffer'][$request_id]);
}

/**
 * @param array<string, mixed> $meta
 */
function risk_version_submit_queue_sync(
    int $internal_risk_id,
    int $user_id,
    string $reason,
    string $audit_event,
    array $meta = []
): void {
    if ($internal_risk_id <= 0 || !risk_versions_schema_ready()) {
        return;
    }

    if (empty($GLOBALS['_risk_version_submit_batch_mode'])) {
        risk_version_submit_register_shutdown_flush();
    }

    $event_id = risk_version_submit_request_id() . ':' . $audit_event . ':' . $internal_risk_id . ':' . count($GLOBALS['_risk_version_submit_sync_queue'][$internal_risk_id]['audit_events'] ?? []);

    if (!isset($GLOBALS['_risk_version_submit_sync_queue'][$internal_risk_id])) {
        $GLOBALS['_risk_version_submit_sync_queue'][$internal_risk_id] = [
            'user_id' => $user_id,
            'reason' => $reason,
            'audit_events' => [],
        ];
    }

    $entry = &$GLOBALS['_risk_version_submit_sync_queue'][$internal_risk_id];
    $entry['user_id'] = $user_id > 0 ? $user_id : ($entry['user_id'] ?? 0);
    $entry['reason'] = $reason;
    $entry['audit_events'][] = [
        'type' => $audit_event,
        'event_id' => $event_id,
        'meta' => array_merge($meta, [
            'timestamp' => date('Y-m-d H:i:s'),
            'request_id' => risk_version_submit_request_id(),
        ]),
    ];
}

/**
 * Queue version-aware rescoring after CE data changes (debounced per request).
 *
 * @param array<string, mixed> $meta
 * @return array{success: bool, deferred?: bool}
 */
function risk_version_submit_after_ce_change(
    int $internal_risk_id,
    int $user_id = 0,
    ?string $reason = null,
    array $meta = []
): array {
    if ($internal_risk_id <= 0) {
        return ['success' => false];
    }

    risk_version_submit_mark_ce_dirty($internal_risk_id);
    risk_version_submit_queue_sync(
        $internal_risk_id,
        $user_id,
        $reason ?? 'CE updated',
        TREATMENT_AUDIT_CE_UPDATED,
        $meta
    );

    return ['success' => true, 'deferred' => true];
}

/**
 * Queue version-aware rescoring after mitigation/control assignment changes.
 *
 * @param array<string, mixed> $meta
 * @return array{success: bool, deferred?: bool}
 */
function risk_version_submit_after_mitigation_change(
    int $internal_risk_id,
    int $user_id = 0,
    ?string $reason = null,
    array $meta = []
): array {
    if ($internal_risk_id <= 0) {
        return ['success' => false];
    }

    risk_version_submit_mark_ce_dirty($internal_risk_id);
    risk_version_submit_queue_sync(
        $internal_risk_id,
        $user_id,
        $reason ?? 'Mitigation updated',
        TREATMENT_AUDIT_MITIGATION_UPDATED,
        $meta
    );

    return ['success' => true, 'deferred' => true];
}

/**
 * Flush one risk under row lock with optimistic version re-check.
 *
 * @return array{success: bool, version_id: int, created_new: bool, version_no: int, message?: string, skipped?: bool}
 */
function risk_version_submit_sync_one_locked(
    int $internal_risk_id,
    int $user_id,
    string $reason,
    ?array $audit_ctx = null
): array {
    if ($internal_risk_id <= 0 || !risk_versions_schema_ready()) {
        return ['success' => true, 'version_id' => 0, 'created_new' => false, 'version_no' => 0, 'skipped' => true];
    }

    $db = db_open();
    $db->beginTransaction();

    try {
        risk_version_lock_for_write($db, $internal_risk_id);
        $active_before = risk_version_get_active($internal_risk_id, $db, true);
        $version_id_before = (int) ($active_before['id'] ?? 0);
        $version_no_before = (int) ($active_before['version_no'] ?? 0);
        $hash_before = is_array($active_before) ? (string) ($active_before['scoring_hash'] ?? '') : '';

        if (is_array($audit_ctx)) {
            risk_version_submit_set_audit_context($audit_ctx);
        }

        $sync = risk_version_submit_sync_from_live_impl($internal_risk_id, $user_id, $reason, false);

        $active_after = risk_version_get_active($internal_risk_id, $db, true);
        $version_id_after = (int) ($active_after['id'] ?? 0);
        $version_no_after = (int) ($active_after['version_no'] ?? 0);

        if ($sync['success'] && $version_id_after > 0
            && ($version_id_after !== $version_id_before || $version_no_after !== $version_no_before)) {
            $audit_ctx_retry = risk_version_submit_current_audit_context();
            $audit_ctx_retry['concurrency_retry'] = true;
            risk_version_submit_set_audit_context($audit_ctx_retry);
            $sync = risk_version_submit_sync_from_live_impl($internal_risk_id, $user_id, $reason . ' (concurrency retry)', false);
            $active_after = risk_version_get_active($internal_risk_id, $db, true);
            $version_id_after = (int) ($active_after['id'] ?? 0);
        }

        if (!empty($sync['success']) && $version_id_after > 0) {
            risk_version_submit_finalize_version_scores($internal_risk_id, $version_id_after, $user_id, $hash_before !== '' ? $hash_before : null);
        }

        $db->commit();
        db_close($db);

        return $sync;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);

        return [
            'success' => false,
            'version_id' => 0,
            'created_new' => false,
            'version_no' => 0,
            'message' => $e->getMessage(),
        ];
    }
}

/**
 * Flush all queued CE/mitigation syncs (call before API responses that need fresh scores).
 *
 * @return array<int, array<string, mixed>>
 */
function risk_version_submit_flush_queued_syncs(): array
{
    $results = [];
    $queue = $GLOBALS['_risk_version_submit_sync_queue'] ?? [];
    $GLOBALS['_risk_version_submit_sync_queue'] = [];
    $summary_request_ids = [];

    foreach ($queue as $internal_risk_id => $entry) {
        $internal_risk_id = (int) $internal_risk_id;
        $user_id = (int) ($entry['user_id'] ?? 0);
        $reason = (string) ($entry['reason'] ?? 'CE/mitigation sync');

        $scores_before = null;
        if (table_exists('risk_scoring')) {
            $db = db_open();
            $stmt = $db->prepare(
                'SELECT current_likelihood, current_impact, target_likelihood, target_impact, current_risk
                 FROM risk_scoring WHERE id = :id LIMIT 1'
            );
            $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
            $stmt->execute();
            $scores_before = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            db_close($db);
        }

        $trigger_event_id = null;
        foreach ($entry['audit_events'] ?? [] as $audit) {
            if (!empty($audit['event_id'])) {
                $trigger_event_id = (string) $audit['event_id'];
                break;
            }
        }

        $audit_ctx = [
            'trigger_event_id' => $trigger_event_id,
            'request_id' => risk_version_submit_request_id(),
        ];
        risk_version_submit_set_audit_context($audit_ctx);

        $sync = risk_version_submit_sync_one_locked($internal_risk_id, $user_id, $reason, $audit_ctx);

        if (empty($sync['success'])) {
            risk_version_observability_increment('flush_failures');
            risk_version_submit_log_critical(
                'CE/mitigation change did not complete versioned scoring for risk ' . $internal_risk_id
                . ': ' . ($sync['message'] ?? 'unknown error')
            );
            $results[$internal_risk_id] = $sync;

            continue;
        }

        $summary_request_ids[risk_version_submit_request_id()] = $internal_risk_id;

        risk_version_submit_note_ce_flushed($internal_risk_id);

        $version_id = (int) ($sync['version_id'] ?? 0);
        $scores_after = null;
        if (table_exists('risk_scoring')) {
            $db = db_open();
            $stmt = $db->prepare(
                'SELECT current_likelihood, current_impact, target_likelihood, target_impact, current_risk
                 FROM risk_scoring WHERE id = :id LIMIT 1'
            );
            $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
            $stmt->execute();
            $scores_after = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            db_close($db);
        }

        foreach ($entry['audit_events'] ?? [] as $audit) {
            risk_version_audit($internal_risk_id, (string) $audit['type'], array_merge(
                $audit['meta'] ?? [],
                [
                    'event_id' => $audit['event_id'] ?? null,
                    'risk_version_id' => $version_id,
                    'version_no' => (int) ($sync['version_no'] ?? 0),
                    'user_id' => $user_id,
                    'request_id' => risk_version_submit_request_id(),
                    'before' => $scores_before,
                    'after' => $scores_after,
                    'created_new_version' => !empty($sync['created_new']),
                ]
            ));
        }

        $results[$internal_risk_id] = $sync;
    }

    foreach ($summary_request_ids as $request_id => $internal_risk_id) {
        if ($request_id !== '') {
            risk_version_submit_emit_audit_summary($request_id, (int) $internal_risk_id, 0);
        }
    }

    return $results;
}

function risk_version_submit_guard_unflushed_ce_mutations(bool $throw_in_cli = false): void
{
    $dirty = $GLOBALS['_risk_version_submit_ce_dirty'] ?? [];
    $flushed = $GLOBALS['_risk_version_submit_ce_flushed'] ?? [];

    foreach (array_keys($dirty) as $internal_risk_id) {
        if (empty($flushed[$internal_risk_id])) {
            $message = 'CE data mutated for risk ' . (int) $internal_risk_id . ' without versioned scoring sync';
            if ($throw_in_cli && risk_version_submit_is_cli_context()) {
                throw new RuntimeException($message);
            }
            risk_version_submit_log_critical($message);
        }
    }
}

function risk_version_submit_log_critical(string $message): void
{
    if (function_exists('write_log')) {
        write_log(0, 0, $message, 'risk');
    }
    error_log('[CRITICAL] ' . $message);
    if (function_exists('audit_log_treatment_event')) {
        audit_log_treatment_event(0, 'scoring_sync_failed', [
            'reason' => $message,
            'severity' => 'critical',
            'request_id' => risk_version_submit_request_id(),
        ]);
    }
}
