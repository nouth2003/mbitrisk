(function ($) {
    'use strict';

    function getPanel() {
        return $('#ce-optimization-panel');
    }

    function getCsrfToken() {
        var token = $('#ce_opt_csrf_token').val();
        if (token) {
            return token;
        }
        var legacy = $('#_token_value').val();
        if (legacy && typeof legacy === 'string' && legacy.indexOf('csrf_token') !== -1) {
            var match = legacy.match(/csrf_token[=:]([a-f0-9]+)/i);
            if (match && match[1]) {
                return match[1];
            }
        }
        return '';
    }

    function getApiUrl() {
        var panel = getPanel();
        return panel.data('api-url') || '../api/optimize_controls.php';
    }

    function getRiskId() {
        return parseInt(getPanel().data('risk-id'), 10) || 0;
    }

    function getBaseline() {
        return parseFloat(getPanel().data('baseline-score')) || 0;
    }

    function getLabels() {
        var t = $('#ce-opt-solution-labels');
        return {
            solution: t.data('solution') || 'Solution',
            best: t.data('best') || 'Best',
            riskScore: t.data('risk-score') || 'Risk Score',
            riskReduction: t.data('risk-reduction') || 'Risk Reduction',
            totalCost: t.data('total-cost') || 'Total Cost',
            totalTime: t.data('total-time') || 'Total Time',
            why: t.data('why') || 'Why selected',
            apply: t.data('apply') || 'Apply Scenario Preview',
            controlId: t.data('control-id') || 'Control ID',
            type: t.data('type') || 'Type',
            effect: t.data('effect') || 'Effect (L/I)',
            cost: t.data('cost') || 'Cost'
        };
    }

    function setLoading(on) {
        $('#ce-opt-loading').toggleClass('d-none', !on);
        $('#btn_run_optimization').prop('disabled', on);
    }

    function showError(msg) {
        var $err = $('#ce-opt-error');
        $err.text(msg).removeClass('d-none');
    }

    function clearError() {
        $('#ce-opt-error').addClass('d-none').text('');
    }

    function impactBadgeClass(level) {
        if (level === 'high') {
            return 'bg-danger';
        }
        if (level === 'medium') {
            return 'bg-warning text-dark';
        }
        return 'bg-secondary';
    }

    function formatMoney(n) {
        return '$' + Number(n).toLocaleString(undefined, { maximumFractionDigits: 0 });
    }

    function postJson(payload) {
        var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
        var timeoutId = controller ? window.setTimeout(function () {
            controller.abort();
        }, 120000) : null;

        return fetch(getApiUrl(), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': getCsrfToken()
            },
            body: JSON.stringify(payload),
            signal: controller ? controller.signal : undefined
        }).then(function (res) {
            return res.text().then(function (text) {
                if (timeoutId) {
                    window.clearTimeout(timeoutId);
                }
                var data = {};
                if (text) {
                    try {
                        data = JSON.parse(text);
                    } catch (parseErr) {
                        return {
                            ok: false,
                            status: res.status,
                            data: { success: false, error: 'invalid_json', message: text.substring(0, 200) }
                        };
                    }
                }
                return { ok: res.ok, status: res.status, data: data };
            });
        }).catch(function (err) {
            if (timeoutId) {
                window.clearTimeout(timeoutId);
            }
            throw err;
        });
    }

    function collectConstraints() {
        var budget = parseFloat($('#opt_budget').val(), 10);
        var maxControls = parseInt($('#opt_max_controls').val(), 10);
        var timeMax = parseInt($('#opt_time').val(), 10);
        var targetRaw = $('#opt_target_score').val();
        var target = targetRaw === '' || targetRaw === null ? null : parseFloat(targetRaw, 10);
        var strategy = $('#opt_strategy').val() || 'auto';

        return {
            budget_max: budget,
            max_controls: maxControls,
            time_max: timeMax > 0 ? timeMax : 90,
            target_risk_score: target,
            strategy: strategy
        };
    }

    function validateConstraints(c) {
        if (!c.budget_max || c.budget_max <= 0) {
            return 'Budget must be greater than zero.';
        }
        if (!c.max_controls || c.max_controls <= 0) {
            return 'Max controls must be greater than zero.';
        }
        return null;
    }

    function updateComparison(baseline, optimized) {
        var reductionPct = baseline > 0 ? Math.round(((baseline - optimized) / baseline) * 100) : 0;
        $('#ce-opt-comparison').removeClass('d-none');
        $('#ce-opt-baseline-display').text(baseline);
        $('#ce-opt-optimized-display').text(optimized);
        $('#ce-opt-reduction-display').text('\u2193 ' + reductionPct + '%');

        var total = Math.max(baseline, optimized, 1);
        var baseW = Math.round((baseline / total) * 100);
        var optW = Math.round((optimized / total) * 100);
        $('#ce-opt-bar-baseline').css('width', baseW + '%');
        $('#ce-opt-bar-optimized').css('width', optW + '%');
    }

    function renderSolutions(solutions, baseline) {
        var labels = getLabels();
        var $container = $('#ce-opt-results');
        $container.empty().removeClass('d-none');
        $('#ce-opt-results-empty').addClass('d-none');

        var best = solutions[0];
        if (best) {
            updateComparison(baseline, best.risk_score);
        }

        solutions.forEach(function (sol, idx) {
            var rank = sol.rank || (idx + 1);
            var isBest = !!sol.is_best;
            var cardClass = 'card mb-3 ce-opt-solution-card';
            if (isBest) {
                cardClass += ' border-success shadow-sm';
            }

            var header = labels.solution + ' #' + rank;
            if (isBest) {
                header += ' <span class="badge bg-success ms-2">' + labels.best + '</span>';
            }

            var rowsHtml = '';
            (sol.control_rows || []).forEach(function (row) {
                var tooltip = 'L: ' + row.effect_l + '%, I: ' + row.effect_i + '% | ' +
                    labels.cost + ': ' + formatMoney(row.cost);
                if (row.description) {
                    tooltip += ' | ' + String(row.description).substring(0, 120);
                }
                rowsHtml += '<tr title="' + $('<div>').text(tooltip).html() + '">' +
                    '<td>' + row.control_id + '</td>' +
                    '<td>' + $('<div>').text(row.type || '').html() + '</td>' +
                    '<td>' + row.effect_l + '% / ' + row.effect_i + '%</td>' +
                    '<td>' + formatMoney(row.cost) + '</td>' +
                    '</tr>';
            });

            var whyHtml = '<ul class="mb-0 ps-3">';
            (sol.why_selected || []).forEach(function (w) {
                var badge = impactBadgeClass(w.impact || 'medium');
                whyHtml += '<li>Control ' + w.control_id + ' &rarr; ' +
                    $('<span>').text(w.reason).html() +
                    ' <span class="badge ' + badge + ' ms-1">' + (w.impact || 'medium') + '</span></li>';
            });
            whyHtml += '</ul>';

            var controlsJson = JSON.stringify(sol.controls || []);
            var reductionPct = sol.risk_reduction_percent != null ? sol.risk_reduction_percent : 0;

            var body = '<div class="card-body p-3">' +
                '<div class="row mb-3">' +
                '<div class="col-md-3"><strong>' + labels.riskScore + '</strong><br>' + sol.risk_score + '</div>' +
                '<div class="col-md-3"><strong>' + labels.riskReduction + '</strong><br>-' + reductionPct + '%</div>' +
                '<div class="col-md-3"><strong>' + labels.totalCost + '</strong><br>' + formatMoney(sol.total_cost) + '</div>' +
                '<div class="col-md-3"><strong>' + labels.totalTime + '</strong><br>' + sol.total_time + ' days</div>' +
                '</div>' +
                '<div class="table-responsive mb-3"><table class="table table-sm table-bordered mb-0">' +
                '<thead><tr><th>' + labels.controlId + '</th><th>' + labels.type + '</th><th>' + labels.effect + '</th><th>' + labels.cost + '</th></tr></thead>' +
                '<tbody>' + rowsHtml + '</tbody></table></div>' +
                '<p class="mb-1"><strong>' + labels.why + ':</strong></p>' + whyHtml +
                '<button type="button" class="btn btn-outline-primary btn-sm mt-3 btn-apply-scenario-preview" data-controls="' +
                $('<div>').text(controlsJson).html() + '">' + labels.apply + '</button>' +
                '</div>';

            var $card = $('<div></div>').addClass(cardClass).attr('style', 'opacity:0').html(
                '<div class="card-header">' + header + '</div>' + body
            );
            $container.append($card);
            $card.animate({ opacity: 1 }, 400);
        });
    }

    function runOptimization() {
        clearError();
        var constraints = collectConstraints();
        var err = validateConstraints(constraints);
        if (err) {
            showError(err);
            return;
        }

        setLoading(true);

        postJson({
            risk_id: getRiskId(),
            constraints: constraints
        }).then(function (result) {
            if (!result.ok || !result.data.success) {
                var msg = (result.data && (result.data.error || result.data.message)) || 'Optimization failed.';
                showError(msg);
                return;
            }
            var baseline = result.data.baseline_score != null ? result.data.baseline_score : getBaseline();
            renderSolutions(result.data.solutions || [], baseline);
        }).catch(function (e) {
            var msg = (e && e.name === 'AbortError') ? 'Request timed out. Try fewer controls or greedy strategy.' : 'Network error. Please try again.';
            showError(msg);
        }).finally(function () {
            setLoading(false);
        });
    }

    function showContribution() {
        clearError();
        setLoading(true);
        postJson({
            action: 'rank_contribution',
            risk_id: getRiskId()
        }).then(function (result) {
            if (!result.ok || !result.data.success) {
                showError((result.data && result.data.error) || 'Could not load contributions.');
                return;
            }
            var rows = result.data.contributions || [];
            var html = '<div class="card"><div class="card-header">Control Contribution</div><div class="card-body p-3"><table class="table table-sm"><thead><tr><th>Control</th><th>Score delta</th><th>%</th></tr></thead><tbody>';
            rows.forEach(function (r) {
                html += '<tr><td>' + (r.control_id || '') + '</td><td>' + (r.contribution_score != null ? r.contribution_score : '') + '</td><td>' + (r.contribution_percent != null ? r.contribution_percent + '%' : '') + '</td></tr>';
            });
            html += '</tbody></table></div></div>';
            $('#ce-opt-contribution').html(html).removeClass('d-none');
        }).catch(function () {
            showError('Network error loading contributions.');
        }).finally(function () {
            setLoading(false);
        });
    }

    function applyScenarioPreview(controls) {
        clearError();
        setLoading(true);
        postJson({
            action: 'simulate_preview',
            risk_id: getRiskId(),
            controls: controls
        }).then(function (result) {
            if (!result.ok || !result.data.success) {
                showError((result.data && result.data.error) || 'Scenario preview failed.');
                return;
            }
            var scenarios = result.data.scenarios || [];
            var msg = scenarios.map(function (s) {
                return (s.scenario || 'scenario') + ': current ' + s.current_score + ', target ' + s.target_score;
            }).join('\n');
            if (window.alert) {
                window.alert('Scenario preview (read-only):\n' + msg);
            }
        }).catch(function () {
            showError('Network error running scenario preview.');
        }).finally(function () {
            setLoading(false);
        });
    }

    $(document).ready(function () {
        if (!getPanel().length) {
            return;
        }

        $('#btn_run_optimization').on('click', function (e) {
            e.preventDefault();
            runOptimization();
        });

        $('#btn_show_contribution').on('click', function (e) {
            e.preventDefault();
            showContribution();
        });

        $('body').on('click', '.btn-apply-scenario-preview', function (e) {
            e.preventDefault();
            var raw = $(this).attr('data-controls');
            var controls = [];
            try {
                controls = JSON.parse(raw);
            } catch (err) {
                showError('Invalid control set.');
                return;
            }
            applyScenarioPreview(controls);
        });
    });
}(jQuery));
