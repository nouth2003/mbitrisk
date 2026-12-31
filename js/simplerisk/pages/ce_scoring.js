/* P6.5 — incremental scoring updates (diff-only recompute). */
(function ($) {
    'use strict';

    var updateTimers = {};
    var inflight = {};

    function readGuardHash($scope) {
        var $root = $scope.find('#ce-root').first();
        if ($root.length) {
            var h = $root.attr('data-guard-hash') || $root.data('guardHash');
            if (h) {
                return String(h);
            }
        }
        return '';
    }

    function buildPayload($panel) {
        var riskId = parseInt($panel.data('risk-id') || $panel.data('riskId') || 0, 10);
        var ceStatus = $panel.data('ce-status') || $panel.data('ceStatus') || 'current';
        var tabContext = $panel.data('tab-context') || $panel.data('tabContext') || 'mitigation';
        var mode = $panel.data('mode') || 'edit';
        var controls = [];

        $panel.find('tr.mitigation-ce-data-row').each(function () {
            var $tr = $(this);
            var cid = parseInt($tr.data('control-id') || 0, 10);
            if (!cid) {
                return;
            }
            var ceL = parseFloat($tr.attr('data-ce-l'));
            var ceI = parseFloat($tr.attr('data-ce-i'));
            if (isNaN(ceL)) {
                ceL = parseFloat($tr.find('.mitigation-ce-input-l').val()) || 0;
            }
            if (isNaN(ceI)) {
                ceI = parseFloat($tr.find('.mitigation-ce-input-i').val()) || 0;
            }
            var effL = parseFloat($tr.attr('data-eff-l'));
            var effI = parseFloat($tr.attr('data-eff-i'));
            var deL = parseFloat($tr.attr('data-de-l'));
            var deI = parseFloat($tr.attr('data-de-i'));
            if (isNaN(effL)) {
                effL = parseFloat($tr.data('eff-l')) || 0;
            }
            if (isNaN(effI)) {
                effI = parseFloat($tr.data('eff-i')) || 0;
            }
            if (isNaN(deL)) {
                deL = parseFloat($tr.data('de-l')) || 0;
            }
            if (isNaN(deI)) {
                deI = parseFloat($tr.data('de-i')) || 0;
            }
            controls.push({
                control_id: cid,
                ce_l: ceL,
                ce_i: ceI,
                eff_l: effL,
                eff_i: effI,
                de_l: deL,
                de_i: deI
            });
        });

        var $scope = $panel.closest('.risk-details');
        return {
            risk_id: riskId,
            ce_status: ceStatus,
            tab_context: tabContext,
            view_mode: mode,
            guard_hash: readGuardHash($scope.length ? $scope : $panel),
            changes: { controls: controls }
        };
    }

    function applyScoreResult($panel, body) {
        if (!body || !body.ok) {
            return;
        }
        if (body.noop || body.cascade_skip) {
            return;
        }
        if (typeof window.updateUIWithDelta === 'function') {
            window.updateUIWithDelta($panel, body);
        } else {
            $panel.trigger('ce:delta-summary', [body.summary || body, body.delta || null]);
        }
    }

    function incrementalUpdate($panel) {
        if (!$panel || !$panel.length) {
            return $.Deferred().resolve().promise();
        }
        if ($panel.data('controls-readonly') === 1 || $panel.data('controlsReadonly') === 1) {
            return $.Deferred().resolve().promise();
        }

        var payload = buildPayload($panel);
        if (!payload.risk_id) {
            return $.Deferred().resolve().promise();
        }

        var key = payload.risk_id + ':' + payload.ce_status;
        if (inflight[key]) {
            return inflight[key];
        }

        var url = (typeof BASE_URL !== 'undefined' ? BASE_URL : '')
            + '/api/management/risk/ce/update-score';

        inflight[key] = $.ajax({
            type: 'POST',
            url: url,
            contentType: 'application/json; charset=utf-8',
            data: JSON.stringify(payload),
            dataType: 'json'
        }).done(function (res) {
            var body = res && res.data ? res.data : res;
            if (body && body.aborted) {
                return;
            }
            applyScoreResult($panel, body);
        }).always(function () {
            delete inflight[key];
        });

        return inflight[key];
    }

    /**
     * Debounced incremental score update (~50ms).
     */
    window.ceIncrementalUpdate = function ($panel) {
        if (!$panel || !$panel.length) {
            return;
        }
        var payload = buildPayload($panel);
        var key = payload.risk_id + ':' + payload.ce_status;
        clearTimeout(updateTimers[key]);
        updateTimers[key] = setTimeout(function () {
            incrementalUpdate($panel);
        }, 50);
    };

    window.ceIncrementalUpdateNow = incrementalUpdate;

    $(function () {
        $(document).on('ce:control-changed', '.mitigation-ce-unified-panel', function () {
            window.ceIncrementalUpdate($(this));
        });
    });
}(jQuery));
