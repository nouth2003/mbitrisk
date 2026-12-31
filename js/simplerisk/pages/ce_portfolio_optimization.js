(function ($) {
    'use strict';

    function getPanel() {
        return $('#ce-portfolio-opt-panel');
    }

    function getCsrfToken() {
        return $('#ce_portfolio_csrf_token').val() || '';
    }

    function getApiUrl() {
        return getPanel().data('api-url') || '../api/ce_optimize_portfolio.php';
    }

    function setLoading(on) {
        $('#portfolio_opt_loading').toggleClass('d-none', !on);
        $('#btn_portfolio_optimize').prop('disabled', on);
    }

    function showError(msg) {
        $('#portfolio_opt_error').text(msg).removeClass('d-none');
    }

    function clearError() {
        $('#portfolio_opt_error').addClass('d-none').text('');
    }

    function formatPct(ce) {
        return (Number(ce) * 100).toFixed(1) + '%';
    }

    function formatMoney(n) {
        return '$' + Number(n).toLocaleString(undefined, { maximumFractionDigits: 0 });
    }

    function controlLink(controlId) {
        var id = String(controlId);
        if (/^[A-Za-z]/.test(id)) {
            return '<code class="ce-iso-control-ref">' + $('<span>').text(id).html() + '</code>';
        }
        return '<a href="../governance/index.php?control=' + encodeURIComponent(id) + '" target="_blank" rel="noopener">#' + $('<span>').text(id).html() + '</a>';
    }

    function selectedRiskIds() {
        var ids = [];
        $('.portfolio-risk-cb:checked').each(function () {
            ids.push(parseInt($(this).val(), 10));
        });
        return ids.filter(function (id) { return id > 0; });
    }

    function parsePriorityIds() {
        var raw = ($('#portfolio_opt_priority').val() || '').trim();
        if (!raw) {
            return [];
        }
        return raw.split(/[,\s]+/).map(function (s) { return parseInt(s, 10); }).filter(function (n) { return n > 0; });
    }

    function buildPayload() {
        return {
            budget: parseFloat($('#portfolio_opt_budget').val()) || 0,
            allocation_mode: $('#portfolio_opt_mode').val() || 'global_greedy',
            explain: $('#portfolio_opt_explain').is(':checked'),
            include_target_planning_hook: true,
            risk_ids: selectedRiskIds(),
            constraints: {
                max_controls_per_risk: parseInt($('#portfolio_opt_max_per_risk').val(), 10) || 5,
                priority_risks: parsePriorityIds()
            }
        };
    }

    function postJson(payload) {
        return fetch(getApiUrl(), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': getCsrfToken()
            },
            body: JSON.stringify(payload)
        }).then(function (res) {
            return res.text().then(function (text) {
                var data = {};
                if (text) {
                    try {
                        data = JSON.parse(text);
                    } catch (e) {
                        return { ok: false, status: res.status, data: { success: false, error: 'invalid_json' } };
                    }
                }
                return { ok: res.ok, status: res.status, data: data };
            });
        });
    }

    var lastPortfolioSelection = [];

    function renderResults(portfolio, hook) {
        $('#portfolio_opt_placeholder').addClass('d-none');
        $('#portfolio_opt_results').removeClass('d-none');

        $('#portfolio_res_baseline').text(formatPct(portfolio.baseline_ce));
        $('#portfolio_res_optimized').text(formatPct(portfolio.portfolio_ce));
        $('#portfolio_res_cost').text(formatMoney(portfolio.total_cost));
        $('#portfolio_res_gain').text(formatPct(portfolio.total_portfolio_gain));

        var html = '<div class="table-responsive"><table class="table table-sm table-bordered align-middle">';
        html += '<thead><tr><th>#</th><th>Control</th><th>Cost</th><th>ΔCE (global)</th><th>Per-risk impact</th></tr></thead><tbody>';

        (portfolio.selected_controls || []).forEach(function (row) {
            var impacts = (row.per_risk_impacts || []).map(function (imp) {
                return 'R' + imp.risk_id + ': ' + formatPct(imp.delta_ce);
            }).join('<br>');
            html += '<tr>';
            html += '<td>' + (row.rank || '') + '</td>';
            html += '<td>' + controlLink(row.control_id) + '</td>';
            html += '<td>' + formatMoney(row.cost) + '</td>';
            html += '<td>' + formatPct(row.global_delta_ce != null ? row.global_delta_ce : row.delta_ce) + '</td>';
            html += '<td class="small">' + impacts + '</td>';
            html += '</tr>';
        });

        html += '</tbody></table></div>';

        if (hook && hook.length) {
            html += '<input type="hidden" id="ce_portfolio_target_planning_hook" value="' + $('<span>').text(JSON.stringify(hook)).html() + '">';
        }

        $('#portfolio_opt_selected').html(html);

        lastPortfolioSelection = (portfolio.selected_controls || []).map(function (row) {
            return {
                risk_id: row.risk_id,
                control_id: row.control_id,
                ce_l: row.ce_l != null ? row.ce_l : row.effectiveness_likelihood,
                ce_i: row.ce_i != null ? row.ce_i : row.effectiveness_impact,
                ce: row.ce,
                cost: row.cost,
                per_risk_impacts: row.per_risk_impacts || []
            };
        });
        $('#btn_portfolio_create_proposal_p6').toggleClass('d-none', lastPortfolioSelection.length === 0);

        if (portfolio.explain && portfolio.explain.iteration_trace) {
            $('#portfolio_opt_explain_pre').text(JSON.stringify(portfolio.explain, null, 2));
        } else if (portfolio.excluded_controls && portfolio.excluded_controls.length) {
            $('#portfolio_opt_explain_pre').text(JSON.stringify({
                excluded_controls: portfolio.excluded_controls,
                meta: portfolio.meta
            }, null, 2));
        } else {
            $('#portfolio_opt_explain_pre').text(JSON.stringify(portfolio.meta || {}, null, 2));
        }
    }

    function runOptimization() {
        clearError();
        var payload = buildPayload();
        if (payload.budget <= 0) {
            showError('Budget must be greater than zero.');
            return;
        }
        if (!payload.risk_ids.length) {
            showError('Select at least one risk.');
            return;
        }

        setLoading(true);
        postJson(payload).then(function (res) {
            setLoading(false);
            if (!res.ok || !res.data.success) {
                showError((res.data && res.data.error) ? res.data.error : ('HTTP ' + res.status));
                return;
            }
            renderResults(res.data.portfolio || {}, res.data.target_planning_hook || []);
        }).catch(function () {
            setLoading(false);
            showError('Network error.');
        });
    }

    function promotePortfolioToP6() {
        if (!lastPortfolioSelection.length) {
            return;
        }
        var riskIds = selectedRiskIds();
        if (!riskIds.length) {
            showError('Select at least one risk.');
            return;
        }
        if (!window.confirm('Create planned proposals (P6) for portfolio-selected controls? CE values are carried forward unchanged.')) {
            return;
        }
        var byRisk = {};
        riskIds.forEach(function (rid) {
            byRisk[rid] = [];
        });
        lastPortfolioSelection.forEach(function (row) {
            var ce = row.ce != null ? parseFloat(row.ce) : null;
            var payload = {
                control_id: row.control_id,
                ce_l: row.ce_l != null ? parseFloat(row.ce_l) : (ce || 0),
                ce_i: row.ce_i != null ? parseFloat(row.ce_i) : (ce || 0),
                cost: row.cost || 0
            };
            if (row.per_risk_impacts && row.per_risk_impacts.length) {
                row.per_risk_impacts.forEach(function (imp) {
                    var rid = parseInt(imp.risk_id, 10);
                    if (byRisk[rid]) {
                        byRisk[rid].push(payload);
                    }
                });
            } else {
                var primary = parseInt(row.risk_id, 10);
                if (byRisk[primary]) {
                    byRisk[primary].push(payload);
                }
            }
        });
        var items = riskIds.map(function (rid) {
            return {
                risk_id: rid,
                target_state: 'planned',
                controls: byRisk[rid] || []
            };
        }).filter(function (item) {
            return item.controls.length > 0;
        });
        if (!items.length) {
            showError('No portfolio controls mapped to selected risks.');
            return;
        }
        setLoading(true);
        var promoteFn = typeof window.cePromotionPost === 'function'
            ? window.cePromotionPost
            : function (payload) {
                return fetch('../api/ce_promote_controls.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': getCsrfToken()
                    },
                    body: JSON.stringify(payload)
                }).then(function (res) { return res.json(); });
            };
        promoteFn({
            action: 'batch_promote',
            source: 'p6_2d_portfolio',
            items: items
        }).then(function (data) {
            setLoading(false);
            if (!data || !data.success) {
                showError((data && data.error) || 'Promotion failed.');
                return;
            }
            clearError();
            if (typeof showAlertFromMessage === 'function') {
                showAlertFromMessage('Portfolio controls promoted to planned (P6).', true);
            }
        }).catch(function () {
            setLoading(false);
            showError('Promotion request failed.');
        });
    }

    $(function () {
        if (!getPanel().length) {
            return;
        }
        $('#btn_portfolio_optimize').on('click', runOptimization);
        $('#btn_portfolio_create_proposal_p6').on('click', promotePortfolioToP6);
    });
}(jQuery));
