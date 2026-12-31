/**
 * Strategy-driven treatment panels UI (capabilities, banners, controls panel visibility).
 */
(function ($) {
    'use strict';

    function parseCapabilities($host) {
        var raw = $host.attr('data-treatment-capabilities');
        if (!raw) {
            return null;
        }
        try {
            return JSON.parse(raw);
        } catch (e) {
            return null;
        }
    }

    function applyCapabilities($root, caps) {
        if (!caps) {
            return;
        }

        var $host = $root.find('.treatment-subtabs').first();
        var $controlsScope = $root.find('#treatment-controls-scope, [data-treatment-controls-scope]').first();
        var $controlsPane = $controlsScope.length ? $controlsScope : $root.find('#treatment-controls');
        if (caps.show_controls_tab) {
            $controlsPane.removeClass('d-none');
        } else {
            $controlsPane.addClass('d-none');
        }

        // Target Risk: only show strategy tip banners for avoid/transfer/accept (caps.banner).
        var $treatmentBanner = $root.find('.treatment-strategy-banner').not('[data-treatment-banner-context="mitigation"]');
        if (caps.banner) {
            if (!$treatmentBanner.length) {
                $treatmentBanner = $('<div class="alert alert-info treatment-strategy-banner py-2 small mb-2" role="status" data-treatment-banner="1"></div>');
                $host.before($treatmentBanner);
            }
            var treatmentPrefix = 'Strategy: ' + (caps.strategy || '');
            $treatmentBanner.html('<strong>' + treatmentPrefix + ' — ' + caps.banner + '</strong>').show();
        } else {
            $treatmentBanner.remove();
        }

        var strategyKey = String(caps.strategy || 'mitigate').toLowerCase();
        var strategyLabelMap = {
            mitigate: 'Target',
            avoid: 'Avoid',
            transfer: 'Transfer',
            accept: 'Accept'
        };
        var $strategyBadge = $('.risk-status-bar .badge-strategy');
        if ($strategyBadge.length) {
            $strategyBadge
                .attr('data-strategy', strategyKey)
                .text(strategyLabelMap[strategyKey] || strategyKey);
        }

        $root.find('.risk-flow-lia-panel--edit [name="target_likelihood"], .risk-flow-lia-panel--edit [name="target_impact"]')
            .prop('disabled', !caps.show_target_li);

        if (!caps.show_target_li) {
            $root.find('.risk-flow-lia-panel--edit').remove();
        }

        if (!caps.allow_controls) {
            $controlsPane.find('input, select, textarea, button').prop('disabled', true);
        }
    }

    function fetchCapabilities(riskId) {
        return $.getJSON(BASE_URL + '/api/management/risk/treatment/capabilities', { risk_id: riskId });
    }

    function onStrategyChange() {
        var $input = $(this);
        var $panel = $input.closest('.target-treatment-strategy-panel');
        var strategy = $input.val();
        $panel.find('.target-treatment-transfer-wrap').toggle(strategy === 'transfer');
        $panel.find('.target-treatment-accept-wrap').toggle(strategy === 'accept');

        var $root = $input.closest('#target_risk');
        var $host = $root.find('.treatment-subtabs').first();
        var riskId = parseInt($host.data('risk-id'), 10) || 0;
        if (!riskId) {
            return;
        }

        fetchCapabilities(riskId).done(function (res) {
            if (res && res.data) {
                $host.attr('data-treatment-capabilities', JSON.stringify(res.data));
                applyCapabilities($root, res.data);
            }
        });
    }

    function initTreatmentSubtabs($root) {
        var $host = $root.find('.treatment-subtabs').first();
        if (!$host.length) {
            return;
        }
        var riskId = parseInt($host.data('risk-id'), 10) || 0;
        var embedded = parseCapabilities($host);

        if (riskId > 0) {
            fetchCapabilities(riskId).done(function (res) {
                if (!res || !res.data) {
                    if (embedded) {
                        applyCapabilities($root, embedded);
                    }
                    return;
                }
                var serverCaps = res.data;
                if (embedded && embedded.strategy && serverCaps.strategy && embedded.strategy !== serverCaps.strategy) {
                    $host.attr('data-treatment-capabilities', JSON.stringify(serverCaps));
                    applyCapabilities($root, serverCaps);
                    if (typeof callbackAfterRefreshTab === 'function') {
                        var tabContainer = $root.closest('.tab-data');
                        if (!tabContainer.length) {
                            tabContainer = $root.closest('.risk-details');
                        }
                        if (tabContainer.length) {
                            callbackAfterRefreshTab(tabContainer, 3);
                        }
                    }
                    return;
                }
                $host.attr('data-treatment-capabilities', JSON.stringify(serverCaps));
                applyCapabilities($root, serverCaps);
            }).fail(function () {
                if (embedded) {
                    applyCapabilities($root, embedded);
                }
            });
        } else if (embedded) {
            applyCapabilities($root, embedded);
        }
    }

    /**
     * Reload capabilities after the parent Target Risk tab is shown.
     */
    function refreshTargetRiskStrategyUi($root) {
        $root = ($root && $root.length) ? $root : $('#target_risk');
        if (!$root.length) {
            return;
        }
        initTreatmentSubtabs($root);
    }

    $(function () {
        $('#target_risk').each(function () {
            initTreatmentSubtabs($(this));
        });

        if (!window.targetTreatmentStrategyBound) {
            window.targetTreatmentStrategyBound = true;
            $(document).on('change', 'input[name=treatment_strategy]', onStrategyChange);
            $(document).on('click', '.treatment-strategy-goto-treatment-tab', function (e) {
                e.preventDefault();
                var $tab = $('#tab_target_risk');
                if ($tab.length) {
                    if (typeof window.srBootstrapTabShow === 'function') {
                        window.srBootstrapTabShow($tab);
                    } else if (typeof bootstrap !== 'undefined' && bootstrap.Tab) {
                        bootstrap.Tab.getOrCreateInstance($tab[0]).show();
                    }
                }
            });

            if (typeof bootstrap !== 'undefined' && bootstrap.Tooltip) {
                document.querySelectorAll('.risk-status-bar [data-bs-toggle="tooltip"]').forEach(function (el) {
                    bootstrap.Tooltip.getOrCreateInstance(el);
                });
            }
        }
    });

    window.treatmentStrategyUi = {
        applyCapabilities: applyCapabilities,
        initTreatmentSubtabs: initTreatmentSubtabs,
        fetchCapabilities: fetchCapabilities,
        refreshTargetRiskStrategyUi: refreshTargetRiskStrategyUi
    };
})(jQuery);
