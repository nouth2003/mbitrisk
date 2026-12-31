<script>
window.VRM_I18N = <?= json_encode($vrm_template_i18n, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?>;
window.VRM_VRT_HIDE_IMPACT_LIKELIHOOD = <?= !empty($vrm_risk_templates_hide_impact_likelihood) ? 'true' : 'false' ?>;
window.VRM_VRT_HIDE_ID = <?= !empty($vrm_risk_templates_hide_id) ? 'true' : 'false' ?>;
window.VRM_VRT_HIDE_ACTIONS = <?= !empty($vrm_risk_templates_hide_actions) ? 'true' : 'false' ?>;
window.VRM_VRT_HIDE_DELETE = <?= !empty($vrm_risk_templates_hide_delete) ? 'true' : 'false' ?>;
if (typeof window.VRM_CSRF === 'undefined') {
    window.VRM_CSRF = <?= json_encode($vrm_csrf_token ?? '', JSON_THROW_ON_ERROR) ?>;
}
if (typeof vrmPostData !== 'function') {
function vrmPostData(payload) {
    var d = payload || {};
    if (window.VRM_CSRF) {
        d.csrf_token = window.VRM_CSRF;
    }
    return d;
}
}
$(document).ready(function() {
    $.ajaxSetup({
        beforeSend: function(xhr, settings) {
            if (settings.type && settings.type.toUpperCase() === 'POST'
                && settings.url && settings.url.indexOf('/vrm/api/') !== -1
                && window.VRM_CSRF) {
                xhr.setRequestHeader('X-CSRF-Token', window.VRM_CSRF);
            }
        }
    });
    var VRT_I18N = window.VRM_I18N || {};

    function vrtTeamFallbackLabel(id) {
        var tpl = VRT_I18N.teamFallback || 'Team #%s';
        return tpl.replace('%s', id);
    }

    function vrtBuildLevelSelectHtml(emptyLabel, includeEmpty) {
        var h = '';
        if (includeEmpty) {
            h += '<option value="">' + $('<div/>').text(emptyLabel || '').html() + '</option>';
        }
        $.each(VRT_I18N.levels || [], function(_, lv) {
            h += '<option value="' + $('<div/>').text(lv.value).html() + '">' + $('<div/>').text(lv.label).html() + '</option>';
        });
        return h;
    }

    function vrtBuildCategorySelectHtml(emptyLabel) {
        var h = '<option value="">' + $('<div/>').text(emptyLabel || '').html() + '</option>';
        $.each(VRT_I18N.categories || [], function(_, cat) {
            h += '<option value="' + $('<div/>').text(cat.value).html() + '">' + $('<div/>').text(cat.label).html() + '</option>';
        });
        return h;
    }

    function renderGroupedTeamSelect($sel, teamsByCenter, selectedTeamId) {
        $sel.empty().append('<option value="">' + $('<div/>').text(VRT_I18N.selectTeam || '').html() + '</option>');
        if (!teamsByCenter || !teamsByCenter.length) {
            return;
        }
        var selected = selectedTeamId != null && selectedTeamId !== '' ? String(selectedTeamId) : '';
        $.each(teamsByCenter, function(_, center) {
            var label = center.name || (VRT_I18N.noCenter || 'No center');
            if (center.prefix) {
                label = '[' + center.prefix + '] ' + label;
            }
            var $og = $('<optgroup/>').attr('label', label);
            $.each(center.teams || [], function(__, t) {
                var id = t.id != null ? String(t.id) : '';
                var opt = $('<option/>').attr('value', id).text(t.name || vrtTeamFallbackLabel(id));
                if (selected !== '' && selected === id) {
                    opt.prop('selected', true);
                }
                $og.append(opt);
            });
            $sel.append($og);
        });
    }

    function loadTeamsForTemplateForm(selectedTeamId, done) {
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
                var $sel = $('#template_implementation_team_id');
                if (data.success && data.teams_by_center) {
                    renderGroupedTeamSelect($sel, data.teams_by_center, selectedTeamId);
                } else if (data.success && data.teams) {
                    renderGroupedTeamSelect($sel, [{
                        center_id: 0,
                        name: VRT_I18N.noCenter || 'No center',
                        prefix: '',
                        teams: data.teams
                    }], selectedTeamId);
                }
                if (typeof done === 'function') done();
            },
            error: function() {
                if (typeof done === 'function') done();
            }
        });
    }

    var vrtEnumSelect = vrtBuildLevelSelectHtml(VRT_I18N.filterEmpty || '—', true);
    var vrtCategorySelect = vrtBuildCategorySelectHtml(VRT_I18N.filterEmpty || '—');

    function vrmInitVendorRiskTemplatesTable() {
        if (!$.fn.dataTable || !$('#vendor_risk_templates').length) {
            return null;
        }
        if ($.fn.dataTable.isDataTable('#vendor_risk_templates')) {
            return window.vrmTemplatesTable || $('#vendor_risk_templates').DataTable();
        }

        var $vrtTable = $('#vendor_risk_templates');
        var $vrtThead = $vrtTable.find('thead');
        if (!$vrtThead.find('tr.vrt-filter-row').length) {
            $vrtThead.find('tr:first').clone(true).appendTo($vrtThead).addClass('vrt-filter-row');
        }
        var $vrtHeaderLabels = $vrtThead.find('tr:first th');

        var templatesTable;
        $vrtThead.find('tr.vrt-filter-row th').each(function(i) {
            var $th = $(this);
            var dataName = $th.attr('data-name') || '';
            var label = $vrtHeaderLabels.eq(i).text().trim();
            $th.empty();
            if (dataName === 'actions') {
                $th.html('<span class="text-muted small">' + $('<div/>').text(VRT_I18N.filterEmpty || '—').html() + '</span>');
                return;
            }
            var $ctl;
            if (dataName === 'category') {
                $ctl = $('<select class="form-select form-select-sm"></select>').html(vrtCategorySelect);
            } else if (dataName === 'inherent_impact' || dataName === 'inherent_likelihood'
                || dataName === 'residual_impact' || dataName === 'residual_likelihood') {
                $ctl = $('<select class="form-select form-select-sm"></select>').html(vrtEnumSelect);
            } else {
                $ctl = $('<input type="text" class="form-control form-control-sm" />').attr('placeholder', label);
            }
            $th.append($ctl);
            $ctl.on('input change', function() {
                var v = ($(this).val() || '').trim();
                if (templatesTable) {
                    templatesTable.column(i).search(v).draw();
                }
            });
        });

        templatesTable = $vrtTable.DataTable({
            ajax: {
                url: '../vrm/api/vendor_risk_templates_api.php',
                type: 'POST',
                data: { action: 'list' },
                dataSrc: vrmDtAjaxDataSrc
            },
            processing: false,
            serverSide: false,
            orderCellsTop: true,
            scrollX: true,
            columns: (function() {
                var vrtHideImpactLikelihood = !!window.VRM_VRT_HIDE_IMPACT_LIKELIHOOD;
                var vrtHideId = !!window.VRM_VRT_HIDE_ID;
                var cols = [];
                if (!vrtHideId) {
                    cols.push({ data: 'id', className: 'text-center' });
                }
                cols.push(
                    {
                        data: 'title',
                        render: function(d, type, row) {
                            if (type === 'filter' || type === 'sort' || type === 'type') {
                                return d != null ? String(d) : '';
                            }
                            return '<a href="#" class="edit-template vrt-title-link" data-id="' + row.id + '">' + $('<div/>').text(d || '').html() + '</a>';
                        }
                    },
                    { data: 'description' },
                    {
                        data: 'category',
                        render: function(d, type) {
                            var stored = (d == null || d === '') ? '' : String(d);
                            if (type === 'filter' || type === 'sort') {
                                return stored;
                            }
                            var label = stored;
                            $.each(VRT_I18N.categories || [], function(_, cat) {
                                if (cat.value === stored) {
                                    label = cat.label;
                                    return false;
                                }
                            });
                            return $('<div/>').text(label).html();
                        }
                    }
                );
                if (!vrtHideImpactLikelihood) {
                    cols.push(
                        {
                            data: 'inherent_impact',
                            className: 'text-center align-middle',
                            render: function(d, type) {
                                if (typeof VrmRiskUi === 'undefined') {
                                    return d != null ? String(d) : '';
                                }
                                var info = VrmRiskUi.levelInfo(d);
                                if (type === 'sort') return info ? info.num : 0;
                                return VrmRiskUi.levelCell(d);
                            }
                        },
                        {
                            data: 'inherent_likelihood',
                            className: 'text-center align-middle',
                            render: function(d, type) {
                                if (typeof VrmRiskUi === 'undefined') {
                                    return d != null ? String(d) : '';
                                }
                                var info = VrmRiskUi.levelInfo(d);
                                if (type === 'sort') return info ? info.num : 0;
                                return VrmRiskUi.levelCell(d);
                            }
                        }
                    );
                }
                cols.push({
                    data: 'inherent_risk',
                    className: 'text-center align-middle',
                    render: function(d, type) {
                        if (type === 'sort') return parseFloat(d) || 0;
                        if (typeof VrmRiskUi === 'undefined') {
                            return d != null ? String(d) : '';
                        }
                        return VrmRiskUi.riskBadgeNorm10(d);
                    }
                });
                if (!vrtHideImpactLikelihood) {
                    cols.push(
                        {
                            data: 'residual_impact',
                            className: 'text-center align-middle',
                            render: function(d, type) {
                                if (typeof VrmRiskUi === 'undefined') {
                                    return d != null ? String(d) : '';
                                }
                                var info = VrmRiskUi.levelInfo(d);
                                if (type === 'sort') return info ? info.num : 0;
                                return VrmRiskUi.levelCell(d);
                            }
                        },
                        {
                            data: 'residual_likelihood',
                            className: 'text-center align-middle',
                            render: function(d, type) {
                                if (typeof VrmRiskUi === 'undefined') {
                                    return d != null ? String(d) : '';
                                }
                                var info = VrmRiskUi.levelInfo(d);
                                if (type === 'sort') return info ? info.num : 0;
                                return VrmRiskUi.levelCell(d);
                            }
                        }
                    );
                }
                cols.push(
                    {
                        data: 'residual_risk',
                        className: 'text-center align-middle',
                        render: function(d, type) {
                            if (type === 'sort') return parseFloat(d) || 0;
                            if (typeof VrmRiskUi === 'undefined') {
                                return d != null ? String(d) : '';
                            }
                            return VrmRiskUi.riskBadgeNorm10(d);
                        }
                    }
                );
                if (!window.VRM_VRT_HIDE_ACTIONS) {
                    cols.push({
                        data: null,
                        orderable: false,
                        searchable: false,
                        className: 'text-center',
                        render: function(data, type, row) {
                            var html = '<div class="d-flex flex-column justify-content-center align-items-center gap-2">' +
                                '<button class="btn btn-sm btn-primary edit-template" data-id="' + row.id + '">' + $('<div/>').text(VRT_I18N.edit || 'Edit').html() + '</button>';
                            if (!window.VRM_VRT_HIDE_DELETE) {
                                html += '<button class="btn btn-sm btn-danger delete-template" data-id="' + row.id + '">' + $('<div/>').text(VRT_I18N.delete || 'Delete').html() + '</button>';
                            }
                            html += '</div>';
                            return html;
                        }
                    });
                }
                return cols;
            })(),
            responsive: false,
            pageLength: 25
        });
        window.vrmTemplatesTable = templatesTable;
        loadCategoryCounts();
        return templatesTable;
    }
    window.vrmInitVendorRiskTemplatesTable = vrmInitVendorRiskTemplatesTable;

    function vrmAdjustVendorRiskTemplatesTable() {
        var dt = window.vrmTemplatesTable;
        if (dt && $.fn.dataTable.isDataTable('#vendor_risk_templates')) {
            dt.columns.adjust();
            if (dt.table) {
                dt.draw(false);
            }
        }
    }
    window.vrmAdjustVendorRiskTemplatesTable = vrmAdjustVendorRiskTemplatesTable;

    function vrmScheduleVendorRiskTemplatesTableInit() {
        var $pane = $('#vendor_risk_templates').closest('.tab-pane');
        if ($pane.length && !$pane.hasClass('active')) {
            var paneId = $pane.attr('id') || '';
            if (paneId) {
                $('a[data-bs-target="#' + paneId + '"]').one('shown.bs.tab', function() {
                    vrmInitVendorRiskTemplatesTable();
                    vrmAdjustVendorRiskTemplatesTable();
                });
            }
            return;
        }
        vrmInitVendorRiskTemplatesTable();
        vrmAdjustVendorRiskTemplatesTable();
    }

    vrmScheduleVendorRiskTemplatesTableInit();

    // Add template button
    $('.add_vendor_template').click(function() {
        $('#template_id').val('');
        $('#vendor-template-form')[0].reset();
        $('#template_residual_impact').val('');
        $('#template_residual_likelihood').val('');
        $('#vendor-template-dialog .modal-title').text(VRT_I18N.addTitle || '');
        $('#vendor-template-dialog').modal('show');
    });

    // Edit template button
    $(document).on('click', '.edit-template', function(e) {
        e.preventDefault();
        var templateId = $(this).data('id');
        $.ajax({
            url: '../vrm/api/vendor_risk_templates_api.php',
            type: 'POST',
            data: { action: 'get', id: templateId },
            success: function(response) {
                var data = JSON.parse(response);
                if (data.success) {
                    $('#template_id').val(data.template.id);
                    $('#template_title').val(data.template.title);
                    $('#template_category').val(data.template.category);
                    $('#template_description').val(data.template.description);
                    $('#template_impact').val(data.template.default_impact);
                    $('#template_likelihood').val(data.template.default_likelihood);
                    $('#template_residual_impact').val(data.template.residual_impact || '');
                    $('#template_residual_likelihood').val(data.template.residual_likelihood || '');
                    $('#template_current_control_measure').val(data.template.current_control_measure || '');
                    $('#template_additional_control_measure').val(data.template.additional_control_measure || '');
                    $('#template_implementation_time').val(data.template.implementation_time || '');
                    $('#template_active').prop('checked', data.template.is_active);
                    $('#vendor-template-dialog .modal-title').text(VRT_I18N.editTitle || '');
                    $('#vendor-template-dialog').modal('show');
                }
            }
        });
    });

    // Delete template button
    if (!window.VRM_VRT_HIDE_DELETE) {
    $(document).on('click', '.delete-template', function() {
        var templateId = $(this).data('id');
        confirm(VRT_I18N.confirmDelete || '', function() {
            $.ajax({
                url: '../vrm/api/vendor_risk_templates_api.php',
                type: 'POST',
                dataType: 'json',
                data: vrmPostData({ action: 'delete', id: templateId }),
                success: function(data) {
                    if (data.success) {
                        if (window.vrmTemplatesTable) {
                            window.vrmTemplatesTable.ajax.reload();
                        }
                        loadCategoryCounts();
                        alert(VRT_I18N.templateDeleted || '');
                    } else {
                        alert('Error: ' + (data.message || (VRT_I18N.deleteFailed || '')));
                    }
                },
                error: function(xhr) {
                    var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : (VRT_I18N.requestFailed || '');
                    alert('Error: ' + msg);
                }
            });
        });
    });
    }

    // Save template
    $('#save-template').click(function() {
        var templateId = $('#template_id').val();
        var payload = $('#vendor-template-form').serializeArray();
        var dataObj = {};
        $.each(payload, function(_, field) {
            dataObj[field.name] = field.value;
        });
        dataObj.action = templateId ? 'update' : 'create';
        if ($('#template_active').is(':checked')) {
            dataObj.is_active = 'on';
        } else {
            delete dataObj.is_active;
        }

        $.ajax({
            url: '../vrm/api/vendor_risk_templates_api.php',
            type: 'POST',
            dataType: 'json',
            data: vrmPostData(dataObj),
            success: function(data) {
                if (data && data.success) {
                    $('#vendor-template-dialog').modal('hide');
                    if (window.vrmTemplatesTable) {
                        window.vrmTemplatesTable.ajax.reload();
                    }
                    loadCategoryCounts();
                    alert(VRT_I18N.templateSaved || '');
                } else {
                    alert('Error: ' + ((data && data.message) ? data.message : (VRT_I18N.saveRequestFailed || '')));
                }
            },
            error: function(xhr, textStatus) {
                var msg = (xhr.responseJSON && xhr.responseJSON.message)
                    ? xhr.responseJSON.message
                    : (textStatus === 'parsererror'
                        ? (VRT_I18N.invalidServerResponse || VRT_I18N.saveRequestFailed || '')
                        : (VRT_I18N.saveRequestFailed || ''));
                if (!msg && xhr.responseText) {
                    msg = String(xhr.responseText).replace(/<[^>]+>/g, ' ').trim().slice(0, 120);
                }
                alert('Error: ' + msg);
            }
        });
    });

    function loadCategoryCounts() {
        $.ajax({
            url: '../vrm/api/vendor_risk_templates_api.php',
            type: 'POST',
            data: { action: 'category_counts' },
            success: function(response) {
                var data = JSON.parse(response);
                if (data.success) {
                    $.each(data.counts, function(category, count) {
                        var suffix = VRT_I18N.templatesCountSuffix || 'templates';
                        $('#' + category.toLowerCase() + '-count').text(count + ' ' + suffix);
                    });
                }
            }
        });
    }
});
</script>
