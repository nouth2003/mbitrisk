<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/authenticate.php'));
require_once(realpath(__DIR__ . '/../includes/permissions.php'));
require_once(realpath(__DIR__ . '/../includes/risk_approval.php'));
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));

add_security_headers();

$permissions = [
    'check_access' => true,
    'check_riskmanagement' => true,
];
add_session_check($permissions);

include_csrf_magic();

// @phan-suppress-next-line SecurityCheck-PathTraversal
require_once(language_file());

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../index.php');
    exit(0);
}

$id = isset($_POST['id']) && is_numeric($_POST['id']) ? (int)$_POST['id'] : 0;
$approval_action = isset($_POST['approval_action']) ? trim((string)$_POST['approval_action']) : '';
$comments = isset($_POST['comments']) ? trim((string)$_POST['comments']) : null;
$user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;

if (!risk_is_valid_display_risk_id($id) || $user_id <= 0 || !in_array($approval_action, ['submit', 'approve', 'reject'], true)) {
    set_alert(true, 'bad', $lang['ThereWasAProblem'] ?? 'There was a problem with your request.');
    header('Location: ' . (risk_is_valid_display_risk_id($id) ? get_risk_url_relative($id) : '../index.php'));
    exit(0);
}

if (!check_risk_access_permission($id)) {
    set_alert(true, 'bad', $lang['NoPermission'] ?? 'You do not have permission to perform this action.');
    header('Location: ' . (isset($_SESSION['workflow_start']) ? $_SESSION['workflow_start'] : '../index.php'));
    exit(0);
}

if (!risk_approval_columns_ready()) {
    set_alert(true, 'bad', 'Approval workflow is not available.');
    header('Location: ' . get_risk_url_relative($id));
    exit(0);
}

$risk_rows = get_risk_by_id($id);
if (empty($risk_rows[0])) {
    set_alert(true, 'bad', $lang['RiskIdDoesNotExist'] ?? 'Risk does not exist.');
    header('Location: ../index.php');
    exit(0);
}

$risk = $risk_rows[0];
$result = ['success' => false, 'message' => $lang['ThereWasAProblem'] ?? 'Request failed.'];

switch ($approval_action) {
    case 'submit':
        if (!has_permission('modify_risks') && (int)($risk['owner'] ?? 0) !== $user_id) {
            set_alert(true, 'bad', $lang['NoPermission'] ?? 'You do not have permission to submit this risk.');
            header('Location: ' . get_risk_url_relative($id));
            exit(0);
        }
        $result = submit_for_approval($id, $user_id, $comments ?: null);
        break;

    case 'approve':
        $level = risk_approval_pending_level($risk);
        if ($level <= 0 || !can_approve($user_id, $level, $risk)) {
            set_alert(true, 'bad', $lang['NoPermission'] ?? 'You are not authorized to approve at this level.');
            header('Location: ' . get_risk_url_relative($id));
            exit(0);
        }
        $result = approve_risk($id, $user_id, $comments ?: null);
        break;

    case 'reject':
        if ($comments === null || $comments === '') {
            set_alert(true, 'bad', $lang['CommentRequired'] ?? 'A comment is required when rejecting a risk.');
            header('Location: ' . get_risk_url_relative($id));
            exit(0);
        }
        $level = risk_approval_pending_level($risk);
        if ($level <= 0 || !can_approve($user_id, $level, $risk)) {
            set_alert(true, 'bad', $lang['NoPermission'] ?? 'You are not authorized to reject at this level.');
            header('Location: ' . get_risk_url_relative($id));
            exit(0);
        }
        $result = reject_risk($id, $user_id, $comments);
        break;
}

if (!empty($result['success'])) {
    $messages = [
        'submit' => $lang['ApprovalSubmittedSuccess'] ?? 'Risk submitted for approval.',
        'approve' => $lang['ApprovalApprovedSuccess'] ?? 'Risk approved successfully.',
        'reject' => $lang['ApprovalRejectedSuccess'] ?? 'Risk rejected.',
    ];
    if ($approval_action === 'approve' && !empty($result['message'])) {
        $messages['approve'] = $result['message'];
    } elseif (
        $approval_action === 'approve'
        && strtolower((string)($result['approval_status'] ?? '')) === RISK_APPROVAL_STATUS_PENDING
    ) {
        $next_level = (int)($result['approval_level'] ?? 0);
        $messages['approve'] = $next_level > 0
            ? ('Approved; pending level ' . $next_level . '.')
            : ('Your approval was recorded; risk is still pending.');
    }
    set_alert(true, 'good', $messages[$approval_action] ?? 'Action completed.');
} else {
    set_alert(true, 'bad', $result['message'] ?? ($lang['ThereWasAProblem'] ?? 'Request failed.'));
}

header('Location: ' . get_risk_url_relative($id));
exit(0);
