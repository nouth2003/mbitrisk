<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/control_proposal_engine.php');

/**
 * Control proposals panel on Target tab (P6.5).
 */
function display_ce_control_proposals_panel(int $risk_display_id, bool $can_edit = true): void
{
    global $escaper, $lang;

    if (!ce_ui_is_active() || !ce_proposal_tables_ready()) {
        return;
    }

    $groups = ce_proposal_group_lifecycle_for_risk($risk_display_id);
    $proposals = array_merge($groups['proposed'], $groups['approved'], $groups['active'], $groups['rejected']);
    $title = $lang['ControlProposalsTitle'] ?? 'Control Proposals';
    $intro = $lang['ControlProposalsLifecycleIntro']
        ?? 'Simulation → Proposal → Approval → Active control on this risk.';
    $empty = $lang['ControlProposalsEmpty'] ?? 'No control proposals for this risk yet.';
    $create_label = $lang['CreateControlProposal'] ?? 'Create Proposal';
    $promote_label = $lang['PromoteToControlLibrary'] ?? 'Promote to Control Library';
    $activate_label = $lang['PromoteToActiveControl'] ?? 'Promote to Active Control';
    $section_proposed = $lang['ControlLifecycleProposed'] ?? 'Proposed (Planned)';
    $section_approved = $lang['ControlLifecycleApproved'] ?? 'Approved (Ready)';
    $section_active = $lang['ControlLifecycleActive'] ?? 'Active on Risk';
    $approve_label = $lang['Approve'] ?? 'Approve';
    $reject_label = $lang['Reject'] ?? 'Reject';
    $submit_label = $lang['SubmitProposal'] ?? 'Submit Proposal';
    $ce_col = $lang['ControlEffectiveness'] ?? 'CE';
    $status_col = $lang['Status'] ?? 'Status';
    $row_count = count($proposals);
    $header_suffix = "<span class='badge bg-secondary ms-2'>" . (int) $row_count . '</span>';
    $wrap_attrs = " data-risk-id='" . (int) $risk_display_id . "'";

    if (!function_exists('ce_render_intel_collapsible_panel')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }

    ce_render_intel_collapsible_panel(
        'control-proposals',
        $risk_display_id,
        $title,
        static function () use (
            $escaper,
            $lang,
            $intro,
            $empty,
            $proposals,
            $groups,
            $risk_display_id,
            $can_edit,
            $create_label,
            $section_proposed,
            $section_approved,
            $section_active,
            $submit_label,
            $approve_label,
            $reject_label,
            $promote_label,
            $activate_label,
            $ce_col,
            $status_col
        ): void {
            if ($can_edit && ce_proposal_can_create()) {
                echo "<div class='d-flex justify-content-end mb-2'>";
                echo "<button type='button' class='btn btn-sm btn-outline-primary ce-proposal-create-btn'"
                    . " data-risk-id='" . (int) $risk_display_id . "'>"
                    . $escaper->escapeHtml($create_label) . '</button>';
                echo '</div>';
            }

            echo "<p class='text-muted mb-2'>" . $escaper->escapeHtml($intro) . '</p>';

            if ($proposals === []) {
                echo "<div class='alert alert-light border mb-0'>" . $escaper->escapeHtml($empty) . '</div>';

                return;
            }

            $sections = [
                'proposed' => $section_proposed,
                'approved' => $section_approved,
                'active' => $section_active,
            ];
            foreach ($sections as $bucket => $section_title) {
                $rows = $groups[$bucket] ?? [];
                if ($rows === []) {
                    continue;
                }
                echo "<h6 class='fw-semibold mt-2 mb-1'>" . $escaper->escapeHtml($section_title) . '</h6>';
                echo "<div class='table-responsive mb-2'>";
                echo "<table class='table table-sm table-bordered mb-0 ce-proposals-table'>";
                echo '<thead><tr>';
                echo '<th>' . $escaper->escapeHtml($lang['Title'] ?? 'Title') . '</th>';
                echo '<th class="text-center">' . $escaper->escapeHtml($ce_col) . '</th>';
                echo '<th class="text-center">' . $escaper->escapeHtml($status_col) . '</th>';
                echo '<th class="text-end">' . $escaper->escapeHtml($lang['Actions'] ?? 'Actions') . '</th>';
                echo '</tr></thead><tbody>';
                foreach ($rows as $row) {
                    ce_proposal_render_lifecycle_row($row, $risk_display_id, $can_edit, [
                        'submit' => $submit_label,
                        'approve' => $approve_label,
                        'reject' => $reject_label,
                        'promote_library' => $promote_label,
                        'activate' => $activate_label,
                    ]);
                }
                echo '</tbody></table></div>';
            }
        },
        $header_suffix,
        '',
        'ce-proposals-panel',
        $wrap_attrs
    );
}

/**
 * @param array<string, string> $labels
 */
function ce_proposal_render_lifecycle_row(
    array $row,
    int $risk_display_id,
    bool $can_edit,
    array $labels
): void {
    global $escaper;

    $pid = (int) ($row['id'] ?? 0);
    $status = (string) ($row['status'] ?? '');
    $bucket = ce_proposal_lifecycle_bucket($row);
    $badge = ce_proposal_status_badge_class($status);
    $status_label = ce_proposal_status_label($status);
    $ce_l = number_format((float) ($row['ce_likelihood'] ?? 0) * 100, 0);
    $ce_i = number_format((float) ($row['ce_impact'] ?? 0) * 100, 0);
    $ptitle = (string) ($row['title'] ?? '');
    $is_promoted = $status === CE_PROPOSAL_STATUS_PROMOTED
        || (int) ($row['promoted_control_id'] ?? 0) > 0;

    echo "
        <tr data-proposal-id='" . $pid . "' data-lifecycle-bucket='" . $escaper->escapeHtml($bucket) . "'>
            <td>" . $escaper->escapeHtml($ptitle) . "</td>
            <td class='text-center text-muted'>L " . $escaper->escapeHtml($ce_l)
        . "% / I " . $escaper->escapeHtml($ce_i) . "%</td>
            <td class='text-center'>
                <span class='badge bg-" . $escaper->escapeHtml($badge) . "'>"
        . $escaper->escapeHtml($status_label) . "</span>
            </td>
            <td class='text-end text-nowrap ce-proposal-actions'>
    ";

    if ($bucket === 'proposed'
        && $status === CE_PROPOSAL_STATUS_DRAFT
        && $can_edit
        && ce_proposal_can_create()
    ) {
        echo "
            <button type='button' class='btn btn-xs btn-outline-secondary ce-proposal-submit-btn'
                data-proposal-id='" . $pid . "' data-risk-id='" . (int) $risk_display_id . "'>"
            . $escaper->escapeHtml($labels['submit'] ?? 'Submit') . "</button>
        ";
    }

    if ($bucket === 'proposed'
        && in_array($status, [CE_PROPOSAL_STATUS_UNDER_REVIEW, CE_PROPOSAL_STATUS_PROPOSED], true)
        && ce_proposal_can_approve()
    ) {
        echo "
            <button type='button' class='btn btn-xs btn-outline-success ce-proposal-approve-btn'
                data-proposal-id='" . $pid . "'>" . $escaper->escapeHtml($labels['approve'] ?? 'Approve') . "</button>
            <button type='button' class='btn btn-xs btn-outline-danger ce-proposal-reject-btn'
                data-proposal-id='" . $pid . "'>" . $escaper->escapeHtml($labels['reject'] ?? 'Reject') . "</button>
        ";
    }

    if ($bucket === 'approved' && ce_proposal_can_activate_on_risk()) {
        echo "
            <button type='button' class='btn btn-xs btn-success ce-proposal-activate-btn'
                data-proposal-id='" . $pid . "' data-risk-id='" . (int) $risk_display_id . "'>"
            . $escaper->escapeHtml($labels['activate'] ?? 'Activate') . "</button>
        ";
        if (ce_proposal_can_promote() && !$is_promoted) {
            echo "
            <button type='button' class='btn btn-xs btn-outline-primary ce-proposal-promote-btn'
                data-proposal-id='" . $pid . "'>"
                . $escaper->escapeHtml($labels['promote_library'] ?? 'Library') . "</button>
            ";
        }
        if ($is_promoted) {
            $library_id = (int) ($row['promoted_control_id'] ?? 0);
            if ($library_id > 0) {
                echo "<span class='text-muted ms-1'>Library #" . $library_id . "</span>";
            } else {
                echo "<span class='text-muted ms-1'>"
                    . $escaper->escapeHtml($lang['ControlProposalPromotedLabel'] ?? 'Promoted to library')
                    . "</span>";
            }
        }
    }

    if ($bucket === 'active') {
        $cid = (int) ($row['activated_control_id'] ?? $row['promoted_control_id'] ?? 0);
        if ($cid > 0) {
            echo "<span class='text-muted'>Control #" . $cid . "</span>";
        }
    }

    echo "
            </td>
        </tr>
    ";
}

/**
 * Modal + inline handlers (same pattern as Implementation Plan modal).
 */
function ce_render_control_proposal_modal_once(int $default_risk_id = 0): void
{
    global $escaper, $lang;

    static $rendered = false;
    if ($rendered) {
        return;
    }
    $rendered = true;

    $modal_title = $lang['CreateControlProposal'] ?? 'Create Proposal';
    $save_draft = $lang['SaveDraft'] ?? 'Save Draft';
    $submit = $lang['SubmitProposal'] ?? 'Submit Proposal';
    $source_manual = $lang['ControlProposalSourceManual'] ?? 'Manual';
    $source_rec = $lang['ControlProposalSourceRecommended'] ?? 'Recommended';

    echo "
        <style>
            #ceControlProposalModal.modal { z-index: 2005 !important; }
            #ceControlProposalModal.modal.show { pointer-events: auto !important; }
            #ceControlProposalModal.modal.show .modal-dialog,
            #ceControlProposalModal.modal.show .modal-content,
            #ceControlProposalModal.modal.show .modal-footer .btn {
                pointer-events: auto !important;
            }
        </style>
        <div class='modal fade ce-proposal-modal' id='ceControlProposalModal' tabindex='-1'
            aria-labelledby='ceControlProposalModalLabel' aria-hidden='true' data-bs-backdrop='true'>
            <div class='modal-dialog modal-dialog-centered'>
                <div class='modal-content'>
                    <div class='modal-header py-2'>
                        <h5 class='modal-title' id='ceControlProposalModalLabel'>"
        . $escaper->escapeHtml($modal_title) . "</h5>
                        <button type='button' class='btn-close' data-bs-dismiss='modal' aria-label='Close'></button>
                    </div>
                    <div class='modal-body'>
                        <input type='hidden' id='ce-proposal-risk-id' value='" . (int) $default_risk_id . "' />
                        <div class='ce-proposal-form-wrap' data-risk-id='" . (int) $default_risk_id . "'>
                            <div class='mb-2'>
                                <label class='form-label small'>" . $escaper->escapeHtml($lang['Title'] ?? 'Title') . "</label>
                                <input type='text' id='ce-proposal-title' class='form-control form-control-sm' maxlength='255' />
                            </div>
                            <div class='mb-2'>
                                <label class='form-label small'>" . $escaper->escapeHtml($lang['Description'] ?? 'Description') . "</label>
                                <textarea id='ce-proposal-description' class='form-control form-control-sm' rows='3'></textarea>
                            </div>
                            <div class='row g-2 mb-2'>
                                <div class='col-6'>
                                    <label class='form-label small'>"
        . $escaper->escapeHtml($lang['Likelihood'] ?? 'Likelihood') . " (%)</label>
                                    <input type='number' id='ce-proposal-ce-l' class='form-control form-control-sm'
                                        min='0' max='100' step='1' value='0' />
                                </div>
                                <div class='col-6'>
                                    <label class='form-label small'>"
        . $escaper->escapeHtml($lang['Impact'] ?? 'Impact') . " (%)</label>
                                    <input type='number' id='ce-proposal-ce-i' class='form-control form-control-sm'
                                        min='0' max='100' step='1' value='0' />
                                </div>
                            </div>
                            <div class='mb-2'>
                                <label class='form-label small'>" . $escaper->escapeHtml($lang['Source'] ?? 'Source') . "</label>
                                <select id='ce-proposal-source' class='form-select form-select-sm'>
                                    <option value='manual'>" . $escaper->escapeHtml($source_manual) . "</option>
                                    <option value='recommended'>" . $escaper->escapeHtml($source_rec) . "</option>
                                </select>
                            </div>
                            <div class='d-none' id='ce-proposal-reuse-panel'>
                                <div class='alert alert-warning small py-2 mb-1' id='ce-proposal-reuse-msg'></div>
                                <div class='d-flex flex-wrap gap-2' id='ce-proposal-reuse-actions'>
                                    <button type='button' class='btn btn-sm btn-warning d-none' id='ce-proposal-reuse-control-btn'>"
        . $escaper->escapeHtml($lang['ControlReuseExistingBtn'] ?? 'Reuse Existing Control') . "</button>
                                    <button type='button' class='btn btn-sm btn-outline-warning d-none' id='ce-proposal-link-proposal-btn'>"
        . $escaper->escapeHtml($lang['ControlReuseLinkProposalBtn'] ?? 'Link Proposal') . "</button>
                                    <button type='button' class='btn btn-sm btn-outline-secondary d-none' id='ce-proposal-force-new-btn'>"
        . $escaper->escapeHtml($lang['ControlReuseCreateNewBtn'] ?? 'Create New') . "</button>
                                </div>
                            </div>
                            <div class='alert alert-success d-none small py-2' id='ce-proposal-reuse-ok'></div>
                            <input type='hidden' id='ce-proposal-reuse-outcome' value='' />
                        </div>
                    </div>
                    <div class='modal-footer py-2'>
                        <button type='button' class='btn btn-sm btn-secondary' data-bs-dismiss='modal'>"
        . $escaper->escapeHtml($lang['Cancel'] ?? 'Cancel') . "</button>
                        <button type='button' class='btn btn-sm btn-outline-primary' id='ce-proposal-save-draft-btn'>"
        . $escaper->escapeHtml($save_draft) . "</button>
                        <button type='button' class='btn btn-sm btn-primary' id='ce-proposal-save-submit-btn'>"
        . $escaper->escapeHtml($submit) . "</button>
                    </div>
                </div>
            </div>
        </div>
    ";
}

function ce_render_control_proposal_assets_once(int $risk_display_id): void
{
    if (!ce_proposal_can_create()) {
        return;
    }
    ce_render_control_proposal_modal_once($risk_display_id);
}

/** @deprecated Use ce_render_control_proposal_modal_once() */
function display_ce_control_proposal_modal(int $risk_display_id): void
{
    ce_render_control_proposal_modal_once($risk_display_id);
}

/** @deprecated Handlers live in js/simplerisk/pages/mitigation_ce.js */
function display_ce_control_proposal_scripts(): void
{
}

/** @deprecated Prefill handled in mitigation_ce.js */
function ce_proposal_prefill_script(int $risk_display_id): void
{
}
