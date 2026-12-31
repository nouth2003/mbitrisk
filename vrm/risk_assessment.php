<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    if (!defined('IN_SIMPLERISK')) {
        define('IN_SIMPLERISK', true);
    }

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_ui_access.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_api_security.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_rbac.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_risk_item_delete.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_signed_documents.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_assignment_workflow.php'));
    require_once(realpath(__DIR__ . '/lib/VrmWorkflowService.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_workflow_logs.php'));

    vrm_page_require_module_access('vendors.php');
    vrm_ensure_session_for_vrm();

    $assessmentId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    if ($assessmentId <= 0 && isset($_POST['assessment_id'])) {
        $assessmentId = (int) $_POST['assessment_id'];
    }

    // Server-side delete (POST form) — works without JavaScript; RBAC + CSRF enforced.
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !empty($_POST['delete_risk_item'])) {
        error_log('[VRM DELETE POST] ' . json_encode($_POST, JSON_UNESCAPED_UNICODE));
        vrm_handle_risk_item_delete_post($assessmentId);
    }

    if ($assessmentId <= 0) {
        set_alert(true, 'bad', 'Thiếu mã đánh giá (assessment). Vui lòng mở từ trang Vendors → Assessments (URL dạng risk_assessment.php?id=...).');
        header('Location: vendors.php');
        exit;
    }

    require_once(realpath(__DIR__ . '/includes/vrm_lang.php'));

    // Load assessment before rendering (mysqli: db_open() returns PDO elsewhere in the app)
    $db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    if ($db === false) {
        set_alert(true, 'bad', 'Không kết nối được cơ sở dữ liệu.');
        header('Location: vendors.php');
        exit;
    }
    $assessmentId = (int) $assessmentId;
    $query = "SELECT a.*, v.name as vendor_name, u.name as requested_by_name 
             FROM vendor_risk_assessments a 
             LEFT JOIN vendors v ON a.vendor_id = v.id 
             LEFT JOIN `user` u ON a.requested_by = u.value 
             WHERE a.id = ?";
    $stmt = mysqli_prepare($db, $query);
    if ($stmt === false) {
        mysqli_close($db);
        set_alert(true, 'bad', 'Lỗi truy vấn đánh giá.');
        header('Location: vendors.php');
        exit;
    }
    mysqli_stmt_bind_param($stmt, "i", $assessmentId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $assessment = mysqli_fetch_assoc($result);

    if (!$assessment) {
        mysqli_close($db);
        set_alert(true, 'bad', 'Không tìm thấy đánh giá với ID #' . $assessmentId . '.');
        header('Location: vendors.php');
        exit;
    }

    $assessment = vrm_assessment_load_context($db, $assessment);
    $vrm_current_user_id = (int) ($_SESSION['uid'] ?? 0);
    if (!$assessment || !rbac_can_access_vrm_assessment($vrm_current_user_id, $assessment)) {
        mysqli_close($db);
        set_alert(true, 'bad', 'Bạn không có quyền xem đánh giá này (ID #' . $assessmentId . ').');
        header('Location: vendors.php');
        exit;
    }

    render_header_and_sidebar(['tabs:logic', 'easyui', 'datatables', 'datatables:rowgroup', 'datatables:rowreorder', 'select2', 'multiselect', 'CUSTOM:common.js', 'CUSTOM:vrm_helpers.js'], []);

    // CSRF after session is established by render_header (must match API session on delete).
    $vrm_csrf_token = vrm_csrf_token();

    $vrm_can_edit_assessment = rbac_can_edit_vrm_assessment($vrm_current_user_id, $assessment);
    $vrm_can_submit_assessment = rbac_can_submit_vrm_assessment($vrm_current_user_id, $assessment);

    $vrm_default_risk_owner = trim((string) ($assessment['requested_by_name'] ?? ''));
    if ($vrm_default_risk_owner === '') {
        if (!empty($_SESSION['name'])) {
            $vrm_default_risk_owner = (string) $_SESSION['name'];
        } elseif (!empty($_SESSION['user'])) {
            $vrm_default_risk_owner = (string) $_SESSION['user'];
        }
    }

    $vrm_default_coordinator_team_id = 0;
    $vrm_default_coordinator_team_name = '';
    $vrm_default_team_stmt = mysqli_prepare($db, 'SELECT `value`, `name` FROM `team` WHERE `name` = ? LIMIT 1');
    if ($vrm_default_team_stmt) {
        $vrm_default_team_label = 'Phòng Quản lý đầu tư và đối tác - CIO';
        mysqli_stmt_bind_param($vrm_default_team_stmt, 's', $vrm_default_team_label);
        mysqli_stmt_execute($vrm_default_team_stmt);
        $vrm_default_team_res = mysqli_stmt_get_result($vrm_default_team_stmt);
        $vrm_default_team_row = $vrm_default_team_res ? mysqli_fetch_assoc($vrm_default_team_res) : null;
        mysqli_stmt_close($vrm_default_team_stmt);
        if ($vrm_default_team_row) {
            $vrm_default_coordinator_team_id = (int) $vrm_default_team_row['value'];
            $vrm_default_coordinator_team_name = (string) $vrm_default_team_row['name'];
        }
    }

    $vrm_assessment_status = (string) ($assessment['status'] ?? '');
    if (!function_exists('vrm_assessment_status_allows_item_edit')) {
        require_once(realpath(__DIR__ . '/includes/vrm_assessment_lifecycle.php'));
    }
    $vrm_risk_items_editable = $vrm_can_edit_assessment
        && vrm_assessment_status_allows_item_edit($vrm_assessment_status);
    $vrm_signed_document = vrm_get_signed_document($assessmentId);
    $vrm_can_link_signed_document = rbac_can_save_signed_vrm_document($vrm_current_user_id, $assessment)
        && in_array($vrm_assessment_status, ['Approved', 'FINAL_APPROVED', 'Signed'], true)
        && $vrm_signed_document === null;

    $vrm_assignment_state = vrm_get_assignment_workflow_state($db, $assessmentId);
    $vrm_tl_row = is_array($vrm_assignment_state['team_leader'] ?? null) ? $vrm_assignment_state['team_leader'] : null;
    $vrm_rev_row = is_array($vrm_assignment_state['reviewer'] ?? null) ? $vrm_assignment_state['reviewer'] : null;
    $vrm_assign_user_ids = array_values(array_unique(array_filter([
        (int) ($assessment['requested_by'] ?? 0),
        (int) ($vrm_tl_row['assigned_user_id'] ?? 0),
        (int) ($vrm_rev_row['assigned_user_id'] ?? 0),
    ])));
    $vrm_assign_user_names = [];
    if ($vrm_assign_user_ids !== []) {
        $in = implode(',', array_map('intval', $vrm_assign_user_ids));
        $uq = mysqli_query($db, "SELECT `value` AS id, `name` FROM `user` WHERE `value` IN ({$in})");
        if ($uq) {
            while ($ur = mysqli_fetch_assoc($uq)) {
                $vrm_assign_user_names[(int) $ur['id']] = (string) $ur['name'];
            }
        }
    }
    $vrm_owner_name = $vrm_assign_user_names[(int) ($assessment['requested_by'] ?? 0)]
        ?? (string) ($assessment['requested_by_name'] ?? '—');
    $vrm_tl_uid = (int) ($vrm_tl_row['assigned_user_id'] ?? 0);
    $vrm_rev_uid = (int) ($vrm_rev_row['assigned_user_id'] ?? 0);
    $vrm_tl_name = $vrm_tl_uid > 0 ? ($vrm_assign_user_names[$vrm_tl_uid] ?? ('User #' . $vrm_tl_uid)) : '—';
    $vrm_rev_name = $vrm_rev_uid > 0 ? ($vrm_assign_user_names[$vrm_rev_uid] ?? ('User #' . $vrm_rev_uid)) : '—';
    $vrm_tl_status = (string) ($vrm_tl_row['status'] ?? '');
    $vrm_rev_status = (string) ($vrm_rev_row['status'] ?? '');

    // Heal stuck handoff: reviewer already COMPLETED but assessment never left
    // REVIEW_IN_PROGRESS / IN_REVIEW (missed submit / lifecycle). Advance so TL
    // sees Approve / Return instead of a silent Review In Progress screen.
    if (in_array($vrm_assessment_status, ['REVIEW_IN_PROGRESS', 'IN_REVIEW', 'Under_Review'], true)
        && $vrm_rev_status === 'COMPLETED'
        && $vrm_tl_uid > 0
    ) {
        if (!function_exists('vrm_assessment_set_status')) {
            require_once(realpath(__DIR__ . '/includes/vrm_assessment_lifecycle.php'));
        }
        $healed = vrm_assessment_set_status(
            $db,
            $assessmentId,
            VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL,
            ['REVIEW_IN_PROGRESS', 'IN_REVIEW', 'Under_Review', 'PENDING_TEAM_LEADER_APPROVAL']
        );
        if ($healed) {
            if (!function_exists('vrm_seed_team_leader_final_approval_step')) {
                require_once(realpath(__DIR__ . '/includes/vrm_approval_steps.php'));
            }
            $healCtx = vrm_assessment_load_context($db, $assessmentId) ?? $assessment;
            try {
                vrm_seed_team_leader_final_approval_step($db, $assessmentId, is_array($healCtx) ? $healCtx : null, $vrm_tl_uid);
            } catch (Throwable $e) {
                error_log('[VRM] heal seed TL step failed aid=' . $assessmentId . ' ' . $e->getMessage());
            }
            if (function_exists('vrm_notify_final_approval_user')) {
                vrm_notify_final_approval_user(
                    $vrm_tl_uid,
                    $vrm_current_user_id,
                    $assessmentId,
                    (string) ($assessment['assessment_name'] ?? ''),
                    'Review submitted for Team Leader approval',
                    date('Y-m-d H:i:s')
                );
            }
            $vrm_assessment_status = VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL;
            $assessment['status'] = VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL;
            error_log('[VRM] healed stuck review→pending TL approval aid=' . $assessmentId);
        }
    }

    $vrm_assignment_status_label = $vrm_rev_status !== '' ? $vrm_rev_status : ($vrm_tl_status !== '' ? $vrm_tl_status : 'UNASSIGNED');
    if ($vrm_assessment_status === 'PENDING_TEAM_LEADER_APPROVAL') {
        $vrm_assignment_status_label = ($vrm_tl_uid > 0 && $vrm_tl_uid === $vrm_current_user_id)
            ? vrm_lang('VrmStatusPendingTlApprovalShort', 'PENDING YOUR APPROVAL')
            : vrm_lang('VrmAwaitingTeamLeaderApproval', 'Awaiting Team Leader approval');
    } elseif ($vrm_assessment_status === 'FINAL_APPROVED') {
        $vrm_assignment_status_label = vrm_lang('VrmStatusFinalApprovedShort', 'FINAL APPROVED');
    } elseif (in_array($vrm_assessment_status, ['REVIEW_IN_PROGRESS', 'Under_Review'], true)) {
        $vrm_assignment_status_label = vrm_lang('VrmStatusReviewInProgressShort', 'WAITING FOR REVIEWER SUBMIT');
    }
    if (!function_exists('vrm_workflow_status_label')) {
        require_once(realpath(__DIR__ . '/includes/vrm_workflow_logs.php'));
    }
    $vrm_status_display = vrm_workflow_status_label($vrm_assessment_status);

    $vrm_assign_blocked = vrm_assessment_is_approved_or_later($vrm_assessment_status)
        || vrm_assessment_is_pending_approval_status($vrm_assessment_status)
        || $vrm_assessment_status === 'Rejected';

    // Phase 11.6 — actor-staged capabilities (Owner → TL → Reviewer → TL final).
    $vrm_tl_active = in_array($vrm_tl_status, ['ASSIGNED', 'ACCEPTED', 'IN_PROGRESS'], true);
    $vrm_can_send_to_team_leader = function_exists('rbac_can_send_to_vrm_team_leader')
        && rbac_can_send_to_vrm_team_leader($vrm_current_user_id, $assessment)
        && in_array($vrm_assessment_status, ['ASSIGNED_TO_TEAM_LEADER', 'Draft', 'Assigned'], true)
        && $vrm_tl_uid > 0
        && $vrm_tl_active;
    $vrm_can_assign_reviewer = rbac_can_assign_vrm_reviewer($vrm_current_user_id, $assessment)
        && !$vrm_assign_blocked
        && in_array($vrm_assessment_status, ['IN_REVIEW', 'REVIEW_IN_PROGRESS'], true);
    // Phase 11.9 — TL-only UX helper while waiting for Owner send (does not change button gates).
    $vrm_show_tl_waiting_for_owner_send = $vrm_assessment_status === 'ASSIGNED_TO_TEAM_LEADER'
        && $vrm_tl_active
        && $vrm_tl_uid > 0
        && $vrm_tl_uid === $vrm_current_user_id
        && (int) ($assessment['requested_by'] ?? 0) !== $vrm_current_user_id;
    // After reviewer Submit Review — make next TL action obvious on the assessment page.
    $vrm_show_tl_action_required = $vrm_assessment_status === 'PENDING_TEAM_LEADER_APPROVAL'
        && $vrm_tl_uid > 0
        && $vrm_tl_uid === $vrm_current_user_id
        && $vrm_tl_active;
    $vrm_show_pending_tl_banner = $vrm_assessment_status === 'PENDING_TEAM_LEADER_APPROVAL';
    // TL viewing Review In Progress — Approve is not available until Step 3 Submit.
    $vrm_show_tl_waiting_for_reviewer_submit = in_array($vrm_assessment_status, ['REVIEW_IN_PROGRESS', 'IN_REVIEW', 'Under_Review'], true)
        && $vrm_tl_uid > 0
        && $vrm_tl_uid === $vrm_current_user_id
        && $vrm_tl_active
        && in_array($vrm_rev_status, ['ASSIGNED', 'ACCEPTED', 'IN_PROGRESS', ''], true);
    $vrm_review_status_ok = in_array(
        $vrm_assessment_status,
        ['REVIEW_IN_PROGRESS', 'IN_REVIEW', 'Assigned', 'Under_Review', 'ASSIGNED_TO_TEAM_LEADER'],
        true
    );
    $vrm_can_review_actions = rbac_can_review_vrm_assessment($vrm_current_user_id, $assessment)
        && $vrm_review_status_ok
        && in_array($vrm_rev_status, ['ASSIGNED', 'ACCEPTED', 'IN_PROGRESS'], true);
    $vrm_can_start_review = $vrm_can_review_actions && in_array($vrm_rev_status, ['ASSIGNED', 'ACCEPTED'], true);
    $vrm_can_complete_review = $vrm_can_review_actions
        && in_array($vrm_rev_status, ['ASSIGNED', 'ACCEPTED', 'IN_PROGRESS'], true);
    // Phase 11.5 — TL final approve (replaces generic Send Approval on Phase 11 path).
    $vrm_can_final_approve = function_exists('rbac_can_vrm_review_approval')
        && rbac_can_vrm_review_approval($vrm_current_user_id, $assessment)
        && $vrm_assessment_status === 'PENDING_TEAM_LEADER_APPROVAL';
    // Legacy Phase 9 only: Review_Completed → send_for_approval. Hidden on Phase 11 statuses.
    $vrm_can_send_approval = rbac_can_submit_vrm_assessment_review($vrm_current_user_id, $assessment)
        && $vrm_assessment_status === 'Review_Completed'
        && ($vrm_rev_status === '' || $vrm_rev_status === 'COMPLETED' || $vrm_rev_status === 'RETURNED');
    if ($vrm_assessment_status === 'PENDING_TEAM_LEADER_APPROVAL') {
        // Phase 11 — only active Team Leader may return to reviewer.
        $vrm_can_return_review = function_exists('rbac_can_vrm_review_approval')
            && rbac_can_vrm_review_approval($vrm_current_user_id, $assessment);
    } elseif ($vrm_tl_active
        || in_array($vrm_assessment_status, ['IN_REVIEW', 'REVIEW_IN_PROGRESS', 'ASSIGNED_TO_TEAM_LEADER'], true)
    ) {
        // Phase 11 path (active TL or Phase 11 statuses): reviewer must Submit Review.
        // Return is only for TL after PENDING_TEAM_LEADER_APPROVAL — not a "hand back" action.
        $vrm_can_return_review = false;
    } else {
        // Legacy Under_Review / Assigned path without Team Leader assignment.
        $vrm_can_return_review = (
                rbac_can_assign_vrm_reviewer($vrm_current_user_id, $assessment)
                || rbac_can_review_vrm_assessment($vrm_current_user_id, $assessment)
            )
            && in_array($vrm_rev_status, ['ASSIGNED', 'ACCEPTED', 'IN_PROGRESS', 'COMPLETED'], true)
            && !$vrm_assign_blocked;
    }

    $vrm_workflow_stage = 'owner';
    if (in_array($vrm_assessment_status, ['FINAL_APPROVED', 'Approved', 'Signed'], true)) {
        $vrm_workflow_stage = 'complete';
    } elseif (in_array($vrm_assessment_status, ['PENDING_TEAM_LEADER_APPROVAL', 'Pending_Approval', 'Submitted'], true)) {
        $vrm_workflow_stage = 'final_approval';
    } elseif (in_array($vrm_assessment_status, ['REVIEW_IN_PROGRESS', 'Under_Review'], true)) {
        $vrm_workflow_stage = 'reviewer';
    } elseif ($vrm_assessment_status === 'IN_REVIEW') {
        // Sent to TL — TL assigns reviewer (or reviewer already mid-cycle).
        $vrm_workflow_stage = $vrm_rev_uid > 0 ? 'reviewer' : 'team_leader';
    } elseif (in_array($vrm_assessment_status, ['ASSIGNED_TO_TEAM_LEADER', 'Review_Completed'], true)) {
        $vrm_workflow_stage = 'team_leader';
    } elseif ($vrm_assessment_status === 'Assigned' && $vrm_tl_uid > 0 && $vrm_rev_uid <= 0) {
        $vrm_workflow_stage = 'team_leader';
    } elseif ($vrm_assessment_status === 'Assigned' && $vrm_rev_uid > 0) {
        $vrm_workflow_stage = 'reviewer';
    }

    $vrm_workflow_stage_label = match ($vrm_workflow_stage) {
        'team_leader' => vrm_lang('VrmWorkflowStageTeamLeader', 'Team Leader'),
        'reviewer' => vrm_lang('VrmWorkflowStageReviewer', 'Reviewer'),
        'final_approval' => vrm_lang('VrmWorkflowStageFinalApproval', 'Final Approval'),
        'complete' => vrm_lang('VrmWorkflowStageComplete', 'Complete'),
        default => vrm_lang('VrmWorkflowStageOwner', 'Owner'),
    };

    if (!function_exists('vrm_assessment_versions_table_ready')) {
        require_once(realpath(__DIR__ . '/includes/vrm_assessment_versioning.php'));
    }
    $vrm_current_version_no = (int) ($assessment['current_version_no'] ?? 1);
    if ($vrm_current_version_no <= 0) {
        $vrm_current_version_no = 1;
    }
    $vrm_can_reopen = in_array($vrm_assessment_status, ['FINAL_APPROVED', 'Approved'], true)
        && $vrm_signed_document === null
        && function_exists('rbac_can_reopen_vrm_assessment')
        && rbac_can_reopen_vrm_assessment($vrm_current_user_id, $assessment);

    $vrm_risk_item_count = vrm_assessment_risk_item_count($db, $assessmentId);

    // Phase 12.1 — drive primary workflow gates from VrmWorkflowService (status + role).
    $vrm_wf_allowed_actions = VrmWorkflowService::allowedActions($db, $assessment, $vrm_current_user_id);
    $vrm_wf_allowed_assign_tl = in_array(VrmWorkflowService::ACTION_ASSIGN_TEAM_LEADER, $vrm_wf_allowed_actions, true);
    $vrm_can_assign_team_leader = $vrm_wf_allowed_assign_tl && $vrm_risk_item_count > 0;
    $vrm_show_add_risk_before_assign_tl = $vrm_wf_allowed_assign_tl && $vrm_risk_item_count <= 0;
    $vrm_can_send_to_team_leader = in_array(VrmWorkflowService::ACTION_SEND_TO_TEAM_LEADER, $vrm_wf_allowed_actions, true);
    $vrm_can_assign_reviewer = in_array(VrmWorkflowService::ACTION_ASSIGN_REVIEWER, $vrm_wf_allowed_actions, true);
    $vrm_can_complete_review = in_array(VrmWorkflowService::ACTION_SUBMIT_REVIEW, $vrm_wf_allowed_actions, true)
        && $vrm_assessment_status === VRM_STATUS_REVIEW_IN_PROGRESS
        && $vrm_rev_uid > 0
        && $vrm_rev_uid === $vrm_current_user_id
        && $vrm_rev_status === 'IN_PROGRESS';
    $vrm_can_final_approve = in_array(VrmWorkflowService::ACTION_APPROVE, $vrm_wf_allowed_actions, true);
    $vrm_can_reopen = in_array(VrmWorkflowService::ACTION_REOPEN, $vrm_wf_allowed_actions, true)
        && $vrm_signed_document === null;
    // Keep Return aligned with Phase 12.1 final-approve gate (active TL only).
    if ($vrm_assessment_status === 'PENDING_TEAM_LEADER_APPROVAL') {
        $vrm_can_return_review = $vrm_can_final_approve;
    }

    $vrm_wf_debug = isset($_GET['vrm_wf_debug']) && (string) $_GET['vrm_wf_debug'] === '1';
    $vrm_wf_debug_allowed = $vrm_wf_debug && (
        rbac_can_admin_vrm($vrm_current_user_id)
        || (int) ($assessment['requested_by'] ?? 0) === $vrm_current_user_id
        || ($vrm_tl_uid > 0 && $vrm_tl_uid === $vrm_current_user_id)
    );

    // Phase 13 — step indicator + timeline (view already gated by rbac_can_access_vrm_assessment).
    vrm_workflow_logs_schema_ready($db);
    $vrm_wf_step_current = vrm_workflow_step_index($vrm_assessment_status);
    $vrm_timeline_limit = 50;
    $vrm_timeline_offset = max(0, (int) ($_GET['vrm_wf_offset'] ?? 0));
    $vrm_timeline_raw = vrm_get_workflow_logs($db, $assessmentId, $vrm_timeline_limit, $vrm_timeline_offset);
    $vrm_timeline_total = vrm_workflow_logs_count($db, $assessmentId);
    $vrm_timeline_items = [];
    foreach ($vrm_timeline_raw as $logRow) {
        $vrm_timeline_items[] = vrm_format_workflow_action($db, $logRow);
    }
    $vrm_timeline_has_more = ($vrm_timeline_offset + count($vrm_timeline_raw)) < $vrm_timeline_total;
    $vrm_wf_debug_logs = $vrm_wf_debug_allowed
        ? vrm_get_workflow_logs($db, $assessmentId, 20, 0)
        : [];
    // Phase 12 — Workflow action bar: map + canUserDo (gates from VrmWorkflowService).
    $vrm_workflow_step_order = [
        'send_to_tl',
        'assign_reviewer',
        'submit_review',
        'final_approve',
        'reopen',
    ];
    $vrm_workflow_map = [
        'Draft' => 'send_to_tl',
        'Assigned' => 'send_to_tl',
        'ASSIGNED_TO_TEAM_LEADER' => 'send_to_tl',
        'IN_REVIEW' => 'assign_reviewer',
        'REVIEW_IN_PROGRESS' => 'submit_review',
        'Under_Review' => 'assign_reviewer',
        'PENDING_TEAM_LEADER_APPROVAL' => 'final_approve',
        'Pending_Approval' => 'final_approve',
        'Submitted' => 'final_approve',
        'FINAL_APPROVED' => 'reopen',
        'Approved' => 'reopen',
        'Signed' => null,
        'Rejected' => null,
        'Review_Completed' => 'final_approve',
    ];
    $vrm_workflow_current_action = $vrm_workflow_map[$vrm_assessment_status] ?? null;
    // Draft without TL → highlight assign TL (secondary), current step still send when TL present.
    if (in_array($vrm_assessment_status, ['Draft', 'Assigned'], true) && $vrm_tl_uid <= 0) {
        $vrm_workflow_current_action = null;
    }
    $vrm_workflow_can_user_do = static function (string $action) use (
        $vrm_can_send_to_team_leader,
        $vrm_can_assign_reviewer,
        $vrm_can_complete_review,
        $vrm_can_final_approve,
        $vrm_can_reopen
    ): bool {
        return match ($action) {
            'send_to_tl' => $vrm_can_send_to_team_leader,
            'assign_reviewer' => $vrm_can_assign_reviewer,
            'submit_review' => $vrm_can_complete_review,
            'final_approve' => $vrm_can_final_approve,
            'reopen' => $vrm_can_reopen,
            default => false,
        };
    };
    $vrm_workflow_role_ok = [
        'send_to_tl' => function_exists('rbac_can_send_to_vrm_team_leader')
            && rbac_can_send_to_vrm_team_leader($vrm_current_user_id, $assessment),
        'assign_reviewer' => rbac_can_assign_vrm_reviewer($vrm_current_user_id, $assessment),
        'submit_review' => rbac_can_review_vrm_assessment($vrm_current_user_id, $assessment)
            && $vrm_assessment_status === VRM_STATUS_REVIEW_IN_PROGRESS
            && $vrm_rev_uid > 0
            && $vrm_rev_uid === $vrm_current_user_id
            && $vrm_rev_status === 'IN_PROGRESS',
        'final_approve' => function_exists('rbac_can_vrm_review_approval')
            && rbac_can_vrm_review_approval($vrm_current_user_id, $assessment),
        'reopen' => $vrm_tl_uid > 0 && $vrm_tl_uid === $vrm_current_user_id,
    ];
    $vrm_workflow_current_idx = $vrm_workflow_current_action !== null
        ? array_search($vrm_workflow_current_action, $vrm_workflow_step_order, true)
        : -1;
    if ($vrm_workflow_current_idx === false) {
        $vrm_workflow_current_idx = -1;
    }
    $vrm_workflow_status_past_final = in_array(
        $vrm_assessment_status,
        ['FINAL_APPROVED', 'Approved', 'Signed'],
        true
    );
    $vrm_workflow_bar = [];
    foreach ($vrm_workflow_step_order as $step_idx => $action_key) {
        $can_do = (bool) $vrm_workflow_can_user_do($action_key);
        $is_current = ($action_key === $vrm_workflow_current_action);
        $is_past = ($vrm_workflow_current_idx >= 0 && $step_idx < $vrm_workflow_current_idx)
            || ($vrm_workflow_status_past_final && $action_key !== 'reopen')
            || ($vrm_assessment_status === 'Signed' && $action_key === 'reopen' && !$can_do);
        // Past steps stay "done" even if the actor could still re-do them (e.g. TL
        // can still assign_reviewer during REVIEW_IN_PROGRESS). Otherwise Step 2
        // stays blue/"Assign Reviewer" and hides that Step 3 is the current work.
        if ($is_past && !$is_current) {
            $ui_state = 'done';
            $can_do = false;
        } elseif ($can_do) {
            $ui_state = 'active';
        } else {
            $ui_state = 'disabled';
        }
        $tooltip = '';
        if ($ui_state === 'disabled') {
            if (empty($vrm_workflow_role_ok[$action_key])) {
                $tooltip = match ($action_key) {
                    'send_to_tl' => vrm_lang(
                        'VrmWfTipSendRole',
                        'Only the Assessment Owner (or authorized coordinator) can send to the Team Leader.'
                    ),
                    'assign_reviewer' => vrm_lang(
                        'VrmWfTipAssignRole',
                        'Only the active Team Leader can assign a reviewer.'
                    ),
                    'submit_review' => vrm_lang(
                        'VrmWfTipSubmitRole',
                        'Only the assigned Reviewer can submit the review.'
                    ),
                    'final_approve' => vrm_lang(
                        'VrmWfTipApproveRole',
                        'Only the active Team Leader can give final approval.'
                    ),
                    'reopen' => vrm_lang(
                        'VrmWfTipReopenRole',
                        'Only the Team Leader of record can re-open this assessment.'
                    ),
                    default => vrm_lang('VrmWfTipNotAllowed', 'You are not allowed to perform this action.'),
                };
            } else {
                $tooltip = match ($action_key) {
                    'send_to_tl' => vrm_lang(
                        'VrmWfTipSendStatus',
                        'Available when a Team Leader is assigned and status is Assigned to Team Leader.'
                    ),
                    'assign_reviewer' => vrm_lang(
                        'VrmWfTipAssignStatus',
                        "Available when status is In Review (after Owner sends to Team Leader)."
                    ),
                    'submit_review' => vrm_lang(
                        'VrmWfTipSubmitStatus',
                        'Available when a reviewer is assigned and review is in progress.'
                    ),
                    'final_approve' => vrm_lang(
                        'VrmWfTipApproveStatus',
                        'Available when status is Pending Team Leader Approval.'
                    ),
                    'reopen' => $vrm_signed_document !== null
                        ? vrm_lang('VrmWfTipReopenSigned', 'Signed assessments cannot be re-opened.')
                        : vrm_lang(
                            'VrmWfTipReopenStatus',
                            'Available after the assessment is Final Approved (and not signed).'
                        ),
                    default => vrm_lang('VrmWfTipNotReady', 'This action is not available yet.'),
                };
            }
        } elseif ($ui_state === 'done') {
            $tooltip = vrm_lang('VrmWfTipDone', 'This step is complete.');
        }
        $vrm_workflow_bar[$action_key] = [
            'state' => $ui_state,
            'current' => $is_current,
            'can' => $can_do,
            'tooltip' => $tooltip,
        ];
    }
    $vrm_wf_submit_bar_active = ($vrm_workflow_bar['submit_review']['state'] ?? '') === 'active';
    $vrm_show_secondary_submit = $vrm_can_complete_review && !$vrm_wf_submit_bar_active;
    $vrm_wf_approve_bar_active = ($vrm_workflow_bar['final_approve']['state'] ?? '') === 'active';
    $vrm_show_secondary_approve = $vrm_can_final_approve && !$vrm_wf_approve_bar_active;

    if (!function_exists('vrm_list_risk_item_changes')) {
        require_once(realpath(__DIR__ . '/includes/vrm_risk_item_changes.php'));
    }
    $vrm_risk_item_changes = vrm_list_risk_item_changes($db, $assessmentId, 100);

    if (!function_exists('vrm_sla_get')) {
        require_once(realpath(__DIR__ . '/includes/vrm_assessment_sla.php'));
    }
    $vrm_sla = vrm_sla_get($db, $assessmentId);
    $vrm_sla_overdue = vrm_sla_is_overdue($vrm_sla, $vrm_assessment_status);
    $vrm_sla_metrics = vrm_sla_dashboard_metrics($db);

    mysqli_close($db);
?>
<style>
#risk_items_table {
    table-layout: fixed;
}
#risk_items_table th,
#risk_items_table td {
    vertical-align: middle;
}
#risk_items_table th:nth-child(1),
#risk_items_table td:nth-child(1) {
    width: 6.7%;
    min-width: 40px;
    word-break: break-word;
}
#risk_items_table td.vrm-risk-id-clickable {
    cursor: pointer;
}
#risk_items_table td.vrm-risk-id-clickable .vrm-risk-code-link {
    color: #0d6efd;
    text-decoration: underline;
}
#risk-item-dialog .modal-dialog {
    max-width: 1482px;
    width: 90%;
}
#risk_items_table th:nth-child(2),
#risk_items_table td:nth-child(2) {
    width: 12.8%;
    word-break: break-word;
}
#risk_items_table th:nth-child(3),
#risk_items_table td:nth-child(3) {
    width: 30.5%;
    min-width: 389px;
}
#risk_items_table th:nth-child(4),
#risk_items_table td:nth-child(4),
#risk_items_table th:nth-child(5),
#risk_items_table td:nth-child(5) {
    width: 7%;
}
#risk_items_table th:nth-child(6),
#risk_items_table td:nth-child(6) {
    width: 26%;
    min-width: 338px;
}
#risk_items_table th:nth-child(7),
#risk_items_table td:nth-child(7) {
    width: 45.1%;
    min-width: 587px;
}
#risk_items_table th:nth-child(8),
#risk_items_table td:nth-child(8) {
    width: 16%;
    min-width: 110px;
    word-break: break-word;
}
#risk_items_table th:nth-child(9),
#risk_items_table td:nth-child(9) {
    width: 14%;
}
.vrm-collapsible-panel .card-header .vrm-panel-toggle {
    cursor: pointer;
    user-select: none;
}
.vrm-collapsible-panel .vrm-panel-chevron {
    display: inline-block;
    transition: transform 0.2s ease;
    font-size: 0.75rem;
    opacity: 0.65;
}
.vrm-collapsible-panel .vrm-panel-toggle[aria-expanded="true"] .vrm-panel-chevron {
    transform: rotate(180deg);
}
/* Phase 12 — always-visible workflow action bar */
#vrm-workflow-action-bar {
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
    align-items: stretch;
}
#vrm-workflow-action-bar .vrm-wf-action {
    position: relative;
    min-width: 8.5rem;
    text-align: left;
    border-width: 1px;
    white-space: normal;
    line-height: 1.25;
}
#vrm-workflow-action-bar .vrm-wf-action .vrm-wf-step {
    display: block;
    font-size: 0.7rem;
    opacity: 0.8;
    margin-bottom: 0.15rem;
}
#vrm-workflow-action-bar .vrm-wf-action.is-active {
    cursor: pointer;
}
#vrm-workflow-action-bar .vrm-wf-action.is-active.is-current {
    box-shadow: 0 0 0 2px rgba(13, 110, 253, 0.35);
    font-weight: 600;
}
#vrm-workflow-action-bar .vrm-wf-action.is-disabled,
#vrm-workflow-action-bar .vrm-wf-action[aria-disabled="true"] {
    opacity: 0.55;
    cursor: not-allowed;
    background-color: #e9ecef !important;
    border-color: #ced4da !important;
    color: #6c757d !important;
    /* Keep clicks enabled so JS can show why the step is blocked
       (Bootstrap :disabled uses pointer-events:none → silent dead clicks). */
    pointer-events: auto !important;
}
#vrm-workflow-action-bar .vrm-wf-action.is-disabled.is-current {
    opacity: 0.85;
    box-shadow: 0 0 0 2px rgba(108, 117, 125, 0.35);
}
#vrm-workflow-action-bar .vrm-wf-action.is-done {
    background-color: #198754 !important;
    border-color: #198754 !important;
    color: #fff !important;
    cursor: default;
}
#vrm-workflow-action-bar .vrm-wf-action.is-done .vrm-wf-check {
    margin-right: 0.25rem;
}
#vrm-workflow-timeline .vrm-wf-timeline-item {
    border-left: 3px solid #dee2e6;
    padding: 0.35rem 0 0.85rem 0.85rem;
    margin-left: 0.35rem;
}
#vrm-workflow-timeline .vrm-wf-timeline-item.is-success {
    border-left-color: #198754;
}
#vrm-workflow-timeline .vrm-wf-timeline-item.is-failed {
    border-left-color: #dc3545;
}
#vrm-workflow-timeline .vrm-wf-timeline-time {
    font-size: 0.8rem;
    color: #6c757d;
}
#vrm-workflow-timeline .vrm-wf-timeline-action {
    font-weight: 600;
}
</style>
<div class="row vrm_risk_assessment">
    <div class="col-12">
        <div class="mt-2">
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="vendors.php"><?= vrm_lang_esc('VrmVendorRiskManagement', 'Vendor risk management') ?></a></li>
                    <li class="breadcrumb-item"><a href="vendors.php#assessments"><?= vrm_lang_esc('VrmAssessmentsTab', 'Third-Party Risk Assessments') ?></a></li>
                    <li class="breadcrumb-item active"><?= vrm_lang_esc('VrmRiskAssessment', 'Risk assessment') ?></li>
                </ol>
            </nav>
        </div>
        
        <div class="card">
            <div class="card-header bg-primary text-dark">
                <h4 class="mb-0">Risk Assessment: <?= htmlspecialchars($assessment['assessment_name']) ?></h4>
                <small class="text-dark-50">Vendor: <?= htmlspecialchars($assessment['vendor_name']) ?> | Year: <?= htmlspecialchars($assessment['assessment_year']) ?></small>
            </div>
            <div class="card-body">
                <input type="hidden" id="vrm_page_csrf_token" value="<?= htmlspecialchars($vrm_csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                <?php if ($vrm_risk_items_editable): ?>
                <form id="vrm-delete-risk-item-form" method="post" action="risk_assessment.php?id=<?= (int) $assessmentId ?>" class="d-none" aria-hidden="true">
                    <input type="hidden" name="delete_risk_item" value="1">
                    <input type="hidden" name="risk_item_id" id="vrm_delete_risk_item_id" value="">
                    <input type="hidden" name="assessment_id" value="<?= (int) $assessmentId ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($vrm_csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                </form>
                <?php endif; ?>

                <div class="card mb-3 border-secondary" id="vrm-assignment-workflow-panel" data-workflow-stage="<?= htmlspecialchars($vrm_workflow_stage, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="card-header bg-light d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <h5 class="mb-0"><?= vrm_lang_esc('VrmAssignmentWorkflow', 'Assignment Workflow') ?></h5>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge bg-primary" id="vrm-workflow-stage-badge"><?= htmlspecialchars($vrm_workflow_stage_label, ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="badge <?= $vrm_show_tl_action_required ? 'bg-warning text-dark' : 'bg-secondary' ?>" id="vrm-assignment-status-badge"><?= htmlspecialchars($vrm_assignment_status_label, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                    </div>
                    <div class="card-body">
                        <?php if ($vrm_show_tl_action_required): ?>
                            <div class="alert alert-warning py-2 px-3 mb-3" id="vrm-tl-action-required" role="status">
                                <div class="fw-semibold mb-1">
                                    <?= vrm_lang_esc(
                                        'VrmTlActionRequiredTitle',
                                        'Action required: review has been submitted'
                                    ) ?>
                                </div>
                                <div class="mb-0">
                                    <?= vrm_lang_esc(
                                        'VrmTlActionRequiredHelp',
                                        'The reviewer finished Step 3. Please use Step 4 Approve to finalize, or Return to Reviewer if changes are needed.'
                                    ) ?>
                                </div>
                            </div>
                        <?php elseif ($vrm_show_tl_waiting_for_reviewer_submit): ?>
                            <div class="alert alert-info py-2 px-3 mb-3" id="vrm-tl-waiting-for-reviewer" role="status">
                                <div class="fw-semibold mb-1">
                                    <?= vrm_lang_esc(
                                        'VrmTlWaitingReviewerSubmitTitle',
                                        'Waiting for reviewer to submit (Step 3)'
                                    ) ?>
                                </div>
                                <div class="mb-0">
                                    <?= vrm_lang_esc(
                                        'VrmTlWaitingReviewerSubmitHelp',
                                        'Status is still Review In Progress. Approve / Return appear only after the assigned reviewer clicks Submit Review.'
                                    ) ?>
                                    <?php if ($vrm_rev_name !== '—'): ?>
                                        <span class="d-block mt-1"><?= vrm_lang_esc('VrmReviewer', 'Reviewer') ?>:
                                            <strong><?= htmlspecialchars($vrm_rev_name, ENT_QUOTES, 'UTF-8') ?></strong>
                                            <?php if ($vrm_rev_status !== ''): ?>
                                                (<?= htmlspecialchars($vrm_rev_status, ENT_QUOTES, 'UTF-8') ?>)
                                            <?php endif; ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php elseif ($vrm_show_pending_tl_banner): ?>
                            <div class="alert alert-info py-2 px-3 mb-3" id="vrm-pending-tl-banner" role="status">
                                <div class="fw-semibold mb-1">
                                    <?= vrm_lang_esc(
                                        'VrmAwaitingTeamLeaderApprovalTitle',
                                        'Awaiting Team Leader final approval'
                                    ) ?>
                                </div>
                                <div class="mb-0">
                                    <?= vrm_lang_esc(
                                        'VrmAwaitingTeamLeaderApprovalHelp',
                                        'Review was submitted. The assigned Team Leader must Approve (Step 4) or Return to Reviewer.'
                                    ) ?>
                                </div>
                            </div>
                        <?php endif; ?>
                        <div class="row mb-3">
                            <div class="col-md-3">
                                <div class="text-muted small"><?= vrm_lang_esc('VrmAssessmentOwner', 'Assessment Owner') ?></div>
                                <div class="fw-semibold" id="vrm-assign-owner-name"><?= htmlspecialchars($vrm_owner_name, ENT_QUOTES, 'UTF-8') ?></div>
                            </div>
                            <div class="col-md-3">
                                <div class="text-muted small"><?= vrm_lang_esc('VrmTeamLeader', 'Team Leader') ?></div>
                                <div class="fw-semibold" id="vrm-assign-tl-name"><?= htmlspecialchars($vrm_tl_name, ENT_QUOTES, 'UTF-8') ?></div>
                                <?php if ($vrm_tl_status !== ''): ?>
                                    <small class="text-muted" id="vrm-assign-tl-status"><?= htmlspecialchars($vrm_tl_status, ENT_QUOTES, 'UTF-8') ?></small>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-3">
                                <div class="text-muted small"><?= vrm_lang_esc('VrmReviewer', 'Reviewer') ?></div>
                                <div class="fw-semibold" id="vrm-assign-rev-name"><?= htmlspecialchars($vrm_rev_name, ENT_QUOTES, 'UTF-8') ?></div>
                                <?php if ($vrm_rev_status !== ''): ?>
                                    <small class="text-muted" id="vrm-assign-rev-status"><?= htmlspecialchars($vrm_rev_status, ENT_QUOTES, 'UTF-8') ?></small>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-3">
                                <div class="text-muted small"><?= vrm_lang_esc('VrmCurrentStatus', 'Current Status') ?></div>
                                <div class="fw-semibold" id="vrm-assessment-status-label"><?= htmlspecialchars($vrm_status_display, ENT_QUOTES, 'UTF-8') ?></div>
                                <small class="text-muted"><?= vrm_lang_esc('VrmVersion', 'Version') ?>:
                                    <span id="vrm-assessment-version-no"><?= (int) $vrm_current_version_no ?></span>
                                </small>
                            </div>
                        </div>

                        <?php
                        $vrm_wf_labels = [
                            'send_to_tl' => vrm_lang('VrmSendToTeamLeader', 'Send To Team Leader'),
                            'assign_reviewer' => vrm_lang('VrmAssignReviewer', 'Assign Reviewer'),
                            'submit_review' => vrm_lang('VrmSubmitReview', 'Submit Review'),
                            'final_approve' => vrm_lang('VrmApproveReview', 'Approve'),
                            'reopen' => vrm_lang('VrmReopenAssessment', 'Re-open Assessment'),
                        ];
                        $vrm_wf_ids = [
                            'send_to_tl' => 'vrm-btn-send-to-tl',
                            'assign_reviewer' => 'vrm-btn-assign-reviewer',
                            'submit_review' => 'vrm-btn-submit-review',
                            'final_approve' => 'vrm-btn-approve-review',
                            'reopen' => 'vrm-btn-reopen-assessment',
                        ];
                        $vrm_wf_step_labels = [
                            'send_to_tl' => '1',
                            'assign_reviewer' => '2',
                            'submit_review' => '3',
                            'final_approve' => '4',
                            'reopen' => '5',
                        ];
                        ?>
                        <div id="vrm-workflow-action-bar" class="mb-2" role="group" aria-label="<?= vrm_lang_esc('VrmWorkflowActions', 'Workflow actions') ?>">
                            <?php foreach ($vrm_workflow_step_order as $action_key):
                                $meta = $vrm_workflow_bar[$action_key] ?? ['state' => 'disabled', 'current' => false, 'can' => false, 'tooltip' => ''];
                                $state = (string) ($meta['state'] ?? 'disabled');
                                $is_current = !empty($meta['current']);
                                $can = !empty($meta['can']);
                                $tip = (string) ($meta['tooltip'] ?? '');
                                $btn_id = $vrm_wf_ids[$action_key];
                                $classes = 'btn btn-sm vrm-wf-action is-' . htmlspecialchars($state, ENT_QUOTES, 'UTF-8');
                                if ($is_current) {
                                    $classes .= ' is-current';
                                }
                                if ($state === 'active') {
                                    $classes .= $action_key === 'reopen' ? ' btn-outline-warning' : ' btn-primary';
                                } elseif ($state === 'done') {
                                    $classes .= ' btn-success';
                                } else {
                                    $classes .= ' btn-secondary';
                                }
                                // Prefer aria-disabled over HTML disabled so clicks still reach JS
                                // (HTML disabled + Bootstrap pointer-events:none = silent no-op).
                                $disabled_attr = $can ? '' : ' aria-disabled="true"';
                                $title_attr = $tip !== '' ? ' title="' . htmlspecialchars($tip, ENT_QUOTES, 'UTF-8') . '"' : '';
                                $tip_attr = $tip !== '' ? ' data-vrm-wf-tip="' . htmlspecialchars($tip, ENT_QUOTES, 'UTF-8') . '"' : '';
                                $modal_attrs = '';
                                if ($can && $action_key === 'assign_reviewer') {
                                    $modal_attrs = ' data-bs-toggle="modal" data-bs-target="#vrm-assign-reviewer-modal"';
                                }
                                ?>
                                <button type="button"
                                        class="<?= $classes ?>"
                                        id="<?= htmlspecialchars($btn_id, ENT_QUOTES, 'UTF-8') ?>"
                                        data-vrm-wf-action="<?= htmlspecialchars($action_key, ENT_QUOTES, 'UTF-8') ?>"
                                        data-vrm-wf-state="<?= htmlspecialchars($state, ENT_QUOTES, 'UTF-8') ?>"
                                        <?= $is_current ? ' data-vrm-wf-current="1"' : '' ?>
                                        <?= $disabled_attr ?>
                                        <?= $title_attr ?>
                                        <?= $tip_attr ?>
                                        <?= $modal_attrs ?>>
                                    <span class="vrm-wf-step"><?= vrm_lang_esc('VrmWorkflowStep', 'Step') ?> <?= htmlspecialchars($vrm_wf_step_labels[$action_key], ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php if ($state === 'done'): ?>
                                        <span class="vrm-wf-check" aria-hidden="true">✓</span>
                                    <?php endif; ?>
                                    <?= htmlspecialchars($vrm_wf_labels[$action_key], ENT_QUOTES, 'UTF-8') ?>
                                </button>
                            <?php endforeach; ?>
                        </div>

                        <div id="vrm-assignment-actions" class="d-flex flex-wrap gap-2">
                            <?php if ($vrm_show_add_risk_before_assign_tl): ?>
                                <div class="w-100 mb-0 alert alert-warning py-2 px-3 small" role="status">
                                    <?= vrm_lang_esc(
                                        'VrmAddRiskBeforeAssignTl',
                                        'Add at least one risk item in the table below before assigning a Team Leader.'
                                    ) ?>
                                </div>
                            <?php endif; ?>
                            <?php if ($vrm_can_assign_team_leader): ?>
                                <button type="button" class="btn btn-outline-primary btn-sm" id="vrm-btn-assign-tl" data-bs-toggle="modal" data-bs-target="#vrm-assign-tl-modal">
                                    <?= vrm_lang_esc('VrmAssignTeamLeader', 'Assign Team Leader') ?>
                                </button>
                            <?php endif; ?>
                            <?php if ($vrm_show_tl_waiting_for_owner_send): ?>
                                <div class="w-100 mt-2 mb-0 alert alert-info py-2 px-3 small" id="vrm-tl-waiting-for-send" role="status">
                                    <div class="fw-semibold mb-1">
                                        <?= vrm_lang_esc(
                                            'VrmWaitingOwnerSendTitle',
                                            'Waiting for Assessment Owner to send this assessment to you.'
                                        ) ?>
                                    </div>
                                    <div class="mb-0">
                                        <?= vrm_lang_esc(
                                            'VrmWaitingOwnerSendHelp',
                                            "You will be able to assign a reviewer once the assessment enters 'In Review' status."
                                        ) ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                            <?php if ($vrm_can_assign_reviewer && $vrm_rev_uid > 0 && $vrm_workflow_current_action !== 'assign_reviewer'): ?>
                                <button type="button" class="btn btn-outline-secondary btn-sm" id="vrm-btn-reassign-reviewer"
                                        data-bs-toggle="modal" data-bs-target="#vrm-assign-reviewer-modal"
                                        title="<?= vrm_lang_esc('VrmReassignReviewerHelp', 'Optional: replace the current reviewer') ?>">
                                    <?= vrm_lang_esc('VrmReassignReviewer', 'Reassign Reviewer') ?>
                                </button>
                            <?php endif; ?>
                            <?php if ($vrm_can_start_review): ?>
                                <button type="button" class="btn btn-info btn-sm" id="vrm-btn-start-review">
                                    <?= vrm_lang_esc('VrmStartReview', 'Start Review') ?>
                                </button>
                                <p class="w-100 mb-0 text-muted small" id="vrm-start-review-hint">
                                    <?= vrm_lang_esc(
                                        'VrmStartReviewBeforeSubmit',
                                        'Click Start Review first, then use Step 3 Submit Review in the workflow bar above.'
                                    ) ?>
                                </p>
                            <?php endif; ?>
                            <?php if ($vrm_show_secondary_submit): ?>
                                <button type="button" class="btn btn-outline-secondary btn-sm" id="vrm-btn-save-review-hint" title="Save risk item edits in the table below, then submit review">
                                    <?= vrm_lang_esc('VrmSaveChanges', 'Save Changes') ?>
                                </button>
                                <button type="button" class="btn btn-primary btn-sm" id="vrm-btn-submit-review-action"
                                        data-vrm-wf-action="submit_review" data-vrm-wf-state="active">
                                    <?= vrm_lang_esc('VrmSubmitReview', 'Submit Review') ?>
                                </button>
                            <?php endif; ?>
                            <?php if ($vrm_rev_status === 'COMPLETED' && $vrm_assessment_status !== 'PENDING_TEAM_LEADER_APPROVAL' && ($vrm_can_send_approval || $vrm_can_return_review)): ?>
                                <div class="w-100 mt-2 mb-1 text-muted small"><?= vrm_lang_esc('VrmReviewResult', 'Review Result') ?>: <?= vrm_lang_esc('VrmReviewCompleted', 'Completed') ?></div>
                            <?php endif; ?>
                            <?php if ($vrm_show_secondary_approve): ?>
                                <button type="button" class="btn btn-success btn-sm" id="vrm-btn-approve-review-action"
                                        data-vrm-wf-action="final_approve" data-vrm-wf-state="active">
                                    <?= vrm_lang_esc('VrmApproveReview', 'Approve') ?> — <?= vrm_lang_esc('VrmWorkflowStep', 'Step') ?> 4
                                </button>
                            <?php endif; ?>
                            <?php if ($vrm_can_return_review): ?>
                                <button type="button" class="btn btn-outline-danger btn-sm" id="vrm-btn-return-review">
                                    <?= $vrm_assessment_status === 'PENDING_TEAM_LEADER_APPROVAL'
                                        ? vrm_lang_esc('VrmReturnToReviewer', 'Return To Reviewer')
                                        : vrm_lang_esc('VrmReturnReviewer', 'Return Reviewer') ?>
                                </button>
                            <?php endif; ?>
                            <?php if ($vrm_can_send_approval): ?>
                                <button type="button" class="btn btn-warning btn-sm" id="vrm-btn-send-approval">
                                    <?= vrm_lang_esc('VrmSendApproval', 'Send Approval') ?>
                                </button>
                            <?php endif; ?>
                        </div>
                        <div class="alert alert-danger d-none mt-3 mb-0" id="vrm-assignment-error" role="alert"></div>
                    </div>
                </div>

                <div class="card mb-3 border-secondary vrm-collapsible-panel" id="vrm-track-change-panel">
                    <div class="card-header bg-light p-0">
                        <button type="button"
                                class="vrm-panel-toggle btn btn-link text-decoration-none text-dark w-100 d-flex justify-content-between align-items-center flex-wrap gap-2 px-3 py-2"
                                data-bs-toggle="collapse"
                                data-bs-target="#vrm-track-change-body"
                                aria-expanded="false"
                                aria-controls="vrm-track-change-body">
                            <h5 class="mb-0"><?= vrm_lang_esc('VrmTrackChange', 'Track change') ?></h5>
                            <span class="d-flex align-items-center gap-2">
                                <span class="badge bg-secondary"><?= (int) $vrm_timeline_total ?> <?= vrm_lang_esc('VrmWorkflowEvents', 'events') ?></span>
                                <span class="badge bg-secondary"><?= (int) count($vrm_risk_item_changes) ?> <?= vrm_lang_esc('VrmChanges', 'changes') ?></span>
                                <span class="vrm-panel-chevron" aria-hidden="true">▼</span>
                            </span>
                        </button>
                    </div>
                    <div class="collapse" id="vrm-track-change-body">
                        <div class="card-body p-0">

                            <div class="vrm-track-change-section border-bottom" id="vrm-workflow-timeline">
                                <div class="px-3 py-2 d-flex align-items-center justify-content-between bg-light bg-opacity-50">
                                    <h6 class="mb-0 fw-bold"><?= vrm_lang_esc('VrmWorkflowTimeline', 'Workflow Timeline') ?></h6>
                                    <span class="badge bg-secondary"><?= (int) $vrm_timeline_total ?> <?= vrm_lang_esc('VrmWorkflowEvents', 'events') ?></span>
                                </div>
                                <div class="p-3">
                                    <?php if ($vrm_timeline_items === []): ?>
                                        <p class="text-muted mb-0"><?= vrm_lang_esc('VrmWorkflowTimelineEmpty', 'No workflow events recorded yet.') ?></p>
                                    <?php else: ?>
                                        <?php foreach ($vrm_timeline_items as $item): ?>
                                            <div class="vrm-wf-timeline-item <?= !empty($item['success']) ? 'is-success' : 'is-failed' ?>">
                                                <div class="vrm-wf-timeline-time"><?= htmlspecialchars((string) $item['time'], ENT_QUOTES, 'UTF-8') ?></div>
                                                <div><?= htmlspecialchars((string) $item['user_name'], ENT_QUOTES, 'UTF-8') ?></div>
                                                <div class="vrm-wf-timeline-action"><?= htmlspecialchars((string) $item['action_label'], ENT_QUOTES, 'UTF-8') ?></div>
                                                <div class="small text-muted">
                                                    <?= vrm_lang_esc('VrmStatus', 'Status') ?>:
                                                    <?= htmlspecialchars((string) $item['from_label'], ENT_QUOTES, 'UTF-8') ?>
                                                    →
                                                    <?= htmlspecialchars((string) $item['to_label'], ENT_QUOTES, 'UTF-8') ?>
                                                </div>
                                                <?php if (!empty($item['context'])): ?>
                                                    <div class="small"><?= htmlspecialchars((string) $item['context'], ENT_QUOTES, 'UTF-8') ?></div>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                        <?php if (!empty($vrm_timeline_has_more)): ?>
                                            <?php
                                            $moreQs = $_GET;
                                            $moreQs['id'] = $assessmentId;
                                            $moreQs['vrm_wf_offset'] = $vrm_timeline_offset + $vrm_timeline_limit;
                                            $moreUrl = 'risk_assessment.php?' . http_build_query($moreQs);
                                            ?>
                                            <a class="btn btn-outline-secondary btn-sm" href="<?= htmlspecialchars($moreUrl, ENT_QUOTES, 'UTF-8') ?>">
                                                <?= vrm_lang_esc('VrmWorkflowLoadMore', 'Load more') ?>
                                            </a>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <?php if (!empty($vrm_wf_debug_allowed)): ?>
                            <div class="border-bottom">
                                <div class="px-3 py-2 d-flex align-items-center justify-content-between bg-light bg-opacity-50">
                                    <h6 class="mb-0 fw-bold"><?= vrm_lang_esc('VrmWorkflowDebug', 'Workflow Debug') ?></h6>
                                </div>
                                <div class="p-3 small">
                                    <div class="mb-2">
                                        <strong><?= vrm_lang_esc('VrmCurrentStatus', 'Current Status') ?>:</strong>
                                        <code><?= htmlspecialchars($vrm_assessment_status, ENT_QUOTES, 'UTF-8') ?></code>
                                        · step <?= (int) $vrm_wf_step_current ?>/6
                                    </div>
                                    <div class="mb-2">
                                        <strong><?= vrm_lang_esc('VrmWorkflowAllowedActions', 'Allowed actions') ?>:</strong>
                                        <?php if ($vrm_wf_allowed_actions === []): ?>
                                            <span class="text-muted">—</span>
                                        <?php else: ?>
                                            <code><?= htmlspecialchars(implode(', ', $vrm_wf_allowed_actions), ENT_QUOTES, 'UTF-8') ?></code>
                                        <?php endif; ?>
                                    </div>
                                    <div class="mb-2">
                                        <strong>user_id:</strong> <?= (int) $vrm_current_user_id ?>
                                        · <strong>role stage:</strong> <?= htmlspecialchars($vrm_workflow_stage, ENT_QUOTES, 'UTF-8') ?>
                                        · <strong>TL:</strong> <?= (int) $vrm_tl_uid ?> (<?= htmlspecialchars($vrm_tl_status, ENT_QUOTES, 'UTF-8') ?>)
                                        · <strong>Reviewer:</strong> <?= (int) $vrm_rev_uid ?> (<?= htmlspecialchars($vrm_rev_status, ENT_QUOTES, 'UTF-8') ?>)
                                    </div>
                                    <div class="mb-1"><strong>Raw logs (JSON)</strong></div>
                                    <pre class="bg-light border p-2 small mb-0" style="max-height: 280px; overflow: auto;"><?= htmlspecialchars(
                                        json_encode($vrm_wf_debug_logs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '[]',
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?></pre>
                                </div>
                            </div>
                            <?php endif; ?>

                            <div class="vrm-track-change-section border-bottom">
                                <div class="px-3 py-2 d-flex align-items-center justify-content-between bg-light bg-opacity-50">
                                    <h6 class="mb-0 fw-bold"><?= vrm_lang_esc('VrmSlaTracking', 'SLA Tracking') ?></h6>
                                    <span>
                                        <?php if ($vrm_sla_overdue): ?>
                                            <span class="badge bg-danger"><?= vrm_lang_esc('VrmSlaOverdue', 'Overdue') ?></span>
                                        <?php elseif (!empty($vrm_sla['completed_at'])): ?>
                                            <span class="badge bg-success"><?= vrm_lang_esc('VrmSlaCompleted', 'Completed') ?></span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary"><?= vrm_lang_esc('VrmSlaInProgress', 'In progress') ?></span>
                                        <?php endif; ?>
                                    </span>
                                </div>
                                <div class="p-3">
                                    <div class="row g-3 mb-2">
                                        <div class="col-md-3">
                                            <div class="text-muted small"><?= vrm_lang_esc('VrmSlaAssignmentDue', 'Assignment due') ?></div>
                                            <div class="fw-semibold"><?= htmlspecialchars((string) ($vrm_sla['assignment_due_date'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="text-muted small"><?= vrm_lang_esc('VrmSlaReviewDue', 'Review due') ?></div>
                                            <div class="fw-semibold"><?= htmlspecialchars((string) ($vrm_sla['review_due_date'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="text-muted small"><?= vrm_lang_esc('VrmSlaApprovalDue', 'Approval due') ?></div>
                                            <div class="fw-semibold"><?= htmlspecialchars((string) ($vrm_sla['approval_due_date'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="text-muted small"><?= vrm_lang_esc('VrmSlaCompletedAt', 'Completed at') ?></div>
                                            <div class="fw-semibold"><?= htmlspecialchars((string) ($vrm_sla['completed_at'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></div>
                                        </div>
                                    </div>
                                    <div class="row g-3">
                                        <div class="col-md-4">
                                            <div class="text-muted small"><?= vrm_lang_esc('VrmSlaReviewDuration', 'Review duration') ?></div>
                                            <div><?= htmlspecialchars(vrm_sla_format_duration(isset($vrm_sla['review_duration_seconds']) ? (int) $vrm_sla['review_duration_seconds'] : null), ENT_QUOTES, 'UTF-8') ?></div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="text-muted small"><?= vrm_lang_esc('VrmSlaApprovalDuration', 'Approval duration') ?></div>
                                            <div><?= htmlspecialchars(vrm_sla_format_duration(isset($vrm_sla['approval_duration_seconds']) ? (int) $vrm_sla['approval_duration_seconds'] : null), ENT_QUOTES, 'UTF-8') ?></div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="text-muted small"><?= vrm_lang_esc('VrmSlaOverdueCount', 'Overdue assessments') ?></div>
                                            <div class="fw-semibold"><?= (int) ($vrm_sla_metrics['overdue_assessment_count'] ?? 0) ?></div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="vrm-track-change-section">
                                <div class="px-3 py-2 d-flex align-items-center justify-content-between bg-light bg-opacity-50">
                                    <h6 class="mb-0 fw-bold"><?= vrm_lang_esc('VrmRiskChangeHistory', 'Risk Change History') ?></h6>
                                    <span class="badge bg-secondary"><?= (int) count($vrm_risk_item_changes) ?></span>
                                </div>
                                <div>
                                    <?php if ($vrm_risk_item_changes === []): ?>
                                        <div class="p-3 text-muted mb-0"><?= vrm_lang_esc('VrmRiskChangeHistoryEmpty', 'No risk item field changes recorded yet.') ?></div>
                                    <?php else: ?>
                                        <div class="table-responsive">
                                            <table class="table table-sm table-striped mb-0" id="vrm-risk-change-history-table">
                                                <thead>
                                                    <tr>
                                                        <th><?= vrm_lang_esc('VrmDate', 'Date') ?></th>
                                                        <th><?= vrm_lang_esc('VrmUser', 'User') ?></th>
                                                        <th><?= vrm_lang_esc('VrmIdRisk', 'Risk ID') ?></th>
                                                        <th><?= vrm_lang_esc('VrmField', 'Field') ?></th>
                                                        <th><?= vrm_lang_esc('VrmBefore', 'Before') ?></th>
                                                        <th><?= vrm_lang_esc('VrmAfter', 'After') ?></th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($vrm_risk_item_changes as $chg): ?>
                                                        <?php
                                                        $chg_date = htmlspecialchars((string) ($chg['created_at'] ?? ''), ENT_QUOTES, 'UTF-8');
                                                        $chg_user = htmlspecialchars((string) ($chg['changed_by_name'] ?? ('#' . (int) ($chg['changed_by'] ?? 0))), ENT_QUOTES, 'UTF-8');
                                                        $chg_item_id = (int) ($chg['risk_item_id'] ?? 0);
                                                        $chg_risk_id = trim((string) ($chg['risk_code'] ?? ''));
                                                        if ($chg_risk_id === '') {
                                                            $chg_risk_id = '#' . $chg_item_id;
                                                        }
                                                        $chg_risk_id = htmlspecialchars($chg_risk_id, ENT_QUOTES, 'UTF-8');
                                                        $chg_field = htmlspecialchars((string) ($chg['field_name'] ?? ''), ENT_QUOTES, 'UTF-8');
                                                        $chg_old = htmlspecialchars((string) ($chg['old_value'] ?? ''), ENT_QUOTES, 'UTF-8');
                                                        $chg_new = htmlspecialchars((string) ($chg['new_value'] ?? ''), ENT_QUOTES, 'UTF-8');
                                                        if (mb_strlen($chg_old) > 120) {
                                                            $chg_old = mb_substr($chg_old, 0, 117) . '...';
                                                        }
                                                        if (mb_strlen($chg_new) > 120) {
                                                            $chg_new = mb_substr($chg_new, 0, 117) . '...';
                                                        }
                                                        ?>
                                                        <tr>
                                                            <td class="text-nowrap"><?= $chg_date ?></td>
                                                            <td><?= $chg_user ?></td>
                                                            <td><?= $chg_risk_id ?></td>
                                                            <td><code><?= $chg_field ?></code></td>
                                                            <td class="small"><?= $chg_old !== '' ? $chg_old : '—' ?></td>
                                                            <td class="small"><?= $chg_new !== '' ? $chg_new : '—' ?></td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>

                        </div>
                    </div>
                </div>

                <?php if (in_array($vrm_assessment_status, ['Approved', 'Signed'], true) && ($vrm_signed_document !== null || $vrm_can_link_signed_document)): ?>
                <div class="card mb-3 border-primary" id="vrm-signed-document-section">
                    <div class="card-header bg-light">
                        <h5 class="mb-0"><?= vrm_lang_esc('VrmSignedDocument', 'Signed Document') ?></h5>
                    </div>
                    <div class="card-body">
                        <?php if ($vrm_signed_document !== null): ?>
                            <?php
                            $sd_doc_id = htmlspecialchars((string) ($vrm_signed_document['document_id'] ?? ''), ENT_QUOTES, 'UTF-8');
                            $sd_signed_at = htmlspecialchars((string) ($vrm_signed_document['signed_at'] ?? ''), ENT_QUOTES, 'UTF-8');
                            $sd_verify_url = trim((string) ($vrm_signed_document['verification_url'] ?? ''));
                            $sd_verify_url_esc = htmlspecialchars($sd_verify_url, ENT_QUOTES, 'UTF-8');
                            ?>
                            <dl class="row mb-0">
                                <dt class="col-sm-3">Document ID</dt>
                                <dd class="col-sm-9">
                                    <code id="vrm-signed-document-id"><?= $sd_doc_id ?></code>
                                    <button type="button" class="btn btn-sm btn-outline-secondary ms-2" id="vrm-copy-document-id" title="Copy document ID">Copy</button>
                                </dd>
                                <dt class="col-sm-3">Signed at</dt>
                                <dd class="col-sm-9"><?= $sd_signed_at ?></dd>
                                <?php
                                $sd_ver_no = (int) ($vrm_signed_document['assessment_version_no'] ?? 0);
                                if ($sd_ver_no > 0):
                                ?>
                                <dt class="col-sm-3"><?= vrm_lang_esc('VrmAssessmentVersion', 'Assessment Version') ?></dt>
                                <dd class="col-sm-9">v<?= $sd_ver_no ?></dd>
                                <?php endif; ?>
                                <dt class="col-sm-3">Verification</dt>
                                <dd class="col-sm-9">
                                    <?php if ($sd_verify_url !== ''): ?>
                                        <a href="<?= $sd_verify_url_esc ?>" target="_blank" rel="noopener noreferrer"><?= $sd_verify_url_esc ?></a>
                                        <a href="<?= $sd_verify_url_esc ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary ms-2">Verify Document</a>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </dd>
                            </dl>
                        <?php elseif ($vrm_can_link_signed_document): ?>
                            <form id="vrm-signed-document-form" class="vrm-signed-document-form" novalidate>
                                <div class="row g-3">
                                    <div class="col-md-4">
                                        <label for="vrm_signed_document_id" class="form-label">Document ID *</label>
                                        <input type="text" class="form-control" id="vrm_signed_document_id" name="document_id" maxlength="255" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label for="vrm_signed_at" class="form-label">Signed at *</label>
                                        <input type="datetime-local" class="form-control" id="vrm_signed_at" name="signed_at" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label for="vrm_verification_url" class="form-label">Verification URL *</label>
                                        <input type="url" class="form-control" id="vrm_verification_url" name="verification_url" placeholder="https://..." required>
                                    </div>
                                    <div class="col-12">
                                        <button type="submit" class="btn btn-primary" id="vrm-save-signed-document-btn">Link Signed Document</button>
                                        <span class="text-danger small ms-2 d-none" id="vrm-signed-document-error"></span>
                                    </div>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
                <div class="row mb-3">
                    <div class="col-md-12 text-end">
                        <?php if ($vrm_risk_items_editable): ?>
                            <button type="button" class="btn btn-success add-custom-risk">Add Custom Risk</button>
                        <?php endif; ?>
                        <a href="vendors.php#assessments" class="btn btn-secondary">Back to Assessments</a>
                        <?php if (in_array($assessment['status'], ['Pending_Approval', 'Submitted', 'Approved', 'Signed', 'Rejected'], true)): ?>
                            <a href="approval_workflow.php" class="btn btn-info">Approval Workflow</a>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if (!$vrm_risk_items_editable): ?>
                <div class="row mb-2">
                    <div class="col-12">
                        <div class="alert alert-secondary mb-0">
                            <strong>Read-only</strong>
                            <span class="d-block small mt-1">Risk items are locked for this status (Approved and Signed are never editable).</span>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <div class="row mb-2" id="vrm-risk-items-section">
                    <div class="col-12"><p class="form-text mb-0"><strong>Giá trị Rủi ro = Mức độ tác động × Khả năng xảy ra (thang 1–25)</strong></div>
                </div>
                <div class="table-responsive" style="overflow-x:auto;">
                    <table class="table table-bordered table-striped table-hover" id="risk_items_table" style="min-width:2800px;">
                        <thead class="table-light">
                            <tr>
                                <th width="6.7%"><?= vrm_lang_esc('RiskID', 'Risk ID') ?></th>
                                <th width="12.8%">Risk Title</th>
                                <th width="30.5%">Description</th>
                                <th width="7%" class="text-center vrm-risk-metric-col" title="Raw risk score (1-25 scale)">Inherent Risk</th>
                                <th width="7%" class="text-center vrm-risk-metric-col" title="Raw risk score (1-25 scale)">Residual Risk</th>
                                <th width="26%">Biện pháp xử lý đang áp dụng</th>
                                <th width="45.1%">Biện pháp xử lý bổ sung</th>
                                <th width="16%">Trách nhiệm thực hiện (Team)</th>
                                <th width="14%">Owner</th>
                            </tr>
                        </thead>
                        <tbody id="risk_items_tbody">
                            <!-- Risk items will be loaded here -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Delete risk item confirmation (replaces browser confirm — clearer OK/Cancel) -->
<div id="vrm-delete-confirm-dialog" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="vrm-delete-confirm-title">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vrm-delete-confirm-title">Xóa risk item</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p id="vrm-delete-confirm-text" class="mb-0"></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy — giữ lại</button>
                <button type="button" class="btn btn-danger" id="vrm-delete-confirm-btn">Xóa risk item</button>
            </div>
        </div>
    </div>
</div>

<!-- Edit Risk Item Dialog -->
<div id="risk-item-dialog" class="modal fade" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-xl" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Edit Risk Item</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="risk-item-form">
                    <input type="hidden" id="risk_item_id" name="risk_item_id">
                    <input type="hidden" id="is_custom_risk" name="is_custom_risk">
                    
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="risk_title" class="form-label">Risk Title *</label>
                            <input type="text" class="form-control" id="risk_title" name="title" required>
                        </div>
                        <div class="col-md-6">
                            <label for="risk_owner" class="form-label">Risk Owner *</label>
                            <input type="text" class="form-control" id="risk_owner" name="owner" placeholder="Risk owner/responsible person" required>
                        </div>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-md-12">
                            <label for="risk_description" class="form-label">Description *</label>
                            <textarea class="form-control" id="risk_description" name="description" rows="6" required></textarea>
                        </div>
                    </div>

                    <fieldset id="risk-edit-template-fields" class="border-0 p-0 m-0">
                        <div class="row mb-3">
                            <div class="col-md-3">
                                <label for="risk_tpl_inherent_impact" class="form-label">Inherent Impact *</label>
                                <select class="form-select" id="risk_tpl_inherent_impact" name="inherent_impact" required>
                                    <option value="">Select</option>
                                    <option value="Very Low">Very Low</option>
                                    <option value="Low">Low</option>
                                    <option value="Medium">Medium</option>
                                    <option value="High">High</option>
                                    <option value="Very High">Very High</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="risk_tpl_inherent_likelihood" class="form-label">Inherent Likelihood *</label>
                                <select class="form-select" id="risk_tpl_inherent_likelihood" name="inherent_likelihood" required>
                                    <option value="">Select</option>
                                    <option value="Very Low">Very Low</option>
                                    <option value="Low">Low</option>
                                    <option value="Medium">Medium</option>
                                    <option value="High">High</option>
                                    <option value="Very High">Very High</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="risk_tpl_residual_impact" class="form-label">Residual Impact *</label>
                                <select class="form-select" id="risk_tpl_residual_impact" name="residual_impact" required>
                                    <option value="">Select</option>
                                    <option value="Very Low">Very Low</option>
                                    <option value="Low">Low</option>
                                    <option value="Medium">Medium</option>
                                    <option value="High">High</option>
                                    <option value="Very High">Very High</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="risk_tpl_residual_likelihood" class="form-label">Residual Likelihood *</label>
                                <select class="form-select" id="risk_tpl_residual_likelihood" name="residual_likelihood" required>
                                    <option value="">Select</option>
                                    <option value="Very Low">Very Low</option>
                                    <option value="Low">Low</option>
                                    <option value="Medium">Medium</option>
                                    <option value="High">High</option>
                                    <option value="Very High">Very High</option>
                                </select>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="risk_tpl_control" class="form-label">Control Measures *</label>
                            <textarea class="form-control" id="risk_tpl_control" name="control" rows="4" placeholder="Control measures currently in place" required></textarea>
                        </div>
                        <div class="mb-3">
                            <label for="risk_tpl_mitigation" class="form-label">Mitigation Strategies *</label>
                            <textarea class="form-control" id="risk_tpl_mitigation" name="mitigation" rows="4" placeholder="Mitigation strategies to address this risk" required></textarea>
                        </div>
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="risk_tpl_implementation_time" class="form-label">Thời gian thực hiện *</label>
                                <input type="text" class="form-control" id="risk_tpl_implementation_time" name="implementation_time" placeholder="VD: Q3/2026 hoặc 30 ngày" required>
                            </div>
                            <div class="col-md-6">
                                <label for="risk_tpl_team_id" class="form-label">Trách nhiệm thực hiện (Team) *</label>
                                <select class="form-select" id="risk_tpl_team_id" name="team_id" required>
                                    <option value="">Select Team</option>
                                </select>
                            </div>
                        </div>
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="risk_tpl_coordinator_team_id" class="form-label">Trách nhiệm phối hợp *</label>
                                <select class="form-select multiselect" id="risk_tpl_coordinator_team_id" name="coordinator_team_id[]" multiple required>
                                    <option value="">Select Team</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="risk_tpl_status" class="form-label">Status *</label>
                                <select class="form-select" id="risk_tpl_status" name="status" required>
                                    <option value="Open">Open</option>
                                    <option value="In Progress">In Progress</option>
                                    <option value="Mitigated">Mitigated</option>
                                    <option value="Accepted">Accepted</option>
                                </select>
                            </div>
                        </div>
                    </fieldset>

                    <fieldset id="risk-edit-custom-fields" class="border-0 p-0 m-0 d-none" disabled>
                        <div class="row mb-3">
                            <div class="col-md-3">
                                <label for="risk_cst_inherent_impact" class="form-label">Inherent Impact *</label>
                                <select class="form-select" id="risk_cst_inherent_impact" name="inherent_impact" required>
                                    <option value="">Select</option>
                                    <option value="Very Low">Very Low</option>
                                    <option value="Low">Low</option>
                                    <option value="Medium">Medium</option>
                                    <option value="High">High</option>
                                    <option value="Very High">Very High</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="risk_cst_inherent_likelihood" class="form-label">Inherent Likelihood *</label>
                                <select class="form-select" id="risk_cst_inherent_likelihood" name="inherent_likelihood" required>
                                    <option value="">Select</option>
                                    <option value="Very Low">Very Low</option>
                                    <option value="Low">Low</option>
                                    <option value="Medium">Medium</option>
                                    <option value="High">High</option>
                                    <option value="Very High">Very High</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="risk_cst_residual_impact" class="form-label">Residual Impact *</label>
                                <select class="form-select" id="risk_cst_residual_impact" name="residual_impact" required>
                                    <option value="Very Low">Very Low</option>
                                    <option value="Low">Low</option>
                                    <option value="Medium">Medium</option>
                                    <option value="High">High</option>
                                    <option value="Very High">Very High</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="risk_cst_residual_likelihood" class="form-label">Residual Likelihood *</label>
                                <select class="form-select" id="risk_cst_residual_likelihood" name="residual_likelihood" required>
                                    <option value="Very Low">Very Low</option>
                                    <option value="Low">Low</option>
                                    <option value="Medium">Medium</option>
                                    <option value="High">High</option>
                                    <option value="Very High">Very High</option>
                                </select>
                            </div>
                        </div>
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="risk_cst_control" class="form-label">Biện pháp xử lý đang áp dụng *</label>
                                <textarea class="form-control" id="risk_cst_control" name="control" rows="3" required></textarea>
                            </div>
                            <div class="col-md-6">
                                <label for="risk_cst_mitigation" class="form-label">Biện pháp xử lý bổ sung *</label>
                                <textarea class="form-control" id="risk_cst_mitigation" name="mitigation" rows="3" required></textarea>
                            </div>
                        </div>
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="risk_cst_implementation_time" class="form-label">Thời gian thực hiện *</label>
                                <input type="text" class="form-control" id="risk_cst_implementation_time" name="implementation_time" placeholder="VD: Q3/2026 hoặc 30 ngày" required>
                            </div>
                            <div class="col-md-6">
                                <label for="risk_cst_team_id" class="form-label">Trách nhiệm thực hiện (Team) *</label>
                                <select class="form-select" id="risk_cst_team_id" name="team_id" required>
                                    <option value="">Select Team</option>
                                </select>
                            </div>
                        </div>
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="risk_cst_coordinator_team_id" class="form-label">Trách nhiệm phối hợp *</label>
                                <select class="form-select multiselect" id="risk_cst_coordinator_team_id" name="coordinator_team_id[]" multiple required>
                                    <option value="">Select Team</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="risk_cst_status" class="form-label">Status *</label>
                                <select class="form-select" id="risk_cst_status" name="status" required>
                                    <option value="Open">Open</option>
                                    <option value="In Progress">In Progress</option>
                                    <option value="Mitigated">Mitigated</option>
                                    <option value="Accepted">Accepted</option>
                                </select>
                            </div>
                        </div>
                    </fieldset>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="save-risk-item">Save Risk Item</button>
            </div>
        </div>
    </div>
</div>

<!-- Add Custom Risk Dialog -->
<div id="custom-risk-dialog" class="modal fade" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-xl" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Add Custom Risk</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="custom-risk-form">
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="custom_risk_title" class="form-label">Risk Title *</label>
                            <input type="text" class="form-control" id="custom_risk_title" name="title" required>
                        </div>
                        <div class="col-md-6">
                            <label for="custom_risk_owner" class="form-label">Risk Owner *</label>
                            <input type="text" class="form-control" id="custom_risk_owner" name="owner" placeholder="Risk owner/responsible person" required>
                        </div>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-md-12">
                            <label for="custom_risk_description" class="form-label">Description *</label>
                            <textarea class="form-control" id="custom_risk_description" name="description" rows="3" required></textarea>
                        </div>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-md-3">
                            <label for="custom_inherent_impact" class="form-label">Inherent Impact *</label>
                            <select class="form-select" id="custom_inherent_impact" name="inherent_impact" required>
                                <option value="">Select</option>
                                <option value="Very Low">Very Low</option>
                                <option value="Low">Low</option>
                                <option value="Medium">Medium</option>
                                <option value="High">High</option>
                                <option value="Very High">Very High</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="custom_inherent_likelihood" class="form-label">Inherent Likelihood *</label>
                            <select class="form-select" id="custom_inherent_likelihood" name="inherent_likelihood" required>
                                <option value="">Select</option>
                                <option value="Very Low">Very Low</option>
                                <option value="Low">Low</option>
                                <option value="Medium">Medium</option>
                                <option value="High">High</option>
                                <option value="Very High">Very High</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="custom_residual_impact" class="form-label">Residual Impact *</label>
                            <select class="form-select" id="custom_residual_impact" name="residual_impact" required>
                                <option value="Very Low">Very Low</option>
                                <option value="Low">Low</option>
                                <option value="Medium">Medium</option>
                                <option value="High">High</option>
                                <option value="Very High">Very High</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="custom_residual_likelihood" class="form-label">Residual Likelihood *</label>
                            <select class="form-select" id="custom_residual_likelihood" name="residual_likelihood" required>
                                <option value="Very Low">Very Low</option>
                                <option value="Low">Low</option>
                                <option value="Medium">Medium</option>
                                <option value="High">High</option>
                                <option value="Very High">Very High</option>
                            </select>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="custom_control" class="form-label">Biện pháp xử lý đang áp dụng *</label>
                            <textarea class="form-control" id="custom_control" name="control" rows="3" required></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="custom_mitigation" class="form-label">Biện pháp xử lý bổ sung *</label>
                            <textarea class="form-control" id="custom_mitigation" name="mitigation" rows="3" required></textarea>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="custom_implementation_time" class="form-label">Thời gian thực hiện *</label>
                            <input type="text" class="form-control" id="custom_implementation_time" name="implementation_time" placeholder="VD: Q3/2026 hoặc 30 ngày" required>
                        </div>
                        <div class="col-md-6">
                            <label for="custom_team_id" class="form-label">Trách nhiệm thực hiện (Team) *</label>
                            <select class="form-select" id="custom_team_id" name="team_id" required>
                                <option value="">Select Team</option>
                            </select>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-12">
                            <label for="custom_coordinator_team_id" class="form-label">Trách nhiệm phối hợp</label>
                            <select class="form-select multiselect" id="custom_coordinator_team_id" name="coordinator_team_id[]" multiple>
                            </select>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-12">
                            <label for="custom_risk_status" class="form-label">Status *</label>
                            <select class="form-select" id="custom_risk_status" name="status" required>
                                <option value="Open" selected>Open</option>
                                <option value="In Progress">In Progress</option>
                                <option value="Mitigated">Mitigated</option>
                                <option value="Accepted">Accepted</option>
                            </select>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="add-custom-risk-item">Add Custom Risk</button>
            </div>
        </div>
    </div>
</div>

<?php
require_once(realpath(__DIR__ . '/includes/vrm_workflow_email_panel.php'));
$vrm_email_assessment_url = '';
if (function_exists('get_base_url')) {
    $vrm_email_assessment_url = rtrim((string) get_base_url(), '/') . '/vrm/risk_assessment.php?id=' . $assessmentId;
} else {
    $vrm_email_assessment_url = '/vrm/risk_assessment.php?id=' . $assessmentId;
}
?>

<div id="vrm-assign-reviewer-modal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="vrm-assign-reviewer-title">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vrm-assign-reviewer-title"><?= vrm_lang_esc('VrmAssignReviewer', 'Assign Reviewer') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-danger d-none mb-2" id="vrm-assign-reviewer-error" role="alert"></div>
                <label class="form-label" for="vrm-assign-reviewer-select"><?= vrm_lang_esc('VrmSelectReviewer', 'Select reviewer (same team)') ?> <span class="text-danger">*</span></label>
                <select class="form-select" id="vrm-assign-reviewer-select" required>
                    <option value=""><?= vrm_lang_esc('VrmLoadingUsers', 'Loading users…') ?></option>
                </select>
                <label class="form-label mt-2" for="vrm-assign-reviewer-notes"><?= vrm_lang_esc('VrmNotes', 'Notes') ?> <span class="text-danger">*</span></label>
                <textarea class="form-control" id="vrm-assign-reviewer-notes" rows="2" required></textarea>
                <?php vrm_render_workflow_email_panel('assign-reviewer', ['user_select_id' => 'vrm-assign-reviewer-select']); ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= vrm_lang_esc('Cancel', 'Cancel') ?></button>
                <button type="button" class="btn btn-primary" id="vrm-assign-reviewer-confirm"><?= vrm_lang_esc('VrmAssign', 'Assign') ?></button>
            </div>
        </div>
    </div>
</div>

<div id="vrm-assign-tl-modal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="vrm-assign-tl-title">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vrm-assign-tl-title"><?= vrm_lang_esc('VrmAssignTeamLeader', 'Assign Team Leader') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-2"><?= vrm_lang_esc('VrmAssignTlAndSendHint', 'Assigning will also send this assessment to the Team Leader (status → In Review).') ?></p>
                <div class="alert alert-danger d-none mb-2" id="vrm-assign-tl-error" role="alert"></div>
                <label class="form-label" for="vrm-assign-tl-select"><?= vrm_lang_esc('VrmSelectTeamLeader', 'Select team leader') ?> <span class="text-danger">*</span></label>
                <select class="form-select vrm-team-leader-select" id="vrm-assign-tl-select" required>
                    <option value=""><?= vrm_lang_esc('VrmLoadingUsers', 'Loading users…') ?></option>
                </select>
                <label class="form-label mt-2" for="vrm-assign-tl-notes"><?= vrm_lang_esc('VrmNotes', 'Notes') ?> <span class="text-danger">*</span></label>
                <textarea class="form-control" id="vrm-assign-tl-notes" rows="2" required></textarea>
                <?php vrm_render_workflow_email_panel('assign-tl', ['user_select_id' => 'vrm-assign-tl-select']); ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= vrm_lang_esc('Cancel', 'Cancel') ?></button>
                <button type="button" class="btn btn-primary" id="vrm-assign-tl-confirm"><?= vrm_lang_esc('VrmAssignAndSend', 'Assign & Send') ?></button>
            </div>
        </div>
    </div>
</div>

<div id="vrm-submit-review-modal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="vrm-submit-review-title">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vrm-submit-review-title"><?= vrm_lang_esc('VrmSubmitReview', 'Submit Review') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-2"><?= vrm_lang_esc('VrmSubmitReviewModalHint', 'Submit this review to the Team Leader for final approval. Status will change to Pending Team Leader Approval.') ?></p>
                <div class="alert alert-danger d-none mb-2" id="vrm-submit-review-error" role="alert"></div>
                <label class="form-label" for="vrm-submit-review-notes"><?= vrm_lang_esc('VrmNotes', 'Notes') ?></label>
                <textarea class="form-control" id="vrm-submit-review-notes" rows="2"></textarea>
                <?php vrm_render_workflow_email_panel('submit-review', ['recipient_user_id' => $vrm_tl_uid]); ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= vrm_lang_esc('Cancel', 'Cancel') ?></button>
                <button type="button" class="btn btn-primary" id="vrm-submit-review-confirm"><?= vrm_lang_esc('VrmSubmitReview', 'Submit Review') ?></button>
            </div>
        </div>
    </div>
</div>

<div id="vrm-send-to-tl-modal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="vrm-send-to-tl-title">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vrm-send-to-tl-title"><?= vrm_lang_esc('VrmSendToTeamLeader', 'Send To Team Leader') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-2"><?= vrm_lang_esc('VrmSendToTlModalHint', 'Send this assessment to the assigned Team Leader. Status will change to In Review.') ?></p>
                <div class="alert alert-danger d-none mb-2" id="vrm-send-to-tl-error" role="alert"></div>
                <label class="form-label" for="vrm-send-to-tl-notes"><?= vrm_lang_esc('VrmNotes', 'Notes') ?></label>
                <textarea class="form-control" id="vrm-send-to-tl-notes" rows="2"></textarea>
                <?php vrm_render_workflow_email_panel('send-to-tl', ['recipient_user_id' => $vrm_tl_uid]); ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= vrm_lang_esc('Cancel', 'Cancel') ?></button>
                <button type="button" class="btn btn-primary" id="vrm-send-to-tl-confirm"><?= vrm_lang_esc('VrmSendToTeamLeader', 'Send To Team Leader') ?></button>
            </div>
        </div>
    </div>
</div>

<div id="vrm-approve-review-modal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="vrm-approve-review-title">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vrm-approve-review-title"><?= vrm_lang_esc('VrmApproveReview', 'Approve') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-2"><?= vrm_lang_esc('VrmApproveReviewModalHint', 'Approve this assessment as Team Leader. Status will become Final Approved.') ?></p>
                <div class="alert alert-danger d-none mb-2" id="vrm-approve-review-error" role="alert"></div>
                <label class="form-label" for="vrm-approve-review-comment"><?= vrm_lang_esc('VrmNotes', 'Notes') ?></label>
                <textarea class="form-control" id="vrm-approve-review-comment" rows="2"></textarea>
                <?php vrm_render_workflow_email_panel('approve-review', ['recipient_user_id' => (int) ($assessment['requested_by'] ?? 0)]); ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= vrm_lang_esc('Cancel', 'Cancel') ?></button>
                <button type="button" class="btn btn-success" id="vrm-approve-review-confirm"><?= vrm_lang_esc('VrmApproveReview', 'Approve') ?></button>
            </div>
        </div>
    </div>
</div>

<div id="vrm-return-review-modal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="vrm-return-review-title">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vrm-return-review-title"><?= vrm_lang_esc('VrmReturnToReviewer', 'Return To Reviewer') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-2"><?= vrm_lang_esc('VrmReturnReviewModalHint', 'Return this assessment to the reviewer for further work.') ?></p>
                <div class="alert alert-danger d-none mb-2" id="vrm-return-review-error" role="alert"></div>
                <label class="form-label" for="vrm-return-review-notes"><?= vrm_lang_esc('VrmNotes', 'Notes') ?></label>
                <textarea class="form-control" id="vrm-return-review-notes" rows="2"></textarea>
                <?php vrm_render_workflow_email_panel('return-review', ['recipient_user_id' => (int) ($assessment['requested_by'] ?? 0)]); ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= vrm_lang_esc('Cancel', 'Cancel') ?></button>
                <button type="button" class="btn btn-outline-danger" id="vrm-return-review-confirm"><?= vrm_lang_esc('VrmReturnToReviewer', 'Return To Reviewer') ?></button>
            </div>
        </div>
    </div>
</div>

<div id="vrm-email-preview-modal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="vrm-email-preview-title">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vrm-email-preview-title"><?= vrm_lang_esc('VrmEmailPreview', 'Email Preview') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="mb-1"><strong><?= vrm_lang_esc('VrmEmailSubject', 'Subject') ?>:</strong> <span id="vrm-email-preview-subject"></span></p>
                <hr>
                <div id="vrm-email-preview-body" class="border rounded p-3 bg-light small"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= vrm_lang_esc('Close', 'Close') ?></button>
            </div>
        </div>
    </div>
</div>

<script type="application/json" id="vrm-risk-assessment-config"><?php
    echo json_encode([
        'assessmentId' => $assessmentId,
        'riskItemCount' => (int) $vrm_risk_item_count,
        'needsAssignTlRefresh' => (bool) $vrm_show_add_risk_before_assign_tl,
        'assessmentYear' => (int) ($assessment['assessment_year'] ?? 0),
        'vrmRiskItemsEditable' => (bool) $vrm_risk_items_editable,
        'vrmDefaultRiskOwner' => $vrm_default_risk_owner,
        'vrmDefaultCoordinatorTeamId' => $vrm_default_coordinator_team_id,
        'vrmDefaultCoordinatorTeamName' => $vrm_default_coordinator_team_name,
        'csrfToken' => $vrm_csrf_token,
        'signedDocumentApiUrl' => '../api/vrm/save_signed_document.php',
        'hasSignedDocument' => $vrm_signed_document !== null,
        'canLinkSignedDocument' => $vrm_can_link_signed_document,
        'assignmentApiBase' => '/api/vrm/',
        'emailContext' => [
            'assessmentId' => $assessmentId,
            'assessmentName' => (string) ($assessment['assessment_name'] ?? ''),
            'vendorName' => (string) ($assessment['vendor_name'] ?? ''),
            'ownerUserId' => (int) ($assessment['requested_by'] ?? 0),
            'ownerName' => $vrm_owner_name,
            'teamLeaderUserId' => $vrm_tl_uid,
            'teamLeaderName' => $vrm_tl_name,
            'assessmentUrl' => $vrm_email_assessment_url,
        ],
        'assignment' => [
            'workflowStage' => $vrm_workflow_stage,
            'workflowCurrentAction' => $vrm_workflow_current_action,
            'workflowBar' => $vrm_workflow_bar,
            'workflowAllowedActions' => array_values($vrm_wf_allowed_actions),
            'canAssignTeamLeader' => (bool) $vrm_can_assign_team_leader,
            'canSendToTeamLeader' => (bool) $vrm_can_send_to_team_leader,
            'canAssignReviewer' => (bool) $vrm_can_assign_reviewer,
            'canStartReview' => (bool) $vrm_can_start_review,
            'canCompleteReview' => (bool) $vrm_can_complete_review,
            'canFinalApprove' => (bool) $vrm_can_final_approve,
            'canSendApproval' => (bool) $vrm_can_send_approval,
            'canReturnReview' => (bool) $vrm_can_return_review,
            'canReopen' => (bool) $vrm_can_reopen,
            'currentVersionNo' => (int) $vrm_current_version_no,
            'assessmentStatus' => $vrm_assessment_status,
            'teamLeaderStatus' => $vrm_tl_status,
            'reviewerStatus' => $vrm_rev_status,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?></script>
<script>window.VRM_CSRF = <?= json_encode($vrm_csrf_token, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="../js/simplerisk/vrm_risk_assessment_page.js?v=20260817001"></script>
<script src="../js/simplerisk/vrm_workflow_email_panel.js?v=20260722003"></script>
<script src="../js/simplerisk/vrm_assignment_workflow_ui.js?v=20260722005"></script>

<?php
    // Render the footer
    render_footer();
?>
