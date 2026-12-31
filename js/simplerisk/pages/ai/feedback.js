(function ($, window) {
    'use strict';

    var CeAi = window.CeAiTreatment;

    CeAi.Feedback = {
        loaded: false,

        init: function () {
            var panel = CeAi.getPanel();
            if (!panel.length || !CeAi.isEnabled('feedback')) {
                CeAi.panelFind('.ce-ai-feedback-content').html(
                    '<p class="text-muted small mb-0">Decision feedback is not enabled.</p>'
                );
                return;
            }

            panel.find('[id^="ce-ai-tab-feedback"]').off('shown.bs.tab.ceAiFb').on('shown.bs.tab.ceAiFb', function () {
                CeAi.setActivePanel(panel);
                if (!CeAi.Feedback.loaded && !panel.data('ceAiFeedbackLoaded')) {
                    CeAi.Feedback.load();
                }
            });
        },

        load: function () {
            var self = this;
            var panel = CeAi.getPanel();
            var riskId = CeAi.getRiskId();
            var $content = CeAi.panelFind('.ce-ai-feedback-content');

            $content.addClass('ce-ai-panel-loading').html(CeAi.skeletonHtml(3));

            CeAi.apiGet('feedback', { risk_id: riskId })
                .then(function (res) {
                    self.loaded = true;
                    if (panel.length) {
                        panel.data('ceAiFeedbackLoaded', true);
                    }
                    self.render(res.data);
                })
                .catch(function (err) {
                    $content.html(
                        '<div class="alert alert-warning py-2 mb-0 small">'
                        + CeAi.escapeHtml(err.message || 'Feedback unavailable')
                        + '</div>'
                    );
                })
                .finally(function () {
                    $content.removeClass('ce-ai-panel-loading');
                });
        },

        render: function (data) {
            var $content = CeAi.panelFind('.ce-ai-feedback-content');

            if (!data || data.status === 'empty') {
                $content.html(
                    '<div class="text-center py-3">'
                    + '<p class="text-muted mb-1">No outcome data yet</p>'
                    + '<p class="small text-muted mb-0">Decision quality = 0 · Awaiting actual outcome</p>'
                    + '</div>'
                );
                return;
            }

            if (data.status === 'awaiting_outcome') {
                $content.html(
                    '<div class="py-2">'
                    + '<div class="fw-semibold mb-2"><i class="fa fa-sync text-info me-1"></i>Decision Feedback</div>'
                    + '<p class="small mb-1">Your Decision: '
                    + CeAi.escapeHtml(CeAi.formatAction(data.decision.selected_action))
                    + (data.decision.target_control_id ? ' #' + data.decision.target_control_id : '')
                    + '</p>'
                    + '<p class="text-muted small mb-0">Awaiting actual outcome</p>'
                    + '</div>'
                );
                return;
            }

            var aligned = data.alignment && data.alignment.matches_best_scenario;
            var alignIcon = aligned ? '✅' : '❌';
            var alignClass = aligned ? 'ce-ai-align-yes' : 'ce-ai-align-no';
            var perf = data.performance || {};
            var delta = perf.delta_pct;
            var deltaHtml = delta == null ? '—' : (delta > 0 ? '+' : '') + Number(delta).toFixed(0) + '%';
            var deltaClass = delta != null && Math.abs(delta) > 25 ? 'text-danger' : 'text-muted';

            var flags = data.flags || {};
            var flagKeys = Object.keys(flags).filter(function (k) { return flags[k]; });

            var flagsHtml = flagKeys.length
                ? '<ul class="ce-ai-why-list">' + flagKeys.map(function (f) {
                    return '<li>' + CeAi.escapeHtml(f) + '</li>';
                }).join('') + '</ul>'
                : '<p class="text-muted small mb-0">No flags</p>';

            $content.html(
                '<div class="fw-semibold mb-2"><i class="fa fa-sync text-info me-1"></i>Decision Feedback</div>'
                + '<div class="row g-2 small">'
                + '<div class="col-sm-6">Your Decision: '
                + CeAi.escapeHtml(CeAi.formatAction(data.decision.selected_action))
                + (data.decision.target_control_id ? ' #' + data.decision.target_control_id : '')
                + '</div>'
                + '<div class="col-sm-6">Alignment: <span class="' + alignClass + '">' + alignIcon + '</span></div>'
                + '<div class="col-sm-4">Expected Risk: ' + (perf.expected_after_risk_score != null ? Number(perf.expected_after_risk_score).toFixed(1) : '—') + '</div>'
                + '<div class="col-sm-4">Actual Risk: ' + (perf.actual_after_risk_score != null ? Number(perf.actual_after_risk_score).toFixed(1) : '—') + '</div>'
                + '<div class="col-sm-4">Delta: <span class="' + deltaClass + '">' + deltaHtml + '</span></div>'
                + '<div class="col-sm-6">Decision Quality: '
                + Number((data.decision_quality && data.decision_quality.score) || 0).toFixed(2)
                + '</div>'
                + '</div>'
                + '<div class="mt-2"><span class="text-muted small">Flags:</span>' + flagsHtml + '</div>'
            );
        }
    };

})(jQuery, window);
