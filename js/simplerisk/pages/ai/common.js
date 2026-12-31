(function ($, window) {
    'use strict';

    var CeAiTreatment = window.CeAiTreatment = window.CeAiTreatment || {};

    CeAiTreatment._activePanel = null;

    CeAiTreatment.setActivePanel = function ($panel) {
        CeAiTreatment._activePanel = ($panel && $panel.length) ? $panel.first() : null;
    };

    CeAiTreatment.getPanel = function ($scope) {
        if (CeAiTreatment._activePanel && CeAiTreatment._activePanel.length
            && document.body.contains(CeAiTreatment._activePanel[0])) {
            if (!$scope || !$scope.length || $.contains($scope[0], CeAiTreatment._activePanel[0])
                || $scope.is(CeAiTreatment._activePanel) || $scope.find(CeAiTreatment._activePanel).length) {
                return CeAiTreatment._activePanel;
            }
        }

        var $root = ($scope && $scope.length) ? $scope : $(document);
        var $visible = $root.find(
            '#mitigation-decision.show.active .ce-ai-decision-panel, ' +
            '#treatment-decision.show.active .ce-ai-decision-panel, ' +
            '#mitigation-decision.show .ce-ai-decision-panel, ' +
            '#treatment-decision.show .ce-ai-decision-panel'
        ).first();
        if ($visible.length) {
            return $visible;
        }

        var $inPane = $root.find(
            '#mitigation-decision .ce-ai-decision-panel, .mitigation-decision-pane .ce-ai-decision-panel, ' +
            '#treatment-decision .ce-ai-decision-panel, .treatment-decision-pane .ce-ai-decision-panel'
        ).first();
        if ($inPane.length) {
            return $inPane;
        }

        var $inSummary = $root.find(
            '.mitigation-ce-summary-top .ce-ai-decision-panel, .target-ce-summary-top .ce-ai-decision-panel'
        ).first();
        if ($inSummary.length) {
            return $inSummary;
        }

        return $root.find('.ce-ai-decision-panel').first();
    };

    CeAiTreatment.panelFind = function (selector) {
        var $panel = CeAiTreatment.getPanel();
        if ($panel.length) {
            return $panel.find(selector);
        }
        return $(selector);
    };

    CeAiTreatment.getDashboard = function () {
        return $('#ce-ai-dashboard-page');
    };

    CeAiTreatment.readDataAttr = function ($el, name) {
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
    };

    CeAiTreatment.getCsrfToken = function () {
        var $panel = CeAiTreatment.getPanel();
        if ($panel.length) {
            var fromPanel = $panel.find('.ce_ai_treatment_csrf_token').val();
            if (fromPanel) {
                return fromPanel;
            }
        }
        return $('.ce_ai_treatment_csrf_token').first().val()
            || $('#ce_ai_treatment_csrf_token').val()
            || '';
    };

    CeAiTreatment.getApiUrl = function () {
        var $root = CeAiTreatment.getPanel();
        if (!$root.length) {
            $root = CeAiTreatment.getDashboard();
        }
        return CeAiTreatment.readDataAttr($root, 'api-url') || '../api/ce_ai_treatment.php';
    };

    CeAiTreatment.getRiskId = function () {
        var panel = CeAiTreatment.getPanel();
        return parseInt(CeAiTreatment.readDataAttr(panel, 'risk-id'), 10) || 0;
    };

    CeAiTreatment.isEnabled = function (flag) {
        var panel = CeAiTreatment.getPanel();
        return CeAiTreatment.readDataAttr(panel, flag + '-enabled') === '1';
    };

    CeAiTreatment.isAdvisorConfigured = function () {
        var panel = CeAiTreatment.getPanel();
        return CeAiTreatment.readDataAttr(panel, 'advisor-configured') === '1';
    };

    CeAiTreatment.setPanelStatus = function (text, klass) {
        var $badge = CeAiTreatment.getPanel().find('.ce-ai-panel-status');
        $badge.text(text).removeClass('bg-secondary bg-success bg-warning bg-danger');
        if (klass) {
            $badge.addClass(klass);
        }
    };

    CeAiTreatment.confidenceMeta = function (value) {
        var n = Number(value);
        if (isNaN(n)) {
            return { emoji: '⚪', label: 'Unknown', klass: 'text-muted' };
        }
        if (n > 0.75) {
            return { emoji: '🟢', label: 'High Confidence', klass: 'text-success' };
        }
        if (n >= 0.5) {
            return { emoji: '🟡', label: 'Medium Confidence', klass: 'text-warning' };
        }
        return { emoji: '🔴', label: 'Low Confidence', klass: 'text-danger' };
    };

    CeAiTreatment.formatAction = function (action) {
        var map = {
            enhance_control: 'Enhance Control',
            add_control: 'Add Control',
            transfer_risk: 'Transfer Risk',
            accept_risk: 'Accept Risk',
            monitor: 'Monitor'
        };
        return map[action] || action || '—';
    };

    CeAiTreatment.formatStrategy = function (action) {
        var map = {
            enhance_control: 'Reduce Likelihood',
            add_control: 'Add Mitigation',
            transfer_risk: 'Transfer Risk',
            accept_risk: 'Accept Residual',
            monitor: 'Monitor & Review'
        };
        return map[action] || CeAiTreatment.formatAction(action);
    };

    CeAiTreatment.scenarioKey = function (scenario) {
        return (scenario.action || '') + ':' + (scenario.target_control_id || 0);
    };

    CeAiTreatment.scenarioMatchesKey = function (scenario, key) {
        if (!key || !scenario) {
            return false;
        }
        return scenario.action === key.action
            && Number(scenario.target_control_id || 0) === Number(key.target_control_id || 0);
    };

    CeAiTreatment.skeletonHtml = function (lines) {
        lines = lines || 3;
        var html = '';
        var widths = ['w-75', 'w-50', 'w-75', 'w-50'];
        for (var i = 0; i < lines; i++) {
            html += '<div class="ce-ai-skeleton ' + (widths[i % widths.length]) + '"></div>';
        }
        return html;
    };

    CeAiTreatment.costTier = function (cost) {
        var n = Number(cost);
        if (isNaN(n) || n <= 0) {
            return { label: 'Unknown', symbols: '—' };
        }
        if (n < 5000) {
            return { label: 'Low', symbols: '$' };
        }
        if (n < 25000) {
            return { label: 'Medium', symbols: '$$' };
        }
        if (n < 100000) {
            return { label: 'High', symbols: '$$$' };
        }
        return { label: 'Very High', symbols: '$$$$' };
    };

    CeAiTreatment.escapeHtml = function (text) {
        return $('<span>').text(text == null ? '' : String(text)).html();
    };

    CeAiTreatment.fetchJson = function (url, options) {
        options = options || {};
        var headers = $.extend({
            'Accept': 'application/json'
        }, options.headers || {});

        if (options.method && options.method.toUpperCase() === 'POST') {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-Token'] = CeAiTreatment.getCsrfToken();
        }

        return fetch(url, {
            method: options.method || 'GET',
            headers: headers,
            body: options.body ? JSON.stringify(options.body) : undefined,
            credentials: 'same-origin',
            signal: options.signal
        }).then(function (res) {
            return res.text().then(function (text) {
                var json;
                try {
                    json = text ? JSON.parse(text) : {};
                } catch (parseErr) {
                    var parseError = new Error('Invalid JSON response');
                    parseError.cause = parseErr;
                    throw parseError;
                }
                if (!res.ok || json.success === false) {
                    var err = new Error(json.message || json.error || 'Request failed');
                    err.payload = json;
                    throw err;
                }
                return json;
            });
        });
    };

    CeAiTreatment.apiGet = function (action, params, options) {
        var qs = $.param($.extend({ action: action }, params || {}));
        return CeAiTreatment.fetchJson(CeAiTreatment.getApiUrl() + '?' + qs, options || {});
    };

    CeAiTreatment.apiPost = function (action, body) {
        var payload = $.extend({}, body || {}, { action: action });
        return CeAiTreatment.fetchJson(CeAiTreatment.getApiUrl() + '?action=' + encodeURIComponent(action), {
            method: 'POST',
            body: payload
        });
    };

})(jQuery, window);
