/**
 * VRM Workflow Email Panel — inline collapsible notification editor.
 * build 20260722003
 */
(function ($, window) {
    'use strict';

    if (!$) {
        return;
    }

    var cfg = {};
    var apiBase = '../api/vrm/';
    var actionMap = {
        'assign-tl': 'assign_team_leader',
        'assign-reviewer': 'assign_reviewer',
        'submit-review': 'submit_review',
        'send-to-tl': 'send_to_team_leader',
        'approve-review': 'approve',
        'return-review': 'return_review'
    };

    var subjectDefaults = {
        assign_team_leader: '[VRM] New Risk Assessment Assigned',
        send_to_team_leader: '[VRM] New Risk Assessment Assigned',
        assign_reviewer: '[VRM] Review Task Assigned',
        submit_review: '[VRM] Review Completed — Awaiting Your Approval',
        approve: '[VRM] Assessment Final Approved',
        return_review: '[VRM] Assessment Returned for Revision'
    };

    var introDefaults = {
        assign_team_leader: 'You have been assigned as Team Leader for a vendor risk assessment.',
        send_to_team_leader: 'A vendor risk assessment has been sent to you as Team Leader.',
        assign_reviewer: 'You have been assigned as Reviewer for a vendor risk assessment.',
        submit_review: 'The assigned reviewer has completed their review. The assessment is awaiting your final approval.',
        approve: 'Your vendor risk assessment has been final approved by the Team Leader.',
        return_review: 'The Team Leader has returned your vendor risk assessment for further review.'
    };

    function resolveApiBase(configured) {
        try {
            var origin = window.location.origin || '';
            if (origin) {
                return origin.replace(/\/$/, '') + '/api/vrm/';
            }
        } catch (ignore) {}
        if (configured && configured.charAt(0) === '/') {
            return configured.slice(-1) === '/' ? configured : configured + '/';
        }
        return '../api/vrm/';
    }

    function csrfToken() {
        if (window.VRM_CSRF) {
            return window.VRM_CSRF;
        }
        var el = document.getElementById('vrm_page_csrf_token');
        return el && el.value ? el.value : (cfg.csrfToken || '');
    }

    function panelEl(panelKey) {
        return document.getElementById('vrm-email-panel-' + panelKey);
    }

    function workflowAction(panelKey) {
        return actionMap[panelKey] || panelKey;
    }

    function assessmentLabel(ctx) {
        var name = (ctx.assessmentName || '').trim();
        var label = name !== '' ? name : ('Assessment #' + (ctx.assessmentId || ''));
        if ((ctx.vendorName || '').trim() !== '') {
            label += ' (' + ctx.vendorName.trim() + ')';
        }
        return label;
    }

    function assessmentUrl(ctx) {
        if (ctx.assessmentUrl) {
            return ctx.assessmentUrl;
        }
        var id = parseInt(ctx.assessmentId, 10) || 0;
        if (id <= 0) {
            return '';
        }
        try {
            return new URL('../vrm/risk_assessment.php?id=' + id, window.location.href).href;
        } catch (ignore) {
            return '/vrm/risk_assessment.php?id=' + id;
        }
    }

    function buildPlainBody(action, recipientName, notes) {
        var ctx = cfg.emailContext || {};
        var intro = introDefaults[action] || 'You have a new task in the VRM system.';
        var greeting = recipientName ? ('Hello ' + recipientName + ',') : 'Hello,';
        var lines = [
            greeting,
            '',
            intro,
            '',
            'Assessment: ' + assessmentLabel(ctx),
            'Assessment ID: ' + (ctx.assessmentId || ''),
        ];
        if (notes && String(notes).trim() !== '') {
            lines.push('');
            lines.push('Notes: ' + String(notes).trim());
        }
        lines.push('');
        lines.push('Please log in to the system to proceed.');
        var link = assessmentUrl(ctx);
        if (link) {
            lines.push('');
            lines.push('Open assessment: ' + link);
        }
        return lines.join('\n');
    }

    function setWarning($panel, message) {
        var $warn = $panel.find('.vrm-email-no-address');
        if (!$warn.length) {
            return;
        }
        if (message) {
            $warn.text(message).removeClass('d-none');
        } else {
            $warn.addClass('d-none').text('');
        }
    }

    function setPanelEnabled($panel, enabled) {
        var $cb = $panel.find('.vrm-email-send-checkbox');
        var $fields = $panel.find('.vrm-email-subject, .vrm-email-body, .vrm-email-preview-btn');
        if (!enabled) {
            $cb.prop('checked', false).prop('disabled', true);
            $fields.prop('disabled', true);
            setWarning($panel, 'No email address on file for this recipient. Email notification disabled.');
        } else {
            $cb.prop('disabled', false);
            $fields.prop('disabled', !$cb.is(':checked'));
            setWarning($panel, '');
        }
    }

    function fillDefaults($panel, panelKey, recipientName, notes) {
        var action = workflowAction(panelKey);
        $panel.find('.vrm-email-subject').val(subjectDefaults[action] || '[VRM] Workflow Notification');
        $panel.find('.vrm-email-body').val(buildPlainBody(action, recipientName, notes));
    }

    function fetchUserContact(userId) {
        var deferred = $.Deferred();
        if (userId <= 0) {
            deferred.resolve(null);
            return deferred.promise();
        }
        var token = csrfToken();
        $.ajax({
            url: apiBase + 'get_user_contact.php',
            type: 'GET',
            dataType: 'json',
            timeout: 15000,
            data: {
                assessment_id: cfg.assessmentId || 0,
                user_id: userId,
                csrf_token: token
            },
            beforeSend: function (xhr) {
                if (token) {
                    xhr.setRequestHeader('X-CSRF-Token', token);
                }
            }
        }).done(function (res) {
            if (res && res.success && res.user) {
                deferred.resolve(res.user);
            } else {
                deferred.resolve(null);
            }
        }).fail(function () {
            deferred.resolve(null);
        });
        return deferred.promise();
    }

    function applyRecipient($panel, panelKey, user, notes) {
        var email = user && user.email ? String(user.email).trim() : '';
        var name = user && user.name ? String(user.name).trim() : '';
        $panel.find('.vrm-email-recipient').val(email);
        $panel.data('vrmRecipientName', name);
        if (email === '') {
            setPanelEnabled($panel, false);
            return;
        }
        setPanelEnabled($panel, true);
        var $cb = $panel.find('.vrm-email-send-checkbox');
        if (!$cb.prop('disabled')) {
            $cb.prop('checked', true);
        }
        fillDefaults($panel, panelKey, name, notes);
    }

    function loadFixedRecipient($panel, panelKey, userId, notes) {
        var $recipient = $panel.find('.vrm-email-recipient');
        $recipient.val('Loading…');
        setPanelEnabled($panel, false);
        fetchUserContact(userId).done(function (user) {
            applyRecipient($panel, panelKey, user, notes);
        });
    }

    function bindPanel($panel) {
        var panelKey = $panel.attr('data-vrm-email-panel') || '';
        var userSelectId = $panel.attr('data-vrm-email-user-select') || '';
        var fixedUserId = parseInt($panel.attr('data-vrm-email-recipient-user-id'), 10) || 0;

        $panel.find('.vrm-email-send-checkbox').on('change', function () {
            var on = $(this).is(':checked') && !$(this).prop('disabled');
            $panel.find('.vrm-email-subject, .vrm-email-body, .vrm-email-preview-btn').prop('disabled', !on);
        });

        if (userSelectId) {
            $(document).on('change', '#' + userSelectId, function () {
                var uid = parseInt($(this).val(), 10) || 0;
                var notes = '';
                var modal = $panel.closest('.modal');
                if (modal.length) {
                    modal.find('textarea').first().each(function () {
                        notes = $(this).val() || '';
                    });
                }
                if (uid <= 0) {
                    $panel.find('.vrm-email-recipient').val('');
                    setPanelEnabled($panel, false);
                    setWarning($panel, 'Select a user to load recipient email.');
                    return;
                }
                loadFixedRecipient($panel, panelKey, uid, notes);
            });
        }

        $panel.data('vrmFixedUserId', fixedUserId);
    }

    function refreshPanel(panelKey, options) {
        options = options || {};
        var $panel = $(panelEl(panelKey));
        if (!$panel.length) {
            return;
        }
        var notes = options.notes || '';
        var userSelectId = $panel.attr('data-vrm-email-user-select') || '';
        var fixedUserId = parseInt($panel.attr('data-vrm-email-recipient-user-id'), 10) || 0;

        $panel.find('.vrm-email-send-checkbox').prop('checked', true).prop('disabled', false);
        setWarning($panel, '');

        if (userSelectId) {
            var uid = parseInt($('#' + userSelectId).val(), 10) || 0;
            if (uid > 0) {
                loadFixedRecipient($panel, panelKey, uid, notes);
            } else {
                $panel.find('.vrm-email-recipient').val('');
                $panel.find('.vrm-email-subject').val(subjectDefaults[workflowAction(panelKey)] || '');
                $panel.find('.vrm-email-body').val('');
                setPanelEnabled($panel, false);
                setWarning($panel, 'Select a user to load recipient email.');
            }
            return;
        }

        if (fixedUserId > 0) {
            loadFixedRecipient($panel, panelKey, fixedUserId, notes);
        }
    }

    function collect(panelKey) {
        var $panel = $(panelEl(panelKey));
        if (!$panel.length) {
            return { send_email: 0 };
        }
        var send = $panel.find('.vrm-email-send-checkbox').is(':checked')
            && !$panel.find('.vrm-email-send-checkbox').prop('disabled');
        return {
            send_email: send ? 1 : 0,
            email_subject: String($panel.find('.vrm-email-subject').val() || '').trim(),
            email_body: String($panel.find('.vrm-email-body').val() || '').trim(),
            recipient_email: String($panel.find('.vrm-email-recipient').val() || '').trim()
        };
    }

    function preview(panelKey) {
        var $panel = $(panelEl(panelKey));
        if (!$panel.length) {
            return;
        }
        var subject = String($panel.find('.vrm-email-subject').val() || '').trim();
        var body = String($panel.find('.vrm-email-body').val() || '');
        var htmlBody = body;
        if (body.indexOf('<') === -1) {
            htmlBody = '<p>' + body.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\n/g, '<br>') + '</p>';
        }
        $('#vrm-email-preview-subject').text(subject || '(no subject)');
        $('#vrm-email-preview-body').html(htmlBody || '<p class="text-muted">(empty message)</p>');
        showPreviewModal();
    }

    function showPreviewModal() {
        var el = document.getElementById('vrm-email-preview-modal');
        if (!el) {
            window.alert($('#vrm-email-preview-subject').text() + '\n\n' + $('#vrm-email-preview-body').text());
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

    function syncNotes(panelKey, notes) {
        var $panel = $(panelEl(panelKey));
        if (!$panel.length || !$panel.find('.vrm-email-send-checkbox').is(':checked')) {
            return;
        }
        var name = $panel.data('vrmRecipientName') || '';
        fillDefaults($panel, panelKey, name, notes);
    }

    function init(config) {
        cfg = config || {};
        apiBase = resolveApiBase(cfg.assignmentApiBase || '/api/vrm/');
        $('.vrm-email-panel').each(function () {
            bindPanel($(this));
        });
        $(document).on('click', '.vrm-email-preview-btn', function (e) {
            e.preventDefault();
            var key = $(this).attr('data-vrm-email-preview') || '';
            if (key) {
                preview(key);
            }
        });
    }

    window.VrmWorkflowEmailPanel = {
        init: init,
        collect: collect,
        refresh: refreshPanel,
        preview: preview,
        syncNotes: syncNotes
    };
}(window.jQuery, window));
