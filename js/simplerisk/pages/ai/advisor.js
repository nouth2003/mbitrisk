(function ($, window) {
    'use strict';

    var CeAi = window.CeAiTreatment;

    CeAi.Advisor = {
        state: null,
        loaded: false,

        init: function () {
            var panel = CeAi.getPanel();
            if (!panel.length || !CeAi.isEnabled('advisor')) {
                CeAi.panelFind('.ce-ai-advisor-content').html(
                    '<p class="text-muted small mb-0">AI advisor is not enabled.</p>'
                );
                return;
            }

            if (panel.data('ceAiAdvisorLoaded') || this.loaded) {
                return;
            }
            panel.data('ceAiAdvisorLoaded', true);
            this.loaded = true;
            this.load();
        },

        load: function () {
            var self = this;
            var riskId = CeAi.getRiskId();
            var $content = CeAi.panelFind('.ce-ai-advisor-content');

            if (!riskId) {
                $content.html('<p class="text-muted small mb-0">Risk ID not available.</p>');
                CeAi.setPanelStatus('Unavailable', 'bg-warning');
                return;
            }

            if (!CeAi.isAdvisorConfigured()) {
                $content.html(
                    '<div class="alert alert-warning py-2 mb-0 small">'
                    + 'AI provider is not configured. Set an API key in Admin → Artificial Intelligence.'
                    + '</div>'
                );
                CeAi.setPanelStatus('Not configured', 'bg-warning');
                return;
            }

            $content.addClass('ce-ai-panel-loading');
            $content.html(CeAi.skeletonHtml(4));
            CeAi.setPanelStatus('Loading…', 'bg-secondary');

            var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
            var timeoutId = window.setTimeout(function () {
                if (controller) {
                    controller.abort();
                }
            }, 60000);

            CeAi.apiGet('advisor', { risk_id: riskId }, controller ? { signal: controller.signal } : {})
                .then(function (res) {
                    self.state = res.data || null;
                    self.render(res.data);
                    CeAi.setPanelStatus('Advisor ready', 'bg-success');
                })
                .catch(function (err) {
                    $content.html(
                        '<div class="alert alert-warning py-2 mb-0 small">'
                        + CeAi.escapeHtml(err.name === 'AbortError' ? 'Advisor request timed out.' : (err.message || 'Failed to load advisor'))
                        + '</div>'
                    );
                    CeAi.setPanelStatus('Unavailable', 'bg-warning');
                })
                .finally(function () {
                    window.clearTimeout(timeoutId);
                    $content.removeClass('ce-ai-panel-loading');
                });
        },

        render: function (data) {
            var $content = CeAi.panelFind('.ce-ai-advisor-content');
            if (!data || !data.recommendation) {
                $content.html('<p class="text-muted small mb-0">No recommendation available.</p>');
                return;
            }

            var rec = data.recommendation;
            var meta = CeAi.confidenceMeta(rec.confidence);
            var current = data.risk_scores && data.risk_scores.current != null
                ? Number(data.risk_scores.current)
                : Number(CeAi.getPanel().data('current-score'));
            var expectedAfter = !isNaN(current) ? Math.max(0, current * 0.7).toFixed(1) : '—';

            if (data.simulation_hint && data.simulation_hint.after_risk_score != null) {
                expectedAfter = data.simulation_hint.after_risk_score;
            }

            var whyItems = [];
            if (rec.reasoning) {
                whyItems.push(rec.reasoning);
            }
            if (rec.supporting_data && typeof rec.supporting_data === 'object') {
                Object.keys(rec.supporting_data).forEach(function (key) {
                    var val = rec.supporting_data[key];
                    if (val != null && val !== '') {
                        whyItems.push(key.replace(/_/g, ' ') + ': ' + val);
                    }
                });
            }

            var calTip = '';
            if (data.calibration) {
                calTip = 'Calibration: global factor '
                    + (data.calibration.global_confidence_factor || 1)
                    + ', risk factor ' + (data.calibration.risk_factor || 1);
            }

            var whyHtml = whyItems.length
                ? '<ul class="ce-ai-why-list">' + whyItems.map(function (w) {
                    return '<li>' + CeAi.escapeHtml(w) + '</li>';
                }).join('') + '</ul>'
                : '<p class="text-muted small mb-0">No detailed reasoning provided.</p>';

            var controlLabel = rec.target_control_id
                ? 'Control #' + rec.target_control_id
                : '—';

            $content.html(
                '<div class="ce-ai-advisor-card">'
                + '<div class="fw-semibold mb-2"><i class="fa fa-lightbulb text-primary me-1"></i>AI Recommendation</div>'
                + '<div class="row g-2 small">'
                + '<div class="col-sm-6"><span class="text-muted">Strategy:</span> '
                + CeAi.escapeHtml(CeAi.formatStrategy(rec.recommended_action)) + '</div>'
                + '<div class="col-sm-6"><span class="text-muted">Target:</span> ' + CeAi.escapeHtml(controlLabel) + '</div>'
                + '<div class="col-sm-6"><span class="text-muted">Expected Risk ↓:</span> '
                + (!isNaN(current) ? current.toFixed(1) + ' → ' + expectedAfter : '—') + '</div>'
                + '<div class="col-sm-6"><span class="text-muted">Confidence:</span> '
                + '<span class="ce-ai-confidence-badge ' + meta.klass + '"'
                + (calTip ? ' title="' + CeAi.escapeHtml(calTip) + '"' : '')
                + '>' + meta.emoji + ' ' + Number(rec.confidence).toFixed(2) + '</span></div>'
                + '</div>'
                + '<div class="mt-2"><span class="text-muted small">Why:</span>' + whyHtml + '</div>'
                + '<div class="mt-2 d-flex gap-2 flex-wrap">'
                + '<button type="button" class="btn btn-sm btn-primary ce-ai-apply-scenario" disabled title="Manual apply only — review simulation first">Apply Scenario</button>'
                + '<button type="button" class="btn btn-sm btn-outline-secondary ce-ai-view-simulation">View Simulation</button>'
                + '</div>'
                + '</div>'
            );

            $content.find('.ce-ai-view-simulation').on('click', function () {
                $('#ce-ai-tab-simulation').tab('show');
                if (CeAi.Simulation && !CeAi.Simulation.loaded) {
                    CeAi.Simulation.load();
                }
            });
        }
    };

})(jQuery, window);
