<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/vrm_rbac.php'));

/**
 * Create vrm_signed_documents when migration/upgrade has not been applied yet.
 */
function vrm_ensure_signed_documents_schema(): bool
{
    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }

    if (function_exists('table_exists') && table_exists('vrm_signed_documents')) {
        return true;
    }

    try {
        $db = db_open();
        $db->exec(
            'CREATE TABLE IF NOT EXISTS vrm_signed_documents (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                assessment_id INT UNSIGNED NOT NULL,
                document_id VARCHAR(255) NOT NULL,
                signed_at DATETIME NOT NULL,
                verification_url TEXT NOT NULL,
                signed_by INT UNSIGNED NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uk_vrm_signed_documents_document_id (document_id),
                UNIQUE KEY uk_vrm_signed_documents_assessment_id (assessment_id),
                KEY idx_vrm_signed_documents_assessment_id (assessment_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        db_close($db);
    } catch (Throwable $e) {
        error_log('[VRM SIGNED DOC] schema ensure failed: ' . $e->getMessage());

        return false;
    }

    return function_exists('table_exists') && table_exists('vrm_signed_documents');
}

/**
 * Whether vrm_signed_documents table is available.
 */
function vrm_signed_documents_table_ready(): bool
{
    if (!function_exists('table_exists')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }

    if (function_exists('table_exists') && table_exists('vrm_signed_documents')) {
        return true;
    }

    return vrm_ensure_signed_documents_schema();
}

/**
 * Extend vendor_risk_assessments.status ENUM to include Signed (idempotent).
 */
function vrm_ensure_assessment_signed_status_enum(): bool
{
    static $done = false;
    if ($done) {
        return true;
    }

    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }

    if (!function_exists('table_exists') || !table_exists('vendor_risk_assessments')) {
        return false;
    }

    try {
        $db = db_open();
        $stmt = $db->query("SHOW COLUMNS FROM vendor_risk_assessments LIKE 'status'");
        $col = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        $type = strtolower((string) ($col['Type'] ?? ''));

        // Prefer full lifecycle ENUM (never shrink / overwrite with a shorter set).
        if (!function_exists('vrm_ensure_assessment_lifecycle_status_enum')) {
            require_once(realpath(__DIR__ . '/vrm_assessment_lifecycle.php'));
        }
        db_close($db);

        if (function_exists('vrm_ensure_assessment_lifecycle_status_enum')) {
            $ok = vrm_ensure_assessment_lifecycle_status_enum();
            $done = $ok;

            return $ok;
        }

        $done = true;

        return true;
    } catch (Throwable $e) {
        error_log('[VRM SIGNED DOC] status enum ensure failed: ' . $e->getMessage());

        return false;
    }
}

/**
 * User may link a signed document (VRM admin or workflow approver).
 */
function rbac_can_save_signed_vrm_document(int $user_id, array $assessment): bool
{
    if ($user_id <= 0) {
        return false;
    }

    if (rbac_can_admin_vrm($user_id)) {
        return true;
    }

    if (!function_exists('vrm_get_approval_chain')) {
        require_once(realpath(__DIR__ . '/vrm_approval_engine.php'));
    }

    $chain = vrm_get_approval_chain($assessment);
    foreach ($chain as $step) {
        $level = (int) ($step['level'] ?? 0);
        if ($level > 0 && rbac_can_approve_vrm($user_id, $assessment, $level)) {
            return true;
        }
    }

    return false;
}

/**
 * Return signed document row for an assessment, or null when none exists.
 *
 * @return array<string, mixed>|null
 */
function vrm_get_signed_document(int $assessment_id): ?array
{
    if ($assessment_id <= 0 || !vrm_signed_documents_table_ready()) {
        return null;
    }

    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT * FROM vrm_signed_documents WHERE assessment_id = :assessment_id LIMIT 1'
    );
    $stmt->bindValue(':assessment_id', $assessment_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ?: null;
}

/**
 * Find signed document by external document_id.
 *
 * @return array<string, mixed>|null
 */
function vrm_get_signed_document_by_document_id(string $document_id): ?array
{
    $document_id = trim($document_id);
    if ($document_id === '' || !vrm_signed_documents_table_ready()) {
        return null;
    }

    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT * FROM vrm_signed_documents WHERE document_id = :document_id LIMIT 1'
    );
    $stmt->bindValue(':document_id', $document_id, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ?: null;
}

/**
 * Parse and validate signed_at datetime; must not be in the future.
 */
function vrm_parse_signed_at_datetime(string $raw): ?DateTimeImmutable
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }

    $formats = ['Y-m-d H:i:s', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i'];
    foreach ($formats as $fmt) {
        $dt = DateTimeImmutable::createFromFormat($fmt, $raw);
        if ($dt instanceof DateTimeImmutable) {
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) {
                if ($dt > new DateTimeImmutable('now')) {
                    return null;
                }

                return $dt;
            }
        }
    }

    $ts = strtotime($raw);
    if ($ts === false) {
        return null;
    }
    $dt = (new DateTimeImmutable())->setTimestamp($ts);
    if ($dt > new DateTimeImmutable('now')) {
        return null;
    }

    return $dt;
}

/**
 * Validate verification URL.
 */
function vrm_validate_verification_url(string $url): bool
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 2000) {
        return false;
    }

    return filter_var($url, FILTER_VALIDATE_URL) !== false
        && preg_match('#^https?://#i', $url) === 1;
}

/**
 * Persist signed document mapping for an approved assessment.
 *
 * @return array{success: bool, error?: string}
 */
function vrm_save_signed_document(
    int $user_id,
    int $assessment_id,
    string $document_id,
    string $signed_at_raw,
    string $verification_url
): array {
    if (!vrm_signed_documents_table_ready()) {
        return ['success' => false, 'error' => 'Signed documents are not enabled'];
    }

    if (!vrm_ensure_assessment_signed_status_enum()) {
        return ['success' => false, 'error' => 'Assessment status schema is not ready for Signed documents'];
    }

    $assessment_id = (int) $assessment_id;
    $document_id = trim($document_id);
    $verification_url = trim($verification_url);

    if ($assessment_id <= 0) {
        return ['success' => false, 'error' => 'Invalid assessment_id'];
    }
    if ($document_id === '' || strlen($document_id) > 255) {
        return ['success' => false, 'error' => 'Invalid document_id'];
    }
    if (!vrm_validate_verification_url($verification_url)) {
        return ['success' => false, 'error' => 'Invalid verification_url'];
    }

    $signed_at = vrm_parse_signed_at_datetime($signed_at_raw);
    if ($signed_at === null) {
        return ['success' => false, 'error' => 'Invalid signed_at (must be a valid datetime not in the future)'];
    }

    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }

    $db = db_open();

    $stmt = $db->prepare('SELECT id, status FROM vendor_risk_assessments WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $assessment_id, PDO::PARAM_INT);
    $stmt->execute();
    $assessment_row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$assessment_row) {
        db_close($db);

        return ['success' => false, 'error' => 'Assessment not found'];
    }

    $status = (string) ($assessment_row['status'] ?? '');
    $linkableStatuses = ['Approved', 'FINAL_APPROVED', 'Signed'];
    if (!in_array($status, $linkableStatuses, true)) {
        db_close($db);

        return ['success' => false, 'error' => 'Assessment must be Approved before linking a signed document'];
    }

    $existing_for_assessment = vrm_get_signed_document($assessment_id);
    if ($existing_for_assessment !== null) {
        db_close($db);

        return ['success' => false, 'error' => 'A signed document is already linked to this assessment'];
    }

    $existing_doc = vrm_get_signed_document_by_document_id($document_id);
    if ($existing_doc !== null) {
        db_close($db);

        return ['success' => false, 'error' => 'document_id already exists'];
    }

    $signed_at_sql = $signed_at->format('Y-m-d H:i:s');

    // Bind signed document to the current (or freshly created SIGNED) assessment version.
    $version_id = null;
    $version_no = null;
    if (!function_exists('vrm_version_on_signed')) {
        require_once(realpath(__DIR__ . '/vrm_assessment_versioning.php'));
    }
    $mysqli = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    if ($mysqli) {
        $version_row = vrm_version_on_signed($mysqli, $assessment_id, $user_id);
        if (is_array($version_row)) {
            $version_id = (int) ($version_row['id'] ?? 0) ?: null;
            $version_no = (int) ($version_row['version_no'] ?? 0) ?: null;
        }
        mysqli_close($mysqli);
    }

    try {
        $db->beginTransaction();

        $has_version_cols = false;
        try {
            $colCheck = $db->query("SHOW COLUMNS FROM vrm_signed_documents LIKE 'assessment_version_id'");
            $has_version_cols = $colCheck && (bool) $colCheck->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $has_version_cols = false;
        }

        if ($has_version_cols) {
            $insert = $db->prepare(
                'INSERT INTO vrm_signed_documents
                    (assessment_id, assessment_version_id, assessment_version_no, document_id, signed_at, verification_url, signed_by)
                 VALUES
                    (:assessment_id, :assessment_version_id, :assessment_version_no, :document_id, :signed_at, :verification_url, :signed_by)'
            );
            $insert->bindValue(':assessment_version_id', $version_id, $version_id !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $insert->bindValue(':assessment_version_no', $version_no, $version_no !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        } else {
            $insert = $db->prepare(
                'INSERT INTO vrm_signed_documents
                    (assessment_id, document_id, signed_at, verification_url, signed_by)
                 VALUES
                    (:assessment_id, :document_id, :signed_at, :verification_url, :signed_by)'
            );
        }
        $insert->bindValue(':assessment_id', $assessment_id, PDO::PARAM_INT);
        $insert->bindValue(':document_id', $document_id, PDO::PARAM_STR);
        $insert->bindValue(':signed_at', $signed_at_sql, PDO::PARAM_STR);
        $insert->bindValue(':verification_url', $verification_url, PDO::PARAM_STR);
        $insert->bindValue(':signed_by', $user_id > 0 ? $user_id : null, $user_id > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $insert->execute();

        if ($status === 'Approved' || $status === 'FINAL_APPROVED') {
            $upd = $db->prepare(
                "UPDATE vendor_risk_assessments SET status = 'Signed'
                 WHERE id = :id AND status IN ('Approved', 'FINAL_APPROVED')"
            );
            $upd->bindValue(':id', $assessment_id, PDO::PARAM_INT);
            $upd->execute();
            if ($upd->rowCount() < 1) {
                throw new RuntimeException('Failed to update assessment status to Signed');
            }
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);
        error_log('[VRM SIGNED DOC] ' . $e->getMessage());

        $message = 'Failed to save signed document';
        if (defined('RBAC_DEBUG') && RBAC_DEBUG) {
            $message .= ': ' . $e->getMessage();
        }

        return ['success' => false, 'error' => $message];
    }

    db_close($db);

    if (!function_exists('notification_mark_actioned_for_reference')) {
        $notif = realpath(__DIR__ . '/../../includes/notifications.php');
        if ($notif && is_readable($notif)) {
            require_once $notif;
        }
    }
    if (function_exists('notification_mark_actioned_for_reference')) {
        notification_mark_actioned_for_reference('vrm', $assessment_id, $user_id);
    }

    if (function_exists('log_audit_event')) {
        require_once(realpath(__DIR__ . '/vrm_audit.php'));
        log_audit_event(
            $user_id,
            'SIGNED_DOCUMENT_LINKED',
            'vrm_assessment',
            $assessment_id,
            null,
            [
                'assessment_id' => $assessment_id,
                'document_id' => $document_id,
                'signed_at' => $signed_at_sql,
                'assessment_version_id' => $version_id,
                'assessment_version_no' => $version_no,
            ]
        );
    }

    return ['success' => true];
}
