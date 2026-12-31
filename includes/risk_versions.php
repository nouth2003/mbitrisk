<?php


require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Versioned risk lifecycle — immutable snapshots per risk.
 *
 * Each risk maintains N versions; approval applies to a specific version.
 * Editing an approved version creates a new draft version.
 */

require_once realpath(__DIR__ . '/risk_import_mode.php');
require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
require_once realpath(__DIR__ . '/risk_approval_status.php');
require_once realpath(__DIR__ . '/risk_treatment_audit.php');

const RISK_VERSION_APPROVAL_DRAFT = 'DRAFT';
const RISK_VERSION_APPROVAL_APPROVED = 'APPROVED';
const RISK_VERSION_APPROVAL_REQUIRES_REAPPROVAL = 'REQUIRES_REAPPROVAL';

const RISK_VERSION_SOURCE_IMPORT = 'IMPORT';
const RISK_VERSION_SOURCE_USER_EDIT = 'USER_EDIT';
const RISK_VERSION_SOURCE_CONVERSION = 'CONVERSION';

/** @return string[] */
function risk_version_approval_valid_values(): array
{
    return [
        RISK_VERSION_APPROVAL_DRAFT,
        RISK_VERSION_APPROVAL_APPROVED,
        RISK_VERSION_APPROVAL_REQUIRES_REAPPROVAL,
    ];
}

/** @return string[] */
function risk_version_source_valid_values(): array
{
    return [
        RISK_VERSION_SOURCE_IMPORT,
        RISK_VERSION_SOURCE_USER_EDIT,
        RISK_VERSION_SOURCE_CONVERSION,
    ];
}

function risk_versions_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    $ready = function_exists('table_exists')
        && table_exists('risk_versions')
        && function_exists('field_exists_in_table')
        && field_exists_in_table('current_version_id', 'risks');

    return $ready;
}

function risk_version_normalize_approval(?string $status): string
{
    $key = strtoupper(trim((string) $status));
    if (in_array($key, risk_version_approval_valid_values(), true)) {
        return $key;
    }

    if ($key === 'PENDING' || $key === 'PENDING_APPROVAL') {
        return RISK_VERSION_APPROVAL_DRAFT;
    }

    if ($key === 'APPROVED') {
        return RISK_VERSION_APPROVAL_APPROVED;
    }

    return RISK_VERSION_APPROVAL_DRAFT;
}

function risk_version_is_approved(array $version): bool
{
    return risk_version_normalize_approval($version['approval_status'] ?? null) === RISK_VERSION_APPROVAL_APPROVED;
}

function risk_version_is_mutable(array $version): bool
{
    $status = risk_version_normalize_approval($version['approval_status'] ?? null);

    return $status === RISK_VERSION_APPROVAL_DRAFT
        || $status === RISK_VERSION_APPROVAL_REQUIRES_REAPPROVAL;
}

function risk_version_get_by_id(int $version_id, $db = null): ?array
{
    if ($version_id <= 0 || !risk_versions_schema_ready()) {
        return null;
    }

    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    $stmt = $db->prepare('SELECT * FROM risk_versions WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $version_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($own_db) {
        db_close($db);
    }

    return $row ?: null;
}

function risk_version_get_active(int $risk_id, $db = null, bool $for_update = false): ?array
{
    if ($risk_id <= 0 || !risk_versions_schema_ready()) {
        return null;
    }

    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    $lock = $for_update ? ' FOR UPDATE' : '';

    if (field_exists_in_table('current_version_id', 'risks')) {
        $stmt = $db->prepare(
            'SELECT v.* FROM risk_versions v
             INNER JOIN risks r ON r.current_version_id = v.id AND r.id = :risk_id
             LIMIT 1' . $lock
        );
        $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($row) {
            if ($own_db) {
                db_close($db);
            }

            return $row;
        }
    }

    $stmt = $db->prepare(
        'SELECT v.* FROM risk_versions v
         WHERE v.risk_id = :risk_id AND v.is_active = 1
         ORDER BY v.version_no DESC
         LIMIT 1' . $lock
    );
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($own_db) {
        db_close($db);
    }

    return $row ?: null;
}

/**
 * Row-lock risk + active version for concurrent writes.
 */
function risk_version_lock_for_write($db, int $risk_id): void
{
    $stmt = $db->prepare('SELECT id FROM risks WHERE id = :id FOR UPDATE');
    $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();

    $stmt = $db->prepare(
        'SELECT id FROM risk_versions WHERE risk_id = :risk_id AND is_active = 1 FOR UPDATE'
    );
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
}

/**
 * Persist extended scoring / import columns when schema supports them.
 *
 * @param array<string, mixed> $data
 */
function risk_version_apply_extended_fields(int $version_id, array $data, $db): void
{
    if ($version_id <= 0) {
        return;
    }

    $extended = [
        'scoring_mode', 'scoring_source', 'requires_ce_rebuild',
        'initial_likelihood', 'initial_impact', 'residual_likelihood', 'residual_impact',
        'scoring_hash', 'scoring_engine_version',
    ];
    $sets = [];
    $params = [':id' => $version_id];

    foreach ($extended as $col) {
        if (!array_key_exists($col, $data) || !field_exists_in_table($col, 'risk_versions')) {
            continue;
        }
        $sets[] = "{$col} = :{$col}";
        $val = $data[$col];
        if (in_array($col, ['requires_ce_rebuild', 'initial_likelihood', 'initial_impact', 'residual_likelihood', 'residual_impact'], true)) {
            $params[":{$col}"] = $val === null ? null : (int) $val;
        } else {
            $params[":{$col}"] = $val;
        }
    }

    if ($sets === []) {
        return;
    }

    $stmt = $db->prepare('UPDATE risk_versions SET ' . implode(', ', $sets) . ' WHERE id = :id');
    foreach ($params as $key => $value) {
        if ($value === null) {
            $stmt->bindValue($key, null, PDO::PARAM_NULL);
        } elseif (is_int($value)) {
            $stmt->bindValue($key, $value, PDO::PARAM_INT);
        } else {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }
    }
    $stmt->execute();
}

function risk_version_get_latest(int $risk_id, $db = null): ?array
{
    if ($risk_id <= 0 || !risk_versions_schema_ready()) {
        return null;
    }

    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    $stmt = $db->prepare(
        'SELECT v.* FROM risk_versions v
         WHERE v.risk_id = :risk_id AND v.is_latest = 1
         ORDER BY v.version_no DESC
         LIMIT 1'
    );
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($own_db) {
        db_close($db);
    }

    return $row ?: null;
}

/**
 * @return array<int, array<string, mixed>>
 */
function risk_version_list_for_risk(int $risk_id, $db = null): array
{
    if ($risk_id <= 0 || !risk_versions_schema_ready()) {
        return [];
    }

    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    $stmt = $db->prepare(
        'SELECT v.* FROM risk_versions v
         WHERE v.risk_id = :risk_id
         ORDER BY v.version_no DESC'
    );
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    if ($own_db) {
        db_close($db);
    }

    return $rows;
}

function risk_version_edit_will_create_new(int $risk_id): bool
{
    if (!risk_versions_schema_ready()) {
        return false;
    }

    $active = risk_version_get_active($risk_id);

    return $active !== null && risk_version_is_approved($active);
}

function risk_version_next_number($db, int $risk_id): int
{
    $stmt = $db->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM risk_versions WHERE risk_id = :risk_id');
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();

    return max(1, (int) $stmt->fetchColumn());
}

/**
 * Build a version snapshot from current risk + scoring + mitigation state.
 *
 * @return array<string, mixed>
 */
function risk_version_snapshot_from_risk(int $risk_id, $db = null): array
{
    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    $stmt = $db->prepare('SELECT * FROM risks WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $risk = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $scoring = [];
    $stmt = $db->prepare('SELECT * FROM risk_scoring WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $scoring = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $treatment_strategy = 'mitigate';
    if (function_exists('risk_treatment_get_strategy')) {
        if (!defined('RISK_TREATMENT_MITIGATE')) {
            require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
        }
        $treatment_strategy = risk_treatment_get_strategy($risk_id);
    } elseif (table_exists('mitigations')) {
        $stmt = $db->prepare('SELECT treatment_strategy FROM mitigations WHERE risk_id = :risk_id LIMIT 1');
        $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $mit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!empty($mit['treatment_strategy'])) {
            $treatment_strategy = (string) $mit['treatment_strategy'];
        }
    }

    if (!function_exists('risk_normalize_mode_value')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }

    $approval_status = RISK_VERSION_APPROVAL_DRAFT;
    if (!empty($risk['approval_status']) && function_exists('risk_approval_is_approved')) {
        if (!function_exists('risk_approval_is_approved')) {
            require_once realpath(__DIR__ . '/risk_approval.php');
        }
        $approval_status = risk_approval_is_approved($risk['approval_status'])
            ? RISK_VERSION_APPROVAL_APPROVED
            : RISK_VERSION_APPROVAL_DRAFT;
    }

    if ($own_db) {
        db_close($db);
    }

    return [
        'description' => (string) ($risk['subject'] ?? ''),
        'current_likelihood' => isset($scoring['current_likelihood']) ? (int) $scoring['current_likelihood'] : null,
        'current_impact' => isset($scoring['current_impact']) ? (int) $scoring['current_impact'] : null,
        'target_likelihood' => isset($scoring['target_likelihood']) ? (int) $scoring['target_likelihood'] : null,
        'target_impact' => isset($scoring['target_impact']) ? (int) $scoring['target_impact'] : null,
        'initial_likelihood' => isset($scoring['CLASSIC_likelihood']) ? (int) $scoring['CLASSIC_likelihood'] : null,
        'initial_impact' => isset($scoring['CLASSIC_impact']) ? (int) $scoring['CLASSIC_impact'] : null,
        'residual_likelihood' => isset($scoring['current_likelihood']) ? (int) $scoring['current_likelihood'] : null,
        'residual_impact' => isset($scoring['current_impact']) ? (int) $scoring['current_impact'] : null,
        'treatment_strategy' => $treatment_strategy,
        'risk_mode' => risk_normalize_mode_value($risk['risk_mode'] ?? RISK_MODE_CONTROL_BASED),
        'calculation_method' => function_exists('risk_normalize_calculation_method_value')
            ? risk_normalize_calculation_method_value($risk['calculation_method'] ?? RISK_CALC_METHOD_CE_BASED)
            : RISK_CALC_METHOD_CE_BASED,
        'approval_status' => $approval_status,
        'approved_by' => isset($risk['approved_by']) ? (int) $risk['approved_by'] : null,
        'approved_at' => $risk['approved_at'] ?? null,
        'requires_ce_rebuild' => 0,
    ];
}

/**
 * Scoring / mode context from the active version (falls back to live tables).
 *
 * @return array<string, mixed>
 */
function risk_version_get_scoring_context(int $risk_id): array
{
    $version = risk_version_get_active($risk_id);
    if ($version === null) {
        $snapshot = risk_version_snapshot_from_risk($risk_id);
        if (!function_exists('risk_version_derive_scoring_meta')) {
            require_once realpath(__DIR__ . '/risk_version_scoring.php');
        }
        $meta = risk_version_derive_scoring_meta($risk_id, $snapshot);

        return array_merge($snapshot, [
            'risk_version_id' => 0,
            'version_no' => 0,
            'scoring_mode' => $meta['scoring_mode'],
            'scoring_source' => $meta['scoring_source'],
        ]);
    }

    if (!function_exists('risk_version_derive_scoring_meta')) {
        require_once realpath(__DIR__ . '/risk_version_scoring.php');
    }
    $meta = risk_version_derive_scoring_meta($risk_id, $version);

    return [
        'risk_version_id' => (int) $version['id'],
        'version_no' => (int) $version['version_no'],
        'description' => (string) ($version['description'] ?? ''),
        'current_likelihood' => $version['current_likelihood'] !== null ? (int) $version['current_likelihood'] : null,
        'current_impact' => $version['current_impact'] !== null ? (int) $version['current_impact'] : null,
        'target_likelihood' => $version['target_likelihood'] !== null ? (int) $version['target_likelihood'] : null,
        'target_impact' => $version['target_impact'] !== null ? (int) $version['target_impact'] : null,
        'initial_likelihood' => isset($version['initial_likelihood']) && $version['initial_likelihood'] !== null
            ? (int) $version['initial_likelihood'] : null,
        'initial_impact' => isset($version['initial_impact']) && $version['initial_impact'] !== null
            ? (int) $version['initial_impact'] : null,
        'residual_likelihood' => isset($version['residual_likelihood']) && $version['residual_likelihood'] !== null
            ? (int) $version['residual_likelihood'] : null,
        'residual_impact' => isset($version['residual_impact']) && $version['residual_impact'] !== null
            ? (int) $version['residual_impact'] : null,
        'treatment_strategy' => (string) ($version['treatment_strategy'] ?? RISK_TREATMENT_MITIGATE),
        'risk_mode' => (string) ($version['risk_mode'] ?? RISK_MODE_CONTROL_BASED),
        'calculation_method' => (string) ($version['calculation_method'] ?? RISK_CALC_METHOD_CE_BASED),
        'scoring_mode' => (string) ($version['scoring_mode'] ?? $meta['scoring_mode']),
        'scoring_source' => (string) ($version['scoring_source'] ?? $meta['scoring_source']),
        'requires_ce_rebuild' => (int) ($version['requires_ce_rebuild'] ?? 0),
        'approval_status' => risk_version_normalize_approval($version['approval_status'] ?? null),
        'source' => (string) ($version['source'] ?? RISK_VERSION_SOURCE_USER_EDIT),
    ];
}

/**
 * Push active version fields back to risks / risk_scoring for backward compatibility.
 */
function risk_version_sync_to_risk_tables(int $risk_id, array $version, $db = null): void
{
    if ($risk_id <= 0) {
        return;
    }

    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    $sets = ['subject = :description'];
    $params = [
        ':description' => $version['description'] ?? '',
        ':id' => $risk_id,
    ];

    if (field_exists_in_table('risk_mode', 'risks')) {
        $sets[] = 'risk_mode = :risk_mode';
        $params[':risk_mode'] = $version['risk_mode'] ?? RISK_MODE_CONTROL_BASED;
    }
    if (field_exists_in_table('calculation_method', 'risks')) {
        $sets[] = 'calculation_method = :calculation_method';
        $params[':calculation_method'] = $version['calculation_method'] ?? RISK_CALC_METHOD_CE_BASED;
    }
    if (field_exists_in_table('approval_status', 'risks')) {
        $version_approval = risk_version_normalize_approval($version['approval_status'] ?? null);
        if ($version_approval === RISK_VERSION_APPROVAL_APPROVED) {
            $risk_approval = RISK_APPROVAL_STATUS_APPROVED;
        } elseif ($version_approval === RISK_VERSION_APPROVAL_REQUIRES_REAPPROVAL) {
            $risk_approval = RISK_APPROVAL_STATUS_DRAFT;
        } else {
            // Version DRAFT tracks content snapshot, not workflow state — keep pending approval.
            $stmt_cur = $db->prepare('SELECT approval_status FROM risks WHERE id = :id LIMIT 1');
            $stmt_cur->bindValue(':id', $risk_id, PDO::PARAM_INT);
            $stmt_cur->execute();
            $current = risk_normalize_approval_status((string) $stmt_cur->fetchColumn());
            $risk_approval = $current === RISK_APPROVAL_STATUS_PENDING_APPROVAL
                ? RISK_APPROVAL_STATUS_PENDING_APPROVAL
                : RISK_APPROVAL_STATUS_DRAFT;
        }
        $sets[] = 'approval_status = :approval_status';
        $params[':approval_status'] = $risk_approval;
    }
    if (field_exists_in_table('approved_by', 'risks') && !empty($version['approved_by'])) {
        $sets[] = 'approved_by = :approved_by';
        $params[':approved_by'] = (int) $version['approved_by'];
    }
    if (field_exists_in_table('approved_at', 'risks') && !empty($version['approved_at'])) {
        $sets[] = 'approved_at = :approved_at';
        $params[':approved_at'] = $version['approved_at'];
    }

    $stmt = $db->prepare('UPDATE risks SET ' . implode(', ', $sets) . ' WHERE id = :id');
    foreach ($params as $key => $value) {
        $type = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
        $stmt->bindValue($key, $value, $type);
    }
    $stmt->execute();

    if (table_exists('risk_scoring')) {
        $score_sets = [];
        $score_params = [':id' => $risk_id];
        foreach (['current_likelihood', 'current_impact', 'target_likelihood', 'target_impact'] as $col) {
            if (field_exists_in_table($col, 'risk_scoring') && array_key_exists($col, $version) && $version[$col] !== null) {
                $score_sets[] = "{$col} = :{$col}";
                $score_params[":{$col}"] = (int) $version[$col];
            }
        }
        if ($score_sets !== []) {
            $stmt = $db->prepare('UPDATE risk_scoring SET ' . implode(', ', $score_sets) . ' WHERE id = :id');
            foreach ($score_params as $key => $value) {
                $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $stmt->execute();
        }
    }

    if (table_exists('mitigations') && field_exists_in_table('treatment_strategy', 'mitigations') && !empty($version['treatment_strategy'])) {
        $stmt = $db->prepare('UPDATE mitigations SET treatment_strategy = :strategy WHERE risk_id = :risk_id');
        $stmt->bindValue(':strategy', (string) $version['treatment_strategy'], PDO::PARAM_STR);
        $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->execute();
    }

    if ($own_db) {
        db_close($db);
    }
}

/**
 * @param array<string, mixed> $meta
 */
function risk_version_audit(int $risk_id, string $event_type, array $meta = []): void
{
    $payload = array_merge([
        'risk_id' => $risk_id,
        'version_no' => $meta['version_no'] ?? null,
        'risk_version_id' => $meta['risk_version_id'] ?? null,
    ], $meta);

    if (function_exists('audit_log_treatment_event')) {
        if (!defined('RISK_TREATMENT_MITIGATE')) {
            require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
        }
        require_once realpath(__DIR__ . '/risk_treatment_audit.php');
        audit_log_treatment_event($risk_id, $event_type, [
            'reason' => $event_type,
            'new' => $payload,
            'change_diff' => isset($meta['change_diff']) ? json_encode($meta['change_diff']) : null,
        ]);
    }

    if (function_exists('write_log') && !empty($meta['user_id'])) {
        $display_id = risk_get_display_id((int) $risk_id);
        $msg = 'Risk version event: ' . $event_type;
        if (!empty($meta['version_no'])) {
            $msg .= ' (v' . (int) $meta['version_no'] . ')';
        }
        write_log($display_id, (int) $meta['user_id'], $msg, 'risk');
    }

    if (function_exists('risk_version_submit_buffer_audit_event')) {
        $request_id = (string) ($meta['request_id'] ?? '');
        if ($request_id !== '' && $event_type !== 'request_summary') {
            risk_version_submit_buffer_audit_event($request_id, [
                'type' => $event_type,
                'risk_id' => $risk_id,
                'meta' => $meta,
            ]);
        }
    }
}

/**
 * Create the initial version for a newly created risk.
 */
function risk_version_create_initial(
    int $risk_id,
    int $user_id = 0,
    string $source = RISK_VERSION_SOURCE_USER_EDIT,
    ?array $overrides = null,
    $db = null
): int {
    if ($risk_id <= 0 || !risk_versions_schema_ready()) {
        return 0;
    }

    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    $snapshot = risk_version_snapshot_from_risk($risk_id, $db);
    if (is_array($overrides)) {
        $snapshot = array_merge($snapshot, $overrides);
    }

    $now = date('Y-m-d H:i:s');
    $stmt = $db->prepare(
        'INSERT INTO risk_versions (
            risk_id, version_no, is_active, is_latest,
            description, current_likelihood, current_impact, target_likelihood, target_impact,
            treatment_strategy, risk_mode, calculation_method,
            approval_status, approved_by, approved_at,
            created_by, created_at, change_reason, source
        ) VALUES (
            :risk_id, 1, 1, 1,
            :description, :current_likelihood, :current_impact, :target_likelihood, :target_impact,
            :treatment_strategy, :risk_mode, :calculation_method,
            :approval_status, :approved_by, :approved_at,
            :created_by, :created_at, :change_reason, :source
        )'
    );

    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':description', $snapshot['description'], PDO::PARAM_STR);
    $stmt->bindValue(':current_likelihood', $snapshot['current_likelihood'], $snapshot['current_likelihood'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->bindValue(':current_impact', $snapshot['current_impact'], $snapshot['current_impact'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->bindValue(':target_likelihood', $snapshot['target_likelihood'], $snapshot['target_likelihood'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->bindValue(':target_impact', $snapshot['target_impact'], $snapshot['target_impact'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->bindValue(':treatment_strategy', $snapshot['treatment_strategy'], PDO::PARAM_STR);
    $stmt->bindValue(':risk_mode', $snapshot['risk_mode'], PDO::PARAM_STR);
    $stmt->bindValue(':calculation_method', $snapshot['calculation_method'], PDO::PARAM_STR);
    $stmt->bindValue(':approval_status', $snapshot['approval_status'], PDO::PARAM_STR);
    $stmt->bindValue(':approved_by', $snapshot['approved_by'], $snapshot['approved_by'] ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->bindValue(':approved_at', $snapshot['approved_at'], $snapshot['approved_at'] ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $stmt->bindValue(':created_by', $user_id > 0 ? $user_id : null, $user_id > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->bindValue(':created_at', $now, PDO::PARAM_STR);
    $stmt->bindValue(':change_reason', 'Initial version', PDO::PARAM_STR);
    $stmt->bindValue(':source', $source, PDO::PARAM_STR);
    $stmt->execute();

    $version_id = (int) $db->lastInsertId();
    risk_version_apply_extended_fields($version_id, $snapshot, $db);

    if (field_exists_in_table('current_version_id', 'risks')) {
        $stmt = $db->prepare('UPDATE risks SET current_version_id = :vid WHERE id = :id');
        $stmt->bindValue(':vid', $version_id, PDO::PARAM_INT);
        $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
        $stmt->execute();
    }

    risk_version_audit($risk_id, TREATMENT_AUDIT_RISK_VERSION_CREATED, [
        'risk_version_id' => $version_id,
        'version_no' => 1,
        'source' => $source,
        'user_id' => $user_id,
    ]);

    if ($own_db) {
        db_close($db);
    }

    return $version_id;
}

/**
 * Create or update a version from the current active version + changes.
 *
 * @param array<string, mixed> $changes
 * @return array{success: bool, version_id: int, created_new: bool, version_no: int, message?: string}
 */
function risk_version_create_from_existing(
    int $risk_id,
    array $changes,
    int $user_id = 0,
    ?string $reason = null,
    string $source = RISK_VERSION_SOURCE_USER_EDIT,
    bool $force_new_version = false
): array {
    if ($risk_id <= 0 || !risk_versions_schema_ready()) {
        return ['success' => false, 'version_id' => 0, 'created_new' => false, 'version_no' => 0, 'message' => 'Versioning not available'];
    }

    $allowed_keys = [
        'description', 'current_likelihood', 'current_impact', 'target_likelihood', 'target_impact',
        'initial_likelihood', 'initial_impact', 'residual_likelihood', 'residual_impact',
        'treatment_strategy', 'risk_mode', 'calculation_method', 'approval_status',
        'scoring_mode', 'scoring_source', 'requires_ce_rebuild',
    ];
    $changes = array_intersect_key($changes, array_flip($allowed_keys));

    $db = db_open();
    $db->beginTransaction();

    $own_db = true;

    try {
        risk_version_lock_for_write($db, $risk_id);
        $active = risk_version_get_active($risk_id, $db, true);
        if ($active === null) {
            $version_id = risk_version_create_initial($risk_id, $user_id, $source, $changes, $db);
            $db->commit();
            if ($own_db) {
                db_close($db);
            }

            return ['success' => $version_id > 0, 'version_id' => $version_id, 'created_new' => true, 'version_no' => 1];
        }

        // Do not inherit a stale description (subject) from the previous version when the
        // caller (e.g. import / LI→CE conversion) does not supply one — the live
        // risks.subject is authoritative. This prevents subject scrambling on re-import.
        if (!array_key_exists('description', $changes)) {
            $stmt = $db->prepare('SELECT subject FROM risks WHERE id = :id LIMIT 1');
            $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
            $stmt->execute();
            $live_subject = $stmt->fetchColumn();
            if ($live_subject !== false) {
                $changes['description'] = (string) $live_subject;
            }
        }

        $merged = array_merge($active, $changes);
        $create_new = $force_new_version || risk_version_is_approved($active);

        if ($create_new) {
            $stmt = $db->prepare(
                'SELECT v.* FROM risk_versions v
                 WHERE v.risk_id = :risk_id AND v.is_latest = 1
                 LIMIT 1 FOR UPDATE'
            );
            $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
            $stmt->execute();
            $latest = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

            if ($latest !== null
                && (int) $latest['version_no'] > (int) $active['version_no']
                && risk_version_is_mutable($latest)
                && !risk_version_is_approved($latest)) {
                $active = $latest;
                $merged = array_merge($active, $changes);
                $create_new = false;
            }
        }

        if ($create_new) {
            $old_version_id = (int) $active['id'];
            $old_version_no = (int) $active['version_no'];
            $new_version_no = risk_version_next_number($db, $risk_id);

            $stmt = $db->prepare('UPDATE risk_versions SET is_active = 0, is_latest = 0 WHERE risk_id = :risk_id');
            $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
            $stmt->execute();

            $now = date('Y-m-d H:i:s');
            $approval_status = $force_new_version && isset($changes['approval_status'])
                ? risk_version_normalize_approval((string) $changes['approval_status'])
                : RISK_VERSION_APPROVAL_DRAFT;

            $stmt = $db->prepare(
                'INSERT INTO risk_versions (
                    risk_id, version_no, is_active, is_latest,
                    description, current_likelihood, current_impact, target_likelihood, target_impact,
                    treatment_strategy, risk_mode, calculation_method,
                    approval_status, approved_by, approved_at,
                    created_by, created_at, change_reason, source
                ) VALUES (
                    :risk_id, :version_no, 1, 1,
                    :description, :current_likelihood, :current_impact, :target_likelihood, :target_impact,
                    :treatment_strategy, :risk_mode, :calculation_method,
                    :approval_status, NULL, NULL,
                    :created_by, :created_at, :change_reason, :source
                )'
            );

            $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
            $stmt->bindValue(':version_no', $new_version_no, PDO::PARAM_INT);
            $stmt->bindValue(':description', (string) ($merged['description'] ?? ''), PDO::PARAM_STR);
            $stmt->bindValue(':current_likelihood', $merged['current_likelihood'], $merged['current_likelihood'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $stmt->bindValue(':current_impact', $merged['current_impact'], $merged['current_impact'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $stmt->bindValue(':target_likelihood', $merged['target_likelihood'], $merged['target_likelihood'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $stmt->bindValue(':target_impact', $merged['target_impact'], $merged['target_impact'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $stmt->bindValue(':treatment_strategy', (string) ($merged['treatment_strategy'] ?? RISK_TREATMENT_MITIGATE), PDO::PARAM_STR);
            $stmt->bindValue(':risk_mode', (string) ($merged['risk_mode'] ?? RISK_MODE_CONTROL_BASED), PDO::PARAM_STR);
            $stmt->bindValue(':calculation_method', (string) ($merged['calculation_method'] ?? RISK_CALC_METHOD_CE_BASED), PDO::PARAM_STR);
            $stmt->bindValue(':approval_status', $approval_status, PDO::PARAM_STR);
            $stmt->bindValue(':created_by', $user_id > 0 ? $user_id : null, $user_id > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $stmt->bindValue(':created_at', $now, PDO::PARAM_STR);
            $stmt->bindValue(':change_reason', $reason ?? 'New version from approved snapshot', PDO::PARAM_STR);
            $stmt->bindValue(':source', $source, PDO::PARAM_STR);
            $stmt->execute();

            $version_id = (int) $db->lastInsertId();
            risk_version_apply_extended_fields($version_id, $merged, $db);
            $version_row = risk_version_get_by_id($version_id, $db);

            if (field_exists_in_table('current_version_id', 'risks')) {
                $stmt = $db->prepare('UPDATE risks SET current_version_id = :vid WHERE id = :id');
                $stmt->bindValue(':vid', $version_id, PDO::PARAM_INT);
                $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
                $stmt->execute();
            }

            risk_version_sync_to_risk_tables($risk_id, $version_row ?: $merged, $db);

            $diff = [];
            foreach ($allowed_keys as $key) {
                if (isset($changes[$key]) && ($active[$key] ?? null) != $changes[$key]) {
                    $diff[$key] = ['old' => $active[$key] ?? null, 'new' => $changes[$key]];
                }
            }

            if (isset($diff['scoring_mode'])) {
                risk_version_audit($risk_id, TREATMENT_AUDIT_SCORING_MODE_CHANGED, [
                    'user_id' => $user_id,
                    'old_mode' => $diff['scoring_mode']['old'],
                    'new_mode' => $diff['scoring_mode']['new'],
                    'risk_version_id' => $version_id,
                ]);
            }

            risk_version_audit($risk_id, TREATMENT_AUDIT_RISK_VERSION_SUPERSEDED, [
                'risk_version_id' => $old_version_id,
                'version_no' => $old_version_no,
                'superseded_by' => $version_id,
                'user_id' => $user_id,
            ]);
            risk_version_audit($risk_id, TREATMENT_AUDIT_RISK_VERSION_CREATED, [
                'risk_version_id' => $version_id,
                'version_no' => $new_version_no,
                'source' => $source,
                'change_diff' => $diff,
                'user_id' => $user_id,
            ]);

            $db->commit();
            db_close($db);

            return [
                'success' => true,
                'version_id' => $version_id,
                'created_new' => true,
                'version_no' => $new_version_no,
            ];
        }

        // Mutable draft — update in place.
        $sets = [];
        $params = [':id' => (int) $active['id']];
        foreach ($changes as $key => $value) {
            $sets[] = "{$key} = :{$key}";
            if (in_array($key, ['current_likelihood', 'current_impact', 'target_likelihood', 'target_impact'], true)) {
                $params[":{$key}"] = $value === null ? null : (int) $value;
            } else {
                $params[":{$key}"] = $value;
            }
        }
        if ($reason !== null) {
            $sets[] = 'change_reason = :change_reason';
            $params[':change_reason'] = $reason;
        }
        $sets[] = 'source = :source';
        $params[':source'] = $source;

        if ($sets !== []) {
            $stmt = $db->prepare('UPDATE risk_versions SET ' . implode(', ', $sets) . ' WHERE id = :id');
            foreach ($params as $key => $value) {
                if ($value === null) {
                    $stmt->bindValue($key, null, PDO::PARAM_NULL);
                } elseif (is_int($value)) {
                    $stmt->bindValue($key, $value, PDO::PARAM_INT);
                } else {
                    $stmt->bindValue($key, $value, PDO::PARAM_STR);
                }
            }
            $stmt->execute();
        }

        $version_id = (int) $active['id'];
        risk_version_apply_extended_fields($version_id, $changes, $db);
        $version_row = risk_version_get_by_id($version_id, $db);
        risk_version_sync_to_risk_tables($risk_id, $version_row ?: $merged, $db);

        if (isset($changes['scoring_mode']) && ($active['scoring_mode'] ?? null) != $changes['scoring_mode']) {
            risk_version_audit($risk_id, TREATMENT_AUDIT_SCORING_MODE_CHANGED, [
                'user_id' => $user_id,
                'old_mode' => $active['scoring_mode'] ?? null,
                'new_mode' => $changes['scoring_mode'],
                'risk_version_id' => $version_id,
            ]);
        }

        $db->commit();
        db_close($db);

        return [
            'success' => true,
            'version_id' => $version_id,
            'created_new' => false,
            'version_no' => (int) ($active['version_no'] ?? 1),
        ];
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
 * Approve a specific risk version (only the latest version may be approved).
 *
 * @return array{success: bool, message?: string}
 */
function approve_risk_version(int $risk_version_id, int $user_id): array
{
    if ($risk_version_id <= 0 || !risk_versions_schema_ready()) {
        return ['success' => false, 'message' => 'Versioning not available'];
    }

    $db = db_open();
    $db->beginTransaction();

    try {
        $stmt = $db->prepare('SELECT * FROM risk_versions WHERE id = :id FOR UPDATE');
        $stmt->bindValue(':id', $risk_version_id, PDO::PARAM_INT);
        $stmt->execute();
        $version = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($version === null) {
            $db->rollBack();
            db_close($db);

            return ['success' => false, 'message' => 'Version not found'];
        }

        if (empty($version['is_latest'])) {
            $db->rollBack();
            db_close($db);

            return ['success' => false, 'message' => 'Only the latest version can be approved'];
        }

        if (risk_version_is_approved($version)) {
            $db->commit();
            db_close($db);

            return ['success' => true, 'message' => 'Version already approved'];
        }

        $risk_id = (int) $version['risk_id'];
        risk_version_lock_for_write($db, $risk_id);

        $now = date('Y-m-d H:i:s');
        $approved = RISK_VERSION_APPROVAL_APPROVED;
        $stmt = $db->prepare(
            'UPDATE risk_versions
             SET approval_status = :status, approved_by = :approved_by, approved_at = :approved_at
             WHERE id = :id AND is_latest = 1'
        );
        $stmt->bindValue(':status', $approved, PDO::PARAM_STR);
        $stmt->bindValue(':approved_by', $user_id, PDO::PARAM_INT);
        $stmt->bindValue(':approved_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':id', $risk_version_id, PDO::PARAM_INT);
        $stmt->execute();

        if ($stmt->rowCount() === 0) {
            $db->rollBack();
            db_close($db);

            return ['success' => false, 'message' => 'Version is not the latest'];
        }

        $version['approval_status'] = $approved;
        $version['approved_by'] = $user_id;
        $version['approved_at'] = $now;
        risk_version_sync_to_risk_tables($risk_id, $version, $db);

        risk_version_audit($risk_id, TREATMENT_AUDIT_RISK_VERSION_APPROVED, [
            'risk_version_id' => $risk_version_id,
            'version_no' => (int) $version['version_no'],
            'user_id' => $user_id,
        ]);

        $db->commit();
        db_close($db);

        return ['success' => true];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);

        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Migrate all existing risks to version v1.
 *
 * @return array{migrated: int, skipped: int, errors: int}
 */
function migrate_risks_to_versioned_model($db = null): array
{
    $stats = ['migrated' => 0, 'skipped' => 0, 'errors' => 0];

    if (!risk_versions_schema_ready()) {
        return $stats;
    }

    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    $stmt = $db->query('SELECT id FROM risks ORDER BY id ASC');
    $risk_ids = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

    foreach ($risk_ids as $risk_id) {
        $risk_id = (int) $risk_id;
        if ($risk_id <= 0) {
            continue;
        }

        $check = $db->prepare('SELECT COUNT(*) FROM risk_versions WHERE risk_id = :risk_id');
        $check->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $check->execute();
        if ((int) $check->fetchColumn() > 0) {
            $stats['skipped']++;
            continue;
        }

        try {
            $version_id = risk_version_create_initial($risk_id, 0, RISK_VERSION_SOURCE_USER_EDIT);
            if ($version_id > 0) {
                $stats['migrated']++;
            } else {
                $stats['errors']++;
            }
        } catch (Throwable $e) {
            $stats['errors']++;
            error_log('migrate_risks_to_versioned_model risk_id=' . $risk_id . ': ' . $e->getMessage());
        }
    }

    if ($own_db) {
        db_close($db);
    }

    return $stats;
}

/**
 * Resolve current version id for a risk (0 when unavailable).
 */
function risk_version_current_id(int $risk_id): int
{
    if ($risk_id <= 0 || !risk_versions_schema_ready()) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT current_version_id FROM risks WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $id = (int) ($stmt->fetchColumn() ?: 0);
    db_close($db);

    if ($id > 0) {
        return $id;
    }

    $active = risk_version_get_active($risk_id);

    return $active ? (int) $active['id'] : 0;
}
