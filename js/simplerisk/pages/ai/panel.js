(function ($, window) {
    'use strict';

    var CeAi = window.CeAiTreatment;

    function findPanels($scope) {
        var $root = $scope && $scope.length ? $scope : $(document);
        var $panels = $root.find('.ce-ai-decision-panel');
        if (!$panels.length && (!$scope || !$scope.length)) {
            $panels = $('.ce-ai-decision-panel');
        }
        return $panels;
    }

    function panelNeedsInit($panel) {
        if (!$panel.length) {
            return false;
        }
        if (!$panel.data('ceAiInitialized')) {
            return true;
        }
        return $panel.find('.ce-ai-skeleton').length > 0
            || ($panel.find('.ce-ai-advisor-content').text().indexOf('Loading advisor') !== -1);
    }

    function resolvePrimaryTab() {
        if ($('#target_risk').hasClass('active') || $('#target_risk').hasClass('show')) {
            return 'target_risk';
        }
        if ($('#mitigation').hasClass('active') || $('#mitigation').hasClass('show')) {
            return 'mitigation';
        }
        if (typeof window.srResolveTabHash === 'function') {
            var resolved = window.srResolveTabHash();
            if (resolved === 'target_risk' || resolved === 'mitigation') {
                return resolved;
            }
        }
        try {
            var tab = new URLSearchParams(window.location.search || '').get('tab') || '';
            if (tab === 'target_risk' || tab === 'mitigation') {
                return tab;
            }
        } catch (e) {
            // ignore
        }
        return 'target_risk';
    }

    function diKeyFromTabEl(el) {
        var id = (el && (el.id || $(el).attr('id'))) || '';
        if (id.indexOf('simulation') !== -1) {
            return 'simulation';
        }
        if (id.indexOf('feedback') !== -1) {
            return 'feedback';
        }
        if (id.indexOf('suggestions') !== -1) {
            return 'suggestions';
        }
        return 'advisor';
    }

    function decisionMountForPanel($panel) {
        var $mount = $panel.closest('#treatment-decision, #mitigation-decision, .treatment-decision-intel');
        if ($mount.length) {
            return $mount.first();
        }
        return $('#treatment-decision').first();
    }

    function persistDiState(diKey, $panel) {
        try {
            var url = new URL(window.location.href);
            var primary = resolvePrimaryTab();
            url.searchParams.set('tab', primary);
            if (diKey) {
                url.searchParams.set('di', diKey);
            } else {
                url.searchParams.delete('di');
            }
            var $mount = $panel && $panel.length ? decisionMountForPanel($panel) : $('#treatment-decision');
            var anchor = ($mount.attr('id') === 'mitigation-decision') ? 'mitigation-decision' : 'treatment-decision';
            url.hash = anchor;
            // replaceState keeps scroll position (unlike assigning location.hash).
            history.replaceState(null, '', url.pathname + url.search + url.hash);
        } catch (e) {
            // ignore
        }
    }

    function expandDecisionMount($mount) {
        if (!$mount || !$mount.length) {
            return;
        }
        var $collapse = $mount.find('.collapse').first();
        if (!$collapse.length || $collapse.hasClass('show')) {
            return;
        }
        var node = $collapse[0];
        if (typeof bootstrap !== 'undefined' && bootstrap.Collapse) {
            bootstrap.Collapse.getOrCreateInstance(node, { toggle: false }).show();
        } else {
            $collapse.addClass('show');
            $mount.find('.risk-flow-intel-toggle').removeClass('collapsed').attr('aria-expanded', 'true');
        }
    }

    function activateDiSubtab($panel, diKey) {
        if (!$panel || !$panel.length || !diKey) {
            return;
        }
        var $btn = $panel.find('[id^="ce-ai-tab-' + diKey + '"]').first();
        if (!$btn.length) {
            return;
        }
        if ($btn.hasClass('active')) {
            return;
        }
        if (typeof bootstrap !== 'undefined' && bootstrap.Tab) {
            bootstrap.Tab.getOrCreateInstance($btn[0]).show();
        } else {
            $btn.trigger('click');
        }
    }

    function scrollToDecisionMount($mount) {
        if (!$mount || !$mount.length || !$mount[0]) {
            return;
        }
        requestAnimationFrame(function () {
            requestAnimationFrame(function () {
                try {
                    $mount[0].scrollIntoView({ block: 'start', behavior: 'auto' });
                } catch (e) {
                    $mount[0].scrollIntoView(true);
                }
            });
        });
    }

    function shouldRestoreDiFromUrl() {
        var hash = (window.location.hash || '').replace(/^#/, '');
        if (hash === 'treatment-decision' || hash === 'mitigation-decision') {
            return true;
        }
        try {
            return !!(new URLSearchParams(window.location.search || '').get('di'));
        } catch (e) {
            return false;
        }
    }

    function restoreDiFromUrl() {
        if (!shouldRestoreDiFromUrl()) {
            return;
        }

        var hash = (window.location.hash || '').replace(/^#/, '');
        var di = '';
        try {
            di = new URLSearchParams(window.location.search || '').get('di') || '';
        } catch (e) {
            di = '';
        }

        var $mount = (hash === 'mitigation-decision')
            ? $('#mitigation-decision')
            : $('#treatment-decision');
        if (!$mount.length) {
            $mount = $('#treatment-decision, #mitigation-decision').first();
        }
        if (!$mount.length) {
            return;
        }

        expandDecisionMount($mount);

        var $panel = $mount.find('.ce-ai-decision-panel').first();
        if ($panel.length) {
            CeAi.setActivePanel($panel);
            if (di) {
                activateDiSubtab($panel, di);
            }
        }

        scrollToDecisionMount($mount);
    }

    CeAi.Panel = {
        init: function ($scope) {
            if (!CeAi || !CeAi.Advisor || !CeAi.Simulation || !CeAi.Feedback) {
                return;
            }

            findPanels($scope).each(function () {
                var $panel = $(this);
                if (!panelNeedsInit($panel)) {
                    return;
                }

                CeAi.setActivePanel($panel);
                $panel.data('ceAiInitialized', true);

                CeAi.Advisor.loaded = false;
                CeAi.Simulation.loaded = false;
                CeAi.Feedback.loaded = false;

                CeAi.Advisor.init();
                CeAi.Simulation.init();
                CeAi.Feedback.init();
            });
        },

        restoreFromUrl: restoreDiFromUrl
    };

    window.ceAiDecisionPanelInit = function ($scope) {
        CeAi.Panel.init($scope);
    };

    $(function () {
        CeAi.Panel.init($('.risk-details'));

        $(document).on(
            'shown.bs.tab',
            '[data-bs-target="#mitigation"], [data-bs-target="#target_risk"], ' +
            '[data-bs-target="#treatment-decision"], [data-bs-target="#mitigation-decision"]',
            function (e) {
                var target = $(e.target).attr('data-bs-target');
                if (target) {
                    CeAi.Panel.init($(target));
                }
            }
        );

        // Persist Decision Intelligence subtab in URL without jumping to page top.
        $(document).on(
            'shown.bs.tab',
            '.ce-ai-decision-panel .nav-tabs [data-bs-toggle="tab"], .ce-ai-decision-panel .nav-tabs [data-bs-toggle="pill"]',
            function (e) {
                var $btn = $(e.target).closest('[data-bs-toggle="tab"], [data-bs-toggle="pill"]');
                var $panel = $btn.closest('.ce-ai-decision-panel');
                if (!$panel.length) {
                    return;
                }
                CeAi.setActivePanel($panel);
                persistDiState(diKeyFromTabEl($btn[0]), $panel);
            }
        );

        document.addEventListener('ce:hydrated', function (e) {
            var detail = e && e.detail ? e.detail : {};
            var tab = detail.tab || '';
            if (tab === 'mitigation') {
                CeAi.Panel.init($('#mitigation'));
                CeAi.Panel.init($('#mitigation-decision'));
            } else if (tab === 'target_risk') {
                CeAi.Panel.init($('#target_risk'));
                CeAi.Panel.init($('#treatment-decision'));
            } else {
                CeAi.Panel.init($('.risk-details'));
            }
            // Hydration can recreate the collapsible; re-apply deep link after DOM settles.
            if (shouldRestoreDiFromUrl()) {
                setTimeout(restoreDiFromUrl, 0);
            }
        });

        // After tabs:logic activates the primary tab (and may scroll to top), restore DI panel.
        setTimeout(restoreDiFromUrl, 0);
        setTimeout(restoreDiFromUrl, 250);
    });

})(jQuery, window);
