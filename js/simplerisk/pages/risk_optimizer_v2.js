/* V2 Risk Optimizer — deterministic, explainable, read-only (simulate_v2 only) */

(function () {
    'use strict';

    if (window.V2Optimizer) return;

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

    function stableStringify(obj) {
        // Deterministic JSON stringify: sorts object keys recursively.
        if (obj === null || obj === undefined) return 'null';
        if (typeof obj !== 'object') return JSON.stringify(obj);
        if (Array.isArray(obj)) return '[' + obj.map(stableStringify).join(',') + ']';
        var keys = Object.keys(obj).sort();
        var parts = [];
        for (var i = 0; i < keys.length; i++) {
            var k = keys[i];
            parts.push(JSON.stringify(k) + ':' + stableStringify(obj[k]));
        }
        return '{' + parts.join(',') + '}';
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

    function mergeOverrides(base, add) {
        // Deterministic deep merge with special-case controls replacement.
        base = base || {};
        add = add || {};
        var out = $.extend(true, {}, base);

        function mergeObj(dst, src) {
            Object.keys(src || {}).forEach(function (k) {
                var sv = src[k];
                if (sv && typeof sv === 'object' && !Array.isArray(sv)) {
                    dst[k] = dst[k] && typeof dst[k] === 'object' && !Array.isArray(dst[k]) ? dst[k] : {};
                    mergeObj(dst[k], sv);
                } else {
                    dst[k] = sv;
                }
            });
        }

        // If either override touches controls.{current|planned}, last-write-wins for that leg (full replacement arrays).
        if (add.controls) {
            out.controls = out.controls || {};
            if (add.controls.current) out.controls.current = add.controls.current;
            if (add.controls.planned) out.controls.planned = add.controls.planned;
        }

        var shallow = $.extend(true, {}, add);
        delete shallow.controls;
        mergeObj(out, shallow);
        return out;
    }

    function buildAtomicActions(basePayload, controlsUsed, mode, stepPct, maxControls) {
        stepPct = clamp01(stepPct);
        maxControls = Math.max(1, parseInt(maxControls || 10, 10) || 10);

        var actions = [];

        function addAction(a) {
            a = a || {};
            if (!a.id) return;
            actions.push(a);
        }

        // Global factors (always available).
        var deBase = (basePayload && basePayload.de && basePayload.de[mode]) != null ? n(basePayload.de[mode], 0) : 0;
        var ceBaseL = (basePayload && basePayload.ce && basePayload.ce[mode] && basePayload.ce[mode].L) != null ? n(basePayload.ce[mode].L, 0) : 0;
        var ceBaseI = (basePayload && basePayload.ce && basePayload.ce[mode] && basePayload.ce[mode].I) != null ? n(basePayload.ce[mode].I, 0) : 0;

        addAction({
            id: 'de_down_' + mode,
            type: 'global',
            label: 'Reduce Direct Exposure (' + mode + ') by ' + String(Math.round(stepPct * 100)) + '%',
            cost: null,
            overrides: (function () { var o = { direct_exposure: {} }; o.direct_exposure[mode] = clamp01(deBase * (1 - stepPct)); return o; })(),
            explanation: ['Direct exposure reduced → lowers impact-axis vulnerability', 'Uses V2 simulate_v2 (read-only)']
        });
        addAction({
            id: 'ceL_up_' + mode,
            type: 'global',
            label: 'Increase CE.L (' + mode + ') by ' + String(Math.round(stepPct * 100)) + '%',
            cost: null,
            overrides: (function () { var o = { control_effectiveness: {} }; o.control_effectiveness[mode] = { L: clamp01(ceBaseL * (1 + stepPct)) }; return o; })(),
            explanation: ['Control effectiveness (likelihood) increased → lowers L', 'Uses V2 simulate_v2 (read-only)']
        });
        addAction({
            id: 'ceI_up_' + mode,
            type: 'global',
            label: 'Increase CE.I (' + mode + ') by ' + String(Math.round(stepPct * 100)) + '%',
            cost: null,
            overrides: (function () { var o = { control_effectiveness: {} }; o.control_effectiveness[mode] = { I: clamp01(ceBaseI * (1 + stepPct)) }; return o; })(),
            explanation: ['Control effectiveness (impact) increased → lowers I', 'Uses V2 simulate_v2 (read-only)']
        });

        // Per-control actions (if controls snapshot available).
        var legKey = mode === 'target' ? 'planned' : 'current';
        var rows = controlsUsed && controlsUsed[legKey] ? controlsUsed[legKey] : [];
        if (Array.isArray(rows) && rows.length) {
            var ranked = rows.slice().sort(function (a, b) {
                var as = n(a.effectiveness_likelihood, 0) + n(a.effectiveness_impact, 0);
                var bs = n(b.effectiveness_likelihood, 0) + n(b.effectiveness_impact, 0);
                return bs - as;
            }).slice(0, maxControls);

            ranked.forEach(function (row) {
                var cid = parseInt(row.control_id, 10) || 0;
                if (cid <= 0) return;

                // Disable: remove this control from the list.
                addAction({
                    id: 'ctrl_disable_' + legKey + '_' + String(cid),
                    type: 'control',
                    label: 'Disable control #' + String(cid) + ' (' + legKey + ')',
                    overrides: (function () {
                        var next = rows.filter(function (r) { return (parseInt(r.control_id, 10) || 0) !== cid; });
                        var o = { controls: {} };
                        if (legKey === 'current') o.controls.current = next;
                        else o.controls.planned = next;
                        return o;
                    })(),
                    explanation: ['Control removed from effectiveness set', 'Useful for “what if this control fails” analysis']
                });

                // Boost: scale this control’s effectiveness.
                addAction({
                    id: 'ctrl_boost_' + legKey + '_' + String(cid),
                    type: 'control',
                    label: 'Boost control #' + String(cid) + ' effectiveness by ' + String(Math.round(stepPct * 100)) + '% (' + legKey + ')',
                    overrides: (function () {
                        var next = rows.map(function (r) {
                            if ((parseInt(r.control_id, 10) || 0) !== cid) return r;
                            var out = $.extend({}, r);
                            out.effectiveness_likelihood = clamp01(n(r.effectiveness_likelihood, 0) * (1 + stepPct));
                            out.effectiveness_impact = clamp01(n(r.effectiveness_impact, 0) * (1 + stepPct));
                            return out;
                        });
                        var o = { controls: {} };
                        if (legKey === 'current') o.controls.current = next;
                        else o.controls.planned = next;
                        return o;
                    })(),
                    explanation: ['Control strengthened (scaled effectiveness)', 'Uses controls_used snapshot + simulate_v2']
                });
            });
        }

        // Deterministic ordering.
        actions.sort(function (a, b) { return String(a.id).localeCompare(String(b.id)); });
        return actions;
    }

    function mount($host, basePayload, riskId, opts) {
        opts = opts || {};
        if (!$host || !$host.length) return;
        if (!basePayload || typeof basePayload !== 'object') return;
        riskId = parseInt(riskId, 10) || 0;
        if (riskId <= 0) return;

        var state = $host.data('v2OptState');
        if (!state) {
            state = {
                riskId: riskId,
                basePayload: basePayload,
                mode: 'current',
                metric: 'score', // score|impact
                stepPct: 0.2,
                maxActions: 25,
                maxControls: 10,
                maxBudget: '',
                loading: false,
                error: '',
                actions: [],
                evaluated: [],
                bestCombo: null,
                cache: {},
                abort: null,
                controlsUsed: null
            };
            $host.data('v2OptState', state);
        } else {
            state.riskId = riskId;
            state.basePayload = basePayload;
        }

        function render() {
            var html = ''
                + '<style>'
                + '.v2-opt-wrap{border:1px solid rgba(0,0,0,0.1);border-radius:8px;padding:10px;background:#fff;margin-top:10px;}'
                + '.v2-opt-skel{height:10px;background:rgba(0,0,0,0.08);border-radius:6px;margin:6px 0;}'
                + '</style>';
            html += '<div class="v2-opt-wrap">'
                + '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">'
                +   '<div class="fw-semibold">Risk Optimizer <span class="text-muted small">(Simulation not saved)</span></div>'
                +   '<div class="d-flex align-items-center gap-2">'
                +     '<div class="btn-group btn-group-sm" role="group">'
                +       '<button type="button" class="btn btn-outline-primary v2-opt-mode" data-mode="current">Current</button>'
                +       '<button type="button" class="btn btn-outline-primary v2-opt-mode" data-mode="target">Target</button>'
                +     '</div>'
                +     '<div class="btn-group btn-group-sm" role="group">'
                +       '<button type="button" class="btn btn-outline-secondary v2-opt-metric" data-metric="score">Score</button>'
                +       '<button type="button" class="btn btn-outline-secondary v2-opt-metric" data-metric="impact">Impact</button>'
                +     '</div>'
                +     '<div class="input-group input-group-sm" style="width:150px;">'
                +       '<span class="input-group-text">Step</span>'
                +       '<input class="form-control v2-opt-step" value="' + String(Math.round(state.stepPct * 100)) + '"/>'
                +       '<span class="input-group-text">%</span>'
                +     '</div>'
                +     '<div class="input-group input-group-sm" style="width:150px;">'
                +       '<span class="input-group-text">Max</span>'
                +       '<input class="form-control v2-opt-max" value="' + String(state.maxActions) + '"/>'
                +     '</div>'
                +     '<button type="button" class="btn btn-sm btn-primary v2-opt-run">Run</button>'
                +   '</div>'
                + '</div>';

            if (state.error) {
                html += '<div class="alert alert-danger py-2 small mb-2">' + $('<div>').text(state.error).html() + '</div>';
            }

            if (state.loading) {
                html += '<div class="v2-opt-skel w-50"></div><div class="v2-opt-skel w-75"></div><div class="v2-opt-skel w-100"></div>';
                html += '</div>';
                $host.html(html);
                $host.find('.v2-opt-mode[data-mode="' + state.mode + '"]').addClass('active');
                $host.find('.v2-opt-metric[data-metric="' + state.metric + '"]').addClass('active');
                return;
            }

            var baseVal = extractMetric(state.basePayload, state.mode, state.metric);
            html += '<div class="small text-muted mb-2">Base ' + state.metric + ' (' + state.mode + '): <span class="fw-semibold">' + (Number.isFinite(baseVal) ? baseVal.toFixed(2) : '—') + '</span></div>';

            // Section A — top actions
            html += '<div class="fw-semibold mb-1">Top actions</div>';
            html += '<div class="table-responsive"><table class="table table-sm table-bordered align-middle mb-2">';
            html += '<thead><tr><th>Action</th><th>Δ</th><th>After</th><th>Efficiency</th></tr></thead><tbody>';
            if (!state.evaluated.length) {
                html += '<tr><td colspan="4" class="text-muted small">Run optimizer to get recommendations.</td></tr>';
            } else {
                state.evaluated.slice(0, 20).forEach(function (r) {
                    html += '<tr data-action-id="' + r.id + '">'
                        + '<td class="small"><a href="#" class="v2-opt-show">' + $('<div>').text(r.label).html() + '</a></td>'
                        + '<td class="small fw-semibold">' + (r.delta >= 0 ? '+' : '') + r.delta.toFixed(2) + '</td>'
                        + '<td class="small">' + r.after.toFixed(2) + '</td>'
                        + '<td class="small">' + (Number.isFinite(r.efficiency) ? r.efficiency.toFixed(2) : '—') + '</td>'
                        + '</tr>';
                });
            }
            html += '</tbody></table></div>';

            // Section B — best combination
            html += '<div class="fw-semibold mb-1">Best combination</div>';
            if (!state.bestCombo) {
                html += '<div class="text-muted small mb-2">No plan yet.</div>';
            } else {
                html += '<div class="border rounded p-2 mb-2 bg-light">'
                    + '<div class="fw-semibold">Best plan to reduce risk</div>'
                    + '<div class="small text-muted">Final: <span class="fw-semibold">' + state.bestCombo.final.toFixed(2) + '</span>'
                    + ' · Total Δ: <span class="fw-semibold">' + (state.bestCombo.totalDelta >= 0 ? '+' : '') + state.bestCombo.totalDelta.toFixed(2) + '</span></div>'
                    + '<ul class="small mb-0 mt-2">' + state.bestCombo.actions.map(function (a) {
                        return '<li>' + $('<div>').text(a.label).html() + '</li>';
                    }).join('') + '</ul>'
                    + '</div>';
            }

            // Section C — explain
            html += '<div class="fw-semibold mb-1">Explain why</div>';
            html += '<div class="v2-opt-explain text-muted small">Click an action above to see its simulated Explain panel.</div>';

            html += '</div>';
            $host.html(html);
            $host.find('.v2-opt-mode[data-mode="' + state.mode + '"]').addClass('active');
            $host.find('.v2-opt-metric[data-metric="' + state.metric + '"]').addClass('active');
        }

        function evalCandidate(overrides, traceLevel, abortSignal) {
            var key = stableStringify({ mode: state.mode, metric: state.metric, overrides: overrides || {}, trace: traceLevel || 'minimal' });
            if (state.cache[key]) return Promise.resolve(state.cache[key]);
            return simulateV2(state.riskId, state.mode, overrides, traceLevel, abortSignal).then(function (resp) {
                var payload = resp && resp.data && (resp.data.data || resp.data);
                if (!payload) throw new Error((resp && (resp.message || resp.error)) || 'Simulation failed');
                state.cache[key] = payload;
                return payload;
            });
        }

        function runOptimizer() {
            state.error = '';
            state.loading = true;
            state.evaluated = [];
            state.bestCombo = null;
            render();

            if (state.abort) { try { state.abort.abort(); } catch (e) {} }
            var ctrl = new AbortController();
            state.abort = ctrl;

            var baseMetric = extractMetric(state.basePayload, state.mode, state.metric);

            // Always refresh controls snapshot from simulate_v2(full) to respect “simulate_v2 only” rule.
            evalCandidate({}, 'full', ctrl.signal).then(function (baseFull) {
                if (ctrl.signal.aborted) return;
                state.controlsUsed = baseFull && baseFull.meta && baseFull.meta.controls_used ? baseFull.meta.controls_used : null;

                var step = clamp01(state.stepPct);
                var actions = buildAtomicActions(state.basePayload, state.controlsUsed, state.mode, step, state.maxControls);
                state.actions = actions;

                // Evaluate atomic actions (concurrency-limited).
                var maxEval = Math.max(1, parseInt(state.maxActions || 25, 10) || 25);
                var list = actions.slice(0, maxEval);

                var idx = 0;
                var inflight = 0;
                var done = 0;
                var out = [];
                var CONC = 6;

                function pump() {
                    if (ctrl.signal.aborted) return;
                    while (inflight < CONC && idx < list.length) {
                        (function (a) {
                            inflight++;
                            evalCandidate(a.overrides, 'minimal', ctrl.signal).then(function (payload) {
                                inflight--;
                                done++;
                                var after = extractMetric(payload, state.mode, state.metric);
                                var delta = after - baseMetric;
                                // For minimization we want negative delta; store “improvement” as -(delta).
                                var improvement = -delta;
                                out.push({
                                    id: a.id,
                                    type: a.type,
                                    label: a.label,
                                    overrides: a.overrides,
                                    after: after,
                                    delta: -improvement, // keep sign consistent with “Δ = after - base”
                                    improvement: improvement,
                                    cost: a.cost,
                                    efficiency: a.cost != null && a.cost > 0 ? (improvement / a.cost) : improvement,
                                    explanation: a.explanation || []
                                });
                                pump();
                            }).catch(function (err) {
                                inflight--;
                                done++;
                                // Skip failed candidate deterministically (keep going).
                                pump();
                            });
                        })(list[idx++]);
                    }
                    if (done >= list.length && inflight === 0) finish();
                }

                function finish() {
                    if (ctrl.signal.aborted) return;
                    // Rank by improvement desc; stable tie-break by id.
                    out.sort(function (a, b) {
                        if (b.improvement !== a.improvement) return b.improvement - a.improvement;
                        return String(a.id).localeCompare(String(b.id));
                    });
                    state.evaluated = out;

                    // Greedy combine top-K actions.
                    var K = Math.min(12, out.length);
                    var selected = [];
                    var combinedOverrides = {};
                    var currentMetric = baseMetric;
                    var totalDelta = 0;

                    function greedyStep(i) {
                        if (ctrl.signal.aborted) return;
                        if (i >= K) {
                            state.bestCombo = { actions: selected, totalDelta: totalDelta, final: currentMetric };
                            state.loading = false;
                            render();
                            return;
                        }
                        var best = null;
                        var bestPayload = null;
                        var bestMetric = currentMetric;
                        var j = 0;

                        function tryNext() {
                            if (ctrl.signal.aborted) return;
                            if (j >= K) {
                                if (best && bestPayload) {
                                    selected.push(best);
                                    combinedOverrides = mergeOverrides(combinedOverrides, best.overrides);
                                    currentMetric = bestMetric;
                                    totalDelta = currentMetric - baseMetric;
                                    greedyStep(i + 1);
                                } else {
                                    state.bestCombo = { actions: selected, totalDelta: totalDelta, final: currentMetric };
                                    state.loading = false;
                                    render();
                                }
                                return;
                            }
                            var cand = out[j++];
                            if (selected.some(function (s) { return s.id === cand.id; })) { tryNext(); return; }
                            var merged = mergeOverrides(combinedOverrides, cand.overrides);
                            evalCandidate(merged, 'minimal', ctrl.signal).then(function (payload) {
                                var m = extractMetric(payload, state.mode, state.metric);
                                if (m < bestMetric - 1e-9) { // strict improvement
                                    best = cand;
                                    bestPayload = payload;
                                    bestMetric = m;
                                }
                                tryNext();
                            }).catch(function () { tryNext(); });
                        }

                        // initialize bestMetric to current (want lower)
                        bestMetric = currentMetric;
                        tryNext();
                    }

                    greedyStep(0);
                }

                pump();
            }).catch(function (err) {
                if (ctrl.signal.aborted) return;
                state.error = 'Optimizer failed: ' + String(err && err.message ? err.message : err);
                state.loading = false;
                render();
            });
        }

        function showExplain(actionId) {
            var item = (state.evaluated || []).filter(function (x) { return x.id === actionId; })[0];
            if (!item) return;
            if (state.abort) { try { state.abort.abort(); } catch (e) {} }
            var ctrl = new AbortController();
            state.abort = ctrl;

            var $box = $host.find('.v2-opt-explain');
            $box.html('<div class="text-muted small">Loading explanation…</div>');
            evalCandidate(item.overrides, 'full', ctrl.signal).then(function (payload) {
                if (ctrl.signal.aborted) return;
                var R = window.V2ExplainRenderer;
                if (!R || typeof R.renderV2ScoreExplainTrace !== 'function') {
                    $box.html('<div class="text-muted small">Explain renderer not available.</div>');
                    return;
                }
                $box.html('<div class="mb-2 small"><span class="badge bg-info text-dark">Simulation</span> <span class="fw-semibold">'
                    + $('<div>').text(item.label).html() + '</span></div><div class="v2-opt-explain-host"></div>');
                R.renderV2ScoreExplainTrace($box.find('.v2-opt-explain-host'), payload);
            }).catch(function (err) {
                if (ctrl.signal.aborted) return;
                $box.html('<div class="alert alert-danger py-2 small mb-0">Explain failed: ' + $('<div>').text(String(err && err.message ? err.message : err)).html() + '</div>');
            });
        }

        var debouncedInputs = debounce(function () { /* noop: we only run on button */ }, 400);

        function bind() {
            $host.off('.v2opt');

            $host.on('click.v2opt', '.v2-opt-mode', function () {
                state.mode = $(this).data('mode') === 'target' ? 'target' : 'current';
                state.evaluated = [];
                state.bestCombo = null;
                render();
            });
            $host.on('click.v2opt', '.v2-opt-metric', function () {
                state.metric = $(this).data('metric') === 'impact' ? 'impact' : 'score';
                state.evaluated = [];
                state.bestCombo = null;
                render();
            });
            $host.on('input.v2opt', '.v2-opt-step', function () {
                state.stepPct = clamp01(n($(this).val(), 20) / 100);
                debouncedInputs();
            });
            $host.on('input.v2opt', '.v2-opt-max', function () {
                state.maxActions = Math.max(1, parseInt($(this).val(), 10) || 25);
                debouncedInputs();
            });
            $host.on('click.v2opt', '.v2-opt-run', function () {
                runOptimizer();
            });
            $host.on('click.v2opt', '.v2-opt-show', function (e) {
                e.preventDefault();
                var id = $(this).closest('tr').data('action-id');
                showExplain(String(id || ''));
            });
        }

        render();
        bind();
    }

    window.V2Optimizer = { mount: mount };
})();

