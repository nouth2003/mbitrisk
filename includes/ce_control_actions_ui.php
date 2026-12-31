<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
require_once realpath(__DIR__ . '/ce_control_actions.php');

function ce_implementation_plan_status_label(string $status): string
{
    global $lang;

    $map = [
        'planned' => $lang['ControlActionStatusPlanned'] ?? 'Planned',
        'in_progress' => $lang['ControlActionStatusInProgress'] ?? 'In progress',
        'implemented' => $lang['ControlActionStatusImplemented'] ?? 'Implemented',
        'verified' => $lang['ControlActionStatusVerified'] ?? 'Verified',
    ];

    return $map[$status] ?? $status;
}

/**
 * Implementation plan tracker + create-plan modal (Target Risk tab).
 */
function display_ce_implementation_plan_panel(int $risk_display_id): void
{
    global $escaper, $lang;

    if (!ce_ui_is_active() || !ce_control_actions_table_exists()) {
        return;
    }

    $internal_id = get_internal_risk_id($risk_display_id);
    if ($internal_id <= 0) {
        return;
    }

    $actions = ce_control_actions_list_for_risk($internal_id);
    $title = $lang['ImplementationPlanTitle'] ?? 'Control implementation plan';
    $empty = $lang['ImplementationPlanEmpty'] ?? 'No implementation actions yet. Use recommendations below to create a plan.';
    $col_control = $lang['Control'] ?? 'Control';
    $col_maturity = $lang['MaturityTransition'] ?? 'Maturity';
    $col_owner = $lang['ImplementationOwner'] ?? 'Implementation Owner';
    $col_due = $lang['DueDate'] ?? 'Due date';
    $col_status = $lang['Status'] ?? 'Status';
    $col_actions = $lang['Actions'] ?? 'Actions';
    $complete_label = $lang['CompleteImplementation'] ?? 'Complete';
    $start_label = $lang['MarkInProgress'] ?? 'Start';

    if (!function_exists('ce_render_risk_flow_editor_panel')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }

    $count_suffix = " (<span class='risk-flow-editor-count'>" . count($actions) . '</span>)';

    ce_render_risk_flow_editor_panel(
        'implementation-plan',
        $risk_display_id,
        $title,
        static function () use (
            $escaper,
            $actions,
            $empty,
            $col_control,
            $col_maturity,
            $col_owner,
            $col_due,
            $col_status,
            $col_actions,
            $complete_label,
            $start_label,
            $lang
        ): void {
            if ($actions === []) {
                echo "
                    <div class='alert alert-info mb-0 small'>" . $escaper->escapeHtml($empty) . "</div>
                ";

                return;
            }

            echo "
                    <div class='table-responsive'>
                        <table class='table table-bordered table-sm mb-0'>
                            <thead>
                                <tr>
                                    <th>" . $escaper->escapeHtml($col_control) . "</th>
                                    <th class='text-center'>" . $escaper->escapeHtml($col_maturity) . "</th>
                                    <th>" . $escaper->escapeHtml($col_owner) . "</th>
                                    <th>" . $escaper->escapeHtml($col_due) . "</th>
                                    <th class='text-center'>" . $escaper->escapeHtml($col_status) . "</th>
                                    <th class='text-center'>" . $escaper->escapeHtml($col_actions) . "</th>
                                </tr>
                            </thead>
                            <tbody>
            ";

            foreach ($actions as $action) {
                $action_id = (int) ($action['id'] ?? 0);
                $control_id = (int) ($action['control_id'] ?? 0);
                $label = trim((string) ($action['control_number'] ?? '') . ' ' . (string) ($action['short_name'] ?? ''));
                if ($label === '') {
                    $label = $control_id > 0 ? ('#' . $control_id) : ('Action #' . $action_id);
                }
                $maturity = (int) ($action['current_maturity'] ?? 0) . ' → ' . (int) ($action['target_maturity'] ?? 0);
                if (($action['action_type'] ?? '') === 'apply_planned_ce') {
                    $maturity = $lang['ControlActionApplyPlannedCE'] ?? 'Apply planned CE → current';
                }
                $owner_id = (int) ($action['owner_user_id'] ?? 0);
                $owner_name = $owner_id > 0 && function_exists('get_name_by_value')
                    ? (string) get_name_by_value('user', $owner_id)
                    : '—';
                $due = !empty($action['due_date']) ? (string) $action['due_date'] : '—';
                $status = (string) ($action['status'] ?? 'planned');
                $status_label = ce_implementation_plan_status_label($status);
                $is_open = in_array($status, ce_control_actions_open_statuses(), true);

                echo "
                                <tr data-action-id='" . $escaper->escapeHtml((string) $action_id) . "'>
                                    <td>" . $escaper->escapeHtml($label) . "</td>
                                    <td class='text-center'>" . $escaper->escapeHtml($maturity) . "</td>
                                    <td>" . $escaper->escapeHtml($owner_name) . "</td>
                                    <td>" . $escaper->escapeHtml($due) . "</td>
                                    <td class='text-center'><span class='badge bg-secondary'>" . $escaper->escapeHtml($status_label) . "</span></td>
                                    <td class='text-center'>
                ";

                if ($is_open) {
                    if ($status === 'planned') {
                        echo "
                                        <button type='button' class='btn btn-xs btn-outline-primary control-action-status-btn me-1'
                                            data-action-id='" . $escaper->escapeHtml((string) $action_id) . "'
                                            data-status='in_progress'>" . $escaper->escapeHtml($start_label) . "</button>
                        ";
                    }
                    echo "
                                        <button type='button' class='btn btn-xs btn-success control-action-complete-btn'
                                            data-action-id='" . $escaper->escapeHtml((string) $action_id) . "'>" . $escaper->escapeHtml($complete_label) . "</button>
                    ";
                } else {
                    echo "<span class='text-muted small'>—</span>";
                }

                echo "
                                    </td>
                                </tr>
                ";
            }

            echo "
                            </tbody>
                        </table>
                    </div>
            ";
        },
        $count_suffix,
        false,
        'ce-implementation-plan-panel',
        " id='ce-implementation-plan-panel'"
    );

    display_ce_implementation_plan_modal($risk_display_id);
    display_ce_implementation_plan_scripts();
}

function display_ce_implementation_plan_modal(int $risk_display_id): void
{
    global $escaper, $lang;

    static $rendered = false;
    if ($rendered) {
        return;
    }
    $rendered = true;

    $modal_title = $lang['CreateImplementationPlan'] ?? 'Create Implementation Plan';
    $owner_label = $lang['ImplementationOwner'] ?? 'Implementation Owner';
    $due_label = $lang['DueDate'] ?? 'Due date';
    $cancel = $lang['Cancel'] ?? 'Cancel';
    $submit = $lang['CreateImplementationPlan'] ?? 'Create Implementation Plan';
    $help = $lang['CreateImplementationPlanHelp'] ?? 'Creates tracked actions only. Control maturity and risk scores update when each action is completed.';

    $owner_dropdown = function_exists('create_dropdown')
        ? create_dropdown('enabled_users', '', 'implementation_owner_user_id', true, false, true, "class='form-select form-select-sm'")
        : "<input type='number' class='form-control form-control-sm' name='implementation_owner_user_id' min='0' />";

    echo "
        <div class='modal fade' id='ceImplementationPlanModal' tabindex='-1' aria-hidden='true'>
            <div class='modal-dialog'>
                <div class='modal-content'>
                    <div class='modal-header py-2'>
                        <h5 class='modal-title'>" . $escaper->escapeHtml($modal_title) . "</h5>
                        <button type='button' class='btn-close' data-bs-dismiss='modal' aria-label='Close'></button>
                    </div>
                    <div class='modal-body'>
                        <p class='text-muted small'>" . $escaper->escapeHtml($help) . "</p>
                        <input type='hidden' id='ce-implementation-risk-id' value='" . $escaper->escapeHtml((string) $risk_display_id) . "' />
                        <input type='hidden' id='ce-implementation-control-id' value='' />
                        <input type='hidden' id='ce-implementation-control-ids' value='' />
                        <div class='mb-2'>
                            <label class='form-label small'>" . $escaper->escapeHtml($owner_label) . "</label>
                            " . $owner_dropdown . "
                        </div>
                        <div class='mb-0'>
                            <label class='form-label small'>" . $escaper->escapeHtml($due_label) . "</label>
                            <input type='date' class='form-control form-control-sm' id='ce-implementation-due-date' />
                        </div>
                    </div>
                    <div class='modal-footer py-2'>
                        <button type='button' class='btn btn-sm btn-secondary' data-bs-dismiss='modal'>" . $escaper->escapeHtml($cancel) . "</button>
                        <button type='button' class='btn btn-sm btn-primary' id='ce-implementation-plan-submit'>" . $escaper->escapeHtml($submit) . "</button>
                    </div>
                </div>
            </div>
        </div>
    ";
}

function display_ce_implementation_plan_scripts(): void
{
    global $escaper, $lang;

    static $rendered = false;
    if ($rendered) {
        return;
    }
    $rendered = true;

    $failed = $escaper->escapeJs($lang['CreateImplementationPlanFailed'] ?? 'Could not create implementation plan.');
    $loading = $escaper->escapeJs($lang['CreateImplementationPlanLoading'] ?? 'Creating plan…');
    $complete_failed = $escaper->escapeJs($lang['CompleteImplementationFailed'] ?? 'Could not complete implementation action.');
    $complete_confirm = $escaper->escapeJs($lang['CompleteImplementationConfirm'] ?? 'Apply target maturity and recalculate risk for this control?');

    echo "
        <script>
        (function () {
            if (window.__ceImplementationPlanBound) { return; }
            window.__ceImplementationPlanBound = true;

            function ceImplShowAlerts(statusMessage) {
                if (!statusMessage) { return; }
                if (typeof showAlertsFromArray === 'function') {
                    showAlertsFromArray(statusMessage);
                    return;
                }
                if (typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage(String(statusMessage), true);
                }
            }

            function openImplementationModal(riskId, controlId, controlIds) {
                \$('#ce-implementation-risk-id').val(String(riskId));
                \$('#ce-implementation-control-id').val(controlId ? String(controlId) : '');
                \$('#ce-implementation-control-ids').val(controlIds ? String(controlIds) : '');
                var modalEl = document.getElementById('ceImplementationPlanModal');
                if (modalEl && typeof bootstrap !== 'undefined') {
                    bootstrap.Modal.getOrCreateInstance(modalEl).show();
                }
            }

            \$('body').on('click', '.create-implementation-plan-btn', function (e) {
                e.preventDefault();
                var riskId = parseInt(\$(this).data('risk-id'), 10);
                if (!riskId) { return; }
                var controlId = parseInt(\$(this).data('control-id'), 10) || 0;
                var controlIds = String(\$(this).data('control-ids') || '').trim();
                openImplementationModal(riskId, controlId, controlIds);
            });

            \$('#ce-implementation-plan-submit').on('click', function () {
                var riskId = parseInt(\$('#ce-implementation-risk-id').val(), 10);
                if (!riskId) { return; }
                var controlId = parseInt(\$('#ce-implementation-control-id').val(), 10) || 0;
                var controlIds = String(\$('#ce-implementation-control-ids').val() || '').trim();
                var ownerId = parseInt(\$('select[name=implementation_owner_user_id]').val(), 10) || 0;
                var dueDate = String(\$('#ce-implementation-due-date').val() || '');

                var \$btn = \$(this);
                var originalHtml = \$btn.html();
                \$btn.prop('disabled', true).html('<span class=\"spinner-border spinner-border-sm me-1\"></span>{$loading}');

                var form = new FormData();
                form.append('id', String(riskId));
                if (controlId > 0) { form.append('control_id', String(controlId)); }
                else if (controlIds !== '') { form.append('control_ids', controlIds); }
                if (ownerId > 0) { form.append('owner_user_id', String(ownerId)); }
                if (dueDate !== '') { form.append('due_date', dueDate); }

                \$.ajax({
                    type: 'POST',
                    url: BASE_URL + '/api/management/risk/ce/create-implementation-plan?id=' + riskId,
                    data: form,
                    contentType: false,
                    processData: false,
                    dataType: 'json'
                }).done(function (response) {
                    var payload = response && response.data ? response.data : {};
                    var created = parseInt(payload.created, 10) || parseInt(payload.applied, 10) || 0;
                    ceImplShowAlerts(response ? response.status_message : null);
                    if (created > 0) {
                        window.setTimeout(function () { window.location.reload(); }, 900);
                        return;
                    }
                    \$btn.prop('disabled', false).html(originalHtml);
                }).fail(function (xhr) {
                    if (typeof retryCSRF === 'function' && retryCSRF(xhr, this)) { return; }
                    if (typeof showAlertFromMessage === 'function') {
                        showAlertFromMessage('{$failed}', false);
                    } else { alert('{$failed}'); }
                    \$btn.prop('disabled', false).html(originalHtml);
                });
            });

            \$('body').on('click', '.control-action-complete-btn', function (e) {
                e.preventDefault();
                if (!window.confirm('{$complete_confirm}')) { return; }
                var actionId = parseInt(\$(this).data('action-id'), 10);
                if (!actionId) { return; }
                var \$btn = \$(this);
                \$btn.prop('disabled', true);
                var form = new FormData();
                form.append('id', String(actionId));
                \$.ajax({
                    type: 'POST',
                    url: BASE_URL + '/api/control-actions/complete',
                    data: form,
                    contentType: false,
                    processData: false,
                    dataType: 'json'
                }).done(function (response) {
                    ceImplShowAlerts(response ? response.status_message : null);
                    window.setTimeout(function () { window.location.reload(); }, 900);
                }).fail(function () {
                    if (typeof showAlertFromMessage === 'function') {
                        showAlertFromMessage('{$complete_failed}', false);
                    }
                    \$btn.prop('disabled', false);
                });
            });

            \$('body').on('click', '.control-action-status-btn', function (e) {
                e.preventDefault();
                var actionId = parseInt(\$(this).data('action-id'), 10);
                var status = String(\$(this).data('status') || '');
                if (!actionId || !status) { return; }
                var form = new FormData();
                form.append('id', String(actionId));
                form.append('status', status);
                \$.ajax({
                    type: 'POST',
                    url: BASE_URL + '/api/control-actions/status',
                    data: form,
                    contentType: false,
                    processData: false,
                    dataType: 'json'
                }).done(function () {
                    window.location.reload();
                });
            });
        })();
        </script>
    ";
}
