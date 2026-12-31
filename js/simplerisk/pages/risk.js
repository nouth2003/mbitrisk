var current_tab_close_object;

// Variable to be used to prevent the form from being submitted multiple times
// NOTE: Do not name this `loading` because common.js defines a global `loading` object.
var isSubmitting = false;

function close_current_tab(index)
{
    $('#tab-container'+index+'').remove();
    current_tab_close_object.parent().remove();
    $('.tab-show').first().addClass('selected');
    $('.tab-data').first().show();
}

function getRiskIdFromTab(tabContainer) {
    var risk_id = $('.risk-id', tabContainer).html();
    if (!risk_id) {
        risk_id = $('.risk_id', tabContainer).val();
    }
    if (!risk_id) {
        risk_id = $('[data-risk-display-id]', tabContainer).first().data('risk-display-id');
    }
    if (!risk_id) {
        // Fallback for single-risk pages (e.g. management/view.php?id=... or ?code=DEV-1719)
        try {
            var params = new URLSearchParams(window.location.search);
            risk_id = params.get('id');
            if (!risk_id && params.get('code')) {
                risk_id = $('#risk-view-display-id').val();
            }
        } catch (e) {
            risk_id = null;
        }
    }
    if (risk_id && typeof risk_id === 'string') {
        risk_id = $.trim(risk_id);
    }
    return risk_id;
}

// Read-only mode: when the risk was opened from a view-only report
// (e.g. my_risks_open_by_team.php), keep the panes read-only by passing
// view_only=1 to every pane-loading AJAX request.
function riskViewOnlyQuery() {
    if (typeof window.__srRiskViewOnly !== 'undefined') {
        return window.__srRiskViewOnly ? '&view_only=1' : '';
    }
    var marker = $('#risk-view-only').first();
    if (marker.length && marker.val() === '1') {
        return '&view_only=1';
    }
    try {
        var params = new URLSearchParams(window.location.search);
        if (params.get('view_only') === '1') {
            return '&view_only=1';
        }
    } catch (e) {}
    return '';
}

function resolveRiskViewTabPane(tabContainer, rsTabIndex) {
    var paneId = '#details';
    switch (rsTabIndex) {
        case 1:
            paneId = '#mitigation';
            break;
        case 2:
            paneId = '#review';
            break;
        case 3:
            paneId = '#target_risk';
            break;
        default:
            break;
    }
    var $pane = tabContainer && tabContainer.length ? tabContainer.find(paneId).first() : $();
    if (!$pane.length) {
        $pane = $(paneId).first();
    }
    return $pane;
}

function blockRiskViewContentLoad(tabContainer, message) {
    var $content = $('.content-container').first();
    if (tabContainer && tabContainer.length) {
        var $scoped = tabContainer.find('.content-container').first();
        if ($scoped.length) {
            $content = $scoped;
        }
    }
    if ($content.length && typeof $content.block === 'function') {
        $content.block({
            message: message || 'Loading…',
            css: { border: '1px solid black', background: '#ffffff' },
            baseZ: 10001
        });
    }
}

function unblockRiskViewContentLoad(tabContainer) {
    var $content = $('.content-container').first();
    if (tabContainer && tabContainer.length) {
        var $scoped = tabContainer.find('.content-container').first();
        if ($scoped.length) {
            $content = $scoped;
        }
    }
    if ($content.length && typeof $content.unblock === 'function') {
        $content.unblock();
    }
}

function loadRiskViewAuditTrailIfNeeded($pane) {
    if (!$pane || !$pane.length) {
        return;
    }
    var $target = $pane.find('.audit-trail-lazy-load[data-loaded="0"]').first();
    if (!$target.length) {
        return;
    }
    var riskId = $target.data('risk-id');
    if (!riskId) {
        riskId = getRiskIdFromTab($pane.closest('.tab-data'));
    }
    if (!riskId) {
        return;
    }
    $target.attr('data-loaded', '1');
    $.ajax({
        type: 'GET',
        url: BASE_URL + '/api/management/risk/audittrail?id=' + encodeURIComponent(riskId),
        success: function (res) {
            if (res && res.data) {
                $target.html(res.data);
            } else {
                $target.attr('data-loaded', '0');
            }
        },
        error: function () {
            $target.attr('data-loaded', '0');
        }
    });
}

function loadRiskViewScoreOvertimeIfNeeded($pane) {
    if (!$pane || !$pane.length) {
        return;
    }
    var $target = $pane.find('.score-overtime-lazy-load[data-loaded="0"]').first();
    if (!$target.length) {
        return;
    }
    var riskId = getRiskIdFromTab($pane.closest('.tab-data'));
    if (!riskId) {
        return;
    }
    $target.attr('data-loaded', '1');
    $.ajax({
        type: 'GET',
        url: BASE_URL + '/api/management/risk/scoreovertime?id=' + encodeURIComponent(riskId),
        success: function (res) {
            if (res && res.data) {
                $target.html(res.data);
                $target.find('.show-score-overtime').trigger('click');
            } else {
                $target.attr('data-loaded', '0');
            }
        },
        error: function () {
            $target.attr('data-loaded', '0');
        }
    });
}

function riskViewPaneNameFromIndex(rsTabIndex) {
    switch (rsTabIndex) {
        case 1:
            return 'mitigation';
        case 2:
            return 'review';
        case 3:
            return 'target_risk';
        default:
            return 'details';
    }
}

function normalizeRiskViewTabPayload(data) {
    if (!data) {
        return { html: '', partial: false };
    }
    var payload = data.data !== undefined ? data.data : data;
    if (payload && typeof payload === 'object' && payload.partial && payload.pane && payload.html) {
        return payload;
    }
    if (payload && typeof payload === 'object' && payload.html !== undefined) {
        return { html: payload.html, partial: false };
    }
    return { html: payload, partial: false };
}

function setRiskViewPaneHtml(tabContainer, paneId, html) {
    var $content = $('.content-container').first();
    if (tabContainer && tabContainer.length) {
        var $scoped = tabContainer.find('.content-container').first();
        if ($scoped.length) {
            $content = $scoped;
        }
    }
    var $pane = $content.find('#' + paneId).first();
    if (!$pane.length) {
        $pane = $('#' + paneId).first();
    }
    if ($pane.length) {
        $pane.replaceWith(html);
    }
}

function applyRiskViewTabResponse(tabContainer, data, rsTabIndex) {
    var payload = normalizeRiskViewTabPayload(data);
    if (payload.partial) {
        setRiskViewPaneHtml(tabContainer, payload.pane, payload.html);
    } else {
        var $content = $('.content-container').first();
        if (tabContainer && tabContainer.length) {
            var $scoped = tabContainer.find('.content-container').first();
            if ($scoped.length) {
                $content = $scoped;
            }
        }
        if ($content.length) {
            $content.html(payload.html);
        }
    }
    if (typeof unblockRiskViewContentLoad === 'function') {
        unblockRiskViewContentLoad(tabContainer);
    }
    if (payload.partial && typeof window.ceHydrationRun === 'function') {
        var $hydratePane = $('#' + payload.pane).first();
        window.ceHydrationRun($hydratePane.length ? $hydratePane : tabContainer);
    }
    setTimeout(function () {
        callbackAfterRefreshTab(tabContainer, rsTabIndex);
    }, 0);
}

function bootstrapRiskViewDeepLinkedPane() {
    var deepTab = '';
    if (typeof window.srResolveTabHash === 'function') {
        deepTab = window.srResolveTabHash();
    } else {
        deepTab = (window.location.hash || '').replace(/^#/, '');
    }
    if (deepTab !== 'mitigation' && deepTab !== 'target_risk' && deepTab !== 'review') {
        return;
    }
    var $pane = $('#' + deepTab);
    if (!$pane.find('.risk-pane-lazy-load[data-loaded="0"]').length) {
        if (deepTab === 'target_risk' && typeof window.bootTargetRiskTab === 'function') {
            window.bootTargetRiskTab($pane);
        }
        return;
    }
    var tabContainer = $('.tab-data').not('.hide').first();
    if (!tabContainer.length) {
        tabContainer = $('.content-container').closest('.tab-data').not('.hide').first();
    }
    loadRiskViewPaneIfNeeded($pane, tabContainer).done(function ($loadedPane) {
        var $active = $loadedPane && $loadedPane.length ? $loadedPane : $pane;
        if (deepTab === 'target_risk' && typeof window.bootTargetRiskTab === 'function') {
            window.bootTargetRiskTab($active);
        }
    });
}

function loadRiskViewPaneIfNeeded($pane, tabContainer) {
    if (!$pane || !$pane.length) {
        return $.Deferred().resolve().promise();
    }
    var $lazy = $pane.find('.risk-pane-lazy-load[data-loaded="0"]').first();
    if (!$lazy.length) {
        return $.Deferred().resolve($pane).promise();
    }
    var paneName = $lazy.data('pane');
    var riskId = $lazy.data('risk-id');
    if (!riskId) {
        riskId = getRiskIdFromTab(tabContainer || $pane.closest('.tab-data'));
    }
    if (!riskId || !paneName) {
        return $.Deferred().resolve($pane).promise();
    }

    $lazy.attr('data-loaded', '1');
    var rsTabIndex = 0;
    if (paneName === 'mitigation') {
        rsTabIndex = 1;
    } else if (paneName === 'review') {
        rsTabIndex = 2;
    } else if (paneName === 'target_risk') {
        rsTabIndex = 3;
    }

    return $.ajax({
        type: 'GET',
        url: BASE_URL + '/api/management/risk/editdetails?id=' + encodeURIComponent(riskId) + '&pane=' + encodeURIComponent(paneName) + riskViewOnlyQuery(),
    }).then(function (res) {
        applyRiskViewTabResponse(tabContainer || $pane.closest('.tab-data'), res, rsTabIndex);
        var $loaded = $('#' + paneName).first();
        return $loaded.length ? $loaded : $pane;
    }, function () {
        $lazy.attr('data-loaded', '0');
        $lazy.find('.text-muted').text('Unable to load tab.');
        return $pane;
    });
}

function applyScoreWrapperHtml(tabContainer, payload) {
    if (!payload) {
        return;
    }
    if (payload.score_wrapper_html !== undefined) {
        $('.score--wrapper', tabContainer).html(payload.score_wrapper_html);
    }
    if (payload.score_explain_html === undefined) {
        return;
    }
    var $root = (tabContainer && tabContainer.length) ? tabContainer : $(document);
    var $row = $root.find('.view-score-explain-row').first();
    if (!$row.length) {
        $row = $('.view-score-explain-row').first();
    }
    if (payload.score_explain_html) {
        if ($row.length) {
            $row.replaceWith(payload.score_explain_html);
        } else {
            var $scoreRow = $('.score--wrapper', $root).closest('.row.pt-2');
            if (!$scoreRow.length) {
                $scoreRow = $('.score--wrapper').closest('.row');
            }
            if ($scoreRow.length) {
                $scoreRow.after(payload.score_explain_html);
            }
        }
    } else if ($row.length) {
        $row.remove();
    }
}

/**
 * Bind current mitigation owner select to stored value (parity with target tab owner dropdown).
 *
 * @param {string|number|undefined} selectedOwner
 */
function renderCurrentMitigationOwnerDropdown(selectedOwner) {
    var $el = $('#current_mitigation_owner');
    if (!$el.length) {
        return;
    }
    var owner = selectedOwner;
    if (owner === undefined || owner === null || owner === '') {
        owner = $el.data('selected-owner');
        if (owner === undefined || owner === null || owner === '') {
            owner = $el.attr('data-selected-owner');
        }
    }
    if (owner !== undefined && owner !== null && owner !== '') {
        $el.val(String(owner));
    }
    $el.trigger('change');
}

/**
 * Bind current mitigation team select to stored value (parity with target tab team dropdown).
 *
 * @param {string|number|undefined} selectedTeam
 */
function renderCurrentMitigationTeamDropdown(selectedTeam) {
    var $el = $('#current_mitigation_team');
    if (!$el.length) {
        return;
    }
    var team = selectedTeam;
    if (team === undefined || team === null || team === '') {
        team = $el.data('selected-team');
        if (team === undefined || team === null || team === '') {
            team = $el.attr('data-selected-team');
        }
    }
    if (team !== undefined && team !== null && team !== '') {
        $el.val(String(team));
    }
    $el.trigger('change');
}

/**
 * Bind target mitigation team select to stored value (parity with current mitigation team).
 *
 * @param {string|number|undefined} selectedTeam
 */
function renderTargetMitigationTeamDropdown(selectedTeam) {
    var $el = $('#target_mitigation_team');
    if (!$el.length) {
        return;
    }
    var team = selectedTeam;
    if (team === undefined || team === null || team === '') {
        team = $el.data('selected-team');
        if (team === undefined || team === null || team === '') {
            team = $el.attr('data-selected-team');
        }
    }
    if (team !== undefined && team !== null && team !== '') {
        $el.val(String(team));
    }
    $el.trigger('change');
}

/**
 * Hydrate current mitigation owner/team fields before multiselect widgets initialize.
 *
 * @param {jQuery|HTMLElement|Document} tabContainer
 */
function initMitigationOwnershipFields(tabContainer) {
    var $scope = tabContainer ? $(tabContainer) : $(document);
    $scope.find('#current_mitigation_owner').each(function () {
        renderCurrentMitigationOwnerDropdown();
    });
    $scope.find('#current_mitigation_team').each(function () {
        renderCurrentMitigationTeamDropdown();
    });
    $scope.find('#target_mitigation_team').each(function () {
        renderTargetMitigationTeamDropdown();
    });
}

/**
 * Initialize Treatment tab sub-tabs (Target / Controls) after the parent pane is visible.
 *
 * @param {jQuery|HTMLElement|Document} tabContainer
 * @returns {JQuery.Promise|undefined}
 */
function initTargetRiskTreatmentUi(tabContainer) {
    var $pane = tabContainer && $(tabContainer).length
        ? $(tabContainer).find('#target_risk').first()
        : $();
    if (!$pane.length && tabContainer && $(tabContainer).is('#target_risk')) {
        $pane = $(tabContainer);
    }
    if (!$pane.length) {
        $pane = $('#target_risk');
    }
    if (!$pane.length) {
        return;
    }

    var inflightKey = 'target-risk-ui-init';
    if ($pane.data(inflightKey)) {
        return $pane.data(inflightKey);
    }

    var chain = $.Deferred().resolve().promise();
    if (typeof window.targetRiskPaneIsEditMode === 'function' && window.targetRiskPaneIsEditMode($pane)) {
        chain = $.Deferred().resolve().promise();
    } else if (typeof window.ceHydrateInactiveTab === 'function') {
        var hydrateResult = window.ceHydrateInactiveTab($pane);
        if (hydrateResult && typeof hydrateResult.always === 'function') {
            chain = hydrateResult;
        }
    }

    var promise = chain.always(function () {
        if (window.treatmentStrategyUi && typeof window.treatmentStrategyUi.refreshTargetRiskStrategyUi === 'function') {
            window.treatmentStrategyUi.refreshTargetRiskStrategyUi($pane);
        } else if (window.treatmentStrategyUi && typeof window.treatmentStrategyUi.initTreatmentSubtabs === 'function') {
            window.treatmentStrategyUi.initTreatmentSubtabs($pane);
        }

        if (typeof window.initMitigationControlSelects === 'function') {
            window.initMitigationControlSelects($pane);
        }

        if (typeof window.ceProposalEnsureModalOnBody === 'function') {
            window.ceProposalEnsureModalOnBody();
        }
    }).always(function () {
        $pane.removeData(inflightKey);
    });

    $pane.data(inflightKey, promise);
    return promise;
}
window.initTargetRiskTreatmentUi = initTargetRiskTreatmentUi;

/**
 * Tab pane scope for lifecycle field lookup (wider than form — CE meta can sit adjacent to form).
 *
 * @param {jQuery} tabContainer
 * @param {string} paneId
 * @param {jQuery} [$form]
 */
function riskTabPaneScope(tabContainer, paneId, $form) {
    if (tabContainer && tabContainer.length) {
        var $pane = tabContainer.find('#' + paneId);
        if ($pane.length) {
            return $pane;
        }
    }
    var $global = $('#' + paneId);
    if ($global.length) {
        return $global;
    }
    if ($form && $form.length) {
        return $form;
    }
    return $(document);
}

/**
 * Always include lifecycle team select in FormData (single-select; name without []).
 *
 * @param {FormData} form
 * @param {jQuery} fieldScope
 * @param {string} teamKey
 * @param {string} [teamElementId]
 */
function forceLifecycleTeamToFormData(form, fieldScope, teamKey, teamElementId) {
    teamElementId = teamElementId || teamKey;
    var $teamEls = fieldScope.find('[name="' + teamKey + '"]');
    if (!$teamEls.length) {
        $teamEls = fieldScope.find('#' + teamElementId);
    }
    if (!$teamEls.length) {
        var el = document.getElementById(teamElementId);
        if (el) {
            $teamEls = $(el);
        }
    }
    var teamVal = '';
    if ($teamEls.length) {
        $teamEls.each(function () {
            var candidate = $(this).val();
            if (candidate !== null && candidate !== undefined && candidate !== '') {
                teamVal = String(candidate);
                return false;
            }
        });
        if (teamVal === '') {
            var $teamFirst = $teamEls.first();
            var stored = $teamFirst.data('selected-team');
            if (stored === undefined || stored === null || stored === '') {
                stored = $teamFirst.attr('data-selected-team');
            }
            if (stored !== undefined && stored !== null && stored !== '') {
                teamVal = String(stored);
            }
        }
    }
    form.delete(teamKey);
    form.delete(teamKey + '[]');
    form.set(teamKey, teamVal);
}

function resolveMitigationForm(tabContainer, $trigger) {
    var $form = $();
    if ($trigger && $trigger.length) {
        $form = $trigger.closest('form[name=mitigation]');
    }
    if (!$form.length && tabContainer && tabContainer.length) {
        $form = tabContainer.find('#mitigation form[name=mitigation]').first();
        if (!$form.length) {
            $form = tabContainer.find('form[name=mitigation]').first();
        }
    }
    if (!$form.length) {
        $form = $('#mitigation form[name=mitigation]').first();
    }
    return $form;
}

function mitigationFieldScope($form, tabContainer) {
    return riskTabPaneScope(tabContainer, 'mitigation', $form);
}

function addRisk($this){
    var tabContainer = $this.closest('.tab-data');

    // Check the sum of files the user wants to upload and
    // stop if it's over the max_upload_size
    if (!validFileUploadSize(tabContainer)) {
    	return false;
    }

    var getForm = $this.closest("form");
    var index = tabContainer.index();
    var form = new FormData($(getForm)[0]);
    $.each($("input[type=file]", tabContainer), function(i, obj) {
        $.each(obj.files, function(j, file){
            form.append('file['+j+']', file);
        })
    });
    
    // Check valiation and stop if failed
    if(!checkAndSetValidation(tabContainer)) {
        return false;
    }
    $.blockUI({message:'<i class="fa fa-spinner fa-spin" style="font-size:24px"></i>', baseZ:'10001'});
    $.ajax({
        type: "POST",
        url: BASE_URL + "/management/index.php",
        data: form,
        async: true,
        cache: false,
        contentType: false,
        processData: false,
        success: function(data){
            if(data.status_message){
                showAlertsFromArray(data.status_message);
            }

            // Check if data.data exists and has required properties
            if (!data.data || !data.data.risk_id) {
                console.error('Invalid response structure:', data);
                showAlertsFromArray(['Error: Invalid response from server']);
                return;
            }

            var risk_id = data.data.risk_id;
            var associate_test = data.data.associate_test || 0;
            if(associate_test == 1) {
                $("#modal-new-risk").modal("hide");
                $("#associate_new_risk_id").val(risk_id);
                $('form#edit-test').submit();
                return;
            }

            window.onbeforeunload = null;
            var rc = data.data.risk_code || '';
            window.location.href = rc ? (BASE_URL + '/management/view.php?code=' + rc) : (BASE_URL + '/management/view.php?id=' + risk_id);

            $this.prop('disabled', true);
        },
        complete: function(){
            $.unblockUI();
        }
    })
    .fail(function(xhr, textStatus){
        if(!retryCSRF(xhr, this))
        {
            if(xhr.responseJSON && xhr.responseJSON.status_message){
                showAlertsFromArray(xhr.responseJSON.status_message);
            }
        }
        $this.removeAttr('disabled');
    });
  }
  
  /**
  * Process after ajax call
  * 
  * @param tabContainer
  * @param RSTabIndex(Risk Tab Index): 0: Details, 1: Mitigation, 2: Review
  */
  function callbackAfterRefreshTab(tabContainer, RSTabIndex){

        var $activePane = resolveRiskViewTabPane(tabContainer, RSTabIndex);
        var $widgetScope = $activePane.length ? $activePane : tabContainer;

        $('.collapsible', tabContainer).hide();
        switch(RSTabIndex) {
              default:
              case 0:
                var tabId = '#tab_details'
                break;
              case 1:
                var tabId = '#tab_mitigation'
                break;
              case 3:
                var tabId = '#tab_target_risk'
                break;
              case 2:
                var tabId = '#tab_review'
                break;
        }
        var seletedTabEl = document.querySelector(tabId);
        if (RSTabIndex === 3) {
            var $targetPane = tabContainer.find('#target_risk');
            if (!$targetPane.length) {
                $targetPane = $('#target_risk');
            }
            var inEditMode = typeof window.targetRiskPaneIsEditMode === 'function'
                && window.targetRiskPaneIsEditMode($targetPane);
            if (inEditMode) {
                if (typeof window.initTargetRiskTreatmentUi === 'function') {
                    setTimeout(function () {
                        window.initTargetRiskTreatmentUi(tabContainer);
                    }, 0);
                }
            } else if (typeof window.bootTargetRiskTab === 'function') {
                window.bootTargetRiskTab($targetPane);
            }
        } else if (seletedTabEl && typeof bootstrap !== 'undefined' && bootstrap.Tab) {
            bootstrap.Tab.getOrCreateInstance(seletedTabEl).show();
        }

        // if datepicker element exists, build datepicker.
        if($( ".datepicker" , $widgetScope).length){
            $( ".datepicker" , $widgetScope).initAsDatePicker();
        }

        if (RSTabIndex === 3 && typeof window.ceProposalEnsureModalOnBody === 'function') {
            window.ceProposalEnsureModalOnBody();
        }
        var tabIndex = tabContainer.index();
        var riskID = getRiskIdFromTab(tabContainer);
        var subject = $('input[name="subject"]', $widgetScope).val();
        if (!subject) {
            subject = $('input[name="subject"]', tabContainer).val();
        }
        $('.tab-append .tab').eq(tabIndex).find("span").html('<b>ID:'+riskID+' </b>'+subject);
        
        // if file upload button exists, set the unique ID
        if($(".hidden-file-upload.active", $widgetScope).length){
            $(".hidden-file-upload.active", $widgetScope).attr('id', 'file-upload' + tabIndex);
            $("[for=file-upload]", $widgetScope).attr('for', 'file-upload' + tabIndex);
        }

        setupAssetsAssetGroupsWidget($('select.assets-asset-groups-select', $widgetScope), riskID);
        setupAssetsAssetGroupsViewWidget($('select.assets-asset-groups-select-disabled', $widgetScope));

        /**
        * Set Risk Scoring Method dropdown and show/hide the sub views
        */
        handleSelection($("[name=scoring_method]", $widgetScope).val(), tabContainer);
        
        if (typeof initMitigationOwnershipFields === 'function') {
            initMitigationOwnershipFields($widgetScope);
        }

        /**
        * Build multiselect box (legacy selects only — not mitigation/target CE pickers)
        */
        $widgetScope.find('select.multiselect[multiple]').filter(function () {
            var $select = $(this);
            if ($select.hasClass('mitigation_controls') || $select.hasClass('target_controls')) {
                return false;
            }
            return !$select.parent().hasClass('multiselect-native-select');
        }).multiselect({
            enableFiltering: true,
            buttonWidth: '100%',
            enableCaseInsensitiveFiltering: true
        });

        // init tinyMCE WYSIWYG editor — scope teardown to this pane only (global remove is slow).
        if (typeof tinymce !== 'undefined') {
            $widgetScope.find('textarea').each(function () {
                var editorId = this.id;
                if (editorId && tinymce.get(editorId)) {
                    tinymce.remove('#' + editorId);
                }
            });
        }

        // If there're template tabs we have to separately initialize the WYSIWYG editors
        if ($widgetScope.find('#template_group_id').length > 0) {
            // Since tinymce stores the editor instances indexed by the textarea's id we have to make sure it's unique(which it is NOT by default)
            // so we're appending the template's id to the textarea's ID to make it unique 
    
            $widgetScope.find("[name='assessment']").each(function() {
                let template_group_id = $(this).closest('form').find('#template_group_id').val();
                $(this).attr('id', 'assessment_' + template_group_id);
                init_minimun_editor("#assessment_" + template_group_id);
            });
    
            $widgetScope.find("[name='notes']").each(function() {
                let template_group_id = $(this).closest('form').find('#template_group_id').val();
                $(this).attr('id', 'notes_' + template_group_id);
                init_minimun_editor("#notes_" + template_group_id);
            });

            $widgetScope.find("[name='current_solution']").each(function() {
                let template_group_id = $(this).closest('form').find('#template_group_id').val();
                $(this).attr('id', 'current_solution_' + template_group_id);
                var csOpts = $(this).closest('.mitigation-tab-solution').length ? {
                    height: 80,
                    autoresize: true,
                    content_style: 'body { background-color: #f8f9fa; color: #212529; }'
                } : {};
                init_minimun_editor("#current_solution_" + template_group_id, csOpts);
            });

            $widgetScope.find("[name='security_requirements']").each(function() {
                let template_group_id = $(this).closest('form').find('#template_group_id').val();
                $(this).attr('id', 'security_requirements_' + template_group_id);
                init_minimun_editor("#security_requirements_" + template_group_id);
            });

            $widgetScope.find("[name='security_recommendations']").each(function() {
                let template_group_id = $(this).closest('form').find('#template_group_id').val();
                $(this).attr('id', 'security_recommendations_' + template_group_id);
                init_minimun_editor("#security_recommendations_" + template_group_id);
            });

            $widgetScope.find("[name='comments']").each(function() {
                let template_group_id = $(this).closest('form').find('#template_group_id').val();
                $(this).attr('id', 'comments_' + template_group_id);
                init_minimun_editor("#comments_" + template_group_id);
            });
        } else {
            // init tinyMCE WYSIWYG editor
            if ($widgetScope.find('#assessment').length) {
                init_minimun_editor('#assessment');
            }
            if ($widgetScope.find('#notes').length) {
                init_minimun_editor('#notes');
            }
            if ($widgetScope.find('#current_solution').length) {
                if ($widgetScope.find('#current_solution').closest('.mitigation-tab-solution').length) {
                    init_minimun_editor('#current_solution', {
                        height: 80,
                        autoresize: true,
                        content_style: 'body { background-color: #f8f9fa; color: #212529; }'
                    });
                } else {
                    init_minimun_editor('#current_solution');
                }
            }
            if ($widgetScope.find('#security_requirements').length) {
                init_minimun_editor('#security_requirements');
            }
            if ($widgetScope.find('#security_recommendations').length) {
                init_minimun_editor('#security_recommendations');
            }
            // Review comments textarea only — never #comments (Comments tab pane div).
            if ($widgetScope.find('textarea#review_comments').length) {
                init_minimun_editor('#review_comments');
            } else if ($widgetScope.find('textarea#comments').length) {
                init_minimun_editor('#comments');
            }
        }

        if (typeof window.ceHydrationRun === 'function') {
            window.ceHydrationRun($activePane.length ? $activePane : tabContainer);
        }
        if (typeof window.initMitigationControlSelects === 'function') {
            window.initMitigationControlSelects($activePane.length ? $activePane : tabContainer);
        }
    }
    
    
    function setupAssetsAssetGroupsWidget(select_tag, risk_id) {

        // Giving a default value here because IE can't handle
        // function parameter default values...
        risk_id = risk_id || 0;
        
        if (!select_tag.length)
            return;

        var select = select_tag.selectize({
            sortField: 'text',
            plugins: ['optgroup_columns', 'remove_button', 'restore_on_backspace'],
            delimiter: ',',
            create: function (input){
                return { id:'new_asset_' + input, name:input };
            },
            persist: false,
            valueField: 'id',
            labelField: 'name',
            searchField: 'name',
            sortField: 'name',
            optgroups: [
                {class: 'asset', name: 'Standard Assets'},
                {class: 'group', name: 'Asset Groups'}
            ],
            optgroupField: 'class',
            optgroupLabelField: 'name',
            optgroupValueField: 'class',
            preload: true,
            render: {
                item: function(item, escape) {
                    return '<div class="' + item.class + '">' + escape(item.name) + '</div>';
                }
            },
            onInitialize: function() {
                select_tag.parent().find('.selectize-control div').block({message:'<i class="fa fa-spinner fa-spin" style="font-size:24px"></i>'});
            },
            load: function(query, callback) {
                if (query.length) return callback();
                
                // Check if user is authenticated before making API call
                if (typeof csrfMagicToken === 'undefined') {
                    console.warn('User not authenticated, using fallback assets');
                    // Use fallback assets when not authenticated
                    var control = select[0].selectize;
                    var defaultAssets = [
                        {id: '1_asset', name: 'System', class: 'asset'},
                        {id: '2_asset', name: 'Network', class: 'asset'},
                        {id: '3_asset', name: 'Application', class: 'asset'}
                    ];
                    
                    defaultAssets.forEach(function(asset) {
                        control.registerOption(asset);
                    });
                    
                    console.log('Loaded fallback assets:', defaultAssets);
                    callback();
                    return;
                }
                
                $.ajax({
                    url: BASE_URL + '/api/asset-group/options',
                    type: 'GET',
                    dataType: 'json',
                    data: {id: risk_id, type: 'risk'},
                    error: function(xhr, status, error) {
                        console.warn('Failed to load assets from API:', status, error);
                        if (xhr.status === 401) {
                            console.warn('User not authenticated, using fallback assets');
                            // Use fallback assets when API fails
                            var control = select[0].selectize;
                            var defaultAssets = [
                                {id: '1_asset', name: 'System', class: 'asset'},
                                {id: '2_asset', name: 'Network', class: 'asset'},
                                {id: '3_asset', name: 'Application', class: 'asset'}
                            ];
                            
                            defaultAssets.forEach(function(asset) {
                                control.registerOption(asset);
                            });
                        }
                        callback();
                    },
                    success: function(res) {
                        if (res.status === 200 && res.data) {
                            var data = res.data;
                            var control = select[0].selectize;
                            var selected_ids = [];
                            // Have to do it this way, because addition with simple addOption() will
                            // bug out when we deselect an option(it wouldn't be added back to the
                            // list of selectable items)
                            len = data.length;
                            for (var i = 0; i < len; i++) {
                                var item = data[i];
                                item.id += '_' + item.class;
                                control.registerOption(item);
                                if (item.selected == '1') {
                                    selected_ids.push(item.id);
                                }
                            }
                            if (selected_ids.length)
                                control.setValue(selected_ids);
                        } else {
                            console.warn('Invalid response from asset API:', res);
                        }
                    },
                    complete: function() {
                        select_tag.parent().find('.selectize-control div').unblock({message:null});
                    }
                });
            }
        });        
    }
    
    // Fallback function to load assets when API is not available
    function loadAssetsFallback(select_tag, risk_id) {
        if (!select_tag.length) return;
        
        var select = select_tag.selectize({
            sortField: 'text',
            plugins: ['remove_button', 'restore_on_backspace'],
            delimiter: ',',
            create: function (input){
                return { id:'new_asset_' + input, name:input, class: 'asset' };
            },
            persist: false,
            valueField: 'id',
            labelField: 'name',
            searchField: 'name',
            sortField: 'name',
            optgroups: [
                {class: 'asset', name: 'Standard Assets'},
                {class: 'group', name: 'Asset Groups'}
            ],
            optgroupField: 'class',
            optgroupLabelField: 'name',
            optgroupValueField: 'class',
            preload: true,
            render: {
                item: function(item, escape) {
                    return '<div class="' + item.class + '">' + escape(item.name) + '</div>';
                }
            },
            onInitialize: function() {
                // Add default assets
                var control = select[0].selectize;
                var defaultAssets = [
                    {id: '1_asset', name: 'System', class: 'asset'},
                    {id: '2_asset', name: 'Network', class: 'asset'},
                    {id: '3_asset', name: 'Application', class: 'asset'}
                ];
                
                defaultAssets.forEach(function(asset) {
                    control.registerOption(asset);
                });
                
                console.log('Loaded fallback assets:', defaultAssets);
            }
        });
    }
    
    
    function setupAssetsAssetGroupsViewWidget(select_tag) {
        
        if (!select_tag.length)
            return;
        
        var select = select_tag.selectize({
            sortField: 'text',
            disabled: true,
            render: {
                item: function(item, escape) {
                    return '<div class="' + item.class + '">' + escape(item.text) + '</div>';
                }
            }
        });
        
        select[0].selectize.disable();
        select_tag.parent().find('.selectize-control div').removeClass('disabled');
    }    
  	/*
  	  	Check the sum of files the user wants to upload
		Displays an error message if it's over and returns false.
  	 */
  	function validFileUploadSize(container) {
  		// If both variable defined
  		if (typeof max_upload_size != "undefined" && typeof fileTooBigMessage != "undefined" && max_upload_size && fileTooBigMessage) {
			var filesSize = 0;

			// Sum the files' sizes
			$.each($(".file-uploader input[type=file].hidden-file-upload", container), function(i, obj) {
				$.each(obj.files, function(j, file){
					filesSize += file.size;
				})
			});

			// If the sum of the files' size went over the max
			// display an error message and stop
			if (filesSize > max_upload_size) {
				toastr.error(fileTooBigMessage);
				return false;
			}
  		}
  		return true;
  	}

    function showHelp(divId) {
        $("#divHelp").html($("#"+divId).html());
    };
    function hideHelp() {
        $("#divHelp").html("");
    }

$(document).ready(function(){

    $('body').on('click', '.save-risk-form', function (){
        addRisk($(this));
    })


    /********* Start Subject ***********/
    $('body').on('click', '.edit-subject-btn', function (e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        $('.edit-subject', tabContainer).removeClass('d-none');
        $('.edit-subject', tabContainer).show();
        $('.static-subject', tabContainer).hide();
    });

    $('body').on('click', '.cancel-edit-subject', function (e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        $('.edit-subject', tabContainer).hide();
        $('.static-subject', tabContainer).show();
    });

    function updateSubject($this){
        var tabContainer = $this.parents('.tab-data');
        var risk_id = getRiskIdFromTab(tabContainer);
        
        var getForm = $this.parents('form', tabContainer);
        var form = new FormData($(getForm)[0]);

        $.each($("input[type=file]", tabContainer), function(i, obj) {
            $.each(obj.files,function(j, file){
                form.append('file['+j+']', file);
            })
        });
        $('.risk-session').block({
            message: 'Processing',
            css: { border: '1px solid black', background: '#ffffff' }
        });
        $.ajax({
            type: "POST",
            url: BASE_URL + "/api/management/risk/saveSubject?id=" + risk_id,
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            success: function(data){
                if($('.show-score').is(":visible")){
                    $('.overview-container', tabContainer).html(data.data);
                    $('.show-score').show();
                    $('.hide-score').hide();
                }else{
                    $('.overview-container', tabContainer).html(data.data);
                    $('.show-score').hide();
                    $('.hide-score').show();
                }
                if(data.status_message){                    
                    showAlertsFromArray(data.status_message);
                }
            }
        })
        .fail(function(xhr, textStatus){
            if(!retryCSRF(xhr, this))
            {
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        });
    }
    
    $('body').on('click', 'button[name=update_subject]', function(e){
        e.preventDefault();

        updateSubject($(this));
    });    
    /********* End Subject **********/
    
    $('body').on('click', ".add-comment-menu", function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        if (!tabContainer.length) {
            tabContainer = $(this).closest('.risk-details, .score-overview-container, .content-container, body');
        }
        var commentsTabEl = (tabContainer.find('#tab_comments')[0])
            || document.getElementById('tab_comments');
        if (commentsTabEl && typeof bootstrap !== 'undefined' && bootstrap.Tab) {
            bootstrap.Tab.getOrCreateInstance(commentsTabEl).show();
        } else {
            var $commentsContainer = $(".comment-form", tabContainer).parents('.accordion-collapse, .tab-pane');
            $commentsContainer.addClass('show active').slideDown('400');
        }
        setTimeout(function () {
            $(".comment-text", tabContainer).focus();
        }, 0);
    });
    
    $('body').on('click', '.show-score', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        $('.scoredetails', tabContainer).show();
        $('.hide-score', tabContainer).show();
        $('.show-score', tabContainer).hide();
        return false;
    })

    $('body').on('click', '.hide-score', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        $('.scoredetails', tabContainer).hide();
        $('.updatescore', tabContainer).hide();
        $('.hide-score', tabContainer).hide();
        $('.show-score', tabContainer).show();
        return false;
    })

    $('body').on('click', '.update-score', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        $(".scoredetails", tabContainer).hide();
        $(".updatescore", tabContainer).show();

    });

    $('body').on('click', '.cancel-update', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        if (!tabContainer.length) {
            tabContainer = $(this).closest('.score-overview-container, .score-container');
        }
        $(".scoredetails", tabContainer).show();
        $(".updatescore", tabContainer).hide();
    })

    /**** start details ****/
    $('body').on('click', '[name=edit_details], .edit-risk', function(e){
        e.preventDefault();
        var tabContainer = resolveRiskViewTabContainer($(this));
        var risk_id = getRiskIdFromTab(tabContainer);
        
        editDetailsRequest(risk_id, tabContainer);
    })
    
    function editDetailsRequest(risk_id, tabContainer){
        blockRiskViewContentLoad(tabContainer);
        $.ajax({
            type: "GET",
            url: BASE_URL + "/api/management/risk/editdetails?action=editdetail&id=" + risk_id + riskViewOnlyQuery(),
            success: function(data){
                applyRiskViewTabResponse(tabContainer, data, 0);
                
            },
            error: function(xhr,status,error){
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            },
            complete: function(){
                unblockRiskViewContentLoad(tabContainer);
            }
        })
    }
    
    
    $('body').on('click', '.cancel-edit-details', function(e){
        e.preventDefault();
        var tabContainer = resolveRiskViewTabContainer($(this));
        var risk_id = getRiskIdFromTab(tabContainer);
        
        cancelEditDetailsRequest(risk_id, tabContainer);
    })
    
    function cancelEditDetailsRequest(risk_id, tabContainer){
        blockRiskViewContentLoad(tabContainer);
        $.ajax({
            type: "GET",
            url: BASE_URL + "/api/management/risk/editdetails?id=" + risk_id + "&pane=details" + riskViewOnlyQuery(),
            success: function(data){
                applyRiskViewTabResponse(tabContainer, data, 0);
            },
            error: function(xhr,status,error){
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            },
            complete: function(){
                unblockRiskViewContentLoad(tabContainer);
            }
        })
    }
    
    function updateRisk($this){
        var tabContainer = $this.parents('.tab-data');

        // Check the sum of files the user wants to upload and
        // stop if it's over the max_upload_size
        if (!validFileUploadSize(tabContainer)) {
        	return false;
        }

        var risk_id = $('.risk-id', tabContainer).html();

        // Check valiation and stop if failed
        if(!checkAndSetValidation(tabContainer))
        {
            return false;
        }

        if (typeof tinymce !== 'undefined' && tinymce && typeof tinymce.triggerSave === 'function') {
            tinymce.triggerSave();
        }
        var getForm = $this.parents('form', tabContainer);
        var form = new FormData($(getForm)[0]);
        var scoring_method = $("[name=scoring_method]", tabContainer).val();

        $.each($("select.multiselect", getForm), function(i, obj) {
            if(!form.has(obj.name)) form.append(obj.name, $(obj).val());
        });

        $.each($("input[type=file]", tabContainer), function(i, obj) {
            $.each(obj.files,function(j, file){
                form.append('file['+j+']', file);
            })
        });
        $('.content-container').block({
            message: 'Processing',
            css: { border: '1px solid black', background: '#ffffff'},
            baseZ:'10001'
        });

        $.ajax({
            type: "POST",
            url: BASE_URL + "/api/management/risk/saveDetails?id=" + risk_id,
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            success: function(data){
                $('.content-container').unblock();
                // saveDetails returns the updated tab HTML and refreshed score box
                if (data && data.data && typeof data.data === 'object' && data.data.html !== undefined) {
                    $('.content-container', tabContainer).html(data.data.html);
                    applyScoreWrapperHtml(tabContainer, data.data);
                } else {
                    // Backwards compatibility
                    $('.content-container', tabContainer).html(data.data);
                }
                callbackAfterRefreshTab(tabContainer, 0);
                getScoreByAction(tabContainer, scoring_method);

                if(data.status_message){
                    showAlertsFromArray(data.status_message);
                }
            }
        })
        .fail(function(xhr, textStatus){
            $('.content-container').unblock();
            if(!retryCSRF(xhr, this))
            {
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        });
    }
    
    $('body').on('click', '.save-details', function(e){
        e.preventDefault();

        updateRisk($(this));
        
    });
    /*** end details tab ***/
    
    
    /**** start mitigation *****/
    $('body').on('click', '[name=edit_mitigation], .edit-mitigation', function(e){
        e.preventDefault();
        var tabContainer = resolveRiskViewTabContainer($(this));
        var risk_id = getRiskIdFromTab(tabContainer);
        blockRiskViewContentLoad(tabContainer);
        
        $.ajax({
            type: "GET",
            url: BASE_URL + "/api/management/risk/editdetails?action=editmitigation&id=" + risk_id + riskViewOnlyQuery(),
            success: function(data){
                applyRiskViewTabResponse(tabContainer, data, 1);
//                $('.tabs2', tabContainer).find('input, select, textarea').prop('disabled', false);

            },
            error: function(xhr,status,error){
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            },
            complete: function(){
                unblockRiskViewContentLoad(tabContainer);
            }
        })
    })
    
    $('body').on('click', '.cancel-edit-mitigation', function(e){
        e.preventDefault();
        var tabContainer = resolveRiskViewTabContainer($(this));
        var risk_id = getRiskIdFromTab(tabContainer);
        blockRiskViewContentLoad(tabContainer);
        
        $.ajax({
            type: "GET",
            url: BASE_URL + "/api/management/risk/editdetails?id=" + risk_id + "&pane=mitigation" + riskViewOnlyQuery(),
            success: function(data){
                applyRiskViewTabResponse(tabContainer, data, 1);
//                $('.tabs2', tabContainer).find('input, select, textarea').prop('disabled', false);

            },
            error: function(xhr,status,error){
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            },
            complete: function(){
                unblockRiskViewContentLoad(tabContainer);
            }
        })
    })

    function appendCeControlFieldsToFormData(form, getForm, prefix) {
        getForm.find('input.ce-control-input[name^="' + prefix + '["]').each(function () {
            var name = $(this).attr('name');
            if (name) {
                form.set(name, $(this).val());
            }
        });
    }

    function stripFormDataKeysByPrefix(form, prefix) {
        var keysToDelete = [];
        form.forEach(function (value, key) {
            if (key === prefix || key.indexOf(prefix + '[') === 0) {
                keysToDelete.push(key);
            }
        });
        keysToDelete.forEach(function (key) {
            form.delete(key);
        });
    }

    function updateMitigation($this) {
        var tabContainer = $this.parents('.tab-data');

        // Check the sum of files the user wants to upload and
        // stop if it's over the max_upload_size
        if (!validFileUploadSize(tabContainer)) {
        	return false;
        }

        var risk_id = getRiskIdFromTab(tabContainer);
        
        // Check valiation and stop if failed
        if(!checkAndSetValidation(tabContainer))
        {
            return false;
        }

        var $form = resolveMitigationForm(tabContainer, $this);
        if (!$form.length) {
            return false;
        }

        var fieldScope = mitigationFieldScope($form, tabContainer);
        var form = new FormData($form[0]);
        // csrf-magic.js will append __csrf_magic to POST FormData on send().
        // Remove any existing one from the form to avoid duplicate tokens.
        form.delete('__csrf_magic');

        // Ensure current/target impact & likelihood are submitted.
        // Some widgets may render multiple elements with the same name (hidden + visible).
        // Pick the first non-empty value among them.
        function forceFormDataValueFromSelect(key, $els) {
            if (!$els || !$els.length) return;
            var v;
            $els.each(function () {
                var candidate = $(this).val();
                if (candidate !== null && candidate !== undefined && candidate !== '') {
                    v = candidate;
                    return false;
                }
            });
            if (v === undefined) return;
            form.set(key, v);
        }

        // Save Mitigation: only submit the mitigation-scoped fields.
        form.delete('current_likelihood');
        form.delete('current_impact');
        form.delete('reassessment_reason');
        form.delete('likelihood');
        form.delete('likelihood[]');
        form.delete('impact');
        form.delete('impact[]');

        var $liaEditPanel = $('.risk-flow-lia-panel--edit', fieldScope);
        if ($liaEditPanel.length) {
            forceFormDataValueFromSelect('current_likelihood', $liaEditPanel.find('[name="current_likelihood"]'));
            forceFormDataValueFromSelect('current_impact', $liaEditPanel.find('[name="current_impact"]'));
            var reassessReason = $.trim($liaEditPanel.find('[name="reassessment_reason"]').val() || '');
            var origL = String($liaEditPanel.data('original-likelihood') || '');
            var origI = String($liaEditPanel.data('original-impact') || '');
            var newL = $liaEditPanel.find('[name="current_likelihood"]').val();
            var newI = $liaEditPanel.find('[name="current_impact"]').val();
            var liaChanged = (String(newL) !== origL || String(newI) !== origI);
            if (liaChanged && !reassessReason) {
                if (typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage('Reassessment reason is required when changing likelihood or impact.', false);
                } else {
                    toastr.error('Reassessment reason is required when changing likelihood or impact.');
                }
                $liaEditPanel.find('[name="reassessment_reason"]').addClass('is-invalid').focus();
                return false;
            }
            $liaEditPanel.find('[name="reassessment_reason"]').removeClass('is-invalid');
            if (reassessReason) {
                form.set('reassessment_reason', reassessReason);
            }
        }

        forceFormDataValueFromSelect('mitigation_effort', $('[name="mitigation_effort"]', fieldScope));

        // Ensure we do NOT submit Target Risk fields from the Mitigation save

        var $md = $('[name="mitigation_date"]', fieldScope);
        if ($md.length) form.set('mitigation_date', $md.val());
        forceFormDataValueFromSelect('mitigation_cost', $('[name="mitigation_cost"]', fieldScope));
        var $mp = $('[name="mitigation_percent"]', fieldScope);
        if ($mp.length) form.set('mitigation_percent', $mp.val());

        if (!$('.mitigation-ce-unified-panel').length) {
            appendCeControlFieldsToFormData(form, fieldScope, 'ce_current');
        }

        var $cs = $('[name="current_solution"]', fieldScope);
        if ($cs.length) form.set('current_solution', $cs.val());

        // Mitigation controls are multi-select — only flag when at least one control is selected
        var $mcSelect = $('[name="mitigation_controls[]"]', fieldScope);
        if ($mcSelect && $mcSelect.length) {
            form.delete('mitigation_controls[]');
            form.delete('mitigation_controls_present');
            var selectedMitigationControls = [];
            $mcSelect.find('option:selected').each(function () {
                var controlId = $(this).val();
                if (controlId !== null && controlId !== undefined && controlId !== '') {
                    selectedMitigationControls.push(controlId);
                }
            });
            if (selectedMitigationControls.length) {
                form.set('mitigation_controls_present', '1');
                selectedMitigationControls.forEach(function (controlId) {
                    form.append('mitigation_controls[]', controlId);
                });
            }
        }

        // Ensure we do NOT submit Target Risk fields from the Mitigation save
        form.delete('planning_strategy');
        form.delete('planning_date');
        form.delete('target_likelihood');
        form.delete('target_impact');
        form.delete('target_mitigation_owner');
        form.delete('target_mitigation_team');
        form.delete('target_mitigation_team[]');
        form.delete('security_requirements');
        form.delete('security_recommendations');
        form.delete('delete[]');
        form.delete('unique_names');

        (function forceMitigationOwnerToFormData(ownerKey) {
            var $ownerEls = $('[name="' + ownerKey + '"]', fieldScope);
            if ($ownerEls.length) {
                var ownerVal;
                $ownerEls.each(function () {
                    var candidate = $(this).val();
                    if (candidate !== null && candidate !== undefined && candidate !== '') {
                        ownerVal = candidate;
                        return false;
                    }
                });
                if (ownerVal === undefined) {
                    var $ownerFirst = $ownerEls.first();
                    ownerVal = $ownerFirst.data('selected-owner');
                    if (ownerVal === undefined || ownerVal === null || ownerVal === '') {
                        ownerVal = $ownerFirst.attr('data-selected-owner');
                    }
                    if (ownerVal !== undefined && ownerVal !== null && ownerVal !== '') {
                        $ownerFirst.val(String(ownerVal));
                    }
                }
                form.set(ownerKey, ownerVal !== undefined && ownerVal !== null && ownerVal !== '' ? String(ownerVal) : '');
            }
        })('current_mitigation_owner');
        forceLifecycleTeamToFormData(form, fieldScope, 'current_mitigation_team');

        $('.content-container').block({
            message: 'Processing',
            css: { border: '1px solid black', background: '#ffffff'},
            baseZ:'10001'
        });

        $.ajax({
            type: "POST",
            url: BASE_URL + "/api/management/risk/saveMitigation?id=" + risk_id,
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            success: function(result){
                $('.content-container').unblock();
                var data = result.data;
                $('.content-container', tabContainer).html(data.html);
                applyScoreWrapperHtml(tabContainer, data);
                callbackAfterRefreshTab(tabContainer, 1);
                if(result.status_message){
                    showAlertsFromArray(result.status_message);
                }
                
                // Need to reload the page since the scoring history chart is not updating after mitigation update.
                location.reload();
                
            }
        })
        .fail(function(xhr, textStatus){
            if(!retryCSRF(xhr, this))
            {
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }

        });
    }
    
    $('body').on('click', '[name=update_mitigation]', function(e){
        e.preventDefault();
        updateMitigation($(this));
    });

    function submitRiskReassessment(risk_id, tabContainer) {
        var $modal = $('#riskReassessmentModal');
        if (!$modal.length || !risk_id) {
            return;
        }

        var likelihood = $modal.find('[name="risk_reassess_likelihood"]').val();
        var impact = $modal.find('[name="risk_reassess_impact"]').val();
        var reason = $.trim($modal.find('#risk-reassess-reason').val() || '');

        if (!likelihood || !impact) {
            showAlertFromMessage('Likelihood and impact are required.', false);
            return;
        }
        if (!reason) {
            showAlertFromMessage('Reassessment reason is required.', false);
            return;
        }

        var form = new FormData();
        form.set('current_likelihood', likelihood);
        form.set('current_impact', impact);
        form.set('reassessment_reason', reason);

        $('.content-container').block({
            message: 'Processing',
            css: { border: '1px solid black', background: '#ffffff'},
            baseZ:'10001'
        });

        $.ajax({
            type: 'POST',
            url: BASE_URL + '/api/management/risk/reassessRisk?id=' + risk_id,
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            success: function(result) {
                $('.content-container').unblock();
                if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                    bootstrap.Modal.getOrCreateInstance($modal[0]).hide();
                } else {
                    $modal.modal('hide');
                }
                var data = result.data || {};
                if (data.html) {
                    $('.content-container', tabContainer).html(data.html);
                }
                applyScoreWrapperHtml(tabContainer, data);
                callbackAfterRefreshTab(tabContainer, 1);
                if (result.status_message) {
                    showAlertsFromArray(result.status_message);
                }
                location.reload();
            }
        }).fail(function(xhr) {
            $('.content-container').unblock();
            if (!retryCSRF(xhr, this) && xhr.responseJSON && xhr.responseJSON.status_message) {
                showAlertsFromArray(xhr.responseJSON.status_message);
            }
        });
    }

    $('body').on('click', '[name=reassess_risk]', function(e) {
        e.preventDefault();
        var $btn = $(this);
        var tabContainer = $btn.parents('.tab-data');
        var risk_id = getRiskIdFromTab(tabContainer);
        var $modal = $('#riskReassessmentModal');
        if (!$modal.length) {
            return;
        }
        $modal.data('risk-id', risk_id);
        $modal.data('tab-container', tabContainer);
        var likelihood = $btn.data('current-likelihood');
        var impact = $btn.data('current-impact');
        if (likelihood !== undefined && likelihood !== '') {
            $modal.find('[name="risk_reassess_likelihood"]').val(String(likelihood));
        }
        if (impact !== undefined && impact !== '') {
            $modal.find('[name="risk_reassess_impact"]').val(String(impact));
        }
        $modal.find('#risk-reassess-reason').val('');
        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance($modal[0]).show();
        } else {
            $modal.modal('show');
        }
    });

    $('body').on('click', '#risk-reassess-save', function(e) {
        e.preventDefault();
        var $modal = $('#riskReassessmentModal');
        submitRiskReassessment($modal.data('risk-id'), $modal.data('tab-container'));
    });

    // Deep-link tab initialization:
    // ce_hydration.js may activate the hash tab before this script registers shown.bs.tab handlers.
    // Ensure callbackAfterRefreshTab() runs after the tab is visible (or immediately if already active).
    (function initTabFromUrlHash() {
        if (typeof callbackAfterRefreshTab !== 'function') {
            return;
        }
        var hash = (window.location && window.location.hash) ? String(window.location.hash) : '';
        if (!hash) {
            return;
        }
        var idx = null;
        var tabSelector = null;
        if (hash === '#details') { idx = 0; tabSelector = '#tab_details'; }
        else if (hash === '#mitigation') { idx = 1; tabSelector = '#tab_mitigation'; }
        else if (hash === '#review') { idx = 2; tabSelector = '#tab_review'; }
        else if (hash === '#score_overtime') { tabSelector = '#tab_score_overtime'; }
        else if (hash === '#comments') { tabSelector = '#tab_comments'; }
        else if (hash === '#audit_trail') { tabSelector = '#tab_audit_trail'; }
        else if (hash === '#target_risk') {
            if (typeof window.bootTargetRiskTab === 'function') {
                setTimeout(function () {
                    window.bootTargetRiskTab($('#target_risk'));
                }, 0);
                return;
            }
            idx = 3;
            tabSelector = '#tab_target_risk';
        }
        if (!tabSelector) {
            return;
        }
        if (idx === null && tabSelector) {
            var $containerQuick = $('.risk-details').first();
            setTimeout(function () {
                var tabEl = document.querySelector(tabSelector);
                if (tabEl && typeof bootstrap !== 'undefined' && bootstrap.Tab) {
                    bootstrap.Tab.getOrCreateInstance(tabEl).show();
                }
                // ce_hydration.js may activate the deep-linked tab BEFORE this file
                // registers its shown.bs.tab handlers. Bootstrap's Tab.show() returns
                // early without firing `shown.bs.tab` when the tab is already active,
                // so the lazy-loaders below would otherwise never run and the pane
                // stays on "Loading...". Trigger them explicitly for already-active tabs.
                if (tabEl && $(tabEl).hasClass('active')) {
                    if (tabSelector === '#tab_audit_trail') {
                        loadRiskViewAuditTrailIfNeeded($('#audit_trail'));
                    } else if (tabSelector === '#tab_score_overtime') {
                        loadRiskViewScoreOvertimeIfNeeded($('#score_overtime'));
                    }
                }
            }, 0);
            return;
        }
        var $container = $('.risk-details').first();
        if (!$container.length) {
            $container = $(document);
        }
        setTimeout(function () {
            var tabEl = document.querySelector(tabSelector);
            if (!tabEl) {
                return;
            }
            function runInit() {
                try {
                    callbackAfterRefreshTab($container, idx);
                } catch (e) {
                    // ignore; user tab switch will re-init
                }
            }
            if ($(tabEl).hasClass('active')) {
                runInit();
                return;
            }
            $(tabEl).one('shown.bs.tab', runInit);
            if (typeof bootstrap !== 'undefined' && bootstrap.Tab) {
                bootstrap.Tab.getOrCreateInstance(tabEl).show();
            }
        }, 0);
    })();

    /****** end mitigation *******/

    function resolveRiskViewContentContainer(tabContainer) {
        var $scope = tabContainer && tabContainer.length ? tabContainer : $();
        var $content = $scope.find('.content-container').first();
        if (!$content.length && $scope.length) {
            $content = $scope.siblings('.content-container').first();
        }
        if (!$content.length) {
            $content = $('.content-container').first();
        }
        return $content;
    }

    function setRiskViewContentHtml(tabContainer, html) {
        var $content = resolveRiskViewContentContainer(tabContainer);
        if ($content.length) {
            $content.html(html);
        }
    }

    function resolveRiskViewTabContainer($trigger) {
        var $container = $();
        if ($trigger && $trigger.length) {
            $container = $trigger.closest('.tab-data').not('.hide');
        }
        var $content = resolveRiskViewContentContainer($container);
        if ($content.length) {
            var $tab = $content.closest('.tab-data').not('.hide');
            if ($tab.length) {
                return $tab;
            }
            var $siblingTab = $content.prevAll('.tab-data').not('.hide').first();
            if ($siblingTab.length) {
                return $siblingTab;
            }
            return $content.parent();
        }
        if (!$container.length) {
            $container = $('.content-container').closest('.tab-data').not('.hide');
        }
        if (!$container.length) {
            $container = $('.tab-data').not('.hide').first();
        }
        return $container;
    }

    /**** start target risk *****/
    $('body').on('click', '#edit_target_risk, [name=edit_target_risk], .edit-target-risk', function(e){
        e.preventDefault();
        e.stopPropagation();
        e.stopImmediatePropagation();

        var $trigger = $(this);
        var tabContainer = resolveRiskViewTabContainer($trigger);
        var risk_id = getRiskIdFromTab(tabContainer);
        if (!risk_id) {
            return false;
        }

        var $pane = tabContainer.find('#target_risk').first();
        if (!$pane.length) {
            $pane = $('#target_risk');
        }
        if (typeof window.abortTargetRiskHydration === 'function') {
            window.abortTargetRiskHydration($pane);
        }

        blockRiskViewContentLoad(tabContainer);
        $.ajax({
            type: "GET",
            dataType: "json",
            url: BASE_URL + "/api/management/risk/editdetails?action=edittargetrisk&id=" + risk_id + riskViewOnlyQuery(),
            success: function(data){
                if (!data || (data.status && data.status >= 400)) {
                    if (data && data.status_message) {
                        showAlertsFromArray(data.status_message);
                    }
                    return;
                }
                applyRiskViewTabResponse(tabContainer, data, 3);
                $pane = tabContainer.find('#target_risk').first();
                if (!$pane.length) {
                    $pane = $('#target_risk');
                }
                if (typeof window.markTargetRiskEditMode === 'function') {
                    window.markTargetRiskEditMode($pane, true);
                }
                if (typeof window.initTargetRiskTreatmentUi === 'function') {
                    window.initTargetRiskTreatmentUi(tabContainer);
                } else if (typeof window.ceHydrationRun === 'function') {
                    window.ceHydrationRun($pane);
                }
            },
            error: function(xhr,status,error){
                if (xhr.responseJSON && xhr.responseJSON.status_message) {
                    showAlertsFromArray(xhr.responseJSON.status_message);
                } else if (typeof set_alert === 'function') {
                    set_alert(true, 'bad', 'Could not open Target Risk edit mode (' + (xhr.status || 'error') + ').');
                }
            },
            complete: function(){
                unblockRiskViewContentLoad(tabContainer);
            }
        });

        return false;
    })

    $('body').on('click', '.cancel-edit-target-risk', function(e){
        e.preventDefault();
        e.stopPropagation();
        var tabContainer = resolveRiskViewTabContainer($(this));
        var risk_id = getRiskIdFromTab(tabContainer);
        if (!risk_id) {
            return;
        }

        blockRiskViewContentLoad(tabContainer);
        $.ajax({
            type: "GET",
            url: BASE_URL + "/api/management/risk/editdetails?id=" + risk_id + "&pane=target_risk" + riskViewOnlyQuery(),
            success: function(data){
                applyRiskViewTabResponse(tabContainer, data, 3);
                var $pane = tabContainer.find('#target_risk').first();
                if (!$pane.length) {
                    $pane = $('#target_risk');
                }
                if (typeof window.markTargetRiskEditMode === 'function') {
                    window.markTargetRiskEditMode($pane, false);
                }
            },
            error: function(xhr,status,error){
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            },
            complete: function(){
                unblockRiskViewContentLoad(tabContainer);
            }
        })
    })

    function resolveTargetRiskForm(tabContainer, $trigger) {
        var $form = $();
        if ($trigger && $trigger.length) {
            $form = $trigger.closest('form[name=target_risk]');
        }
        if (!$form.length && tabContainer && tabContainer.length) {
            $form = tabContainer.find('#target_risk form[name=target_risk]').first();
            if (!$form.length) {
                $form = tabContainer.find('form[name=target_risk]').first();
            }
        }
        if (!$form.length) {
            $form = $('#target_risk form[name=target_risk]').first();
        }
        return $form;
    }

    function targetRiskFieldScope($form, tabContainer) {
        return riskTabPaneScope(tabContainer, 'target_risk', $form);
    }

    function buildTreatmentStrategyFormData(tabContainer, getForm) {
        var full = buildTargetRiskFormData(tabContainer, getForm);
        if (!full) {
            return null;
        }
        var strategyOnly = new FormData();
        ['treatment_strategy', 'treatment_justification', 'treatment_transfer_party', 'treatment_owner',
            'treatment_due_date', 'treatment_status', 'target_mitigation_owner', 'target_mitigation_team',
            'planning_strategy', 'target_li_auto_calculate'].forEach(function (key) {
            if (full.has(key)) {
                strategyOnly.set(key, full.get(key));
            }
        });
        return strategyOnly;
    }

    function buildTreatmentTargetFormData(tabContainer, getForm) {
        var full = buildTargetRiskFormData(tabContainer, getForm);
        if (!full) {
            return null;
        }
        var targetOnly = new FormData();
        ['target_likelihood', 'target_impact', 'target_risk_adjustment_reason', 'target_risk_adjustment_evidence',
            'target_li_auto_calculate', 'mitigation_date', 'mitigation_cost', 'mitigation_percent',
            'security_requirements', 'security_recommendations', 'treatment_strategy'].forEach(function (key) {
            if (full.has(key)) {
                targetOnly.set(key, full.get(key));
            }
        });
        return targetOnly;
    }

    function buildTreatmentControlsFormData(tabContainer, getForm) {
        var full = buildTargetRiskFormData(tabContainer, getForm);
        if (!full) {
            return null;
        }
        var controlsOnly = new FormData();
        full.forEach(function (value, key) {
            if (key.indexOf('ce_planned') === 0
                || key.indexOf('ce_synthetic_target') === 0
                || key.indexOf('mitigation_controls') === 0) {
                controlsOnly.append(key, value);
            }
        });
        if (full.has('treatment_strategy')) {
            controlsOnly.set('treatment_strategy', full.get('treatment_strategy'));
        }
        return controlsOnly;
    }

    function buildTargetRiskFormData(tabContainer, getForm) {
        if (typeof tinymce !== 'undefined' && tinymce && typeof tinymce.triggerSave === 'function') {
            tinymce.triggerSave();
        }

        var $form = getForm && getForm.length ? getForm : resolveTargetRiskForm(tabContainer, null);
        if (!$form.length) {
            return new FormData();
        }

        var fieldScope = targetRiskFieldScope($form, tabContainer);
        var form = new FormData($form[0]);
        form.delete('__csrf_magic');

        function forceFormDataValueFromSelect(key, $els) {
            if (!$els || !$els.length) return;
            var v;
            $els.each(function () {
                var candidate = $(this).val();
                if (candidate !== null && candidate !== undefined && candidate !== '') {
                    v = candidate;
                    return false;
                }
            });
            if (v === undefined) return;
            form.set(key, v);
        }

        function forceMitigationOwnerToFormData(ownerKey) {
            var $ownerEls = $('[name="' + ownerKey + '"]', fieldScope);
            if ($ownerEls.length) {
                var ownerVal;
                $ownerEls.each(function () {
                    var candidate = $(this).val();
                    if (candidate !== null && candidate !== undefined && candidate !== '') {
                        ownerVal = candidate;
                        return false;
                    }
                });
                if (ownerVal === undefined) {
                    var $ownerFirst = $ownerEls.first();
                    ownerVal = $ownerFirst.data('selected-owner');
                    if (ownerVal === undefined || ownerVal === null || ownerVal === '') {
                        ownerVal = $ownerFirst.attr('data-selected-owner');
                    }
                    if (ownerVal !== undefined && ownerVal !== null && ownerVal !== '') {
                        $ownerFirst.val(String(ownerVal));
                    }
                }
                form.set(ownerKey, ownerVal !== undefined && ownerVal !== null && ownerVal !== '' ? String(ownerVal) : '');
            }
        }

        var $targetLikelihoodEls = $('[name="target_likelihood"]', fieldScope);
        if (!$targetLikelihoodEls.length) {
            $targetLikelihoodEls = $('[name="likelihood"], [name="likelihood[]"]', fieldScope);
        }
        var $targetImpactEls = $('[name="target_impact"]', fieldScope);
        if (!$targetImpactEls.length) {
            $targetImpactEls = $('[name="impact"], [name="impact[]"]', fieldScope);
        }

        form.delete('target_likelihood');
        form.delete('target_impact');
        form.delete('target_risk_adjustment_reason');
        form.delete('target_risk_adjustment_evidence');
        form.delete('likelihood');
        form.delete('likelihood[]');
        form.delete('impact');
        form.delete('impact[]');

        var $liaEditPanel = $('.risk-flow-lia-panel--edit', fieldScope);
        if ($liaEditPanel.length) {
            forceFormDataValueFromSelect('target_likelihood', $liaEditPanel.find('[name="target_likelihood"]'));
            forceFormDataValueFromSelect('target_impact', $liaEditPanel.find('[name="target_impact"]'));
            var adjustReason = $.trim($liaEditPanel.find('[name="target_risk_adjustment_reason"]').val() || '');
            var adjustEvidence = $.trim($liaEditPanel.find('[name="target_risk_adjustment_evidence"]').val() || '');
            var origL = String($liaEditPanel.data('original-likelihood') || '');
            var origI = String($liaEditPanel.data('original-impact') || '');
            var newL = $liaEditPanel.find('[name="target_likelihood"]').val();
            var newI = $liaEditPanel.find('[name="target_impact"]').val();
            var liaChanged = (String(newL) !== origL || String(newI) !== origI);
            if (liaChanged && !adjustReason) {
                if (typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage('Adjustment reason is required when changing target likelihood or impact.', false);
                } else {
                    toastr.error('Adjustment reason is required when changing target likelihood or impact.');
                }
                $liaEditPanel.find('[name="target_risk_adjustment_reason"]').addClass('is-invalid').focus();
                return null;
            }
            $liaEditPanel.find('[name="target_risk_adjustment_reason"]').removeClass('is-invalid');
            if (adjustReason) {
                form.set('target_risk_adjustment_reason', adjustReason);
            }
            if (adjustEvidence) {
                form.set('target_risk_adjustment_evidence', adjustEvidence);
            }
        } else {
            forceFormDataValueFromSelect('target_likelihood', $targetLikelihoodEls);
            forceFormDataValueFromSelect('target_impact', $targetImpactEls);
        }

        forceFormDataValueFromSelect('planning_strategy', $('[name="planning_strategy"]', fieldScope));

        var $treatmentStrategy = $('input[name=treatment_strategy]:checked', fieldScope);
        if ($treatmentStrategy.length) {
            form.set('treatment_strategy', $treatmentStrategy.val());
            form.delete('planning_strategy');
        }
        var $transferParty = $('[name="treatment_transfer_party"]', fieldScope);
        if ($transferParty.length) {
            form.set('treatment_transfer_party', $transferParty.val());
        }
        var $treatmentOwner = $('[name="treatment_owner"]', fieldScope);
        if ($treatmentOwner.length) {
            var ownerVal = $treatmentOwner.val();
            if (ownerVal !== null && ownerVal !== undefined && ownerVal !== '') {
                form.set('treatment_owner', ownerVal);
                form.set('target_mitigation_owner', ownerVal);
            } else {
                // Empty Select2/hydration: keep stored target owner instead of posting blank.
                forceMitigationOwnerToFormData('target_mitigation_owner');
                forceMitigationOwnerToFormData('treatment_owner');
                var forcedTargetOwner = form.get('target_mitigation_owner');
                if (forcedTargetOwner) {
                    form.set('treatment_owner', forcedTargetOwner);
                }
            }
        } else {
            forceMitigationOwnerToFormData('target_mitigation_owner');
        }
        var $treatmentDue = $('[name="treatment_due_date"]', fieldScope);
        if ($treatmentDue.length) {
            form.set('treatment_due_date', $treatmentDue.val());
        }
        var $treatmentJust = $('[name="treatment_justification"]', fieldScope);
        if ($treatmentJust.length) {
            form.set('treatment_justification', $treatmentJust.val());
        }
        var $autoLi = $('[name="target_li_auto_calculate"]', fieldScope);
        if ($autoLi.length) {
            form.set('target_li_auto_calculate', $autoLi.is(':checked') ? '1' : '0');
        }
        forceLifecycleTeamToFormData(form, fieldScope, 'target_mitigation_team');

        var $md = $('[name="mitigation_date"]', fieldScope);
        if ($md.length) form.set('mitigation_date', $md.val());
        forceFormDataValueFromSelect('mitigation_cost', $('[name="mitigation_cost"]', fieldScope));
        var $mp = $('[name="mitigation_percent"]', fieldScope);
        if ($mp.length) form.set('mitigation_percent', $mp.val());

        var targetCeProposalWorkflow = window.CE_TARGET_CE_PROPOSAL_ENABLED
            || $('.mitigation-ce-unified-panel[data-target-ce-proposal-workflow="1"]', tabContainer).length > 0;
        if (!targetCeProposalWorkflow) {
            appendCeControlFieldsToFormData(form, fieldScope, 'ce_planned');
        } else {
            stripFormDataKeysByPrefix(form, 'ce_planned');
        }
        appendCeControlFieldsToFormData(form, fieldScope, 'ce_synthetic_target');
        form.delete('ce_current');

        var $sr = $('[name="security_requirements"]', fieldScope);
        if ($sr.length) form.set('security_requirements', $sr.val());
        var $srec = $('[name="security_recommendations"]', fieldScope);
        if ($srec.length) form.set('security_recommendations', $srec.val());

        form.delete('current_solution');
        form.delete('mitigation_effort');
        form.delete('mitigation_controls[]');
        form.delete('target_controls[]');
        form.delete('current_likelihood');
        form.delete('current_impact');
        form.delete('mitigation_owner');
        form.delete('mitigation_team');
        form.delete('mitigation_team[]');
        form.delete('current_mitigation_owner');
        form.delete('current_mitigation_team');
        form.delete('current_mitigation_team[]');

        $.each($("input[type=file]", tabContainer), function(i, obj) {
            $.each(obj.files,function(j, file){
                form.append('file['+j+']', file);
            })
        });

        return form;
    }

    function postTreatmentApi(endpoint, risk_id, form) {
        return $.ajax({
            type: 'POST',
            url: BASE_URL + '/api/management/risk/treatment/' + endpoint + '?id=' + risk_id,
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            dataType: 'json',
            headers: { 'X-Strategy-Driven': 'true' }
        });
    }

    function postTreatmentCompositeSave(tabContainer, getForm, risk_id, options) {
        options = options || {};
        var strategyForm = buildTreatmentStrategyFormData(tabContainer, getForm);
        var targetForm = buildTreatmentTargetFormData(tabContainer, getForm);
        if (!strategyForm || !targetForm) {
            return $.Deferred().reject().promise();
        }

        var $nav = tabContainer.find('.treatment-subtabs').first();
        var caps = null;
        try {
            caps = $nav.length ? JSON.parse($nav.attr('data-treatment-capabilities') || 'null') : null;
        } catch (ignore) {}

        var chain = $.Deferred().resolve().promise();
        if (tabContainer.find('.target-treatment-strategy-panel').length) {
            chain = postTreatmentApi('saveStrategy', risk_id, strategyForm);
        }
        chain = chain.then(function () {
            return postTreatmentApi('saveTarget', risk_id, targetForm);
        });

        var controlsForm = buildTreatmentControlsFormData(tabContainer, getForm);
        var hasControls = false;
        if (controlsForm) {
            controlsForm.forEach(function (_v, key) {
                if (String(key).indexOf('ce_planned') === 0
                    || String(key).indexOf('ce_synthetic_target') === 0
                    || String(key).indexOf('mitigation_controls') === 0) {
                    hasControls = true;
                }
            });
        }
        if (hasControls && (!caps || caps.allow_controls)) {
            chain = chain.then(function () {
                return postTreatmentApi('saveControls', risk_id, controlsForm);
            });
        }

        return chain.then(function (result) {
            if (!options.silent) {
                var data = result.data;
                if (data && data.html) {
                    $('.content-container', tabContainer).html(data.html);
                }
                applyScoreWrapperHtml(tabContainer, data);
                callbackAfterRefreshTab(tabContainer, 3);
            }
            if (result.status_message) {
                showAlertsFromArray(result.status_message);
            }
            if (!options.skipReload) {
                if (window.history && window.history.replaceState) {
                    var base = window.location.pathname + window.location.search;
                    window.history.replaceState(null, '', base + '#target_risk');
                }
                location.reload();
            }
            return result;
        }, function (xhr) {
            if (xhr.responseJSON && xhr.responseJSON.status_message) {
                showAlertsFromArray(xhr.responseJSON.status_message);
            }
            return $.Deferred().reject(xhr);
        });
    }

    function postTargetRiskSave(form, tabContainer, risk_id, options) {
        options = options || {};
        var getForm = resolveTargetRiskForm(tabContainer, null);
        return postTreatmentCompositeSave(tabContainer, getForm, risk_id, options);
    }

    /**
     * Persist Target Risk meta fields without reloading (used before CE proposal submit).
     *
     * @param {jQuery|HTMLElement} $context
     * @returns {JQuery.Promise}
     */
    window.saveTreatmentMetaSilent = function ($context) {
        var $ctx = $context ? $($context) : $();
        var tabContainer = $ctx.closest('.tab-data');
        if (!tabContainer.length) {
            tabContainer = $('form[name=target_risk]').closest('.tab-data');
        }
        var getForm = resolveTargetRiskForm(tabContainer, $ctx);
        if (!getForm.length) {
            getForm = resolveTargetRiskForm(tabContainer, null);
        }
        if (!getForm.length) {
            return $.Deferred().resolve().promise();
        }
        var risk_id = getRiskIdFromTab(tabContainer);
        var $nav = tabContainer.find('.treatment-subtabs').first();
        var caps = null;
        try {
            caps = $nav.length ? JSON.parse($nav.attr('data-treatment-capabilities') || 'null') : null;
        } catch (ignore) {}
        var url = BASE_URL + '/api/management/risk/treatment/saveStrategy?id=' + risk_id;
        if (caps && caps.allow_controls) {
            form = buildTreatmentControlsFormData(tabContainer, getForm);
            url = BASE_URL + '/api/management/risk/treatment/saveControls?id=' + risk_id;
        } else if (tabContainer.find('.target-treatment-strategy-panel').length) {
            form = buildTreatmentStrategyFormData(tabContainer, getForm);
        } else {
            return $.Deferred().resolve().promise();
        }
        if (!form) {
            return $.Deferred().reject().promise();
        }
        return $.ajax({
            type: 'POST',
            url: url,
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            dataType: 'json',
            headers: { 'X-Strategy-Driven': 'true' }
        });
    };
    window.saveTargetRiskMetaSilent = window.saveTreatmentMetaSilent;

    function updateTargetRisk($this) {
        var tabContainer = $this.parents('.tab-data');

        if (!validFileUploadSize(tabContainer)) {
            return false;
        }

        var risk_id = getRiskIdFromTab(tabContainer);

        if(!checkAndSetValidation(tabContainer))
        {
            return false;
        }

        var getForm = resolveTargetRiskForm(tabContainer, $this);

        if (!getForm.length) {
            return false;
        }

        if (typeof window.ceTargetPlanningValidateBeforeSave === 'function') {
            if (!window.ceTargetPlanningValidateBeforeSave(getForm[0])) {
                return false;
            }
        }

        var form = buildTargetRiskFormData(tabContainer, getForm);
        if (!form) {
            return false;
        }

        $('.content-container').block({
            message: 'Processing',
            css: { border: '1px solid black', background: '#ffffff'},
            baseZ:'10001'
        });

        postTargetRiskSave(form, tabContainer, risk_id).always(function () {
            $('.content-container').unblock();
        });
    }

    $('body').on('click', '[name=update_target_risk]', function(e){
        e.preventDefault();
        updateTargetRisk($(this));
    });

    // Prevent full-page form submit fallback for Target Risk tab
    $('body').on('submit', 'form[name=target_risk]', function(e){
        e.preventDefault();
        var $btn = $(this).find('[name=update_target_risk]').first();
        if ($btn.length) {
            updateTargetRisk($btn);
        }
        return false;
    });
    /***** end target risk *****/

    /**** start review *****/
    $('body').on('click', '.perform-review', function(e){
        e.preventDefault();
        var tabContainer = resolveRiskViewTabContainer($(this));
        var risk_id = getRiskIdFromTab(tabContainer);
        blockRiskViewContentLoad(tabContainer);
        
        $.ajax({
            type: "GET",
            url: BASE_URL + "/api/management/risk/editdetails?action=editreview&id=" + risk_id + riskViewOnlyQuery(),
            success: function(data){
                applyRiskViewTabResponse(tabContainer, data, 2);
//                $('.tabs3', tabContainer).find('input, select, textarea').prop('disabled', false);

            },
            error: function(xhr,status,error){
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            },
            complete: function(){
                unblockRiskViewContentLoad(tabContainer);
            }
        })
    })
    
    $('body').on('click', '.cancel-edit-review ', function(e){
        e.preventDefault();
        var tabContainer = resolveRiskViewTabContainer($(this));
        var risk_id = getRiskIdFromTab(tabContainer);
        blockRiskViewContentLoad(tabContainer);
        
        $.ajax({
            type: "GET",
            url: BASE_URL + "/api/management/risk/editdetails?id=" + risk_id + "&pane=review" + riskViewOnlyQuery(),
            success: function(data){
                applyRiskViewTabResponse(tabContainer, data, 2);
//                $('.tabs3', tabContainer).find('input, select, textarea').prop('disabled', false);

            },
            error: function(xhr,status,error){
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            },
            complete: function(){
                unblockRiskViewContentLoad(tabContainer);
            }
        })
    })
    
    function updateReview($this){
        var tabContainer = $this.parents('.tab-data');
        var risk_id = getRiskIdFromTab(tabContainer);
        
        // Check valiation and stop if failed
        if(!checkAndSetValidation(tabContainer))
        {
            return false;
        }

        $('.save-review').prop('disabled', true);
        var getForm = $this.parents('form', tabContainer);
        var form = new FormData($(getForm)[0]);
        $.each($("input[type=file]", tabContainer), function(i, obj) {
            $.each(obj.files,function(j, file){
                form.append('file['+j+']', file);
            })
        });
        
        $('.content-container').block({
            message: 'Processing',
            css: { border: '1px solid black', background: '#ffffff'},
            baseZ:'10001'
        });

        $.ajax({
            type: "POST",
            url: BASE_URL + "/api/management/risk/saveReview?id=" + risk_id,
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            success: function(data){
                $('.content-container').unblock();
                $('.content-container', tabContainer).html(data.data);
                callbackAfterRefreshTab(tabContainer, 2);
                if(data.status_message){
                    showAlertsFromArray(data.status_message);
                }
                $('.save-review').prop('disabled', false)
            }
        })
        .fail(function(xhr, textStatus){
            if(!retryCSRF(xhr, this))
            {
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
            $('.save-review').prop('disabled', false);
        });
    }
    
    $('body').on('click', '.save-review', function(e){
        e.preventDefault();
        updateReview($(this));
    });

    $('body').on('click', '[name=view_all_reviews], .view-all-reviews', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        if($('.current_review', tabContainer).is(":visible")){
            $('.all_reviews', tabContainer).show();
            $('.current_review', tabContainer).hide();
            $('.all_reviews_btn', tabContainer).html($('#lang_last_review').val());
        }else{
            $('.all_reviews', tabContainer).hide();
            $('.current_review', tabContainer).show();
            $('.all_reviews_btn', tabContainer).html($('#lang_all_reviews').val());
        }
    });

    $('body').on('click', '.view_all_reviews', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        var risk_id = $('.risk-id', tabContainer).html();
        
        $.ajax({
            type: "GET",
            url: BASE_URL + "/api/management/risk/view_all_reviews?id=" + risk_id,
            success: function(data){
                $('.content-container', tabContainer).html(data.data);
            },
            error: function(xhr,status,error){
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        })
    });
    /***** end review ******/
    
    /*************** start close risk ******************/
    function closeRisk($this){
        var tabContainer = $this.parents('.tab-data');
        var risk_id = $('.risk-id', tabContainer).html();

        tabContainer.block({
            message: 'Processing',
            css: { border: '1px solid black', background: '#ffffff'},
            baseZ:'10001'
        });

        
        var getForm = $this.parents('form', tabContainer);
        var form = new FormData($(getForm)[0]);
        $.ajax({
            type: "POST",
            url: BASE_URL + "/api/management/risk/closerisk?id=" + risk_id,
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            success: function(data){
                tabContainer.unblock();
                tabContainer.html(data.data);
                callbackAfterRefreshTab(tabContainer);
                if(data.status_message){
                    showAlertsFromArray(data.status_message);
                }
            }
        })
        .fail(function(xhr, textStatus){
            tabContainer.unblock();
            if(!retryCSRF(xhr, this))
            {
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        });
    }
    $('body').on('click', '.save-close-risk', function(e){
        e.preventDefault();
        closeRisk($(this));
    })
    
    $('body').on('click', '.close-risk', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        var risk_id = $('.risk-id', tabContainer).html();
        $.ajax({
            type: "GET",
            url: BASE_URL + "/api/management/risk/closerisk?id=" + risk_id,
            success: function(data){
                $('.content-container', tabContainer).html(data.data);
            },
            error: function(xhr,status,error){
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        })
    })

    /*************** end close risk ******************/
    
    $('body').on('click', '.reopen-risk', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        var risk_id = $('.risk-id', tabContainer).html();
        $.ajax({
            type: "POST",
            url: BASE_URL + "/api/management/risk/reopen?id=" + risk_id,
            success: function(data){
                if($('.show-score').is(":visible")){
                    $('.overview-container', tabContainer).html(data.data);
                    $('.show-score').show();
                    $('.hide-score').hide();
                }else{
                    $('.overview-container', tabContainer).html(data.data);
                    $('.show-score').hide();
                    $('.hide-score').show();
                }
            },
            error: function(xhr,status,error){
                if(!retryCSRF(xhr, this))
                {
                    if(xhr.responseJSON && xhr.responseJSON.status_message){
                        showAlertsFromArray(xhr.responseJSON.status_message);
                    }
                }
            }
        })
    })
    
    
    $('body').on('click', '.view_all_reviews', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
    })
    
    /********* Start change status **********/
    $('body').on('click', '.change-status', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        var risk_id = $('.risk-id', tabContainer).html();
        $.ajax({
            type: "GET",
            url: BASE_URL + "/api/management/risk/changestatus?id=" + risk_id,
            success: function(data){
                $('.content-container', tabContainer).html(data.data);
            },
            error: function(xhr,status,error){
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        })
    })
    function updateStatus($this){
        var tabContainer = $this.parents('.tab-data');
        var risk_id = getRiskIdFromTab(tabContainer);
        var action = $this.attr('name');
        
        var getForm = $this.parents('form', tabContainer);
        var form = new FormData($(getForm)[0]);

        $.ajax({
            type: "POST",
            url: BASE_URL + "/api/management/risk/updateStatus?id=" + risk_id,
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            success: function(data){
                tabContainer.html(data.data);
                callbackAfterRefreshTab(tabContainer);
                if(data.status_message){
                    showAlertsFromArray(data.status_message);
                }
            }
        })
        .fail(function(xhr, textStatus){
            if(!retryCSRF(xhr, this))
            {
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        });
    }
    $('body').on('click', 'input[name=update_status]', function(e){
        e.preventDefault();
        updateStatus($(this))
//        closeRisk($(this));
    })
    
    /*********** End change status ***********/
    
    /*********** start socre actions *************/
    $('body').on('shown.bs.tab', '#tab_score_overtime', function () {
        loadRiskViewScoreOvertimeIfNeeded($('#score_overtime'));
        var canvas = document.getElementById('risk_score_average');
        if (!canvas || typeof Chart === 'undefined') {
            return;
        }
        var chart = (typeof Chart.getChart === 'function') ? Chart.getChart(canvas) : null;
        if (chart && typeof chart.resize === 'function') {
            chart.resize();
        }
    });

    $('body').on('shown.bs.tab', '#tab_audit_trail', function () {
        loadRiskViewAuditTrailIfNeeded($('#audit_trail'));
    });

    function bindRiskViewLazyPaneTab(tabSelector, paneSelector) {
        $('body').on('shown.bs.tab', tabSelector, function () {
            var tabContainer = resolveRiskViewTabContainer($(this));
            var $pane = $(paneSelector);
            loadRiskViewPaneIfNeeded($pane, tabContainer).done(function ($loadedPane) {
                if (paneSelector === '#target_risk' && typeof window.bootTargetRiskTab === 'function') {
                    window.bootTargetRiskTab($loadedPane && $loadedPane.length ? $loadedPane : $pane);
                }
            });
        });
    }

    bindRiskViewLazyPaneTab('#tab_mitigation', '#mitigation');
    bindRiskViewLazyPaneTab('#tab_target_risk', '#target_risk');
    bindRiskViewLazyPaneTab('#tab_review', '#review');

    setTimeout(bootstrapRiskViewDeepLinkedPane, 0);

    function getScoreByAction(tabContainer, scoring_method){
        var risk_id = getRiskIdFromTab(tabContainer);
        $.ajax({
            type: "GET",
            url: BASE_URL + "/api/management/risk/scoreaction?id=" + risk_id + "&scoring_method=" + scoring_method,
            success: function(data){
                $('.score-overview-container', tabContainer).html(data.data);
                /* Update risk scoring method in details tab */
                // If details tab is in Edit
                if($('.cancel-edit-details', tabContainer).length){
                    editDetailsRequest(risk_id, tabContainer);
                }
                // If details tab is in View
                else{
                    cancelEditDetailsRequest(risk_id, tabContainer);
                }
                
            },
            error: function(xhr,status,error){
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        })
    }
    
    $('body').on('click', '.score-action', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        var scoring_method = $(this).data('method');
        getScoreByAction(tabContainer, scoring_method);
    })
    
    function updateScore($this){

        // Prevent the form from being submitted multiple times
        if (isSubmitting) {
            return;
        }

        // Set isSubmitting to true to prevent multiple submissions
        isSubmitting = true;

        var tabContainer = $this.parents('.tab-data');
        if (!tabContainer.length) {
            // Single-risk view page doesn't use tab-data wrapper
            tabContainer = $this.closest('.score-container');
        }
        var risk_id = getRiskIdFromTab(tabContainer);
        var action = $this.attr('name');
        
        var getForm = $this.closest('form');
        var form = new FormData($(getForm)[0]);
        // csrf-magic.js will always append __csrf_magic to POST FormData on send().
        // Since the form already includes __csrf_magic, remove it here to prevent duplicates.
        form.delete('__csrf_magic');

        $.ajax({
            type: "POST",
            url: BASE_URL + "/api/management/risk/saveScore?id=" + risk_id + "&action=" + action,
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            success: function(data){
                $('.score-overview-container', tabContainer).html(data.data);
                
                if(data.status_message){
                    showAlertsFromArray(data.status_message);
                }
                
                /* Update risk scoring method in details tab */
                // If details tab is in Edit
                if($('.cancel-edit-details', tabContainer).length){
                    editDetailsRequest(risk_id, tabContainer);
                }
                // If details tab is in View
                else{
                    cancelEditDetailsRequest(risk_id, tabContainer);
                }

                // Reset isSubmitting to false after the request is complete
                isSubmitting = false;

            }
        })
        .fail(function(xhr, textStatus){
            if(!retryCSRF(xhr, this))
            {
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }

            // Reset isSubmitting to false if the request fails
            isSubmitting = false;

        });
    }
    $('body').on('click', '.updatescore button[type=submit]', function(e){
        e.preventDefault();
        updateScore($(this))
//        closeRisk($(this));
    })
    
    /**** End js for view html *******/

    /****** start comment *******/
    $('body').on('click', '#tab-content-container .collapsible--toggle span', function(event) {
        event.preventDefault();
        var container = $(this).parents('.well');
        $(this).parents('.collapsible--toggle').next('.collapsible').slideToggle('400');
        $(this).find('i').toggleClass('fa-caret-right fa-caret-down');
        if($('.collapsible', container).is(':visible') && $('.add-comments', container).hasClass('rotate')){
            $('.add-comments', container).click()
        }
    });

    $('body').on('click', '#tab-content-container .add-comments', function(event) {
        event.preventDefault();
        var container = $(this).parents('.well');
        if(!$('.collapsible', container).is(':visible')){
            $(this).parents('.collapsible--toggle').next('.collapsible').slideDown('400');
            $(this).parent().find('span i').removeClass('fa-caret-right');
            $(this).parent().find('span i').addClass('fa-caret-down');
        }
        $(this).toggleClass('rotate');
        $('.comment-form', container).fadeToggle('100');
    });

    function saveComment($this){
        var tabContainer = $this.parents('.tab-data');
        if(!$(".comment-text", tabContainer).val()){
            $(".comment-text", tabContainer).focus();
            return;
        }
        
        var risk_id = $('.risk-id', tabContainer).html();
        
        var getForm = $this.parents('form', tabContainer);
        var form = new FormData($(getForm)[0]);
        $('#comment').parents('.well').block({
            message: 'Processing',
            css: { border: '1px solid black', background: '#ffffff' }
        });

        $.ajax({
            type: "POST",
            url: BASE_URL + "/api/management/risk/saveComment?id=" + risk_id,
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            success: function(data){
                $('.comments--list', tabContainer).html(data.data);
                $(".comment-text", tabContainer).val('')
                $(".comment-text", tabContainer).focus()
                if(data.status_message){
                    showAlertsFromArray(data.status_message);
                }
                $('#comment').parents('.well').unblock();
            }
        })
        .fail(function(xhr, textStatus){
            if(!retryCSRF(xhr, this))
            {
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }

        });
    }
    $('body').on('click', '.comment-submit', function(e){
        e.preventDefault();
        saveComment($(this))
    })
    
    /****** end comment *******/
    
    /**
    * When External Reference ID is changed, Control scoring.
    * 
    */
    
    $('body').on('keyup', 'input[name=reference_id]', function(e){
        e.preventDefault();
        var formContainer = $(this).parents('form');
        check_cve_id('reference_id', formContainer);
    })
    /******** End External Referenced ID event ***************/
    
    /**
    * Change Event of Risk Scoring Method
    * 
    */
    
    $('body').on('change', '[name=scoring_method]', function(e){
        e.preventDefault();
        var formContainer = $(this).parents('form');
        handleSelection($(this).val(), formContainer);
    })
    
    $('body').click(function(){
        $("#alert").fadeOut( "slow" );
    })
    
    /**
    * Show/Hide management review submit form
    * 
    */
    $('body').on('click', 'input[name=custom_date]', function(e){
        var form = $(this).parents('.tab-data');
        if($(this).val() == "no"){
            $(".nextreview", form).hide();
        }else{
            $(".nextreview", form).show();
        }
    })

    /**
    * click radio button in editing review of multi tabs
    *     
    */
    $('body').on('click', '.radio-buttons-holder input[type=radio]~label', function(){
        $(this).parent().find('input[type=radio]').click()
    })

    /**
    * events in clicking Score Using CVSS button of edit details page, muti tabs case
    */
    $('body').on('click', '[name=cvssSubmit]', function(e){
        e.preventDefault();
        var form = $(this).parents('form');
        popupcvss(form);
    })
    
    /**
    * events in clicking Score Using DREAD button of edit details page, muti tabs case
    */
    $('body').on('click', '[name=dreadSubmit]', function(e){
        e.preventDefault();
        var form = $(this).parents('form');
        popupdread(form);
    })
   
    /**
    * events in clicking Score Using OWASP button of edit details page, muti tabs case
    */
    $('body').on('click', '[name=owaspSubmit]', function(e){
        e.preventDefault();
        var form = $(this).parents('form');
        popupowasp(form);
    })
    
    /**
    * events in clicking Score Using Contributing Risk button of edit details page, muti tabs case
    */
    $('body').on('click', '[name=contributingRiskSubmit]', function(e){
        e.preventDefault();
        var form = $(this).parents('form');
        popupcontributingrisk(form);
    })
    
    /**
    * Show/Hide Project Name if Next Step is Consider for Project
    */
    $('body').on('change', '[name=next_step]', function(){
        var tabContainer = $(this).parents('.tab-data');
        var risk_id = $('.risk-id', tabContainer).html();
        
        var getForm = $(this).parents('form', tabContainer);

        // If Next Step is Consider(value=2) for Project
        if($(this).val() == 2)
        {
            $(".project-holder", tabContainer).show();
        }
        else
        {
            $(".project-holder", tabContainer).hide();
        }
    })
    
    /**
    * Event when click plus button on review formn
    */
    $('body').on('click', '.project-holder .set-project', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        var risk_id = $('.risk-id', tabContainer).html();
        var project_id = $("#project_name", tabContainer).val();
        if(project_id !== ""){
            $.ajax({
                type: "POST",
                url: BASE_URL + "/api/management/risk/setProjectToRisk?id=" + risk_id,
                data: {
                    project_id: project_id
                },
                success: function(data){
                    
                    if(data.status_message){                    
                        showAlertsFromArray(data.status_message);
                    }
                },
                error: function(xhr,status,error){
                    if(!retryCSRF(xhr, this))
                    {
                        if(xhr.responseJSON && xhr.responseJSON.status_message){
                            showAlertsFromArray(xhr.responseJSON.status_message);
                        }
                    }
                }
            })
        }
        
    })

    /********* Start mark as unmitigation **********/
    $('body').on('click', '.mark-unmitigation', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        var risk_id = $('.risk-id', tabContainer).html();
        $.ajax({
            type: "GET",
            url: BASE_URL + "/api/management/risk/mark-unmitigation?id=" + risk_id,
            success: function(data){
                $('.content-container', tabContainer).html(data.data);
            },
            error: function(xhr,status,error){
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        })
    })
    $('body').on('click', '.save-unmitigation-risk', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        var risk_id = $('.risk-id', tabContainer).html();
        var action = $(this).attr('name');
        
        var getForm = $(this).parents('form', tabContainer);
        var form = new FormData($(getForm)[0]);

        $.ajax({
            type: "POST",
            url: BASE_URL + "/api/management/risk/saveMarkUnmitigation?id=" + risk_id,
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            success: function(data){
                tabContainer.html(data.data);
                callbackAfterRefreshTab(tabContainer);
                if(data.status_message){
                    showAlertsFromArray(data.status_message);
                }
            }
        })
        .fail(function(xhr, textStatus){
            if(!retryCSRF(xhr, this))
            {
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        });
    });    
    /*********** End mark as unmitigation ***********/

    /********* Start mark as unreview **********/
    $('body').on('click', '.mark-unreview', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        var risk_id = $('.risk-id', tabContainer).html();
        $.ajax({
            type: "GET",
            url: BASE_URL + "/api/management/risk/mark-unreview?id=" + risk_id,
            success: function(data){
                $('.content-container', tabContainer).html(data.data);
            },
            error: function(xhr,status,error){
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        })
    });
    $('body').on('click', '.save-unreview-risk', function(e){
        e.preventDefault();
        var tabContainer = $(this).parents('.tab-data');
        var risk_id = $('.risk-id', tabContainer).html();
        var action = $(this).attr('name');
        
        var getForm = $(this).parents('form', tabContainer);
        var form = new FormData($(getForm)[0]);

        $.ajax({
            type: "POST",
            url: BASE_URL + "/api/management/risk/saveMarkUnreview?id=" + risk_id,
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            success: function(data){
                tabContainer.html(data.data);
                callbackAfterRefreshTab(tabContainer);
                if(data.status_message){
                    showAlertsFromArray(data.status_message);
                }
            }
        })
        .fail(function(xhr, textStatus){
            if(!retryCSRF(xhr, this))
            {
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        });
    });    
    /*********** End mark as unreview ***********/

    /**************** Start get AI risk recommendations **********/

    $('body').on('click', '.ai-recommendations-risk--view', function(e){
        e.preventDefault();
        var risk_id  = $(this).attr('data-id');

        // Show spinner before API call
        $.blockUI({message:'<i class="fa fa-spinner fa-spin" style="font-size:24px"></i>', baseZ:'10001'});

        $.ajax({
            url: BASE_URL + '/api/v2/ai/recommendations/risk?risk_id=' + risk_id,
            type: 'GET',
            dataType: 'json',
            success : function (res){
                var data = res.data;
                var details = data.details;
                var mitigation = data.mitigation;
                var risk_scenario = data.risk_scenario;
                var assumptions = data.assumptions;
                var contactfrequency = data.contact_frequency;
                var contactfrequencymin = contactfrequency.min;
                var contactfrequencymostlikely = contactfrequency.most_likely;
                var contactfrequencymax = contactfrequency.max;
                var contactfrequencyconfidence = contactfrequency.confidence;
                var contactfrequencyrationale = contactfrequency.rationale;
                var probabilityofaction = data.probability_of_action;
                var probabilityofactionmin = probabilityofaction.min;
                var probabilityofactionmostlikely = probabilityofaction.most_likely;
                var probabilityofactionmax = probabilityofaction.max;
                var probabilityofactionconfidence = probabilityofaction.confidence;
                var probabilityofactionrationale = probabilityofaction.rationale;
                var threatcapability = data.threat_capability;
                var threatcapabilitymin = threatcapability.min;
                var threatcapabilitymostlikely = threatcapability.most_likely;
                var threatcapabilitymax = threatcapability.max;
                var threatcapabilityconfidence = threatcapability.confidence;
                var threatcapabilityrationale = threatcapability.rationale;
                var resistancestrength = data.resistance_strength;
                var resistancestrengthmin = resistancestrength.min;
                var resistancestrengthmostlikely = resistancestrength.most_likely;
                var resistancestrengthmax = resistancestrength.max;
                var resistancestrengthconfidence = resistancestrength.confidence;
                var resistancestrengthrationale = resistancestrength.rationale;
                var threateventfrequency = data.threat_event_frequency;
                var threateventfrequencymin = threateventfrequency.min;
                var threateventfrequencymostlikely = threateventfrequency.most_likely;
                var threateventfrequencymax = threateventfrequency.max;
                var threateventfrequencyconfidence = threateventfrequency.confidence;
                var threateventfrequencyrationale = threateventfrequency.rationale;
                var vulnerability = data.vulnerability;
                var vulnerabilitymin = vulnerability.min;
                var vulnerabilitymostlikely = vulnerability.most_likely;
                var vulnerabilitymax = vulnerability.max;
                var vulnerabilityconfidence = vulnerability.confidence;
                var vulnerabilityrationale = vulnerability.rationale;
                var losseventfrequency = data.loss_event_frequency;
                var losseventfrequencymin = losseventfrequency.min;
                var losseventfrequencymostlikely = losseventfrequency.most_likely;
                var losseventfrequencymax = losseventfrequency.max;
                var losseventfrequencyconfidence = losseventfrequency.confidence;
                var losseventfrequencyrationale = losseventfrequency.rationale;
                var primaryloss = data.primary_loss;
                var primarylossmin = primaryloss.min;
                var primarylossmostlikely = primaryloss.most_likely;
                var primarylossmax = primaryloss.max;
                var primarylossconfidence = primaryloss.confidence;
                var primarylossrationale = primaryloss.rationale;
                var secondarylosseventfrequency = data.secondary_loss_event_frequency;
                var secondarylosseventfrequencymin = secondarylosseventfrequency.min;
                var secondarylosseventfrequencymostlikely = secondarylosseventfrequency.most_likely;
                var secondarylosseventfrequencymax = secondarylosseventfrequency.max;
                var secondarylosseventfrequencyconfidence = secondarylosseventfrequency.confidence;
                var secondarylosseventfrequencyrationale = secondarylosseventfrequency.rationale;
                var secondarylossmagnitude = data.secondary_loss_magnitude;
                var secondarylossmagnitudeproductivity = secondarylossmagnitude.productivity;
                var secondarylossmagnitudeproductivitymin = secondarylossmagnitudeproductivity.min;
                var secondarylossmagnitudeproductivitymostlikely = secondarylossmagnitudeproductivity.most_likely;
                var secondarylossmagnitudeproductivitymax = secondarylossmagnitudeproductivity.max;
                var secondarylossmagnitudeproductivityconfidence = secondarylossmagnitudeproductivity.confidence;
                var secondarylossmagnitudeproductivityrationale = secondarylossmagnitudeproductivity.rationale;
                var secondarylossmagnituderesponse = secondarylossmagnitude.response;
                var secondarylossmagnituderesponsemin = secondarylossmagnituderesponse.min;
                var secondarylossmagnituderesponsemostlikely = secondarylossmagnituderesponse.most_likely;
                var secondarylossmagnituderesponsemax = secondarylossmagnituderesponse.max;
                var secondarylossmagnituderesponseconfidence = secondarylossmagnituderesponse.confidence;
                var secondarylossmagnituderesponserationale = secondarylossmagnituderesponse.rationale;
                var secondarylossmagnitudereplacement = secondarylossmagnitude.replacement;
                var secondarylossmagnitudereplacementmin = secondarylossmagnitudereplacement.min;
                var secondarylossmagnitudereplacementmostlikely = secondarylossmagnitudereplacement.most_likely;
                var secondarylossmagnitudereplacementmax = secondarylossmagnitudereplacement.max;
                var secondarylossmagnitudereplacementconfidence = secondarylossmagnitudereplacement.confidence;
                var secondarylossmagnitudereplacementrationale = secondarylossmagnitudereplacement.rationale;
                var secondarylossmagnitudecompetitiveadvantage = secondarylossmagnitude.competitive_advantage;
                var secondarylossmagnitudecompetitiveadvantagemin = secondarylossmagnitudecompetitiveadvantage.min;
                var secondarylossmagnitudecompetitiveadvantagemostlikely = secondarylossmagnitudecompetitiveadvantage.most_likely;
                var secondarylossmagnitudecompetitiveadvantagemax = secondarylossmagnitudecompetitiveadvantage.max;
                var secondarylossmagnitudecompetitiveadvantageconfidence = secondarylossmagnitudecompetitiveadvantage.confidence;
                var secondarylossmagnitudecompetitiveadvantagerationale = secondarylossmagnitudecompetitiveadvantage.rationale;
                var secondarylossmagnitudefinesandjudgements = secondarylossmagnitude.fines_and_judgements;
                var secondarylossmagnitudefinesandjudgementsmin = secondarylossmagnitudefinesandjudgements.min;
                var secondarylossmagnitudefinesandjudgementsmostlikely = secondarylossmagnitudefinesandjudgements.most_likely;
                var secondarylossmagnitudefinesandjudgementsmax = secondarylossmagnitudefinesandjudgements.max;
                var secondarylossmagnitudefinesandjudgementsconfidence = secondarylossmagnitudefinesandjudgements.confidence;
                var secondarylossmagnitudefinesandjudgementsrationale = secondarylossmagnitudefinesandjudgements.rationale;
                var secondarylossmagnitudereputation = secondarylossmagnitude.reputation;
                var secondarylossmagnitudereputationmin = secondarylossmagnitudereputation.min;
                var secondarylossmagnitudereputationmostlikely = secondarylossmagnitudereputation.most_likely;
                var secondarylossmagnitudereputationmax = secondarylossmagnitudereputation.max;
                var secondarylossmagnitudereputationconfidence = secondarylossmagnitudereputation.confidence;
                var secondarylossmagnitudereputationrationale = secondarylossmagnitudereputation.rationale;
                var secondaryrisk = data.secondary_risk;
                var secondaryriskmin = secondaryrisk.min;
                var secondaryriskmostlikely = secondaryrisk.most_likely;
                var secondaryriskmax = secondaryrisk.max;
                var lossmagnitude = data.loss_magnitude;
                var lossmagnitudemin = lossmagnitude.min;
                var lossmagnitudemostlikely = lossmagnitude.most_likely;
                var lossmagnitudemax = lossmagnitude.max;
                var annuallossexposure = data.annual_loss_exposure;
                var annuallossexposuremin = annuallossexposure.min;
                var annuallossexposureaverage = annuallossexposure.average;
                var annuallossexposuremax = annuallossexposure.max;
                var last_updated = data.last_updated;

                // Insert values into the respective divs
                document.querySelector('.ai-recommendations-risk-details').innerHTML = sanitizeHTML(details);
                document.querySelector('.ai-recommendations-risk-mitigation').innerHTML = sanitizeHTML(mitigation);
                document.querySelector('.ai-recommendations-fair-risk-scenario').innerHTML = sanitizeHTML(risk_scenario);
                document.querySelector('.ai-recommendations-fair-assumptions').innerHTML = sanitizeHTML(assumptions);
                document.querySelector('.ai-recommendations-fair-contact-frequency-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(contactfrequencymin);
                document.querySelector('.ai-recommendations-fair-contact-frequency-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(contactfrequencymostlikely);
                document.querySelector('.ai-recommendations-fair-contact-frequency-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(contactfrequencymax);
                document.querySelector('.ai-recommendations-fair-contact-frequency-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(contactfrequencyconfidence);
                document.querySelector('.ai-recommendations-fair-contact-frequency-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(contactfrequencyrationale);
                document.querySelector('.ai-recommendations-fair-probability-of-action-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(probabilityofactionmin);
                document.querySelector('.ai-recommendations-fair-probability-of-action-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(probabilityofactionmostlikely);
                document.querySelector('.ai-recommendations-fair-probability-of-action-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(probabilityofactionmax);
                document.querySelector('.ai-recommendations-fair-probability-of-action-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(probabilityofactionconfidence);
                document.querySelector('.ai-recommendations-fair-probability-of-action-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(probabilityofactionrationale);
                document.querySelector('.ai-recommendations-fair-threat-capability-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(threatcapabilitymin);
                document.querySelector('.ai-recommendations-fair-threat-capability-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(threatcapabilitymostlikely);
                document.querySelector('.ai-recommendations-fair-threat-capability-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(threatcapabilitymax);
                document.querySelector('.ai-recommendations-fair-threat-capability-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(threatcapabilityconfidence);
                document.querySelector('.ai-recommendations-fair-threat-capability-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(threatcapabilityrationale);
                document.querySelector('.ai-recommendations-fair-resistance-strength-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(resistancestrengthmin);
                document.querySelector('.ai-recommendations-fair-resistance-strength-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(resistancestrengthmostlikely);
                document.querySelector('.ai-recommendations-fair-resistance-strength-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(resistancestrengthmax);
                document.querySelector('.ai-recommendations-fair-resistance-strength-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(resistancestrengthconfidence);
                document.querySelector('.ai-recommendations-fair-resistance-strength-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(resistancestrengthrationale);
                document.querySelector('.ai-recommendations-fair-threat-event-frequency-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(threateventfrequencymin);
                document.querySelector('.ai-recommendations-fair-threat-event-frequency-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(threateventfrequencymostlikely);
                document.querySelector('.ai-recommendations-fair-threat-event-frequency-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(threateventfrequencymax);
                document.querySelector('.ai-recommendations-fair-threat-event-frequency-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(threateventfrequencyconfidence);
                document.querySelector('.ai-recommendations-fair-threat-event-frequency-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(threateventfrequencyrationale);
                document.querySelector('.ai-recommendations-fair-vulnerability-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(vulnerabilitymin);
                document.querySelector('.ai-recommendations-fair-vulnerability-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(vulnerabilitymostlikely);
                document.querySelector('.ai-recommendations-fair-vulnerability-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(vulnerabilitymax);
                document.querySelector('.ai-recommendations-fair-vulnerability-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(vulnerabilityconfidence);
                document.querySelector('.ai-recommendations-fair-vulnerability-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(vulnerabilityrationale);
                document.querySelector('.ai-recommendations-fair-loss-event-frequency-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(losseventfrequencymin);
                document.querySelector('.ai-recommendations-fair-loss-event-frequency-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(losseventfrequencymostlikely);
                document.querySelector('.ai-recommendations-fair-loss-event-frequency-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(losseventfrequencymax);
                document.querySelector('.ai-recommendations-fair-loss-event-frequency-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(losseventfrequencyconfidence);
                document.querySelector('.ai-recommendations-fair-loss-event-frequency-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(losseventfrequencyrationale);
                document.querySelector('.ai-recommendations-fair-primary-loss-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(primarylossmin);
                document.querySelector('.ai-recommendations-fair-primary-loss-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(primarylossmostlikely);
                document.querySelector('.ai-recommendations-fair-primary-loss-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(primarylossmax);
                document.querySelector('.ai-recommendations-fair-primary-loss-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(primarylossconfidence);
                document.querySelector('.ai-recommendations-fair-primary-loss-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(primarylossrationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-event-frequency-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylosseventfrequencymin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-event-frequency-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylosseventfrequencymostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-event-frequency-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylosseventfrequencymax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-event-frequency-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylosseventfrequencyconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-event-frequency-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylosseventfrequencyrationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-productivity-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudeproductivitymin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-productivity-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudeproductivitymostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-productivity-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudeproductivitymax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-productivity-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudeproductivityconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-productivity-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudeproductivityrationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-response-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnituderesponsemin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-response-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnituderesponsemostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-response-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnituderesponsemax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-response-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnituderesponseconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-response-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnituderesponserationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-replacement-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereplacementmin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-replacement-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereplacementmostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-replacement-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereplacementmax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-replacement-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereplacementconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-replacement-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereplacementrationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-competitive-advantage-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudecompetitiveadvantagemin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-competitive-advantage-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudecompetitiveadvantagemostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-competitive-advantage-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudecompetitiveadvantagemax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-competitive-advantage-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudecompetitiveadvantageconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-competitive-advantage-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudecompetitiveadvantagerationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-fines-and-judgements-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudefinesandjudgementsmin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-fines-and-judgements-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudefinesandjudgementsmostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-fines-and-judgements-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudefinesandjudgementsmax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-fines-and-judgements-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudefinesandjudgementsconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-fines-and-judgements-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudefinesandjudgementsrationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-reputation-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereputationmin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-reputation-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereputationmostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-reputation-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereputationmax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-reputation-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereputationconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-reputation-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereputationrationale);
                document.querySelector('.ai-recommendations-fair-secondary-risk-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondaryriskmin);
                document.querySelector('.ai-recommendations-fair-secondary-risk-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondaryriskmostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-risk-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondaryriskmax);
                document.querySelector('.ai-recommendations-fair-loss-magnitude-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(lossmagnitudemin);
                document.querySelector('.ai-recommendations-fair-loss-magnitude-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(lossmagnitudemostlikely);
                document.querySelector('.ai-recommendations-fair-loss-magnitude-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(lossmagnitudemax);
                document.querySelector('.ai-recommendations-fair-annual-loss-exposure-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(annuallossexposuremin);
                document.querySelector('.ai-recommendations-fair-annual-loss-exposure-average').innerHTML = "<strong>Average:&nbsp;</strong>"+sanitizeHTML(annuallossexposureaverage);
                document.querySelector('.ai-recommendations-fair-annual-loss-exposure-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(annuallossexposuremax);
                document.querySelector('.ai-recommendations-risk-last-updated').textContent = last_updated; // This one doesn't need HTML

                var modal = $('#modal-ai-recommendations-risk');
                $(modal).modal('show');
            },
            complete: function(){
                $.unblockUI();
            }
        });
    });

    $('body').on('click', '.refresh-recommendations-risk', function(e){
        e.preventDefault();
        var risk_id  = $(this).attr('data-id');

        // Hide the modal
        var modal = $('#modal-ai-recommendations-risk');
        $(modal).modal('hide');

        // Show spinner before API call
        $.blockUI({message:'<i class="fa fa-spinner fa-spin" style="font-size:24px"></i>', baseZ:'10001'});

        $.ajax({
            url: BASE_URL + '/api/v2/ai/recommendations/risk?risk_id=' + risk_id + '&refresh=true',
            type: 'GET',
            dataType: 'json',
            success : function (res){
                var data = res.data;
                var details = data.details;
                var mitigation = data.mitigation;
                var risk_scenario = data.risk_scenario;
                var assumptions = data.assumptions;
                var contactfrequency = data.contact_frequency;
                var contactfrequencymin = contactfrequency.min;
                var contactfrequencymostlikely = contactfrequency.most_likely;
                var contactfrequencymax = contactfrequency.max;
                var contactfrequencyconfidence = contactfrequency.confidence;
                var contactfrequencyrationale = contactfrequency.rationale;
                var probabilityofaction = data.probability_of_action;
                var probabilityofactionmin = probabilityofaction.min;
                var probabilityofactionmostlikely = probabilityofaction.most_likely;
                var probabilityofactionmax = probabilityofaction.max;
                var probabilityofactionconfidence = probabilityofaction.confidence;
                var probabilityofactionrationale = probabilityofaction.rationale;
                var threatcapability = data.threat_capability;
                var threatcapabilitymin = threatcapability.min;
                var threatcapabilitymostlikely = threatcapability.most_likely;
                var threatcapabilitymax = threatcapability.max;
                var threatcapabilityconfidence = threatcapability.confidence;
                var threatcapabilityrationale = threatcapability.rationale;
                var resistancestrength = data.resistance_strength;
                var resistancestrengthmin = resistancestrength.min;
                var resistancestrengthmostlikely = resistancestrength.most_likely;
                var resistancestrengthmax = resistancestrength.max;
                var resistancestrengthconfidence = resistancestrength.confidence;
                var resistancestrengthrationale = resistancestrength.rationale;
                var threateventfrequency = data.threat_event_frequency;
                var threateventfrequencymin = threateventfrequency.min;
                var threateventfrequencymostlikely = threateventfrequency.most_likely;
                var threateventfrequencymax = threateventfrequency.max;
                var threateventfrequencyconfidence = threateventfrequency.confidence;
                var threateventfrequencyrationale = threateventfrequency.rationale;
                var vulnerability = data.vulnerability;
                var vulnerabilitymin = vulnerability.min;
                var vulnerabilitymostlikely = vulnerability.most_likely;
                var vulnerabilitymax = vulnerability.max;
                var vulnerabilityconfidence = vulnerability.confidence;
                var vulnerabilityrationale = vulnerability.rationale;
                var losseventfrequency = data.loss_event_frequency;
                var losseventfrequencymin = losseventfrequency.min;
                var losseventfrequencymostlikely = losseventfrequency.most_likely;
                var losseventfrequencymax = losseventfrequency.max;
                var losseventfrequencyconfidence = losseventfrequency.confidence;
                var losseventfrequencyrationale = losseventfrequency.rationale;
                var primaryloss = data.primary_loss;
                var primarylossmin = primaryloss.min;
                var primarylossmostlikely = primaryloss.most_likely;
                var primarylossmax = primaryloss.max;
                var primarylossconfidence = primaryloss.confidence;
                var primarylossrationale = primaryloss.rationale;
                var secondarylosseventfrequency = data.secondary_loss_event_frequency;
                var secondarylosseventfrequencymin = secondarylosseventfrequency.min;
                var secondarylosseventfrequencymostlikely = secondarylosseventfrequency.most_likely;
                var secondarylosseventfrequencymax = secondarylosseventfrequency.max;
                var secondarylosseventfrequencyconfidence = secondarylosseventfrequency.confidence;
                var secondarylosseventfrequencyrationale = secondarylosseventfrequency.rationale;
                var secondarylossmagnitude = data.secondary_loss_magnitude;
                var secondarylossmagnitudeproductivity = secondarylossmagnitude.productivity;
                var secondarylossmagnitudeproductivitymin = secondarylossmagnitudeproductivity.min;
                var secondarylossmagnitudeproductivitymostlikely = secondarylossmagnitudeproductivity.most_likely;
                var secondarylossmagnitudeproductivitymax = secondarylossmagnitudeproductivity.max;
                var secondarylossmagnitudeproductivityconfidence = secondarylossmagnitudeproductivity.confidence;
                var secondarylossmagnitudeproductivityrationale = secondarylossmagnitudeproductivity.rationale;
                var secondarylossmagnituderesponse = secondarylossmagnitude.response;
                var secondarylossmagnituderesponsemin = secondarylossmagnituderesponse.min;
                var secondarylossmagnituderesponsemostlikely = secondarylossmagnituderesponse.most_likely;
                var secondarylossmagnituderesponsemax = secondarylossmagnituderesponse.max;
                var secondarylossmagnituderesponseconfidence = secondarylossmagnituderesponse.confidence;
                var secondarylossmagnituderesponserationale = secondarylossmagnituderesponse.rationale;
                var secondarylossmagnitudereplacement = secondarylossmagnitude.replacement;
                var secondarylossmagnitudereplacementmin = secondarylossmagnitudereplacement.min;
                var secondarylossmagnitudereplacementmostlikely = secondarylossmagnitudereplacement.most_likely;
                var secondarylossmagnitudereplacementmax = secondarylossmagnitudereplacement.max;
                var secondarylossmagnitudereplacementconfidence = secondarylossmagnitudereplacement.confidence;
                var secondarylossmagnitudereplacementrationale = secondarylossmagnitudereplacement.rationale;
                var secondarylossmagnitudecompetitiveadvantage = secondarylossmagnitude.competitive_advantage;
                var secondarylossmagnitudecompetitiveadvantagemin = secondarylossmagnitudecompetitiveadvantage.min;
                var secondarylossmagnitudecompetitiveadvantagemostlikely = secondarylossmagnitudecompetitiveadvantage.most_likely;
                var secondarylossmagnitudecompetitiveadvantagemax = secondarylossmagnitudecompetitiveadvantage.max;
                var secondarylossmagnitudecompetitiveadvantageconfidence = secondarylossmagnitudecompetitiveadvantage.confidence;
                var secondarylossmagnitudecompetitiveadvantagerationale = secondarylossmagnitudecompetitiveadvantage.rationale;
                var secondarylossmagnitudefinesandjudgements = secondarylossmagnitude.fines_and_judgements;
                var secondarylossmagnitudefinesandjudgementsmin = secondarylossmagnitudefinesandjudgements.min;
                var secondarylossmagnitudefinesandjudgementsmostlikely = secondarylossmagnitudefinesandjudgements.most_likely;
                var secondarylossmagnitudefinesandjudgementsmax = secondarylossmagnitudefinesandjudgements.max;
                var secondarylossmagnitudefinesandjudgementsconfidence = secondarylossmagnitudefinesandjudgements.confidence;
                var secondarylossmagnitudefinesandjudgementsrationale = secondarylossmagnitudefinesandjudgements.rationale;
                var secondarylossmagnitudereputation = secondarylossmagnitude.reputation;
                var secondarylossmagnitudereputationmin = secondarylossmagnitudereputation.min;
                var secondarylossmagnitudereputationmostlikely = secondarylossmagnitudereputation.most_likely;
                var secondarylossmagnitudereputationmax = secondarylossmagnitudereputation.max;
                var secondarylossmagnitudereputationconfidence = secondarylossmagnitudereputation.confidence;
                var secondarylossmagnitudereputationrationale = secondarylossmagnitudereputation.rationale;
                var secondaryrisk = data.secondary_risk;
                var secondaryriskmin = secondaryrisk.min;
                var secondaryriskmostlikely = secondaryrisk.most_likely;
                var secondaryriskmax = secondaryrisk.max;
                var lossmagnitude = data.loss_magnitude;
                var lossmagnitudemin = lossmagnitude.min;
                var lossmagnitudemostlikely = lossmagnitude.most_likely;
                var lossmagnitudemax = lossmagnitude.max;
                var annuallossexposure = data.annual_loss_exposure;
                var annuallossexposuremin = annuallossexposure.min;
                var annuallossexposureaverage = annuallossexposure.average;
                var annuallossexposuremax = annuallossexposure.max;
                var last_updated = data.last_updated;

                // Insert values into the respective divs
                document.querySelector('.ai-recommendations-risk-details').innerHTML = sanitizeHTML(details);
                document.querySelector('.ai-recommendations-risk-mitigation').innerHTML = sanitizeHTML(mitigation);
                document.querySelector('.ai-recommendations-fair-risk-scenario').innerHTML = sanitizeHTML(risk_scenario);
                document.querySelector('.ai-recommendations-fair-assumptions').innerHTML = sanitizeHTML(assumptions);
                document.querySelector('.ai-recommendations-fair-contact-frequency-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(contactfrequencymin);
                document.querySelector('.ai-recommendations-fair-contact-frequency-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(contactfrequencymostlikely);
                document.querySelector('.ai-recommendations-fair-contact-frequency-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(contactfrequencymax);
                document.querySelector('.ai-recommendations-fair-contact-frequency-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(contactfrequencyconfidence);
                document.querySelector('.ai-recommendations-fair-contact-frequency-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(contactfrequencyrationale);
                document.querySelector('.ai-recommendations-fair-probability-of-action-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(probabilityofactionmin);
                document.querySelector('.ai-recommendations-fair-probability-of-action-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(probabilityofactionmostlikely);
                document.querySelector('.ai-recommendations-fair-probability-of-action-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(probabilityofactionmax);
                document.querySelector('.ai-recommendations-fair-probability-of-action-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(probabilityofactionconfidence);
                document.querySelector('.ai-recommendations-fair-probability-of-action-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(probabilityofactionrationale);
                document.querySelector('.ai-recommendations-fair-threat-capability-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(threatcapabilitymin);
                document.querySelector('.ai-recommendations-fair-threat-capability-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(threatcapabilitymostlikely);
                document.querySelector('.ai-recommendations-fair-threat-capability-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(threatcapabilitymax);
                document.querySelector('.ai-recommendations-fair-threat-capability-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(threatcapabilityconfidence);
                document.querySelector('.ai-recommendations-fair-threat-capability-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(threatcapabilityrationale);
                document.querySelector('.ai-recommendations-fair-resistance-strength-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(resistancestrengthmin);
                document.querySelector('.ai-recommendations-fair-resistance-strength-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(resistancestrengthmostlikely);
                document.querySelector('.ai-recommendations-fair-resistance-strength-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(resistancestrengthmax);
                document.querySelector('.ai-recommendations-fair-resistance-strength-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(resistancestrengthconfidence);
                document.querySelector('.ai-recommendations-fair-resistance-strength-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(resistancestrengthrationale);
                document.querySelector('.ai-recommendations-fair-threat-event-frequency-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(threateventfrequencymin);
                document.querySelector('.ai-recommendations-fair-threat-event-frequency-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(threateventfrequencymostlikely);
                document.querySelector('.ai-recommendations-fair-threat-event-frequency-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(threateventfrequencymax);
                document.querySelector('.ai-recommendations-fair-threat-event-frequency-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(threateventfrequencyconfidence);
                document.querySelector('.ai-recommendations-fair-threat-event-frequency-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(threateventfrequencyrationale);
                document.querySelector('.ai-recommendations-fair-vulnerability-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(vulnerabilitymin);
                document.querySelector('.ai-recommendations-fair-vulnerability-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(vulnerabilitymostlikely);
                document.querySelector('.ai-recommendations-fair-vulnerability-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(vulnerabilitymax);
                document.querySelector('.ai-recommendations-fair-vulnerability-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(vulnerabilityconfidence);
                document.querySelector('.ai-recommendations-fair-vulnerability-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(vulnerabilityrationale);
                document.querySelector('.ai-recommendations-fair-loss-event-frequency-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(losseventfrequencymin);
                document.querySelector('.ai-recommendations-fair-loss-event-frequency-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(losseventfrequencymostlikely);
                document.querySelector('.ai-recommendations-fair-loss-event-frequency-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(losseventfrequencymax);
                document.querySelector('.ai-recommendations-fair-loss-event-frequency-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(losseventfrequencyconfidence);
                document.querySelector('.ai-recommendations-fair-loss-event-frequency-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(losseventfrequencyrationale);
                document.querySelector('.ai-recommendations-fair-primary-loss-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(primarylossmin);
                document.querySelector('.ai-recommendations-fair-primary-loss-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(primarylossmostlikely);
                document.querySelector('.ai-recommendations-fair-primary-loss-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(primarylossmax);
                document.querySelector('.ai-recommendations-fair-primary-loss-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(primarylossconfidence);
                document.querySelector('.ai-recommendations-fair-primary-loss-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(primarylossrationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-event-frequency-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylosseventfrequencymin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-event-frequency-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylosseventfrequencymostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-event-frequency-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylosseventfrequencymax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-event-frequency-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylosseventfrequencyconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-event-frequency-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylosseventfrequencyrationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-productivity-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudeproductivitymin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-productivity-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudeproductivitymostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-productivity-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudeproductivitymax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-productivity-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudeproductivityconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-productivity-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudeproductivityrationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-response-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnituderesponsemin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-response-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnituderesponsemostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-response-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnituderesponsemax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-response-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnituderesponseconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-response-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnituderesponserationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-replacement-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereplacementmin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-replacement-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereplacementmostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-replacement-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereplacementmax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-replacement-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereplacementconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-replacement-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereplacementrationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-competitive-advantage-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudecompetitiveadvantagemin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-competitive-advantage-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudecompetitiveadvantagemostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-competitive-advantage-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudecompetitiveadvantagemax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-competitive-advantage-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudecompetitiveadvantageconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-competitive-advantage-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudecompetitiveadvantagerationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-fines-and-judgements-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudefinesandjudgementsmin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-fines-and-judgements-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudefinesandjudgementsmostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-fines-and-judgements-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudefinesandjudgementsmax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-fines-and-judgements-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudefinesandjudgementsconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-fines-and-judgements-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudefinesandjudgementsrationale);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-reputation-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereputationmin);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-reputation-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereputationmostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-reputation-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereputationmax);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-reputation-confidence').innerHTML = "<strong>Confidence:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereputationconfidence);
                document.querySelector('.ai-recommendations-fair-secondary-loss-magnitude-reputation-rationale').innerHTML = "<strong>Rationale:&nbsp;</strong>"+sanitizeHTML(secondarylossmagnitudereputationrationale);
                document.querySelector('.ai-recommendations-fair-secondary-risk-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(secondaryriskmin);
                document.querySelector('.ai-recommendations-fair-secondary-risk-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(secondaryriskmostlikely);
                document.querySelector('.ai-recommendations-fair-secondary-risk-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(secondaryriskmax);
                document.querySelector('.ai-recommendations-fair-loss-magnitude-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(lossmagnitudemin);
                document.querySelector('.ai-recommendations-fair-loss-magnitude-most-likely').innerHTML = "<strong>Most Likely:&nbsp;</strong>"+sanitizeHTML(lossmagnitudemostlikely);
                document.querySelector('.ai-recommendations-fair-loss-magnitude-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(lossmagnitudemax);
                document.querySelector('.ai-recommendations-fair-annual-loss-exposure-min').innerHTML = "<strong>Minimum:&nbsp;</strong>"+sanitizeHTML(annuallossexposuremin);
                document.querySelector('.ai-recommendations-fair-annual-loss-exposure-average').innerHTML = "<strong>Average:&nbsp;</strong>"+sanitizeHTML(annuallossexposureaverage);
                document.querySelector('.ai-recommendations-fair-annual-loss-exposure-max').innerHTML = "<strong>Maximum:&nbsp;</strong>"+sanitizeHTML(annuallossexposuremax);
                document.querySelector('.ai-recommendations-risk-last-updated').textContent = last_updated; // This one doesn't need HTML
            },
            complete: function(){
                $.unblockUI();

                // Show the modal again
                $(modal).modal('show');
            }
        });
    });

    /**************** End get AI risk recommendations **********/

    // If there're template tabs we have to separately initialize the WYSIWYG editors
    if ($("#template_group_id").length > 0) {
        // Since tinymce stores the editor instances indexed by the textarea's id we have to make sure it's unique(which it is NOT by default)
        // so we're appending the template's id to the textarea's ID to make it unique 

        $("[name='assessment']").each(function() {
            let template_group_id = $(this).closest('form').find('#template_group_id').val();
            $(this).attr('id', 'assessment_' + template_group_id);
            init_minimun_editor("#assessment_" + template_group_id);
        });

        $("[name='notes']").each(function() {
            let template_group_id = $(this).closest('form').find('#template_group_id').val();
            $(this).attr('id', 'notes_' + template_group_id);
            init_minimun_editor("#notes_" + template_group_id);
        });

    } else {
        // init tinyMCE WYSIWYG editor
        init_minimun_editor("#tab-content-container [name=assessment]");
        init_minimun_editor("#tab-content-container [name=notes]");
    }
})
   