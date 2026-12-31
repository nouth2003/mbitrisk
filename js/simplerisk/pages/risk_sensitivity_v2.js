/* V2 Sensitivity Analysis UI (tornado chart) — pure renderer using /api/risk/simulate_v2 */

(function () {
    'use strict';

    if (window.V2Sensitivity) return;

    function n(v, fallback) {
        var x = Number(v);
        return Number.isFinite(x) ? x : (fallback === undefined ? 0 : fallback);
    }

    function clamp01(x) {
        x = Number(x);
        if (!Number.isFinite(x)) return 0;
        return Math.max(0, Math.min(1, x));
    }

    function getCsrfToken() {
        return $('#ce_portfolio_csrf_token').val()
            || $('input[name="csrf_token"]').val()
            || $('meta[name="csrf-token"]').attr('content')
            || '';
    }

    function debounce(fn, ms) {
        var t = null;
        return function () {
            var args = arguments;
            if (t) window.clearTimeout(t);
            t = window.setTimeout(function () { fn.apply(null, args); }, ms);
        };
    }

    function simulateV2(riskId, mode, overrides, traceLevel, abortSignal) {
        var url = (typeof BASE_URL !== 'undefined' ? BASE_URL : '') + '/api/risk/simulate_v2';
        var csrf = getCsrfToken();
        // Use form encoding so server-side csrf-magic sees __csrf_magic in POST.
        var form = new URLSearchParams();
        form.set('risk_id', String(riskId || '0'));
        form.set('mode', String(mode || 'current'));
        form.set('trace_level', String(traceLevel || 'minimal'));
        form.set('overrides', JSON.stringify(overrides || {}));
        if (typeof csrfMagicName !== 'undefined' && typeof csrfMagicToken !== 'undefined' && csrfMagicName) {
            form.set(csrfMagicName, csrfMagicToken);
        }
        return fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-CSRF-Token': csrf },
            credentials: 'same-origin',
            body: form.toString(),
            signal: abortSignal
        }).then(function (res) {
            return res.json().catch(function () { return { success: false, error: 'invalid_json' }; });
        });
    }

    function extractMetric(payload, mode, metric) {
        var R = window.V2ExplainRenderer;
        if (!R || typeof R.mapExplainData !== 'function') return NaN;
        var d = R.mapExplainData(payload);
        var leg = mode === 'target' ? d.target : d.current;
        if (!leg) return NaN;
        if (metric === 'impact') {
            return leg.impact && leg.impact.after_de != null ? n(leg.impact.after_de, NaN) : n(leg.I, NaN);
        }
        return n(leg.score, NaN);
    }

    function fmtSigned(x, digits) {
        digits = digits == null ? 2 : digits;
        if (!Number.isFinite(x)) return '—';
        var s = x >= 0 ? '+' : '';
        return s + x.toFixed(digits);
    }

    function buildGlobalFactors(basePayload, mode, stepPct) {
        stepPct = n(stepPct, 0.2);
        var factors = [];
        var deBase = (basePayload && basePayload.de && basePayload.de[mode]) != null ? n(basePayload.de[mode], 0) : 0;
        var ceBaseL = (basePayload && basePayload.ce && basePayload.ce[mode] && basePayload.ce[mode].L) != null ? n(basePayload.ce[mode].L, 0) : 0;
        var ceBaseI = (basePayload && basePayload.ce && basePayload.ce[mode] && basePayload.ce[mode].I) != null ? n(basePayload.ce[mode].I, 0) : 0;

        function mk(name, baseValue, makeOverrides) {
            var low = clamp01(baseValue * (1 - stepPct));
            var high = clamp01(baseValue * (1 + stepPct));
            factors.push({
                id: name,
                name: name,
                base: baseValue,
                low: low,
                high: high,
                makeOverrides: makeOverrides
            });
        }

        mk('direct_exposure.' + mode, deBase, function (v) {
            var o = { direct_exposure: {} };
            o.direct_exposure[mode] = v;
            return o;
        });
        mk('control_effectiveness.' + mode + '.L', ceBaseL, function (v) {
            var o = { control_effectiveness: {} };
            o.control_effectiveness[mode] = o.control_effectiveness[mode] || {};
            o.control_effectiveness[mode].L = v;
            return o;
        });
        mk('control_effectiveness.' + mode + '.I', ceBaseI, function (v) {
            var o = { control_effectiveness: {} };
            o.control_effectiveness[mode] = o.control_effectiveness[mode] || {};
            o.control_effectiveness[mode].I = v;
            return o;
        });

        return factors;
    }

    function buildPerControlFactors(controlsUsed, legKey, stepPct, limit) {
        stepPct = n(stepPct, 0.2);
        limit = Math.max(1, parseInt(limit || 10, 10) || 10);
        var rows = (controlsUsed && controlsUsed[legKey]) ? controlsUsed[legKey] : [];
        if (!Array.isArray(rows) || !rows.length) return [];

        // Keep top-N by (L+I) effectiveness (heuristic).
        var sorted = rows.slice().sort(function (a, b) {
            var as = n(a.effectiveness_likelihood, 0) + n(a.effectiveness_impact, 0);
            var bs = n(b.effectiveness_likelihood, 0) + n(b.effectiveness_impact, 0);
            return bs - as;
        }).slice(0, limit);

        return sorted.map(function (row) {
            var cid = parseInt(row.control_id, 10) || 0;
            var baseL = clamp01(n(row.effectiveness_likelihood, 0));
            var baseI = clamp01(n(row.effectiveness_impact, 0));
            var name = 'control#' + String(cid) + ' (' + legKey + ')';
            return {
                id: 'control:' + legKey + ':' + String(cid),
                name: name,
                base: (baseL + baseI) / 2,
                low: clamp01(((baseL * (1 - stepPct)) + (baseI * (1 - stepPct))) / 2),
                high: clamp01(((baseL * (1 + stepPct)) + (baseI * (1 + stepPct))) / 2),
                baseRow: row,
                makeOverrides: function (avgV) {
                    // Scale both axes proportionally (keep ratio) and send full controls replacement for this leg.
                    var ratio = (baseL + baseI) > 0 ? (avgV * 2) / (baseL + baseI) : 1;
                    var next = (controlsUsed[legKey] || []).map(function (r) {
                        if (parseInt(r.control_id, 10) !== cid) return r;
                        var out = $.extend({}, r);
                        out.effectiveness_likelihood = clamp01(n(r.effectiveness_likelihood, 0) * ratio);
                        out.effectiveness_impact = clamp01(n(r.effectiveness_impact, 0) * ratio);
                        return out;
                    });
                    var o = { controls: {} };
                    if (legKey === 'current') o.controls.current = next;
                    else o.controls.planned = next;
                    return o;
                }
            };
        });
    }

    function tornadoBar(lowDelta, highDelta, maxAbs) {
        maxAbs = maxAbs > 0 ? maxAbs : 1;
        var left = Math.max(0, Math.min(100, (Math.abs(Math.min(0, lowDelta)) / maxAbs) * 50));
        var right = Math.max(0, Math.min(100, (Math.abs(Math.max(0, highDelta)) / maxAbs) * 50));
        var lowNeg = lowDelta < 0;
        var highPos = highDelta > 0;
        return ''
            + '<div class="v2-tornado">'
            +   '<div class="v2-tornado-mid"></div>'
            +   '<div class="v2-tornado-left ' + (lowNeg ? 'neg' : 'pos') + '" style="width:' + left + '%"></div>'
            +   '<div class="v2-tornado-right ' + (highPos ? 'pos' : 'neg') + '" style="width:' + right + '%"></div>'
            + '</div>';
    }

    function mount($host, basePayload, riskId, opts) {
        opts = opts || {};
        if (!$host || !$host.length) return;
        if (!basePayload || typeof basePayload !== 'object') return;
        riskId = parseInt(riskId, 10) || 0;
        if (riskId <= 0) return;

        var state = $host.data('v2SensitivityState');
        if (!state) {
            state = {
                riskId: riskId,
                basePayload: basePayload,
                mode: 'current',
                metric: 'score', // score|impact
                stepPct: 0.2,
                scope: 'global', // global|per_control
                controlLimit: 10,
                loading: false,
                error: '',
                results: [],
                cache: {},
                abort: null,
                controlsUsed: null
            };
            $host.data('v2SensitivityState', state);
        } else {
            state.riskId = riskId;
            state.basePayload = basePayload;
        }

        function renderSkeleton() {
            return '<div class="v2-sens-skel"><div class="v2-sens-skel-line w-50"></div><div class="v2-sens-skel-line w-75"></div><div class="v2-sens-skel-line w-100"></div></div>';
        }

        function render() {
            var html = ''
                + '<style>'
                + '.v2-sens-wrap{border:1px solid rgba(0,0,0,0.1);border-radius:8px;padding:10px;background:#fff;margin-top:10px;}'
                + '.v2-sens-grid{display:grid;grid-template-columns:1fr;gap:10px;}'
                + '.v2-sens-row{display:grid;grid-template-columns:220px 1fr 120px;gap:10px;align-items:center;}'
                + '.v2-tornado{position:relative;height:14px;background:rgba(0,0,0,0.04);border-radius:7px;overflow:hidden;}'
                + '.v2-tornado-mid{position:absolute;left:50%;top:0;bottom:0;width:1px;background:rgba(0,0,0,0.25);} '
                + '.v2-tornado-left{position:absolute;right:50%;top:0;bottom:0;background:#9ec5fe;}'
                + '.v2-tornado-right{position:absolute;left:50%;top:0;bottom:0;background:#f1aeb5;}'
                + '.v2-tornado-left.neg{background:#9ec5fe;} .v2-tornado-left.pos{background:#f1aeb5;}'
                + '.v2-tornado-right.pos{background:#f1aeb5;} .v2-tornado-right.neg{background:#9ec5fe;}'
                + '.v2-sens-skel-line{height:10px;background:rgba(0,0,0,0.08);border-radius:6px;margin:6px 0;}'
                + '</style>';

            html += '<div class="v2-sens-wrap">'
                + '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">'
                +   '<div class="fw-semibold">Sensitivity analysis <span class="text-muted small">(Simulation not saved)</span></div>'
                +   '<div class="d-flex align-items-center gap-2">'
                +     '<div class="btn-group btn-group-sm" role="group">'
                +       '<button type="button" class="btn btn-outline-primary v2-sens-mode" data-mode="current">Current</button>'
                +       '<button type="button" class="btn btn-outline-primary v2-sens-mode" data-mode="target">Target</button>'
                +     '</div>'
                +     '<div class="btn-group btn-group-sm" role="group">'
                +       '<button type="button" class="btn btn-outline-secondary v2-sens-metric" data-metric="score">Score</button>'
                +       '<button type="button" class="btn btn-outline-secondary v2-sens-metric" data-metric="impact">Impact</button>'
                +     '</div>'
                +     '<select class="form-select form-select-sm v2-sens-scope" style="width:auto;">'
                +       '<option value="global">Global factors</option>'
                +       '<option value="per_control">Per-control (top N)</option>'
                +     '</select>'
                +     '<div class="input-group input-group-sm" style="width:160px;">'
                +       '<span class="input-group-text">Step</span>'
                +       '<input class="form-control v2-sens-step" value="' + String(Math.round(state.stepPct * 100)) + '"/>'
                +       '<span class="input-group-text">%</span>'
                +     '</div>'
                +     '<div class="input-group input-group-sm" style="width:140px;">'
                +       '<span class="input-group-text">Top</span>'
                +       '<input class="form-control v2-sens-limit" value="' + String(state.controlLimit) + '"/>'
                +     '</div>'
                +     '<button type="button" class="btn btn-sm btn-primary v2-sens-recompute">Recompute</button>'
                +   '</div>'
                + '</div>';

            if (state.error) {
                html += '<div class="alert alert-danger py-2 small mb-2">' + $('<div>').text(state.error).html() + '</div>';
            }
            if (state.loading) {
                html += renderSkeleton();
                html += '</div>';
                $host.html(html);
                return;
            }

            var rows = state.results || [];
            if (!rows.length) {
                html += '<div class="text-muted small">Click Recompute to run one-factor-at-a-time simulations.</div>';
                html += '</div>';
                $host.html(html);
                $host.find('.v2-sens-mode[data-mode="' + state.mode + '"]').addClass('active');
                $host.find('.v2-sens-metric[data-metric="' + state.metric + '"]').addClass('active');
                $host.find('.v2-sens-scope').val(state.scope);
                return;
            }

            var maxAbs = 0;
            rows.forEach(function (r) {
                maxAbs = Math.max(maxAbs, Math.abs(r.delta_low || 0), Math.abs(r.delta_high || 0));
            });

            html += '<div class="v2-sens-grid">';
            rows.forEach(function (r) {
                html += ''
                    + '<div class="v2-sens-row">'
                    +   '<div class="small"><div class="fw-semibold">' + $('<div>').text(r.name).html() + '</div>'
                    +     '<div class="text-muted">base ' + String((r.base_value != null && Number.isFinite(r.base_value)) ? r.base_value.toFixed(3) : '—') + '</div></div>'
                    +   '<div>' + tornadoBar(r.delta_low, r.delta_high, maxAbs) + '</div>'
                    +   '<div class="text-end small">'
                    +     '<div class="text-muted">low ' + fmtSigned(r.delta_low, 2) + '</div>'
                    +     '<div class="text-muted">high ' + fmtSigned(r.delta_high, 2) + '</div>'
                    +   '</div>'
                    + '</div>';
            });
            html += '</div>';

            // Ranking table (top 10)
            html += '<hr class="my-2">';
            html += '<div class="table-responsive"><table class="table table-sm table-bordered align-middle mb-0">';
            html += '<thead><tr>'
                + '<th>Factor</th><th>Base</th><th>Low</th><th>High</th>'
                + '<th>Δ (low)</th><th>Δ (high)</th><th>Elasticity</th>'
                + '</tr></thead><tbody>';
            rows.slice(0, 10).forEach(function (r) {
                var eLow = (r.low_value !== r.base_value) ? (r.delta_low / (r.low_value - r.base_value)) : NaN;
                var eHigh = (r.high_value !== r.base_value) ? (r.delta_high / (r.high_value - r.base_value)) : NaN;
                var elas = Number.isFinite(eLow) && Number.isFinite(eHigh) ? ((Math.abs(eLow) > Math.abs(eHigh)) ? eLow : eHigh) : (Number.isFinite(eLow) ? eLow : eHigh);
                html += '<tr>'
                    + '<td class="small fw-semibold">' + $('<div>').text(r.name).html() + '</td>'
                    + '<td class="small">' + (Number.isFinite(r.base_value) ? r.base_value.toFixed(3) : '—') + '</td>'
                    + '<td class="small">' + (Number.isFinite(r.low_value) ? r.low_value.toFixed(3) : '—') + '</td>'
                    + '<td class="small">' + (Number.isFinite(r.high_value) ? r.high_value.toFixed(3) : '—') + '</td>'
                    + '<td class="small">' + fmtSigned(r.delta_low, 2) + '</td>'
                    + '<td class="small">' + fmtSigned(r.delta_high, 2) + '</td>'
                    + '<td class="small">' + (Number.isFinite(elas) ? elas.toFixed(2) : '—') + '</td>'
                    + '</tr>';
            });
            html += '</tbody></table></div>';

            html += '</div>';
            $host.html(html);
            $host.find('.v2-sens-mode[data-mode="' + state.mode + '"]').addClass('active');
            $host.find('.v2-sens-metric[data-metric="' + state.metric + '"]').addClass('active');
            $host.find('.v2-sens-scope').val(state.scope);
        }

        function computeFactorsAndRun() {
            state.error = '';
            state.loading = true;
            render();

            if (state.abort) {
                try { state.abort.abort(); } catch (e) {}
            }
            var ctrl = new AbortController();
            state.abort = ctrl;

            var mode = state.mode;
            var metric = state.metric;
            var stepPct = clamp01(state.stepPct);

            function runWithFactors(factors) {
                var baseMetric = extractMetric(state.basePayload, mode, metric);
                var tasks = [];
                var results = [];

                function cached(key) { return state.cache[key]; }
                function put(key, val) { state.cache[key] = val; }

                factors.forEach(function (f) {
                    ['low', 'high'].forEach(function (side) {
                        var v = side === 'low' ? f.low : f.high;
                        var overrides = f.makeOverrides(v);
                        var key = JSON.stringify({ id: f.id, side: side, mode: mode, metric: metric, v: v, overrides: overrides });
                        tasks.push({ factor: f, side: side, v: v, overrides: overrides, key: key });
                    });
                });

                // Simple client-side rate limiting: process sequentially to avoid bursts.
                var i = 0;
                function next() {
                    if (ctrl.signal.aborted) return;
                    if (i >= tasks.length) {
                        // Merge per-factor low/high into rows and sort by max abs delta
                        var byId = {};
                        results.forEach(function (r) {
                            byId[r.id] = byId[r.id] || { id: r.id, name: r.name, base_value: r.base_value, low_value: r.low_value, high_value: r.high_value, delta_low: NaN, delta_high: NaN };
                            byId[r.id][r.side === 'low' ? 'delta_low' : 'delta_high'] = r.delta;
                        });
                        var rows = Object.keys(byId).map(function (k) { return byId[k]; });
                        rows.sort(function (a, b) {
                            var am = Math.max(Math.abs(a.delta_low || 0), Math.abs(a.delta_high || 0));
                            var bm = Math.max(Math.abs(b.delta_low || 0), Math.abs(b.delta_high || 0));
                            return bm - am;
                        });
                        state.results = rows;
                        state.loading = false;
                        render();
                        return;
                    }

                    var t = tasks[i++];
                    if (cached(t.key)) {
                        var simMetric = cached(t.key);
                        results.push({
                            id: t.factor.id,
                            name: t.factor.name,
                            side: t.side,
                            base_value: t.factor.base,
                            low_value: t.factor.low,
                            high_value: t.factor.high,
                            delta: simMetric - baseMetric
                        });
                        next();
                        return;
                    }

                    simulateV2(state.riskId, mode, t.overrides, state.scope === 'per_control' ? 'full' : 'minimal', ctrl.signal)
                        .then(function (resp) {
                            if (ctrl.signal.aborted) return;
                            var payload = resp && resp.data && (resp.data.data || resp.data);
                            if (!payload) throw new Error((resp && (resp.message || resp.error)) || 'Simulation failed');
                            var simMetric = extractMetric(payload, mode, metric);
                            put(t.key, simMetric);
                            results.push({
                                id: t.factor.id,
                                name: t.factor.name,
                                side: t.side,
                                base_value: t.factor.base,
                                low_value: t.factor.low,
                                high_value: t.factor.high,
                                delta: simMetric - baseMetric
                            });
                            next();
                        })
                        .catch(function (err) {
                            if (ctrl.signal.aborted) return;
                            state.error = 'Sensitivity compute failed: ' + String(err && err.message ? err.message : err);
                            state.loading = false;
                            render();
                        });
                }

                next();
            }

            // Factors
            if (state.scope !== 'per_control') {
                runWithFactors(buildGlobalFactors(state.basePayload, mode, stepPct));
                return;
            }

            // Per-control: need controls_used snapshot. If base payload doesn't have it, fetch once.
            var controlsUsed = state.controlsUsed || (state.basePayload && state.basePayload.meta && state.basePayload.meta.controls_used) || null;
            if (controlsUsed) {
                state.controlsUsed = controlsUsed;
                var legKey = mode === 'target' ? 'planned' : 'current';
                var factors = buildPerControlFactors(controlsUsed, legKey, stepPct, state.controlLimit);
                if (!factors.length) {
                    state.error = 'Per-control sensitivity unavailable (no controls_used snapshot).';
                    state.loading = false;
                    render();
                    return;
                }
                runWithFactors(factors);
                return;
            }

            // Fetch base controls snapshot via simulate_v2 (no overrides). Still read-only and deterministic.
            simulateV2(state.riskId, mode, {}, 'full', ctrl.signal)
                .then(function (resp) {
                    if (ctrl.signal.aborted) return;
                    var payload = resp && resp.data && (resp.data.data || resp.data);
                    var cu = payload && payload.meta && payload.meta.controls_used;
                    if (!cu) throw new Error('simulate_v2 did not return controls_used');
                    state.controlsUsed = cu;
                    var legKey = mode === 'target' ? 'planned' : 'current';
                    var factors = buildPerControlFactors(cu, legKey, stepPct, state.controlLimit);
                    runWithFactors(factors.length ? factors : buildGlobalFactors(state.basePayload, mode, stepPct));
                })
                .catch(function (err) {
                    if (ctrl.signal.aborted) return;
                    state.error = 'Unable to load base controls snapshot: ' + String(err && err.message ? err.message : err);
                    state.loading = false;
                    render();
                });
        }

        var debouncedRecompute = debounce(computeFactorsAndRun, 400);

        function bind() {
            $host.off('.v2sens');

            $host.on('click.v2sens', '.v2-sens-mode', function () {
                state.mode = $(this).data('mode') === 'target' ? 'target' : 'current';
                state.results = [];
                render();
            });
            $host.on('click.v2sens', '.v2-sens-metric', function () {
                state.metric = $(this).data('metric') === 'impact' ? 'impact' : 'score';
                state.results = [];
                render();
            });
            $host.on('change.v2sens', '.v2-sens-scope', function () {
                state.scope = $(this).val() === 'per_control' ? 'per_control' : 'global';
                state.results = [];
                render();
            });
            $host.on('input.v2sens', '.v2-sens-step', function () {
                var pct = n($(this).val(), 20) / 100;
                state.stepPct = clamp01(pct);
                debouncedRecompute();
            });
            $host.on('input.v2sens', '.v2-sens-limit', function () {
                state.controlLimit = Math.max(1, parseInt($(this).val(), 10) || 10);
                debouncedRecompute();
            });
            $host.on('click.v2sens', '.v2-sens-recompute', function () {
                computeFactorsAndRun();
            });
        }

        render();
        bind();
    }

    window.V2Sensitivity = { mount: mount };
})();

