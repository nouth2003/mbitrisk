/* P6.4b — deferred CE hydration (render first, compute later).
 * P6.4e — guard layer: render always, guard controls behavior only.
 * P6.5 — incremental delta compute on CE interaction. */
(function ($) {
    'use strict';

    var inflight = {};
    var deltaTimers = {};
    var deltaInflight = {};
    var hydratedSectionKeys = {};

    function readPlaceholderData($el, name) {
        if (!$el || !$el.length) {
            return '';
        }
        var fromAttr = $el.attr('data-' + name);
        if (fromAttr !== undefined && fromAttr !== null && fromAttr !== '') {
            return String(fromAttr);
        }
        var camel = name.replace(/-([a-z])/g, function (_, c) {
            return c.toUpperCase();
        });
        var cached = $el.data(camel);
        if (cached !== undefined && cached !== null && cached !== '') {
            return String(cached);
        }
        return '';
    }

    function markHydrateLoadingFailed($root, message) {
        if (!$root || !$root.length) {
            return;
        }
        $root.find('.ce-hydrate-loading').text(message || 'Unable to load.');
    }

    function findLivePlaceholder(section, riskId, tab, action, mode, $scope) {
        section = section || 'summary';
        $scope = $scope && $scope.length ? $scope : $(document);
        var $found = $scope.find('.ce-hydrate-placeholder').filter(function () {
            var $el = $(this);
            var elSection = readPlaceholderData($el, 'ce-hydrate') || 'summary';
            if (elSection !== section) {
                return false;
            }
            if (action) {
                var elAction = readPlaceholderData($el, 'ce-action');
                if (elAction && elAction !== action) {
                    return false;
                }
            }
            if (mode) {
                var elMode = readPlaceholderData($el, 'ce-mode') || 'view';
                if (elMode !== mode) {
                    return false;
                }
            }
            if (riskId) {
                var elRisk = readPlaceholderData($el, 'risk-id');
                if (elRisk && String(elRisk) !== String(riskId)) {
                    return false;
                }
            }
            if (tab) {
                var elTab = readPlaceholderData($el, 'ce-tab');
                if (elTab && elTab !== tab) {
                    return false;
                }
            }
            return true;
        });
        return $found.first();
    }

    function parseHydrateAjaxResponse(xhr) {
        var raw = xhr && xhr.responseText != null ? xhr.responseText : '';
        if (!raw) {
            return null;
        }
        try {
            return JSON.parse(raw);
        } catch (ignore) {
            return null;
        }
    }

    function applyHydrateHtml(ctx) {
        var res = ctx.res;
        var data = res && res.data ? res.data : res;
        if (!data || !data.html) {
            markHydrateLoadingFailed(ctx.$scope || ctx.$placeholder, 'Unable to load.');
            return false;
        }

        var $scope = ctx.$scope && ctx.$scope.length ? ctx.$scope : $('.risk-details').first();
        var $pane = ctx.$pane && ctx.$pane.length
            ? ctx.$pane
            : (ctx.$placeholder && ctx.$placeholder.length
                ? ctx.$placeholder.closest('#mitigation, #target_risk')
                : $());
        var $target = ctx.$placeholder && ctx.$placeholder.length
            ? ctx.$placeholder
            : findLivePlaceholder(ctx.section, ctx.riskId, ctx.tab, ctx.action, ctx.mode, $scope);

        if ($target.length && $target[0] && !document.contains($target[0])) {
            $target = findLivePlaceholder(ctx.section, ctx.riskId, ctx.tab, ctx.action, ctx.mode, $scope);
        }

        if ($target.length) {
            $target.replaceWith(data.html);
        } else if (ctx.section === 'summary' && ctx.$summaryTop && ctx.$summaryTop.length) {
            ctx.$summaryTop.replaceWith(data.html);
        } else if (ctx.section === 'summary') {
            var $summaryTop = $pane.find('.mitigation-ce-summary-top, .target-ce-summary-top').first();
            if ($summaryTop.length) {
                $summaryTop.replaceWith(data.html);
            } else {
                markHydrateLoadingFailed($scope, 'Unable to load.');
                return false;
            }
        } else {
            var $mount = $pane.find('.ce-tab-hydrate-mount').first();
            if ($mount.length) {
                $mount.html(data.html);
            } else {
                markHydrateLoadingFailed($scope, 'Unable to load.');
                return false;
            }
        }

        if ($pane.length) {
            $pane.data('ce-summary-hydrated', true);
            $pane.data('ce-tab-hydrated', true);
        }

        syncGuardFromHydration($scope, data, ctx.domHash || '');
        if (typeof window.initMitigationControlSelects === 'function') {
            window.initMitigationControlSelects($scope);
        }
        markSectionHydrated(
            ctx.section || 'summary',
            ctx.riskId || '',
            ctx.tab || '',
            ctx.action || '',
            ctx.mode || 'view'
        );
        notifyPostHydration($scope, data, $pane);
        return true;
    }

    function hydrationSectionKey(section, riskId, tab, action, mode) {
        return (section || 'summary') + ':' + (action || '') + ':' + (mode || 'view') + ':'
            + (riskId || '') + ':' + (tab || '');
    }

    function isSectionHydrated(section, riskId, tab, action, mode) {
        return !!hydratedSectionKeys[hydrationSectionKey(section, riskId, tab, action, mode)];
    }

    function markSectionHydrated(section, riskId, tab, action, mode) {
        hydratedSectionKeys[hydrationSectionKey(section, riskId, tab, action, mode)] = true;
    }

    function ceGuardDebugEnabled() {
        try {
            return localStorage.getItem('ce_debug_guard') === '1';
        } catch (e) {
            return false;
        }
    }

    function ceGuardDebug(label, payload) {
        if (!ceGuardDebugEnabled()) {
            return;
        }
        console.info('[CE guard]', label, payload || '');
    }

    function normalizeGuardState(state) {
        if (!state || typeof state !== 'object') {
            return {
                can_edit: true,
                user_can_edit: true,
                controls_readonly: false,
                controls_locked: false,
                controls_approval_locked: false,
                lifecycle_phase: 'current',
                panels: { summary: true, controls: true, mitigation: true, target: true }
            };
        }

        return {
            can_edit: state.can_edit !== false && state.can_edit !== 0 && state.can_edit !== '0',
            user_can_edit: state.user_can_edit !== false && state.user_can_edit !== 0 && state.user_can_edit !== '0',
            controls_readonly: !!(state.controls_readonly),
            controls_locked: !!(state.controls_locked || state.controls_approval_locked),
            controls_approval_locked: !!(state.controls_approval_locked || state.controls_locked),
            lifecycle_phase: state.lifecycle_phase || (state.status === 'planned' ? 'planned' : 'current'),
            sync_path: state.sync_path || '',
            reason: state.reason || null,
            panels: state.panels || { summary: true, controls: true, mitigation: true, target: true }
        };
    }
    window.normalizeGuardState = normalizeGuardState;

    /**
     * Resolve hydration mode for a tab pane. Edit signals on the active pane win over
     * #ce-root (which may reflect a deferred inactive tab placeholder).
     */
    function detectHydrationPaneMode($pane) {
        if (!$pane || !$pane.length) {
            return 'view';
        }

        if ($pane.find('.ce-hydrate-placeholder[data-ce-mode="edit"]').length) {
            return 'edit';
        }
        if ($pane.find('.mitigation-ce-unified-panel[data-mode="edit"]').length) {
            return 'edit';
        }
        if ($pane.find('.risk-flow-lia-panel--edit').length) {
            return 'edit';
        }
        if ($pane.closest('form').find('button[name=update_mitigation], button[name=update_target_risk]').length) {
            return 'edit';
        }

        var $scope = $pane.closest('.risk-details');
        var $root = $scope.find('#ce-root').first();
        if ($root.length && $root.attr('data-ce-mode')) {
            return String($root.attr('data-ce-mode'));
        }

        return 'view';
    }

    function resolveRiskDisplayId($scope) {
        $scope = $scope && $scope.length ? $scope : $('.risk-details').first();
        var riskId = parseInt($scope.find('input.risk_id').first().val() || 0, 10);
        if (!riskId) {
            riskId = parseInt($('#risk-view-display-id').val() || 0, 10);
        }
        if (!riskId) {
            var $root = $scope.find('#ce-root').first();
            riskId = parseInt($root.attr('data-risk-id') || 0, 10);
        }
        return riskId;
    }

    function notifyPostHydration($scope, data, $pane) {
        document.dispatchEvent(new CustomEvent('ce:hydrated', { detail: data || {}, bubbles: true }));
        if (typeof window.ceAiDecisionPanelInit === 'function') {
            window.ceAiDecisionPanelInit($pane && $pane.length ? $pane : $scope);
        }
    }

    function panelUrl(section, $el) {
        var $scope = $el.closest('.risk-details');
        var riskId = readPlaceholderData($el, 'risk-id') || resolveRiskDisplayId($scope);
        var tab = readPlaceholderData($el, 'ce-tab');
        if (!tab) {
            var $pane = $el.closest('#mitigation, #target_risk');
            tab = $pane.attr('id') === 'target_risk' ? 'target_risk' : 'mitigation';
        }
        var mode = readPlaceholderData($el, 'ce-mode') || 'view';
        var status = readPlaceholderData($el, 'ce-status') || (tab === 'target_risk' ? 'planned' : 'current');
        var action = readPlaceholderData($el, 'ce-action');
        var base = (typeof BASE_URL !== 'undefined' ? BASE_URL : '') + '/api/management/risk/ce/hydrate-panel';
        var q = '?risk_id=' + encodeURIComponent(riskId)
            + '&section=' + encodeURIComponent(section || 'summary')
            + '&tab=' + encodeURIComponent(tab)
            + '&mode=' + encodeURIComponent(mode)
            + '&status=' + encodeURIComponent(status);
        if (action) {
            q += '&action=' + encodeURIComponent(action);
        }
        return base + q;
    }

    function applyGuardState($scope, rawState) {
        var state = normalizeGuardState(rawState);
        if (!$scope || !$scope.length) {
            return state;
        }

        var canEdit = state.can_edit ? '1' : '0';
        var userCanEdit = state.user_can_edit ? '1' : '0';
        var readonly = state.controls_readonly ? '1' : '0';
        var locked = state.controls_locked ? '1' : '0';
        var lifecycle = state.lifecycle_phase || 'current';

        $scope.find('.mitigation-ce-unified-panel').each(function () {
            var $panel = $(this);
            var mode = $panel.attr('data-mode') || 'view';
            var panelReadonly = $panel.attr('data-controls-readonly');
            var panelLocked = $panel.attr('data-controls-approval-locked');
            $panel.attr({
                'data-can-edit': canEdit,
                'data-user-can-edit': userCanEdit,
                'data-controls-readonly': readonly,
                'data-controls-approval-locked': locked,
                'data-lifecycle-phase': lifecycle
            });
            $panel.data({
                canEdit: canEdit === '1' ? 1 : 0,
                userCanEdit: userCanEdit === '1' ? 1 : 0,
                controlsReadonly: readonly === '1' ? 1 : 0,
                controlsApprovalLocked: locked === '1' ? 1 : 0
            });
            if (panelReadonly === undefined || panelReadonly === null || panelReadonly === '') {
                panelReadonly = readonly;
            }
            if (panelLocked === undefined || panelLocked === null || panelLocked === '') {
                panelLocked = locked;
            }
            var ceEditable = userCanEdit === '1' && mode === 'edit'
                && panelLocked !== '1' && panelReadonly !== '1';

            $panel.attr('data-can-edit-ce', ceEditable ? '1' : '0');
            $panel.data('canEditCe', ceEditable ? 1 : 0);

            $panel.toggleClass('mitigation-ce-readonly-panel', readonly === '1');
            $panel.toggleClass('mitigation-ce-guard-readonly', !ceEditable);
            $panel.toggleClass('mitigation-ce-guard-locked', locked === '1');

            $panel.find('.mitigation-ce-link-controls').each(function () {
                var $link = $(this);
                var linkDisabled = locked === '1' || readonly === '1' || userCanEdit !== '1';
                $link.attr('data-guard-disabled', linkDisabled ? '1' : '0');
                $link.toggleClass('mitigation-ce-guard-disabled', linkDisabled);
                $link.find('select.mitigation_controls, select.target_controls').prop('disabled', linkDisabled);
            });

            $panel.find('input.mitigation-ce-input, select.mitigation-ce-level-select').each(function () {
                var $el = $(this);
                var $row = $el.closest('tr.mitigation-ce-data-row');
                var rowBlocked = $row.data('control-source') === 'current'
                    && ($panel.attr('data-tab-context') || '') === 'target_risk';
                $el.prop('disabled', !ceEditable || rowBlocked);
            });
        });

        ceGuardDebug('apply', {
            lifecycle: lifecycle,
            can_edit: canEdit,
            user_can_edit: userCanEdit,
            readonly: readonly,
            locked: locked
        });

        return state;
    }

    function applyPanelPermissions($scope, state) {
        return applyGuardState($scope, state);
    }

    function updateLockNotices($scope, state) {
        if (!state) {
            return;
        }
        var normalized = normalizeGuardState(state);
        var locked = normalized.controls_locked;
        $scope.find('.mitigation-ce-unified-panel').each(function () {
            var $panel = $(this);
            var $notice = $panel.find('.mitigation-ce-approval-lock-notice').first();
            if (locked) {
                if (!$notice.length) {
                    $panel.find('h5.h6').first().before(
                        '<div class="alert alert-warning border small py-2 mb-2 mitigation-ce-approval-lock-notice">'
                        + '<i class="fa fa-lock text-warning me-1" aria-hidden="true"></i>'
                        + '<span>Current controls are locked after review-cycle approval.</span></div>'
                    );
                }
            } else {
                $notice.remove();
            }
        });
    }

    function syncGuardFromHydration($scope, data, domHash) {
        if (!data || !data.state) {
            ceGuardDebug('missing state → soft reconcile');
            if (typeof window.ceSoftReconcile === 'function') {
                window.ceSoftReconcile($scope);
            }
            return;
        }

        var state = applyGuardState($scope, data.state);
        updateLockNotices($scope, state);

        if (data.guard_hash) {
            updateCeRootState($scope, data.guard_hash, data.risk_id, state);
            if (domHash && domHash !== data.guard_hash) {
                ceGuardDebug('hash sync', { from: domHash, to: data.guard_hash });
            }
        }

        $scope.find('.mitigation-ce-unified-panel').each(function () {
            $(this).trigger('ce:state-reconciled', [state]);
        });
    }

    function hydratePlaceholder($placeholder) {
        if (!$placeholder.length) {
            return $.Deferred().resolve().promise();
        }

        var section = readPlaceholderData($placeholder, 'ce-hydrate') || 'summary';
        var riskId = readPlaceholderData($placeholder, 'risk-id');
        var tab = readPlaceholderData($placeholder, 'ce-tab');
        var action = readPlaceholderData($placeholder, 'ce-action') || '';
        var mode = readPlaceholderData($placeholder, 'ce-mode') || 'view';
        var key = hydrationSectionKey(section, riskId, tab, action, mode);
        var stillLoading = $placeholder.find('.ce-hydrate-loading').length > 0;

        if ($placeholder.data('ce-hydrated') || (isSectionHydrated(section, riskId, tab, action, mode) && !stillLoading)) {
            return $.Deferred().resolve().promise();
        }

        if (inflight[key]) {
            return inflight[key];
        }

        var domHash = readGuardHash($placeholder);
        var $scope = $placeholder.closest('.risk-details');
        var $pane = $placeholder.closest('#mitigation, #target_risk');
        var url = panelUrl(section, $placeholder);

        inflight[key] = $.ajax({
            type: 'GET',
            url: url,
            dataType: 'text',
            cache: false
        }).done(function (raw, textStatus, xhr) {
            var res = parseHydrateAjaxResponse(xhr);
            if (!res) {
                markHydrateLoadingFailed($placeholder, 'Unable to load.');
                return;
            }

            var applied = applyHydrateHtml({
                res: res,
                section: section,
                riskId: riskId,
                tab: tab,
                action: action,
                mode: mode,
                $placeholder: $placeholder,
                $scope: $scope,
                $pane: $pane,
                domHash: domHash
            });
            if (applied) {
                $placeholder.data('ce-hydrated', true);
                markSectionHydrated(section, riskId, tab, action, mode);
            }
        }).fail(function (xhr) {
            var res = parseHydrateAjaxResponse(xhr);
            if (res && applyHydrateHtml({
                res: res,
                section: section,
                riskId: riskId,
                tab: tab,
                action: action,
                mode: mode,
                $placeholder: $placeholder,
                $scope: $scope,
                $pane: $pane,
                domHash: domHash
            })) {
                $placeholder.data('ce-hydrated', true);
                markSectionHydrated(section, riskId, tab, action, mode);
                return;
            }
            var msg = 'Unable to load.';
            if (xhr && xhr.status) {
                msg += ' (' + xhr.status + ')';
            }
            markHydrateLoadingFailed($placeholder, msg);
            $placeholder.removeData('ce-hydrated');
        }).always(function () {
            delete inflight[key];
        });

        return inflight[key];
    }

    function readGuardHash($el) {
        if (!$el || !$el.length) {
            return '';
        }
        var $root = $el.closest('.risk-details').find('#ce-root').first();
        if ($root.length) {
            var rootHash = $root.attr('data-guard-hash') || $root.data('guardHash');
            if (rootHash) {
                return String(rootHash);
            }
        }
        var ph = $el.attr('data-guard-hash') || $el.data('guardHash');
        return ph ? String(ph) : '';
    }

    function applyDeltaUpdate(state, $scope) {
        applyGuardState($scope, state);
    }
    window.applyDeltaUpdate = applyDeltaUpdate;

    function ceSoftReconcile($scope) {
        $scope = $scope && $scope.length ? $scope : $('.risk-details').first();
        if (!$scope.length) {
            return $.Deferred().reject().promise();
        }
        var $root = $scope.find('#ce-root').first();
        var riskId = parseInt($scope.find('input.risk_id').first().val() || $root.attr('data-risk-id') || 0, 10);
        if (!riskId) {
            return $.Deferred().reject().promise();
        }
        var tab = $root.attr('data-ce-tab') || 'mitigation';
        var mode = $root.attr('data-ce-mode') || 'view';
        var status = $root.attr('data-ce-status') || (tab === 'target_risk' ? 'planned' : 'current');
        var url = (typeof BASE_URL !== 'undefined' ? BASE_URL : '')
            + '/api/management/risk/ce/hydrate-panel?risk_id=' + encodeURIComponent(riskId)
            + '&section=summary&tab=' + encodeURIComponent(tab)
            + '&mode=' + encodeURIComponent(mode)
            + '&status=' + encodeURIComponent(status);
        return $.getJSON(url).done(function (res) {
            var data = res && res.data ? res.data : res;
            syncGuardFromHydration($scope, data, readGuardHash($scope));
        });
    }
    window.ceSoftReconcile = ceSoftReconcile;

    window.addEventListener('ce:force-soft-reconcile', function () {
        ceGuardDebug('soft reconcile event');
        ceSoftReconcile();
    });

    function forceUIReconcile(state, $scope) {
        syncGuardFromHydration($scope, { state: state });
    }

    function updateCeRootState($scope, guardHash, riskId, state) {
        var $root = $scope.find('#ce-root').first();
        if (!$root.length) {
            $root = $('<div id="ce-root" class="ce-state-root visually-hidden" aria-hidden="true"></div>');
            $scope.prepend($root);
        }
        $root.attr('data-guard-hash', guardHash);
        if (riskId) {
            $root.attr('data-risk-id', String(riskId));
        }
        if (state && state.lifecycle_phase) {
            $root.attr('data-ce-lifecycle', String(state.lifecycle_phase));
        }
        if (state && state.sync_path) {
            $root.attr('data-ce-sync-path', String(state.sync_path));
        }
    }

    function buildDeltaPayload($panel) {
        var riskId = parseInt($panel.data('risk-id') || $panel.data('riskId') || 0, 10);
        var ceStatus = $panel.data('ce-status') || $panel.data('ceStatus') || 'current';
        var controls = [];
        $panel.find('tr.mitigation-ce-data-row').each(function () {
            var $tr = $(this);
            var cid = parseInt($tr.data('control-id') || 0, 10);
            if (!cid) {
                return;
            }
            var ceL = parseFloat($tr.attr('data-ce-l'));
            var ceI = parseFloat($tr.attr('data-ce-i'));
            if (isNaN(ceL)) {
                ceL = parseFloat($tr.find('.mitigation-ce-input-l').val()) || 0;
            }
            if (isNaN(ceI)) {
                ceI = parseFloat($tr.find('.mitigation-ce-input-i').val()) || 0;
            }
            var effL = parseFloat($tr.attr('data-eff-l'));
            var effI = parseFloat($tr.attr('data-eff-i'));
            if (isNaN(effL)) {
                effL = parseFloat($tr.data('eff-l')) || 0;
            }
            if (isNaN(effI)) {
                effI = parseFloat($tr.data('eff-i')) || 0;
            }
            controls.push({
                control_id: cid,
                ce_l: ceL,
                ce_i: ceI,
                eff_l: effL,
                eff_i: effI
            });
        });
        return {
            risk_id: riskId,
            ce_status: ceStatus,
            changes: { controls: controls }
        };
    }

    function updateUIWithDelta($panel, data) {
        if (!data || !data.summary) {
            return;
        }
        $panel.trigger('ce:delta-summary', [data.summary, data.delta || null]);
    }
    window.updateUIWithDelta = updateUIWithDelta;

    window.ceOnCEChange = function ($panel) {
        if (typeof window.ceIncrementalUpdate === 'function') {
            window.ceIncrementalUpdate($panel);
            return;
        }
        if (!$panel || !$panel.length) {
            return;
        }
        if ($panel.data('controls-readonly') === 1 || $panel.data('controlsReadonly') === 1) {
            return;
        }
        if ($panel.data('controls-approval-locked') === 1 || $panel.data('controlsApprovalLocked') === 1) {
            return;
        }
        var payload = buildDeltaPayload($panel);
        if (!payload.risk_id) {
            return;
        }
        var key = payload.risk_id + ':' + payload.ce_status;
        clearTimeout(deltaTimers[key]);
        deltaTimers[key] = setTimeout(function () {
            if (deltaInflight[key]) {
                return;
            }
            var url = (typeof BASE_URL !== 'undefined' ? BASE_URL : '')
                + '/api/management/risk/ce/delta-compute';
            deltaInflight[key] = $.ajax({
                type: 'POST',
                url: url,
                contentType: 'application/json; charset=utf-8',
                data: JSON.stringify(payload),
                dataType: 'json'
            }).done(function (res) {
                var body = res && res.data ? res.data : res;
                if (body && body.ok && !body.fallback) {
                    updateUIWithDelta($panel, body);
                }
            }).always(function () {
                delete deltaInflight[key];
            });
        }, 150);
    };

    window.ceHydrationRun = function (tabContainer) {
        var $root = tabContainer ? $(tabContainer) : $(document);
        var $placeholders = $root.find('.ce-hydrate-placeholder');
        if (!$placeholders.length) {
            return $.Deferred().resolve().promise();
        }

        var $summary = $placeholders.filter('[data-ce-hydrate="summary"]');
        var $controls = $placeholders.filter('[data-ce-hydrate="controls"]');
        var $intelligence = $placeholders.filter('[data-ce-hydrate="intelligence"]');

        var chain = $.Deferred().resolve();
        $summary.each(function () {
            chain = chain.then(function () {
                return hydratePlaceholder($(this));
            }.bind(this));
        });

        chain = chain.then(function () {
            var controlsChain = $.Deferred().resolve();
            $controls.each(function () {
                controlsChain = controlsChain.then(function () {
                    return hydratePlaceholder($(this));
                }.bind(this));
            });
            return controlsChain;
        });

        chain = chain.then(function () {
            if (!$intelligence.length) {
                return $.Deferred().resolve().promise();
            }
            var intelRequests = [];
            $intelligence.each(function () {
                intelRequests.push(hydratePlaceholder($(this)));
            });
            return $.when.apply($, intelRequests);
        });

        return chain.promise();
    };

    function summaryTopShouldSkipHydration($summaryTop) {
        if (!$summaryTop || !$summaryTop.length) {
            return true;
        }

        return !!(
            $summaryTop.find('.ce-hydrate-placeholder').length
            || $summaryTop.find('.risk-flow-lia-panel--edit').length
            || $summaryTop.find('input[name=convert_to_control_based]').length
            || $summaryTop.closest('#mitigation, #target_risk').find('.risk-import-convert-banner, .risk-status-bar').length
        );
    }

    function summaryTopIsComplete($summaryTop) {
        if (!$summaryTop || !$summaryTop.length) {
            return false;
        }

        if (!$summaryTop.find('.risk-flow-card').length) {
            return false;
        }

        var $pane = $summaryTop.closest('#target_risk, #mitigation');
        var isTarget = $summaryTop.hasClass('target-ce-summary-top')
            || ($pane.length && $pane.attr('id') === 'target_risk');

        if (isTarget && $pane.find('.treatment-subtabs').length) {
            // Meta fields alone are not enough — risk flow card must be server-computed.
            if (!$summaryTop.is('[data-ce-summary-complete="1"]')) {
                return false;
            }

            return $summaryTop.find('.target-treatment-strategy-panel').length > 0
                && $summaryTop.find('.target-solution-plan-row').length > 0;
        }

        if ($summaryTop.is('[data-ce-summary-complete="1"]')) {
            return true;
        }

        return $summaryTop.find('.ce-intelligence-panels').length > 0;
    }

    function resolveDeepLinkTab() {
        if (typeof window.srResolveTabHash === 'function') {
            return window.srResolveTabHash();
        }
        var primary = {
            details: 1,
            mitigation: 1,
            target_risk: 1,
            review: 1,
            score_overtime: 1,
            comments: 1,
            audit_trail: 1
        };
        try {
            var tabParam = new URLSearchParams(window.location.search || '').get('tab') || '';
            if (tabParam && primary[tabParam]) {
                return tabParam;
            }
        } catch (e) {
            // ignore
        }
        var hash = (window.location.hash || '').replace(/^#/, '');
        if (hash && primary[hash]) {
            return hash;
        }
        return '';
    }

    function forceActivateTreatmentTargetSubtab($pane) {
        if (!$pane || !$pane.length) {
            return;
        }

        // Stacked panels layout: all sections are already visible (no bootstrap tabs).
        if ($pane.find('.treatment-stacked-panels').length) {
            return;
        }

        var targetTabEl = document.getElementById('treatment-target-tab');
        if (targetTabEl && typeof bootstrap !== 'undefined' && bootstrap.Tab) {
            bootstrap.Tab.getOrCreateInstance(targetTabEl).show();
        } else if (typeof window.srBootstrapTabShow === 'function') {
            window.srBootstrapTabShow('#treatment-target-tab');
        }

        var $inner = $pane.find('#treatment-target');
        if ($inner.length) {
            $pane.find('.treatment-subtab-content > .tab-pane').removeClass('active show');
            $inner.addClass('active show');
            $pane.find('#treatment-target-tab').addClass('active');
            $pane.find('#treatment-controls-tab, #treatment-decision-tab').removeClass('active');
        }
    }

    function forceActivateMitigationRiskSubtab($pane) {
        if (!$pane || !$pane.length) {
            return;
        }

        var riskTabEl = document.getElementById('mitigation-risk-tab');
        if (riskTabEl && typeof bootstrap !== 'undefined' && bootstrap.Tab) {
            bootstrap.Tab.getOrCreateInstance(riskTabEl).show();
        } else if (typeof window.srBootstrapTabShow === 'function') {
            window.srBootstrapTabShow('#mitigation-risk-tab');
        }

        var $inner = $pane.find('#mitigation-risk');
        if ($inner.length) {
            $pane.find('.mitigation-subtab-content > .tab-pane').removeClass('active show');
            $inner.addClass('active show');
            $pane.find('#mitigation-risk-tab').addClass('active');
            $pane.find('#mitigation-controls-tab, #mitigation-decision-tab').removeClass('active');
        }
    }

    function forceActivateTabPane(tabSelector, paneSelector) {
        var tabEl = document.querySelector(tabSelector);
        var $pane = $(paneSelector);
        if (!tabEl || !$pane.length) {
            return false;
        }

        var $nav = $(tabEl).closest('.nav-tabs');
        if ($nav.length) {
            $nav.find('.nav-link.active').removeClass('active');
            $nav.find('[aria-selected="true"]').attr('aria-selected', 'false');
        }

        // Only sibling panes in the same tab-content — never strip nested pill sub-tabs.
        var $content = $pane.parent('.tab-content');
        if ($content.length) {
            $content.children('.tab-pane.active').removeClass('active show');
        }

        $(tabEl).addClass('active').attr('aria-selected', 'true');
        $pane.addClass('active show');
        return true;
    }

    function forceActivateTargetRiskTab($pane) {
        return forceActivateTabPane('#tab_target_risk', $pane && $pane.length ? $pane : '#target_risk');
    }

    function hydrateSummaryIfMissing($pane) {
        if (!$pane || !$pane.length || $pane.data('ce-summary-hydrated')) {
            return $.Deferred().resolve().promise();
        }

        if ($pane.attr('id') === 'target_risk' && targetRiskPaneIsEditMode($pane)) {
            return $.Deferred().resolve().promise();
        }

        var $summaryTop = $pane.find('.mitigation-ce-summary-top, .target-ce-summary-top').first();
        var $summaryPlaceholder = $pane.find('.ce-hydrate-placeholder[data-ce-hydrate="summary"]').first();

        if (!$summaryTop.length) {
            if ($summaryPlaceholder.length) {
                return hydratePlaceholder($summaryPlaceholder);
            }
            return $.Deferred().resolve().promise();
        }

        if (summaryTopShouldSkipHydration($summaryTop)) {
            var $innerPlaceholders = $summaryTop.find('.ce-hydrate-placeholder');
            if ($innerPlaceholders.length) {
                var innerChain = $.Deferred().resolve();
                $innerPlaceholders.each(function () {
                    innerChain = innerChain.then(function () {
                        return hydratePlaceholder($(this));
                    }.bind(this));
                });
                return innerChain.always(function () {
                    $pane.data('ce-summary-hydrated', true);
                });
            }
            return $.Deferred().resolve().promise();
        }

        if (summaryTopIsComplete($summaryTop)) {
            $pane.data('ce-summary-hydrated', true);
            if (typeof window.ceAiDecisionPanelInit === 'function') {
                window.ceAiDecisionPanelInit($pane);
            }
            return $.Deferred().resolve().promise();
        }

        var riskId = resolveRiskDisplayId($pane.closest('.risk-details'));
        if (!riskId) {
            return $.Deferred().resolve().promise();
        }

        var tabId = $pane.attr('id') || 'mitigation';
        var tab = tabId === 'target_risk' ? 'target_risk' : 'mitigation';
        var status = tab === 'target_risk' ? 'planned' : 'current';
        var $scope = $pane.closest('.risk-details');
        var mode = detectHydrationPaneMode($pane);
        var hydrateGen = $pane.data('ce-hydrate-gen') || 0;
        var url = (typeof BASE_URL !== 'undefined' ? BASE_URL : '')
            + '/api/management/risk/ce/hydrate-panel?risk_id=' + encodeURIComponent(riskId)
            + '&section=summary&tab=' + encodeURIComponent(tab)
            + '&mode=' + encodeURIComponent(mode)
            + '&status=' + encodeURIComponent(status);

        var xhr = $.ajax({
            type: 'GET',
            url: url,
            dataType: 'text',
            cache: false
        });
        $pane.data('ce-hydrate-xhr', xhr);

        return xhr.done(function (raw, textStatus, jqXHR) {
            if (($pane.data('ce-hydrate-gen') || 0) !== hydrateGen) {
                var stillVisible = findLivePlaceholder('summary', String(riskId), tab, $scope).length
                    || $pane.find('.ce-hydrate-loading').length;
                if (!stillVisible) {
                    return;
                }
            }
            if ($pane.attr('id') === 'target_risk' && targetRiskPaneIsEditMode($pane) && mode !== 'edit') {
                return;
            }
            var res = parseHydrateAjaxResponse(jqXHR);
            if (!res) {
                markHydrateLoadingFailed($pane, 'Unable to load.');
                return;
            }
            applyHydrateHtml({
                res: res,
                section: 'summary',
                riskId: String(riskId),
                tab: tab,
                mode: mode,
                $summaryTop: $summaryTop,
                $scope: $scope,
                $pane: $pane,
                domHash: readGuardHash($pane)
            });
            markSectionHydrated('summary', String(riskId), tab, '', mode);
        }).fail(function (xhr) {
            var msg = 'Unable to load.';
            if (xhr && xhr.status) {
                msg += ' (' + xhr.status + ')';
            }
            markHydrateLoadingFailed($pane, msg);
        }).always(function () {
            if ($pane.data('ce-hydrate-xhr') === xhr) {
                $pane.removeData('ce-hydrate-xhr');
            }
        });
    }

    function hydrateInactiveTab($pane) {
        var tabId = $pane.attr('id') || '';
        if (!tabId) {
            return $.Deferred().resolve().promise();
        }

        // Nested Decision Intelligence panes are not CE hydrate targets.
        if (tabId !== 'mitigation' && tabId !== 'target_risk') {
            return $.Deferred().resolve().promise();
        }

        if (tabId === 'target_risk' && targetRiskPaneIsEditMode($pane) && !$pane.find('.ce-hydrate-placeholder').length) {
            return $.Deferred().resolve().promise();
        }

        if (tabId === 'target_risk' && !targetRiskPaneReady($pane)) {
            return $.Deferred().resolve().promise();
        }

        if ($pane.data('ce-tab-hydrated') && !$pane.find('.ce-hydrate-placeholder').length) {
            return $.Deferred().resolve().promise();
        }

        if ($pane.find('.target-ce-summary-top[data-ce-summary-complete="1"], .mitigation-ce-summary-top[data-ce-summary-complete="1"]').length
            && !$pane.find('.ce-hydrate-placeholder').length) {
            $pane.data('ce-tab-hydrated', true);
            return $.Deferred().resolve().promise();
        }

        var $targetSummary = $pane.find('.target-ce-summary-top').first();
        if ($targetSummary.length && summaryTopIsComplete($targetSummary)) {
            $pane.data('ce-tab-hydrated', true);
            return $.Deferred().resolve().promise();
        }

        if ($pane.find('.mitigation-ce-summary-top .ce-intelligence-panels').length) {
            $pane.data('ce-tab-hydrated', true);
            return $.Deferred().resolve().promise();
        }

        var riskId = resolveRiskDisplayId($pane.closest('.risk-details'));
        if (!riskId) {
            return $.Deferred().resolve().promise();
        }

        if ($pane.find('.ce-hydrate-placeholder').length) {
            var placeholderRun = window.ceHydrationRun($pane);
            if (!placeholderRun || typeof placeholderRun.always !== 'function') {
                $pane.data('ce-tab-hydrated', true);
                return $.Deferred().resolve().promise();
            }
            return placeholderRun.always(function () {
                $pane.data('ce-tab-hydrated', true);
            });
        }

        return hydrateSummaryIfMissing($pane).always(function () {
            if ($pane.data('ce-tab-hydrated')) {
                return;
            }

            var tabHydrateGen = $pane.data('ce-hydrate-gen') || 0;
            var mode = detectHydrationPaneMode($pane);
            var url = (typeof BASE_URL !== 'undefined' ? BASE_URL : '')
                + '/api/management/risk/ce/hydrate-panel?risk_id=' + encodeURIComponent(riskId)
                + '&section=tab&tab=' + encodeURIComponent(tabId)
                + '&mode=' + encodeURIComponent(mode);
            if (mode === 'edit') {
                url += '&action=edittargetrisk';
            }

            var tabXhr = $.getJSON(url);
            $pane.data('ce-hydrate-xhr', tabXhr);

            tabXhr.done(function (res) {
                if (($pane.data('ce-hydrate-gen') || 0) !== tabHydrateGen) {
                    return;
                }
                if (targetRiskPaneIsEditMode($pane) && mode !== 'edit') {
                    return;
                }
                if (!res || !res.data || !res.data.html) {
                    markHydrateLoadingFailed($pane, 'Unable to load.');
                    return;
                }
                var data = res.data;
                var $scope = $pane.closest('.risk-details');
                var $mount = $pane.find('.ce-tab-hydrate-mount').first();
                if ($mount.length) {
                    $mount.html(data.html);
                }
                $pane.data('ce-tab-hydrated', true);
                syncGuardFromHydration($scope.length ? $scope : $pane, data, readGuardHash($pane));
                notifyPostHydration($scope.length ? $scope : $pane, data, $pane);
                window.ceHydrationRun($pane);
            }).fail(function (xhr) {
                var msg = 'Unable to load.';
                if (xhr && xhr.status) {
                    msg += ' (' + xhr.status + ')';
                }
                markHydrateLoadingFailed($pane, msg);
            }).always(function () {
                if ($pane.data('ce-hydrate-xhr') === tabXhr) {
                    $pane.removeData('ce-hydrate-xhr');
                }
            });
        });
    }

    window.ceHydrateInactiveTab = hydrateInactiveTab;

    function runTargetRiskUiOnly($pane) {
        if (!$pane || !$pane.length) {
            return;
        }
        var $details = $pane.closest('.risk-details');
        forceActivateTreatmentTargetSubtab($pane);
        if (typeof window.initTargetRiskTreatmentUi === 'function') {
            window.initTargetRiskTreatmentUi($details.length ? $details : $pane);
        }
        document.dispatchEvent(new CustomEvent('ce:target-risk-ready', { bubbles: true }));
    }

    function ensureNestedSubtabsVisible($pane) {
        if (!$pane || !$pane.length) {
            return;
        }
        if ($pane.is('#target_risk') || $pane.find('.treatment-subtabs').length) {
            if ($pane.find('.treatment-stacked-panels').length) {
                // Stacked panels — nothing to activate.
            } else {
                var $tContent = $pane.find('.treatment-subtab-content').first();
                if ($tContent.length && !$tContent.children('.tab-pane.active').length) {
                    forceActivateTreatmentTargetSubtab($pane);
                }
            }
        }
        if ($pane.is('#mitigation') || $pane.find('.mitigation-subtabs').length) {
            if ($pane.find('.mitigation-stacked-panels').length) {
                // Stacked panels — nothing to activate.
            } else {
                var $mContent = $pane.find('.mitigation-subtab-content').first();
                if ($mContent.length && !$mContent.children('.tab-pane.active').length) {
                    forceActivateMitigationRiskSubtab($pane);
                }
            }
        }
    }

    window.ensureNestedCeSubtabsVisible = ensureNestedSubtabsVisible;

    function abortTargetRiskHydration($pane) {
        $pane = ($pane && $pane.length) ? $pane : $('#target_risk');
        if (!$pane.length) {
            return;
        }
        var xhr = $pane.data('ce-hydrate-xhr');
        if (xhr && typeof xhr.abort === 'function') {
            try {
                xhr.abort();
            } catch (ignore) {}
        }
        $pane.removeData('ce-hydrate-xhr');
        $pane.data('ce-hydrate-gen', ($pane.data('ce-hydrate-gen') || 0) + 1);
    }

    window.abortTargetRiskHydration = abortTargetRiskHydration;

    function finalizeTargetRiskPane($pane) {
        if (!$pane || !$pane.length) {
            return $.Deferred().resolve().promise();
        }

        if (!targetRiskPaneReady($pane)) {
            return $.Deferred().resolve().promise();
        }

        if (targetRiskPaneIsEditMode($pane)) {
            if ($pane.find('.ce-hydrate-placeholder').length) {
                return window.ceHydrationRun($pane).always(function () {
                    runTargetRiskUiOnly($pane);
                });
            }
            runTargetRiskUiOnly($pane);
            return $.Deferred().resolve().promise();
        }

        var finalizeGen = $pane.data('ce-hydrate-gen') || 0;
        var $details = $pane.closest('.risk-details');
        var hydrateDone = hydrateInactiveTab($pane);
        var runUi = function () {
            if (($pane.data('ce-hydrate-gen') || 0) !== finalizeGen) {
                return;
            }
            if (targetRiskPaneIsEditMode($pane)) {
                runTargetRiskUiOnly($pane);
                return;
            }
            runTargetRiskUiOnly($pane);
        };

        if (hydrateDone && typeof hydrateDone.always === 'function') {
            return hydrateDone.always(runUi);
        }

        runUi();
        return $.Deferred().resolve().promise();
    }

    function targetRiskPaneReady($pane) {
        return $pane.hasClass('active') && $pane.hasClass('show');
    }

    function targetRiskPaneIsEditMode($pane) {
        $pane = ($pane && $pane.length) ? $pane : $('#target_risk');
        if (!$pane.length) {
            return false;
        }
        if ($pane.attr('data-ce-edit-mode') === '1') {
            return true;
        }
        if ($pane.find('form[name=target_risk].target-risk-edit-mode').length) {
            return true;
        }

        return detectHydrationPaneMode($pane) === 'edit';
    }

    window.targetRiskPaneIsEditMode = targetRiskPaneIsEditMode;

    function markTargetRiskEditMode($pane, isEdit) {
        $pane = ($pane && $pane.length) ? $pane : $('#target_risk');
        if (!$pane.length) {
            return;
        }
        var $form = $pane.find('form[name=target_risk]').first();
        if (isEdit) {
            $pane.attr('data-ce-edit-mode', '1');
            $form.removeClass('target-risk-view-mode').addClass('target-risk-edit-mode');
        } else {
            abortTargetRiskHydration($pane);
            $pane.removeAttr('data-ce-edit-mode');
            $pane.removeData('ce-tab-hydrated');
            $pane.removeData('ce-summary-hydrated');
            $pane.removeData('target-risk-ui-init');
            $form.removeClass('target-risk-edit-mode').addClass('target-risk-view-mode');
        }
    }

    window.markTargetRiskEditMode = markTargetRiskEditMode;

    function bootTargetRiskTab($pane, attempt) {
        attempt = attempt || 0;
        $pane = ($pane && $pane.length) ? $pane : $('#target_risk');
        if (!$pane.length) {
            return;
        }

        var deepTab = resolveDeepLinkTab();
        var tabEl = document.querySelector('#tab_target_risk');
        if (attempt === 0 && deepTab === 'target_risk' && !targetRiskPaneIsEditMode($pane)) {
            $pane.removeData('ce-tab-hydrated');
            $pane.removeData('ce-summary-hydrated');
            $pane.removeData('target-risk-ui-init');
        }

        if (deepTab === 'target_risk') {
            forceActivateTargetRiskTab($pane);
            if (tabEl && typeof bootstrap !== 'undefined' && bootstrap.Tab) {
                bootstrap.Tab.getOrCreateInstance(tabEl).show();
            } else if (typeof window.srBootstrapTabShow === 'function') {
                window.srBootstrapTabShow('#tab_target_risk');
            }
        }

        if (targetRiskPaneReady($pane)) {
            var readyGen = $pane.data('ce-hydrate-gen') || 0;
            // Allow layout to settle after tab becomes visible before hydrating.
            requestAnimationFrame(function () {
                requestAnimationFrame(function () {
                    if (($pane.data('ce-hydrate-gen') || 0) !== readyGen) {
                        return;
                    }
                    finalizeTargetRiskPane($pane);
                });
            });
            return;
        }

        if (tabEl) {
            var bootGen = $pane.data('ce-hydrate-gen') || 0;
            $(tabEl).one('shown.bs.tab', function () {
                requestAnimationFrame(function () {
                    requestAnimationFrame(function () {
                        if (($pane.data('ce-hydrate-gen') || 0) !== bootGen) {
                            return;
                        }
                        finalizeTargetRiskPane($pane);
                    });
                });
            });
        }

        if (attempt < 6) {
            setTimeout(function () {
                bootTargetRiskTab($pane, attempt + 1);
            }, 150 * (attempt + 1));
        }
    }

    window.bootTargetRiskTab = bootTargetRiskTab;

    function activateTabFromHash() {
        var hash = resolveDeepLinkTab();
        if (!hash) {
            return;
        }

        var tabSelectors = {
            mitigation: '#tab_mitigation',
            target_risk: '#tab_target_risk',
            details: '#tab_details',
            review: '#tab_review',
            score_overtime: '#tab_score_overtime',
            comments: '#tab_comments',
            audit_trail: '#tab_audit_trail'
        };
        var selector = tabSelectors[hash];
        if (!selector) {
            return;
        }

        var tabEl = document.querySelector(selector);
        if (!tabEl || typeof bootstrap === 'undefined' || !bootstrap.Tab) {
            return;
        }

        var $pane = $('#' + hash);

        if (hash === 'target_risk') {
            bootTargetRiskTab($pane);
            return;
        }

        function onHashTabShown() {
            hydrateInactiveTab($pane);
        }

        if ($(tabEl).hasClass('active') && $pane.hasClass('active')) {
            onHashTabShown();
            return;
        }

        $(tabEl).one('shown.bs.tab', onHashTabShown);
        bootstrap.Tab.getOrCreateInstance(tabEl).show();
    }

    /**
     * Explain why a panel is read-only/disabled (debug / optional UI hook).
     */
    window.ceExplainGuard = function (panelId) {
        var $panel = panelId ? $('#' + panelId) : $('.mitigation-ce-unified-panel').first();
        if (!$panel.length) {
            return null;
        }
        var info = {
            panel_id: $panel.attr('id'),
            can_edit: $panel.attr('data-can-edit'),
            user_can_edit: $panel.attr('data-user-can-edit'),
            controls_readonly: $panel.attr('data-controls-readonly'),
            controls_locked: $panel.attr('data-controls-approval-locked'),
            lifecycle_phase: $panel.attr('data-lifecycle-phase'),
            mode: $panel.attr('data-mode'),
            ce_status: $panel.attr('data-ce-status'),
            tab_context: $panel.attr('data-tab-context')
        };
        ceGuardDebug('explain', info);
        return info;
    };

    $(function () {
        // Only hydrate primary Mitigation / Target Risk panes — never nested Decision Intelligence tabs.
        $(document).on('shown.bs.tab', '.risk-details > nav.nav-tabs a[data-bs-toggle="tab"], .risk-details > nav.nav-tabs button[data-bs-toggle="tab"], .risk-details > nav.nav-tabs a[data-bs-toggle="pill"], .risk-details > nav.nav-tabs button[data-bs-toggle="pill"]', function (e) {
            var target = $(e.target).attr('data-bs-target');
            if (!target) {
                return;
            }
            if (target !== '#mitigation' && target !== '#target_risk') {
                return;
            }
            var $pane = $(target);
            if (target === '#target_risk') {
                bootTargetRiskTab($pane);
                return;
            }
            ensureNestedSubtabsVisible($pane);
            hydrateInactiveTab($pane);
        });

        $('.risk-details').each(function () {
            var $details = $(this);
            var deepTab = resolveDeepLinkTab();
            $details.find('#mitigation, #target_risk').each(function () {
                if (deepTab === 'target_risk' && this.id === 'target_risk') {
                    return;
                }
                hydrateSummaryIfMissing($(this));
            });
            if (deepTab === 'target_risk') {
                window.ceHydrationRun($details.find('#mitigation'));
            } else {
                window.ceHydrationRun(this);
            }
        });

        // tabs:logic (header.php) registers its ready handler first; defer so it runs before we boot Target Risk.
        setTimeout(function () {
            var deepTab = resolveDeepLinkTab();
            if (deepTab === 'target_risk') {
                bootTargetRiskTab($('#target_risk'));
                return;
            }
            if (deepTab === 'mitigation') {
                ensureNestedSubtabsVisible($('#mitigation'));
            }
            activateTabFromHash();
            ensureNestedSubtabsVisible($('#mitigation'));
            ensureNestedSubtabsVisible($('#target_risk'));
        }, 0);
    });
}(jQuery));
