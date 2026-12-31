<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/require_pending_approvals.php'));
require_once(realpath(__DIR__ . '/../includes/permissions.php'));

include_csrf_magic();

// @phan-suppress-next-line SecurityCheck-PathTraversal
require_once(language_file());

/**
 * @param array<string, mixed> $payload
 */
function approval_action_respond_error(array $payload, int $status = 500): void
{
    if (approval_action_wants_json()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }

    global $lang;
    $message = (string)($payload['error'] ?? ($lang['ThereWasAProblem'] ?? 'Request failed.'));
    set_alert(true, 'bad', $message);
    header('Location: ' . risk_approval_dashboard_redirect_url());
    exit;
}

function approval_action_wants_json(): bool
{
    if (!empty($_POST['format']) && $_POST['format'] === 'json') {
        return true;
    }

    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    if (stripos($accept, 'application/json') !== false) {
        return true;
    }

    $requested_with = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
    return stripos($requested_with, 'xmlhttprequest') !== false;
}

/**
 * @return string[]
 */
function approval_action_normalize_bulk_ids($raw_ids): array
{
    if (!is_array($raw_ids)) {
        return [];
    }

    $ids = [];
    foreach ($raw_ids as $raw_id) {
        if (!is_numeric($raw_id)) {
            continue;
        }
        $display_id = (int)$raw_id;
        if (risk_is_valid_display_risk_id($display_id)) {
            $ids[] = $display_id;
        }
    }

    return array_values(array_unique($ids));
}

function approval_action_approve_success_message(array $result): string
{
    global $lang;

    if (!empty($result['message'])) {
        return (string)$result['message'];
    }

    if (strtolower((string)($result['approval_status'] ?? '')) === RISK_APPROVAL_STATUS_PENDING) {
        $next_level = (int)($result['approval_level'] ?? 0);

        return $next_level > 0
            ? ('Approved; pending level ' . $next_level . '.')
            : ('Your approval was recorded; risk is still pending.');
    }

    return $lang['ApprovalApprovedSuccess'] ?? 'Risk approved successfully.';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . risk_approval_pending_page_path());
    exit(0);
}

try {
    $approval_action = isset($_POST['approval_action']) ? trim((string)$_POST['approval_action']) : '';
    $comments = isset($_POST['comments']) ? trim((string)$_POST['comments']) : null;
    $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    $redirect = risk_approval_dashboard_redirect_url();

    if ($user_id <= 0) {
        throw new RuntimeException('User session is not available');
    }

    if (!in_array($approval_action, ['submit', 'approve', 'reject', 'bulk_approve', 'bulk_submit'], true)) {
        throw new RuntimeException('Invalid approval action');
    }

    if (!risk_approval_columns_ready()) {
        throw new RuntimeException('Approval workflow is not available');
    }

    if ($approval_action === 'bulk_approve' || $approval_action === 'bulk_submit') {
        $ids = approval_action_normalize_bulk_ids($_POST['ids'] ?? []);
        if (empty($ids)) {
            $empty_msg = $approval_action === 'bulk_submit'
                ? ($lang['NoRisksSelected'] ?? 'No risks selected for submission.')
                : ($lang['NoRisksSelected'] ?? 'No risks selected for approval.');
            throw new RuntimeException($empty_msg);
        }

        $succeeded = 0;
        $failed = [];

        foreach ($ids as $display_id) {
            if ($approval_action === 'bulk_submit') {
                $result = risk_approval_dashboard_process_submit($display_id, $user_id, $comments ?: null);
            } else {
                $result = risk_approval_dashboard_process_approve($display_id, $user_id, $comments ?: null);
            }

            if (!empty($result['success'])) {
                $succeeded++;
                continue;
            }
            $failed[] = $display_id . ': ' . ($result['message'] ?? 'Failed');
        }

        if ($succeeded === 0) {
            throw new RuntimeException(implode('; ', $failed) ?: ($lang['ThereWasAProblem'] ?? 'Request failed.'));
        }

        if ($approval_action === 'bulk_submit') {
            $message = str_replace('%d', (string)$succeeded, $lang['ApprovalBulkSubmittedSuccess'] ?? 'Submitted %d risk(s) for approval.');
        } else {
            $message = str_replace('%d', (string)$succeeded, $lang['ApprovalBulkApprovedSuccess'] ?? 'Approved %d risk(s) successfully.');
        }
        if ($failed) {
            $message .= ' ' . count($failed) . ' failed.';
            $message .= ' ' . implode('; ', array_slice($failed, 0, 3));
        }

        if (approval_action_wants_json()) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => true,
                'action' => $approval_action,
                'succeeded' => $succeeded,
                'failed' => $failed,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        set_alert(true, $failed ? 'bad' : 'good', $message);
        header('Location: ' . $redirect);
        exit;
    }

    $id = isset($_POST['id']) && is_numeric($_POST['id']) ? (int)$_POST['id'] : 0;

    if (!risk_is_valid_display_risk_id($id)) {
        throw new RuntimeException('Missing or invalid risk id');
    }

    if (in_array($approval_action, ['approve', 'reject'], true)) {
        if (!is_user_approver($user_id, $id)) {
            approval_action_respond_error([
                'error' => $lang['NoPermission'] ?? 'You do not have permission to perform this action.',
            ], 403);
        }
    } elseif (!check_risk_access_permission($id)) {
        approval_action_respond_error([
            'error' => $lang['NoPermission'] ?? 'You do not have permission to perform this action.',
        ], 403);
    }

    $risk_rows = get_risk_by_id($id);
    if (empty($risk_rows[0])) {
        throw new RuntimeException($lang['RiskIdDoesNotExist'] ?? 'Risk not found');
    }

    $risk = $risk_rows[0];

    $result = ['success' => false, 'message' => $lang['ThereWasAProblem'] ?? 'Request failed.'];

    switch ($approval_action) {
        case 'submit':
            $result = risk_approval_dashboard_process_submit($id, $user_id, $comments ?: null);
            break;

        case 'approve':
            $result = risk_approval_dashboard_process_approve($id, $user_id, $comments ?: null);
            break;

        case 'reject':
            if ($comments === null || $comments === '') {
                throw new RuntimeException($lang['CommentRequired'] ?? 'A comment is required when rejecting a risk.');
            }

            $level = risk_approval_pending_level($risk);
            if ($level <= 0) {
                throw new RuntimeException('Risk is not pending approval at any level');
            }

            if (!is_user_approver($user_id, $id)) {
                approval_action_respond_error([
                    'error' => $lang['NoPermission'] ?? 'You are not authorized to reject at this level.',
                    'level' => $level,
                ], 403);
            }

            $result = reject_risk($id, $user_id, $comments);
            break;
    }

    if (empty($result['success'])) {
        throw new RuntimeException($result['message'] ?? ($lang['ThereWasAProblem'] ?? 'Request failed.'));
    }

    if (approval_action_wants_json()) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => true,
            'action' => $approval_action,
            'result' => $result,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $messages = [
        'submit' => $lang['ApprovalSubmittedSuccess'] ?? 'Risk submitted for approval.',
        'approve' => approval_action_approve_success_message($result),
        'reject' => $lang['ApprovalRejectedSuccess'] ?? 'Risk rejected.',
    ];
    set_alert(true, 'good', $messages[$approval_action] ?? 'Action completed.');
    header('Location: ' . $redirect);
    exit;
} catch (Throwable $e) {
    error_log(sprintf(
        'Approval action failed: %s in %s:%d',
        $e->getMessage(),
        $e->getFile(),
        $e->getLine()
    ));

    approval_action_respond_error([
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
}
