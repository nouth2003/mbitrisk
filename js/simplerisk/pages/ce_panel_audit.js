/* P6.4h — panel visibility audit + P6.4h+ auto-recovery. */
(function ($) {
    'use strict';

    var recoveryInflight = {};
    var recoveryAttempts = {};
    var MAX_RECOVERY_ATTEMPTS = 2;
    var auditDebounceTimer = null;

    function auditEnabled() {
        if (window.CE_PANEL_AUDIT_ENABLED === false) {
            return false;
        }
        try {
            if (localStorage.getItem('ce_panel_audit') === '1') {
                return true;
            }
        } catch (e) { /* ignore */ }
        return window.CE_PANEL_AUDIT_ENABLED === true;
    }

    function recoveryEnabled() {
        if (window.CE_PANEL_AUDIT_RECOVERY === false) {
            return false;
        }
        return auditEnabled() || window.CE_PANEL_AUDIT_RECOVERY === true;
    }

    var PANEL_HYDRATE_SECTION = {
        risk_summary: 'summary',
        target_summary: 'summary',
        control_effectiveness: 'summary',
        target_effectiveness: 'summary',
        risk_score: 'summary',
        target_score: 'summary',
        current_controls: 'controls',
        target_controls: 'controls',
        control_effectiveness_editor: 'controls',
        target_effectiveness_editor: 'controls',
        add_control: 'controls',
        add_target_control: 'controls'
    };

    function activeCeTabContext() {
        var $mitigation = $('#mitigation');
        if ($mitigation.length && ($mitigation.hasClass('active') || $mitigation.hasClass('show'))) {
            return 'mitigation';
        }
        var $target = $('#target_risk');
        if ($target.length && ($target.hasClass('active') || $target.hasClass('show'))) {
            return 'target_risk';
        }
        return '';
    }

    function isCeTabActive(tabContext) {
        if (!tabContext) {
            return false;
        }
        var active = activeCeTabContext();
        if (!active) {
            return true;
        }
        return active === tabContext;
    }

    function readContext($scope) {
        var $root = $scope.find('#ce-root').first();
        var riskId = parseInt($scope.find('input.risk_id').first().val() || $root.data('riskId') || $root.attr('data-risk-id') || 0, 10);
        var tabContext = activeCeTabContext() || $root.attr('data-ce-tab') || $root.data('ceTab') || 'mitigation';
        var mode = $root.attr('data-ce-mode') || $root.data('ceMode') || 'view';
        var status = $root.attr('data-ce-status') || $root.data('ceStatus') || (tabContext === 'target_risk' ? 'planned' : 'current');
        var tab = tabContext === 'target_risk' ? 'target_risk' : 'mitigation_risk';
        return { riskId: riskId, tab: tab, mode: mode, status: status, tabContext: tabContext };
    }

    function hydrateSectionUrl(ctx, section) {
        var tab = ctx.tabContext || (ctx.tab === 'target_risk' ? 'target_risk' : 'mitigation');
        return (typeof BASE_URL !== 'undefined' ? BASE_URL : '')
            + '/api/management/risk/ce/hydrate-panel?risk_id=' + encodeURIComponent(ctx.riskId)
            + '&section=' + encodeURIComponent(section)
            + '&tab=' + encodeURIComponent(tab)
            + '&mode=' + encodeURIComponent(ctx.mode)
            + '&status=' + encodeURIComponent(ctx.status);
    }

    function findPanelMount(ctx, section) {
        var $scope = $('.risk-details').first();
        var $ph = $scope.find('.ce-hydrate-placeholder[data-ce-hydrate="' + section + '"]').first();
        if ($ph.length) {
            return $ph;
        }
        if (section === 'summary') {
            return $scope.find('.mitigation-ce-summary-top, .target-ce-summary-top').first();
        }
        return $scope.find('.mitigation-ce-unified-panel').first();
    }

    function reloadSection(section, ctx) {
        var key = section + ':' + ctx.riskId;
        if (recoveryInflight[key]) {
            return recoveryInflight[key];
        }
        var $mount = findPanelMount(ctx, section);
        if (!$mount.length) {
            if (typeof window.ceHydrationRun === 'function') {
                window.ceHydrationRun($('.risk-details').first());
            }
            return $.Deferred().resolve().promise();
        }
        recoveryInflight[key] = $.getJSON(hydrateSectionUrl(ctx, section)).done(function (res) {
            var data = res && res.data ? res.data : res;
            if (!data || !data.html) {
                return;
            }
            var $scope = $mount.closest('.risk-details');
            $mount.replaceWith(data.html);
            if (data.guard_hash && data.state) {
                if (typeof window.applyDeltaUpdate === 'function') {
                    window.applyDeltaUpdate(data.state, $scope);
                }
            }
        }).always(function () {
            delete recoveryInflight[key];
        });
        return recoveryInflight[key];
    }

    window.ceReloadPanel = function (panelId) {
        var ctx = readContext($('.risk-details').first());
        if (!ctx.riskId) {
            return;
        }
        var section = PANEL_HYDRATE_SECTION[panelId] || 'summary';
        console.warn('[CE audit]', panelId, '→ triggering re-render section', section);
        return reloadSection(section, ctx);
    };

    window.ceHydratePanel = function (panelId) {
        var ctx = readContext($('.risk-details').first());
        if (!ctx.riskId) {
            return;
        }
        console.warn('[CE audit]', panelId || 'all', '→ forcing re-hydration');
        if (typeof window.ceHydrationRun === 'function') {
            window.ceHydrationRun($('.risk-details').first());
            return;
        }
        var section = PANEL_HYDRATE_SECTION[panelId] || 'summary';
        return reloadSection(section, ctx);
    };

    function canRecoverPanel(panel, data, tabContext) {
        if (!recoveryEnabled() || !data) {
            return false;
        }
        if (!isCeTabActive(tabContext)) {
            return false;
        }
        if (data.reason === 'HIDDEN_BY_UI' || data.reason === 'NOT_RENDERED') {
            return false;
        }
        if ($('.risk-details .ce-hydrate-placeholder').length) {
            return false;
        }
        var attempts = recoveryAttempts[panel] || 0;
        if (attempts >= MAX_RECOVERY_ATTEMPTS) {
            return false;
        }
        if (data.rendered && data.enabled !== false && data.visible !== false) {
            return false;
        }
        return true;
    }

    function autoRecoverPanel(panel, data, tabContext) {
        if (!canRecoverPanel(panel, data, tabContext)) {
            return;
        }
        recoveryAttempts[panel] = (recoveryAttempts[panel] || 0) + 1;

        switch (data.reason) {
            case 'NOT_RENDERED':
                console.warn('[CE audit]', panel, '→ triggering re-render');
                window.ceReloadPanel(panel);
                break;
            case 'DISABLED_BY_GUARD':
                if (data.guard_hash_render && data.guard_hash_full
                    && data.guard_hash_render !== data.guard_hash_full) {
                    console.warn('[CE audit]', panel, '→ guard mismatch, forcing soft reconcile');
                    window.dispatchEvent(new Event('ce:force-soft-reconcile'));
                }
                break;
            case 'STATE_MISSING':
                console.warn('[CE audit]', panel, '→ forcing re-hydration');
                window.ceHydratePanel(panel);
                break;
            default:
                if (data.root_cause === 'GUARD_MISMATCH') {
                    window.dispatchEvent(new Event('ce:force-soft-reconcile'));
                }
                break;
        }
    }

    window.autoRecoverPanel = autoRecoverPanel;

    window.showPanelAudit = function (report, options) {
        if (!report || !report.panels) {
            return;
        }
        var opts = options || {};
        var recover = opts.recover === true;
        var ctx = readContext($('.risk-details').first());
        var tabContext = ctx.tabContext;

        Object.keys(report.panels).forEach(function (panel) {
            var data = report.panels[panel];
            if (!data.rendered) {
                if (opts.recover) {
                    console.warn('[CE audit]', panel, 'NOT RENDERED', data.reason || '', data.root_cause || '');
                }
            } else if (data.visible === false) {
                if (data.reason !== 'HIDDEN_BY_UI' || opts.recover) {
                    console.warn('[CE audit]', panel, 'HIDDEN:', data.reason || 'HIDDEN_BY_UI', data.root_cause || '');
                }
            } else if (data.enabled === false) {
                console.warn('[CE audit]', panel, 'DISABLED:', data.reason || 'DISABLED_BY_GUARD', data.root_cause || '');
            } else {
                console.log('[CE audit]', panel, 'OK');
            }

            if (recover) {
                autoRecoverPanel(panel, data, tabContext);
            }
        });
        if (recover && report.guard_mismatch) {
            console.warn('[CE audit] guard_mismatch — render vs full state drift');
            if (recoveryEnabled()) {
                window.dispatchEvent(new Event('ce:force-soft-reconcile'));
            }
        }
    };

    function domScan(report) {
        if (!report || !report.panels) {
            return;
        }
        $('[data-ce-audit-panel]').each(function () {
            var panel = $(this).attr('data-ce-audit-panel');
            var $el = $(this);
            var hidden = $el.hasClass('d-none') || $el.hasClass('hidden') || $el.hasClass('visually-hidden')
                || ($el.hasClass('collapse') && !$el.hasClass('show'));
            if (hidden && report.panels[panel] && report.panels[panel].visible !== false) {
                console.warn('[CE audit DOM]', panel, 'hidden in browser');
            }
        });
    }

    function runAudit(scope, options) {
        if (!auditEnabled()) {
            return;
        }
        var $scope = scope ? $(scope) : $('.risk-details').first();
        if (!$scope.length) {
            return;
        }
        var ctx = readContext($scope);
        if (!ctx.riskId) {
            return;
        }
        var opts = options || {};
        var url = (typeof BASE_URL !== 'undefined' ? BASE_URL : '')
            + '/api/management/risk/ce/audit-panels?risk_id=' + encodeURIComponent(ctx.riskId)
            + '&tab=' + encodeURIComponent(ctx.tab)
            + '&mode=' + encodeURIComponent(ctx.mode);
        $.getJSON(url).done(function (res) {
            var body = res && res.data ? res.data : res;
            if (!body || !body.ok) {
                return;
            }
            window.showPanelAudit(body, opts);
            domScan(body);
        });
    }

    function debouncedRunAudit(scope, options) {
        if (auditDebounceTimer) {
            clearTimeout(auditDebounceTimer);
        }
        auditDebounceTimer = setTimeout(function () {
            auditDebounceTimer = null;
            runAudit(scope, options);
        }, 400);
    }

    window.cePanelAuditRun = runAudit;

    document.addEventListener('ce:hydrated', function () {
        debouncedRunAudit(null, { recover: false });
    });
    document.addEventListener('ce:state-reconciled', function () {
        debouncedRunAudit(null, { recover: false });
    });

    $(function () {
        if (!auditEnabled() || window.cePanelAuditInitialDone) {
            return;
        }
        window.cePanelAuditInitialDone = true;
        var active = activeCeTabContext();
        runAudit(document, { recover: active === 'mitigation' || active === 'target_risk' });
    });

    $(document).on('shown.bs.tab', '.risk-details .nav-tabs a[data-bs-toggle="tab"]', function (e) {
        if (!auditEnabled()) {
            return;
        }
        var target = $(e.target).attr('data-bs-target') || '';
        if (target !== '#mitigation' && target !== '#target_risk') {
            return;
        }
        debouncedRunAudit(null, { recover: true });
    });
}(jQuery));
