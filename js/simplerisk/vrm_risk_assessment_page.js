(function ($) {
    'use strict';

    console.info('[VRM] vrm_risk_assessment_page.js build 20260720008');

    var vrmPendingDeleteId = null;

    var cfgEl = document.getElementById('vrm-risk-assessment-config');
    if (!cfgEl) {
        console.error('[VRM] Missing #vrm-risk-assessment-config');
        return;
    }
    var cfg = {};
    try {
        cfg = JSON.parse(cfgEl.textContent || '{}');
    } catch (e) {
        console.error('[VRM] Invalid config JSON', e);
        return;
    }
    var assessmentId = parseInt(cfg.assessmentId, 10) || 0;
    var assessmentYear = parseInt(cfg.assessmentYear, 10) || 0;
    var vrmRiskItemsEditable = !!cfg.vrmRiskItemsEditable;
    var vrmDefaultRiskOwner = cfg.vrmDefaultRiskOwner || '';
    var vrmDefaultCoordinatorTeamId = cfg.vrmDefaultCoordinatorTeamId || 0;
    var vrmDefaultCoordinatorTeamName = cfg.vrmDefaultCoordinatorTeamName || '';
    var riskItems = [];
    window.VRM_CSRF = cfg.csrfToken || '';

    if (!$) {
        console.error('[VRM] jQuery is not loaded — risk assessment UI will not work.');
        return;
    }

    function vrmRiskItemsApiUrl() {
        try {
            return new URL('api/risk_items_api.php', window.location.href).pathname;
        } catch (e) {
            var path = window.location.pathname || '';
            if (path.indexOf('/vrm/') !== -1 || path.slice(-4) === '/vrm' || path.indexOf('/vrm') !== -1) {
                return 'api/risk_items_api.php';
            }
            var base = (typeof window.BASE_URL !== 'undefined' && window.BASE_URL) ? String(window.BASE_URL).replace(/\/$/, '') : '';
            if (base) {
                return base + '/vrm/api/risk_items_api.php';
            }
            return 'api/risk_items_api.php';
        }
    }

    function vrmGetCsrfToken() {
        var t = window.VRM_CSRF || '';
        if (!t) {
            var el = document.getElementById('vrm_page_csrf_token');
            if (el && el.value) {
                t = el.value;
            }
        }
        return t;
    }

    function vrmPostData(payload) {
        return $.extend({}, payload || {}, { csrf_token: vrmGetCsrfToken() });
    }

    function vrmParseRiskItemsApiResponse(response) {
        if (response && typeof response === 'object') {
            return response;
        }
        try {
            return typeof response === 'string' ? JSON.parse(response) : { success: false, message: 'Empty response' };
        } catch (e) {
            return { success: false, message: 'Invalid server response (not JSON)' };
        }
    }

    function vrmAjaxErrorMessage(xhr) {
        var msg = 'Failed to connect to server';
        try {
            var body = (xhr && xhr.responseJSON) ? xhr.responseJSON : null;
            if (!body && xhr && xhr.responseText) {
                body = JSON.parse(xhr.responseText);
            }
            if (body && (body.message || body.error)) {
                msg = body.message || body.error;
            } else if (xhr && xhr.status) {
                msg = 'Server error (' + xhr.status + ')';
            }
        } catch (ignore) {}
        return msg;
    }

    function vrmPad3(n) {
        n = parseInt(n, 10) || 0;
        if (n >= 1000) {
            return String(n);
        }
        return ('000' + n).slice(-3);
    }

    /** Human-readable Risk ID for UI (risk_code), not internal id. displayIndex = 0-based row order fallback. */
    function vrmRiskCodeDisplay(item, displayIndex) {
        if (!item) {
            return '';
        }
        if (item.risk_code_display && String(item.risk_code_display).trim() !== '') {
            return String(item.risk_code_display);
        }
        if (item.risk_code && String(item.risk_code).trim() !== '') {
            return String(item.risk_code);
        }
        var seq = item.seq_no != null && String(item.seq_no) !== '' ? parseInt(item.seq_no, 10) : 0;
        if (seq <= 0 && displayIndex != null && !isNaN(displayIndex)) {
            seq = parseInt(displayIndex, 10) + 1;
        }
        if (seq > 0 && assessmentId > 0) {
            var year = assessmentYear > 0 ? assessmentYear : new Date().getFullYear();
            return 'VRM-' + year + '-' + vrmPad3(assessmentId) + '-' + vrmPad3(seq);
        }
        return item.id != null ? String(item.id) : '';
    }

    /** HTML-safe Risk ID with a wrap opportunity after "TPM-YYYY" so long codes break on two lines. */
    function vrmRiskCodeHtml(item, displayIndex) {
        var code = vrmRiskCodeDisplay(item, displayIndex);
        if (code === '') {
            return '';
        }
        var esc = VrmRiskUi && typeof VrmRiskUi.escapeHtml === 'function'
            ? VrmRiskUi.escapeHtml(code)
            : String(code).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        var parts = esc.split('-');
        if (parts.length > 2) {
            var first = parts.slice(0, 2).join('-');
            var rest = parts.slice(2).map(function(p) { return '<wbr>-' + p; }).join('');
            return first + rest;
        }
        return esc;
    }

    function vrmRiskCellTextHtml(val) {
        var s = (val == null || val === '') ? '' : String(val);
        if (s === '') {
            return '<span class="text-muted">—</span>';
        }
        return '<div>' + VrmRiskUi.escapeHtml(s).replace(/\n/g, "<br>") + '</div>';
    }

    function vrmAjaxJsonResponse(response, xhr) {
        if (response && typeof response === 'object') {
            return response;
        }
        var text = typeof response === 'string' ? response : (xhr && xhr.responseText ? xhr.responseText : '');
        return vrmParseRiskItemsApiResponse(text);
    }

    function vrmParseStoredOwnerForCustom(owner) {
        var o = (owner || '').trim();
        var implTime = '';
        var mEta = o.match(/\s\|\s*ETA:\s*(.+)$/);
        if (mEta) {
            implTime = mEta[1].trim();
            o = o.slice(0, mEta.index).trim();
        }
        var teamMatchName = null;
        var plainOwner = o;
        var mTeam = /^\s*Team:\s*(.+)$/i.exec(o);
        if (mTeam) {
            plainOwner = '';
            teamMatchName = mTeam[1].trim();
        } else {
            var mTeamMid = /^(.*?)\s*\|\s*Team:\s*(.+)$/i.exec(o);
            if (mTeamMid) {
                plainOwner = mTeamMid[1].trim();
                teamMatchName = mTeamMid[2].trim();
            }
        }
        return { plainOwner: plainOwner, implementationTime: implTime, teamMatchName: teamMatchName };
    }

    function vrmCoordinatorTeamIds(item) {
        var raw = item != null ? (item.coordinator_team_ids || '') : '';
        if (String(raw).trim() === '') {
            return [];
        }
        return String(raw).split(',').map(function(v) { return String(v).trim(); }).filter(function(v) { return v !== ''; });
    }

    function vrmResolvedCoordinatorTeamIds(item) {
        var ids = vrmCoordinatorTeamIds(item);
        if (ids.length === 0 && vrmDefaultCoordinatorTeamId) {
            return [String(vrmDefaultCoordinatorTeamId)];
        }
        return ids;
    }

    function vrmOwnerDisplayName(item) {
        if (!item) {
            return '';
        }
        if (item.owner_display_name != null && String(item.owner_display_name).trim() !== '') {
            return String(item.owner_display_name).trim();
        }
        return vrmParseStoredOwnerForCustom(item.owner || '').plainOwner;
    }

    function vrmShouldReloadForAssignTeamLeader() {
        if (cfg.needsAssignTlRefresh === true) {
            return true;
        }
        return (parseInt(cfg.riskItemCount, 10) || 0) === 0;
    }

    function vrmAfterRiskSavedSuccess() {
        if (!vrmShouldReloadForAssignTeamLeader()) {
            return false;
        }
        vrmReloadAfterFirstRiskSaved();
        return true;
    }

    function vrmReloadAfterFirstRiskSaved() {
        try {
            sessionStorage.setItem('vrm_scroll_workflow', '1');
        } catch (ignore) {}
        window.location.reload();
    }

    function loadRiskItems(done) {
        var payload = vrmPostData({ action: 'list', assessment_id: assessmentId });
        console.log('[VRM] LIST request POST', vrmRiskItemsApiUrl(), payload);

        $.ajax({
            url: vrmRiskItemsApiUrl(),
            type: 'POST',
            cache: false,
            dataType: 'json',
            data: payload,
            success: function(response, _textStatus, xhr) {
                var data = vrmAjaxJsonResponse(response, xhr);
                var items = data.data || [];
                console.log('[VRM] LIST response', {
                    success: !!data.success,
                    message: data.message || null,
                    count: items.length,
                    ids: items.map(function(i) { return i.id; })
                });
                if (data.success) {
                    riskItems = items;
                    renderRiskItems();
                    if (typeof done === 'function') {
                        done(null, items);
                    }
                } else {
                    if (typeof done === 'function') {
                        done(new Error(data.message || 'List failed'));
                    }
                    alert('Error loading risks: ' + (data.message || 'Unknown error'));
                }
            },
            error: function(xhr) {
                var data = vrmAjaxJsonResponse(null, xhr);
                console.error('[VRM] LIST HTTP error', xhr.status, data);
                if (typeof done === 'function') {
                    done(new Error(data.message || ('HTTP ' + (xhr.status || '?'))));
                }
                alert('Error loading risks: ' + (data.message || ('HTTP ' + (xhr.status || '?'))));
            }
        });
    }

    function vrmRemoveRiskItemFromUi(deletedId) {
        var id = parseInt(String(deletedId), 10);
        if (!id) {
            return;
        }
        riskItems = riskItems.filter(function(item) {
            return parseInt(item.id, 10) !== id;
        });
        renderRiskItems();
    }

    /**
     * Server-side POST delete via page form (reliable fallback).
     */
    function vrmSubmitDeleteRiskItemFormPost(id) {
        var form = document.getElementById('vrm-delete-risk-item-form');
        var idInput = document.getElementById('vrm_delete_risk_item_id');
        if (!form || !idInput) {
            alert('Delete form not available. Please reload the page (Ctrl+Shift+R).');
            return;
        }
        idInput.value = String(id);
        var tokenEl = form.querySelector('input[name="csrf_token"]');
        if (tokenEl) {
            tokenEl.value = vrmGetCsrfToken();
        }
        console.log('[VRM] DELETE form POST risk_item_id=', id);
        form.submit();
    }

    function vrmOnDeleteApiResult(id, data, httpStatus) {
        console.log('[VRM] DELETE response', {
            httpStatus: httpStatus,
            success: !!(data && data.success),
            message: data && data.message ? data.message : null,
            assessment_id: data && data.assessment_id ? data.assessment_id : null
        });
        if (data && data.success) {
            vrmRemoveRiskItemFromUi(id);
            loadRiskItems(function(err, items) {
                if (!err) {
                    console.log('[VRM] UI refreshed after delete, item count=', items.length);
                }
            });
            return;
        }
        alert('Error: ' + ((data && data.message) ? data.message : 'Delete failed'));
    }

    function vrmShowDeleteConfirmModal(id) {
        vrmPendingDeleteId = id;
        var item = riskItems.find(function(r) { return parseInt(r.id, 10) === id; });
        var title = item && item.title ? String(item.title) : ('#' + id);
        var codeLabel = item ? vrmRiskCodeDisplay(item) : ('id ' + id);
        if (!codeLabel) {
            codeLabel = 'id ' + id;
        }
        $('#vrm-delete-confirm-text').text('Bạn có chắc muốn xóa risk item "' + title + '" (' + codeLabel + ')? Hành động này không thể hoàn tác.');

        var el = document.getElementById('vrm-delete-confirm-dialog');
        if (!el) {
            alert('Delete dialog missing. Please reload the page.');
            return;
        }
        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(el).show();
        } else if (typeof $ !== 'undefined' && $(el).modal) {
            $(el).modal('show');
        }
    }

    function vrmExecuteConfirmedDelete() {
        var id = vrmPendingDeleteId;
        vrmPendingDeleteId = null;
        if (!id || id <= 0) {
            return;
        }
        console.log('[VRM] DELETE confirmed (modal) — submitting form for risk_item_id=', id);
        if (!vrmGetCsrfToken()) {
            alert('Error: Missing security token. Please reload the page (Ctrl+Shift+R) and try again.');
            return;
        }
        vrmSubmitDeleteRiskItemFormPost(id);
    }

    /**
     * Delete via server form POST (same origin/CSRF as page). Reloads assessment with updated list.
     */
    function vrmSubmitDeleteRiskItem(itemId) {
        console.log('[VRM] DELETE click', itemId, 'assessment', assessmentId);

        if (!vrmRiskItemsEditable) {
            alert('Read-only (Assessment already submitted).');
            return;
        }

        var id = parseInt(String(itemId), 10);
        if (!id || id <= 0) {
            console.error('[VRM] DELETE invalid risk_item_id from button data-id=', itemId);
            alert('Error: Invalid risk item id');
            return;
        }

        vrmShowDeleteConfirmModal(id);
    }

    /**
     * Optional: AJAX delete + in-place table refresh (use if form POST is not desired).
     */
    function vrmSubmitDeleteRiskItemAjax(itemId) {
        var id = parseInt(String(itemId), 10);
        if (!id || !vrmGetCsrfToken()) {
            return;
        }
        var payload = vrmPostData({ action: 'remove_item', id: id, assessment_id: assessmentId });
        console.log('[VRM] DELETE AJAX POST', vrmRiskItemsApiUrl(), payload);
        $.ajax({
            url: vrmRiskItemsApiUrl(),
            type: 'POST',
            cache: false,
            dataType: 'text',
            data: payload,
            success: function(responseText, _textStatus, xhr) {
                vrmOnDeleteApiResult(id, vrmAjaxJsonResponse(responseText, xhr), xhr.status);
            },
            error: function(xhr, textStatus) {
                var data = vrmAjaxJsonResponse(null, xhr);
                console.error('[VRM] DELETE AJAX failed', textStatus, xhr.status, data);
                if (xhr.status === 200 && data && data.success) {
                    vrmOnDeleteApiResult(id, data, xhr.status);
                    return;
                }
                alert('Delete failed: ' + ((data && data.message) ? data.message : ('HTTP ' + (xhr.status || '?'))));
            }
        });
    }

    function vrmBuildRiskItemDeleteControl(itemId) {
        var $wrap = $('<div class="d-flex justify-content-center align-items-center mt-1"></div>');

        var $delBtn = $('<button type="button" class="btn btn-sm btn-danger delete-risk-item">Delete</button>')
            .attr('data-id', String(itemId));
        $delBtn.on('click', function(e) {
            e.preventDefault();
            e.stopImmediatePropagation();
            vrmSubmitDeleteRiskItem(String(itemId));
        });
        $wrap.append($delBtn);

        return $wrap;
    }

    function vrmAppendHtmlTd($tr, classNames, html) {
        var $td = $('<td></td>');
        if (classNames) {
            $td.addClass(classNames);
        }
        $td.html(html);
        $tr.append($td);
    }

    function renderRiskItems() {
        var tbody = $('#risk_items_tbody');
        tbody.empty();

        if (!riskItems.length) {
            tbody.append(
                '<tr><td colspan="9" class="text-center text-muted py-4">No risk items. Use Add Custom Risk or template setup to add risks.</td></tr>'
            );
            return;
        }

        if (typeof VrmRiskUi === 'undefined') {
            console.error('[VRM] VrmRiskUi is not loaded (vrm_helpers.js)');
            tbody.append('<tr><td colspan="9" class="text-danger">Risk UI helpers failed to load. Hard reload the page (Ctrl+Shift+R).</td></tr>');
            return;
        }

        riskItems.forEach(function(item, index) {
            var fromTemplate = item.template_risk_id != null && String(item.template_risk_id) !== '' && parseInt(item.template_risk_id, 10) > 0;
            var isCustom = !fromTemplate;
            var itemId = parseInt(item.id, 10);

            var $tr = $('<tr></tr>');

            var $riskIdTd = $('<td class="vrm-risk-id-cell align-middle' + (vrmRiskItemsEditable ? ' vrm-risk-id-clickable' : '') + '" data-id="' + itemId + '"></td>');
            $riskIdTd.html('<span class="vrm-risk-code-link">' + vrmRiskCodeHtml(item, index) + '</span>');
            if (vrmRiskItemsEditable) {
                $riskIdTd.append(vrmBuildRiskItemDeleteControl(itemId));
            }
            $tr.append($riskIdTd);

            var $titleTd = $('<td class="align-middle"></td>');
            if (isCustom) {
                $titleTd.append('<i class="fas fa-star text-warning"></i> ');
            }
            $titleTd.append(document.createTextNode(item.title || ''));
            $tr.append($titleTd);

            $tr.append($('<td class="align-middle"></td>').text(item.description || ''));

            vrmAppendHtmlTd($tr, 'text-center align-middle vrm-risk-metric-col', VrmRiskUi.riskCellFromItem(item, "inherent_risk_score"));
            vrmAppendHtmlTd($tr, 'text-center align-middle vrm-risk-metric-col', VrmRiskUi.riskCellFromItem(item, "residual_risk_score"));

            vrmAppendHtmlTd($tr, 'align-middle', vrmRiskCellTextHtml(
                item.current_measure_display != null ? item.current_measure_display : (item.control || '')
            ));
            vrmAppendHtmlTd($tr, 'align-middle', vrmRiskCellTextHtml(
                item.additional_measure_display != null ? item.additional_measure_display : (item.mitigation || '')
            ));
            var implResponsibility = item.implementation_responsibility != null ? String(item.implementation_responsibility) : '';
            var coordResponsibility = item.coordinator_responsibility != null ? String(item.coordinator_responsibility) : '';
            var responsibilityParts = [];
            if (implResponsibility !== '') {
                responsibilityParts.push(VrmRiskUi.escapeHtml(implResponsibility).replace(/\n/g, '<br/>'));
            }
            if (coordResponsibility !== '') {
                responsibilityParts.push('<span class="text-muted">' + VrmRiskUi.escapeHtml(coordResponsibility).replace(/\n/g, '<br/>') + '</span>');
            }
            vrmAppendHtmlTd($tr, 'align-middle', '<div>' +
                (responsibilityParts.length ? responsibilityParts.join('<br/>') : '<span class="text-muted">—</span>') +
                '</div>');

            var $ownerTd = $('<td class="align-middle"></td>');
            var ownerName = vrmOwnerDisplayName(item);
            if (ownerName) {
                $ownerTd.text(ownerName);
            } else {
                $ownerTd.html('<span class="text-muted">—</span>');
            }
            $tr.append($ownerTd);

            tbody.append($tr);
        });
    }

    $(document).ready(function() {
    function vrmApplyRiskAssessmentReadOnlyUi() {
        if (vrmRiskItemsEditable) {
            return;
        }
        $('#risk-item-form').find('input, select, textarea').prop('disabled', true);
        $('#risk-item-form').find('fieldset').prop('disabled', true);
        $('#custom-risk-form').find('input, select, textarea').prop('disabled', true);
        $('#save-risk-item, #add-custom-risk-item').prop('disabled', true).addClass('disabled');
    }

    function loadTeamsIntoSelect($select, selectedTeamId, selectedTeamName, done, selectedTeamIds) {
        $.ajax({
            url: '../vrm/api/vendor_risk_templates_api.php',
            type: 'POST',
            data: { action: 'teams' },
            dataType: 'text',
            success: function(response) {
                var data;
                try {
                    data = typeof response === 'string' ? JSON.parse(response) : response;
                } catch (e) {
                    if (typeof done === 'function') done();
                    return;
                }
                var multiSelected = [];
                if ($select.prop('multiple') && selectedTeamIds && selectedTeamIds.length) {
                    multiSelected = selectedTeamIds.map(function(v) { return String(v); });
                }
                $select.empty();
                if (!$select.prop('multiple')) {
                    $select.append('<option value="">Select Team</option>');
                }
                if ($select.hasClass('multiselect') && $select.data('multiselect')) {
                    $select.multiselect('destroy');
                }
                if (data.success && data.teams) {
                    $.each(data.teams, function(_, t) {
                        var id = t.id != null ? String(t.id) : '';
                        var opt = $('<option/>').attr('value', id).text(t.name || ('Team #' + id));
                        var pickById = selectedTeamId != null && String(selectedTeamId) !== '' && String(selectedTeamId) === id;
                        var pickByName = !pickById && selectedTeamName && (t.name || '').trim() === String(selectedTeamName).trim();
                        if (pickById || pickByName || multiSelected.indexOf(id) !== -1) {
                            opt.prop('selected', true);
                        }
                        $select.append(opt);
                    });
                }
                if ($select.hasClass('multiselect')) {
                    $select.multiselect({
                        enableFiltering: true,
                        enableCaseInsensitiveFiltering: true,
                        buttonWidth: '100%',
                        maxHeight: 250,
                        nonSelectedText: 'Chọn team phối hợp...',
                        buttonClass: 'btn btn-light btn-sm border form-select'
                    });
                }
                if (typeof done === 'function') done();
            },
            error: function() {
                if (typeof done === 'function') done();
            }
        });
    }

    function loadTeamsForCustomRisk(selectedTeamId, done) {
        loadTeamsIntoSelect($('#custom_team_id'), selectedTeamId, null, done);
    }

    function setRiskEditFieldsetMode(isCustom) {
        if (isCustom) {
            $('#risk-edit-template-fields').prop('disabled', true).addClass('d-none');
            $('#risk-edit-custom-fields').prop('disabled', false).removeClass('d-none');
        } else {
            $('#risk-edit-template-fields').prop('disabled', false).removeClass('d-none');
            $('#risk-edit-custom-fields').prop('disabled', true).addClass('d-none');
        }
    }

    vrmApplyRiskAssessmentReadOnlyUi();
    var pageCsrfEl = document.getElementById('vrm_page_csrf_token');
    if (pageCsrfEl && window.VRM_CSRF) {
        pageCsrfEl.value = window.VRM_CSRF;
    }
    loadRiskItems();

    $('#vrm-delete-confirm-btn').on('click', function() {
        var el = document.getElementById('vrm-delete-confirm-dialog');
        if (el && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            var inst = bootstrap.Modal.getInstance(el);
            if (inst) {
                inst.hide();
            }
        } else if (el && $(el).modal) {
            $(el).modal('hide');
        }
        vrmExecuteConfirmedDelete();
    });

    $('#vrm-delete-confirm-dialog').on('hidden.bs.modal', function() {
        if (vrmPendingDeleteId !== null) {
            console.log('[VRM] DELETE cancelled — closed confirm modal without deleting');
            vrmPendingDeleteId = null;
        }
    });

    // Add custom risk button
    $('.add-custom-risk').click(function() {
        if (!vrmRiskItemsEditable) {
            alert('Read-only (Assessment already submitted).');
            return;
        }
        $('#custom-risk-form')[0].reset();
        $('#custom_risk_owner').val(typeof vrmDefaultRiskOwner !== 'undefined' ? vrmDefaultRiskOwner : '');
        loadTeamsForCustomRisk('', function() {
            loadTeamsIntoSelect($('#custom_coordinator_team_id'), '', '', function() {
                $('#custom-risk-dialog').modal('show');
            });
        });
    });
    
    // Open the edit dialog for a risk item (shared by Edit button and Risk ID click)
    function vrmOpenRiskItemEdit(riskItemId) {
        if (!vrmRiskItemsEditable) {
            alert('Read-only (Assessment already submitted). Risk items cannot be edited.');
            return;
        }
        var riskItem = riskItems.find(item => item.id == riskItemId);
        
        if (riskItem) {
            var isCustom = !riskItem.template_risk_id;
            $('#risk_item_id').val(riskItem.id);
            $('#is_custom_risk').val(isCustom ? '1' : '0');
            $('#risk_title').val(riskItem.title);
            $('#risk_description').val(riskItem.description || '');

            if (isCustom) {
                setRiskEditFieldsetMode(true);
                var parsed = vrmParseStoredOwnerForCustom(riskItem.owner);
                $('#risk_owner').val(parsed.plainOwner);
                $('#risk_cst_implementation_time').val(parsed.implementationTime);
                $('#risk_cst_inherent_impact').val(riskItem.inherent_impact || '');
                $('#risk_cst_inherent_likelihood').val(riskItem.inherent_likelihood || '');
                var inhI = riskItem.inherent_impact || 'Medium';
                var inhL = riskItem.inherent_likelihood || 'Medium';
                var resI = (riskItem.residual_impact !== null && riskItem.residual_impact !== undefined && String(riskItem.residual_impact).trim() !== '')
                    ? riskItem.residual_impact : inhI;
                var resL = (riskItem.residual_likelihood !== null && riskItem.residual_likelihood !== undefined && String(riskItem.residual_likelihood).trim() !== '')
                    ? riskItem.residual_likelihood : inhL;
                $('#risk_cst_residual_impact').val(resI);
                $('#risk_cst_residual_likelihood').val(resL);
                $('#risk_cst_control').val(riskItem.current_measure_display || riskItem.control || '');
                $('#risk_cst_mitigation').val(riskItem.additional_measure_display || riskItem.mitigation || '');
                $('#risk_cst_status').val(riskItem.status || 'Open');
                var cstCoordIds = vrmResolvedCoordinatorTeamIds(riskItem);
                loadTeamsIntoSelect($('#risk_cst_team_id'), '', parsed.teamMatchName, function() {
                    loadTeamsIntoSelect($('#risk_cst_coordinator_team_id'), '', '', function() {
                        $('#risk-item-dialog .modal-title').text('Edit Custom Risk');
                        $('#risk-item-dialog').modal('show');
                    }, cstCoordIds);
                });
            } else {
                setRiskEditFieldsetMode(false);
                var parsedTpl = vrmParseStoredOwnerForCustom(riskItem.owner || '');
                $('#risk_owner').val(parsedTpl.plainOwner);
                var implTpl = (parsedTpl.implementationTime || '').trim() !== ''
                    ? parsedTpl.implementationTime
                    : (riskItem.implementation_time_display || '');
                $('#risk_tpl_implementation_time').val(implTpl);
                $('#risk_tpl_inherent_impact').val(riskItem.inherent_impact || '');
                $('#risk_tpl_inherent_likelihood').val(riskItem.inherent_likelihood || '');
                $('#risk_tpl_residual_impact').val(riskItem.residual_impact || '');
                $('#risk_tpl_residual_likelihood').val(riskItem.residual_likelihood || '');
                $('#risk_tpl_control').val(riskItem.current_measure_display || riskItem.control || '');
                $('#risk_tpl_mitigation').val(riskItem.additional_measure_display || riskItem.mitigation || '');
                $('#risk_tpl_status').val(riskItem.status || 'Open');
                var tplTeamId = riskItem.template_implementation_team_id != null && riskItem.template_implementation_team_id !== ''
                    ? String(riskItem.template_implementation_team_id)
                    : '';
                loadTeamsIntoSelect($('#risk_tpl_team_id'), tplTeamId, parsedTpl.teamMatchName, function() {
                    var tplCoordIds = vrmResolvedCoordinatorTeamIds(riskItem);
                    loadTeamsIntoSelect($('#risk_tpl_coordinator_team_id'), '', '', function() {
                        $('#risk-item-dialog .modal-title').text('Edit Risk Item');
                        $('#risk-item-dialog').modal('show');
                    }, tplCoordIds);
                });
            }
        }
    }
    
    // Click on Risk ID opens the edit dialog
    $(document).on('click', '#risk_items_tbody td.vrm-risk-id-cell', function() {
        var $td = $(this);
        if (vrmRiskItemsEditable) {
            $td.css('cursor', 'pointer');
        }
        vrmOpenRiskItemEdit($td.data('id'));
    });
    
    // Save risk item
    $('#save-risk-item').click(function() {
        if (!vrmRiskItemsEditable) {
            alert('Read-only (Assessment already submitted).');
            return;
        }
        var formEl = document.getElementById('risk-item-form');
        if (formEl && typeof formEl.checkValidity === 'function' && !formEl.checkValidity()) {
            formEl.reportValidity();
            return;
        }
        var formData = $('#risk-item-form').serializeArray();
        var coordSelIds = ['risk_tpl_coordinator_team_id', 'risk_cst_coordinator_team_id'];
        var coordVals = [];
        coordSelIds.forEach(function(selId) {
            var el = document.getElementById(selId);
            if (el && el.selectedOptions && !el.disabled) {
                Array.prototype.slice.call(el.selectedOptions).forEach(function(opt) {
                    if (String(opt.value).trim() !== '') {
                        coordVals.push(opt.value);
                    }
                });
            }
        });
        if (coordVals.length) {
            formData = formData.filter(function(f) { return f.name.indexOf('coordinator_team_id') !== 0; });
            coordVals.forEach(function(v) {
                formData.push({ name: 'coordinator_team_id[]', value: v });
            });
        } else {
            alert('Vui lòng chọn ít nhất một team trong Trách nhiệm phối hợp.');
            return;
        }
        formData.push({ name: 'action', value: 'update' });
        formData.push({ name: 'assessment_id', value: String(assessmentId) });
        formData.push({ name: 'csrf_token', value: vrmGetCsrfToken() });
        
        $.ajax({
            url: vrmRiskItemsApiUrl(),
            type: 'POST',
            dataType: 'json',
            data: $.param(formData),
            success: function(data) {
                data = vrmParseRiskItemsApiResponse(data);
                if (data.success) {
                    $('#risk-item-dialog').modal('hide');
                    if (vrmAfterRiskSavedSuccess()) {
                        return;
                    }
                    loadRiskItems();
                    alert('Risk item updated successfully');
                } else {
                    alert('Error: ' + data.message);
                }
            },
            error: function(xhr) {
                alert('Error: ' + vrmAjaxErrorMessage(xhr));
            }
        });
    });
    
    // Add custom risk
    $('#add-custom-risk-item').click(function() {
        if (!vrmRiskItemsEditable) {
            alert('Read-only (Assessment already submitted).');
            return;
        }
        var formEl = document.getElementById('custom-risk-form');
        if (formEl && typeof formEl.checkValidity === 'function' && !formEl.checkValidity()) {
            formEl.reportValidity();
            return;
        }
var formData = $('#custom-risk-form').serializeArray();
        var coordSelectCst = document.getElementById('risk_cst_coordinator_team_id');
        if (coordSelectCst && coordSelectCst.selectedOptions) {
            formData = formData.filter(function(f) { return f.name.indexOf('coordinator_team_id') !== 0; });
            Array.prototype.slice.call(coordSelectCst.selectedOptions).forEach(function(opt) {
                formData.push({ name: 'coordinator_team_id[]', value: opt.value });
            });
        }
        var coordSelectNew = document.getElementById('custom_coordinator_team_id');
        if (coordSelectNew && coordSelectNew.selectedOptions) {
            formData = formData.filter(function(f) { return f.name.indexOf('coordinator_team_id') !== 0; });
            Array.prototype.slice.call(coordSelectNew.selectedOptions).forEach(function(opt) {
                formData.push({ name: 'coordinator_team_id[]', value: opt.value });
            });
        }
        formData.push({ name: 'action', value: 'create' });
        formData.push({ name: 'assessment_id', value: String(assessmentId) });
        formData.push({ name: 'csrf_token', value: vrmGetCsrfToken() });
        
        $.ajax({
            url: vrmRiskItemsApiUrl(),
            type: 'POST',
            dataType: 'json',
            data: $.param(formData),
            success: function(data) {
                data = vrmParseRiskItemsApiResponse(data);
                if (data.success) {
                    $('#custom-risk-dialog').modal('hide');
                    if (vrmAfterRiskSavedSuccess()) {
                        return;
                    }
                    loadRiskItems();
                    alert('Custom risk added successfully');
                } else {
                    alert('Error: ' + data.message);
                }
            },
            error: function(xhr) {
                alert('Error: ' + vrmAjaxErrorMessage(xhr));
            }
        });
    });
    
    // Save all changes
    $('.save-all-changes').click(function() {
        alert('All changes have been saved automatically when editing individual items.');
    });
    
    // Submit assessment
    $('.submit-assessment').click(function() {
        if (!vrmRiskItemsEditable) {
            return;
        }
        if (confirm('Are you sure you want to submit this assessment? You will not be able to edit it after submission.')) {
            $.ajax({
                url: '../vrm/api/assessments_api.php',
                type: 'POST',
                data: vrmPostData({ action: 'submit', id: assessmentId }),
                success: function(response) {
                    var data = vrmParseRiskItemsApiResponse(response);
                    if (data.success) {
                        alert('Assessment submitted successfully');
                        location.reload();
                    } else {
                        alert('Error: ' + data.message);
                    }
                }
            });
        }
    });

    function vrmFormatSignedAtForApi(value) {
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

    function vrmInitSignedDocumentUi() {
        var copyBtn = document.getElementById('vrm-copy-document-id');
        if (copyBtn) {
            copyBtn.addEventListener('click', function () {
                var el = document.getElementById('vrm-signed-document-id');
                var text = el ? (el.textContent || '').trim() : '';
                if (!text) {
                    return;
                }
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text).then(function () {
                        copyBtn.textContent = 'Copied';
                        setTimeout(function () { copyBtn.textContent = 'Copy'; }, 1500);
                    });
                } else {
                    window.prompt('Copy document ID:', text);
                }
            });
        }

        var form = document.getElementById('vrm-signed-document-form');
        if (!form || !cfg.canLinkSignedDocument) {
            return;
        }

        var apiUrl = cfg.signedDocumentApiUrl || '../api/vrm/save_signed_document.php';
        var errEl = document.getElementById('vrm-signed-document-error');
        var submitBtn = document.getElementById('vrm-save-signed-document-btn');

        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            if (typeof form.checkValidity === 'function' && !form.checkValidity()) {
                form.reportValidity();
                return;
            }

            var payload = {
                assessment_id: assessmentId,
                document_id: (document.getElementById('vrm_signed_document_id') || {}).value || '',
                signed_at: vrmFormatSignedAtForApi((document.getElementById('vrm_signed_at') || {}).value || ''),
                verification_url: (document.getElementById('vrm_verification_url') || {}).value || '',
                csrf_token: vrmGetCsrfToken()
            };

            if (submitBtn) {
                submitBtn.disabled = true;
            }
            if (errEl) {
                errEl.classList.add('d-none');
                errEl.textContent = '';
            }

            $.ajax({
                url: apiUrl,
                type: 'POST',
                dataType: 'json',
                data: payload,
                success: function (response) {
                    if (response && response.success) {
                        location.reload();
                        return;
                    }
                    var msg = (response && response.error) ? response.error : 'Failed to link signed document';
                    if (errEl) {
                        errEl.textContent = msg;
                        errEl.classList.remove('d-none');
                    } else {
                        alert('Error: ' + msg);
                    }
                    if (submitBtn) {
                        submitBtn.disabled = false;
                    }
                },
                error: function (xhr) {
                    var msg = 'Failed to connect to server';
                    try {
                        var body = xhr.responseJSON || JSON.parse(xhr.responseText || '{}');
                        if (body && body.error) {
                            msg = body.error;
                        }
                    } catch (ignore) {}
                    if (errEl) {
                        errEl.textContent = msg;
                        errEl.classList.remove('d-none');
                    } else {
                        alert('Error: ' + msg);
                    }
                    if (submitBtn) {
                        submitBtn.disabled = false;
                    }
                }
            });
        });
    }

    vrmInitSignedDocumentUi();

    }); // end $(document).ready

})(jQuery);
