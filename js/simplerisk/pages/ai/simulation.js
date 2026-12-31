(function ($, window) {
    'use strict';

    var CeAi = window.CeAiTreatment;

    CeAi.Simulation = {
        loaded: false,
        state: null,

        init: function () {
            var panel = CeAi.getPanel();
            if (!panel.length || !CeAi.isEnabled('simulation')) {
                CeAi.panelFind('.ce-ai-simulation-content').html(
                    '<p class="text-muted small mb-0">Scenario simulation is not enabled.</p>'
                );
                return;
            }

            panel.find('[id^="ce-ai-tab-simulation"]').off('shown.bs.tab.ceAiSim').on('shown.bs.tab.ceAiSim', function () {
                CeAi.setActivePanel(panel);
                if (!CeAi.Simulation.loaded && !panel.data('ceAiSimLoaded')) {
                    CeAi.Simulation.load();
                }
            });
        },

        load: function () {
            var self = this;
            var panel = CeAi.getPanel();
            var riskId = CeAi.getRiskId();
            var $content = CeAi.panelFind('.ce-ai-simulation-content');

            $content.addClass('ce-ai-panel-loading').html(CeAi.skeletonHtml(4));

            CeAi.apiPost('compare', { risk_id: riskId })
                .then(function (res) {
                    self.loaded = true;
                    if (panel.length) {
                        panel.data('ceAiSimLoaded', true);
                    }
                    self.state = res.data || null;
                    self.render(res.data);
                })
                .catch(function (err) {
                    $content.html(
                        '<div class="alert alert-warning py-2 mb-0 small">'
                        + CeAi.escapeHtml(err.message || 'Simulation failed')
                        + '</div>'
                    );
                })
                .finally(function () {
                    $content.removeClass('ce-ai-panel-loading');
                });
        },

        render: function (data) {
            var $content = CeAi.panelFind('.ce-ai-simulation-content');
            var scenarios = (data && data.scenarios) || [];
            var ranking = (data && data.ranking) || {};
            var baseline = data && data.baseline ? Number(data.baseline.risk_score) : null;

            if (!scenarios.length) {
                $content.html('<p class="text-muted small mb-0">No scenarios available for this risk.</p>');
                return;
            }

            var sorted = scenarios.slice().sort(function (a, b) {
                return Number(a.after.risk_score) - Number(b.after.risk_score);
            });

            var letters = ['A', 'B', 'C', 'D', 'E', 'F'];
            var html = '<div class="fw-semibold mb-2"><i class="fa fa-flask text-warning me-1"></i>Scenario Comparison</div>';

            sorted.slice(0, 6).forEach(function (scenario, idx) {
                var isBest = CeAi.scenarioMatchesKey(scenario, ranking.best_scenario);
                var label = 'Scenario ' + (letters[idx] || String(idx + 1));
                if (isBest) {
                    label += ' <span class="badge bg-primary">Best</span> <span title="AI recommended best">⭐</span>';
                }

                var after = Number(scenario.after.risk_score || 0);
                var confidence = Number(scenario.confidence || 0);
                var reduction = Number(scenario.impact.risk_reduction_absolute || 0);
                var ce = reduction > 0 ? (reduction / Math.max(after, 1)).toFixed(2) : confidence.toFixed(2);
                var cost = CeAi.costTier(scenario.cost);

                html += '<div class="ce-ai-scenario-card' + (isBest ? ' ce-ai-scenario-best' : '') + '">'
                    + '<div class="ce-ai-scenario-label">' + label + '</div>'
                    + '<div class="small mt-1">'
                    + CeAi.escapeHtml(CeAi.formatAction(scenario.action))
                    + (scenario.target_control_id ? ' · #' + scenario.target_control_id : '')
                    + '</div>'
                    + '<div class="small text-muted">Risk: <strong>' + after.toFixed(1) + '</strong>'
                    + (baseline != null ? ' (from ' + baseline.toFixed(1) + ')' : '')
                    + ' · Cost: ' + CeAi.escapeHtml(cost.symbols)
                    + ' · CE: ' + ce
                    + ' · ' + CeAi.confidenceMeta(confidence).emoji + ' '
                    + confidence.toFixed(2)
                    + '</div>'
                    + '</div>';
            });

            if (sorted.length > 6) {
                html += '<p class="text-muted small mb-2">+' + (sorted.length - 6) + ' more scenarios</p>';
            }

            html += '<div class="d-flex gap-2">'
                + '<button type="button" class="btn btn-sm btn-outline-primary ce-ai-compare-refresh">Refresh</button>'
                + '<button type="button" class="btn btn-sm btn-outline-secondary ce-ai-apply-best" disabled title="Manual apply only">Apply Best</button>'
                + '</div>';

            $content.html(html);

            $content.find('.ce-ai-compare-refresh').on('click', function () {
                CeAi.Simulation.loaded = false;
                CeAi.Simulation.load();
            });
        }
    };

})(jQuery, window);
