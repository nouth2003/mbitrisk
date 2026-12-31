/* V2 Scenario Comparison UI (side-by-side) — pure renderer using risk_score_payload + /api/risk/simulate_v2 */

(function () {
    'use strict';

    if (window.V2ScenarioCompare) return;

    function n(v, fallback) {
        var x = Number(v);
        return Number.isFinite(x) ? x : (fallback === undefined ? 0 : fallback);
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

    function deltaBadge(delta, label, compact) {
        if (!Number.isFinite(delta)) return '';
        var up = delta > 0;
        var down = delta < 0;
        var cls = up ? 'text-danger' : (down ? 'text-success' : 'text-muted');
        var arrow = up ? '↑' : (down ? '↓' : '→');
        var sign = delta > 0 ? '+' : '';
        var fmt = compact ? String(Math.round(delta)) : String(delta.toFixed(2));
        return ''
            + '<div class="small ' + cls + '">'
            +   '<span class="fw-semibold">' + arrow + '</span> '
            +   '<span class="text-muted">' + label + '</span> '
            +   '<span class="fw-semibold">' + sign + fmt + '</span>'
            + '</div>';
    }

    function scenarioColSkeleton() {
        return ''
            + '<div class="v2-scen-skel">'
            +   '<div class="v2-scen-skel-line w-50"></div>'
            +   '<div class="v2-scen-skel-box"></div>'
            +   '<div class="v2-scen-skel-box"></div>'
            +   '<div class="v2-scen-skel-box"></div>'
            + '</div>';
    }

    function safeRenderExplain(payload, which, badgeHtml) {
        var R = window.V2ExplainRenderer;
        if (!R || typeof R.mapExplainData !== 'function') {
            return '<div class="text-muted small">Explain renderer not available.</div>';
        }
        var data = R.mapExplainData(payload);
        var leg = which === 'target' ? data.target : data.current;
        var html = '';
        html += badgeHtml || '';
        html += R.renderLikelihoodImpactBlock(leg);
        html += R.renderImpactReductionFlow(leg);
        html += R.renderScoreBreakdown(leg);
        if (!leg || html === '') {
            html = '<div class="border rounded p-2"><div class="fw-semibold">Final score</div><div>' + String(Math.round(n((leg && leg.score) || 0, 0))) + '</div></div>';
        }
        return html;
    }

    function computeDelta(basePayload, simPayload, which) {
        var R = window.V2ExplainRenderer;
        if (!R) return { score: NaN, impact: NaN };
        var base = R.mapExplainData(basePayload);
        var sim = R.mapExplainData(simPayload);
        var bLeg = which === 'target' ? base.target : base.current;
        var sLeg = which === 'target' ? sim.target : sim.current;
        var scoreDelta = n((sLeg && sLeg.score) || NaN, NaN) - n((bLeg && bLeg.score) || NaN, NaN);
        var bImpact = bLeg && bLeg.impact ? bLeg.impact.after_de : NaN;
        var sImpact = sLeg && sLeg.impact ? sLeg.impact.after_de : NaN;
        var impactDelta = n(sImpact, NaN) - n(bImpact, NaN);
        return { score: scoreDelta, impact: impactDelta };
    }

    function simulateV2(riskId, mode, overrides, traceLevel, abortSignal) {
        var url = (typeof BASE_URL !== 'undefined' ? BASE_URL : '') + '/api/risk/simulate_v2';
        var csrf = getCsrfToken();
        // Use form encoding so server-side csrf-magic sees __csrf_magic in POST.
        var form = new URLSearchParams();
        form.set('risk_id', String(riskId || '0'));
        form.set('mode', String(mode || 'both'));
        form.set('trace_level', String(traceLevel || 'full'));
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

    function mount($host, basePayload, riskId, opts) {
        opts = opts || {};
        if (!$host || !$host.length) return;
        if (!basePayload || typeof basePayload !== 'object') return;
        riskId = parseInt(riskId, 10) || 0;
        if (riskId <= 0) return;

        var state = $host.data('v2ScenarioState');
        if (!state) {
            state = {
                riskId: riskId,
                mode: 'current',
                traceLevel: String(opts.trace_level || 'full'),
                basePayload: basePayload,
                scenarios: [],
                nextId: 1
            };
            $host.data('v2ScenarioState', state);
        } else {
            state.riskId = riskId;
            state.basePayload = basePayload;
            state.traceLevel = String(opts.trace_level || state.traceLevel || 'full');
        }

        function newScenario(name, kind, overrides) {
            var id = 'scen-' + String(Date.now()) + '-' + String(state.nextId++);
            return { id: id, name: String(name || 'Scenario'), kind: String(kind || 'simulation'), overrides: overrides || {}, payload: null, loading: false, error: '', abort: null, lastKey: '' };
        }

        function ensureDefaults() {
            if (state.scenarios.length) return;
            state.scenarios = [
                newScenario('Base', 'base', {}),
                newScenario('Best', 'simulation', { direct_exposure: { current: 0.0, target: 0.0 }, control_effectiveness: { current: { L: 0.6, I: 0.6 }, target: { L: 0.75, I: 0.75 } } }),
                newScenario('Worst', 'simulation', { direct_exposure: { current: 1.0, target: 1.0 }, control_effectiveness: { current: { L: 0.0, I: 0.0 }, target: { L: 0.0, I: 0.0 } } })
            ];
        }

        function scenarioPayload(s) { return s.kind === 'base' ? state.basePayload : s.payload; }

        function renderHeader() {
            return ''
                + '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2 v2-scen-header">'
                +   '<div class="fw-semibold">Scenario comparison <span class="text-muted small">(Simulation not saved)</span></div>'
                +   '<div class="d-flex align-items-center gap-2">'
                +     '<div class="btn-group btn-group-sm" role="group">'
                +       '<button type="button" class="btn btn-outline-primary v2-scen-mode" data-mode="current">Current</button>'
                +       '<button type="button" class="btn btn-outline-primary v2-scen-mode" data-mode="target">Target</button>'
                +     '</div>'
                +     '<div class="btn-group btn-group-sm" role="group">'
                +       '<button type="button" class="btn btn-outline-secondary v2-scen-trace" data-trace="minimal">Minimal</button>'
                +       '<button type="button" class="btn btn-outline-secondary v2-scen-trace" data-trace="full">Full</button>'
                +     '</div>'
                +     '<button type="button" class="btn btn-sm btn-primary v2-scen-add">Add Scenario</button>'
                +   '</div>'
                + '</div>';
        }

        function renderScenarioControls(s) {
            if (s.kind === 'base') return '<div class="small text-muted">Base (cached payload) — no API calls.</div>';
            var ov = s.overrides || {};
            var de = ov.direct_exposure || {};
            var ce = ov.control_effectiveness || {};
            var ceCur = ce.current || {};
            var ceTgt = ce.target || {};
            return ''
                + '<div class="v2-scen-editor">'
                +   '<div class="row g-2">'
                +     '<div class="col-6"><label class="form-label small mb-1">DE current</label><input class="form-control form-control-sm v2-scen-de" data-leg="current" value="' + (de.current != null ? String(de.current) : '') + '"/></div>'
                +     '<div class="col-6"><label class="form-label small mb-1">DE target</label><input class="form-control form-control-sm v2-scen-de" data-leg="target" value="' + (de.target != null ? String(de.target) : '') + '"/></div>'
                +     '<div class="col-6"><label class="form-label small mb-1">CE current L/I</label><div class="d-flex gap-1">'
                +         '<input class="form-control form-control-sm v2-scen-ce" data-leg="current" data-axis="L" placeholder="L" value="' + (ceCur.L != null ? String(ceCur.L) : '') + '"/>'
                +         '<input class="form-control form-control-sm v2-scen-ce" data-leg="current" data-axis="I" placeholder="I" value="' + (ceCur.I != null ? String(ceCur.I) : '') + '"/>'
                +       '</div></div>'
                +     '<div class="col-6"><label class="form-label small mb-1">CE target L/I</label><div class="d-flex gap-1">'
                +         '<input class="form-control form-control-sm v2-scen-ce" data-leg="target" data-axis="L" placeholder="L" value="' + (ceTgt.L != null ? String(ceTgt.L) : '') + '"/>'
                +         '<input class="form-control form-control-sm v2-scen-ce" data-leg="target" data-axis="I" placeholder="I" value="' + (ceTgt.I != null ? String(ceTgt.I) : '') + '"/>'
                +       '</div></div>'
                +   '</div>'
                +   '<div class="d-flex flex-wrap gap-1 mt-2">'
                +     '<button type="button" class="btn btn-sm btn-outline-secondary v2-scen-clone">Clone from Base</button>'
                +     '<button type="button" class="btn btn-sm btn-outline-secondary v2-scen-dup">Duplicate</button>'
                +     '<button type="button" class="btn btn-sm btn-outline-secondary v2-scen-reset">Reset</button>'
                +     '<button type="button" class="btn btn-sm btn-outline-primary v2-scen-apply">Apply</button>'
                +   '</div>'
                +   '<div class="small text-muted mt-1">Simulation (not saved)</div>'
                + '</div>';
        }

        function renderScenarioCol(s) {
            var payload = scenarioPayload(s);
            var which = state.mode;
            var badge = s.kind === 'base'
                ? '<div class="mb-2"><span class="badge bg-light text-dark border">Base</span></div>'
                : '<div class="mb-2"><span class="badge bg-info text-dark">Simulation</span></div>';
            var deltaHtml = '';
            if (payload && s.kind !== 'base') {
                var d = computeDelta(state.basePayload, payload, which);
                deltaHtml = '<div class="mb-2"><div class="small text-muted fw-semibold">Delta vs Base</div>'
                    + deltaBadge(d.score, 'Δ score', true)
                    + deltaBadge(d.impact, 'Δ impact', false)
                    + '</div>';
            }
            var title = ''
                + '<div class="d-flex align-items-center justify-content-between gap-2 mb-1">'
                +   '<input class="form-control form-control-sm v2-scen-name" value="' + $('<div>').text(s.name).html() + '"/>'
                +   '<button type="button" class="btn btn-sm btn-outline-danger v2-scen-remove" ' + (s.kind === 'base' ? 'disabled' : '') + '>×</button>'
                + '</div>';

            var body = s.loading ? scenarioColSkeleton()
                : (s.error ? '<div class="alert alert-danger py-2 small mb-0">' + $('<div>').text(s.error).html() + '</div>'
                : (payload ? safeRenderExplain(payload, which, badge + deltaHtml) : (s.kind === 'simulation' ? '<div class="text-muted small">Adjust inputs to simulate.</div>' : '<div class="text-muted small">No data.</div>')));

            return '<div class="v2-scen-col" data-scenario-id="' + s.id + '">' + title + renderScenarioControls(s) + '<div class="v2-scen-render mt-2">' + body + '</div></div>';
        }

        function renderAll() {
            ensureDefaults();
            var html = ''
                + '<style>'
                + '.v2-scen-wrap{border:1px solid rgba(0,0,0,0.1);border-radius:8px;padding:10px;background:#fff;}'
                + '.v2-scen-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:10px;}'
                + '.v2-scen-col{border:1px solid rgba(0,0,0,0.12);border-radius:8px;padding:10px;background:#fafafa;}'
                + '.v2-scen-col .v2-scen-render .border{background:#fff;}'
                + '.v2-scen-skel-line{height:10px;background:rgba(0,0,0,0.08);border-radius:6px;margin:6px 0;}'
                + '.v2-scen-skel-box{height:64px;background:rgba(0,0,0,0.06);border-radius:8px;margin:10px 0;}'
                + '</style>'
                + '<div class="v2-scen-wrap">'
                + renderHeader()
                + '<div class="v2-scen-grid">';
            for (var i = 0; i < state.scenarios.length; i++) html += renderScenarioCol(state.scenarios[i]);
            html += '</div></div>';
            $host.html(html);
            $host.find('.v2-scen-mode[data-mode="' + state.mode + '"]').addClass('active');
            $host.find('.v2-scen-trace[data-trace="' + state.traceLevel + '"]').addClass('active');
        }

        function getScenario(id) {
            for (var i = 0; i < state.scenarios.length; i++) if (state.scenarios[i].id === id) return state.scenarios[i];
            return null;
        }

        function renderColumn(s) {
            var $col = $host.find('.v2-scen-col[data-scenario-id="' + s.id + '"]');
            if (!$col.length) { renderAll(); return; }
            $col.find('.v2-scen-render').html(
                s.loading ? scenarioColSkeleton()
                : (s.error ? '<div class="alert alert-danger py-2 small mb-0">' + $('<div>').text(s.error).html() + '</div>'
                : (scenarioPayload(s) ? safeRenderExplain(scenarioPayload(s), state.mode, (s.kind === 'base'
                    ? '<div class="mb-2"><span class="badge bg-light text-dark border">Base</span></div>'
                    : '<div class="mb-2"><span class="badge bg-info text-dark">Simulation</span></div>')
                    + (s.kind === 'base' ? '' : (function () { var d = computeDelta(state.basePayload, scenarioPayload(s), state.mode); return '<div class="mb-2"><div class="small text-muted fw-semibold">Delta vs Base</div>' + deltaBadge(d.score,'Δ score',true) + deltaBadge(d.impact,'Δ impact',false) + '</div>'; })())
                ) : '<div class="text-muted small">Adjust inputs to simulate.</div>'))
            );
        }

        function scheduleSimulate(s) {
            if (!s || s.kind !== 'simulation') return;
            var key;
            try { key = JSON.stringify({ mode: state.mode, trace: state.traceLevel, overrides: s.overrides || {} }); } catch (e) { key = String(Date.now()); }
            s.lastKey = key;
            if (s.abort) { try { s.abort.abort(); } catch (e) {} }
            var ctrl = new AbortController();
            s.abort = ctrl;
            s.loading = true;
            s.error = '';
            renderColumn(s);
            simulateV2(state.riskId, state.mode, s.overrides, state.traceLevel, ctrl.signal).then(function (resp) {
                if (ctrl.signal.aborted) return;
                var ok = resp && (resp.success || resp.status === 'success' || resp.data) && resp.data;
                if (!ok) {
                    s.error = (resp && (resp.message || resp.error)) ? String(resp.message || resp.error) : 'Simulation failed.';
                    s.loading = false;
                    renderColumn(s);
                    return;
                }
                var payload = resp.data.data || resp.data; // handler returns {success:true,data:payload}
                if (!payload || typeof payload !== 'object') {
                    s.error = 'Simulation returned empty payload.';
                    s.loading = false;
                    renderColumn(s);
                    return;
                }
                s.payload = payload;
                s.loading = false;
                s.error = '';
                renderColumn(s);
            }).catch(function (err) {
                if (ctrl.signal.aborted) return;
                s.error = (err && err.name === 'AbortError') ? '' : ('Request failed: ' + String(err && err.message ? err.message : err));
                s.loading = false;
                renderColumn(s);
            });
        }

        var debouncedSim = debounce(function (scenarioId) {
            var s = getScenario(scenarioId);
            scheduleSimulate(s);
        }, 300);

        function bindEvents() {
            $host.off('.v2scen');

            $host.on('click.v2scen', '.v2-scen-mode', function () {
                state.mode = $(this).data('mode') === 'target' ? 'target' : 'current';
                renderAll();
                state.scenarios.forEach(function (s) { if (s.kind === 'simulation' && s.payload) renderColumn(s); });
            });

            $host.on('click.v2scen', '.v2-scen-trace', function () {
                state.traceLevel = $(this).data('trace') === 'minimal' ? 'minimal' : 'full';
                renderAll();
                state.scenarios.forEach(function (s) { if (s.kind === 'simulation') debouncedSim(s.id); });
            });

            $host.on('click.v2scen', '.v2-scen-add', function () {
                state.scenarios.push(newScenario('Custom', 'simulation', {}));
                renderAll();
            });

            $host.on('click.v2scen', '.v2-scen-remove', function () {
                var id = $(this).closest('.v2-scen-col').data('scenario-id');
                state.scenarios = state.scenarios.filter(function (s) { return s.id !== id; });
                renderAll();
            });

            $host.on('input.v2scen', '.v2-scen-name', function () {
                var id = $(this).closest('.v2-scen-col').data('scenario-id');
                var s = getScenario(id);
                if (s) s.name = $(this).val();
            });

            $host.on('input.v2scen', '.v2-scen-de', function () {
                var $col = $(this).closest('.v2-scen-col');
                var s = getScenario($col.data('scenario-id'));
                if (!s) return;
                s.overrides.direct_exposure = s.overrides.direct_exposure || {};
                var leg = $(this).data('leg') === 'target' ? 'target' : 'current';
                var v = $(this).val();
                s.overrides.direct_exposure[leg] = v === '' ? undefined : parseFloat(v);
                debouncedSim(s.id);
            });

            $host.on('input.v2scen', '.v2-scen-ce', function () {
                var $col = $(this).closest('.v2-scen-col');
                var s = getScenario($col.data('scenario-id'));
                if (!s) return;
                s.overrides.control_effectiveness = s.overrides.control_effectiveness || {};
                var leg = $(this).data('leg') === 'target' ? 'target' : 'current';
                s.overrides.control_effectiveness[leg] = s.overrides.control_effectiveness[leg] || {};
                var axis = $(this).data('axis') === 'I' ? 'I' : 'L';
                var v = $(this).val();
                s.overrides.control_effectiveness[leg][axis] = v === '' ? undefined : parseFloat(v);
                debouncedSim(s.id);
            });

            $host.on('click.v2scen', '.v2-scen-reset', function () {
                var s = getScenario($(this).closest('.v2-scen-col').data('scenario-id'));
                if (!s) return;
                s.overrides = {};
                s.payload = null;
                s.error = '';
                s.loading = false;
                renderAll();
            });

            $host.on('click.v2scen', '.v2-scen-clone', function () {
                var s = getScenario($(this).closest('.v2-scen-col').data('scenario-id'));
                if (!s) return;
                s.overrides = {};
                s.payload = null;
                s.error = '';
                debouncedSim(s.id);
            });

            $host.on('click.v2scen', '.v2-scen-dup', function () {
                var s = getScenario($(this).closest('.v2-scen-col').data('scenario-id'));
                if (!s) return;
                var dup = newScenario(s.name + ' (copy)', 'simulation', JSON.parse(JSON.stringify(s.overrides || {})));
                dup.payload = s.payload;
                state.scenarios.push(dup);
                renderAll();
            });

            $host.on('click.v2scen', '.v2-scen-apply', function () {
                var s = getScenario($(this).closest('.v2-scen-col').data('scenario-id'));
                if (!s) return;
                if (typeof opts.onApply === 'function') {
                    opts.onApply({ risk_id: state.riskId, overrides: s.overrides, payload: s.payload });
                    return;
                }
                if (typeof window.applyScenarioOverrides === 'function') {
                    window.applyScenarioOverrides(state.riskId, s.overrides, s.payload);
                    return;
                }
                if (typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage('Apply handler not configured on this page.', false);
                }
            });
        }

        renderAll();
        bindEvents();

        // Kick off initial simulations for default scenarios (best/worst).
        state.scenarios.forEach(function (s) {
            if (s.kind === 'simulation') debouncedSim(s.id);
        });
    }

    window.V2ScenarioCompare = { mount: mount };
})();

