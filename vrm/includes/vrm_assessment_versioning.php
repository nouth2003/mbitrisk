<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * VRM assessment version snapshots.
 *
 * Reviewer edits → new version
 * Approved / Signed → immutable freeze snapshot
 * Re-open → new version + ASSIGNED_TO_TEAM_LEADER (or Draft if no prior TL)
 */

require_once(realpath(__DIR__ . '/vrm_assessment_lifecycle.php'));
require_once(realpath(__DIR__ . '/vrm_audit.php'));

const VRM_VERSION_REASON_INITIAL = 'INITIAL';
const VRM_VERSION_REASON_REVIEWER_EDIT = 'REVIEWER_EDIT';
const VRM_VERSION_REASON_REVIEW_COMPLETED = 'REVIEW_COMPLETED';
const VRM_VERSION_REASON_APPROVED = 'APPROVED';
const VRM_VERSION_REASON_REOPEN = 'REOPEN';
const VRM_VERSION_REASON_SIGNED = 'SIGNED';

/**
 * @return list<string>
 */
function vrm_assessment_version_reasons(): array
{
    return [
        VRM_VERSION_REASON_INITIAL,
        VRM_VERSION_REASON_REVIEWER_EDIT,
        VRM_VERSION_REASON_REVIEW_COMPLETED,
        VRM_VERSION_REASON_APPROVED,
        VRM_VERSION_REASON_REOPEN,
        VRM_VERSION_REASON_SIGNED,
    ];
}

function vrm_assessment_versions_table_ready(mysqli $db): bool
{
    if (vrm_versioning_table_exists($db, 'vrm_assessment_versions')) {
        vrm_ensure_assessment_version_columns($db);

        return true;
    }

    $sql_file = realpath(__DIR__ . '/../../database/migrations/041_vrm_assessment_versions.sql');
    if ($sql_file && is_readable($sql_file)) {
        $sql = file_get_contents($sql_file);
        if ($sql !== false && trim($sql) !== '') {
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmtSql) {
                if ($stmtSql === '' || str_starts_with($stmtSql, '--')) {
                    continue;
                }
                // Skip pure comment blocks
                $lines = array_values(array_filter(array_map('trim', explode("\n", $stmtSql))));
                $codeLines = array_filter($lines, static fn(string $l): bool => $l !== '' && !str_starts_with($l, '--'));
                if ($codeLines === []) {
                    continue;
                }
                @mysqli_query($db, implode("\n", $codeLines));
            }
        }
    }

    if (!vrm_versioning_table_exists($db, 'vrm_assessment_versions')) {
        $ok = mysqli_query(
            $db,
            "CREATE TABLE IF NOT EXISTS vrm_assessment_versions (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                assessment_id INT NOT NULL,
                version_no INT UNSIGNED NOT NULL,
                reason ENUM('INITIAL','REVIEWER_EDIT','REVIEW_COMPLETED','APPROVED','REOPEN','SIGNED') NOT NULL,
                status_at_snapshot VARCHAR(32) NOT NULL,
                is_immutable TINYINT(1) NOT NULL DEFAULT 0,
                snapshot_json LONGTEXT NOT NULL,
                hash_value CHAR(64) NULL DEFAULT NULL,
                created_by INT NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uk_vrm_assessment_versions_assessment_version (assessment_id, version_no),
                KEY idx_vrm_assessment_versions_assessment_id (assessment_id),
                KEY idx_vrm_assessment_versions_reason (reason)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        if (!$ok) {
            error_log('[VRM VERSION] create table failed: ' . mysqli_error($db));

            return false;
        }
    }

    vrm_ensure_assessment_version_columns($db);

    return vrm_versioning_table_exists($db, 'vrm_assessment_versions');
}

function vrm_versioning_table_exists(mysqli $db, string $table): bool
{
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $res = mysqli_query(
        $db,
        "SELECT 1 FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = '{$table}' LIMIT 1"
    );

    return $res && (bool) mysqli_fetch_row($res);
}

function vrm_versioning_column_exists(mysqli $db, string $table, string $column): bool
{
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $column = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
    $stmt = mysqli_prepare(
        $db,
        "SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1"
    );
    if ($stmt === false) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'ss', $table, $column);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $ok = $res && (bool) mysqli_fetch_row($res);
    mysqli_stmt_close($stmt);

    return $ok;
}

function vrm_ensure_assessment_version_columns(mysqli $db): void
{
    if (vrm_versioning_table_exists($db, 'vendor_risk_assessments')
        && !vrm_versioning_column_exists($db, 'vendor_risk_assessments', 'current_version_no')
    ) {
        mysqli_query(
            $db,
            'ALTER TABLE vendor_risk_assessments
             ADD COLUMN current_version_no INT UNSIGNED NOT NULL DEFAULT 1 AFTER status'
        );
    }

    if (vrm_versioning_table_exists($db, 'vrm_assessment_versions')
        && !vrm_versioning_column_exists($db, 'vrm_assessment_versions', 'hash_value')
    ) {
        mysqli_query(
            $db,
            'ALTER TABLE vrm_assessment_versions
             ADD COLUMN hash_value CHAR(64) NULL DEFAULT NULL AFTER snapshot_json'
        );
        mysqli_query(
            $db,
            "UPDATE vrm_assessment_versions
             SET hash_value = SHA2(snapshot_json, 256)
             WHERE hash_value IS NULL OR hash_value = ''"
        );
    }

    if (vrm_versioning_table_exists($db, 'vrm_signed_documents')) {
        if (!vrm_versioning_column_exists($db, 'vrm_signed_documents', 'assessment_version_id')) {
            mysqli_query(
                $db,
                'ALTER TABLE vrm_signed_documents
                 ADD COLUMN assessment_version_id INT UNSIGNED NULL DEFAULT NULL AFTER assessment_id'
            );
        }
        if (!vrm_versioning_column_exists($db, 'vrm_signed_documents', 'assessment_version_no')) {
            mysqli_query(
                $db,
                'ALTER TABLE vrm_signed_documents
                 ADD COLUMN assessment_version_no INT UNSIGNED NULL DEFAULT NULL AFTER assessment_version_id'
            );
        }
    }
}

/**
 * SHA-256 of canonical snapshot_json (hex lowercase).
 */
function vrm_assessment_version_hash(string $snapshot_json): string
{
    return hash('sha256', $snapshot_json);
}

/**
 * Verify stored hash against snapshot_json.
 * Empty hash (pre-migration) is treated as unverified → backfill candidate, not a failure.
 *
 * @param array<string, mixed> $row
 */
function vrm_verify_assessment_version_integrity(array $row, bool $log_failure = true): bool
{
    $snapshot = (string) ($row['snapshot_json'] ?? '');
    $stored = strtolower(trim((string) ($row['hash_value'] ?? '')));
    if ($snapshot === '') {
        return false;
    }
    if ($stored === '') {
        return true;
    }

    $expected = vrm_assessment_version_hash($snapshot);
    if (hash_equals($stored, $expected)) {
        return true;
    }

    if ($log_failure) {
        vrm_log_version_integrity_failure($row, $expected);
    }

    return false;
}

/**
 * @param array<string, mixed> $row
 */
function vrm_log_version_integrity_failure(array $row, string $expected_hash): void
{
    $assessment_id = (int) ($row['assessment_id'] ?? 0);
    $version_id = (int) ($row['id'] ?? 0);
    $version_no = (int) ($row['version_no'] ?? 0);
    $payload = [
        'assessment_id' => $assessment_id,
        'version_id' => $version_id,
        'version_no' => $version_no,
        'stored_hash' => (string) ($row['hash_value'] ?? ''),
        'expected_hash' => $expected_hash,
    ];

    error_log('[VRM SECURITY] VRM_VERSION_INTEGRITY_FAILURE ' . json_encode($payload));

    if (function_exists('vrm_log_security_anomaly')) {
        vrm_log_security_anomaly('VRM_VERSION_INTEGRITY_FAILURE', $payload);
    }

    if (function_exists('log_audit_event') && $assessment_id > 0) {
        log_audit_event(
            (int) ($row['created_by'] ?? 0),
            VRM_AUDIT_ACTION_VERSION_INTEGRITY_FAILURE,
            'vrm_assessment',
            $assessment_id,
            ['hash_value' => (string) ($row['hash_value'] ?? '')],
            $payload
        );
    }
}

/**
 * Attach integrity flag; log security event on mismatch.
 *
 * @param array<string, mixed>|null $row
 * @return array<string, mixed>|null
 */
function vrm_hydrate_assessment_version_row(?array $row): ?array
{
    if ($row === null) {
        return null;
    }
    $row['integrity_ok'] = vrm_verify_assessment_version_integrity($row, true);

    return $row;
}

/**
 * Versions are append-only. Updates to existing rows are always denied.
 *
 * @return array{success: bool, error: string, code: int}
 */
function vrm_update_assessment_version(mysqli $db, int $version_id, array $fields = []): array
{
    unset($db, $fields);
    error_log('[VRM SECURITY] version_update_denied ' . json_encode([
        'version_id' => $version_id,
        'reason' => 'versions_are_immutable',
    ]));

    return [
        'success' => false,
        'error' => 'Assessment versions cannot be updated',
        'code' => 403,
    ];
}

/**
 * Build JSON snapshot of assessment header + risk items.
 *
 * @return array{assessment: array<string, mixed>, risk_items: list<array<string, mixed>>}
 */
function vrm_build_assessment_snapshot(mysqli $db, int $assessment_id): array
{
    $assessment = [];
    $stmt = mysqli_prepare($db, 'SELECT * FROM vendor_risk_assessments WHERE id = ? LIMIT 1');
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
        if (is_array($row)) {
            $assessment = $row;
        }
    }

    $items = [];
    $stmt = mysqli_prepare(
        $db,
        'SELECT * FROM vendor_risk_items WHERE assessment_id = ? ORDER BY seq_no ASC, id ASC'
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $items[] = $row;
            }
        }
        mysqli_stmt_close($stmt);
    }

    return [
        'assessment' => $assessment,
        'risk_items' => $items,
        'captured_at' => gmdate('c'),
    ];
}

/**
 * @return array{success: bool, error?: string, code?: int, version?: array<string, mixed>}
 */
function vrm_create_assessment_version(
    mysqli $db,
    int $assessment_id,
    int $actor_id,
    string $reason,
    bool $immutable = false
): array {
    if ($assessment_id <= 0 || $actor_id <= 0) {
        return ['success' => false, 'error' => 'Invalid parameters', 'code' => 400];
    }
    if (!in_array($reason, vrm_assessment_version_reasons(), true)) {
        return ['success' => false, 'error' => 'Invalid version reason', 'code' => 400];
    }
    if (!vrm_assessment_versions_table_ready($db)) {
        return ['success' => false, 'error' => 'Assessment versioning is not available', 'code' => 503];
    }

    $stmt = mysqli_prepare(
        $db,
        'SELECT id, status, current_version_no FROM vendor_risk_assessments WHERE id = ? LIMIT 1'
    );
    if ($stmt === false) {
        return ['success' => false, 'error' => 'Failed to load assessment', 'code' => 500];
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $assessment = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    if (!$assessment) {
        return ['success' => false, 'error' => 'Assessment not found', 'code' => 404];
    }

    $status = (string) ($assessment['status'] ?? '');
    if (vrm_assessment_is_locked_status($status) && $reason !== VRM_VERSION_REASON_SIGNED) {
        return ['success' => false, 'error' => 'Signed assessments are locked', 'code' => 400];
    }

    $next_no = max(1, (int) ($assessment['current_version_no'] ?? 1));
    // If a version row already exists for current_version_no, bump; else use current as first snapshot.
    $exists = vrm_fetch_assessment_version_row_by_no($db, $assessment_id, $next_no);
    if ($exists !== null) {
        $next_no++;
    }

    $snapshot = vrm_build_assessment_snapshot($db, $assessment_id);
    $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return ['success' => false, 'error' => 'Failed to encode snapshot', 'code' => 500];
    }
    $hash_value = vrm_assessment_version_hash($json);

    $imm = $immutable || in_array($reason, [VRM_VERSION_REASON_APPROVED, VRM_VERSION_REASON_SIGNED], true) ? 1 : 0;

    mysqli_begin_transaction($db);
    try {
        $ins = mysqli_prepare(
            $db,
            'INSERT INTO vrm_assessment_versions
                (assessment_id, version_no, reason, status_at_snapshot, is_immutable,
                 snapshot_json, hash_value, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if ($ins === false) {
            throw new RuntimeException(mysqli_error($db));
        }
        mysqli_stmt_bind_param(
            $ins,
            'iississi',
            $assessment_id,
            $next_no,
            $reason,
            $status,
            $imm,
            $json,
            $hash_value,
            $actor_id
        );
        if (!mysqli_stmt_execute($ins)) {
            $err = mysqli_stmt_error($ins);
            mysqli_stmt_close($ins);
            throw new RuntimeException($err !== '' ? $err : 'Insert version failed');
        }
        $version_id = (int) mysqli_insert_id($db);
        mysqli_stmt_close($ins);

        $upd = mysqli_prepare(
            $db,
            'UPDATE vendor_risk_assessments
             SET current_version_no = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        if ($upd === false) {
            throw new RuntimeException(mysqli_error($db));
        }
        mysqli_stmt_bind_param($upd, 'ii', $next_no, $assessment_id);
        if (!mysqli_stmt_execute($upd)) {
            $err = mysqli_stmt_error($upd);
            mysqli_stmt_close($upd);
            throw new RuntimeException($err !== '' ? $err : 'Update current_version_no failed');
        }
        mysqli_stmt_close($upd);

        mysqli_commit($db);
    } catch (Throwable $e) {
        mysqli_rollback($db);
        error_log('[VRM VERSION] create failed: ' . $e->getMessage());

        return ['success' => false, 'error' => 'Failed to create assessment version', 'code' => 500];
    }

    $version = vrm_get_assessment_version_by_id($db, $version_id);
    log_audit_event(
        $actor_id,
        VRM_AUDIT_ACTION_ASSESSMENT_VERSION_CREATED,
        'vrm_assessment',
        $assessment_id,
        ['version_no' => (int) ($assessment['current_version_no'] ?? 0)],
        [
            'assessment_id' => $assessment_id,
            'actor_id' => $actor_id,
            'assigned_user_id' => $actor_id,
            'team_id' => null,
            'timestamp' => gmdate('c'),
            'version_id' => $version_id,
            'version_no' => $next_no,
            'reason' => $reason,
            'is_immutable' => (bool) $imm,
            'status_at_snapshot' => $status,
            'hash_value' => $hash_value,
        ]
    );

    return ['success' => true, 'version' => $version ?? []];
}

/**
 * Raw fetch (no integrity verify) — used for existence checks during create.
 *
 * @return array<string, mixed>|null
 */
function vrm_fetch_assessment_version_row_by_id(mysqli $db, int $version_id): ?array
{
    if ($version_id <= 0 || !vrm_assessment_versions_table_ready($db)) {
        return null;
    }
    $stmt = mysqli_prepare($db, 'SELECT * FROM vrm_assessment_versions WHERE id = ? LIMIT 1');
    if ($stmt === false) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'i', $version_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return $row ?: null;
}

/**
 * @return array<string, mixed>|null
 */
function vrm_get_assessment_version_by_id(mysqli $db, int $version_id): ?array
{
    return vrm_hydrate_assessment_version_row(vrm_fetch_assessment_version_row_by_id($db, $version_id));
}

/**
 * Raw fetch by assessment + version_no (no integrity verify).
 *
 * @return array<string, mixed>|null
 */
function vrm_fetch_assessment_version_row_by_no(mysqli $db, int $assessment_id, int $version_no): ?array
{
    if ($assessment_id <= 0 || $version_no <= 0 || !vrm_assessment_versions_table_ready($db)) {
        return null;
    }
    $stmt = mysqli_prepare(
        $db,
        'SELECT * FROM vrm_assessment_versions WHERE assessment_id = ? AND version_no = ? LIMIT 1'
    );
    if ($stmt === false) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'ii', $assessment_id, $version_no);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return $row ?: null;
}

/**
 * @return array<string, mixed>|null
 */
function vrm_get_assessment_version_by_no(mysqli $db, int $assessment_id, int $version_no): ?array
{
    return vrm_hydrate_assessment_version_row(
        vrm_fetch_assessment_version_row_by_no($db, $assessment_id, $version_no)
    );
}

/**
 * @return array<string, mixed>|null
 */
function vrm_get_current_assessment_version(mysqli $db, int $assessment_id): ?array
{
    if ($assessment_id <= 0 || !vrm_assessment_versions_table_ready($db)) {
        return null;
    }
    $stmt = mysqli_prepare(
        $db,
        'SELECT current_version_no FROM vendor_risk_assessments WHERE id = ? LIMIT 1'
    );
    if ($stmt === false) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    $no = (int) ($row['current_version_no'] ?? 0);
    if ($no <= 0) {
        return null;
    }

    return vrm_get_assessment_version_by_no($db, $assessment_id, $no);
}

/**
 * Hook: reviewer risk-item mutation → new version snapshot.
 */
function vrm_version_on_reviewer_edit(mysqli $db, int $assessment_id, int $actor_id): void
{
    if ($assessment_id <= 0 || $actor_id <= 0) {
        return;
    }

    $stmt = mysqli_prepare($db, 'SELECT status FROM vendor_risk_assessments WHERE id = ? LIMIT 1');
    if ($stmt === false) {
        return;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    $status = (string) ($row['status'] ?? '');

    if (!in_array($status, [
        VRM_STATUS_ASSIGNED,
        VRM_STATUS_ASSIGNED_TO_TEAM_LEADER,
        VRM_STATUS_UNDER_REVIEW,
        VRM_STATUS_IN_REVIEW,
    ], true)) {
        return;
    }

    if (!function_exists('rbac_can_review_vrm_assessment')) {
        require_once(realpath(__DIR__ . '/vrm_rbac.php'));
    }
    $ctx = null;
    if (function_exists('vrm_assessment_load_context')) {
        $ctx = vrm_assessment_load_context($db, $assessment_id);
    }
    if (!is_array($ctx) || !rbac_can_review_vrm_assessment($actor_id, $ctx)) {
        return;
    }

    vrm_create_assessment_version($db, $assessment_id, $actor_id, VRM_VERSION_REASON_REVIEWER_EDIT, false);
}

/**
 * Hook: review completed → snapshot (still mutable until approved).
 */
function vrm_version_on_review_completed(mysqli $db, int $assessment_id, int $actor_id): void
{
    vrm_create_assessment_version($db, $assessment_id, $actor_id, VRM_VERSION_REASON_REVIEW_COMPLETED, false);
}

/**
 * Hook: approved → immutable snapshot.
 */
function vrm_version_on_approved(mysqli $db, int $assessment_id, int $actor_id): void
{
    vrm_create_assessment_version($db, $assessment_id, $actor_id, VRM_VERSION_REASON_APPROVED, true);
}

/**
 * Hook: signed document linked → immutable snapshot if needed; returns version row.
 *
 * @return array<string, mixed>|null
 */
function vrm_version_on_signed(mysqli $db, int $assessment_id, int $actor_id): ?array
{
    $result = vrm_create_assessment_version($db, $assessment_id, $actor_id, VRM_VERSION_REASON_SIGNED, true);
    if (!empty($result['success']) && is_array($result['version'] ?? null)) {
        return $result['version'];
    }

    return vrm_get_current_assessment_version($db, $assessment_id);
}

/**
 * Latest assignment user for a role (any status).
 */
function vrm_reopen_latest_assignment_user_id(mysqli $db, int $assessment_id, string $role): int
{
    if ($assessment_id <= 0 || !vrm_table_exists($db, 'vrm_assessment_assignments')) {
        return 0;
    }
    if (!in_array($role, ['TEAM_LEADER', 'REVIEWER'], true)) {
        return 0;
    }

    $stmt = mysqli_prepare(
        $db,
        'SELECT assigned_user_id FROM vrm_assessment_assignments
         WHERE assessment_id = ? AND assigned_role = ?
         ORDER BY id DESC LIMIT 1'
    );
    if ($stmt === false) {
        return 0;
    }
    mysqli_stmt_bind_param($stmt, 'is', $assessment_id, $role);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return (int) ($row['assigned_user_id'] ?? 0);
}

/**
 * Keep assignments on reopen: reactivate latest COMPLETED TL + Reviewer as active.
 */
function vrm_reopen_reactivate_assignments(
    mysqli $db,
    int $assessment_id,
    int $actor_id,
    ?string $notes
): bool {
    if ($assessment_id <= 0 || !vrm_table_exists($db, 'vrm_assessment_assignments')) {
        return false;
    }

    $notes_val = $notes !== null ? trim($notes) : 'Reopened — review cycle';
    if ($notes_val === '') {
        $notes_val = 'Reopened — review cycle';
    }

    foreach (['TEAM_LEADER' => 'ASSIGNED', 'REVIEWER' => 'IN_PROGRESS'] as $role => $toStatus) {
        $find = mysqli_prepare(
            $db,
            'SELECT id FROM vrm_assessment_assignments
             WHERE assessment_id = ? AND assigned_role = ?
             ORDER BY id DESC LIMIT 1'
        );
        if ($find === false) {
            return false;
        }
        mysqli_stmt_bind_param($find, 'is', $assessment_id, $role);
        mysqli_stmt_execute($find);
        $res = mysqli_stmt_get_result($find);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($find);
        $asid = (int) ($row['id'] ?? 0);
        if ($asid <= 0) {
            if ($role === 'TEAM_LEADER') {
                return false;
            }
            continue;
        }

        $upd = mysqli_prepare(
            $db,
            'UPDATE vrm_assessment_assignments
             SET status = ?, completed_at = NULL, notes = COALESCE(?, notes)
             WHERE id = ?'
        );
        if ($upd === false) {
            return false;
        }
        mysqli_stmt_bind_param($upd, 'ssi', $toStatus, $notes_val, $asid);
        $ok = mysqli_stmt_execute($upd);
        mysqli_stmt_close($upd);
        if (!$ok) {
            return false;
        }
    }

    return true;
}

/**
 * Re-notify the retained reviewer when a new review cycle starts.
 */
function vrm_reopen_notify_reviewer(
    int $reviewer_user_id,
    int $actor_id,
    int $assessment_id,
    string $assessment_name
): void {
    if ($reviewer_user_id <= 0
        || $assessment_id <= 0
        || $reviewer_user_id === $actor_id
    ) {
        return;
    }

    if (!function_exists('create_notification')) {
        $notifications = realpath(__DIR__ . '/../../includes/notifications.php');
        if ($notifications && is_readable($notifications)) {
            require_once $notifications;
        }
    }
    if (!function_exists('create_notification')) {
        return;
    }

    $type = 'vrm_pending_review';
    $link = '/vrm/risk_assessment.php?id=' . $assessment_id;
    $title = 'VRM assessment awaiting your review';
    $name = trim($assessment_name);
    $message = sprintf(
        'You were assigned as Reviewer on VRM assessment %d%s. Open it to start or continue the review.',
        $assessment_id,
        $name !== '' ? ' (' . $name . ')' : ''
    );

    if (function_exists('notification_exists')
        && notification_exists($reviewer_user_id, $type, $link)
    ) {
        if (function_exists('notification_refresh_by_link')) {
            notification_refresh_by_link(
                $reviewer_user_id,
                $type,
                $link,
                $title,
                $message
            );
        }

        return;
    }

    create_notification(
        $reviewer_user_id,
        $type,
        $title,
        $message,
        $link,
        'high',
        'vrm',
        $assessment_id
    );
}

/**
 * Re-open FINAL_APPROVED (unsigned) → REVIEW_IN_PROGRESS.
 * Only Team Leader of record. Assignments remain (reactivated). New version + audit.
 *
 * @return array{success: bool, error?: string, code?: int, version?: array<string, mixed>, new_status?: string}
 */
function vrm_reopen_assessment(mysqli $db, int $assessment_id, int $actor_id, ?string $notes = null): array
{
    if ($assessment_id <= 0 || $actor_id <= 0) {
        return ['success' => false, 'error' => 'Invalid parameters', 'code' => 400];
    }
    if (!vrm_assessment_versions_table_ready($db)) {
        return ['success' => false, 'error' => 'Assessment versioning is not available', 'code' => 503];
    }

    if (!function_exists('vrm_assessment_load_context')) {
        require_once(realpath(__DIR__ . '/vrm_rbac.php'));
    }
    vrm_ensure_assessment_lifecycle_status_enum();

    $ctx = vrm_assessment_load_context($db, $assessment_id);
    if ($ctx === null) {
        return ['success' => false, 'error' => 'Assessment not found', 'code' => 404];
    }

    $status = (string) ($ctx['status'] ?? '');
    if ($status === VRM_STATUS_SIGNED || vrm_assessment_is_locked_status($status)) {
        return ['success' => false, 'error' => 'Signed assessments cannot be reopened', 'code' => 400];
    }
    if (!in_array($status, [VRM_STATUS_FINAL_APPROVED, VRM_STATUS_APPROVED], true)) {
        return [
            'success' => false,
            'error' => 'Only FINAL_APPROVED (unsigned) assessments can be reopened',
            'code' => 400,
        ];
    }

    if (!function_exists('rbac_can_reopen_vrm_assessment')) {
        require_once(realpath(__DIR__ . '/vrm_rbac.php'));
    }
    if (!rbac_can_reopen_vrm_assessment($actor_id, $ctx)) {
        error_log('[VRM SECURITY] reopen_denied ' . json_encode([
            'actor_id' => $actor_id,
            'assessment_id' => $assessment_id,
        ]));

        return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
    }

    $targetStatus = VRM_STATUS_REVIEW_IN_PROGRESS;
    $priorTlUid = vrm_reopen_latest_assignment_user_id($db, $assessment_id, 'TEAM_LEADER');
    $priorRevUid = vrm_reopen_latest_assignment_user_id($db, $assessment_id, 'REVIEWER');

    $versionResult = vrm_create_assessment_version(
        $db,
        $assessment_id,
        $actor_id,
        VRM_VERSION_REASON_REOPEN,
        false
    );
    if (empty($versionResult['success'])) {
        return $versionResult;
    }

    if (!function_exists('vrm_assessment_approval_schema_v2')) {
        require_once(realpath(__DIR__ . '/vrm_assessment_approval.php'));
    }
    if (function_exists('vrm_assessment_approval_schema_v2') && vrm_assessment_approval_schema_v2($db)) {
        $sql = "UPDATE vendor_risk_assessments
                SET status = ?,
                    rejection_reason = NULL,
                    team_lead_approved_by = NULL,
                    team_lead_approved_at = NULL,
                    submitted_by = NULL,
                    submitted_at = NULL,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = ? AND status IN ('Approved','FINAL_APPROVED')";
    } else {
        $sql = "UPDATE vendor_risk_assessments
                SET status = ?,
                    rejection_reason = NULL,
                    approved_by_team_lead = NULL,
                    approval_date = NULL,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = ? AND status IN ('Approved','FINAL_APPROVED')";
    }
    $stmt = mysqli_prepare($db, $sql);
    if ($stmt === false) {
        return ['success' => false, 'error' => 'Failed to reopen assessment', 'code' => 500];
    }
    mysqli_stmt_bind_param($stmt, 'si', $targetStatus, $assessment_id);
    $ok = mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) > 0;
    mysqli_stmt_close($stmt);
    if (!$ok) {
        return ['success' => false, 'error' => 'Failed to reopen assessment', 'code' => 500];
    }

    if (!vrm_reopen_reactivate_assignments($db, $assessment_id, $actor_id, $notes)) {
        return ['success' => false, 'error' => 'Failed to restore assignments', 'code' => 500];
    }

    if (vrm_table_exists($db, 'vrm_approval_steps')) {
        $stepStmt = mysqli_prepare(
            $db,
            "UPDATE vrm_approval_steps
             SET status = 'REJECTED',
                 comment = COALESCE(NULLIF(comment, ''), 'Superseded by assessment reopen'),
                 updated_at = CURRENT_TIMESTAMP
             WHERE assessment_id = ? AND status = 'PENDING'"
        );
        if ($stepStmt) {
            mysqli_stmt_bind_param($stepStmt, 'i', $assessment_id);
            mysqli_stmt_execute($stepStmt);
            mysqli_stmt_close($stepStmt);
        }
    }

    $auditAction = defined('VRM_AUDIT_ACTION_ASSESSMENT_REOPENED')
        ? VRM_AUDIT_ACTION_ASSESSMENT_REOPENED
        : 'VRM_ASSESSMENT_REOPENED';
    log_audit_event(
        $actor_id,
        $auditAction,
        'vrm_assessment',
        $assessment_id,
        ['status' => $status],
        [
            'status' => $targetStatus,
            'notes' => $notes,
            'version_no' => (int) (($versionResult['version']['version_no'] ?? 0)),
            'team_leader_user_id' => $priorTlUid > 0 ? $priorTlUid : null,
            'reviewer_user_id' => $priorRevUid > 0 ? $priorRevUid : null,
            'workflow' => 'review_in_progress_cycle',
        ]
    );

    vrm_reopen_notify_reviewer(
        $priorRevUid,
        $actor_id,
        $assessment_id,
        (string) ($ctx['assessment_name'] ?? '')
    );

    $versionResult['new_status'] = $targetStatus;

    return $versionResult;
}
