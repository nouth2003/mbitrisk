<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/vrm_assessment_editable.php'));
require_once(realpath(__DIR__ . '/vrm_api_security.php'));
require_once(realpath(__DIR__ . '/vrm_rbac.php'));

/**
 * Flash message + redirect (works before full page render).
 *
 * @return never
 */
function vrm_delete_flash_redirect(string $type, string $message, string $url): void
{
    if (function_exists('set_alert')) {
        set_alert(true, $type === 'good' ? 'good' : 'bad', $message);
    } else {
        $_SESSION['vrm_delete_flash'] = ['type' => $type, 'message' => $message];
    }
    header('Location: ' . $url);
    exit;
}

/**
 * Non-terminating access check for editing/deleting a vendor risk item.
 *
 * @return array{ok: bool, message: string, row: ?array<string, mixed>, assessment_id: int}
 */
function vrm_check_risk_item_edit_access(mysqli $db, int $user_id, int $risk_item_id): array
{
    $risk_item_id = vrm_sanitize_int($risk_item_id, 1);
    if ($risk_item_id <= 0) {
        return ['ok' => false, 'message' => 'Invalid risk item id', 'row' => null, 'assessment_id' => 0];
    }

    $stmt = mysqli_prepare($db, 'SELECT * FROM vendor_risk_items WHERE id = ? LIMIT 1');
    if ($stmt === false) {
        return ['ok' => false, 'message' => 'Database error', 'row' => null, 'assessment_id' => 0];
    }
    mysqli_stmt_bind_param($stmt, 'i', $risk_item_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    if (!$row) {
        return ['ok' => false, 'message' => 'Risk item not found', 'row' => null, 'assessment_id' => 0];
    }

    $assessment_id = (int) ($row['assessment_id'] ?? 0);
    $assessment = vrm_assessment_load_context($db, $assessment_id);
    if ($assessment === null) {
        return ['ok' => false, 'message' => 'Assessment not found', 'row' => null, 'assessment_id' => $assessment_id];
    }

    if (!rbac_can_edit_vrm_assessment($user_id, $assessment)) {
        return ['ok' => false, 'message' => 'You do not have permission to edit this assessment (requires vrm.assessment.edit)', 'row' => null, 'assessment_id' => $assessment_id];
    }

    $guard = vrm_risk_items_assessment_edit_guard_message($db, $assessment_id);
    if ($guard !== null) {
        return ['ok' => false, 'message' => $guard, 'row' => null, 'assessment_id' => $assessment_id];
    }

    return ['ok' => true, 'message' => '', 'row' => $row, 'assessment_id' => $assessment_id];
}

/**
 * Delete one vendor_risk_items row (caller must run vrm_check_risk_item_edit_access first).
 *
 * @param array<string, mixed> $row
 * @return array{success: bool, message: string, assessment_id: int}
 */
function vrm_execute_vendor_risk_item_delete(mysqli $db, int $user_id, array $row): array
{
    $risk_item_id = (int) ($row['id'] ?? 0);
    $assessment_id = (int) ($row['assessment_id'] ?? 0);

    error_log(sprintf(
        '[VRM] delete risk item id=%d assessment_id=%d user_id=%d',
        $risk_item_id,
        $assessment_id,
        $user_id
    ));

    $stmt = mysqli_prepare($db, 'DELETE FROM vendor_risk_items WHERE id = ? AND assessment_id = ?');
    if ($stmt === false) {
        return ['success' => false, 'message' => 'Failed to prepare delete: ' . mysqli_error($db), 'assessment_id' => $assessment_id];
    }
    mysqli_stmt_bind_param($stmt, 'ii', $risk_item_id, $assessment_id);

    if (!mysqli_stmt_execute($stmt)) {
        $err = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);

        return ['success' => false, 'message' => 'Failed to delete risk item: ' . $err, 'assessment_id' => $assessment_id];
    }

    $affected = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);

    if ($affected < 1) {
        return ['success' => false, 'message' => 'Risk item not found or already deleted', 'assessment_id' => $assessment_id];
    }

    if (function_exists('log_audit_event') && function_exists('vrm_pick_allowed_fields') && function_exists('vrm_risk_item_allowed_fields')) {
        require_once(realpath(__DIR__ . '/vrm_audit.php'));
        log_audit_event(
            $user_id,
            'vendor_risk_item_delete',
            'vendor_risk_item',
            $risk_item_id,
            vrm_pick_allowed_fields($row, vrm_risk_item_allowed_fields()),
            null
        );
    }

    return ['success' => true, 'message' => 'Risk item deleted successfully', 'assessment_id' => $assessment_id];
}

/**
 * Delete with RBAC + Draft guard (safe for HTML and JSON callers).
 *
 * @return array{success: bool, message: string, assessment_id: int}
 */
function vrm_delete_vendor_risk_item(mysqli $db, int $user_id, int $risk_item_id): array
{
    $access = vrm_check_risk_item_edit_access($db, $user_id, $risk_item_id);
    if (!$access['ok'] || $access['row'] === null) {
        return [
            'success' => false,
            'message' => $access['message'] ?: 'Access denied',
            'assessment_id' => $access['assessment_id'],
        ];
    }

    return vrm_execute_vendor_risk_item_delete($db, $user_id, $access['row']);
}

/**
 * HTML form POST delete handler (risk_assessment.php). Redirects on success/failure.
 *
 * @return never
 */
function vrm_handle_risk_item_delete_post(int $assessment_id): void
{
    vrm_ensure_session_for_vrm();

    $user_id = (int) ($_SESSION['uid'] ?? 0);
    $risk_item_id = vrm_sanitize_int($_POST['risk_item_id'] ?? 0, 1);
    $assessment_id = vrm_sanitize_int($_POST['assessment_id'] ?? $assessment_id, 1);

    error_log(sprintf(
        '[VRM DELETE POST] uid=%d risk_item_id=%d assessment_id=%d has_delete_flag=%s',
        $user_id,
        $risk_item_id,
        $assessment_id,
        !empty($_POST['delete_risk_item']) ? 'yes' : 'no'
    ));

    if ($user_id <= 0) {
        vrm_delete_flash_redirect('bad', 'Not authenticated. Please log in again.', '../index.php');
    }

    if (!vrm_validate_post_csrf($_POST['csrf_token'] ?? null)) {
        error_log('[VRM DELETE POST] CSRF validation failed for uid=' . $user_id);
        vrm_delete_flash_redirect(
            'bad',
            'Invalid CSRF token. Please reload the page (Ctrl+Shift+R) and try again.',
            'risk_assessment.php?id=' . max(1, $assessment_id)
        );
    }

    if ($risk_item_id <= 0 || $assessment_id <= 0) {
        vrm_delete_flash_redirect('bad', 'Invalid risk item or assessment id.', 'vendors.php#assessments');
    }

    $db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    if ($db === false) {
        vrm_delete_flash_redirect('bad', 'Database connection failed.', 'risk_assessment.php?id=' . $assessment_id);
    }

    $result = vrm_delete_vendor_risk_item($db, $user_id, $risk_item_id);
    mysqli_close($db);

    if (!empty($result['success'])) {
        error_log('[VRM DELETE POST] SUCCESS risk_item_id=' . $risk_item_id);
        vrm_delete_flash_redirect(
            'good',
            $result['message'],
            'risk_assessment.php?id=' . (int) ($result['assessment_id'] ?: $assessment_id)
        );
    }

    error_log('[VRM DELETE POST] FAILED: ' . ($result['message'] ?? 'unknown'));
    vrm_delete_flash_redirect(
        'bad',
        $result['message'] ?? 'Delete failed',
        'risk_assessment.php?id=' . ($result['assessment_id'] ?: $assessment_id)
    );
}
