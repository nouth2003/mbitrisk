(function ($, window) {
    'use strict';

    var CeAi = window.CeAiTreatment;

    CeAi.Dashboard = {
        charts: {},

        init: function () {
            var page = CeAi.getDashboard();
            if (!page.length) {
                return;
            }
            this.load();
        },

        load: function () {
            var self = this;

            CeAi.apiGet('insights')
                .then(function (res) {
                    self.render(res.data || {});
                })
                .catch(function (err) {
                    $('.ce-ai-kpi-row').prepend(
                        '<div class="col-12"><div class="alert alert-warning py-2 small mb-0">'
                        + CeAi.escapeHtml(err.message || 'Dashboard data unavailable')
                        + '</div></div>'
                    );
                });
        },

        render: function (data) {
            var summary = data.summary || {};
            var calibration = data.calibration || {};
            var widgets = data.calibration_widgets || {};

            $('.ce-ai-kpi-alignment').text(
                summary.alignment_rate != null
                    ? Math.round(Number(summary.alignment_rate) * 100) + '%'
                    : '—'
            );
            $('.ce-ai-kpi-quality').text(
                summary.avg_quality_score != null
                    ? Number(summary.avg_quality_score).toFixed(2)
                    : '—'
            );
            $('.ce-ai-kpi-confidence').text(
                calibration.global_confidence_factor != null
                    ? Number(calibration.global_confidence_factor).toFixed(2)
                    : '—'
            );
            $('.ce-ai-kpi-decisions').text(summary.total_decisions != null ? summary.total_decisions : '—');

            this.renderDeviations(data.risk_hotspots || []);
            this.renderPatterns(data.patterns || []);
            this.renderCharts(widgets);
        },

        renderDeviations: function (hotspots) {
            var $tbody = $('.ce-ai-deviations-table tbody');
            $tbody.empty();

            if (!hotspots.length) {
                $tbody.append('<tr><td colspan="4" class="text-muted small">No deviation data yet</td></tr>');
                return;
            }

            hotspots.forEach(function (row) {
                $tbody.append(
                    '<tr>'
                    + '<td><a href="../management/view.php?id=' + encodeURIComponent(row.risk_id) + '">'
                    + CeAi.escapeHtml(String(row.risk_id)) + '</a></td>'
                    + '<td>+' + Number(row.avg_delta_pct || 0).toFixed(0) + '%</td>'
                    + '<td>—</td>'
                    + '<td>' + CeAi.escapeHtml(String(row.sample_count || 0)) + '</td>'
                    + '</tr>'
                );
            });
        },

        renderPatterns: function (patterns) {
            var $list = $('.ce-ai-patterns-list');
            $list.empty();

            if (!patterns.length) {
                $list.append('<li class="list-group-item text-muted small">No pattern signals detected</li>');
                return;
            }

            patterns.slice(0, 8).forEach(function (p) {
                var severity = p.severity || 'info';
                var icon = severity === 'high' ? '🔴' : (severity === 'medium' ? '🟡' : '🔵');
                $list.append(
                    '<li class="list-group-item small">'
                    + icon + ' ' + CeAi.escapeHtml(p.explanation || p.type || 'Pattern')
                    + (p.frequency ? ' <span class="text-muted">(' + p.frequency + '×)</span>' : '')
                    + '</li>'
                );
            });
        },

        renderCharts: function (widgets) {
            if (typeof Chart === 'undefined') {
                return;
            }

            var trends = widgets.decision_quality_trends || [];
            var alignment = widgets.ai_human_alignment || {};

            this.destroyCharts();

            var qualityCtx = document.getElementById('ce-ai-chart-quality');
            if (qualityCtx && trends.length) {
                this.charts.quality = new Chart(qualityCtx, {
                    type: 'line',
                    data: {
                        labels: trends.map(function (t) { return t.period; }),
                        datasets: [{
                            label: 'Avg Quality',
                            data: trends.map(function (t) { return t.avg_quality_score; }),
                            borderColor: '#0d6efd',
                            tension: 0.2,
                            fill: false
                        }]
                    },
                    options: {
                        responsive: true,
                        scales: { y: { min: 0, max: 1 } }
                    }
                });
            }

            var alignCtx = document.getElementById('ce-ai-chart-alignment');
            if (alignCtx) {
                var matchRate = Number(alignment.match_rate || 0);
                var mismatch = Math.max(0, 1 - matchRate);
                this.charts.alignment = new Chart(alignCtx, {
                    type: 'bar',
                    data: {
                        labels: ['Decisions'],
                        datasets: [
                            {
                                label: 'Aligned',
                                data: [matchRate],
                                backgroundColor: '#198754'
                            },
                            {
                                label: 'Override',
                                data: [mismatch],
                                backgroundColor: '#dc3545'
                            }
                        ]
                    },
                    options: {
                        responsive: true,
                        scales: {
                            x: { stacked: true },
                            y: { stacked: true, max: 1 }
                        }
                    }
                });
            }
        },

        destroyCharts: function () {
            var self = this;
            Object.keys(this.charts).forEach(function (key) {
                if (self.charts[key]) {
                    self.charts[key].destroy();
                }
            });
            this.charts = {};
        }
    };

    $(function () {
        CeAi.Dashboard.init();
    });

})(jQuery, window);
