(function () {
    'use strict';

    if (window.CEOptimizer) {
        return;
    }

    var DEBOUNCE_MS = 250;
    var impactCache = {};
    var lastImpactPayload = null;
    var viewMode = 'snapped';
    var sandboxState = { removed: {}, abort: null };

    function panelEl() {
        return document.getElementById('ce-optimizer-panel-v32');
    }

    function baseUrl() {
        var panel = panelEl();
        if (panel && panel.getAttribute('data-api-base')) {
            return panel.getAttribute('data-api-base');
        }
        return (typeof BASE_URL !== 'undefined' ? BASE_URL : '') + '/api';
    }

    function riskId() {
        var panel = panelEl();
        if (panel) {
            return parseInt(panel.getAttribute('data-risk-id'), 10) || 0;
        }
        var table = document.querySelector('.mitigation-ce-unified-table');
        if (table && table.closest('[data-risk-id]')) {
            return parseInt(table.closest('[data-risk-id]').getAttribute('data-risk-id'), 10) || 0;
        }
        return 0;
    }

    function inherentScore() {
        var panel = panelEl();
        return panel ? parseFloat(panel.getAttribute('data-inherent-score')) || 0 : 0;
    }

    function baselineScore() {
        var panel = panelEl();
        return panel ? parseFloat(panel.getAttribute('data-baseline-score')) || 0 : 0;
    }

    function unwrap(resp) {
        if (!resp) {
            return null;
        }
        if (resp.data && typeof resp.data === 'object' && resp.data.risk_id !== undefined) {
            return resp.data;
        }
        if (resp.data && resp.data.data) {
            return resp.data.data;
        }
        return resp.data || resp;
    }

    function apiGet(path) {
        return fetch(baseUrl() + path, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(unwrap);
    }

    function apiPost(path, body) {
        return fetch(baseUrl() + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body || {})
        }).then(function (r) { return r.json(); }).then(unwrap);
    }

    function formatMoney(n) {
        return '$' + Number(n || 0).toLocaleString(undefined, { maximumFractionDigits: 0 });
    }

    function formatRoi(v) {
        var n = Number(v);
        if (!isFinite(n)) {
            return '∞';
        }
        if (Math.abs(n) >= 1) {
            return n.toFixed(2);
        }
        return n.toFixed(4);
    }

    function escapeHtml(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function hoverTitle(control) {
        var d = control.detail || {};
        var w = d.with || {};
        var o = d.without || {};
        var cont = control.delta_r_continuous != null ? Number(control.delta_r_continuous).toFixed(2) : 'n/a';
        return 'With control:   '
            + (w.continuous_L != null ? Number(w.continuous_L).toFixed(2) : '?')
            + ' → ' + (w.L || '?') + '×' + (w.I || '?') + ' = ' + (w.score != null ? w.score : '?')
            + '\nWithout:        '
            + (o.continuous_L != null ? Number(o.continuous_L).toFixed(2) : '?')
            + ' → ' + (o.L || '?') + '×' + (o.I || '?') + ' = ' + (o.score != null ? o.score : '?')
            + '\nContinuous Δ:   ' + cont;
    }

    function sortKey(control) {
        if (control.snap_masked || viewMode === 'continuous') {
            return Number(control.delta_r_continuous || 0);
        }
        return Number(control.delta_r_snapped != null ? control.delta_r_snapped : control.delta_r || 0);
    }

    function reorderTableRows(controls) {
        var tbody = document.querySelector('.mitigation-ce-unified-table tbody');
        if (!tbody || !controls || !controls.length) {
            return;
        }
        var ranked = controls.slice().sort(function (a, b) {
            return sortKey(b) - sortKey(a);
        });
        ranked.forEach(function (c, idx) {
            var cid = c.control_id;
            var tr = tbody.querySelector('tr.mitigation-ce-data-row[data-control-id="' + cid + '"]');
            var detail = tbody.querySelector('tr.mitigation-ce-detail-row[data-detail-for="' + cid + '"]');
            if (!tr) {
                return;
            }
            tr.classList.remove('ce-opt-rank-1');
            if (idx === 0) {
                tr.classList.add('ce-opt-rank-1');
            }
            tbody.appendChild(tr);
            if (detail) {
                tbody.appendChild(detail);
            }
        });
    }

    function updateExecSummary(data) {
        if (!data) {
            return;
        }
        var portfolio = Number(data.delta_r_portfolio != null ? data.delta_r_portfolio : data.delta_r_current || 0);
        var inherent = Number(data.inherent_score != null ? data.inherent_score : inherentScore());
        var current = Number(data.current_score != null ? data.current_score : baselineScore());
        var controls = data.controls || [];
        var totalCost = 0;
        controls.forEach(function (c) {
            totalCost += Number(c.cost || 0);
        });
        var eff = totalCost > 0 ? portfolio / totalCost : 0;

        setText('ce_opt_exec_delta', portfolio.toFixed(1));
        setText('ce_opt_exec_delta_sub', inherent.toFixed(1) + ' → ' + current.toFixed(1));
        setText('ce_opt_exec_controls', String(controls.length));
        setText('ce_opt_exec_cost', formatMoney(totalCost));
        setText('ce_opt_exec_eff', eff > 0 ? eff.toFixed(4) : '0');

        var banner = document.getElementById('ce_opt_portfolio_delta_r');
        if (banner) {
            banner.textContent = portfolio.toFixed(1);
        }
        var panel = panelEl();
        if (panel) {
            panel.setAttribute('data-delta-r-portfolio', String(portfolio));
        }
    }

    function fillImpactRow(control) {
        var cid = control.control_id;
        var snapMasked = !!control.snap_masked;
        var deltaSnap = control.delta_r_snapped != null ? control.delta_r_snapped : control.delta_r;
        var deltaCont = control.delta_r_continuous != null ? control.delta_r_continuous : null;
        var share = control.delta_r_portfolio_share != null ? control.delta_r_portfolio_share : null;
        var tip = escapeHtml(hoverTitle(control));

        var $delta = document.querySelector('.ce-opt-cell-delta[data-control-id="' + cid + '"]');
        var $deltaCont = document.querySelector('.ce-opt-cell-delta-cont[data-control-id="' + cid + '"]');
        var $share = document.querySelector('.ce-opt-cell-share[data-control-id="' + cid + '"]');
        var $cost = document.querySelector('.ce-opt-cell-cost[data-control-id="' + cid + '"]');
        var $roi = document.querySelector('.ce-opt-cell-roi[data-control-id="' + cid + '"]');
        var $status = document.querySelector('.ce-opt-cell-status[data-control-id="' + cid + '"]');

        if ($delta) {
            var snapVal = deltaSnap != null ? Number(deltaSnap).toFixed(1) : '0';
            var cls = Number(deltaSnap) > 0 ? 'ce-opt-delta-green' : 'text-muted';
            $delta.innerHTML = '<span class="' + cls + '" title="' + tip + '">' + snapVal + '</span>'
                + (snapMasked ? ' <span class="badge ce-opt-badge-snap" title="No L×I cell change after snap">snap masked</span>' : '');
            $delta.setAttribute('data-opt-delta', String(deltaSnap || 0));
            $delta.setAttribute('data-snap-masked', snapMasked ? '1' : '0');
        }
        if ($deltaCont) {
            $deltaCont.innerHTML = '<span class="ce-opt-delta-green" title="Pre-snap risk reduction">'
                + (deltaCont != null ? Number(deltaCont).toFixed(2) : '0.00')
                + '</span>';
            $deltaCont.setAttribute('data-opt-delta-cont', String(deltaCont || 0));
        }
        if ($share) {
            $share.innerHTML = '<span title="Attributed share of portfolio ΔR">'
                + (share != null ? Number(share).toFixed(1) : '0.0')
                + '</span>';
            $share.setAttribute('data-opt-portfolio-share', String(share || 0));
        }
        if ($cost) {
            var costHtml = formatMoney(control.cost);
            if (control.cost_heuristic || control.cost_source === 'heuristic') {
                costHtml += ' <span class="badge ce-opt-badge-est" title="Heuristic cost (no explicit cost)">est.</span>';
            }
            $cost.innerHTML = costHtml;
            $cost.setAttribute('data-opt-cost', String(control.cost || 0));
        }
        if ($roi) {
            var roiSnap = Number(control.roi || 0);
            var roiCont = control.roi_continuous;
            var roiTip = snapMasked
                ? 'Snapped ROI = 0 due to grid rounding; continuous shows actual impact'
                : 'ROI = Marginal ΔR (snapped) / cost';
            var primary = (!isFinite(roiSnap) || roiSnap >= 1e6) ? '∞' : formatRoi(roiSnap);
            var html = '<div class="ce-opt-roi-primary" title="' + escapeHtml(roiTip) + '">' + primary + '</div>';
            if (snapMasked && roiCont != null && Number(deltaCont) > 0) {
                html += '<div class="ce-opt-roi-secondary" title="Continuous ROI">(' + formatRoi(roiCont) + ')</div>';
            }
            $roi.innerHTML = html;
            $roi.setAttribute('data-opt-roi', String(isFinite(roiSnap) ? roiSnap : 'inf'));
        }
        if ($status) {
            var badges = [];
            if (snapMasked) {
                badges.push('<span class="badge ce-opt-badge-snap">snap masked</span>');
            } else {
                badges.push('<span class="badge ce-opt-badge-active">active</span>');
            }
            if (control.cost_heuristic || control.cost_source === 'heuristic') {
                badges.push('<span class="badge ce-opt-badge-est">heuristic</span>');
            }
            $status.innerHTML = badges.join(' ');
        }

        impactCache[cid] = control;
    }

    function applyViewMode(mode) {
        viewMode = mode === 'continuous' ? 'continuous' : 'snapped';
        var panel = panelEl();
        if (panel) {
            panel.setAttribute('data-view-mode', viewMode);
        }
        document.querySelectorAll('.ce-opt-mode-btn').forEach(function (btn) {
            btn.classList.toggle('active', btn.getAttribute('data-mode') === viewMode);
        });
        if (lastImpactPayload && lastImpactPayload.controls) {
            reorderTableRows(lastImpactPayload.controls);
        }
    }

    function loadImpact() {
        var rid = riskId();
        if (!rid || !document.querySelector('.ce-opt-col')) {
            return Promise.resolve(null);
        }
        return apiGet('/optimizer/impact?risk_id=' + encodeURIComponent(rid))
            .then(function (data) {
                if (!data || !data.controls) {
                    return data;
                }
                lastImpactPayload = data;
                data.controls.forEach(fillImpactRow);
                updateExecSummary(data);
                reorderTableRows(data.controls);
                return data;
            })
            .catch(function (err) {
                console.warn('CEOptimizer: impact load failed', err);
                return null;
            });
    }

    function debounce(fn, ms) {
        var t = null;
        return function () {
            var args = arguments;
            if (t) {
                window.clearTimeout(t);
            }
            t = window.setTimeout(function () { fn.apply(null, args); }, ms);
        };
    }

    function collectSandboxRemovals() {
        var removed = [];
        document.querySelectorAll('.ce-opt-sandbox-toggle').forEach(function (el) {
            if (!el.checked) {
                removed.push(parseInt(el.getAttribute('data-control-id'), 10));
            }
        });
        return removed;
    }

    function runSandboxSimulate() {
        var rid = riskId();
        if (!rid) {
            return;
        }
        var remove = collectSandboxRemovals();
        if (sandboxState.abort) {
            sandboxState.abort.abort();
        }
        sandboxState.abort = typeof AbortController !== 'undefined' ? new AbortController() : null;

        var body = { risk_id: rid };
        if (remove.length) {
            body.remove_controls = remove;
        }

        fetch(baseUrl() + '/optimizer/simulate', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
            signal: sandboxState.abort ? sandboxState.abort.signal : undefined
        })
            .then(function (r) { return r.json(); })
            .then(unwrap)
            .then(function (data) {
                if (!data) {
                    return;
                }
                var bl = document.getElementById('ce_opt_sandbox_baseline');
                var nw = document.getElementById('ce_opt_sandbox_new');
                var dl = document.getElementById('ce_opt_sandbox_delta');
                var inh = inherentScore();
                var newScore = Number(data.new_score != null ? data.new_score : 0);
                // Sandbox ΔR_portfolio vs inherent (backend simulate returns baseline−new as delta)
                var portfolioDelta = inh > 0 ? Math.round((inh - newScore) * 10) / 10 : Number(data.delta || 0);
                if (bl) {
                    bl.textContent = data.baseline_score != null ? data.baseline_score : '—';
                }
                if (nw) {
                    nw.textContent = data.new_score != null ? data.new_score : '—';
                    nw.className = 'fw-semibold';
                }
                if (dl) {
                    dl.textContent = String(portfolioDelta);
                    dl.className = portfolioDelta > 0 ? 'text-success fw-semibold' : 'fw-semibold';
                }
                var execDelta = document.getElementById('ce_opt_exec_delta');
                var execSub = document.getElementById('ce_opt_exec_delta_sub');
                if (execDelta) {
                    execDelta.textContent = portfolioDelta.toFixed(1);
                }
                if (execSub) {
                    execSub.textContent = inh.toFixed(1) + ' → ' + newScore.toFixed(1);
                }
                var activeCount = document.querySelectorAll('.ce-opt-sandbox-toggle:checked').length;
                setText('ce_opt_exec_controls', String(activeCount));
                highlightSandboxRows(remove);
            })
            .catch(function (err) {
                if (err && err.name === 'AbortError') {
                    return;
                }
                console.warn('CEOptimizer: simulate failed', err);
            });
    }

    function highlightSandboxRows(removed) {
        document.querySelectorAll('.mitigation-ce-data-row').forEach(function (tr) {
            var cid = parseInt(tr.getAttribute('data-control-id'), 10);
            tr.classList.remove('ce-opt-sandbox-removed', 'ce-opt-sandbox-active');
            if (removed.indexOf(cid) >= 0) {
                tr.classList.add('ce-opt-sandbox-removed');
            } else if (document.querySelector('.ce-opt-sandbox-toggle[data-control-id="' + cid + '"]')) {
                tr.classList.add('ce-opt-sandbox-active');
            }
        });
    }

    var debouncedSimulate = debounce(runSandboxSimulate, DEBOUNCE_MS);

    function buildConstraints() {
        var constraints = {};
        var maxEl = document.getElementById('ce_opt_v32_max');
        if (maxEl && maxEl.value) {
            constraints.max_controls = parseInt(maxEl.value, 10);
        }
        var groupsEl = document.getElementById('ce_opt_v32_groups');
        if (groupsEl && groupsEl.checked) {
            constraints.apply_group_caps = true;
        }
        var depsEl = document.getElementById('ce_opt_v32_deps');
        if (depsEl && !depsEl.checked) {
            constraints.enforce_dependencies = false;
        }
        var exclEl = document.getElementById('ce_opt_v32_excl');
        if (exclEl && !exclEl.checked) {
            constraints.enforce_exclusions = false;
        }
        return constraints;
    }

    function runOptimize() {
        var rid = riskId();
        if (!rid) {
            return;
        }
        var budgetEl = document.getElementById('ce_opt_v32_budget');
        var budget = budgetEl ? parseFloat(budgetEl.value) : 50000;
        var loading = document.getElementById('ce_opt_v32_loading');
        var errEl = document.getElementById('ce_opt_v32_error');
        var results = document.getElementById('ce_opt_v32_results');

        if (loading) {
            loading.classList.remove('d-none');
        }
        if (errEl) {
            errEl.classList.add('d-none');
        }
        if (results) {
            results.classList.add('d-none');
        }

        apiPost('/optimizer/optimize', {
            risk_id: rid,
            budget: budget,
            use_interactions: true,
            precompute_interactions: true,
            constraints: buildConstraints()
        }).then(function (data) {
            if (loading) {
                loading.classList.add('d-none');
            }
            if (!data) {
                showError('Optimization returned no data.');
                return;
            }
            if (data.error) {
                showError(String(data.error));
                return;
            }
            renderOptimizeResults(data);
            loadLastDecision();
        }).catch(function (e) {
            if (loading) {
                loading.classList.add('d-none');
            }
            showError(e && e.message ? e.message : 'Optimization failed.');
        });
    }

    function showError(msg) {
        var errEl = document.getElementById('ce_opt_v32_error');
        if (errEl) {
            errEl.textContent = msg;
            errEl.classList.remove('d-none');
        }
    }

    function renderOptimizeResults(data) {
        var results = document.getElementById('ce_opt_v32_results');
        if (!results) {
            return;
        }
        results.classList.remove('d-none');

        var exp = data.explanation || {};
        var headline = document.getElementById('ce_opt_v32_headline');
        if (headline) {
            headline.textContent = exp.headline || ('Optimized — ΔR ' + (data.total_risk_reduction || 0));
        }

        setText('ce_opt_v32_res_baseline', data.baseline_score);
        setText('ce_opt_v32_res_optimized', data.optimized_score);
        setText('ce_opt_v32_res_reduction', data.total_risk_reduction);
        setText('ce_opt_v32_res_cost', formatMoney(data.total_cost));

        var list = document.getElementById('ce_opt_v32_explain_list');
        if (!list) {
            return;
        }
        list.innerHTML = '';
        (exp.controls || []).forEach(function (c) {
            var div = document.createElement('div');
            div.className = 'border rounded p-2 mb-2 bg-white';
            var adj = Number(c.interaction_adjustment || 0);
            var adjStr = adj === 0 ? '' : ' <span class="text-muted">(interaction ' + (adj > 0 ? '+' : '') + adj.toFixed(2) + ')</span>';
            div.innerHTML = '<strong>' + escapeHtml(c.name || ('Control ' + c.control_id)) + '</strong>'
                + ' — reduces risk by <strong>' + Number(c.base_delta_r || 0).toFixed(1) + '</strong>' + adjStr
                + '<div class="text-muted mt-1">' + escapeHtml(c.summary || '') + '</div>';
            list.appendChild(div);
        });
    }

    function setText(id, val) {
        var el = document.getElementById(id);
        if (el) {
            el.textContent = val != null ? val : '—';
        }
    }

    function bindBudgetSlider() {
        var slider = document.getElementById('ce_opt_v32_budget');
        var display = document.getElementById('ce_opt_v32_budget_display');
        if (!slider || !display) {
            return;
        }
        var sync = function () {
            display.textContent = formatMoney(slider.value);
        };
        slider.addEventListener('input', sync);
        sync();
    }

    function loadLastDecision() {
        var rid = riskId();
        if (!rid) {
            return Promise.resolve(null);
        }
        return apiGet('/optimizer/decision-log?risk_id=' + encodeURIComponent(rid) + '&limit=1')
            .then(function (data) {
                var box = document.getElementById('ce_opt_v32_last_decision');
                var text = document.getElementById('ce_opt_v32_last_decision_text');
                if (!box || !text || !data || !data.last_decision) {
                    return data;
                }
                var entry = data.last_decision;
                var lines = entry.reasoning || [];
                var summary = lines.length ? lines[0] : ('ΔR ' + (entry.total_delta_r || 0) + ' for ' + formatMoney(entry.total_cost));
                text.textContent = summary;
                box.classList.remove('d-none');
                return data;
            })
            .catch(function () { return null; });
    }

    function renderFrontier(data) {
        var panel = document.getElementById('ce_opt_v32_frontier_panel');
        var list = document.getElementById('ce_opt_v32_frontier_list');
        var headline = document.getElementById('ce_opt_v32_frontier_headline');
        if (!panel || !list) {
            return;
        }
        panel.classList.remove('d-none');
        if (headline) {
            headline.textContent = data.headline || '';
        }
        list.innerHTML = '';
        (data.frontier || []).forEach(function (point, idx) {
            var exp = point.explain || {};
            var item = document.createElement('button');
            item.type = 'button';
            item.className = 'list-group-item list-group-item-action ce-opt-frontier-item small text-start';
            item.innerHTML = '<div class="d-flex justify-content-between">'
                + '<span><strong>Option ' + (idx + 1) + '</strong> — ' + escapeHtml(exp.summary || ('Cost ' + formatMoney(point.cost) + ', ΔR ' + point.delta_r)) + '</span>'
                + '<span class="text-muted">' + (point.controls ? point.controls.length : 0) + ' controls</span>'
                + '</div>';
            item.addEventListener('click', function () {
                applyFrontierOption(point, item);
            });
            list.appendChild(item);
        });
    }

    function applyFrontierOption(point, el) {
        document.querySelectorAll('.ce-opt-frontier-item').forEach(function (n) {
            n.classList.remove('active');
        });
        if (el) {
            el.classList.add('active');
        }
        var rid = riskId();
        if (!rid) {
            return;
        }
        apiPost('/optimizer/frontier/apply', {
            risk_id: rid,
            controls: point.controls || [],
            cost: point.cost,
            delta_r: point.delta_r,
            reasoning: [(point.explain && point.explain.summary) ? point.explain.summary : 'Frontier option selected']
        }).then(function (data) {
            if (data && data.simulation) {
                var sim = data.simulation;
                var bl = document.getElementById('ce_opt_sandbox_baseline');
                var nw = document.getElementById('ce_opt_sandbox_new');
                var dl = document.getElementById('ce_opt_sandbox_delta');
                if (bl) {
                    bl.textContent = sim.baseline_score != null ? sim.baseline_score : '—';
                }
                if (nw) {
                    nw.textContent = sim.new_score != null ? sim.new_score : '—';
                }
                if (dl) {
                    var d = Number(sim.delta || 0);
                    dl.textContent = (d > 0 ? '−' : (d < 0 ? '+' : '')) + Math.abs(d).toFixed(1);
                }
            }
            loadLastDecision();
        });
    }

    function runFrontier() {
        var rid = riskId();
        if (!rid) {
            return;
        }
        var budgetEl = document.getElementById('ce_opt_v32_budget');
        var budget = budgetEl ? parseFloat(budgetEl.value) : 50000;
        var loading = document.getElementById('ce_opt_v32_loading');
        if (loading) {
            loading.classList.remove('d-none');
        }
        apiGet('/optimizer/frontier?risk_id=' + encodeURIComponent(rid) + '&budget=' + encodeURIComponent(budget))
            .then(function (data) {
                if (loading) {
                    loading.classList.add('d-none');
                }
                if (!data || data.error) {
                    showError(data && data.error ? String(data.error) : 'Frontier unavailable.');
                    return;
                }
                renderFrontier(data);
            })
            .catch(function (e) {
                if (loading) {
                    loading.classList.add('d-none');
                }
                showError(e && e.message ? e.message : 'Frontier failed.');
            });
    }

    function runGlobalOptimize() {
        var idsRaw = document.getElementById('ce_opt_v32_global_risks');
        var budgetEl = document.getElementById('ce_opt_v32_global_budget');
        var results = document.getElementById('ce_opt_v32_global_results');
        if (!idsRaw || !budgetEl || !results) {
            return;
        }
        var riskIds = idsRaw.value.split(/[,\s]+/).map(function (x) { return parseInt(x, 10); }).filter(function (x) { return x > 0; });
        if (!riskIds.length) {
            showError('Enter at least one risk ID.');
            return;
        }
        var budget = parseFloat(budgetEl.value) || 100000;
        results.classList.remove('d-none');
        results.innerHTML = '<span class="text-muted">Optimizing…</span>';
        apiPost('/optimizer/global', {
            risk_ids: riskIds,
            budget: budget,
            constraints: { max_controls_per_risk: 5 }
        }).then(function (data) {
            if (!data || data.error) {
                results.innerHTML = '<div class="text-danger">' + escapeHtml(String(data && data.error ? data.error : 'Failed')) + '</div>';
                return;
            }
            var exp = data.explanation || {};
            var html = '<div class="alert alert-info py-2 mb-2">' + escapeHtml(exp.headline || '') + '</div>';
            html += '<ul class="list-unstyled mb-0">';
            (data.portfolio || []).forEach(function (seg) {
                html += '<li class="mb-1"><strong>Risk ' + seg.risk_id + '</strong> — ΔR ' + (seg.delta_r || 0).toFixed(1) + ', ' + formatMoney(seg.cost) + ' (' + (seg.controls || []).length + ' controls)</li>';
            });
            html += '</ul>';
            results.innerHTML = html;
        }).catch(function (e) {
            results.innerHTML = '<div class="text-danger">' + escapeHtml(e.message || 'Global optimization failed') + '</div>';
        });
    }

    function bindEvents() {
        if (!document.documentElement.dataset.ceOptV32Bound) {
            document.documentElement.dataset.ceOptV32Bound = '1';
            document.addEventListener('change', function (e) {
                if (e.target && e.target.classList && e.target.classList.contains('ce-opt-sandbox-toggle')) {
                    debouncedSimulate();
                }
            });
            document.addEventListener('click', function (e) {
                var btn = e.target && e.target.closest ? e.target.closest('.ce-opt-mode-btn') : null;
                if (btn) {
                    applyViewMode(btn.getAttribute('data-mode') || 'snapped');
                }
            });
        }
        var runBtn = document.getElementById('ce_opt_v32_run');
        if (runBtn && !runBtn.dataset.ceOptBound) {
            runBtn.dataset.ceOptBound = '1';
            runBtn.addEventListener('click', runOptimize);
        }
        var frontierBtn = document.getElementById('ce_opt_v32_frontier');
        if (frontierBtn && !frontierBtn.dataset.ceOptBound) {
            frontierBtn.dataset.ceOptBound = '1';
            frontierBtn.addEventListener('click', runFrontier);
        }
        var globalBtn = document.getElementById('ce_opt_v32_global_run');
        if (globalBtn && !globalBtn.dataset.ceOptBound) {
            globalBtn.dataset.ceOptBound = '1';
            globalBtn.addEventListener('click', runGlobalOptimize);
        }
        bindBudgetSlider();
    }

    function init() {
        if (!document.querySelector('.ce-opt-col') && !document.getElementById('ce-optimizer-panel-v32')) {
            return;
        }
        bindEvents();
        loadImpact();
        loadLastDecision();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    document.addEventListener('ceHydrationComplete', onHydrated);
    document.addEventListener('ce:hydrated', onHydrated);

    function onHydrated() {
        window.setTimeout(function () {
            bindEvents();
            loadImpact();
            loadLastDecision();
        }, 50);
    }

    window.CEOptimizer = {
        loadImpact: loadImpact,
        runOptimize: runOptimize,
        runFrontier: runFrontier,
        runSandboxSimulate: runSandboxSimulate,
        loadLastDecision: loadLastDecision,
        impactCache: impactCache
    };
})();
