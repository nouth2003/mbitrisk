/**
 * VRM Assignment Workflow UI — risk_assessment.php panel.
 * Uses existing CSRF token from #vrm-risk-assessment-config / #vrm_page_csrf_token.
 * build 20260722005 — team leader dropdown uses list_team_leaders.php + Select2.
 */
(function ($) {
    'use strict';

    if (!$) {
        return;
    }

    var cfgEl = document.getElementById('vrm-risk-assessment-config');
    if (!cfgEl) {
        return;
    }

    var cfg = {};
    try {
        cfg = JSON.parse(cfgEl.textContent || '{}');
    } catch (e) {
        return;
    }

    var assessmentId = parseInt(cfg.assessmentId, 10) || 0;
    var riskItemCount = parseInt(cfg.riskItemCount, 10) || 0;
    if (assessmentId <= 0) {
        return;
    }

    var canCompleteReview = !!(cfg.assignment && cfg.assignment.canCompleteReview);
    var canFinalApprove = !!(cfg.assignment && cfg.assignment.canFinalApprove);
    var workflowBusy = false;

    function resolveApiBase() {
        // Same-origin path avoids http/https mismatch (https page + http BASE_URL session).
        try {
            var origin = window.location.origin || '';
            if (origin) {
                return origin.replace(/\/$/, '') + '/api/vrm/';
            }
        } catch (ignore) {}
        var configured = (cfg.assignmentApiBase || '').trim();
        if (configured && configured.charAt(0) === '/') {
            return configured.slice(-1) === '/' ? configured : configured + '/';
        }
        if (typeof window.BASE_URL === 'string' && window.BASE_URL) {
            try {
                var base = new URL(String(window.BASE_URL).replace(/\/$/, '') + '/api/vrm/', window.location.href);
                return base.href.slice(-1) === '/' ? base.href : base.href + '/';
            } catch (ignore2) {
                return String(window.BASE_URL).replace(/\/$/, '') + '/api/vrm/';
            }
        }
        try {
            var rel = configured || '../api/vrm/';
            var abs = new URL(rel, window.location.href);
            var href = abs.href;
            return href.slice(-1) === '/' ? href : href + '/';
        } catch (ignore) {
            return '../api/vrm/';
        }
    }

    var apiBase = resolveApiBase();

    function scrollToRiskItemsTable() {
        var section = document.getElementById('vrm-risk-items-section');
        var table = document.getElementById('risk_items_table');
        var target = section || table;
        if (target && target.scrollIntoView) {
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    function scrollToWorkflowPanel() {
        var target = document.getElementById('vrm-assignment-actions')
            || document.getElementById('vrm-workflow-action-bar')
            || document.getElementById('vrm-assignment-workflow-panel');
        if (target && target.scrollIntoView) {
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    try {
        if (sessionStorage.getItem('vrm_scroll_risk_table') === '1') {
            sessionStorage.removeItem('vrm_scroll_risk_table');
            window.setTimeout(scrollToRiskItemsTable, 350);
        } else if (sessionStorage.getItem('vrm_scroll_workflow') === '1') {
            sessionStorage.removeItem('vrm_scroll_workflow');
            window.setTimeout(scrollToWorkflowPanel, 350);
        }
    } catch (ignore) {}

    function csrfToken() {
        if (window.VRM_CSRF) {
            return window.VRM_CSRF;
        }
        var el = document.getElementById('vrm_page_csrf_token');
        return el && el.value ? el.value : (cfg.csrfToken || '');
    }

    function hideModal(id) {
        var el = document.getElementById(id);
        if (!el) {
            return;
        }
        try {
            if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                var inst = bootstrap.Modal.getInstance(el) || bootstrap.Modal.getOrCreateInstance(el);
                if (inst) {
                    inst.hide();
                }
                return;
            }
        } catch (ignore) {}
        if ($(el).modal) {
            $(el).modal('hide');
        }
    }

    function showModal(id) {
        var el = document.getElementById(id);
        if (!el) {
            return;
        }
        try {
            if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(el).show();
                return;
            }
        } catch (ignore) {}
        if ($(el).modal) {
            $(el).modal('show');
        }
    }

    function emailPayload(panelKey) {
        if (window.VrmWorkflowEmailPanel && typeof window.VrmWorkflowEmailPanel.collect === 'function') {
            return window.VrmWorkflowEmailPanel.collect(panelKey);
        }
        return { send_email: 0 };
    }

    function syncEmailNotes(panelKey, notes) {
        if (window.VrmWorkflowEmailPanel && typeof window.VrmWorkflowEmailPanel.syncNotes === 'function') {
            window.VrmWorkflowEmailPanel.syncNotes(panelKey, notes);
        }
    }
    function refreshEmailPanel(panelKey, options) {
        if (window.VrmWorkflowEmailPanel && typeof window.VrmWorkflowEmailPanel.refresh === 'function') {
            window.VrmWorkflowEmailPanel.refresh(panelKey, options || {});
        }
    }

    function showModalFieldError(errorElId, msg) {
        var text = msg || 'Request failed';
        var modalErr = document.getElementById(errorElId);
        if (modalErr) {
            modalErr.textContent = text;
            modalErr.classList.remove('d-none');
            return;
        }
        window.alert(text);
    }

    function clearModalFieldError(errorElId) {
        var modalErr = document.getElementById(errorElId);
        if (modalErr) {
            modalErr.classList.add('d-none');
            modalErr.textContent = '';
        }
    }

    function showModalOnlyError(msg) {
        showModalFieldError('vrm-assign-tl-error', msg);
    }

    function validateAssignModal(selectId, notesId, errorElId, userLabel) {
        clearModalFieldError(errorElId);
        var uid = parseInt($(selectId).val(), 10) || 0;
        var notes = String($(notesId).val() || '').trim();
        if (uid <= 0) {
            showModalFieldError(errorElId, 'Please select ' + userLabel);
            $(selectId).trigger('focus');
            return null;
        }
        if (notes === '') {
            showModalFieldError(errorElId, 'Notes are required');
            $(notesId).trigger('focus');
            return null;
        }
        return { uid: uid, notes: notes };
    }

    function showError(msg) {
        var text = msg || 'Request failed';
        var modalErr = document.getElementById('vrm-assign-tl-error');
        if (modalErr) {
            modalErr.textContent = text;
            modalErr.classList.remove('d-none');
        }
        var el = document.getElementById('vrm-assignment-error');
        if (el) {
            el.textContent = text;
            el.classList.remove('d-none');
        }
        try {
            console.error('[VRM workflow]', text);
        } catch (ignore) {}
        // Alert after modal close — page banner alone is easy to miss under backdrop.
        window.alert(text);
    }

    function clearError() {
        clearModalFieldError('vrm-assign-tl-error');
        clearModalFieldError('vrm-assign-reviewer-error');
        var el = document.getElementById('vrm-assignment-error');
        if (el) {
            el.classList.add('d-none');
            el.textContent = '';
        }
    }

    function postJson(path, data) {
        var token = csrfToken();
        var payload = $.extend({}, data || {}, {
            assessment_id: assessmentId,
            csrf_token: token
        });
        var url = apiBase + path;
        var deferred = $.Deferred();
        $.ajax({
            url: url,
            type: 'POST',
            dataType: 'text',
            timeout: 30000,
            data: payload,
            beforeSend: function (xhr) {
                if (token) {
                    xhr.setRequestHeader('X-CSRF-Token', token);
                }
            }
        }).done(function (text, status, xhr) {
            try {
                var body = text ? JSON.parse(text) : null;
                if (body && typeof body === 'object' && xhr) {
                    xhr.responseJSON = body;
                }
                deferred.resolve(body);
            } catch (parseErr) {
                deferred.reject(xhr, 'parsererror', parseErr);
            }
        }).fail(function (xhr, status, err) {
            deferred.reject(xhr, status, err);
        });
        return deferred.promise();
    }

    function getJson(path, data) {
        return $.ajax({
            url: apiBase + path,
            type: 'GET',
            dataType: 'json',
            timeout: 30000,
            data: $.extend({}, data || {}, { assessment_id: assessmentId })
        });
    }

    function ajaxFailMessage(xhr) {
        var msg = 'Request failed';
        if (xhr && xhr.statusText === 'timeout') {
            return 'Request timed out — please retry';
        }
        try {
            var body = (xhr && xhr.responseJSON) ? xhr.responseJSON : null;
            if (!body && xhr && xhr.responseText) {
                body = JSON.parse(xhr.responseText);
            }
            if (body && (body.message || body.error)) {
                msg = body.message || body.error;
                if (body.from_status || body.to_status) {
                    msg += ' [' + (body.from_status || '?') + ' → ' + (body.to_status || 'failed') + ']';
                }
                return msg;
            }
        } catch (ignore) {}
        if (xhr && xhr.status) {
            msg = 'Server error (' + xhr.status + ')';
            if (xhr.status === 403) {
                msg += ' — CSRF or permission denied. Refresh the page and try again.';
            } else if (xhr.status === 404) {
                msg += ' — API not found. Hard refresh (Ctrl+Shift+R) and retry.';
            }
        }
        if (xhr && xhr.responseText && String(xhr.responseText).indexOf('<') === 0) {
            msg += ' (server returned HTML instead of JSON — often a login/session expiry)';
        }
        return msg;
    }

    function handleResult(xhrOrResp, isError, options) {
        options = options || {};
        if (isError) {
            showError(ajaxFailMessage(xhrOrResp));
            return;
        }
        if (xhrOrResp && xhrOrResp.success) {
            hideModal('vrm-assign-tl-modal');
            hideModal('vrm-assign-reviewer-modal');
            hideModal('vrm-submit-review-modal');
            hideModal('vrm-send-to-tl-modal');
            hideModal('vrm-approve-review-modal');
            hideModal('vrm-return-review-modal');
            if (xhrOrResp.partial || xhrOrResp.sent_to_team_leader === false) {
                showError(xhrOrResp.message || xhrOrResp.send_error || 'Assigned, but send failed');
                window.setTimeout(function () { location.reload(); }, 800);
                return;
            }
            var to = xhrOrResp.to_status || xhrOrResp.new_status || '';
            var from = xhrOrResp.from_status || '';
            if (options.scrollToRiskTable) {
                try {
                    sessionStorage.setItem('vrm_scroll_risk_table', '1');
                } catch (ignore) {}
            }
            if (to && !options.skipSuccessAlert) {
                window.alert(
                    'Success: ' + (from ? (from + ' → ') : '') + to
                    + (to === 'PENDING_TEAM_LEADER_APPROVAL'
                        ? '\n\nTeam Leader can now Approve (Step 4).'
                        : '')
                );
            }
            if (options.redirectAfterSuccess) {
                window.location.assign(options.redirectAfterSuccess);
                return;
            }
            if (options.scrollToRiskTable && !options.reloadAfterSuccess) {
                scrollToRiskItemsTable();
                return;
            }
            location.reload();
            return;
        }
        var failMsg = (xhrOrResp && (xhrOrResp.message || xhrOrResp.error)) || 'Request failed';
        if (xhrOrResp && (xhrOrResp.from_status || xhrOrResp.to_status === null)) {
            failMsg += ' (status unchanged: ' + (xhrOrResp.from_status || '?') + ')';
        }
        showError(failMsg);
    }

    function initTeamLeaderSelect($sel) {
        if (!$sel.length || !$.fn.select2) {
            return;
        }
        if ($sel.hasClass('select2-hidden-accessible')) {
            $sel.select2('destroy');
        }
        $sel.select2({
            width: '100%',
            placeholder: '— Select team leader —',
            allowClear: true,
            dropdownParent: $('#vrm-assign-tl-modal')
        });
    }

    function loadTeamLeaders(selectId) {
        var $sel = $(selectId);
        if (!$sel.length) {
            return;
        }
        if ($sel.hasClass('select2-hidden-accessible')) {
            $sel.select2('destroy');
        }
        $sel.html('<option value="">Loading…</option>');
        getJson('list_team_leaders.php')
            .done(function (res) {
                $sel.empty();
                $sel.append($('<option>', { value: '', text: '— Select team leader —' }));
                var users = (res && res.users) || [];
                if (!users.length) {
                    $sel.append($('<option>', { value: '', text: 'No team leaders found', disabled: true }));
                    initTeamLeaderSelect($sel);
                    return;
                }
                users.forEach(function (u) {
                    $sel.append($('<option>', { value: String(u.id), text: u.name || ('User #' + u.id) }));
                });
                initTeamLeaderSelect($sel);
            })
            .fail(function () {
                $sel.html('<option value="">Failed to load team leaders</option>');
            });
    }

    function loadTeamUsers(selectId) {
        var $sel = $(selectId);
        if (!$sel.length) {
            return;
        }
        $sel.html('<option value="">Loading…</option>');
        getJson('list_team_users.php')
            .done(function (res) {
                $sel.empty();
                $sel.append($('<option>', { value: '', text: '— Select user —' }));
                var users = (res && res.users) || [];
                if (!users.length) {
                    $sel.append($('<option>', { value: '', text: 'No team users found', disabled: true }));
                    return;
                }
                users.forEach(function (u) {
                    $sel.append($('<option>', { value: String(u.id), text: u.name || ('User #' + u.id) }));
                });
            })
            .fail(function () {
                $sel.html('<option value="">Failed to load users</option>');
            });
    }

    // Phase 12 — block non-active workflow bar actions (defense in depth).
    // Buttons use aria-disabled (not HTML disabled) so clicks can show a tip.
    function isWorkflowActionAllowed(el) {
        if (!el) {
            return false;
        }
        if (el.disabled || el.getAttribute('aria-disabled') === 'true') {
            return false;
        }
        var state = el.getAttribute('data-vrm-wf-state');
        if (state && state !== 'active') {
            return false;
        }
        return true;
    }

    function workflowBlockedMessage(el) {
        if (!el) {
            return 'This workflow action is not available.';
        }
        var tip = el.getAttribute('data-vrm-wf-tip') || el.getAttribute('title') || '';
        if (tip) {
            return tip;
        }
        var state = el.getAttribute('data-vrm-wf-state') || '';
        if (state === 'done') {
            return 'This step is already completed.';
        }
        return 'This workflow action is not available for your role or the current status.';
    }

    function vrmWorkflowConfirm(message, onYes) {
        // simplerisk common.js replaces global confirm() with a Bootstrap modal (message, callback).
        // window.confirm(singleArg) then returns undefined immediately → false cancel path.
        if (typeof confirm === 'function' && confirm.length >= 2) {
            confirm(message, onYes);
            return;
        }
        if (window.confirm(message)) {
            onYes();
        }
    }

    var submitReviewPendingBtn = null;
    var approveReviewPendingBtn = null;

    function openSubmitReviewModal($btn) {
        clearModalFieldError('vrm-submit-review-error');
        var notesEl = document.getElementById('vrm-submit-review-notes');
        if (notesEl) {
            notesEl.value = '';
        }
        submitReviewPendingBtn = $btn || null;
        refreshEmailPanel('submit-review', { notes: '' });
        showModal('vrm-submit-review-modal');
    }

    function openApproveReviewModal($btn) {
        clearModalFieldError('vrm-approve-review-error');
        var commentEl = document.getElementById('vrm-approve-review-comment');
        if (commentEl) {
            commentEl.value = '';
        }
        approveReviewPendingBtn = $btn || null;
        refreshEmailPanel('approve-review', { notes: '' });
        showModal('vrm-approve-review-modal');
    }

    function executeApproveReview() {
        if (workflowBusy) {
            return;
        }
        workflowBusy = true;
        var $btn = approveReviewPendingBtn;
        var label = $btn && $btn.length ? $btn.text() : '';
        if ($btn && $btn.length) {
            $btn.prop('disabled', true).attr('aria-disabled', 'true').text('Approving…');
        }
        var $confirm = $('#vrm-approve-review-confirm').prop('disabled', true);
        var comment = String($('#vrm-approve-review-comment').val() || '').trim();
        syncEmailNotes('approve-review', comment);
        postJson('approve_review.php', $.extend({
            comment: comment
        }, emailPayload('approve-review')))
            .done(function (res) {
                handleResult(res, false, {
                    redirectAfterSuccess: 'approval_workflow.php#approved'
                });
            })
            .fail(function (xhr) { handleResult(xhr, true); })
            .always(function () {
                workflowBusy = false;
                $confirm.prop('disabled', false);
                if ($btn && $btn.length) {
                    $btn.prop('disabled', false).removeAttr('aria-disabled').text(label);
                }
                approveReviewPendingBtn = null;
            });
    }

    function runSubmitReview($btn) {
        if (workflowBusy) {
            return;
        }
        if (!canCompleteReview && !isWorkflowActionAllowed($btn && $btn[0] ? $btn[0] : null)) {
            showError('Submit Review is not available. Refresh the page. If you are the assigned reviewer, status must be Review In Progress.');
            return;
        }
        openSubmitReviewModal($btn);
    }

    function executeSubmitReview() {
        if (workflowBusy) {
            return;
        }
        workflowBusy = true;
        var $btn = submitReviewPendingBtn;
        var label = $btn && $btn.length ? $btn.text() : '';
        if ($btn && $btn.length) {
            $btn.prop('disabled', true).attr('aria-disabled', 'true').text('Submitting…');
        }
        var $confirm = $('#vrm-submit-review-confirm').prop('disabled', true);
        var notes = String($('#vrm-submit-review-notes').val() || '').trim();
        syncEmailNotes('submit-review', notes);
        postJson('submit_review.php', $.extend({
            notes: notes
        }, emailPayload('submit-review')))
            .done(function (res) { handleResult(res, false); })
            .fail(function (xhr) { handleResult(xhr, true); })
            .always(function () {
                workflowBusy = false;
                $confirm.prop('disabled', false);
                if ($btn && $btn.length) {
                    $btn.prop('disabled', false).removeAttr('aria-disabled').text(label);
                }
                submitReviewPendingBtn = null;
            });
    }

    function runFinalApprove($btn) {
        if (workflowBusy) {
            return;
        }
        openApproveReviewModal($btn);
    }

    function bindWorkflowBarAction(action, runner) {
        $('#vrm-workflow-action-bar').find('[data-vrm-wf-action="' + action + '"]').on('click', function (e) {
            e.preventDefault();
            e.stopImmediatePropagation();
            clearError();
            runner($(this));
            return false;
        });
    }

    bindWorkflowBarAction('submit_review', function ($btn) {
        if (canCompleteReview || isWorkflowActionAllowed($btn[0])) {
            runSubmitReview($btn);
        } else {
            showError(workflowBlockedMessage($btn[0]));
        }
    });

    bindWorkflowBarAction('final_approve', function ($btn) {
        if (canFinalApprove || isWorkflowActionAllowed($btn[0])) {
            runFinalApprove($btn);
        } else {
            showError(workflowBlockedMessage($btn[0]));
        }
    });

    $('#vrm-workflow-action-bar').on('click', '[data-vrm-wf-action]', function (e) {
        var action = this.getAttribute('data-vrm-wf-action') || '';
        if (action === 'submit_review' || action === 'final_approve') {
            return;
        }
        if (!isWorkflowActionAllowed(this)) {
            e.preventDefault();
            e.stopImmediatePropagation();
            showError(workflowBlockedMessage(this));
            return false;
        }
    });

    $('#vrm-assign-reviewer-modal').on('show.bs.modal', function (e) {
        clearModalFieldError('vrm-assign-reviewer-error');
        var related = e.relatedTarget || null;
        // Secondary "Reassign Reviewer" is allowed after Step 2 is marked done.
        if (related && related.id === 'vrm-btn-reassign-reviewer') {
            loadTeamUsers('#vrm-assign-reviewer-select');
            return;
        }
        var trigger = document.getElementById('vrm-btn-assign-reviewer');
        if (trigger && !isWorkflowActionAllowed(trigger)) {
            e.preventDefault();
            showError(workflowBlockedMessage(trigger));
            return;
        }
        loadTeamUsers('#vrm-assign-reviewer-select');
        refreshEmailPanel('assign-reviewer');
    });
    $('#vrm-assign-tl-modal').on('show.bs.modal', function (e) {
        clearModalFieldError('vrm-assign-tl-error');
        if (riskItemCount <= 0) {
            e.preventDefault();
            showError('Add at least one risk item in the table below before assigning a Team Leader.');
            scrollToRiskItemsTable();
            return;
        }
        clearError();
        loadTeamLeaders('#vrm-assign-tl-select');
        refreshEmailPanel('assign-tl');
    });

    $('#vrm-assign-reviewer-confirm').on('click', function () {
        clearError();
        var validated = validateAssignModal(
            '#vrm-assign-reviewer-select',
            '#vrm-assign-reviewer-notes',
            'vrm-assign-reviewer-error',
            'a reviewer'
        );
        if (!validated) {
            return;
        }
        syncEmailNotes('assign-reviewer', validated.notes);
        var $btn = $(this).prop('disabled', true);
        postJson('assign_reviewer.php', $.extend({
            user_id: validated.uid,
            notes: validated.notes
        }, emailPayload('assign-reviewer')))
            .done(function (res) { handleResult(res, false); })
            .fail(function (xhr) { handleResult(xhr, true); })
            .always(function () { $btn.prop('disabled', false); });
    });

    $('#vrm-assign-tl-confirm').on('click', function () {
        clearError();
        var validated = validateAssignModal(
            '#vrm-assign-tl-select',
            '#vrm-assign-tl-notes',
            'vrm-assign-tl-error',
            'a team leader'
        );
        if (!validated) {
            return;
        }
        var notes = validated.notes;
        syncEmailNotes('assign-tl', notes);
        var $btn = $(this);
        var label = $btn.text();
        $btn.prop('disabled', true).text('Working…');

        // Close modal before network work so Bootstrap backdrop cannot trap focus
        // (confirm/alert behind modal looked like a freeze).
        hideModal('vrm-assign-tl-modal');

        // Assign + Send in one API call (Draft → ASSIGNED_TO_TEAM_LEADER → IN_REVIEW).
        postJson('assign_team_leader.php', $.extend({
            user_id: validated.uid,
            notes: notes,
            also_send: 1
        }, emailPayload('assign-tl')))
            .done(function (res) {
                if (!res || !res.success) {
                    handleResult(res, false);
                    return;
                }
                // Server handled also_send (success or partial).
                if (res.sent_to_team_leader === true
                    || res.sent_to_team_leader === false
                    || res.partial
                    || res.to_status === 'IN_REVIEW') {
                    handleResult(res, false);
                    return;
                }
                // Legacy API ignored also_send — chain Send once.
                if (res.to_status === 'ASSIGNED_TO_TEAM_LEADER') {
                    postJson('send_to_team_leader.php', { notes: notes })
                        .done(function (sendRes) { handleResult(sendRes, false); })
                        .fail(function (xhr) {
                            handleResult(xhr, true);
                            window.setTimeout(function () { location.reload(); }, 800);
                        })
                        .always(function () {
                            $btn.prop('disabled', false).text(label);
                        });
                    return;
                }
                handleResult(res, false);
            })
            .fail(function (xhr) { handleResult(xhr, true); })
            .always(function () { $btn.prop('disabled', false).text(label); });
    });

    $('#vrm-btn-start-review').on('click', function () {
        clearError();
        var $btn = $(this).prop('disabled', true);
        postJson('start_review.php', {})
            .done(function (res) {
                handleResult(res, false, {
                    scrollToRiskTable: true,
                    skipSuccessAlert: true,
                    reloadAfterSuccess: true
                });
            })
            .fail(function (xhr) { handleResult(xhr, true); })
            .always(function () { $btn.prop('disabled', false); });
    });

    $('#vrm-submit-review-confirm').on('click', function () {
        clearError();
        clearModalFieldError('vrm-submit-review-error');
        executeSubmitReview();
    });

    $('#vrm-submit-review-modal').on('show.bs.modal', function () {
        clearModalFieldError('vrm-submit-review-error');
        refreshEmailPanel('submit-review', {
            notes: String($('#vrm-submit-review-notes').val() || '').trim()
        });
    });

    $(document).on('click', '#vrm-btn-submit-review-action', function (e) {
        e.preventDefault();
        clearError();
        runSubmitReview($(this));
    });
    // Bar button handled by bindWorkflowBarAction('submit_review') — no-op here to avoid double bind.

    $('#vrm-btn-save-review-hint').on('click', function () {
        clearError();
        var table = document.getElementById('risk_items_table');
        if (table && table.scrollIntoView) {
            table.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        if (window.VrmRiskUi && typeof window.VrmRiskUi.showInfo === 'function') {
            window.VrmRiskUi.showInfo('Save risk item edits in the table, then click Submit Review.');
        } else {
            alert('Save risk item edits in the table below, then click Submit Review.');
        }
    });

    $('#vrm-btn-send-to-tl').on('click', function (e) {
        e.preventDefault();
        clearError();
        if (!isWorkflowActionAllowed(this)) {
            showError(workflowBlockedMessage(this));
            return;
        }
        clearModalFieldError('vrm-send-to-tl-error');
        var notesEl = document.getElementById('vrm-send-to-tl-notes');
        if (notesEl) {
            notesEl.value = '';
        }
        refreshEmailPanel('send-to-tl', { notes: '' });
        showModal('vrm-send-to-tl-modal');
    });

    $('#vrm-send-to-tl-confirm').on('click', function () {
        clearError();
        clearModalFieldError('vrm-send-to-tl-error');
        var $btn = $(this).prop('disabled', true);
        var notes = String($('#vrm-send-to-tl-notes').val() || '').trim();
        syncEmailNotes('send-to-tl', notes);
        postJson('send_to_team_leader.php', $.extend({
            notes: notes
        }, emailPayload('send-to-tl')))
            .done(function (res) { handleResult(res, false); })
            .fail(function (xhr) { handleResult(xhr, true); })
            .always(function () { $btn.prop('disabled', false); });
    });

    $('#vrm-approve-review-confirm').on('click', function () {
        clearError();
        clearModalFieldError('vrm-approve-review-error');
        executeApproveReview();
    });

    $('#vrm-btn-return-review').on('click', function (e) {
        e.preventDefault();
        clearError();
        if (!isWorkflowActionAllowed(this)) {
            showError(workflowBlockedMessage(this));
            return;
        }
        clearModalFieldError('vrm-return-review-error');
        var notesEl = document.getElementById('vrm-return-review-notes');
        if (notesEl) {
            notesEl.value = '';
        }
        refreshEmailPanel('return-review', { notes: '' });
        showModal('vrm-return-review-modal');
    });

    $('#vrm-return-review-confirm').on('click', function () {
        clearError();
        clearModalFieldError('vrm-return-review-error');
        var $btn = $(this).prop('disabled', true);
        var notes = String($('#vrm-return-review-notes').val() || '').trim();
        syncEmailNotes('return-review', notes);
        postJson('return_review.php', $.extend({
            notes: notes
        }, emailPayload('return-review')))
            .done(function (res) { handleResult(res, false); })
            .fail(function (xhr) { handleResult(xhr, true); })
            .always(function () { $btn.prop('disabled', false); });
    });

    $(document).on('click', '#vrm-btn-approve-review-action', function (e) {
        e.preventDefault();
        clearError();
        runFinalApprove($(this));
    });
    // Step 4 Approve on workflow bar is handled by bindWorkflowBarAction('final_approve').

    // Legacy Phase 9 only (Review_Completed). Hidden on Phase 11 path.
    $('#vrm-btn-send-approval').on('click', function () {
        clearError();
        var $sendBtn = $(this);
        vrmWorkflowConfirm('Send this assessment into the approval workflow?', function () {
            var $btn = $sendBtn.prop('disabled', true);
            postJson('send_for_approval.php', {})
                .done(function (res) { handleResult(res, false); })
                .fail(function (xhr) { handleResult(xhr, true); })
                .always(function () { $btn.prop('disabled', false); });
        });
    });
    $('#vrm-btn-reopen-assessment').on('click', function () {
        clearError();
        if (!isWorkflowActionAllowed(this)) {
            return;
        }
        var $reopenBtn = $(this);
        vrmWorkflowConfirm(
            'Re-open this assessment? A new version will be created and status returns to Review In Progress (assignments kept).',
            function () {
                var notes = window.prompt('Re-open notes (optional):', '') || '';
                var $btn = $reopenBtn.prop('disabled', true);
                postJson('reopen_assessment.php', { notes: notes })
                    .done(function (res) { handleResult(res, false); })
                    .fail(function (xhr) { handleResult(xhr, true); })
                    .always(function () { $btn.prop('disabled', false); });
            }
        );
    });

    if (window.VrmWorkflowEmailPanel && typeof window.VrmWorkflowEmailPanel.init === 'function') {
        window.VrmWorkflowEmailPanel.init(cfg);
    }
}(window.jQuery));
