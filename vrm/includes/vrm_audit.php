<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../../includes/config.php'));

/** Assignment workflow audit action types (visible in vrm/audit_log.php). */
const VRM_AUDIT_ACTION_TEAM_LEADER_ASSIGNED = 'VRM_TEAM_LEADER_ASSIGNED';
const VRM_AUDIT_ACTION_REVIEWER_ASSIGNED = 'VRM_REVIEWER_ASSIGNED';
const VRM_AUDIT_ACTION_REVIEW_STARTED = 'VRM_REVIEW_STARTED';
const VRM_AUDIT_ACTION_REVIEW_COMPLETED = 'VRM_REVIEW_COMPLETED';
/** Phase 11.4 — Reviewer submitted review → pending Team Leader approval. */
const VRM_AUDIT_ACTION_REVIEW_SUBMITTED = 'VRM_REVIEW_SUBMITTED';
const VRM_AUDIT_ACTION_REVIEW_RETURNED = 'VRM_REVIEW_RETURNED';
/** Phase 11.5 — Team Leader final approval. */
const VRM_AUDIT_ACTION_FINAL_APPROVED = 'VRM_FINAL_APPROVED';
/** Spec alias — Team Leader approved (emitted with FINAL_APPROVED). */
const VRM_AUDIT_ACTION_TEAM_LEADER_APPROVED = 'VRM_TEAM_LEADER_APPROVED';
/** Spec alias — assessment finalized after TL approve. */
const VRM_AUDIT_ACTION_ASSESSMENT_FINALIZED = 'VRM_ASSESSMENT_FINALIZED';
/** Re-open FINAL_APPROVED → REVIEW_IN_PROGRESS. */
const VRM_AUDIT_ACTION_ASSESSMENT_REOPENED = 'VRM_ASSESSMENT_REOPENED';
const VRM_AUDIT_ACTION_SENT_FOR_APPROVAL = 'VRM_SENT_FOR_APPROVAL';
/** Phase 11.3 — Owner sent assessment to Team Leader (no approval steps yet). */
const VRM_AUDIT_ACTION_SENT_TO_TEAM_LEADER = 'VRM_SENT_TO_TEAM_LEADER';
const VRM_AUDIT_ACTION_ASSESSMENT_VERSION_CREATED = 'VRM_ASSESSMENT_VERSION_CREATED';
const VRM_AUDIT_ACTION_VERSION_INTEGRITY_FAILURE = 'VRM_VERSION_INTEGRITY_FAILURE';
const VRM_AUDIT_ACTION_RISK_ITEM_CHANGED = 'VRM_RISK_ITEM_CHANGED';
const VRM_AUDIT_ACTION_TEAM_LEADER_REASSIGNED = 'VRM_TEAM_LEADER_REASSIGNED';
const VRM_AUDIT_ACTION_REVIEWER_REASSIGNED = 'VRM_REVIEWER_REASSIGNED';
const VRM_AUDIT_ACTION_REASSIGN_DENIED = 'VRM_ASSIGNMENT_REASSIGN_DENIED';
/** Phase 11.2 — Owner/non-TL attempted to assign a reviewer. */
const VRM_AUDIT_ACTION_ASSIGN_REVIEWER_DENIED = 'VRM_ASSIGN_REVIEWER_DENIED';
/** Generic VRM security denial (Phase 11+). */
const VRM_AUDIT_ACTION_SECURITY_DENIED = 'VRM_SECURITY_DENIED';

/**
 * @return list<string>
 */
function vrm_assignment_audit_action_types(): array
{
    return [
        VRM_AUDIT_ACTION_TEAM_LEADER_ASSIGNED,
        VRM_AUDIT_ACTION_REVIEWER_ASSIGNED,
        VRM_AUDIT_ACTION_TEAM_LEADER_REASSIGNED,
        VRM_AUDIT_ACTION_REVIEWER_REASSIGNED,
        VRM_AUDIT_ACTION_REASSIGN_DENIED,
        VRM_AUDIT_ACTION_ASSIGN_REVIEWER_DENIED,
        VRM_AUDIT_ACTION_SECURITY_DENIED,
        VRM_AUDIT_ACTION_REVIEW_STARTED,
        VRM_AUDIT_ACTION_REVIEW_COMPLETED,
        VRM_AUDIT_ACTION_REVIEW_SUBMITTED,
        VRM_AUDIT_ACTION_REVIEW_RETURNED,
        VRM_AUDIT_ACTION_FINAL_APPROVED,
        VRM_AUDIT_ACTION_TEAM_LEADER_APPROVED,
        VRM_AUDIT_ACTION_ASSESSMENT_FINALIZED,
        VRM_AUDIT_ACTION_ASSESSMENT_REOPENED,
        VRM_AUDIT_ACTION_SENT_FOR_APPROVAL,
        VRM_AUDIT_ACTION_SENT_TO_TEAM_LEADER,
        VRM_AUDIT_ACTION_ASSESSMENT_VERSION_CREATED,
        VRM_AUDIT_ACTION_VERSION_INTEGRITY_FAILURE,
        VRM_AUDIT_ACTION_RISK_ITEM_CHANGED,
    ];
}

/**
 * Phase 11.7 — Persist a security denial to audit_logs (deduped per request).
 *
 * @param array<string, mixed> $extra
 */
function vrm_audit_security_denied(
    int $actor_id,
    string $action,
    int $entity_id = 0,
    array $extra = []
): void {
    static $written = [];

    $action = trim($action);
    if ($action === '') {
        $action = 'unknown';
    }
    $key = $actor_id . '|' . $action . '|' . $entity_id . '|' . (string) ($extra['reason'] ?? '');
    if (isset($written[$key])) {
        return;
    }
    $written[$key] = true;

    log_audit_event(
        $actor_id > 0 ? $actor_id : 0,
        VRM_AUDIT_ACTION_SECURITY_DENIED,
        'vrm_assessment',
        $entity_id > 0 ? $entity_id : 0,
        null,
        array_merge(
            [
                'action' => $action,
                'timestamp' => gmdate('c'),
            ],
            $extra
        )
    );
}

/**
 * Create audit_logs when migration/upgrade has not been applied yet.
 */
function vrm_ensure_audit_logs_schema(): bool
{
    static $ready = null;
    if ($ready === true) {
        return true;
    }

    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }

    if (function_exists('table_exists') && table_exists('audit_logs')) {
        $ready = true;

        return true;
    }

    $sql_file = realpath(__DIR__ . '/../../database/migrations/039_vrm_audit_logs.sql');
    $sql = ($sql_file && is_readable($sql_file)) ? file_get_contents($sql_file) : false;

    try {
        $db = db_open();
        if ($sql !== false && trim($sql) !== '') {
            $db->exec($sql);
        } else {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS audit_logs (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    user_id INT NOT NULL,
                    action_type VARCHAR(64) NOT NULL,
                    entity_type VARCHAR(64) NOT NULL,
                    entity_id INT NOT NULL DEFAULT 0,
                    old_value LONGTEXT NULL,
                    new_value LONGTEXT NULL,
                    ip_address VARCHAR(45) NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_audit_logs_entity (entity_type, entity_id),
                    KEY idx_audit_logs_action_type (action_type),
                    KEY idx_audit_logs_user_id (user_id),
                    KEY idx_audit_logs_created_at (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        }

        // Confirm via information_schema (table_exists may be schema-cache stale).
        $stmt = $db->query(
            "SELECT 1 FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = 'audit_logs' LIMIT 1"
        );
        $exists = $stmt && (bool) $stmt->fetchColumn();
        db_close($db);

        if (!$exists) {
            return false;
        }

        if (function_exists('ce_schema_cache_reset')) {
            ce_schema_cache_reset();
        } elseif (file_exists(realpath(__DIR__ . '/../../includes/ce_schema_cache.php'))) {
            require_once(realpath(__DIR__ . '/../../includes/ce_schema_cache.php'));
            if (function_exists('ce_schema_cache_reset')) {
                ce_schema_cache_reset();
            }
        }

        $ready = true;

        return true;
    } catch (Throwable $e) {
        error_log('[VRM AUDIT] schema ensure failed: ' . $e->getMessage());

        return false;
    }
}

/**
 * ISO-oriented audit trail for VRM entities.
 */
function log_audit_event(
    int $user_id,
    string $action,
    string $entity_type,
    int $entity_id,
    $old_data = null,
    $new_data = null
): bool {
    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }

    if (!vrm_ensure_audit_logs_schema()) {
        error_log('[VRM AUDIT] audit_logs table missing; event not stored: ' . $action);

        return false;
    }

    $diff_old = vrm_audit_diff_payload($old_data, $new_data, true);
    $diff_new = vrm_audit_diff_payload($old_data, $new_data, false);

    return vrm_audit_insert_row(
        $user_id,
        $action,
        $entity_type,
        $entity_id,
        $diff_old,
        $diff_new
    );
}

/**
 * Assignment workflow audit with required payload keys always present in new_value:
 * assessment_id, actor_id, assigned_user_id, team_id, timestamp
 *
 * @param array<string, mixed> $extra
 */
function log_vrm_assignment_audit_event(
    int $actor_id,
    string $action,
    int $assessment_id,
    int $assigned_user_id,
    ?int $team_id = null,
    array $extra = [],
    $old_data = null
): bool {
    if (!in_array($action, vrm_assignment_audit_action_types(), true)) {
        error_log('[VRM AUDIT] unknown assignment action: ' . $action);
    }

    $payload = array_merge($extra, [
        'assessment_id' => $assessment_id,
        'actor_id' => $actor_id,
        'assigned_user_id' => $assigned_user_id,
        'team_id' => $team_id,
        'timestamp' => gmdate('c'),
    ]);

    if (!vrm_ensure_audit_logs_schema()) {
        error_log('[VRM AUDIT] audit_logs table missing; event not stored: ' . $action);

        return false;
    }

    $old = vrm_audit_normalize($old_data);

    return vrm_audit_insert_row(
        $actor_id,
        $action,
        'vrm_assessment',
        $assessment_id,
        $old,
        $payload
    );
}

/**
 * @param array<string, mixed>|null $old_value
 * @param array<string, mixed>|null $new_value
 */
function vrm_audit_insert_row(
    int $user_id,
    string $action,
    string $entity_type,
    int $entity_id,
    ?array $old_value,
    ?array $new_value
): bool {
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;

    try {
        $db = db_open();
        $stmt = $db->prepare("
            INSERT INTO audit_logs
                (user_id, action_type, entity_type, entity_id, old_value, new_value, ip_address)
            VALUES
                (:user_id, :action, :entity_type, :entity_id, :old_value, :new_value, :ip)
        ");
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindValue(':action', $action, PDO::PARAM_STR);
        $stmt->bindValue(':entity_type', $entity_type, PDO::PARAM_STR);
        $stmt->bindValue(':entity_id', $entity_id, PDO::PARAM_INT);
        $stmt->bindValue(
            ':old_value',
            $old_value !== null ? json_encode($old_value, JSON_UNESCAPED_UNICODE) : null,
            $old_value !== null ? PDO::PARAM_STR : PDO::PARAM_NULL
        );
        $stmt->bindValue(
            ':new_value',
            $new_value !== null ? json_encode($new_value, JSON_UNESCAPED_UNICODE) : null,
            $new_value !== null ? PDO::PARAM_STR : PDO::PARAM_NULL
        );
        $stmt->bindValue(':ip', $ip, $ip !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->execute();
        db_close($db);

        return true;
    } catch (Exception $e) {
        error_log('[VRM AUDIT] ' . $e->getMessage());

        return false;
    }
}

/**
 * @param mixed $old_data
 * @param mixed $new_data
 * @return array<string, mixed>|null
 */
function vrm_audit_diff_payload($old_data, $new_data, bool $want_old_side): ?array
{
    $old = vrm_audit_normalize($old_data);
    $new = vrm_audit_normalize($new_data);

    if ($old === null && $new === null) {
        return null;
    }

    if ($old === null) {
        return $want_old_side ? null : $new;
    }
    if ($new === null) {
        return $want_old_side ? $old : null;
    }

    $changed_old = [];
    $changed_new = [];
    $keys = array_unique(array_merge(array_keys($old), array_keys($new)));
    foreach ($keys as $key) {
        $ov = $old[$key] ?? null;
        $nv = $new[$key] ?? null;
        if ($ov != $nv) {
            $changed_old[$key] = $ov;
            $changed_new[$key] = $nv;
        }
    }

    if (empty($changed_old) && empty($changed_new)) {
        return $want_old_side ? $old : $new;
    }

    return $want_old_side ? $changed_old : $changed_new;
}

/**
 * @param mixed $data
 * @return array<string, mixed>|null
 */
function vrm_audit_normalize($data): ?array
{
    if ($data === null) {
        return null;
    }
    if (is_array($data)) {
        return $data;
    }
    if (is_object($data)) {
        return (array)$data;
    }

    return ['value' => $data];
}

/**
 * @return array<int, array<string, mixed>>
 */
function vrm_count_audit_logs(array $filters = []): int
{
    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }

    if (!vrm_ensure_audit_logs_schema()) {
        return 0;
    }

    $built = vrm_audit_build_filter_sql($filters, 'SELECT COUNT(*) FROM audit_logs al WHERE 1=1');
    $sql = $built['sql'];
    $params = $built['params'];

    $db = db_open();
    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->execute();
    $count = (int)$stmt->fetchColumn();
    db_close($db);

    return $count;
}

/**
 * @return array{sql: string, params: array<string, mixed>}
 */
function vrm_audit_build_filter_sql(array $filters, string $sql): array
{
    $params = [];

    if (!empty($filters['entity_type'])) {
        $sql .= ' AND al.entity_type = :entity_type';
        $params[':entity_type'] = $filters['entity_type'];
    }
    if (!empty($filters['entity_id'])) {
        $sql .= ' AND al.entity_id = :entity_id';
        $params[':entity_id'] = (int)$filters['entity_id'];
    }
    if (!empty($filters['user_id'])) {
        $sql .= ' AND al.user_id = :user_id';
        $params[':user_id'] = (int)$filters['user_id'];
    }
    if (!empty($filters['action_type'])) {
        $sql .= ' AND al.action_type = :action_type';
        $params[':action_type'] = $filters['action_type'];
    }
    if (!empty($filters['vendor_id'])) {
        $sql .= " AND al.entity_type = 'vrm_assessment' AND al.entity_id IN (
            SELECT id FROM vendor_risk_assessments WHERE vendor_id = :vendor_id
        )";
        $params[':vendor_id'] = (int)$filters['vendor_id'];
    }
    if (!empty($filters['assessment_id'])) {
        $sql .= ' AND al.entity_type = :entity_type_assessment AND al.entity_id = :assessment_id';
        $params[':entity_type_assessment'] = 'vrm_assessment';
        $params[':assessment_id'] = (int)$filters['assessment_id'];
    }
    if (!empty($filters['date_from'])) {
        $sql .= ' AND al.created_at >= :date_from';
        $params[':date_from'] = $filters['date_from'] . ' 00:00:00';
    }
    if (!empty($filters['date_to'])) {
        $sql .= ' AND al.created_at <= :date_to';
        $params[':date_to'] = $filters['date_to'] . ' 23:59:59';
    }

    if (!empty($filters['scope_user_id'])) {
        require_once(realpath(__DIR__ . '/vrm_api_security.php'));
        $vis = vrm_audit_visibility_sql((int) $filters['scope_user_id']);
        if ($vis !== null) {
            $sql .= ' AND ' . $vis;
        }
    }

    return ['sql' => $sql, 'params' => $params];
}

function vrm_fetch_audit_logs(array $filters = [], int $limit = 50, int $offset = 0): array
{
    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }

    if (!vrm_ensure_audit_logs_schema()) {
        return [];
    }

    $built = vrm_audit_build_filter_sql($filters, 'SELECT al.*, u.name AS user_name FROM audit_logs al LEFT JOIN `user` u ON u.value = al.user_id WHERE 1=1');
    $sql = $built['sql'] . ' ORDER BY al.created_at DESC LIMIT ' . max(1, min(200, $limit))
        . ' OFFSET ' . max(0, $offset);
    $params = $built['params'];

    $db = db_open();
    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    return $rows;
}
