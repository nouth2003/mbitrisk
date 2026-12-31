<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_lang.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_rbac.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_api_security.php'));

    require_once(realpath(__DIR__ . '/includes/vrm_ui_access.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_assessment_approval.php'));

    vrm_ensure_session_for_vrm();
    $vrm_awf_user_id = (int) ($_SESSION['uid'] ?? 0);
    if (!vrm_user_can_access_vrm_approval_ui($vrm_awf_user_id)) {
        set_alert(true, 'bad', 'You do not have permission to access the approval workflow.');
        header('Location: vendors.php');
        exit;
    }
    $vrm_csrf_token = vrm_csrf_token();

    $vrm_pending_assessments = [];
    $vrm_pending_reviewer_assessments = [];
    $vrm_awf_tab_counts = [
        'all' => 0,
        'pending_reviewer' => 0,
        'reviewed' => 0,
        'pending' => 0,
        'approved' => 0,
        'rejected' => 0,
    ];
    $vrm_awf_db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    if ($vrm_awf_db) {
        $vrm_pending_assessments = vrm_fetch_pending_assessments($vrm_awf_db, $vrm_awf_user_id);
        $vrm_pending_reviewer_assessments = vrm_fetch_pending_reviewer_assessments($vrm_awf_db, $vrm_awf_user_id);
        foreach (array_keys($vrm_awf_tab_counts) as $tabKey) {
            $vrm_awf_tab_counts[$tabKey] = vrm_count_approval_workflow_tab($vrm_awf_db, $vrm_awf_user_id, $tabKey);
        }
        mysqli_close($vrm_awf_db);
    }
    $vrm_pending_count = (int) ($vrm_awf_tab_counts['pending'] ?? 0);
    $vrm_pending_reviewer_count = (int) ($vrm_awf_tab_counts['pending_reviewer'] ?? 0);

    render_header_and_sidebar(
        ['tabs:logic', 'easyui', 'datatables', 'datatables:rowgroup', 'datatables:rowreorder', 'CUSTOM:common.js', 'CUSTOM:vrm_helpers.js'],
        []
    );

?>
<div class="row vrm_approval_workflow">
    <div class="col-12">
        <style>
        .vrm_approval_workflow #pending_assessments_table thead tr.vrm-dt-filter-row th,
        .vrm_approval_workflow #pending_reviewer_assessments_table thead tr.vrm-dt-filter-row th,
        .vrm_approval_workflow #reviewed_assessments_table thead tr.vrm-dt-filter-row th,
        .vrm_approval_workflow #approved_assessments_table thead tr.vrm-dt-filter-row th,
        .vrm_approval_workflow #rejected_assessments_table thead tr.vrm-dt-filter-row th,
        .vrm_approval_workflow #all_assessments_table thead tr.vrm-dt-filter-row th {
            padding: .35rem .25rem;
            vertical-align: middle;
            background: #f8f9fa !important;
            color: #212529;
        }
        .vrm_approval_workflow #pending_assessments_table thead tr.vrm-dt-filter-row input,
        .vrm_approval_workflow #pending_assessments_table thead tr.vrm-dt-filter-row select,
        .vrm_approval_workflow #pending_reviewer_assessments_table thead tr.vrm-dt-filter-row input,
        .vrm_approval_workflow #pending_reviewer_assessments_table thead tr.vrm-dt-filter-row select,
        .vrm_approval_workflow #reviewed_assessments_table thead tr.vrm-dt-filter-row input,
        .vrm_approval_workflow #reviewed_assessments_table thead tr.vrm-dt-filter-row select,
        .vrm_approval_workflow #approved_assessments_table thead tr.vrm-dt-filter-row input,
        .vrm_approval_workflow #approved_assessments_table thead tr.vrm-dt-filter-row select,
        .vrm_approval_workflow #rejected_assessments_table thead tr.vrm-dt-filter-row input,
        .vrm_approval_workflow #rejected_assessments_table thead tr.vrm-dt-filter-row select,
        .vrm_approval_workflow #all_assessments_table thead tr.vrm-dt-filter-row input,
        .vrm_approval_workflow #all_assessments_table thead tr.vrm-dt-filter-row select {
            width: 100%;
        }
        </style>
        <div class="mt-2">
            <h3><?= vrm_lang_esc('VrmApprovalWorkflowTitle', 'Third-Party Risk Management - Approval workflow') ?></h3>
            <p class="text-muted"><?= vrm_lang_esc('VrmApprovalWorkflowSubtitle', 'Review and approve vendor risk assessments') ?></p>
        </div>
        
        <div class="mt-2">
            <nav class="nav nav-tabs">
                <a class="nav-link active" id="all-tab" data-bs-toggle="tab" data-bs-target="#all" type="button" role="tab" aria-controls="all" aria-selected="true"
                   data-label-base="<?= vrm_lang_esc('VrmAllAssessmentsTab', 'All assessments') ?>">
                    <?= vrm_lang_esc('VrmAllAssessmentsTab', 'All assessments') ?> (<?= (int) $vrm_awf_tab_counts['all'] ?>)
                </a>
                <a class="nav-link" id="pending-reviewer-tab" data-bs-toggle="tab" data-bs-target="#pending-reviewer" type="button" role="tab" aria-controls="pending-reviewer" aria-selected="false"
                   data-label-base="<?= vrm_lang_esc('VrmPendingReviewerTab', 'Pending reviewer') ?>">
                    <?= vrm_lang_esc('VrmPendingReviewerTab', 'Pending reviewer') ?> (<?= (int) $vrm_awf_tab_counts['pending_reviewer'] ?>)
                </a>
                <a class="nav-link" id="reviewed-tab" data-bs-toggle="tab" data-bs-target="#reviewed" type="button" role="tab" aria-controls="reviewed" aria-selected="false"
                   data-label-base="<?= vrm_lang_esc('VrmReviewedTab', 'Reviewed') ?>">
                    <?= vrm_lang_esc('VrmReviewedTab', 'Reviewed') ?> (<?= (int) $vrm_awf_tab_counts['reviewed'] ?>)
                </a>
                <a class="nav-link" id="pending-tab" data-bs-toggle="tab" data-bs-target="#pending" type="button" role="tab" aria-controls="pending" aria-selected="false"
                   data-label-base="<?= vrm_lang_esc('VrmPendingApprovalsTab', 'Pending approval') ?>">
                    <?= vrm_lang_esc('VrmPendingApprovalsTab', 'Pending approval') ?> (<?= (int) $vrm_awf_tab_counts['pending'] ?>)
                </a>
                <a class="nav-link" id="approved-tab" data-bs-toggle="tab" data-bs-target="#approved" type="button" role="tab" aria-controls="approved" aria-selected="false"
                   data-label-base="<?= vrm_lang_esc('VrmApprovedTab', 'Approved') ?>">
                    <?= vrm_lang_esc('VrmApprovedTab', 'Approved') ?> (<?= (int) $vrm_awf_tab_counts['approved'] ?>)
                </a>
                <a class="nav-link" id="rejected-tab" data-bs-toggle="tab" data-bs-target="#rejected" type="button" role="tab" aria-controls="rejected" aria-selected="false"
                   data-label-base="<?= vrm_lang_esc('VrmRejectedTab', 'Rejected') ?>">
                    <?= vrm_lang_esc('VrmRejectedTab', 'Rejected') ?> (<?= (int) $vrm_awf_tab_counts['rejected'] ?>)
                </a>
            </nav>
        </div>
        
        <div class="tab-content cust-tab-content" id="content" >
            <!-- All Assessments Tab -->
            <div class="tab-pane active show settings_tab card-body my-2 border" id="all" role="tabpanel" aria-labelledby="all-tab">
                <div class="row mb-3">
                    <div class="col-md-12">
                        <h5 data-heading-base="<?= vrm_lang_esc('VrmAllAssessmentsTab', 'All assessments') ?>">
                            <?= vrm_lang_esc('VrmAllAssessmentsTab', 'All assessments') ?> (<?= (int) $vrm_awf_tab_counts['all'] ?>)
                        </h5>
                    </div>
                </div>
                <table class="table table-bordered table-striped table-hover" width="100%" id="all_assessments_table">
                    <thead>
                        <tr>
                            <th width="12%" data-name="assessment_display_id"><?= vrm_lang_esc('VrmAssessmentId', 'Assessment ID') ?></th>
                            <th width="10%" data-name="document_id"><?= vrm_lang_esc('VrmDocumentId', 'Document ID') ?></th>
                            <th width="16%" data-name="assessment_name"><?= vrm_lang_esc('VrmAssessmentName', 'Assessment name') ?></th>
                            <th width="12%" data-name="requested_by_name"><?= vrm_lang_esc('VrmRequestedBy', 'Requested by') ?></th>
                            <th width="11%" data-name="vendor_name"><?= vrm_lang_esc('VrmFilterVendor', 'Vendor') ?></th>
                            <th width="6%" data-name="assessment_year"><?= vrm_lang_esc('VrmYear', 'Year') ?></th>
                            <th width="10%" data-name="submitted_at"><?= vrm_lang_esc('VrmSubmitted', 'Submitted') ?></th>
                            <th width="14%" data-name="approved_by_team_lead_name"><?= vrm_lang_esc('VrmTeamLeadApproval', 'Team lead approval') ?></th>
                            <th width="9%" class="text-center" data-name="actions"><?= vrm_lang_esc('VrmActions', 'Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>

            <!-- Pending Reviewer Tab -->
            <div class="tab-pane settings_tab card-body my-2 border" id="pending-reviewer" role="tabpanel" aria-labelledby="pending-reviewer-tab">
                <div class="row mb-3">
                    <div class="col-md-12">
                        <h5 data-heading-base="<?= vrm_lang_esc('VrmPendingReviewerHeading', 'Pending reviewer') ?>">
                            <?= vrm_lang_esc('VrmPendingReviewerHeading', 'Pending reviewer') ?> (<?= (int) $vrm_awf_tab_counts['pending_reviewer'] ?>)
                        </h5>
                        <p class="text-muted"><?= vrm_lang_esc('VrmPendingReviewerHelp', 'Assessments where the Team Leader has assigned a reviewer and review is still in progress') ?></p>
                    </div>
                </div>

                <table class="table table-bordered table-striped table-hover" width="100%" id="pending_reviewer_assessments_table">
                    <thead>
                        <tr>
                            <th width="12%" data-name="assessment_display_id"><?= vrm_lang_esc('VrmAssessmentId', 'Assessment ID') ?></th>
                            <th width="10%" data-name="document_id"><?= vrm_lang_esc('VrmDocumentId', 'Document ID') ?></th>
                            <th width="14%" data-name="assessment_name"><?= vrm_lang_esc('VrmAssessmentName', 'Assessment name') ?></th>
                            <th width="11%" data-name="vendor_name"><?= vrm_lang_esc('VrmFilterVendor', 'Vendor') ?></th>
                            <th width="11%" data-name="team_leader_name"><?= vrm_lang_esc('VrmTeamLeader', 'Team Leader') ?></th>
                            <th width="11%" data-name="reviewer_name"><?= vrm_lang_esc('VrmReviewer', 'Reviewer') ?></th>
                            <th width="9%" data-name="reviewer_status"><?= vrm_lang_esc('VrmReviewerStatus', 'Reviewer status') ?></th>
                            <th width="10%" data-name="reviewer_assigned_at"><?= vrm_lang_esc('VrmAssignedAt', 'Assigned at') ?></th>
                            <th width="9%" class="text-center" data-name="actions"><?= vrm_lang_esc('VrmActions', 'Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
                <p id="vrm-pending-reviewer-empty-message" class="text-muted mb-0 d-none"><?= vrm_lang_esc('VrmNoPendingReviewer', 'No assessments are waiting for a reviewer.') ?></p>
            </div>

            <!-- Reviewed Tab -->
            <div class="tab-pane card-body my-2 border" id="reviewed" role="tabpanel" aria-labelledby="reviewed-tab">
                <div class="row mb-3">
                    <div class="col-md-12">
                        <h5 data-heading-base="<?= vrm_lang_esc('VrmReviewedHeading', 'Reviewed') ?>">
                            <?= vrm_lang_esc('VrmReviewedHeading', 'Reviewed') ?> (<?= (int) $vrm_awf_tab_counts['reviewed'] ?>)
                        </h5>
                        <p class="text-muted"><?= vrm_lang_esc('VrmReviewedHelp', 'Assessments where review is complete and awaiting the next workflow step') ?></p>
                    </div>
                </div>
                <table class="table table-bordered table-striped table-hover" width="100%" id="reviewed_assessments_table">
                    <thead>
                        <tr>
                            <th width="12%" data-name="assessment_display_id"><?= vrm_lang_esc('VrmAssessmentId', 'Assessment ID') ?></th>
                            <th width="10%" data-name="document_id"><?= vrm_lang_esc('VrmDocumentId', 'Document ID') ?></th>
                            <th width="16%" data-name="assessment_name"><?= vrm_lang_esc('VrmAssessmentName', 'Assessment name') ?></th>
                            <th width="12%" data-name="requested_by_name"><?= vrm_lang_esc('VrmRequestedBy', 'Requested by') ?></th>
                            <th width="11%" data-name="vendor_name"><?= vrm_lang_esc('VrmFilterVendor', 'Vendor') ?></th>
                            <th width="6%" data-name="assessment_year"><?= vrm_lang_esc('VrmYear', 'Year') ?></th>
                            <th width="10%" data-name="submitted_at"><?= vrm_lang_esc('VrmSubmitted', 'Submitted') ?></th>
                            <th width="14%" data-name="approved_by_team_lead_name"><?= vrm_lang_esc('VrmTeamLeadApproval', 'Team lead approval') ?></th>
                            <th width="9%" class="text-center" data-name="actions"><?= vrm_lang_esc('VrmActions', 'Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>

            <!-- Pending Approval Tab -->
            <div class="tab-pane settings_tab card-body my-2 border" id="pending" role="tabpanel" aria-labelledby="pending-tab">
                <div class="row mb-3">
                    <div class="col-md-12">
                        <h5 data-heading-base="<?= vrm_lang_esc('VrmTeamLeaderApprovals', 'Team leader approvals') ?>"><?= vrm_lang_esc('VrmTeamLeaderApprovals', 'Team leader approvals') ?> (<?= (int) $vrm_awf_tab_counts['pending'] ?>)</h5>
                        <p class="text-muted"><?= vrm_lang_esc('VrmTeamLeaderApprovalsHelp', 'Submitted assessments waiting for Team Lead approval') ?></p>
                    </div>
                </div>

                <table class="table table-bordered table-striped table-hover" width="100%" id="pending_assessments_table">
                    <thead>
                        <tr>
                            <th width="12%" data-name="assessment_display_id"><?= vrm_lang_esc('VrmAssessmentId', 'Assessment ID') ?></th>
                            <th width="10%" data-name="document_id"><?= vrm_lang_esc('VrmDocumentId', 'Document ID') ?></th>
                            <th width="16%" data-name="assessment_name"><?= vrm_lang_esc('VrmAssessmentName', 'Assessment name') ?></th>
                            <th width="12%" data-name="requested_by_name"><?= vrm_lang_esc('VrmRequestedBy', 'Requested by') ?></th>
                            <th width="11%" data-name="vendor_name"><?= vrm_lang_esc('VrmFilterVendor', 'Vendor') ?></th>
                            <th width="6%" data-name="assessment_year"><?= vrm_lang_esc('VrmYear', 'Year') ?></th>
                            <th width="10%" data-name="submitted_at"><?= vrm_lang_esc('VrmSubmitted', 'Submitted') ?></th>
                            <th width="14%" data-name="approved_by_team_lead_name"><?= vrm_lang_esc('VrmTeamLeadApproval', 'Team lead approval') ?></th>
                            <th width="9%" class="text-center" data-name="actions"><?= vrm_lang_esc('VrmActions', 'Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
                <p id="vrm-pending-empty-message" class="text-muted mb-0 d-none"><?= vrm_lang_esc('VrmNoPendingApprovals', 'No assessments are waiting for approval.') ?></p>
            </div>

            <!-- Approved Tab -->
            <div class="tab-pane card-body my-2 border" id="approved" role="tabpanel" aria-labelledby="approved-tab">
                <div class="row mb-3">
                    <div class="col-md-12">
                        <h5 data-heading-base="<?= vrm_lang_esc('VrmApprovedTab', 'Approved') ?>">
                            <?= vrm_lang_esc('VrmApprovedTab', 'Approved') ?> (<?= (int) $vrm_awf_tab_counts['approved'] ?>)
                        </h5>
                    </div>
                </div>
                <table class="table table-bordered table-striped table-hover" width="100%" id="approved_assessments_table">
                    <thead>
                        <tr>
                            <th width="12%" data-name="assessment_display_id"><?= vrm_lang_esc('VrmAssessmentId', 'Assessment ID') ?></th>
                            <th width="10%" data-name="document_id"><?= vrm_lang_esc('VrmDocumentId', 'Document ID') ?></th>
                            <th width="16%" data-name="assessment_name"><?= vrm_lang_esc('VrmAssessmentName', 'Assessment name') ?></th>
                            <th width="12%" data-name="requested_by_name"><?= vrm_lang_esc('VrmRequestedBy', 'Requested by') ?></th>
                            <th width="11%" data-name="vendor_name"><?= vrm_lang_esc('VrmFilterVendor', 'Vendor') ?></th>
                            <th width="6%" data-name="assessment_year"><?= vrm_lang_esc('VrmYear', 'Year') ?></th>
                            <th width="10%" data-name="submitted_at"><?= vrm_lang_esc('VrmSubmitted', 'Submitted') ?></th>
                            <th width="14%" data-name="approved_by_team_lead_name"><?= vrm_lang_esc('VrmTeamLeadApproval', 'Team lead approval') ?></th>
                            <th width="9%" class="text-center" data-name="actions"><?= vrm_lang_esc('VrmActions', 'Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>
            
            <!-- Rejected Tab -->
            <div class="tab-pane card-body my-2 border" id="rejected" role="tabpanel" aria-labelledby="rejected-tab">
                <div class="row mb-3">
                    <div class="col-md-12">
                        <h5 data-heading-base="<?= vrm_lang_esc('VrmRejectedTab', 'Rejected') ?>">
                            <?= vrm_lang_esc('VrmRejectedTab', 'Rejected') ?> (<?= (int) $vrm_awf_tab_counts['rejected'] ?>)
                        </h5>
                    </div>
                </div>
                <table class="table table-bordered table-striped table-hover" width="100%" id="rejected_assessments_table">
                    <thead>
                        <tr>
                            <th width="12%" data-name="assessment_display_id"><?= vrm_lang_esc('VrmAssessmentId', 'Assessment ID') ?></th>
                            <th width="10%" data-name="document_id"><?= vrm_lang_esc('VrmDocumentId', 'Document ID') ?></th>
                            <th width="16%" data-name="assessment_name"><?= vrm_lang_esc('VrmAssessmentName', 'Assessment name') ?></th>
                            <th width="12%" data-name="requested_by_name"><?= vrm_lang_esc('VrmRequestedBy', 'Requested by') ?></th>
                            <th width="11%" data-name="vendor_name"><?= vrm_lang_esc('VrmFilterVendor', 'Vendor') ?></th>
                            <th width="6%" data-name="assessment_year"><?= vrm_lang_esc('VrmYear', 'Year') ?></th>
                            <th width="9%" data-name="updated_at"><?= vrm_lang_esc('VrmSubmitted', 'Submitted') ?></th>
                            <th width="12%" data-name="rejected_by_name"><?= vrm_lang_esc('VrmRejectedBy', 'Rejected by') ?></th>
                            <th width="18%" data-name="rejection_reason"><?= vrm_lang_esc('VrmRejectionReason', 'Rejection reason') ?></th>
                            <th width="9%" class="text-center" data-name="actions"><?= vrm_lang_esc('VrmActions', 'Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Pending count notice (only when there are items to approve; never shown on All tab) -->
<div class="modal fade" id="vrm-pending-approvals-count-modal" tabindex="-1" aria-labelledby="vrm-pending-approvals-count-modal-label" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vrm-pending-approvals-count-modal-label">Pending Approvals</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="mb-0" id="vrm-pending-approvals-count-message"></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" data-bs-dismiss="modal">OK</button>
            </div>
        </div>
    </div>
</div>

<!-- Approval Dialog -->
<div id="approval-dialog" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="approval-dialog-title" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="approval-dialog-title">Assessment Approval</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="approval-form">
                    <input type="hidden" id="approval_assessment_id" name="assessment_id">
                    <input type="hidden" id="approval_level" name="approval_level">
                    <input type="hidden" id="approval_action" name="approval_action">
                    <input type="hidden" name="csrf_token" id="approval_csrf_token" value="<?= htmlspecialchars($vrm_csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                    
                    <div class="row mb-3">
                        <div class="col-md-12">
                            <h6>Assessment Details</h6>
                            <div id="assessment_details" class="alert alert-info">
                                <!-- Assessment details will be loaded here -->
                            </div>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-12">
                            <h6>Approval chain</h6>
                            <ol id="approval-chain-steps" class="list-group list-group-numbered mb-2"></ol>
                            <p id="approval-next-approver" class="small text-muted mb-0"></p>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-12">
                            <h6>Approval history</h6>
                            <div class="table-responsive">
                                <table class="table table-sm table-striped" id="approval-history-table">
                                    <thead>
                                        <tr>
                                            <th>Level</th>
                                            <th>Approver</th>
                                            <th>Decision</th>
                                            <th>When</th>
                                            <th>Comment</th>
                                        </tr>
                                    </thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-md-12">
                            <label for="approval_comments" class="form-label">Comments</label>
                            <textarea class="form-control" id="approval_comments" name="comments" rows="3" placeholder="Enter your approval or rejection comments..."></textarea>
                        </div>
                    </div>
                    
                    <div class="row mb-3" id="rejection_reason_div" style="display: none;">
                        <div class="col-md-12">
                            <label for="rejection_reason" class="form-label">Rejection Reason *</label>
                            <select class="form-select" id="rejection_reason" name="rejection_reason">
                                <option value="">Select Reason</option>
                                <option value="Insufficient Risk Assessment">Insufficient Risk Assessment</option>
                                <option value="Missing Controls">Missing Controls</option>
                                <option value="Inadequate Mitigation">Inadequate Mitigation</option>
                                <option value="Documentation Issues">Documentation Issues</option>
                                <option value="Vendor Compliance Issues">Vendor Compliance Issues</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="reject-assessment">Reject</button>
                <button type="button" class="btn btn-success" id="approve-assessment">Approve</button>
            </div>
        </div>
    </div>
</div>

<!-- Link Signed Document -->
<div id="vrm-link-signed-document-modal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="vrm-link-signed-document-title" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vrm-link-signed-document-title"><?= vrm_lang_esc('VrmLinkSignedDocument', 'Link Signed Document') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small mb-3" id="vrm-link-signed-document-assessment"></p>
                <form id="vrm-link-signed-document-form" novalidate>
                    <input type="hidden" id="vrm_link_signed_assessment_id" name="assessment_id" value="">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label for="vrm_link_signed_document_id" class="form-label"><?= vrm_lang_esc('VrmDocumentId', 'Document ID') ?> *</label>
                            <input type="text" class="form-control" id="vrm_link_signed_document_id" name="document_id" maxlength="255" required>
                        </div>
                        <div class="col-md-4">
                            <label for="vrm_link_signed_at" class="form-label"><?= vrm_lang_esc('VrmSignedAt', 'Signed at') ?> *</label>
                            <input type="datetime-local" class="form-control" id="vrm_link_signed_at" name="signed_at" required>
                        </div>
                        <div class="col-md-4">
                            <label for="vrm_link_verification_url" class="form-label"><?= vrm_lang_esc('VrmVerificationUrl', 'Verification URL') ?> *</label>
                            <input type="url" class="form-control" id="vrm_link_verification_url" name="verification_url" placeholder="https://..." required>
                        </div>
                    </div>
                </form>
                <div class="alert alert-danger d-none mt-3 mb-0" id="vrm-link-signed-document-error" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= vrm_lang_esc('Cancel', 'Cancel') ?></button>
                <button type="button" class="btn btn-primary" id="vrm-link-signed-document-save"><?= vrm_lang_esc('VrmLinkSignedDocument', 'Link Signed Document') ?></button>
            </div>
        </div>
    </div>
</div>

<script>
window.VRM_CSRF = <?= json_encode($vrm_csrf_token) ?>;
$(document).ready(function() {
    var pendingTable, pendingReviewerTable, reviewedTable, approvedTable, rejectedTable, allTable;
    var vrmLastPendingListCount = null;
    var vrmPendingCountPopupShownOnce = false;

    if (window.location.hash === '#approved') {
        var approvedTabElement = document.getElementById('approved-tab');
        if (approvedTabElement && typeof bootstrap !== 'undefined' && bootstrap.Tab) {
            bootstrap.Tab.getOrCreateInstance(approvedTabElement).show();
        } else {
            $('#approved-tab').trigger('click');
        }
    }

    function awfIsAllTabActive() {
        return $('#all-tab').hasClass('active');
    }

    function awfFormatTabCount(count) {
        var n = typeof count === 'number' && !isNaN(count) ? count : 0;
        if (n < 0) {
            n = 0;
        }
        return n > 99 ? '99+' : String(n);
    }

    function awfUpdateTabCount(tabSelector, headingSelector, count) {
        var suffix = awfFormatTabCount(count);
        var base = '';
        var $tab = $(tabSelector);
        if ($tab.length) {
            base = $tab.data('label-base') || $.trim(String($tab.text()).replace(/\s*\(\d+\+?\)\s*$/, ''));
            $tab.text(base + ' (' + suffix + ')');
        }
        if (headingSelector) {
            var $heading = $(headingSelector).first();
            if ($heading.length) {
                var headingBase = $heading.data('heading-base') || base;
                $heading.text(headingBase + ' (' + suffix + ')');
            }
        }
    }

    function awfUpdatePendingTabLabel(count) {
        awfUpdateTabCount('#pending-tab', '#pending h5', count);
    }

    function awfUpdatePendingReviewerTabLabel(count) {
        awfUpdateTabCount('#pending-reviewer-tab', '#pending-reviewer h5', count);
    }

    function awfUpdateAllTabLabel(count) {
        awfUpdateTabCount('#all-tab', '#all h5', count);
    }

    function awfUpdateReviewedTabLabel(count) {
        awfUpdateTabCount('#reviewed-tab', '#reviewed h5', count);
    }

    function awfUpdateApprovedTabLabel(count) {
        awfUpdateTabCount('#approved-tab', '#approved h5', count);
    }

    function awfUpdateRejectedTabLabel(count) {
        awfUpdateTabCount('#rejected-tab', '#rejected h5', count);
    }

    function awfCountFromDtJson(json) {
        if (json && json.data && Array.isArray(json.data)) {
            return json.data.length;
        }
        return 0;
    }

    function awfTogglePendingReviewerEmptyMessage(count) {
        var n = typeof count === 'number' && !isNaN(count) ? count : 0;
        var $msg = $('#vrm-pending-reviewer-empty-message');
        var $table = $('#pending_reviewer_assessments_table');
        if (!$msg.length) {
            return;
        }
        if (n <= 0) {
            $msg.removeClass('d-none');
            if ($table.length) {
                $table.closest('.dataTables_wrapper').addClass('d-none');
            }
        } else {
            $msg.addClass('d-none');
            if ($table.length) {
                $table.closest('.dataTables_wrapper').removeClass('d-none');
            }
        }
    }

    function awfShowPendingApprovalsCountPopup(count) {
        var n = typeof count === 'number' && !isNaN(count) ? count : 0;
        if (n <= 0 || awfIsAllTabActive()) {
            return;
        }
        var msg = n === 1
            ? 'Có <strong>1</strong> assessment đang chờ phê duyệt.'
            : 'Có <strong>' + n + '</strong> assessments đang chờ phê duyệt.';
        $('#vrm-pending-approvals-count-message').html(msg);
        var el = document.getElementById('vrm-pending-approvals-count-modal');
        if (el && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(el).show();
        } else {
            alert(msg.replace(/<[^>]+>/g, ''));
        }
    }

    function awfTogglePendingEmptyMessage(count) {
        var n = typeof count === 'number' && !isNaN(count) ? count : 0;
        var $msg = $('#vrm-pending-empty-message');
        var $table = $('#pending_assessments_table');
        if (!$msg.length) {
            return;
        }
        if (n === 0) {
            $msg.removeClass('d-none');
            if ($table.length) {
                $table.closest('.dataTables_wrapper').addClass('d-none');
            }
        } else {
            $msg.addClass('d-none');
            if ($table.length) {
                $table.closest('.dataTables_wrapper').removeClass('d-none');
            }
        }
    }

    function awfEscapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    /** Plain text for DataTables sort/filter on approval columns. */
    function awfApprovalCellPlainText(row, prefix) {
        var status = row[prefix + '_approval_status'] || '';
        var approver = row[prefix + '_approver_name'] || row['approved_by_' + (prefix === 'risk_coord' ? 'risk_coord' : 'team_lead') + '_name'] || '';
        var pending = row[prefix + '_pending_names'];
        if (Array.isArray(pending)) {
            pending = pending.join(', ');
        }
        if (status === 'approved' || status === 'rejected') {
            return (approver || '') + ' ' + (row[prefix + '_decided_at'] || '');
        }
        if (status === 'pending') {
            return 'Pending ' + (pending || '');
        }
        return status === 'not_required' ? 'Not required' : (approver || pending || '');
    }

    /**
     * @param {string} prefix 'risk_coord' | 'team_lead'
     */
    function awfApprovalCellHtml(row, prefix) {
        var status = row[prefix + '_approval_status'];
        var approver = row[prefix + '_approver_name'];
        var decidedAt = row[prefix + '_decided_at'];
        var pending = row[prefix + '_pending_names'];
        var legacyKey = prefix === 'risk_coord' ? 'approved_by_risk_coord_name' : 'approved_by_team_lead_name';

        if (!status) {
            if (row[legacyKey]) {
                return '<span class="badge bg-success">Approved</span><br><span class="small">' + awfEscapeHtml(row[legacyKey]) + '</span>';
            }
            return '<span class="badge bg-secondary">—</span>';
        }

        if (status === 'approved') {
            var name = approver || row[legacyKey] || '—';
            var html = '<span class="badge bg-success">Approved</span><br><span class="small fw-semibold">' + awfEscapeHtml(name) + '</span>';
            if (decidedAt) {
                html += '<br><span class="small text-muted">' + awfEscapeHtml(decidedAt) + '</span>';
            }
            return html;
        }
        if (status === 'rejected') {
            var rname = approver || '—';
            var rhtml = '<span class="badge bg-danger">Rejected</span><br><span class="small fw-semibold">' + awfEscapeHtml(rname) + '</span>';
            if (decidedAt) {
                rhtml += '<br><span class="small text-muted">' + awfEscapeHtml(decidedAt) + '</span>';
            }
            return rhtml;
        }
        if (status === 'pending') {
            var waiters = Array.isArray(pending) ? pending.join(', ') : (pending || '');
            if (!waiters) {
                waiters = '— (assign role in User Scope Management)';
            }
            return '<span class="badge bg-warning text-dark">Pending</span><br><span class="small">' + awfEscapeHtml(waiters) + '</span>';
        }
        return '<span class="badge bg-secondary">Not required</span>';
    }

    function awfSubmittedCellHtml(row) {
        return '<span class="small">' + awfEscapeHtml(row.submitted_at || row.updated_at || '—') + '</span>';
    }

    function awfRequestedByCellHtml(row) {
        var name = row.requested_by_name || row.submitted_by_name || '—';
        return '<span class="small fw-semibold">' + awfEscapeHtml(name) + '</span>';
    }

    function awfRequestedByPlainText(row) {
        return (row.requested_by_name || row.submitted_by_name || '');
    }

    function awfDocumentIdCellHtml(row) {
        var doc = row.document_id || '';
        if (!doc) {
            return '<span class="text-muted">—</span>';
        }
        return '<code class="small">' + awfEscapeHtml(doc) + '</code>';
    }

    function awfSignedDocumentActionHtml(row) {
        var r = row || {};
        var idStr = r.id != null ? String(r.id) : '';
        if (r.can_link_signed_document) {
            return '<button type="button" class="btn btn-sm btn-primary vrm-link-signed-document" data-id="' + awfEscapeHtml(idStr) + '" data-name="' + awfEscapeHtml(r.assessment_name || '') + '">Link Signed Document</button>';
        }
        if (r.has_signed_document && r.signed_document_verification_url) {
            var url = String(r.signed_document_verification_url);
            return '<a class="btn btn-sm btn-outline-primary" href="' + awfEscapeHtml(url) + '" target="_blank" rel="noopener noreferrer">Verify Document</a>';
        }
        return '';
    }

    function awfDocumentIdColumn() {
        return {
            data: 'document_id',
            render: function(data, type, row) {
                if (type === 'filter' || type === 'sort' || type === 'type') {
                    return row.document_id || '';
                }
                return awfDocumentIdCellHtml(row);
            }
        };
    }

    function awfRequestedByColumn() {
        return {
            data: 'requested_by_name',
            render: function(data, type, row) {
                if (type === 'filter' || type === 'sort' || type === 'type') {
                    return awfRequestedByPlainText(row);
                }
                return awfRequestedByCellHtml(row);
            }
        };
    }

    function awfSubmittedColumn() {
        return {
            data: 'submitted_at',
            render: function(data, type, row) {
                if (type === 'filter' || type === 'sort' || type === 'type') {
                    return row.submitted_at || row.updated_at || '';
                }
                return awfSubmittedCellHtml(row);
            }
        };
    }

    function awfTeamLeadApprovalColumn() {
        return {
            data: 'approved_by_team_lead_name',
            render: function(data, type, row) {
                if (type === 'filter' || type === 'sort' || type === 'type') {
                    return awfApprovalCellPlainText(row, 'team_lead');
                }
                return awfApprovalCellHtml(row, 'team_lead');
            }
        };
    }

    /** Stacked View + downloads; optional HTML below (e.g. approval buttons). */
    function awfAssessmentActionCell(rid, belowDownloadHtml) {
        var id = rid != null && rid !== '' ? String(rid) : '';
        var html = '<div class="d-flex flex-column gap-1 align-items-center">'
            + '<button type="button" class="btn btn-sm btn-info view-assessment" data-id="' + id + '">View</button>'
            + '<button type="button" class="btn btn-sm btn-outline-secondary download-assessment" data-id="' + id + '">Download Excel</button>'
            + '<button type="button" class="btn btn-sm btn-danger" data-id="' + id + '" onclick="downloadPdf(this.dataset.id)">Download PDF</button>';
        if (belowDownloadHtml) {
            html += belowDownloadHtml;
        }
        html += '</div>';
        return html;
    }

    /** Clone header filter row (orderCellsTop). dtGetter() returns DataTable API after init. */
    function awfAttachHeadFilterRow($table, dtGetter) {
        var $thead = $table.find('thead');
        $thead.find('tr:first').clone(true).appendTo($thead).addClass('vrm-dt-filter-row');
        var $hdr = $thead.find('tr:first th');
        $thead.find('tr.vrm-dt-filter-row th').each(function(i) {
            var $th = $(this);
            var name = $th.attr('data-name') || '';
            var label = $hdr.eq(i).text().trim();
            $th.empty();
            if (name === 'actions') {
                $th.html('<span class="text-muted small">—</span>');
                return;
            }
            var $ctl = $('<input type="text" class="form-control form-control-sm" />').attr('placeholder', label);
            $th.append($ctl);
            $ctl.on('input change', function() {
                var v = ($(this).val() || '').trim();
                var dt = dtGetter();
                if (dt) {
                    dt.column(i).search(v).draw();
                }
            });
        });
    }

    // Initialize DataTables
    initializeDataTables();

    function initializeDataTables() {
        if ($('#pending_assessments_table').length) {
        awfAttachHeadFilterRow($('#pending_assessments_table'), function() { return pendingTable; });
        pendingTable = $('#pending_assessments_table').DataTable({
            processing: false,
            serverSide: false,
            order: [],
            orderCellsTop: true,
            scrollX: true,
            ajax: {
                url: '../vrm/api/approval_api.php',
                type: 'POST',
                data: { action: 'list_pending' },
                dataSrc: vrmDtAjaxDataSrc
            },
            columns: [
                { data: 'assessment_display_id' },
                awfDocumentIdColumn(),
                { data: 'assessment_name' },
                awfRequestedByColumn(),
                { data: 'vendor_name' },
                { data: 'assessment_year' },
                awfSubmittedColumn(),
                awfTeamLeadApprovalColumn(),
                {
                    data: null,
                    orderable: false,
                    searchable: false,
                    render: function(data, type, row) {
                        var r = row || {};
                        var rid = r.id;
                        var idStr = rid != null ? String(rid) : '';
                        var below = '';
                        var lv = r.user_pending_level;
                        var pendingStatuses = ['Pending_Approval', 'Submitted', 'PENDING_TEAM_LEADER_APPROVAL'];
                        if (lv && pendingStatuses.indexOf(r.status) !== -1) {
                            below = '<div class="d-flex flex-wrap gap-1 justify-content-center">'
                                + '<button type="button" class="btn btn-sm btn-success vrm-open-approve" data-id="' + idStr + '" data-level="' + lv + '">Approve</button> '
                                + '<button type="button" class="btn btn-sm btn-danger vrm-open-reject" data-id="' + idStr + '" data-level="' + lv + '">Reject</button>'
                                + '</div>';
                        } else if (r.can_final_approve && r.status === 'PENDING_TEAM_LEADER_APPROVAL') {
                            below = '<div class="d-flex flex-wrap gap-1 justify-content-center">'
                                + '<a class="btn btn-sm btn-success" href="risk_assessment.php?id=' + encodeURIComponent(idStr) + '">Final Approve</a>'
                                + '</div>';
                        }
                        return awfAssessmentActionCell(rid, below);
                    }
                }
            ],
            responsive: false,
            pageLength: 25
        });

        pendingTable.on('xhr.dt', function(e, settings, json) {
            var n = 0;
            if (json && json.data && Array.isArray(json.data)) {
                n = json.data.length;
                vrmLastPendingListCount = n;
            }
            awfUpdatePendingTabLabel(n);
            awfTogglePendingEmptyMessage(n);
            if (!vrmPendingCountPopupShownOnce && n > 0 && !awfIsAllTabActive()) {
                vrmPendingCountPopupShownOnce = true;
                awfShowPendingApprovalsCountPopup(n);
            }
            if (n === 0) {
                vrmPendingCountPopupShownOnce = true;
            }
        });
        }

        if ($('#pending_reviewer_assessments_table').length) {
            awfAttachHeadFilterRow($('#pending_reviewer_assessments_table'), function() { return pendingReviewerTable; });
            pendingReviewerTable = $('#pending_reviewer_assessments_table').DataTable({
                processing: false,
                serverSide: false,
                order: [],
                orderCellsTop: true,
                scrollX: true,
                ajax: {
                    url: '../vrm/api/approval_api.php',
                    type: 'POST',
                    data: { action: 'list_pending_reviewer' },
                    dataSrc: vrmDtAjaxDataSrc
                },
                columns: [
                    { data: 'assessment_display_id' },
                    awfDocumentIdColumn(),
                    { data: 'assessment_name' },
                    { data: 'vendor_name' },
                    {
                        data: 'team_leader_name',
                        defaultContent: '',
                        render: function(data) {
                            return data ? String(data) : '—';
                        }
                    },
                    {
                        data: 'reviewer_name',
                        defaultContent: '',
                        render: function(data) {
                            return data ? String(data) : '—';
                        }
                    },
                    {
                        data: 'reviewer_status',
                        defaultContent: '',
                        render: function(data) {
                            return data ? String(data) : '—';
                        }
                    },
                    {
                        data: 'reviewer_assigned_at',
                        defaultContent: '',
                        render: function(data) {
                            return data ? String(data) : '—';
                        }
                    },
                    {
                        data: null,
                        orderable: false,
                        searchable: false,
                        render: function(data, type, row) {
                            var r = row || {};
                            var rid = r.id;
                            var below = '';
                            if (r.is_assigned_reviewer) {
                                below = '<div class="d-flex flex-wrap gap-1 justify-content-center">'
                                    + '<a class="btn btn-sm btn-primary" href="risk_assessment.php?id=' + encodeURIComponent(String(rid || '')) + '">Review</a>'
                                    + '</div>';
                            }
                            return awfAssessmentActionCell(rid, below);
                        }
                    }
                ],
                responsive: false,
                pageLength: 25
            });

            pendingReviewerTable.on('xhr.dt', function(e, settings, json) {
                var n = 0;
                if (json && json.data && Array.isArray(json.data)) {
                    n = json.data.length;
                }
                awfUpdatePendingReviewerTabLabel(n);
                awfTogglePendingReviewerEmptyMessage(n);
            });
        }

        awfAttachHeadFilterRow($('#reviewed_assessments_table'), function() { return reviewedTable; });
        reviewedTable = $('#reviewed_assessments_table').DataTable({
            processing: false,
            serverSide: false,
            order: [],
            orderCellsTop: true,
            scrollX: true,
            ajax: {
                url: '../vrm/api/approval_api.php',
                type: 'POST',
                data: { action: 'list_reviewed' },
                dataSrc: vrmDtAjaxDataSrc
            },
            columns: [
                { data: 'assessment_display_id' },
                awfDocumentIdColumn(),
                { data: 'assessment_name' },
                awfRequestedByColumn(),
                { data: 'vendor_name' },
                { data: 'assessment_year' },
                awfSubmittedColumn(),
                awfTeamLeadApprovalColumn(),
                {
                    data: null,
                    orderable: false,
                    searchable: false,
                    render: function(data, type, row) {
                        var rid = row && row.id != null ? row.id : '';
                        return awfAssessmentActionCell(rid, '');
                    }
                }
            ],
            responsive: false,
            pageLength: 25
        });
        reviewedTable.on('xhr.dt', function(e, settings, json) {
            awfUpdateReviewedTabLabel(awfCountFromDtJson(json));
        });

        awfAttachHeadFilterRow($('#approved_assessments_table'), function() { return approvedTable; });
        approvedTable = $('#approved_assessments_table').DataTable({
            processing: false,
            serverSide: false,
            order: [],
            orderCellsTop: true,
            scrollX: true,
            ajax: {
                url: '../vrm/api/approval_api.php',
                type: 'POST',
                data: { action: 'list_approved' },
                dataSrc: vrmDtAjaxDataSrc
            },
            columns: [
                { data: 'assessment_display_id' },
                awfDocumentIdColumn(),
                { data: 'assessment_name' },
                awfRequestedByColumn(),
                { data: 'vendor_name' },
                { data: 'assessment_year' },
                awfSubmittedColumn(),
                awfTeamLeadApprovalColumn(),
                {
                    data: null,
                    orderable: false,
                    searchable: false,
                    render: function(data, type, row) {
                        var rid = row && row.id != null ? row.id : '';
                        return awfAssessmentActionCell(rid, awfSignedDocumentActionHtml(row));
                    }
                }
            ],
            responsive: false,
            pageLength: 25
        });
        approvedTable.on('xhr.dt', function(e, settings, json) {
            awfUpdateApprovedTabLabel(awfCountFromDtJson(json));
        });

        awfAttachHeadFilterRow($('#rejected_assessments_table'), function() { return rejectedTable; });
        rejectedTable = $('#rejected_assessments_table').DataTable({
            processing: false,
            serverSide: false,
            order: [],
            orderCellsTop: true,
            scrollX: true,
            ajax: {
                url: '../vrm/api/approval_api.php',
                type: 'POST',
                data: { action: 'list_rejected' },
                dataSrc: vrmDtAjaxDataSrc
            },
            columns: [
                { data: 'assessment_display_id' },
                awfDocumentIdColumn(),
                { data: 'assessment_name' },
                awfRequestedByColumn(),
                { data: 'vendor_name' },
                { data: 'assessment_year' },
                awfSubmittedColumn(),
                { data: 'rejected_by_name' },
                { data: 'rejection_reason' },
                {
                    data: null,
                    orderable: false,
                    searchable: false,
                    render: function(data, type, row) {
                        var rid = row && row.id != null ? row.id : '';
                        return awfAssessmentActionCell(rid, '');
                    }
                }
            ],
            responsive: false,
            pageLength: 25
        });
        rejectedTable.on('xhr.dt', function(e, settings, json) {
            awfUpdateRejectedTabLabel(awfCountFromDtJson(json));
        });

        awfAttachHeadFilterRow($('#all_assessments_table'), function() { return allTable; });
        allTable = $('#all_assessments_table').DataTable({
            processing: false,
            serverSide: false,
            order: [],
            orderCellsTop: true,
            scrollX: true,
            ajax: {
                url: '../vrm/api/approval_api.php',
                type: 'POST',
                data: { action: 'list_all' },
                dataSrc: vrmDtAjaxDataSrc
            },
            columns: [
                { data: 'assessment_display_id' },
                awfDocumentIdColumn(),
                { data: 'assessment_name' },
                awfRequestedByColumn(),
                { data: 'vendor_name' },
                { data: 'assessment_year' },
                awfSubmittedColumn(),
                awfTeamLeadApprovalColumn(),
                {
                    data: null,
                    orderable: false,
                    searchable: false,
                    render: function(data, type, row) {
                        var rid = row && row.id != null ? row.id : '';
                        var below = awfSignedDocumentActionHtml(row);
                        return awfAssessmentActionCell(rid, below);
                    }
                }
            ],
            responsive: false,
            pageLength: 25
        });
        allTable.on('xhr.dt', function(e, settings, json) {
            awfUpdateAllTabLabel(awfCountFromDtJson(json));
        });
    }

    function awfFormatSignedAtForApi(value) {
        if (!value) {
            return '';
        }
        var s = String(value).trim();
        if (s.indexOf('T') !== -1) {
            s = s.replace('T', ' ');
            if (s.length === 16) {
                s += ':00';
            }
        }
        return s;
    }

    function awfShowLinkSignedDocumentModal(assessmentId, assessmentName) {
        $('#vrm_link_signed_assessment_id').val(String(assessmentId || ''));
        $('#vrm-link-signed-document-assessment').text(
            'Assessment: ' + (assessmentName || ('#' + assessmentId))
        );
        $('#vrm-link-signed-document-form')[0].reset();
        $('#vrm_link_signed_assessment_id').val(String(assessmentId || ''));
        $('#vrm-link-signed-document-error').addClass('d-none').text('');
        var el = document.getElementById('vrm-link-signed-document-modal');
        if (el && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(el).show();
        } else if (el && $(el).modal) {
            $(el).modal('show');
        }
    }

    $(document).on('click', '.vrm-link-signed-document', function() {
        awfShowLinkSignedDocumentModal($(this).data('id'), $(this).data('name'));
    });

    $('#vrm-link-signed-document-save').on('click', function() {
        var form = document.getElementById('vrm-link-signed-document-form');
        if (form && typeof form.checkValidity === 'function' && !form.checkValidity()) {
            form.reportValidity();
            return;
        }
        var $btn = $(this).prop('disabled', true);
        var $err = $('#vrm-link-signed-document-error');
        $err.addClass('d-none').text('');
        $.ajax({
            url: '../api/vrm/save_signed_document.php',
            type: 'POST',
            dataType: 'json',
            data: {
                assessment_id: $('#vrm_link_signed_assessment_id').val(),
                document_id: $('#vrm_link_signed_document_id').val(),
                signed_at: awfFormatSignedAtForApi($('#vrm_link_signed_at').val()),
                verification_url: $('#vrm_link_verification_url').val(),
                csrf_token: window.VRM_CSRF || ''
            },
            success: function(res) {
                if (res && res.success) {
                    var modalEl = document.getElementById('vrm-link-signed-document-modal');
                    if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                        var inst = bootstrap.Modal.getInstance(modalEl);
                        if (inst) {
                            inst.hide();
                        }
                    }
                    refreshAllTables();
                    alert('Signed document linked successfully');
                    return;
                }
                var msg = (res && res.error) ? res.error : 'Failed to link signed document';
                $err.text(msg).removeClass('d-none');
            },
            error: function(xhr) {
                var msg = 'Failed to connect to server';
                try {
                    var body = xhr.responseJSON || JSON.parse(xhr.responseText || '{}');
                    if (body && body.error) {
                        msg = body.error;
                    }
                } catch (ignore) {}
                $err.text(msg).removeClass('d-none');
            },
            complete: function() {
                $btn.prop('disabled', false);
            }
        });
    });

    $(document).on('click', '.view-assessment', function() {
        var assessmentId = $(this).data('id');
        window.open('risk_assessment.php?id=' + assessmentId, '_blank');
    });

    $(document).on('click', '.download-assessment', function() {
        var assessmentId = $(this).data('id');
        if (assessmentId == null || assessmentId === '') {
            return;
        }
        window.location.href = '../vrm/api/approval_api.php?action=export_assessment&assessment_id=' + encodeURIComponent(assessmentId);
    });

    window.downloadPdf = function(assessmentId) {
        if (assessmentId == null || assessmentId === '') {
            return;
        }
        window.location.href = 'actions/download_pdf.php?id=' + encodeURIComponent(assessmentId);
    };

    $(document).on('click', '.vrm-open-approve', function() {
        openApprovalDialog($(this).data('id'), $(this).data('level'), 'approve');
    });
    $(document).on('click', '.vrm-open-reject', function() {
        openApprovalDialog($(this).data('id'), $(this).data('level'), 'reject');
    });


    function awfParseJsonResponse(response) {
        if (typeof response === 'object') return response;
        try { return JSON.parse(response); } catch (e) { return { success: false, message: 'Invalid response' }; }
    }

    function awfChainStatusBadge(status) {
        var s = (status || 'pending').toLowerCase();
        if (s === 'approved') return '<span class="badge bg-success">Approved</span>';
        if (s === 'rejected') return '<span class="badge bg-danger">Rejected</span>';
        return '<span class="badge bg-warning text-dark">Pending</span>';
    }

    function awfRenderApprovalChain(payload) {
        var $ol = $('#approval-chain-steps').empty();
        var chain = payload.chain || [];
        var current = payload.current_level;
        chain.forEach(function(step) {
            var lv = step.level;
            var label = step.label || ('Level ' + lv);
            var active = (current && parseInt(current, 10) === parseInt(lv, 10)) ? ' list-group-item-primary' : '';
            var html = '<li class="list-group-item d-flex justify-content-between align-items-center' + active + '">'
                + '<span><strong>Level ' + lv + '</strong> — ' + label + '</span>'
                + awfChainStatusBadge(step.status) + '</li>';
            $ol.append(html);
        });
        var next = payload.next_step;
        if (next) {
            $('#approval-next-approver').text('Next approver role: ' + (next.label || next.role_required || ('Level ' + next.level)));
        } else {
            $('#approval-next-approver').text('');
        }
        var $tb = $('#approval-history-table tbody').empty();
        (payload.history || []).forEach(function(h) {
            $tb.append('<tr><td>' + (h.approval_level || '') + '</td><td>' + (h.approver_name || h.approver_id || '') + '</td><td>'
                + (h.decision || '') + '</td><td>' + (h.decided_at || '') + '</td><td>' + (h.comment || '') + '</td></tr>');
        });
    }

    function awfSetModalActionButtons(payload, action) {
        var level = $('#approval_level').val();
        var canAct = false;
        (payload.chain || []).forEach(function(step) {
            if (parseInt(step.level, 10) === parseInt(level, 10)) {
                canAct = action === 'approve' ? !!step.can_approve : !!step.can_reject;
            }
        });
        $('#approve-assessment').toggle(action === 'approve' && canAct);
        $('#reject-assessment').toggle(action === 'reject' && canAct);
    }

    function awfHideApprovalDialog() {
        var modalEl = document.getElementById('approval-dialog');
        if (!modalEl) {
            return;
        }
        var active = document.activeElement;
        if (active && modalEl.contains(active)) {
            active.blur();
        }
        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            var inst = bootstrap.Modal.getInstance(modalEl);
            if (inst) {
                inst.hide();
            }
        } else {
            $('#approval-dialog').modal('hide');
        }
    }

    $('#approval-dialog').on('hide.bs.modal', function () {
        var active = document.activeElement;
        if (active && this.contains(active)) {
            active.blur();
        }
    });

    // Approval dialog actions
    $('#approve-assessment').click(function() {
        var formData = $('#approval-form').serialize();
        formData += '&action=process_approval';
        
        $.ajax({
            url: '../vrm/api/approval_api.php',
            type: 'POST',
            data: formData,
            success: function(response) {
                var data = awfParseJsonResponse(response);
                if (data.success) {
                    awfHideApprovalDialog();
                    refreshAllTables();
                    alert('Assessment approved successfully');
                } else {
                    alert('Error: ' + data.message);
                }
            }
        });
    });

    $('#reject-assessment').click(function() {
        var rejectionReason = $('#rejection_reason').val();
        if ($('#approval_action').val() === 'reject' && !rejectionReason) {
            alert('Please select a rejection reason');
            return;
        }
        
        var formData = $('#approval-form').serialize();
        formData += '&action=process_approval';
        
        $.ajax({
            url: '../vrm/api/approval_api.php',
            type: 'POST',
            data: formData,
            success: function(response) {
                var data = awfParseJsonResponse(response);
                if (data.success) {
                    awfHideApprovalDialog();
                    refreshAllTables();
                    alert('Assessment rejected successfully');
                } else {
                    alert('Error: ' + data.message);
                }
            }
        });
    });

    function openApprovalDialog(assessmentId, level, action) {
        $('#approval_assessment_id').val(assessmentId);
        $('#approval_level').val(level || 1);
        $('#approval_action').val(action);
        $('#approve-assessment, #reject-assessment').hide();

        $.when(
            $.post('../vrm/api/approval_api.php', { action: 'get_assessment', id: assessmentId }),
            $.post('../vrm/api/approval_api.php', { action: 'get_approval_chain', assessment_id: assessmentId })
        ).done(function(assessRes, chainRes) {
            var data = awfParseJsonResponse(assessRes[0]);
            var chainPayload = awfParseJsonResponse(chainRes[0]);
            if (!data.success) {
                alert(data.message || 'Failed to load assessment');
                return;
            }
            var assessment = data.assessment;
            $('#assessment_details').html(
                '<strong>Vendor:</strong> ' + assessment.vendor_name + '<br>'
                + '<strong>Assessment:</strong> ' + assessment.assessment_name + '<br>'
                + '<strong>Year:</strong> ' + assessment.assessment_year + '<br>'
                + '<strong>Requested by:</strong> ' + assessment.requested_by_name + '<br>'
                + '<strong>Status:</strong> ' + assessment.status
            );
            if (chainPayload.success) {
                awfRenderApprovalChain(chainPayload);
                awfSetModalActionButtons(chainPayload, action);
            }
            if (action === 'reject') {
                $('#rejection_reason_div').show();
                $('#rejection_reason').prop('required', true);
            } else {
                $('#rejection_reason_div').hide();
                $('#rejection_reason').prop('required', false);
            }
            var title = 'Level ' + level + (action === 'approve' ? ' — Approve' : ' — Reject');
            $('#approval-dialog .modal-title').text(title);
            var modalEl = document.getElementById('approval-dialog');
            if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            } else {
                $('#approval-dialog').modal('show');
            }
        });
    }

    function refreshAllTables() {
        if (pendingTable) {
            pendingTable.ajax.reload();
        }
        if (pendingReviewerTable) {
            pendingReviewerTable.ajax.reload();
        }
        if (reviewedTable) {
            reviewedTable.ajax.reload();
        }
        approvedTable.ajax.reload();
        rejectedTable.ajax.reload();
        allTable.ajax.reload();
    }

    $('a[data-bs-toggle="tab"]').on('shown.bs.tab', function(e) {
        if (awfIsAllTabActive()) {
            return;
        }
        var n = vrmLastPendingListCount;
        if (typeof n === 'number' && n > 0 && !vrmPendingCountPopupShownOnce) {
            vrmPendingCountPopupShownOnce = true;
            awfShowPendingApprovalsCountPopup(n);
        }
    });
});
</script>

<?php
    // Render the footer
    render_footer();
?>
