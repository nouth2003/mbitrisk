<?php

declare(strict_types=1);

require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');

/**
 * P6.8 — Target CE change proposals panel + modal.
 */
function display_ce_target_ce_proposals_panel(int $risk_display_id, bool $can_edit = true): void
{
    global $escaper, $lang;

    if (!ce_ui_is_active() || !ce_target_ce_proposal_tables_ready()) {
        return;
    }

    $internal_id = get_internal_risk_id($risk_display_id);
    $rows = ce_target_ce_proposal_enrich_rows(ce_target_ce_proposal_list_for_risk($internal_id));
    $title = $lang['CeChangeProposalsTitle'] ?? 'CE Change Proposals';
    $intro = $lang['CeChangeProposalsIntro']
        ?? 'Target CE changes require proposal, approval, and apply — no direct edits.';
    $empty = $lang['CeChangeProposalsEmpty'] ?? 'No target CE change proposals for this risk yet.';
    $submit_label = $lang['SubmitProposal'] ?? 'Submit';
    $approve_label = $lang['Approve'] ?? 'Approve';
    $reject_label = $lang['Reject'] ?? 'Reject';
    $row_count = count($rows);
    $header_suffix = "<span class='badge bg-secondary ms-2'>" . (int) $row_count . '</span>';
    $wrap_attrs = " data-risk-id='" . (int) $risk_display_id . "'";

    if (!function_exists('ce_render_intel_collapsible_panel')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }

    ce_render_intel_collapsible_panel(
        'ce-change-proposals',
        $risk_display_id,
        $title,
        static function () use (
            $escaper,
            $lang,
            $intro,
            $empty,
            $rows,
            $submit_label,
            $approve_label,
            $reject_label,
            $can_edit
        ): void {
            echo "<p class='text-muted mb-2'>" . $escaper->escapeHtml($intro) . '</p>';

            if ($rows === []) {
                echo "<div class='alert alert-light border mb-0'>" . $escaper->escapeHtml($empty) . '</div>';

                return;
            }

            echo "<div class='table-responsive'>";
            echo "<table class='table table-sm table-bordered mb-0 ce-target-ce-proposals-table'>";
            echo '<thead><tr>';
            echo '<th>#</th>';
            echo '<th>' . $escaper->escapeHtml($lang['Control'] ?? 'Control') . '</th>';
            echo '<th>' . $escaper->escapeHtml($lang['Field'] ?? 'Field') . '</th>';
            echo '<th class="text-center">' . $escaper->escapeHtml($lang['Change'] ?? 'Change') . '</th>';
            echo '<th>' . $escaper->escapeHtml($lang['Reason'] ?? 'Reason') . '</th>';
            echo '<th>' . $escaper->escapeHtml($lang['Status'] ?? 'Status') . '</th>';
            echo '<th>' . $escaper->escapeHtml($lang['CreatedBy'] ?? 'Created by') . '</th>';
            echo '<th class="text-end">' . $escaper->escapeHtml($lang['Actions'] ?? 'Actions') . '</th>';
            echo '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $pid = (int) ($row['id'] ?? 0);
                $status = (string) ($row['status'] ?? '');
                $reason_short = $escaper->escapeHtml(mb_strlen((string) ($row['reason'] ?? '')) > 60
                    ? mb_substr((string) $row['reason'], 0, 57) . '...'
                    : (string) ($row['reason'] ?? ''));
                echo "<tr data-proposal-id='" . $pid . "'>";
                echo '<td>' . $pid . '</td>';
                echo '<td>' . $escaper->escapeHtml((string) ($row['control_name'] ?? '')) . '</td>';
                echo '<td>' . $escaper->escapeHtml((string) ($row['field_label'] ?? '')) . '</td>';
                echo '<td class="text-center">' . (int) ($row['old_value'] ?? 0) . ' → ' . (int) ($row['new_value'] ?? 0) . '</td>';
                echo '<td>' . $reason_short . '</td>';
                echo "<td><span class='badge " . $escaper->escapeHtml((string) ($row['status_badge'] ?? 'bg-secondary')) . "'>"
                    . $escaper->escapeHtml((string) ($row['status_label'] ?? $status)) . '</span></td>';
                echo '<td>' . $escaper->escapeHtml((string) ($row['created_by_name'] ?? '')) . '</td>';
                echo '<td class="text-end text-nowrap">';
                if ($can_edit && $status === CE_TARGET_CE_PROPOSAL_STATUS_DRAFT
                    && (int) ($row['created_by'] ?? 0) === (int) ($_SESSION['uid'] ?? 0)) {
                    echo "<button type='button' class='btn btn-sm btn-outline-primary ce-target-ce-proposal-submit-btn'"
                        . " data-proposal-id='" . $pid . "'>" . $escaper->escapeHtml($submit_label) . '</button>';
                }
                if ($can_edit && ce_target_ce_proposal_can_approve() && $status === CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED) {
                    echo "<button type='button' class='btn btn-sm btn-success ce-target-ce-proposal-approve-btn'"
                        . " data-proposal-id='" . $pid . "'>" . $escaper->escapeHtml($approve_label) . '</button>';
                    echo "<button type='button' class='btn btn-sm btn-outline-danger ce-target-ce-proposal-reject-btn'"
                        . " data-proposal-id='" . $pid . "'>" . $escaper->escapeHtml($reject_label) . '</button>';
                }
                echo '</td></tr>';
            }
            echo '</tbody></table></div>';
        },
        $header_suffix,
        '',
        'ce-target-ce-proposals-panel',
        $wrap_attrs
    );
}

function ce_render_target_ce_proposal_modal_once(int $default_risk_id = 0): void
{
    global $escaper, $lang;

    if (defined('CE_TARGET_CE_PROPOSAL_MODAL_EMITTED')) {
        return;
    }
    define('CE_TARGET_CE_PROPOSAL_MODAL_EMITTED', true);

    $reason_label = $lang['Reason'] ?? 'Reason';
    $evidence_label = $lang['Evidence'] ?? 'Evidence';
    $submit_label = $lang['CreateProposal'] ?? 'Create Proposal';

    echo "
        <div class='modal fade' id='ceTargetCeProposalModal' tabindex='-1' aria-hidden='true'>
            <div class='modal-dialog'>
                <div class='modal-content'>
                    <div class='modal-header'>
                        <h5 class='modal-title'>" . $escaper->escapeHtml($lang['CeTargetProposalModalTitle'] ?? 'Target CE Change Proposal') . "</h5>
                        <button type='button' class='btn-close' data-bs-dismiss='modal' aria-label='Close'></button>
                    </div>
                    <div class='modal-body'>
                        <input type='hidden' id='ce-target-proposal-risk-id' value='" . (int) $default_risk_id . "' />
                        <input type='hidden' id='ce-target-proposal-control-id' value='' />
                        <div class='mb-2'>
                            <label class='form-label fw-semibold'>" . $escaper->escapeHtml($lang['Control'] ?? 'Control') . "</label>
                            <div id='ce-target-proposal-control-label' class='form-control-plaintext small text-muted'>—</div>
                        </div>
                        <div class='row g-2 mb-2'>
                            <div class='col-6'>
                                <label class='form-label fw-semibold'>" . $escaper->escapeHtml($lang['ControlEffectivenessLikelihood'] ?? 'CE Likelihood') . " (%)</label>
                                <input type='number' class='form-control' id='ce-target-proposal-new-l' min='0' max='100' step='0.1' disabled />
                                <input type='hidden' id='ce-target-proposal-field-l-changed' value='0' />
                            </div>
                            <div class='col-6'>
                                <label class='form-label fw-semibold'>" . $escaper->escapeHtml($lang['ControlEffectivenessImpact'] ?? 'CE Impact') . " (%)</label>
                                <input type='number' class='form-control' id='ce-target-proposal-new-i' min='0' max='100' step='0.1' disabled />
                                <input type='hidden' id='ce-target-proposal-field-i-changed' value='0' />
                            </div>
                        </div>
                        <div class='mb-2'>
                            <label class='form-label fw-semibold' for='ce-target-proposal-reason'>" . $escaper->escapeHtml($reason_label) . " <span class='text-danger'>*</span></label>
                            <textarea class='form-control' id='ce-target-proposal-reason' rows='3'></textarea>
                        </div>
                        <div class='mb-0'>
                            <label class='form-label fw-semibold' for='ce-target-proposal-evidence'>" . $escaper->escapeHtml($evidence_label) . "</label>
                            <input type='text' class='form-control' id='ce-target-proposal-evidence' />
                        </div>
                    </div>
                    <div class='modal-footer'>
                        <button type='button' class='btn btn-secondary' data-bs-dismiss='modal'>" . $escaper->escapeHtml($lang['Cancel'] ?? 'Cancel') . "</button>
                        <button type='button' class='btn btn-primary' id='ce-target-proposal-submit-btn'>" . $escaper->escapeHtml($submit_label) . "</button>
                    </div>
                </div>
            </div>
        </div>
    ";
}

function ce_render_target_ce_proposal_assets_once(int $risk_display_id): void
{
    ce_render_target_ce_proposal_modal_once($risk_display_id);
    if (ce_target_ce_proposal_enabled()) {
        echo "<script>window.CE_TARGET_CE_PROPOSAL_ENABLED = true;</script>\n";
        echo "<script>window.CE_TARGET_CE_PROPOSAL_CAN_APPROVE = "
            . (ce_target_ce_proposal_can_approve() ? 'true' : 'false') . ";</script>\n";
        echo "<script>(function(){function m(){var el=document.getElementById('ceTargetCeProposalModal');if(el&&el.parentNode!==document.body){document.body.appendChild(el);}}if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',m);}else{m();}})();</script>\n";
    }
}
