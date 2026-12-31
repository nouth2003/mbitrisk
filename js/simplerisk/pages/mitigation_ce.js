/* Unified mitigation controls table: inline CE (L/I) save, expand rows, sort/filter */

(function ($) {
    'use strict';

    if (window.__mitigationCeUnifiedBound) {
        return;
    }
    window.__mitigationCeUnifiedBound = true;

    var saveTimers = {};
    var CE_SCALE = window.MITIGATION_CE_SCALE || {};
    var CE_LANG = window.MITIGATION_CE_LANG || {};
    var CE_LIA_COLORS = window.CE_LIA_INDICATOR_COLORS || {};

    function ceScoreCellColor(l, i) {
        var map = window.CE_SCORE_CELL_COLORS || {};
        return map[String(l) + 'x' + String(i)] || '#dee2e6';
    }

    function ceScoreIndicatorHtml(score, l, i, display) {
        var val = parseInt(score, 10);
        var lVal = parseInt(l, 10);
        var iVal = parseInt(i, 10);
        var label = display != null && display !== '' ? String(display) : (val >= 1 ? String(val) : '');
        if (val < 1 || lVal < 1 || iVal < 1 || label === '') {
            return "<span class='lia-level-indicator lia-level-indicator--plain ce-score-indicator'>—</span>";
        }
        var bg = ceScoreCellColor(lVal, iVal);
        return "<span class='lia-level-indicator ce-score-indicator' style='background-color:" + bg + ";'"
            + " data-score-value='" + val + "' data-score-l='" + lVal + "' data-score-i='" + iVal + "'>"
            + $('<div>').text(label).html() + '</span>';
    }

    function ceRiskLevelIndicatorHtml(level, l, i, score) {
        var label = level != null ? String(level) : '';
        var lVal = parseInt(l, 10);
        var iVal = parseInt(i, 10);
        var val = parseFloat(score);
        if (label === '' || lVal < 1 || iVal < 1 || val < 1) {
            return "<span class='lia-level-indicator lia-level-indicator--plain ce-level-indicator'>—</span>";
        }
        var bg = ceScoreCellColor(lVal, iVal);
        return "<span class='lia-level-indicator ce-level-indicator' style='background-color:" + bg + ";'"
            + " title='" + $('<div>').text(label).html() + "'>"
            + $('<div>').text(label).html() + '</span>';
    }

    function ceLiaIndicatorHtml(value, axis, display) {
        var map = CE_LIA_COLORS[axis] || {};
        var val = parseInt(value, 10);
        var label = display != null && display !== '' ? String(display) : (val >= 1 ? String(val) : '');
        if (val < 1 || label === '') {
            return "<span class='lia-level-indicator lia-level-indicator--plain'>—</span>";
        }
        var bg = map[String(val)] || '#dee2e6';
        return "<span class='lia-level-indicator' style='background-color:" + bg + ";'"
            + " data-lia-value='" + val + "' data-lia-axis='" + axis + "'>"
            + $('<div>').text(label).html() + '</span>';
    }

    function isZeroDe(de) {
        return de <= 0 || (typeof de === 'number' && de < 0.0001);
    }

    function deZeroMessage() {
        return CE_LANG.deZeroNoEffect || 'Control has no impact because it is not properly designed';
    }

    function deZeroAssessmentLabel() {
        return CE_LANG.deZeroAssessmentOnly || 'Assessment only – No Effect';
    }

    function deZeroTooltip() {
        return CE_LANG.deZeroTooltip || deZeroMessage();
    }

    function ceReferenceLabel(ceL, ceI) {
        var fmt = CE_LANG.deZeroCeReferenceFormat || 'L %1$s% · I %2$s% (reference)';
        return fmt.replace('%1$s', ceL).replace('%2$s', ceI);
    }

    function ceLevelFromPercent(pctFraction) {
        var p = Math.max(0, Math.min(1, pctFraction));
        var levels = Object.keys(CE_SCALE).map(function (k) { return parseInt(k, 10); }).sort(function (a, b) { return a - b; });
        for (var i = 0; i < levels.length; i++) {
            var level = levels[i];
            var def = CE_SCALE[level];
            if (!def) { continue; }
            var min = parseFloat(def.range_min || 0);
            var max = parseFloat(def.range_max || 1);
            var exclusive = !!def.exclusive_min;
            var above = exclusive ? (p > min + 0.0001) : (p >= min - 0.0001);
            if (above && p <= max + 0.0001) {
                return level;
            }
        }
        return 5;
    }

    function ceMidpointPercent(level) {
        return CE_SCALE[level] ? parseFloat(CE_SCALE[level].percent) : null;
    }

    function panel($el) {
        return $el.closest('.mitigation-ce-unified-panel');
    }

    /** Summary cards may render above the table panel; keep AJAX updates in sync. */
    function summaryScope($panel) {
        var id = $panel.attr('id');
        if (!id) {
            return $panel;
        }
        var $top = $('.mitigation-ce-summary-top[data-ce-panel-id="' + id + '"], .target-ce-summary-top[data-ce-panel-id="' + id + '"]');
        return $top.length ? $top.add($panel) : $panel;
    }

    function ceNeedsHighJustification(ceL, ceI) {
        return parseFloat(ceL) > 70.0001 || parseFloat(ceI) > 70.0001;
    }

    function detailRow($tr) {
        var $next = $tr.next('tr.mitigation-ce-detail-row');
        if ($next.length) {
            return $next;
        }
        var cid = $tr.data('control-id');
        if (cid === undefined || cid === null || cid === '') {
            return $();
        }
        return panel($tr).find('tr.mitigation-ce-detail-row[data-detail-for="' + cid + '"]');
    }

    function detailRowFromExpandBtn($btn) {
        var $dataRow = $btn.closest('tr.mitigation-ce-data-row');
        if ($dataRow.length) {
            return detailRow($dataRow);
        }
        var cid = $btn.attr('data-control-id');
        if (cid === undefined || cid === null || cid === '') {
            cid = $btn.data('controlId');
        }
        if (cid === undefined || cid === null || cid === '') {
            return $();
        }
        return panel($btn).find('tr.mitigation-ce-detail-row[data-detail-for="' + cid + '"]');
    }

    function setDetailRowExpanded($detail, open) {
        if (!$detail.length) {
            return;
        }
        $detail.toggleClass('d-none', !open);
        if (open) {
            $detail.css('display', '');
        }
    }

    function expandDetailRow($tr, open) {
        if (open === undefined) {
            open = true;
        }
        var cid = $tr.data('control-id');
        var $btn = panel($tr).find('.mitigation-ce-expand[data-control-id="' + cid + '"]');
        var $detail = detailRow($tr);
        setDetailRowExpanded($detail, open);
        $btn.attr('aria-expanded', open ? 'true' : 'false');
        $btn.find('i').toggleClass('fa-chevron-right', !open).toggleClass('fa-chevron-down', open);
    }

    function ensureHighJustificationField($detail, controlId) {
        var $wrap = $detail.find('.mitigation-ce-high-just-wrap');
        if ($wrap.length) {
            return $wrap;
        }
        var label = CE_LANG.highCeJustification || 'Justification required for CE > 70% without evidence';
        var html = '<div class="mt-2 mitigation-ce-high-just-wrap">' +
            '<label class="form-label small">' + label + '</label>' +
            '<textarea class="form-control form-control-sm mitigation-ce-high-justification" rows="2" data-control-id="' + controlId + '"></textarea></div>';
        $detail.find('.mitigation-ce-expand-breakdown').first().after(html);
        return $detail.find('.mitigation-ce-high-just-wrap');
    }

    function syncHighCeJustificationUi($tr, ceL, ceI) {
        var needs = ceNeedsHighJustification(ceL, ceI);
        var $detail = detailRow($tr);
        if (!$detail.length) {
            return;
        }
        var $wrap = ensureHighJustificationField($detail, $tr.data('control-id'));
        $wrap.toggleClass('d-none', !needs);
    }

    function collectGovernanceFields($detail) {
        var reasonId = parseInt($detail.find('.mitigation-ce-change-reason').val(), 10) || 0;
        var evidenceUrl = ($detail.find('.mitigation-ce-change-evidence').val() || '').trim();
        var basisL = ($detail.find('.mitigation-ce-basis-likelihood').val() || '').trim();
        var basisI = ($detail.find('.mitigation-ce-basis-impact').val() || '').trim();
        return {
            reason_id: reasonId,
            evidence_url: evidenceUrl,
            basis_likelihood: basisL,
            basis_impact: basisI
        };
    }

    function syncGovernanceEvidenceUi($detail) {
        var $select = $detail.find('.mitigation-ce-change-reason');
        if (!$select.length) {
            return;
        }
        var $opt = $select.find('option:selected');
        var requires = $opt.data('requires-evidence') === 1 || $opt.data('requires-evidence') === '1';
        var requiresBasis = $opt.data('requires-basis') === 1 || $opt.data('requires-basis') === '1' || $opt.val() === '';
        var $hint = $detail.find('.mitigation-ce-evidence-hint');
        var $label = $detail.find('.mitigation-ce-evidence-label');
        $hint.toggleClass('d-none', !requires);
        $label.toggleClass('fw-semibold', requires);
        $detail.find('.mitigation-ce-change-evidence').toggleClass('is-invalid', false);
        $detail.find('.ce-change-basis-fields').toggleClass('d-none', !requiresBasis);
    }

    function ceChangeUsesModal() {
        return ensureCeChangeModalMount().length > 0
            && Array.isArray(window.CE_CHANGE_REASONS)
            && window.CE_CHANGE_REASONS.length > 0;
    }

    /** Keep a single #ceChangeModal on document.body (hydration must not nest modals in panels). */
    function ensureCeChangeModalMount() {
        var $modals = $('body').find('#ceChangeModal');
        if ($modals.length === 0) {
            $modals = $('#ceChangeModal');
        }
        if ($modals.length > 1) {
            $modals.slice(0, -1).remove();
            $modals = $('#ceChangeModal');
        }
        var $modal = $modals.first();
        if ($modal.length && !$modal.parent().is('body')) {
            $modal.appendTo(document.body);
        }
        return $modal;
    }

    function markRowCeCommitted($tr) {
        var inputs = rowInputs($tr);
        $tr.attr('data-ce-committed-l', inputs.l.val());
        $tr.attr('data-ce-committed-i', inputs.i.val());
    }

    function rowCeDirty($tr) {
        var inputs = rowInputs($tr);
        var cl = $tr.attr('data-ce-committed-l');
        var ci = $tr.attr('data-ce-committed-i');
        if (cl === undefined || ci === undefined) {
            return false;
        }
        var curL = parseFloat(inputs.l.val());
        var curI = parseFloat(inputs.i.val());
        if (isNaN(curL)) {
            curL = 0;
        }
        if (isNaN(curI)) {
            curI = 0;
        }
        return Math.abs(curL - parseFloat(cl)) > 0.04 || Math.abs(curI - parseFloat(ci)) > 0.04;
    }

    var ceChangePending = null;
    var ceChangeModalSaved = false;

    function syncCeChangeModalLevelFromPercent(dim) {
        var $modal = $('#ceChangeModal');
        if (!$modal.length) {
            return;
        }
        if (dim === 'impact') {
            var pctI = parseFloat($modal.find('#ce-change-modal-i').val()) || 0;
            $modal.find('#ce-change-modal-level-i').val(ceLevelFromPercent(pctI / 100.0));
            return;
        }
        var pctL = parseFloat($modal.find('#ce-change-modal-l').val()) || 0;
        $modal.find('#ce-change-modal-level-l').val(ceLevelFromPercent(pctL / 100.0));
    }

    function syncCeChangeModalPercentFromLevel(dim) {
        var $modal = $('#ceChangeModal');
        if (!$modal.length) {
            return;
        }
        var $level;
        var $input;
        var $auth;
        if (dim === 'impact') {
            $level = $modal.find('#ce-change-modal-level-i');
            $input = $modal.find('#ce-change-modal-i');
            $auth = $modal.find('#ce-change-modal-authority-i');
        } else {
            $level = $modal.find('#ce-change-modal-level-l');
            $input = $modal.find('#ce-change-modal-l');
            $auth = $modal.find('#ce-change-modal-authority-l');
        }
        var level = parseInt($level.val(), 10);
        var mid = ceMidpointPercent(level);
        if (mid === null) {
            return;
        }
        $input.val((mid * 100).toFixed(1));
        $auth.val('level');
    }

    function initCeChangeModalCeFields($tr) {
        var $modal = $('#ceChangeModal');
        if (!$modal.length) {
            return;
        }
        var inputs = rowInputs($tr);
        $modal.find('#ce-change-modal-l').val(inputs.l.val());
        $modal.find('#ce-change-modal-i').val(inputs.i.val());
        $modal.find('#ce-change-modal-authority-l').val($tr.find('.mitigation-ce-authority-l').val() || 'percent');
        $modal.find('#ce-change-modal-authority-i').val($tr.find('.mitigation-ce-authority-i').val() || 'percent');
        syncCeChangeModalLevelFromPercent('likelihood');
        syncCeChangeModalLevelFromPercent('impact');
        if ($tr.find('.mitigation-ce-authority-l').val() === 'level') {
            var rowLvlL = $tr.find('.mitigation-ce-level-l').val();
            if (rowLvlL) {
                $modal.find('#ce-change-modal-level-l').val(rowLvlL);
            }
        }
        if ($tr.find('.mitigation-ce-authority-i').val() === 'level') {
            var rowLvlI = $tr.find('.mitigation-ce-level-i').val();
            if (rowLvlI) {
                $modal.find('#ce-change-modal-level-i').val(rowLvlI);
            }
        }
    }

    function syncCeChangeModalReasonUi() {
        var $modal = $('#ceChangeModal');
        if (!$modal.length) {
            return;
        }
        var $opt = $modal.find('#ce-change-modal-reason option:selected');
        var requiresEv = $opt.data('requires-evidence') === 1 || $opt.data('requires-evidence') === '1';
        var requiresBasis = $opt.data('requires-basis') === 1 || $opt.data('requires-basis') === '1' || $opt.val() === '';
        $modal.find('.ce-change-modal-evidence-hint').toggleClass('d-none', !requiresEv);
        $modal.find('label[for="ce-change-modal-evidence"]').toggleClass('fw-semibold', requiresEv);
        $modal.find('.ce-change-modal-basis-section').toggleClass('d-none', !requiresBasis);
        $modal.find('.ce-change-modal-basis-req').toggleClass('d-none', !requiresBasis);
        $modal.find('#ce-change-modal-reason, #ce-change-modal-evidence, #ce-change-modal-basis-l, #ce-change-modal-basis-i')
            .removeClass('is-invalid');
    }

    function revertCeChangePending() {
        if (!ceChangePending) {
            return;
        }
        ceChangePending.inputs.l.val(ceChangePending.revertL);
        ceChangePending.inputs.i.val(ceChangePending.revertI);
        previewEffective(ceChangePending.inputs.l);
    }

    function openCeChangeModal($tr, $panel) {
        var $modal = ensureCeChangeModalMount();
        if (!$modal.length) {
            saveCe($tr.find('.mitigation-ce-input-l').first());
            return;
        }
        var inputs = rowInputs($tr);
        var controlLabel = ($tr.data('name') || '').toString().trim();
        if (!controlLabel) {
            controlLabel = '#' + ($tr.data('control-id') || '');
        }
        ceChangePending = {
            $tr: $tr,
            $panel: $panel,
            inputs: inputs,
            revertL: $tr.attr('data-ce-committed-l'),
            revertI: $tr.attr('data-ce-committed-i')
        };
        ceChangeModalSaved = false;
        $modal.find('.ce-change-modal-control-label').text(controlLabel);
        initCeChangeModalCeFields($tr);
        var $detail = detailRow($tr);
        var gov = collectGovernanceFields($detail);
        $modal.find('#ce-change-modal-reason').val(gov.reason_id ? String(gov.reason_id) : '');
        $modal.find('#ce-change-modal-evidence').val(gov.evidence_url || '');
        $modal.find('#ce-change-modal-basis-l').val(gov.basis_likelihood || '');
        $modal.find('#ce-change-modal-basis-i').val(gov.basis_impact || '');
        syncCeChangeModalReasonUi();
        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance($modal[0]).show();
        } else {
            $modal.modal('show');
        }
    }

    function buildCeSavePayloadFromModal($tr, $panel) {
        var $modal = $('#ceChangeModal');
        var payload = buildCeSavePayload($tr, $panel);
        payload.ce_l_percent = Math.max(0, Math.min(100, parseFloat($modal.find('#ce-change-modal-l').val()) || 0));
        payload.ce_i_percent = Math.max(0, Math.min(100, parseFloat($modal.find('#ce-change-modal-i').val()) || 0));
        payload.ce_level_l = parseInt($modal.find('#ce-change-modal-level-l').val(), 10) || null;
        payload.ce_level_i = parseInt($modal.find('#ce-change-modal-level-i').val(), 10) || null;
        payload.authority_l = $modal.find('#ce-change-modal-authority-l').val() || 'percent';
        payload.authority_i = $modal.find('#ce-change-modal-authority-i').val() || 'percent';
        payload.reason_id = parseInt($modal.find('#ce-change-modal-reason').val(), 10) || null;
        payload.evidence_url = ($modal.find('#ce-change-modal-evidence').val() || '').trim();
        payload.basis_likelihood = ($modal.find('#ce-change-modal-basis-l').val() || '').trim();
        payload.basis_impact = ($modal.find('#ce-change-modal-basis-i').val() || '').trim();
        return payload;
    }

    function validateCeChangeModal() {
        var $modal = $('#ceChangeModal');
        var reasonId = parseInt($modal.find('#ce-change-modal-reason').val(), 10) || 0;
        if (!reasonId) {
            $modal.find('#ce-change-modal-reason').addClass('is-invalid').focus();
            return false;
        }
        var $opt = $modal.find('#ce-change-modal-reason option:selected');
        var requiresEv = $opt.data('requires-evidence') === 1 || $opt.data('requires-evidence') === '1';
        var requiresBasis = $opt.data('requires-basis') === 1 || $opt.data('requires-basis') === '1';
        var evidence = ($modal.find('#ce-change-modal-evidence').val() || '').trim();
        var basisL = ($modal.find('#ce-change-modal-basis-l').val() || '').trim();
        var basisI = ($modal.find('#ce-change-modal-basis-i').val() || '').trim();
        if (requiresEv && evidence === '') {
            $modal.find('#ce-change-modal-evidence').addClass('is-invalid').focus();
            return false;
        }
        if (requiresBasis && (basisL === '' || basisI === '')) {
            if (basisL === '') {
                $modal.find('#ce-change-modal-basis-l').addClass('is-invalid').focus();
            } else {
                $modal.find('#ce-change-modal-basis-i').addClass('is-invalid').focus();
            }
            return false;
        }
        return true;
    }

    function initCeCommittedRows($root) {
        ($root || $(document)).find('tr.mitigation-ce-data-row').each(function () {
            var $tr = $(this);
            if ($tr.attr('data-ce-committed-l') === undefined || $tr.attr('data-ce-committed-i') === undefined) {
                markRowCeCommitted($tr);
            }
        });
    }

    function collectJustifications($detail) {
        var highJust = ($detail.find('.mitigation-ce-high-justification').val() || '').trim();
        var justL = ($detail.find('.mitigation-ce-de-justification-l').val() || '').trim();
        var justI = ($detail.find('.mitigation-ce-de-justification-i').val() || '').trim();
        if (!justL && highJust) {
            justL = highJust;
        }
        if (!justI && highJust) {
            justI = highJust;
        }
        if (!justI && justL) {
            justI = justL;
        }
        if (!justL && justI) {
            justL = justI;
        }
        return { l: justL, i: justI };
    }

    function mitigationUsesDe() {
        return window.MITIGATION_CE_USES_DE === true || window.MITIGATION_CE_USES_DE === 'true';
    }

    /**
     * Phase 2C SEMANTIC LOCK: Control Effectiveness (CE) IS the stored
     * effectiveness value. Design Effectiveness (DE) is informational metadata
     * and is NEVER combined into CE. The former complementary formula
     * (CE = 1 − (1 − DE)(1 − OCE)) has been removed. Second arg is the CE input.
     * Inputs are percentages 0–100; returns percentage 0–100.
     */
    function computeCE(dePct, cePct) {
        return Math.max(0, Math.min(100, parseFloat(cePct) || 0));
    }

    function computeEffectivePct(dePct, cePct) {
        return computeCE(dePct, cePct);
    }

    function inconsistencyWarnings(deL, deI, oceL, oceI) {
        var msgs = [];
        var de = Math.max(parseFloat(deL) || 0, parseFloat(deI) || 0) / 100.0;
        var oL = (parseFloat(oceL) || 0) / 100.0;
        var oI = (parseFloat(oceI) || 0) / 100.0;
        if ((de > 0.8 && oL < 0.3) || (de > 0.8 && oI < 0.3)) {
            msgs.push((window.MITIGATION_CE_LANG && window.MITIGATION_CE_LANG.deStrongOceWeak)
                || 'Design strong but operation weak');
        }
        if ((de < 0.3 && oL > 0.7) || (de < 0.3 && oI > 0.7)) {
            msgs.push((window.MITIGATION_CE_LANG && window.MITIGATION_CE_LANG.deWeakOceStrong)
                || 'Operation high but design weak (unstable control)');
        }
        return msgs;
    }

    function effBandClass(pct) {
        if (pct <= 30) {
            return 'mitigation-ce-eff-band-low';
        }
        if (pct <= 70) {
            return 'mitigation-ce-eff-band-medium';
        }
        return 'mitigation-ce-eff-band-high';
    }

    function buildEffTooltip(deL, deI, ceL, ceI, effL, effI) {
        var header = (window.MITIGATION_CE_LANG && window.MITIGATION_CE_LANG.computedExplain)
            || "Control Effectiveness (CE) directly reduces risk.\nDesign Strength (DE) is informational only and does not change CE.";
        var lineL = 'CE(L) = ' + effL + '%   (DE(L) ' + deL + '% — informational)';
        var lineI = 'CE(I) = ' + effI + '%   (DE(I) ' + deI + '% — informational)';
        return header + '\n' + lineL + '\n' + lineI;
    }

    function combinedCeLabel(ceL, ceI, deZero) {
        if (deZero) {
            return ceReferenceLabel(ceL, ceI);
        }
        return 'L ' + ceL + '% · I ' + ceI + '%';
    }

    function effectiveCellHtml(deZero) {
        if (!deZero) {
            return null;
        }
        var tip = deZeroTooltip().replace(/'/g, '&#39;');
        return '<span class="small text-danger mitigation-ce-no-effect-label" title="' + tip + '">' +
            deZeroAssessmentLabel() + '</span>';
    }

    function syncEffectiveDisplay($tr, effL, effI) {
        var $elL = $tr.find('.mitigation-ce-effective-l');
        var $elI = $tr.find('.mitigation-ce-effective-i');
        $elL.html('<span class="' + effBandClass(parseFloat(effL)) + '">' + effL + '%</span>');
        $elI.html('<span class="' + effBandClass(parseFloat(effI)) + '">' + effI + '%</span>');
    }

    function isRiskFlowCard($scope) {
        return $scope.find('.risk-flow-card').length > 0;
    }

    function formatFraction(val) {
        var v = parseFloat(val);
        if (isNaN(v)) {
            return '0.00';
        }
        if (v > 1.0001) {
            v = v / 100.0;
        }
        return Math.max(0, Math.min(1, v)).toFixed(2);
    }

    function derivedScalarFraction(ceL, ceI) {
        var l = Math.max(0, Math.min(1, parseFloat(ceL) || 0));
        var i = Math.max(0, Math.min(1, parseFloat(ceI) || 0));
        return 1 - ((1 - l) * (1 - i));
    }

    function deltaScoreClass(delta) {
        if (delta === 0) {
            return 'risk-flow-delta--flat';
        }
        return delta < 0 ? 'risk-flow-delta--down' : 'risk-flow-delta--up';
    }

    function updateRiskFlowDelta($scope, summary) {
        var delta;
        if (summary && summary.delta_score !== undefined && summary.delta_score !== null) {
            delta = parseInt(summary.delta_score, 10) || 0;
        } else if (summary && summary.delta_r !== undefined && summary.delta_r !== null) {
            // Backend ΔR is before−after (positive = reduced); UI badge uses after−before
            delta = -Math.round(Number(summary.delta_r) || 0);
        } else if (summary && summary.current_risk !== undefined && summary.target_risk !== undefined) {
            delta = Math.round(Number(summary.target_risk) || 0) - Math.round(Number(summary.current_risk) || 0);
        } else {
            var inh = parseInt($scope.find('.risk-flow-from-score-value, .risk-flow-inh-score-value').first().text(), 10) || 0;
            var cur = parseInt($scope.find('.risk-flow-to-score-value, .risk-flow-cur-score-value').first().text(), 10) || 0;
            delta = cur - inh;
        }
        var sign = delta > 0 ? '+' : '';
        var $delta = $scope.find('.risk-flow-delta');
        $delta.removeClass('risk-flow-delta--flat risk-flow-delta--down risk-flow-delta--up');
        $delta.addClass(deltaScoreClass(delta));
        $scope.find('.risk-flow-delta-score').text(sign + String(delta));
    }

    function rebuildRiskFlowTopControls($panel) {
        var $scope = summaryScope($panel);
        if (!isRiskFlowCard($scope)) {
            return;
        }
        var $wrap = $scope.find('.risk-flow-top-controls');
        var $list = $scope.find('.risk-flow-top-controls-list');
        if (!$list.length) {
            $scope.find('.risk-flow-editor-count, .mitigation-ce-val-count').text(
                $panel.find('tr.mitigation-ce-data-row').length
            );
            return;
        }
        var items = [];
        $panel.find('tr.mitigation-ce-data-row').each(function () {
            var $tr = $(this);
            if ($tr.attr('data-de-zero') === '1') {
                return;
            }
            var name = ($tr.data('name') || '').toString();
            var effL = (parseFloat($tr.data('eff-l')) || 0) / 100.0;
            var effI = (parseFloat($tr.data('eff-i')) || 0) / 100.0;
            items.push({
                cid: $tr.data('control-id'),
                name: name,
                eff: derivedScalarFraction(effL, effI)
            });
        });
        items.sort(function (a, b) {
            return b.eff - a.eff;
        });
        items = items.slice(0, 3);
        var html = '';
        items.forEach(function (item) {
            var safeName = $('<div>').text(item.name).html();
            html += '<li class="risk-flow-top-control-item d-flex justify-content-between align-items-start gap-2 py-1" data-control-id="' + item.cid + '">' +
                '<span class="risk-flow-top-control-name" title="' + safeName + '">' + safeName + '</span>' +
                '<span class="risk-flow-top-control-eff flex-shrink-0 ' + effBandClass(item.eff * 100) + '">' +
                formatFraction(item.eff) + '</span></li>';
        });
        if (html) {
            $list.html(html);
            $wrap.removeClass('d-none');
        } else {
            $list.empty();
            $wrap.addClass('d-none');
        }
        $scope.find('.risk-flow-editor-count, .mitigation-ce-val-count').text(
            $panel.find('tr.mitigation-ce-data-row').length
        );
    }

    function updateSummary($panel, summary) {
        if (!summary) {
            return;
        }
        var $scope = summaryScope($panel);
        var riskFlow = isRiskFlowCard($scope);
        if (summary.total_mitigation_percent !== undefined) {
            if (riskFlow) {
                $scope.find('.mitigation-ce-val-total-mit, .risk-flow-agg-mit, .risk-flow-detail-mit')
                    .text(formatFraction(summary.total_mitigation_percent));
            } else {
                $scope.find('.mitigation-ce-val-total-mit').text((summary.total_mitigation_percent * 100).toFixed(1) + '%');
            }
        }
        if (summary.total_mitigation_l !== undefined) {
            if (riskFlow) {
                $scope.find('.mitigation-ce-val-total-mit-l').text(formatFraction(summary.total_mitigation_l));
            } else {
                $scope.find('.mitigation-ce-val-total-mit-l').text((summary.total_mitigation_l * 100).toFixed(1) + '%');
            }
        }
        if (summary.total_mitigation_i !== undefined) {
            if (riskFlow) {
                $scope.find('.mitigation-ce-val-total-mit-i').text(formatFraction(summary.total_mitigation_i));
            } else {
                $scope.find('.mitigation-ce-val-total-mit-i').text((summary.total_mitigation_i * 100).toFixed(1) + '%');
            }
        }
        if (summary.total_mitigation_l !== undefined && summary.total_mitigation_i !== undefined) {
            var derivedFrac = derivedScalarFraction(summary.total_mitigation_l, summary.total_mitigation_i);
            if (riskFlow) {
                $scope.find('.mitigation-ce-val-derived-scalar, .risk-flow-agg-ce, .risk-flow-detail-derived')
                    .text(formatFraction(derivedFrac));
            } else {
                $scope.find('.mitigation-ce-val-derived-scalar').text((derivedFrac * 100).toFixed(1) + '%');
            }
        }
        if (riskFlow) {
            var $manualTargetCard = $scope.find('.risk-flow-card[data-manual-target-li="1"]');
            var $manualCurrentCard = $scope.find('.risk-flow-card[data-manual-current-li="1"]');
            var skipManualTargetLi = $manualTargetCard.length && $manualTargetCard.attr('data-ce-phase') === 'planned';
            var skipManualCurrentLi = $manualCurrentCard.length && $manualCurrentCard.attr('data-ce-phase') === 'current';
            var skipManualLiTo = skipManualTargetLi || skipManualCurrentLi;
            if (summary.risk_level !== undefined && !skipManualLiTo) {
                $scope.find('.risk-flow-cur-level, .risk-flow-tgt-level, .risk-flow-to-level')
                    .text(String(summary.risk_level));
            }
            if (summary.color_score && !skipManualLiTo) {
                $scope.find('.risk-flow-score-pill--to, .risk-flow-score-pill--cur, .risk-flow-score-pill--tgt')
                    .css('background-color', summary.color_score);
            }
            if (summary.likelihood !== undefined && !skipManualLiTo) {
                $scope.find('.risk-flow-l-to').html(
                    ceLiaIndicatorHtml(summary.likelihood, 'likelihood', summary.l_display)
                );
            }
            if (summary.impact !== undefined && !skipManualLiTo) {
                $scope.find('.risk-flow-i-to').html(
                    ceLiaIndicatorHtml(summary.impact, 'impact', summary.i_display)
                );
            }
            if (!skipManualLiTo) {
                var curScore = summary.current_risk !== undefined
                    ? Math.round(Number(summary.current_risk) || 0)
                    : Math.round(Number(summary.residual_score) || 0);
                var tgtScore = summary.target_risk !== undefined
                    ? Math.round(Number(summary.target_risk) || 0)
                    : Math.round(Number(summary.residual_score) || 0);
                $scope.find('.risk-flow-cur-score-value').text(String(curScore));
                $scope.find('.risk-flow-to-score-value, .risk-flow-tgt-score-value').text(String(tgtScore));
                $scope.find('.mitigation-ce-val-residual').text(String(tgtScore));
            }
            updateRiskFlowDelta($scope, summary);
        } else {
            $scope.find('.mitigation-ce-val-residual, .risk-flow-cur-score-value, .risk-flow-to-score-value').text(
                String(Math.round(Number(summary.residual_score) || 0))
            );
        }
        function updateTargetLiaRow(rowClass, label, value, color, valueHtml) {
            var $row = $scope.find('.' + rowClass);
            if (!$row.length) {
                return;
            }
            $row.find('.ce-target-lia-label').text(label + ':');
            if (valueHtml) {
                $row.find('.ce-target-lia-value').html(valueHtml);
            } else {
                $row.find('.ce-target-lia-value').text(value);
            }
            if (color) {
                $row.find('.ce-target-lia-swatch').first().css('background-color', color);
            }
        }
        if (summary.likelihood !== undefined) {
            updateTargetLiaRow(
                'mitigation-ce-val-l',
                window._lang_likelihood || 'Likelihood',
                summary.l_display || String(summary.likelihood),
                summary.color_l,
                ceLiaIndicatorHtml(summary.likelihood, 'likelihood', summary.l_display)
            );
        }
        if (summary.impact !== undefined) {
            updateTargetLiaRow(
                'mitigation-ce-val-i',
                window._lang_impact || 'Impact',
                summary.i_display || String(summary.impact),
                summary.color_i,
                ceLiaIndicatorHtml(summary.impact, 'impact', summary.i_display)
            );
        }
        if (summary.residual_score !== undefined) {
            updateTargetLiaRow(
                'mitigation-ce-val-score',
                window._lang_risk_score || 'Risk Score',
                String(Math.round(Number(summary.residual_score) || 0)),
                summary.color_score,
                ceScoreIndicatorHtml(
                    summary.residual_score,
                    summary.likelihood,
                    summary.impact
                )
            );
        }
        if (summary.risk_level !== undefined && summary.likelihood !== undefined && summary.impact !== undefined) {
            updateTargetLiaRow(
                'mitigation-ce-val-level',
                window._lang_risk_level || 'Risk Level',
                String(summary.risk_level),
                summary.color_level || summary.color_score,
                ceRiskLevelIndicatorHtml(
                    summary.risk_level,
                    summary.likelihood,
                    summary.impact,
                    summary.residual_score
                )
            );
        }
        $scope.find('.mitigation-ce-val-count, .risk-flow-editor-count').text(summary.control_count);
    }

    function fmtPctFraction(fraction) {
        return (Number(fraction) * 100).toFixed(1) + '%';
    }

    function n(v, fallback) {
        var x = Number(v);
        return Number.isFinite(x) ? x : (fallback === undefined ? 0 : fallback);
    }
    function round2(v) {
        return (Math.round(n(v, 0) * 100) / 100).toFixed(2);
    }
    function mapExplainData(payload) {
        var trace = (payload && payload.score_explain) ? payload.score_explain : payload;
        trace = trace && typeof trace === 'object' ? trace : {};
        var inh = trace.inherent || {};
        var cur = trace.current || {};
        var tgt = trace.target || {};

        function mapLeg(leg, label) {
            leg = leg || {};
            var impact = (leg.impact && typeof leg.impact === 'object') ? leg.impact : null;
            var score_trace = (leg.score_trace && typeof leg.score_trace === 'object') ? leg.score_trace : null;
            return {
                L: n(leg.L_snapped || leg.L || 0, 0),
                I: n(leg.I_snapped || leg.I || 0, 0),
                score: n(leg.score || 0, 0),
                impact: impact ? {
                    inherent: n(impact.inherent, null),
                    after_ce: n(impact.after_ce, null),
                    after_de: n(impact.after_de, null)
                } : null,
                score_trace: score_trace ? {
                    pre_de: n(score_trace.pre_de, null),
                    final: n(score_trace.final, null)
                } : null,
                _label: label
            };
        }

        return {
            inherent: {
                L: n(inh.L0 || 0, 0),
                I: n(inh.I0 || 0, 0),
                score: n(inh.score || 0, 0)
            },
            current: mapLeg(cur, 'current'),
            target: mapLeg(tgt, 'target'),
            meta: {
                from_cache: !!(payload && payload.policy && payload.policy.from_cache),
                engine_version: trace.engine_version || trace.engine || 'v2'
            }
        };
    }

    function renderRiskScoreSummary(data, which) {
        var cur = data.current || {};
        var tgt = data.target || {};
        var currentScore = n(cur.score, 0);
        var targetScore = n(tgt.score, 0);
        var delta = targetScore - currentScore;
        var badge = data.meta && data.meta.from_cache ? '<span class="badge bg-light text-dark border ms-2">Cached result</span>' : '';
        return ''
            + '<div class="d-flex align-items-center justify-content-between mb-2">'
            +   '<div class="fw-semibold">V2 score explain' + badge + '</div>'
            +   '<div class="btn-group btn-group-sm" role="group" aria-label="Leg toggle">'
            +     '<button type="button" class="btn btn-outline-primary v2-explain-toggle" data-leg="current">Current</button>'
            +     '<button type="button" class="btn btn-outline-primary v2-explain-toggle" data-leg="target">Target</button>'
            +   '</div>'
            + '</div>'
            + '<div class="row g-2 mb-2">'
            +   '<div class="col-6"><div class="border rounded p-2 text-center">'
            +     '<div class="small text-muted">Current score</div><div class="h5 mb-0">' + String(Math.round(currentScore)) + '</div>'
            +   '</div></div>'
            +   '<div class="col-6"><div class="border rounded p-2 text-center">'
            +     '<div class="small text-muted">Target score</div><div class="h5 mb-0">' + String(Math.round(targetScore)) + '</div>'
            +     '<div class="small text-muted">Δ ' + (delta >= 0 ? '+' : '') + String(Math.round(delta)) + '</div>'
            +   '</div></div>'
            + '</div>';
    }

    function renderLikelihoodImpactBlock(leg) {
        return ''
            + '<div class="border rounded p-2 mb-2">'
            +   '<div class="fw-semibold mb-1">Likelihood / Impact</div>'
            +   '<div class="d-flex gap-3">'
            +     '<div><span class="text-muted small">L</span> <span class="fw-semibold">' + String(leg.L || 0) + '</span></div>'
            +     '<div><span class="text-muted small">I</span> <span class="fw-semibold">' + String(leg.I || 0) + '</span></div>'
            +     '<div class="ms-auto"><span class="text-muted small">Score</span> <span class="fw-semibold">' + String(Math.round(n(leg.score, 0))) + '</span></div>'
            +   '</div>'
            + '</div>';
    }

    function renderImpactReductionFlow(leg) {
        if (!leg || !leg.impact) {
            return '';
        }
        var i0 = leg.impact.inherent;
        var i1 = leg.impact.after_ce;
        var i2 = leg.impact.after_de;
        if (i0 === null || i1 === null || i2 === null) {
            return '';
        }
        return ''
            + '<div class="border rounded p-2 mb-2">'
            +   '<div class="fw-semibold mb-1">Impact reduction flow</div>'
            +   '<div class="small text-muted mb-2">Impact reduced by controls (CE) → Impact reduced by direct exposure (DE)</div>'
            +   '<div class="d-flex align-items-center gap-2 flex-wrap">'
            +     '<span class="badge bg-danger">Inherent</span><span class="font-monospace">' + round2(i0) + '</span>'
            +     '<span class="text-muted">→</span>'
            +     '<span class="badge bg-warning text-dark">After CE</span><span class="font-monospace">' + round2(i1) + '</span>'
            +     '<span class="text-muted">→</span>'
            +     '<span class="badge bg-success">After DE</span><span class="font-monospace">' + round2(i2) + '</span>'
            +   '</div>'
            + '</div>';
    }

    function renderScoreBreakdown(leg) {
        if (!leg || !leg.score_trace) {
            return '';
        }
        var pre = leg.score_trace.pre_de;
        var fin = leg.score_trace.final;
        if (pre === null || fin === null) {
            return '';
        }
        return ''
            + '<div class="border rounded p-2 mb-2">'
            +   '<div class="fw-semibold mb-1">Score breakdown</div>'
            +   '<div class="d-flex align-items-center gap-3">'
            +     '<div><span class="text-muted small">Score before DE</span><div class="fw-semibold">' + String(Math.round(pre)) + '</div></div>'
            +     '<div><span class="text-muted small">Score after DE</span><div class="fw-semibold">' + String(Math.round(fin)) + '</div></div>'
            +   '</div>'
            + '</div>';
    }

    function renderExplainBody(data, which) {
        var leg = which === 'target' ? data.target : data.current;
        if (!leg) {
            return '<div class="text-muted">No data.</div>';
        }
        var html = '';
        html += renderLikelihoodImpactBlock(leg);
        html += renderImpactReductionFlow(leg);
        html += renderScoreBreakdown(leg);
        if (html === '') {
            html = '<div class="border rounded p-2"><div class="fw-semibold">Final score</div><div>' + String(Math.round(n(leg.score, 0))) + '</div></div>';
        }
        return html;
    }

    function renderV2ScoreExplainTrace($container, payload) {
        var data = mapExplainData(payload);
        var which = 'current';
        var rootId = 'v2-explain-' + String(Date.now()) + '-' + String(Math.floor(Math.random() * 100000));
        var html = ''
            + '<div class="v2-score-explain-ui" id="' + rootId + '">'
            +   renderRiskScoreSummary(data, which)
            +   '<div class="v2-explain-body"></div>'
            +   '<div class="small text-muted mt-2">CE = Control Effectiveness · DE = Direct Exposure</div>'
            + '</div>';
        $container.html(html);

        var $root = $container.find('#' + rootId);
        function setLeg(next) {
            which = next === 'target' ? 'target' : 'current';
            $root.find('.v2-explain-toggle').removeClass('active');
            $root.find('.v2-explain-toggle[data-leg="' + which + '"]').addClass('active');
            $root.find('.v2-explain-body').html(renderExplainBody(data, which));
        }
        $root.on('click', '.v2-explain-toggle', function () {
            setLeg($(this).data('leg'));
        });
        setLeg('current');
    }

    function hasV2SimulationPayload(riskScores) {
        if (!riskScores || typeof riskScores !== 'object') {
            return false;
        }
        if (riskScores.score_explain) {
            return true;
        }
        var cur = riskScores.current;
        var tgt = riskScores.target;
        return !!(cur && tgt && (cur.score != null || cur.L != null) && (tgt.score != null || tgt.L != null));
    }

    function stripTargetV2SimulationFromExplainBodies($root) {
        $root.find('#target_risk .risk-flow-explain-body, #target_risk .ce-explain-panel .card-body')
            .not('.ce-v2-simulation-analysis-mount')
            .each(function () {
                var $body = $(this);
                $body.find(
                    '.v2-score-explain-ui, .v2-score-explain-trace-host, .v2-score-explain-trace, .v2-score-explain-sep, ' +
                    '.v2-scenario-compare-host, .v2-sensitivity-host, .v2-optimizer-host'
                ).remove();
                $body.children('hr.my-2').remove();
            });
    }

    function mountTargetV2SimulationAnalysis($root, riskScores) {
        if (!hasV2SimulationPayload(riskScores)) {
            return;
        }

        stripTargetV2SimulationFromExplainBodies($root);

        var riskId = parseInt(riskScores.risk_id || riskScores.display_risk_id || riskScores.display_id || 0, 10) || 0;
        if (riskId <= 0) {
            return;
        }

        window.__v2ScenarioBasePayloadByRiskId = window.__v2ScenarioBasePayloadByRiskId || {};
        if (!window.__v2ScenarioBasePayloadByRiskId[riskId]) {
            try { Object.freeze(riskScores); } catch (e) {}
            window.__v2ScenarioBasePayloadByRiskId[riskId] = riskScores;
        }
        var basePayload = window.__v2ScenarioBasePayloadByRiskId[riskId];

        function doMount() {
            var mounted = false;
            $root.find('#target_risk .ce-v2-simulation-analysis-body').each(function () {
                var $mount = $(this);

                if (window.V2ScenarioCompare && typeof window.V2ScenarioCompare.mount === 'function') {
                    var $scenarioHost = $mount.children('.v2-scenario-compare-host').first();
                    if ($scenarioHost.length) {
                        window.V2ScenarioCompare.mount($scenarioHost, basePayload, riskId, { trace_level: 'full' });
                        mounted = true;
                    }
                }

                if (window.V2Sensitivity && typeof window.V2Sensitivity.mount === 'function') {
                    var $sensHost = $mount.children('.v2-sensitivity-host').first();
                    if ($sensHost.length) {
                        window.V2Sensitivity.mount($sensHost, basePayload, riskId, {});
                        mounted = true;
                    }
                }

                if (window.V2Optimizer && typeof window.V2Optimizer.mount === 'function') {
                    var $optHost = $mount.children('.v2-optimizer-host').first();
                    if ($optHost.length) {
                        window.V2Optimizer.mount($optHost, basePayload, riskId, {});
                        mounted = true;
                    }
                }
            });
            return mounted;
        }

        if (!doMount()) {
            var attempts = 0;
            var timer = window.setInterval(function () {
                attempts += 1;
                if (doMount() || attempts >= 30) {
                    window.clearInterval(timer);
                }
            }, 150);
        }
    }

    function initTargetV2SimulationFromDom($scope) {
        var $root = ($scope && $scope.length) ? $scope : $('.risk-details').first();
        if (!$root.length) {
            return;
        }
        var $json = $root.find('#target_risk .ce-v2-simulation-analysis-body .v2-risk-scores-payload').first();
        if (!$json.length) {
            $json = $root.find('#target_risk .v2-risk-scores-payload').first();
        }
        if (!$json.length) {
            return;
        }
        try {
            var raw = String($json.text() || '').trim();
            if (!raw) {
                return;
            }
            if (raw.indexOf('&quot;') !== -1 || raw.indexOf('&#') !== -1) {
                var ta = document.createElement('textarea');
                ta.innerHTML = raw;
                raw = String(ta.value || raw);
            }
            mountTargetV2SimulationAnalysis($root, JSON.parse(raw));
        } catch (e) {}
    }

    function afterSaveRiskScores($scope, riskScores, summary) {
        if (summary) {
            updateSummary($scope.find('.mitigation-ce-unified-panel').first(), summary);
        }
        // Accept both shapes:
        // - API responses: { ok: true, current_risk, target_risk, inherent_risk, score_explain, ... }
        // - Cached V2 payload (SSOT): { engine:'v2', current:{score...}, target:{score...}, inherent:{score...}, score_explain:{...}, ... }
        if (!riskScores) {
            return;
        }

        var hasV2Explain = hasV2SimulationPayload(riskScores);
        if (!riskScores.ok && !hasV2Explain) {
            return;
        }

        // Normalize scalar fields if missing (cached payload path).
        if (riskScores.current_risk === undefined && riskScores.current && riskScores.current.score != null) {
            riskScores.current_risk = riskScores.current.score;
        }
        if (riskScores.target_risk === undefined && riskScores.target && riskScores.target.score != null) {
            riskScores.target_risk = riskScores.target.score;
        }
        if (riskScores.inherent_risk === undefined && riskScores.inherent && riskScores.inherent.score != null) {
            riskScores.inherent_risk = riskScores.inherent.score;
        }

        var current = Math.round(Number(riskScores.current_risk) || 0);
        var target = Math.round(Number(riskScores.target_risk) || 0);
        var inherent = Math.round(Number(riskScores.inherent_risk) || 0);
        $scope.find('[data-ce-field="current_risk"], .risk-header-current-score').text(String(current));
        $scope.find('[data-ce-field="target_risk"], .risk-header-target-score').text(String(target));
        $scope.find('[data-ce-field="inherent_risk"]').text(String(inherent));
        if (riskScores.ce_current_l !== undefined) {
            $scope.find('[data-ce-field="ce_current_l"]').text((Number(riskScores.ce_current_l) * 100).toFixed(1) + '%');
        }
        if (riskScores.ce_current_i !== undefined) {
            $scope.find('[data-ce-field="ce_current_i"]').text((Number(riskScores.ce_current_i) * 100).toFixed(1) + '%');
        }
        if (riskScores.ce_target_l !== undefined) {
            $scope.find('[data-ce-field="ce_target_l"], .ce-layer-tot-l').text((Number(riskScores.ce_target_l) * 100).toFixed(1) + '%');
        }
        if (riskScores.ce_target_i !== undefined) {
            $scope.find('[data-ce-field="ce_target_i"], .ce-layer-tot-i').text((Number(riskScores.ce_target_i) * 100).toFixed(1) + '%');
        }
        if (riskScores.target_risk !== undefined) {
            $scope.find('[data-ce-field="target_risk"], .risk-header-target-score').text(
                String(Math.round(Number(riskScores.target_risk) || 0))
            );
        }
        if (hasV2SimulationPayload(riskScores)) {
            // summaryScope() may be only the CE panel + summary cards; tab panes live under .risk-details.
            var $root = $scope.closest('.risk-details');
            if (!$root.length) {
                $root = $('.risk-details').first();
            }
            if (!$root.length) {
                $root = $scope;
            }

            // Current Risk (Mitigation): Risk Assessment Summary + Decision Support only.
            $root.find('#mitigation .risk-flow-explain-body, #mitigation .ce-explain-panel .card-body').each(function () {
                var $body = $(this);
                $body.find(
                    '.v2-score-explain-ui, .v2-score-explain-trace-host, .v2-score-explain-trace, .v2-score-explain-sep, ' +
                    '.v2-scenario-compare-host, .v2-sensitivity-host, .v2-optimizer-host'
                ).remove();
                $body.children('hr.my-2').remove();
            });

            // Target Risk: V2 simulation mounts only in dedicated analysis panel.
            mountTargetV2SimulationAnalysis($root, riskScores);
        }
    }

    function applyLifecycleSnapshot($scope, lifecycle) {
        if (!lifecycle || !lifecycle.enabled) {
            return;
        }
        if (lifecycle.current_risk !== undefined) {
            $scope.find('[data-ce-field="current_risk"], .risk-header-current-score')
                .text(String(Math.round(Number(lifecycle.current_risk) || 0)));
        }
        if (lifecycle.target_risk !== undefined) {
            $scope.find('[data-ce-field="target_risk"], .risk-header-target-score')
                .text(String(Math.round(Number(lifecycle.target_risk) || 0)));
        }
        if (lifecycle.control_ids && lifecycle.control_ids.target) {
            $scope.find('.ce-lifecycle-target-count').text(String(lifecycle.control_ids.target.length));
        }
    }

    window.applyLifecycleSnapshot = applyLifecycleSnapshot;

    window.afterSaveRiskScores = afterSaveRiskScores;

    /**
     * After an inline CE save (current or planned) refresh the risk score displays
     * that are not re-rendered by updateSummary():
     *  - the top overview (Inherent / Current / Target boxes), and
     *  - the Target Risk pane summary (risk flow card) so the target risk value
     *    inherits current-control changes without requiring a full page reload.
     */
    function refreshRiskOverviewAfterCeChange($panel, resData) {
        if (!resData || typeof resData !== 'object') {
            return;
        }

        // 1) Top score overview boxes.
        if (resData.score_wrapper_html !== undefined && resData.score_wrapper_html) {
            var $wrapper = $('.score--wrapper').first();
            if ($wrapper.length) {
                $wrapper.html(resData.score_wrapper_html);
            }
        }

        // 2) Target Risk pane summary (risk flow card + planning table).
        var $details = $panel && $panel.length ? $panel.closest('.risk-details') : $();
        if (!$details.length) {
            $details = $('.risk-details').first();
        }
        if (!$details.length) {
            return;
        }
        var $pane = $details.find('#target_risk');
        if (!$pane.length) {
            return;
        }
        // Never wipe an active target-risk edit form.
        if (typeof window.targetRiskPaneIsEditMode === 'function' && window.targetRiskPaneIsEditMode($pane)) {
            return;
        }
        var $summaryTop = $pane.find('.target-ce-summary-top').first();
        if (!$summaryTop.length) {
            return; // Pane not loaded yet — it will render fresh when first opened.
        }
        var riskId = parseInt($panel && $panel.data ? ($panel.data('risk-id') || 0) : 0, 10);
        if (!riskId) {
            riskId = parseInt($details.find('#risk-view-display-id').val(), 10) || 0;
        }
        if (!riskId) {
            return;
        }
        var url = (typeof BASE_URL !== 'undefined' ? BASE_URL : '')
            + '/api/management/risk/ce/hydrate-panel?risk_id=' + encodeURIComponent(riskId)
            + '&section=summary&tab=target_risk&mode=view&status=planned';
        $.getJSON(url).done(function (res) {
            if (!res || !res.data || !res.data.html) {
                return;
            }
            var $fresh = $('<div>').html(res.data.html);
            var $freshSummary = $fresh.find('.target-ce-summary-top').first();
            if ($freshSummary.length) {
                $summaryTop.replaceWith($freshSummary);
            }
        });
    }

    window.refreshRiskOverviewAfterCeChange = refreshRiskOverviewAfterCeChange;

    // Export V2 explain sub-renderers for reuse (Scenario Comparison UI is a pure renderer).
    if (!window.V2ExplainRenderer) {
        window.V2ExplainRenderer = {
            mapExplainData: mapExplainData,
            renderRiskScoreSummary: renderRiskScoreSummary,
            renderLikelihoodImpactBlock: renderLikelihoodImpactBlock,
            renderImpactReductionFlow: renderImpactReductionFlow,
            renderScoreBreakdown: renderScoreBreakdown,
            renderExplainBody: renderExplainBody,
            renderV2ScoreExplainTrace: renderV2ScoreExplainTrace
        };
    }

    function updateExpandBreakdown($tr, row) {
        var cid = $tr.data('control-id');
        var $panel = panel($tr);
        var $detail = $panel.find('tr.mitigation-ce-detail-row[data-detail-for="' + cid + '"]');
        if (!$detail.length) {
            return;
        }
        if (row.de_l !== undefined) {
            $detail.find('.mitigation-ce-detail-de-l').text(row.de_l + '%');
        }
        if (row.de_i !== undefined) {
            $detail.find('.mitigation-ce-detail-de-i').text(row.de_i + '%');
        }
        $detail.find('.mitigation-ce-detail-ce-l').text(row.ce_l + '%');
        $detail.find('.mitigation-ce-detail-ce-i').text(row.ce_i + '%');
        $detail.find('.mitigation-ce-detail-eff-l')
            .attr('class', 'fw-semibold mitigation-ce-detail-eff-l ' + effBandClass(parseFloat(row.effective_l)))
            .text(row.effective_l + '%');
        $detail.find('.mitigation-ce-detail-eff-i')
            .attr('class', 'fw-semibold mitigation-ce-detail-eff-i ' + effBandClass(parseFloat(row.effective_i)))
            .text(row.effective_i + '%');
        var scalar = derivedScalarFromLi(row.effective_l, row.effective_i).toFixed(1);
        $detail.find('.mitigation-ce-detail-scalar').text(scalar + '%');
        var explain = $detail.find('.mitigation-ce-contribution-explain');
        if (explain.length && row.de_l !== undefined) {
            explain.text(buildEffTooltip(row.de_l, row.de_i, row.ce_l, row.ce_i, row.effective_l, row.effective_i));
        }
        var $bars = $detail.find('.mitigation-ce-mini-bars');
        if ($bars.length) {
            var bar = function (pct) {
                var n = Math.max(0, Math.min(10, Math.round((parseFloat(pct) || 0) / 10)));
                return '█'.repeat(n) + '░'.repeat(10 - n);
            };
            var deBar = Math.max(parseFloat(row.de_l) || 0, parseFloat(row.de_i) || 0);
            var ceBar = Math.max(parseFloat(row.effective_l) || 0, parseFloat(row.effective_i) || 0);
            // Phase 2C: CE (scoring) shown directly; DE is informational only.
            $bars.text('CE  ' + bar(ceBar) + '\nDE  ' + bar(deBar) + '  (info)');
        }
    }

    var STATUS_BADGES = {
        ok: ['bg-success', 'Assessed'],
        de_zero: ['bg-danger', 'No Effect'],
        exceeds: ['bg-warning text-dark', 'CE > DE'],
        gap: ['bg-info text-dark', 'Large gap'],
        stale: ['bg-secondary', 'Stale (>12 mo)'],
        justification: ['bg-danger', 'Evidence required'],
        unassessed: ['bg-secondary', 'Unassessed']
    };

    function statusBadgeHtml(key) {
        var labels = CE_LANG.status || {};
        var m = STATUS_BADGES[key] || STATUS_BADGES.ok;
        var label = labels[key] || m[1];
        return '<span class="badge ' + m[0] + '">' + label + '</span>';
    }

    function syncDeZeroRowUi($tr, deZero) {
        $tr.attr('data-de-zero', deZero ? '1' : '0');
        $tr.removeClass('ce-de-exceeds ce-de-large-gap ce-de-zero');
        if (deZero) {
            $tr.addClass('ce-de-zero');
        }
        var $ceCell = $tr.find('.mitigation-ce-ce-cell');
        var $info = $ceCell.find('.mitigation-ce-de-zero-info');
        if (deZero) {
            $ceCell.addClass('mitigation-ce-ce-informational');
            if (!$info.length) {
                $ceCell.prepend(
                    '<div class="small text-muted mb-1 mitigation-ce-de-zero-info">' +
                    (CE_LANG.deZeroCeInformational || 'CE shown for reference only — not counted as effectiveness') +
                    '</div>'
                );
            }
        } else {
            $ceCell.removeClass('mitigation-ce-ce-informational');
            $info.remove();
        }
        var $msg = $tr.find('.mitigation-ce-de-zero-msg');
        if (deZero) {
            if (!$msg.length) {
                $tr.find('td').eq(1).append(
                    '<div class="small text-danger mitigation-ce-de-zero-msg">' + deZeroMessage() + '</div>'
                );
            }
        } else {
            $msg.remove();
        }
    }

    function updateRow($tr, row) {
        if (!row) {
            return;
        }
        var deL = row.de_l != null ? row.de_l : row.de;
        var deI = row.de_i != null ? row.de_i : row.de;
        var tooltip = buildEffTooltip(deL, deI, row.ce_l, row.ce_i, row.effective_l, row.effective_i);

        $tr.attr({
            'data-de-l': deL,
            'data-de-i': deI,
            'data-ce-l': row.ce_l,
            'data-ce-i': row.ce_i,
            'data-eff-l': row.effective_l,
            'data-eff-i': row.effective_i
        });
        $tr.find('.mitigation-ce-de-l').filter(function () {
            return $(this).find('input').length === 0;
        }).text(deL + '%');
        $tr.find('.mitigation-ce-de-i').filter(function () {
            return $(this).find('input').length === 0;
        }).text(deI + '%');
        $tr.find('.mitigation-ce-de-input-l').val(deL);
        $tr.find('.mitigation-ce-de-input-i').val(deI);
        if (row.ce_level_l) {
            $tr.find('.mitigation-ce-level-l').val(row.ce_level_l);
        }
        if (row.ce_level_i) {
            $tr.find('.mitigation-ce-level-i').val(row.ce_level_i);
        }
        $tr.find('.mitigation-ce-ce-edit-l, .mitigation-ce-ce-edit-i, .mitigation-ce-effective-l, .mitigation-ce-effective-i').attr('title', tooltip);
        syncEffectiveDisplay($tr, row.effective_l, row.effective_i);
        $tr.removeClass('ce-de-exceeds ce-de-large-gap ce-de-zero');
        if (row.exceeds_de) {
            $tr.addClass('ce-de-exceeds');
        } else if (row.large_gap) {
            $tr.addClass('ce-de-large-gap');
        }
        if (row.status_key) {
            $tr.find('.mitigation-ce-status').html(statusBadgeHtml(row.status_key));
        }
        $tr.find('.mitigation-ce-input-l').data('de-l', deL);
        $tr.find('.mitigation-ce-input-i').data('de-i', deI);
        $tr.find('.mitigation-ce-input-l').val(row.ce_l);
        $tr.find('.mitigation-ce-input-i').val(row.ce_i);
        updateExpandBreakdown($tr, row);
        rebuildRiskFlowTopControls(panel($tr));
    }

    function controlIdFromRow($tr) {
        return parseInt($tr.data('control-id'), 10);
    }

    function rowInputs($tr) {
        return {
            l: $tr.find('.mitigation-ce-input-l'),
            i: $tr.find('.mitigation-ce-input-i')
        };
    }

    function enhancementScopeForRow($tr) {
        var cid = $tr.data('control-id');
        var $detail = detailRow($tr);
        var $global = $detail.find('input.ce-enhancement-scope-radio[value=global][data-control-id="' + cid + '"]:checked');
        return $global.length ? 'global' : 'local';
    }

    var ceEnhPendingSave = null;

    function buildCeSavePayload($tr, $panel) {
        var riskId = parseInt($panel.data('risk-id'), 10);
        var controlId = parseInt($tr.data('control-id'), 10);
        var ceStatus = $panel.data('ce-status') || $panel.data('ceStatus') || 'current';
        var tabContext = $panel.data('tab-context') || $panel.data('tabContext') || '';
        var inputs = rowInputs($tr);
        var ceL = Math.max(0, Math.min(100, parseFloat(inputs.l.val()) || 0));
        var ceI = Math.max(0, Math.min(100, parseFloat(inputs.i.val()) || 0));
        var deL = parseFloat($tr.find('.mitigation-ce-de-input-l').val());
        var deI = parseFloat($tr.find('.mitigation-ce-de-input-i').val());
        if (isNaN(deL)) {
            deL = parseFloat($tr.attr('data-de-l'));
        }
        if (isNaN(deI)) {
            deI = parseFloat($tr.attr('data-de-i'));
        }
        if (isNaN(deL)) {
            deL = 0;
        }
        if (isNaN(deI)) {
            deI = 0;
        }
        deL = Math.max(0, Math.min(100, deL));
        deI = Math.max(0, Math.min(100, deI));
        var $detail = detailRow($tr);
        var just = collectJustifications($detail);
        var gov = collectGovernanceFields($detail);
        return {
            id: riskId,
            control_id: controlId,
            // Phase 2C: Control Effectiveness (CE) — the canonical scoring value,
            // stored as effectiveness_likelihood/impact (ce_*_percent = CE).
            ce_l_percent: ceL,
            ce_i_percent: ceI,
            // Design Strength (DE) — informational metadata on framework_controls;
            // never combined into CE and never affects scoring.
            de_l_percent: deL,
            de_i_percent: deI,
            design_effectiveness: Math.max(deL, deI),
            ce_level_l: parseInt($tr.find('.mitigation-ce-level-l').val(), 10) || null,
            ce_level_i: parseInt($tr.find('.mitigation-ce-level-i').val(), 10) || null,
            authority_l: $tr.find('.mitigation-ce-authority-l').val() || 'percent',
            authority_i: $tr.find('.mitigation-ce-authority-i').val() || 'percent',
            basis_l: $detail.find('.mitigation-ce-basis-l').val() || '',
            basis_i: $detail.find('.mitigation-ce-basis-i').val() || '',
            justification_l: just.l,
            justification_i: just.i,
            reason_id: gov.reason_id || null,
            evidence_url: gov.evidence_url || '',
            basis_likelihood: gov.basis_likelihood || '',
            basis_impact: gov.basis_impact || '',
            ce_status: ceStatus,
            tab_context: tabContext,
            enhancement_scope: enhancementScopeForRow($tr)
        };
    }

    function renderGlobalImpactHtml(preview) {
        if (!preview) {
            return '';
        }
        return '<div><strong>' + (preview.control_name || '') + '</strong></div>'
            + '<div class="mt-1">' + (preview.affected_risk_count || 0) + ' risk(s) affected</div>'
            + '<div class="mt-1">CE L: ' + (preview.old_ce_l || 0) + '% → ' + (preview.new_ce_l || 0) + '%</div>'
            + '<div>CE I: ' + (preview.old_ce_i || 0) + '% → ' + (preview.new_ce_i || 0) + '%</div>';
    }

    function openGlobalEnhancementModal($tr, $panel, payload, onConfirm) {
        ceEnhPendingSave = { $tr: $tr, $panel: $panel, payload: payload, onConfirm: onConfirm };
        var $modal = $('#ceEnhancementGlobalModal');
        if (!$modal.length) {
            onConfirm(payload);
            return;
        }
        $modal.find('.ce-enh-modal-impact').html('<span class="text-muted">Loading…</span>');
        $.ajax({
            type: 'POST',
            url: BASE_URL + '/api/management/risk/ce/preview-control-enhancement',
            data: {
                id: payload.id,
                control_id: payload.control_id,
                ce_l_percent: payload.ce_l_percent,
                ce_i_percent: payload.ce_i_percent
            },
            dataType: 'json'
        }).done(function (res) {
            var preview = res.data && res.data.preview ? res.data.preview : null;
            $modal.find('.ce-enh-modal-impact').html(renderGlobalImpactHtml(preview));
        }).fail(function () {
            $modal.find('.ce-enh-modal-impact').html('<span class="text-danger">Could not load impact preview.</span>');
        });
        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance($modal[0]).show();
        } else {
            $modal.modal('show');
        }
    }

    $(document).on('click', '.ce-enh-modal-confirm', function () {
        if (!ceEnhPendingSave || typeof ceEnhPendingSave.onConfirm !== 'function') {
            return;
        }
        var pending = ceEnhPendingSave;
        ceEnhPendingSave = null;
        var $modal = $('#ceEnhancementGlobalModal');
        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance($modal[0]).hide();
        } else {
            $modal.modal('hide');
        }
        pending.onConfirm(pending.payload);
    });

    function postCeSave($tr, $panel, payload, inputs) {
        inputs.l.addClass('saving');
        inputs.i.addClass('saving');
        $.ajax({
            type: 'POST',
            url: BASE_URL + '/api/management/risk/ce/save-control',
            data: payload,
            dataType: 'json'
        }).done(function (res) {
            if (res.data && res.data.pending_approval) {
                if (res.status_message && typeof showAlertsFromArray === 'function') {
                    showAlertsFromArray(res.status_message);
                } else if (res.data.message && typeof showAlertsFromArray === 'function') {
                    showAlertsFromArray([{ type: 'good', text: res.data.message }]);
                }
                rebuildRiskFlowTopControls($panel);
                return;
            }
            if (res.data && res.data.summary) {
                var $scope = summaryScope($panel);
                if (typeof window.afterSaveRiskScores === 'function') {
                    window.afterSaveRiskScores($scope, res.data.risk_scores || null, res.data.summary);
                } else {
                    updateSummary($panel, res.data.summary);
                }
                if (typeof window.applyLifecycleSnapshot === 'function' && res.data.lifecycle) {
                    window.applyLifecycleSnapshot($scope, res.data.lifecycle);
                }
            }
            refreshRiskOverviewAfterCeChange($panel, res.data || {});
            markRowCeCommitted($tr);
            if (res.data && res.data.row) {
                updateRow($tr, res.data.row);
            } else {
                rebuildRiskFlowTopControls($panel);
            }
            if (res.data && res.data.warnings && res.data.warnings.length && typeof showAlertsFromArray === 'function') {
                showAlertsFromArray(res.data.warnings.map(function (w) {
                    return { type: 'warning', text: w };
                }));
            }
            if (res.status_message && typeof showAlertsFromArray === 'function') {
                showAlertsFromArray(res.status_message);
            }
        }).fail(function (xhr) {
            if (!retryCSRF(xhr, this)) {
                var errData = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;
                var ceJustErrors = {
                    justification_required: 1,
                    ce_justification_too_short: 1,
                    ce_sudden_increase: 1,
                    change_control_blocked: 1,
                    ce_locked_under_review: 1,
                    ce_finalized_lock: 1,
                    ce_locked_approved: 1,
                    lifecycle_locked: 1,
                    ce_reason_required: 1,
                    ce_evidence_required: 1,
                    ce_basis_required: 1
                };
                if (errData && (errData.error === 'target_ce_proposal_required' || errData.requires_proposal)) {
                    openTargetCeProposalModal($tr, $panel);
                } else if (errData && (ceJustErrors[errData.error] || errData.change_control_code)) {
                    if (ceChangeUsesModal() && ['ce_reason_required', 'ce_evidence_required', 'ce_basis_required'].indexOf(errData.error) !== -1) {
                        openCeChangeModal($tr, $panel);
                    } else {
                        expandDetailRow($tr, true);
                        var $detail = detailRow($tr);
                        var $just = $detail.find('.mitigation-ce-high-justification');
                        $just.addClass('is-invalid');
                        syncHighCeJustificationUi($tr,
                            parseFloat($tr.find('.mitigation-ce-input-l').val()) || 0,
                            parseFloat($tr.find('.mitigation-ce-input-i').val()) || 0
                        );
                        if (errData.error === 'ce_reason_required') {
                            $detail.find('.mitigation-ce-change-reason').addClass('is-invalid').focus();
                        } else if (errData.error === 'ce_evidence_required') {
                            $detail.find('.mitigation-ce-change-evidence').addClass('is-invalid').focus();
                        } else if (errData.error === 'ce_basis_required') {
                            $detail.find('.mitigation-ce-basis-likelihood, .mitigation-ce-basis-impact').addClass('is-invalid');
                            $detail.find('.mitigation-ce-basis-likelihood').focus();
                        } else {
                            $just.focus();
                        }
                    }
                } else if (errData && errData.message && typeof showAlertsFromArray === 'function') {
                    showAlertsFromArray([{ type: 'bad', text: errData.message }]);
                } else if (xhr.responseJSON && xhr.responseJSON.status_message && typeof showAlertsFromArray === 'function') {
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        }).always(function () {
            inputs.l.removeClass('saving');
            inputs.i.removeClass('saving');
        });
    }

    function panelAllowsCeEdit($panel) {
        if (panelControlsLocked($panel)) {
            return false;
        }
        if ($panel.attr('data-mode') !== 'edit') {
            return false;
        }
        if (!panelUserCanEdit($panel)) {
            return false;
        }
        var readonly = panelFlag($panel, 'controlsReadonly', 'data-controls-readonly');
        if (readonly === 1 || readonly === '1') {
            return false;
        }
        var canEditCe = panelFlag($panel, 'canEditCe', 'data-can-edit-ce');
        if (canEditCe === 0 || canEditCe === '0') {
            return false;
        }
        return true;
    }

    function isTargetCeProposalWorkflow($panel) {
        $panel = $panel && $panel.length ? $panel : $();
        if (!$panel.length) {
            return false;
        }
        if (panelCeStatus($panel) !== 'planned' || panelTabContext($panel) !== 'target_risk') {
            return false;
        }
        if (window.CE_TARGET_CE_PROPOSAL_ENABLED === true) {
            return true;
        }
        var workflowFlag = $panel.data('target-ce-proposal-workflow');
        if (workflowFlag === undefined || workflowFlag === null || workflowFlag === '') {
            workflowFlag = $panel.attr('data-target-ce-proposal-workflow');
        }
        return String(workflowFlag) === '1';
    }

    function shouldRouteTargetCeProposal($panel, $tr) {
        if (!$tr || !$tr.length) {
            return false;
        }
        if (($tr.data('control-source') || $tr.attr('data-control-source') || '') === 'current') {
            return false;
        }
        return isTargetCeProposalWorkflow($panel) && rowCeDirty($tr);
    }

    function proposalIdFromElement($el) {
        var raw = $el.attr('data-proposal-id');
        if (raw === undefined || raw === null || raw === '') {
            raw = $el.data('proposalId');
        }
        return parseInt(raw, 10) || 0;
    }

    function ensureTargetCeProposalModal() {
        var $modal = $('body').find('#ceTargetCeProposalModal');
        if ($modal.length && !$modal.parent().is('body')) {
            $modal.appendTo(document.body);
        }
        return $modal;
    }

    var targetCeProposalPending = null;
    var targetCeProposalSubmitSucceeded = false;

    function openTargetCeProposalModal($tr, $panel) {
        var $modal = ensureTargetCeProposalModal();
        if (!$modal.length) {
            if (typeof showAlertFromMessage === 'function') {
                showAlertFromMessage('Target CE proposal dialog is not available. Reload the page and try again.', false);
            }
            return;
        }
        var inputs = rowInputs($tr);
        var committedL = $tr.attr('data-ce-committed-l');
        var committedI = $tr.attr('data-ce-committed-i');
        var newL = parseFloat(inputs.l.val());
        var newI = parseFloat(inputs.i.val());
        if (isNaN(newL)) {
            newL = 0;
        }
        if (isNaN(newI)) {
            newI = 0;
        }
        var lChanged = committedL !== undefined && Math.abs(newL - parseFloat(committedL)) > 0.04;
        var iChanged = committedI !== undefined && Math.abs(newI - parseFloat(committedI)) > 0.04;
        if (!lChanged && !iChanged) {
            return;
        }

        targetCeProposalPending = { $tr: $tr, $panel: $panel, inputs: inputs };
        var riskId = parseInt($panel.data('risk-id'), 10) || 0;
        var controlId = parseInt($tr.data('control-id'), 10) || 0;
        var controlLabel = ($tr.data('name') || $tr.find('.mitigation-ce-control-name').text() || ('#' + controlId)).toString().trim();

        $('#ce-target-proposal-risk-id').val(riskId);
        $('#ce-target-proposal-control-id').val(controlId);
        $('#ce-target-proposal-control-label').text(controlLabel);
        $('#ce-target-proposal-new-l').val(newL.toFixed(1)).prop('disabled', !lChanged);
        $('#ce-target-proposal-new-i').val(newI.toFixed(1)).prop('disabled', !iChanged);
        $('#ce-target-proposal-field-l-changed').val(lChanged ? '1' : '0');
        $('#ce-target-proposal-field-i-changed').val(iChanged ? '1' : '0');
        $('#ce-target-proposal-reason').val('').removeClass('is-invalid');
        $('#ce-target-proposal-evidence').val('');

        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance($modal[0]).show();
        } else {
            $modal.modal('show');
        }
    }

    function revertTargetCeProposalPending() {
        if (!targetCeProposalPending) {
            return;
        }
        var $tr = targetCeProposalPending.$tr;
        var inputs = targetCeProposalPending.inputs;
        var cl = $tr.attr('data-ce-committed-l');
        var ci = $tr.attr('data-ce-committed-i');
        if (cl !== undefined) {
            inputs.l.val(cl);
        }
        if (ci !== undefined) {
            inputs.i.val(ci);
        }
        previewEffective(inputs.l.length ? inputs.l : inputs.i);
    }

    function submitTargetCeProposalCreates(submitForApproval) {
        if (!targetCeProposalPending) {
            return;
        }
        var $tr = targetCeProposalPending.$tr;
        var $panel = targetCeProposalPending.$panel;
        var reason = ($('#ce-target-proposal-reason').val() || '').trim();
        if (!reason) {
            $('#ce-target-proposal-reason').addClass('is-invalid').focus();
            if (typeof showAlertFromMessage === 'function') {
                showAlertFromMessage('Reason is required.', false);
            }
            return;
        }
        var riskId = parseInt($('#ce-target-proposal-risk-id').val(), 10) || 0;
        var controlId = parseInt($('#ce-target-proposal-control-id').val(), 10) || 0;
        var evidence = ($('#ce-target-proposal-evidence').val() || '').trim();
        var creates = [];
        if ($('#ce-target-proposal-field-l-changed').val() === '1') {
            creates.push({
                field_name: 'ce_likelihood',
                new_value: Math.round(parseFloat($('#ce-target-proposal-new-l').val()) || 0)
            });
        }
        if ($('#ce-target-proposal-field-i-changed').val() === '1') {
            creates.push({
                field_name: 'ce_impact',
                new_value: Math.round(parseFloat($('#ce-target-proposal-new-i').val()) || 0)
            });
        }
        if (!creates.length) {
            return;
        }

        var $panel = targetCeProposalPending.$panel;
        var metaSave = (typeof window.saveTargetRiskMetaSilent === 'function')
            ? window.saveTargetRiskMetaSilent($panel)
            : $.Deferred().resolve();
        metaSave = metaSave.then(null, function () {
            return $.Deferred().resolve();
        });

        var chain = metaSave;
        var proposalIds = [];
        creates.forEach(function (item) {
            chain = chain.then(function () {
                return $.ajax({
                    type: 'POST',
                    url: BASE_URL + '/api/management/risk/ce/target-ce-proposals/create',
                    data: {
                        id: riskId,
                        control_id: controlId,
                        field_name: item.field_name,
                        new_value: item.new_value,
                        reason: reason,
                        evidence: evidence
                    },
                    dataType: 'json'
                }).then(function (res) {
                    if (res.data && res.data.proposal_id) {
                        proposalIds.push(res.data.proposal_id);
                    }
                });
            });
        });

        chain.then(function () {
            if (!submitForApproval || !proposalIds.length) {
                return $.Deferred().resolve();
            }
            var submitChain = $.Deferred().resolve();
            proposalIds.forEach(function (pid) {
                submitChain = submitChain.then(function () {
                    return $.ajax({
                        type: 'POST',
                        url: BASE_URL + '/api/management/risk/ce/target-ce-proposals/submit',
                        data: { proposal_id: pid },
                        dataType: 'json'
                    });
                });
            });
            return submitChain;
        }).then(function () {
            if (!window.CE_TARGET_CE_PROPOSAL_CAN_APPROVE || !proposalIds.length) {
                return $.Deferred().resolve({ applied: false });
            }
            var approveChain = $.Deferred().resolve();
            proposalIds.forEach(function (pid) {
                approveChain = approveChain.then(function () {
                    return $.ajax({
                        type: 'POST',
                        url: BASE_URL + '/api/management/risk/ce/target-ce-proposals/approve',
                        data: { proposal_id: pid },
                        dataType: 'json'
                    });
                });
            });
            return approveChain.then(function () {
                return { applied: true };
            });
        }).done(function (result) {
            var applied = result && result.applied === true;
            var $modal = $('#ceTargetCeProposalModal');
            if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance($modal[0]).hide();
            } else {
                $modal.modal('hide');
            }
            targetCeProposalSubmitSucceeded = true;
            if (applied) {
                markRowCeCommitted($tr);
            }
            targetCeProposalPending = null;
            if (typeof showAlertFromMessage === 'function') {
                showAlertFromMessage(
                    applied
                        ? 'Target CE change applied.'
                        : 'Target CE change proposal saved. Approve it to update the planned table.',
                    true
                );
            }
            location.reload();
        }).fail(function (xhr) {
            if (!retryCSRF(xhr, this)) {
                if (xhr.responseJSON && xhr.responseJSON.status_message && typeof showAlertsFromArray === 'function') {
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        });
    }

    function saveCe($input) {
        var $panel = panel($input);
        if (!panelAllowsCeEdit($panel)) {
            return;
        }
        var $tr = $input.closest('tr.mitigation-ce-data-row');
        if (shouldRouteTargetCeProposal($panel, $tr)) {
            openTargetCeProposalModal($tr, $panel);
            return;
        }
        var tabContext = $panel.data('tab-context') || $panel.data('tabContext') || '';
        if ($tr.data('control-source') === 'current' && tabContext === 'target_risk') {
            return;
        }
        var inputs = rowInputs($tr);
        var ceL = parseFloat(inputs.l.val());
        var ceI = parseFloat(inputs.i.val());
        if (isNaN(ceL) || isNaN(ceI)) {
            return;
        }
        var payload = buildCeSavePayload($tr, $panel);
        if (payload.enhancement_scope === 'global') {
            openGlobalEnhancementModal($tr, $panel, payload, function (p) {
                p.enhancement_scope = 'global';
                postCeSave($tr, $panel, p, inputs);
            });
            return;
        }
        payload.enhancement_scope = 'local';
        postCeSave($tr, $panel, payload, inputs);
    }

    function debouncedSave($input) {
        var $tr = $input.closest('tr.mitigation-ce-data-row');
        var id = $input.data('control-id');
        clearTimeout(saveTimers[id]);
        saveTimers[id] = setTimeout(function () {
            var $p = panel($input);
            if (shouldRouteTargetCeProposal($p, $tr)) {
                openTargetCeProposalModal($tr, $p);
            } else if (ceChangeUsesModal() && rowCeDirty($tr)) {
                openCeChangeModal($tr, $p);
            } else {
                saveCe($input);
            }
        }, 600);
    }

    function previewEffective($input) {
        var $tr = $input.closest('tr.mitigation-ce-data-row');
        var deL = parseFloat($tr.find('.mitigation-ce-de-input-l').val());
        var deI = parseFloat($tr.find('.mitigation-ce-de-input-i').val());
        if (isNaN(deL)) {
            deL = parseFloat($tr.attr('data-de-l'));
        }
        if (isNaN(deI)) {
            deI = parseFloat($tr.attr('data-de-i'));
        }
        if (isNaN(deL)) {
            deL = parseFloat($tr.find('.mitigation-ce-input-l').data('de-l')) || 0;
        }
        if (isNaN(deI)) {
            deI = parseFloat($tr.find('.mitigation-ce-input-i').data('de-i')) || 0;
        }
        deL = Math.max(0, Math.min(100, deL || 0));
        deI = Math.max(0, Math.min(100, deI || 0));
        var inputs = rowInputs($tr);
        var oceL = parseFloat(inputs.l.val());
        var oceI = parseFloat(inputs.i.val());
        if (isNaN(oceL)) {
            oceL = 0;
        }
        if (isNaN(oceI)) {
            oceI = 0;
        }
        oceL = Math.max(0, Math.min(100, oceL));
        oceI = Math.max(0, Math.min(100, oceI));
        // Do not rewrite the active input while typing — clamp on blur/save instead.
        // Phase 2C: effective CE = stored CE directly (DE does not modify it).
        var effL = computeEffectivePct(deL, oceL).toFixed(1);
        var effI = computeEffectivePct(deI, oceI).toFixed(1);
        var deLStr = deL.toFixed(1);
        var deIStr = deI.toFixed(1);
        var oceLStr = oceL.toFixed(1);
        var oceIStr = oceI.toFixed(1);
        var tooltip = buildEffTooltip(deLStr, deIStr, oceLStr, oceIStr, effL, effI);

        syncEffectiveDisplay($tr, effL, effI);
        $tr.find('.mitigation-ce-ce-edit-l, .mitigation-ce-ce-edit-i, .mitigation-ce-effective-l, .mitigation-ce-effective-i')
            .attr('title', tooltip);
        $tr.attr({
            'data-de-l': deLStr,
            'data-de-i': deIStr,
            'data-ce-l': oceLStr,
            'data-ce-i': oceIStr,
            'data-eff-l': effL,
            'data-eff-i': effI
        });
        $tr.find('.mitigation-ce-de-l').filter(function () {
            return $(this).find('input').length === 0;
        }).text(deLStr + '%');
        $tr.find('.mitigation-ce-de-i').filter(function () {
            return $(this).find('input').length === 0;
        }).text(deIStr + '%');

        var warns = inconsistencyWarnings(deL, deI, oceL, oceI);
        var $warn = $tr.find('.mitigation-ce-inconsistency-warn');
        if (!$warn.length) {
            $tr.find('td').eq(1).append(" <i class='fa fa-exclamation-triangle text-warning mitigation-ce-inconsistency-warn d-none'></i>");
            $warn = $tr.find('.mitigation-ce-inconsistency-warn');
        }
        if (warns.length) {
            $warn.removeClass('d-none').attr('title', warns.join('; '));
        } else {
            $warn.addClass('d-none').attr('title', '');
        }

        syncHighCeJustificationUi($tr, oceL, oceI);
        var lvlL = ceLevelFromPercent(oceL / 100.0);
        var lvlI = ceLevelFromPercent(oceI / 100.0);
        $tr.find('.mitigation-ce-level-l').val(lvlL);
        $tr.find('.mitigation-ce-level-i').val(lvlI);
        updateExpandBreakdown($tr, {
            de_l: deLStr,
            de_i: deIStr,
            ce_l: oceLStr,
            ce_i: oceIStr,
            effective_l: effL,
            effective_i: effI
        });
        if (typeof window.ceIncrementalUpdate === 'function') {
            window.ceIncrementalUpdate(panel($input));
        } else if (typeof window.ceOnCEChange === 'function') {
            window.ceOnCEChange(panel($input));
        }
    }

    $(document).on('ce:delta-summary', '.mitigation-ce-unified-panel', function (e, summary) {
        updateSummary($(this), summary);
        rebuildRiskFlowTopControls($(this));
    });

    function derivedScalarFromLi(ceL, ceI) {
        var l = Math.max(0, Math.min(100, parseFloat(ceL) || 0)) / 100;
        var i = Math.max(0, Math.min(100, parseFloat(ceI) || 0)) / 100;
        return (1 - ((1 - l) * (1 - i))) * 100;
    }

    function syncScalarFromLi($tr) {
        var ceL = $tr.find('.mitigation-ce-input-l').val();
        var ceI = $tr.find('.mitigation-ce-input-i').val();
        var scalar = derivedScalarFromLi(ceL, ceI).toFixed(1);
        $tr.next('.mitigation-ce-detail-row').find('.mitigation-ce-scalar-sync').val(scalar);
    }

    // Scalar CE sync disabled — CE is computed read-only from DE + OCE (Option 2).

    $(document).on('input', '.mitigation-ce-de-input', function () {
        var $de = $(this);
        var $panel = panel($de);
        if (!panelAllowsCeEdit($panel)) {
            return;
        }
        var pct = Math.max(0, Math.min(100, parseFloat($de.val()) || 0));
        $de.val(pct.toFixed(1));
        var $tr = $de.closest('tr.mitigation-ce-data-row');
        var $trigger = $tr.find('.mitigation-ce-input-l').length
            ? $tr.find('.mitigation-ce-input-l')
            : $tr.find('.mitigation-ce-input-i');
        if (!$trigger.length) {
            $trigger = $de;
        }
        previewEffective($trigger);
        debouncedSave($trigger);
    });

    $(document).on('input', '.mitigation-ce-input', function () {
        var $input = $(this);
        var $panel = panel($input);
        if (!panelAllowsCeEdit($panel)) {
            return;
        }
        var $tr = $input.closest('tr.mitigation-ce-data-row');
        if ($input.data('dimension') === 'impact') {
            $tr.find('.mitigation-ce-authority-i').val('percent');
        } else {
            $tr.find('.mitigation-ce-authority-l').val('percent');
        }
        syncScalarFromLi($tr);
        previewEffective($input);
        debouncedSave($input);
    });

    $(document).on('change', '.mitigation-ce-level-select', function () {
        var $sel = $(this);
        var $panel = panel($sel);
        if (!panelAllowsCeEdit($panel)) {
            return;
        }
        var level = parseInt($sel.val(), 10);
        var $tr = $sel.closest('tr.mitigation-ce-data-row');
        var mid = ceMidpointPercent(level);
        if (mid === null) { return; }
        var pct = (mid * 100).toFixed(1);
        if ($sel.data('dimension') === 'impact') {
            $tr.find('.mitigation-ce-input-i').val(pct);
            $tr.find('.mitigation-ce-authority-i').val('level');
            previewEffective($tr.find('.mitigation-ce-input-i'));
            debouncedSave($tr.find('.mitigation-ce-input-i'));
        } else {
            $tr.find('.mitigation-ce-input-l').val(pct);
            $tr.find('.mitigation-ce-authority-l').val('level');
            previewEffective($tr.find('.mitigation-ce-input-l'));
            debouncedSave($tr.find('.mitigation-ce-input-l'));
        }
    });

    $(document).on('input', '.mitigation-ce-high-justification', function () {
        var $ta = $(this);
        $ta.removeClass('is-invalid');
        var $tr = $ta.closest('tr.mitigation-ce-detail-row').prev('.mitigation-ce-data-row');
        if (!$tr.length) {
            return;
        }
        var $input = $tr.find('.mitigation-ce-input-i').length ? $tr.find('.mitigation-ce-input-i') : $tr.find('.mitigation-ce-input-l');
        if ($input.length) {
            debouncedSave($input.first());
        }
    });

    $(document).on('change', '.mitigation-ce-change-reason', function () {
        syncGovernanceEvidenceUi($(this).closest('tr.mitigation-ce-detail-row'));
    });

    $(document).on('change', '#ce-change-modal-reason', function () {
        syncCeChangeModalReasonUi();
    });

    $(document).on('input', '#ce-change-modal-l, #ce-change-modal-i', function () {
        var dim = $(this).data('dimension') || ($(this).attr('id') === 'ce-change-modal-i' ? 'impact' : 'likelihood');
        var $modal = $('#ceChangeModal');
        if (dim === 'impact') {
            $modal.find('#ce-change-modal-authority-i').val('percent');
        } else {
            $modal.find('#ce-change-modal-authority-l').val('percent');
        }
        syncCeChangeModalLevelFromPercent(dim);
    });

    $(document).on('change', '#ce-change-modal-level-l, #ce-change-modal-level-i', function () {
        syncCeChangeModalPercentFromLevel($(this).data('dimension'));
    });

    $(document).on('click', '#ce-change-modal-save', function () {
        if (!ceChangePending) {
            return;
        }
        if (!validateCeChangeModal()) {
            if (typeof showAlertFromMessage === 'function') {
                showAlertFromMessage(CE_LANG.ceChangeModalRequired || 'Please complete all required fields.', false);
            }
            return;
        }
        var pending = ceChangePending;
        var payload = buildCeSavePayloadFromModal(pending.$tr, pending.$panel);
        if (shouldRouteTargetCeProposal(pending.$panel, pending.$tr)) {
            ceChangeModalSaved = true;
            var $modal = $('#ceChangeModal');
            if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance($modal[0]).hide();
            } else {
                $modal.modal('hide');
            }
            openTargetCeProposalModal(pending.$tr, pending.$panel);
            return;
        }
        pending.inputs.l.val(payload.ce_l_percent);
        pending.inputs.i.val(payload.ce_i_percent);
        pending.$tr.find('.mitigation-ce-authority-l').val(payload.authority_l || 'percent');
        pending.$tr.find('.mitigation-ce-authority-i').val(payload.authority_i || 'percent');
        if (payload.ce_level_l) {
            pending.$tr.find('.mitigation-ce-level-l').val(payload.ce_level_l);
        }
        if (payload.ce_level_i) {
            pending.$tr.find('.mitigation-ce-level-i').val(payload.ce_level_i);
        }
        previewEffective(pending.inputs.l);
        if (payload.enhancement_scope === 'global') {
            openGlobalEnhancementModal(pending.$tr, pending.$panel, payload, function (p) {
                p.enhancement_scope = 'global';
                ceChangeModalSaved = true;
                var $modal = $('#ceChangeModal');
                if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                    bootstrap.Modal.getOrCreateInstance($modal[0]).hide();
                } else {
                    $modal.modal('hide');
                }
                postCeSave(pending.$tr, pending.$panel, p, pending.inputs);
            });
            return;
        }
        ceChangeModalSaved = true;
        var $modal = $('#ceChangeModal');
        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance($modal[0]).hide();
        } else {
            $modal.modal('hide');
        }
        postCeSave(pending.$tr, pending.$panel, payload, pending.inputs);
    });

    $(document).on('hidden.bs.modal', '#ceChangeModal', function () {
        if (!ceChangeModalSaved) {
            revertCeChangePending();
        }
        ceChangePending = null;
        ceChangeModalSaved = false;
    });

    $(document).on('change', '.mitigation-ce-basis-l, .mitigation-ce-basis-i', function () {
        var $tr = $(this).closest('tr.mitigation-ce-detail-row').prev('.mitigation-ce-data-row');
        var $input = $tr.find('.mitigation-ce-input-l').length ? $tr.find('.mitigation-ce-input-l') : $tr.find('.mitigation-ce-input-i');
        if ($input.length) {
            debouncedSave($input.first());
        }
    });

    $(document).on('change', '.mitigation-ce-show-eff', function () {
        var $panel = panel($(this));
        $panel.toggleClass('mitigation-ce-show-efficient', $(this).is(':checked'));
    });

    $(document).on('click', '.mitigation-ce-expand', function (e) {
        e.preventDefault();
        var $btn = $(this);
        var $detail = detailRowFromExpandBtn($btn);
        var wasOpen = $detail.length && !$detail.hasClass('d-none');
        setDetailRowExpanded($detail, !wasOpen);
        $btn.attr('aria-expanded', wasOpen ? 'false' : 'true');
        $btn.find('i').toggleClass('fa-chevron-right', wasOpen).toggleClass('fa-chevron-down', !wasOpen);
    });

    var sortState = { key: null, dir: 1 };

    function sortRows($table, key) {
        if (sortState.key === key) {
            sortState.dir *= -1;
        } else {
            sortState.key = key;
            sortState.dir = 1;
        }
        var $tbody = $table.find('tbody');
        var pairs = [];
        $tbody.find('tr.mitigation-ce-data-row').each(function () {
            var $tr = $(this);
            var cid = $tr.data('control-id');
            var $detail = $tbody.find('tr.mitigation-ce-detail-row[data-detail-for="' + cid + '"]');
            pairs.push({ main: $tr, detail: $detail });
        });
        pairs.sort(function (a, b) {
            var valA, valB;
            if (key === 'name') {
                valA = (a.main.data('name') || '').toString();
                valB = (b.main.data('name') || '').toString();
                return sortState.dir * valA.localeCompare(valB);
            }
            if (key === 'de_l' || key === 'de_i' || key === 'ce_l' || key === 'ce_i' || key === 'ce') {
                var dataKey = key === 'ce' ? 'ce-l' : key.replace('_', '-');
                valA = parseFloat(a.main.data(dataKey)) || 0;
                valB = parseFloat(b.main.data(dataKey)) || 0;
                return sortState.dir * (valA - valB);
            }
            if (key === 'eff_l') {
                valA = parseFloat(a.main.data('eff-l')) || 0;
                valB = parseFloat(b.main.data('eff-l')) || 0;
                return sortState.dir * (valA - valB);
            }
            if (key === 'eff_i') {
                valA = parseFloat(a.main.data('eff-i')) || 0;
                valB = parseFloat(b.main.data('eff-i')) || 0;
                return sortState.dir * (valA - valB);
            }
            var idx = mitigationUsesDe()
                ? { de_l: 2, de_i: 3, ce_l: 4, ce_i: 5, status: 8 }
                : { ce_l: 2, ce_i: 3, eff_l: 4, eff_i: 5, status: 6 };
            var col = idx[key] || 2;
            valA = a.main.find('td').eq(col).text().trim();
            valB = b.main.find('td').eq(col).text().trim();
            var na = parseFloat(valA) || 0;
            var nb = parseFloat(valB) || 0;
            if (na !== nb) {
                return sortState.dir * (na - nb);
            }
            return sortState.dir * valA.localeCompare(valB);
        });
        $.each(pairs, function (_, p) {
            $tbody.append(p.main);
            if (p.detail.length) {
                $tbody.append(p.detail);
            }
        });
        $table.find('th').removeClass('sorted-asc sorted-desc');
        $table.find('th[data-sort="' + key + '"]').addClass(sortState.dir > 0 ? 'sorted-asc' : 'sorted-desc');
    }

    $(document).on('click', '.mitigation-ce-unified-table th[data-sort]', function () {
        sortRows($(this).closest('table'), $(this).data('sort'));
    });

    $(document).on('input', '.mitigation-ce-filter', function () {
        var q = ($(this).val() || '').toLowerCase();
        var $panel = panel($(this));
        $panel.find('tr.mitigation-ce-data-row').each(function () {
            var name = ($(this).data('name') || '').toString();
            var show = q === '' || name.indexOf(q) !== -1;
            $(this).toggle(show);
            if (!show) {
                setDetailRowExpanded($(this).next('tr.mitigation-ce-detail-row'), false);
            }
        });
    });

    var syncControlsTimer = null;

    function collectSelectedIdsFromMultiselect($select) {
        var ids = [];
        if (!$select || !$select.length) {
            return ids;
        }
        var raw = $select.val();
        if (raw !== null && raw !== undefined && raw !== '') {
            (Array.isArray(raw) ? raw : [raw]).forEach(function (v) {
                var id = parseInt(v, 10);
                if (id > 0 && ids.indexOf(id) === -1) {
                    ids.push(id);
                }
            });
        }
        if (ids.length === 0) {
            $select.find('option:selected').each(function () {
                var id = parseInt($(this).val(), 10);
                if (id > 0 && ids.indexOf(id) === -1) {
                    ids.push(id);
                }
            });
        }
        return ids.sort(function (a, b) {
            return a - b;
        });
    }

    function collectMitigationControlIds($form) {
        return collectSelectedIdsFromMultiselect($form.find('select.mitigation_controls').first());
    }

    function currentBaselineControlIds($form) {
        var $wrap = $form.find('.ce-target-planning-panel-wrap');
        if (!$wrap.length) {
            return [];
        }
        var raw = ($wrap.data('current-control-ids') || '').toString();
        if (!raw) {
            return [];
        }
        return raw.split(',').map(function (x) {
            return parseInt(x, 10);
        }).filter(function (x) {
            return x > 0;
        });
    }

    function collectTargetControlIds($form) {
        var blocked = currentBaselineControlIds($form);
        return collectSelectedIdsFromMultiselect($form.find('select.target_controls').first()).filter(function (id) {
            return blocked.indexOf(id) === -1;
        });
    }

    function panelCeStatus($panel) {
        return ($panel.data('ce-status') || $panel.data('ceStatus') || 'current').toString();
    }

    function panelTabContext($panel) {
        return ($panel.data('tab-context') || $panel.data('tabContext') || '').toString();
    }

    function collectControlIdsForPanel($form, $panel) {
        if (panelCeStatus($panel) === 'planned') {
            return collectTargetControlIds($form);
        }
        return collectMitigationControlIds($form);
    }

    function panelFlag($panel, dataKey, attrName) {
        var v = $panel.data(dataKey);
        if (v === undefined || v === null || v === '') {
            v = $panel.attr(attrName);
        }
        return v;
    }

    function panelCanEdit($panel) {
        var v = panelFlag($panel, 'canEdit', 'data-can-edit');
        return v === 1 || v === '1' || v === true;
    }

    function panelControlsLocked($panel) {
        var readonly = panelFlag($panel, 'controlsReadonly', 'data-controls-readonly');
        if (readonly === 1 || readonly === '1') {
            return true;
        }
        var locked = panelFlag($panel, 'controlsApprovalLocked', 'data-controls-approval-locked');
        return locked === 1 || locked === '1';
    }

    function panelUserCanEdit($panel) {
        var v = panelFlag($panel, 'userCanEdit', 'data-user-can-edit');
        if (v === undefined || v === null || v === '') {
            return panelCanEdit($panel);
        }
        return v === 1 || v === '1' || v === true;
    }

    /** Guard controls sync — user permission + edit mode; can_edit gates CE inputs, not linking. */
    function panelAllowsControlSync($panel) {
        if (panelControlsLocked($panel)) {
            return false;
        }
        if ($panel.attr('data-mode') !== 'edit') {
            return false;
        }
        if (!panelUserCanEdit($panel)) {
            return false;
        }
        var readonly = panelFlag($panel, 'controlsReadonly', 'data-controls-readonly');
        return !(readonly === 1 || readonly === '1');
    }

    function ceSaveDebugEnabled() {
        try {
            return localStorage.getItem('ce_debug_save') === '1';
        } catch (e) {
            return false;
        }
    }

    function ceSaveDebug(label, payload) {
        if (!ceSaveDebugEnabled()) {
            return;
        }
        console.info('[CE save]', label, payload || '');
    }

    function syncBlockedReason($panel) {
        if (panelControlsLocked($panel)) {
            return 'controls_locked';
        }
        if ($panel.attr('data-mode') !== 'edit') {
            return 'not_edit_mode';
        }
        if (!panelUserCanEdit($panel)) {
            return 'user_cannot_edit';
        }
        var readonly = panelFlag($panel, 'controlsReadonly', 'data-controls-readonly');
        if (readonly === 1 || readonly === '1') {
            return 'controls_readonly';
        }
        return null;
    }

    function editablePanel($formEl) {
        var $panels = $formEl.find('.mitigation-ce-unified-panel');
        var $planning = $panels.filter('[data-unified-planning="1"]');
        if ($planning.length) {
            return $planning.first();
        }
        var $editable = $panels.filter('[data-can-edit="1"]');
        if ($editable.length) {
            return $editable.first();
        }
        var $modeEdit = $panels.filter('[data-mode="edit"]');
        if ($modeEdit.length) {
            return $modeEdit.first();
        }
        return $panels.filter('[data-controls-readonly!="1"]').first();
    }

    function hydrateMitigationControlSelect($form, controlIds) {
        if (!$form || !$form.length || !controlIds || !controlIds.length) {
            return;
        }
        var idSet = {};
        controlIds.forEach(function (id) {
            idSet[String(id)] = true;
        });
        $form.find('select.mitigation_controls, select.target_controls').each(function () {
            var $select = $(this);
            $select.find('option').each(function () {
                var val = String($(this).val());
                $(this).prop('selected', !!idSet[val]);
            });
            if (typeof $select.multiselect === 'function') {
                try {
                    $select.multiselect('refresh');
                } catch (err) {
                    /* ignore */
                }
            }
        });
    }

    window.hydrateMitigationControlSelect = hydrateMitigationControlSelect;

    function syncLinkedControls($form) {
        var $formEl = $($form);
        var $panel = editablePanel($formEl);
        if (!$panel.length) {
            return;
        }
        if (!panelAllowsControlSync($panel)) {
            var reason = syncBlockedReason($panel);
            ceSaveDebug('sync blocked', { reason: reason, riskId: $panel.data('risk-id') });
            return;
        }
        var ceStatus = panelCeStatus($panel);
        var tabContext = panelTabContext($panel);
        if (ceStatus === 'current' && tabContext === 'target_risk') {
            return;
        }
        if (ceStatus === 'planned' && tabContext !== 'target_risk') {
            return;
        }
        var riskId = parseInt($panel.data('risk-id'), 10);
        if (!riskId) {
            return;
        }

        var ids = collectControlIdsForPanel($formEl, $panel);
        var sig = ids.join(',');
        if ($panel.data('ce-sync-sig') === sig) {
            return;
        }

        var showEff = $panel.hasClass('mitigation-ce-show-efficient');
        var payload = {
            id: riskId,
            control_ids: ids,
            control_ids_json: JSON.stringify(ids),
            ce_status: ceStatus,
            tab_context: tabContext
        };
        if (ceStatus === 'current') {
            payload.mitigation_controls = ids;
        } else {
            payload.target_controls = ids;
        }
        if (ids.length === 0) {
            payload.control_ids_present = '1';
        }
        if (ceSaveDebugEnabled()) {
            payload.ce_debug_save = '1';
        }

        ceSaveDebug('sync payload', payload);

        $panel.addClass('mitigation-ce-syncing');
        $.ajax({
            type: 'POST',
            url: BASE_URL + '/api/management/risk/ce/sync-controls',
            data: payload,
            dataType: 'json'
        }).done(function (res) {
            ceSaveDebug('sync response', res);
            if (res.data && res.data.error === 'duplicate_control') {
                var dupMsg = res.data.message || res.status_message || 'Control already exists in Current.';
                if (typeof showAlertsFromArray === 'function') {
                    showAlertsFromArray([{ type: 'bad', text: dupMsg }]);
                }
                return;
            }
            if (res.data && res.data.table_body_html !== undefined) {
                $panel.find('.mitigation-ce-unified-table tbody').html(res.data.table_body_html);
                initCeCommittedRows($panel);
                var rowCount = $panel.find('tr.mitigation-ce-data-row.ce-target-row--target').length;
                if (!rowCount && panelCeStatus($panel) !== 'planned') {
                    rowCount = $panel.find('tr.mitigation-ce-data-row').length;
                }
                $panel.find('.risk-flow-editor-count').first().text(rowCount);
                if (showEff) {
                    $panel.addClass('mitigation-ce-show-efficient');
                    $panel.find('.mitigation-ce-show-eff').prop('checked', true);
                }
            }
            if (res.data && res.data.summary) {
                var $scope = summaryScope($panel);
                if (typeof window.afterSaveRiskScores === 'function') {
                    window.afterSaveRiskScores($scope, res.data.risk_scores || null, res.data.summary);
                } else {
                    updateSummary($panel, res.data.summary);
                }
                if (typeof window.applyLifecycleSnapshot === 'function' && res.data.lifecycle) {
                    window.applyLifecycleSnapshot($scope, res.data.lifecycle);
                }
            }
            refreshRiskOverviewAfterCeChange($panel, res.data || {});
            if (res.data && res.data.control_ids) {
                hydrateMitigationControlSelect($formEl, res.data.control_ids);
            }
            rebuildRiskFlowTopControls($panel);
            $panel.data('ce-sync-sig', sig);
            if (res.status_message && typeof showAlertsFromArray === 'function') {
                showAlertsFromArray(res.status_message);
            }
        }).fail(function (xhr) {
            if (!retryCSRF(xhr, this)) {
                var res = xhr.responseJSON || {};
                var payload = res.data || {};
                if (payload.error === 'duplicate_control') {
                    var dupMsg = payload.message || res.status_message
                        || 'Control already exists in Current. Use effectiveness improvement instead.';
                    if (typeof showAlertsFromArray === 'function') {
                        showAlertsFromArray([{ type: 'bad', text: dupMsg }]);
                    }
                    return;
                }
                if (res.status_message && typeof showAlertsFromArray === 'function') {
                    showAlertsFromArray(res.status_message);
                }
            }
        }).always(function () {
            $panel.removeClass('mitigation-ce-syncing');
        });
    }

    window.mitigationCeSyncFromSelect = function (form) {
        clearTimeout(syncControlsTimer);
        syncControlsTimer = setTimeout(function () {
            syncLinkedControls(form);
        }, 300);
    };

  function ceTpScheduleFromInput() {
        var panel = document.querySelector('.ce-target-planning-panel');
        if (panel && typeof window.ceTargetPlanningRefresh === 'function') {
            window.ceTargetPlanningRefresh(panel);
        }
    }

    $(document).on('input', 'form[name=target_risk] .mitigation-ce-unified-panel[data-unified-planning="1"] .mitigation-ce-input', function () {
        clearTimeout(saveTimers.targetPlanningPreview);
        saveTimers.targetPlanningPreview = setTimeout(ceTpScheduleFromInput, 400);
    });

    $(document).on('click', '.ce-target-remove-control', function (e) {
        e.preventDefault();
        var cid = String($(this).data('control-id'));
        var $form = $(this).closest('form[name=target_risk]');
        if (!$form.length) {
            return;
        }
        var $select = $form.find('select.target_controls');
        if ($select.length) {
            $select.find('option[value="' + cid + '"]').prop('selected', false);
            if (typeof $select.multiselect === 'function') {
                try {
                    $select.multiselect('refresh');
                } catch (err) {
                    /* ignore */
                }
            }
            $select.trigger('change');
        }
        if (typeof window.mitigationCeSyncFromSelect === 'function') {
            window.mitigationCeSyncFromSelect($form[0]);
        }
    });

    function bindMitigationSelectSync($select) {
        var $form = $select.closest('form');
        $select.off('change.ceMitigationSync').on('change.ceMitigationSync', function () {
            if (typeof window.mitigationCeSyncFromSelect === 'function' && $form.length) {
                window.mitigationCeSyncFromSelect($form[0]);
            }
        });
    }

    function destroyMitigationControlSelect($select) {
        if (!$select || !$select.length || typeof $select.multiselect !== 'function') {
            return;
        }
        var $parent = $select.parent();
        if ($parent.hasClass('multiselect-native-select') || $parent.hasClass('btn-group')) {
            try {
                $select.multiselect('destroy');
            } catch (err) {
                /* ignore */
            }
        }
        $select.removeData('ceMultiselectInit');
    }

    function initMitigationControlSelects($root) {
        ($root || $(document)).find('select.mitigation_controls, select.target_controls').each(function () {
            var $select = $(this);
            if ($select.data('ceMultiselectInit') && $select.parent().hasClass('multiselect-native-select')) {
                return;
            }
            destroyMitigationControlSelect($select);
            if (typeof $select.multiselect !== 'function') {
                bindMitigationSelectSync($select);
                return;
            }

            var $form = $select.closest('form');
            var filterPlaceholder = $select.attr('title') || 'Search…';
            $select.multiselect({
                enableFiltering: true,
                enableCaseInsensitiveFiltering: true,
                buttonWidth: '100%',
                maxHeight: 250,
                dropUp: true,
                filterPlaceholder: filterPlaceholder,
                onDropdownHide: function () {
                    if (typeof window.ceRefreshMitigationForm === 'function' && $form.length) {
                        window.ceRefreshMitigationForm($form[0]);
                    }
                    if (typeof window.mitigationCeSyncFromSelect === 'function' && $form.length) {
                        window.mitigationCeSyncFromSelect($form[0]);
                    }
                }
            });
            $select.data('ceMultiselectInit', true);
            bindMitigationSelectSync($select);
        });
    }

    window.destroyMitigationControlSelect = destroyMitigationControlSelect;

    window.initMitigationControlSelects = initMitigationControlSelects;

    $(document).on(
        'change',
        'form[name=mitigation] select.mitigation_controls, form[name=target_risk] select.target_controls',
        function () {
            var form = this.form || $(this).closest('form')[0];
            if (form && typeof window.mitigationCeSyncFromSelect === 'function') {
                window.mitigationCeSyncFromSelect(form);
            }
        }
    );

    function editableUnifiedPanels($form) {
        return $form.find('.mitigation-ce-unified-panel').filter(function () {
            return panelAllowsControlSync($(this));
        });
    }

    function initCePanelSyncSignatures($root) {
        ($root || $(document)).find('form[name=mitigation], form[name=target_risk]').each(function () {
            var $form = $(this);
            editableUnifiedPanels($form).each(function () {
                var $panel = $(this);
                $panel.data('ce-sync-sig', collectControlIdsForPanel($form, $panel).join(','));
            });
        });
    }

    function reconcileCeTableFromSelect($root) {
        ($root || $(document)).find('form[name=mitigation], form[name=target_risk]').each(function () {
            var form = this;
            var $form = $(form);
            editableUnifiedPanels($form).each(function () {
                var $panel = $(this);
                var ids = collectControlIdsForPanel($form, $panel);
                $panel.data('ce-sync-sig', ids.join(','));
                if ($panel.find('tr.mitigation-ce-data-row').length === 0 && ids.length > 0) {
                    syncLinkedControls(form);
                }
            });
        });
    }

    $(function () {
        ensureCeChangeModalMount();
        initMitigationControlSelects();
        initCePanelSyncSignatures();
        initCeCommittedRows();

        // Remount Target Risk Scenario/Sensitivity/Optimizer from embedded payload.
        initTargetV2SimulationFromDom($('.risk-details').first());
    });

    document.addEventListener('ce:hydrated', function () {
        var $scope = $('.risk-details');
        $('body').find('.mitigation-ce-unified-panel #ceChangeModal').remove();
        ensureCeChangeModalMount();
        initMitigationControlSelects($scope);
        initCePanelSyncSignatures($scope);
        initCeCommittedRows($scope);
        reconcileCeTableFromSelect($scope);
        initTargetV2SimulationFromDom($scope);
    });

    $(document).on('shown.bs.collapse', '.ce-intel-panel--v2-simulation-analysis .collapse', function () {
        initTargetV2SimulationFromDom($('.risk-details').first());
    });

    /* P6.5 — Control proposal modal (loaded via script src; works after AJAX tab refresh) */
    if (!window.__ceProposalUiBound) {
        window.__ceProposalUiBound = true;

        function ceProposalBaseUrl() {
            return (typeof BASE_URL !== 'undefined') ? BASE_URL : '';
        }

        function ceProposalShowAlerts(statusMessage) {
            if (!statusMessage) {
                return;
            }
            if (typeof showAlertsFromArray === 'function') {
                showAlertsFromArray(statusMessage);
                return;
            }
            if (typeof showAlertFromMessage === 'function') {
                showAlertFromMessage(String(statusMessage), true);
            }
        }

        function ceProposalEnsureModalOnBody() {
            var modalEl = document.getElementById('ceControlProposalModal');
            if (modalEl && modalEl.parentElement !== document.body) {
                document.body.appendChild(modalEl);
            }
            return modalEl;
        }

        function ceProposalFixStacking($modal) {
            $modal.css('z-index', 2005);
            $('.modal-backdrop').last().css('z-index', 2000);
        }

        function ceProposalResolveRiskId(explicit) {
            var rid = String(explicit || $('#ce-proposal-risk-id').val() || '').trim();
            if (!rid) {
                var $panel = $('.mitigation-ce-unified-panel[data-risk-id]').first();
                if ($panel.length) {
                    rid = String($panel.data('risk-id') || '');
                }
            }
            if (!rid) {
                var $btn = $('.ce-proposal-create-btn[data-risk-id]').first();
                if ($btn.length) {
                    rid = String($btn.data('risk-id') || '');
                }
            }
            if (!rid) {
                var $hidden = $('#risk-view-display-id');
                if ($hidden.length) {
                    rid = String($hidden.val() || '');
                }
            }
            return rid;
        }

        function ceProposalOpenModal(riskId, prefill) {
            var modalEl = ceProposalEnsureModalOnBody();
            if (!modalEl || typeof bootstrap === 'undefined') {
                return;
            }
            var rid = ceProposalResolveRiskId(riskId);
            $('#ce-proposal-risk-id').val(rid);
            $('.ce-proposal-form-wrap').attr('data-risk-id', rid);
            $('#ce-proposal-title').val('');
            $('#ce-proposal-description').val('');
            $('#ce-proposal-ce-l').val(0);
            $('#ce-proposal-ce-i').val(0);
            $('#ce-proposal-source').val('manual');
            $('#ce-proposal-reuse-panel').addClass('d-none');
            $('#ce-proposal-reuse-ok').addClass('d-none').text('');
            $('#ce-proposal-reuse-outcome').val('');
            $('#ce-proposal-reuse-control-btn, #ce-proposal-link-proposal-btn, #ce-proposal-force-new-btn').addClass('d-none');
            window.__ceReuseState = null;
            if (prefill) {
                if (prefill.title != null) {
                    $('#ce-proposal-title').val(prefill.title);
                }
                if (prefill.ceL != null) {
                    $('#ce-proposal-ce-l').val(prefill.ceL);
                }
                if (prefill.ceI != null) {
                    $('#ce-proposal-ce-i').val(prefill.ceI);
                }
                if (prefill.source) {
                    $('#ce-proposal-source').val(prefill.source);
                }
            }
            var $modal = $(modalEl);
            $modal.off('shown.bs.modal.ceProposal').on('shown.bs.modal.ceProposal', function () {
                ceProposalFixStacking($modal);
                ceProposalScheduleReuseCheck();
            });
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }

        window.ceOpenProposalFromRecommendation = function (title, ceL, ceI, riskId) {
            ceProposalOpenModal(riskId, {
                title: title || '',
                ceL: ceL || 0,
                ceI: ceI || 0,
                source: 'recommended'
            });
        };

        window.ceProposalEnsureModalOnBody = ceProposalEnsureModalOnBody;

        var ceProposalReuseTimer = null;

        function ceProposalReuseLog(outcome, matchedId, matchedType) {
            var riskId = parseInt(ceProposalResolveRiskId(''), 10);
            var form = new FormData();
            form.append('outcome', outcome);
            form.append('matched_id', String(matchedId || 0));
            form.append('matched_type', matchedType || 'control');
            if (riskId > 0) {
                form.append('id', String(riskId));
            }
            $.ajax({
                type: 'POST',
                url: ceProposalBaseUrl() + '/api/management/risk/ce/control-reuse/log-decision',
                data: form,
                contentType: false,
                processData: false,
                dataType: 'json'
            });
        }

        function ceProposalRenderReuse(data) {
            var payload = data && data.data ? data.data : (data || {});
            window.__ceReuseState = payload;
            var decision = String(payload.decision || 'new');
            var score = parseFloat(payload.score || 0);
            var top = (payload.candidates && payload.candidates[0]) ? payload.candidates[0] : null;
            var $panel = $('#ce-proposal-reuse-panel');
            var $ok = $('#ce-proposal-reuse-ok');
            var $msg = $('#ce-proposal-reuse-msg');
            var $reuseBtn = $('#ce-proposal-reuse-control-btn');
            var $linkBtn = $('#ce-proposal-link-proposal-btn');
            var $forceBtn = $('#ce-proposal-force-new-btn');

            $panel.addClass('d-none');
            $ok.addClass('d-none');
            $reuseBtn.addClass('d-none');
            $linkBtn.addClass('d-none');
            $forceBtn.addClass('d-none');

            if (decision === 'new' || !top) {
                $ok.removeClass('d-none').text('✓ No similar control found');
                return;
            }

            var ceWarn = payload.ce_warning || top.ce_warning;
            var title = top.title || ('#' + top.id);
            var kind = String(top.target_type || top.kind || 'control');
            var line = '⚠ ';
            if (decision === 'reuse') {
                line += 'Similar ' + (kind === 'proposal' ? 'proposal' : 'control') + ' found (' + Math.round(score) + '%): ' + title;
            } else {
                line += 'Possible duplicate (' + Math.round(score) + '%): ' + title;
            }
            if (ceWarn) {
                line += ' — effectiveness differs significantly';
            }
            $msg.text(line);
            $panel.removeClass('d-none');

            if (kind === 'control') {
                $reuseBtn.removeClass('d-none').data('control-id', top.id);
            } else {
                $linkBtn.removeClass('d-none').data('proposal-id', top.id);
            }
            if (decision === 'suggest') {
                $forceBtn.removeClass('d-none');
            }
        }

        function ceProposalCheckReuse() {
            var title = $.trim(String($('#ce-proposal-title').val() || ''));
            if (title.length < 2) {
                $('#ce-proposal-reuse-panel, #ce-proposal-reuse-ok').addClass('d-none');
                return;
            }
            var riskId = parseInt(ceProposalResolveRiskId(''), 10);
            var form = new FormData();
            form.append('title', title);
            form.append('ce_l_percent', String($('#ce-proposal-ce-l').val() || '0'));
            form.append('ce_i_percent', String($('#ce-proposal-ce-i').val() || '0'));
            if (riskId > 0) {
                form.append('id', String(riskId));
            }
            $.ajax({
                type: 'POST',
                url: ceProposalBaseUrl() + '/api/management/risk/ce/control-reuse/check',
                data: form,
                contentType: false,
                processData: false,
                dataType: 'json'
            }).done(function (response) {
                ceProposalRenderReuse(response);
            });
        }

        function ceProposalScheduleReuseCheck() {
            if (ceProposalReuseTimer) {
                window.clearTimeout(ceProposalReuseTimer);
            }
            ceProposalReuseTimer = window.setTimeout(ceProposalCheckReuse, 400);
        }

        function ceProposalSelectTargetControl(controlId) {
            var $select = $('select.target_controls').first();
            if (!$select.length || !controlId) {
                return false;
            }
            var val = String(controlId);
            if ($select.find('option[value="' + val + '"]').length) {
                $select.multiselect('select', val);
                $select.multiselect('refresh');
                return true;
            }
            return false;
        }

        $('body').on('blur change', '#ce-proposal-title, #ce-proposal-ce-l, #ce-proposal-ce-i', function () {
            ceProposalScheduleReuseCheck();
        });

        $('body').on('click', '#ce-proposal-reuse-control-btn', function (e) {
            e.preventDefault();
            var cid = parseInt($(this).data('control-id'), 10);
            ceProposalReuseLog('accepted', cid, 'control');
            if (ceProposalSelectTargetControl(cid)) {
                var modalEl = document.getElementById('ceControlProposalModal');
                if (modalEl && typeof bootstrap !== 'undefined') {
                    bootstrap.Modal.getOrCreateInstance(modalEl).hide();
                }
                if (typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage('Control #' + cid + ' selected in Add Target Control.', true);
                }
            } else if (typeof showAlertFromMessage === 'function') {
                showAlertFromMessage('Reuse control #' + cid + ' via Add Target Control dropdown.', true);
            }
        });

        $('body').on('click', '#ce-proposal-link-proposal-btn', function (e) {
            e.preventDefault();
            var pid = parseInt($(this).data('proposal-id'), 10);
            ceProposalReuseLog('accepted', pid, 'proposal');
            if (typeof showAlertFromMessage === 'function') {
                showAlertFromMessage('Link to proposal #' + pid + ' from the Control Proposals panel.', true);
            }
            var modalEl = document.getElementById('ceControlProposalModal');
            if (modalEl && typeof bootstrap !== 'undefined') {
                bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            }
        });

        $('body').on('click', '#ce-proposal-force-new-btn', function (e) {
            e.preventDefault();
            var state = window.__ceReuseState || {};
            var top = (state.candidates && state.candidates[0]) ? state.candidates[0] : {};
            $('#ce-proposal-reuse-outcome').val('forced_new');
            ceProposalReuseLog('forced_new', top.id || 0, top.target_type || top.kind || 'control');
            $('#ce-proposal-reuse-panel').addClass('d-none');
            $('#ce-proposal-reuse-ok').removeClass('d-none').text('✓ Creating new proposal');
        });

        function ceProposalPostCreate(submit, $btn) {
            var riskId = parseInt(ceProposalResolveRiskId(''), 10);
            var title = $.trim(String($('#ce-proposal-title').val() || ''));
            if (!title) {
                if (typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage('Title is required.', false);
                }
                return;
            }
            if (!riskId) {
                if (typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage('Invalid risk id.', false);
                }
                return;
            }

            var originalHtml = $btn.html();
            $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>');

            var form = new FormData();
            form.append('id', String(riskId));
            form.append('title', title);
            form.append('description', String($('#ce-proposal-description').val() || ''));
            form.append('ce_l_percent', String($('#ce-proposal-ce-l').val() || '0'));
            form.append('ce_i_percent', String($('#ce-proposal-ce-i').val() || '0'));
            form.append('source', String($('#ce-proposal-source').val() || 'manual'));
            form.append('submit', submit ? '1' : '0');
            var reuseOutcome = String($('#ce-proposal-reuse-outcome').val() || '');
            if (!reuseOutcome && window.__ceReuseState) {
                var dec = String(window.__ceReuseState.decision || '');
                if (dec === 'reuse' && !submit) {
                    if (typeof showAlertFromMessage === 'function') {
                        showAlertFromMessage('A similar control exists — reuse it or click Create New.', false);
                    }
                    $btn.prop('disabled', false).html(originalHtml);
                    return;
                }
            }
            if (reuseOutcome) {
                form.append('reuse_outcome', reuseOutcome);
            }

            $.ajax({
                type: 'POST',
                url: ceProposalBaseUrl() + '/api/management/risk/ce/control-proposals/create?id=' + riskId,
                data: form,
                contentType: false,
                processData: false,
                dataType: 'json'
            }).done(function (response) {
                ceProposalShowAlerts(response ? response.status_message : null);
                var payload = response && response.data ? response.data : {};
                if (payload.ok || parseInt(response.status, 10) === 200) {
                    var modalEl = document.getElementById('ceControlProposalModal');
                    if (modalEl && typeof bootstrap !== 'undefined') {
                        bootstrap.Modal.getOrCreateInstance(modalEl).hide();
                    }
                    window.setTimeout(function () { window.location.reload(); }, 700);
                    return;
                }
                $btn.prop('disabled', false).html(originalHtml);
            }).fail(function (xhr) {
                if (typeof retryCSRF === 'function' && retryCSRF(xhr, this)) {
                    return;
                }
                var res = xhr.responseJSON || {};
                ceProposalShowAlerts(res.status_message || null);
                if (!res.status_message && typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage('Save failed.', false);
                }
                $btn.prop('disabled', false).html(originalHtml);
            });
        }

        function ceProposalPostSimple(path, data) {
            var form = new FormData();
            Object.keys(data || {}).forEach(function (k) {
                if (data[k] !== undefined && data[k] !== null) {
                    form.append(k, String(data[k]));
                }
            });
            var riskId = data.id ? parseInt(data.id, 10) : 0;
            var url = ceProposalBaseUrl() + path + (riskId > 0 ? ('?id=' + riskId) : '');
            $.ajax({
                type: 'POST',
                url: url,
                data: form,
                contentType: false,
                processData: false,
                dataType: 'json'
            }).done(function (response) {
                ceProposalShowAlerts(response ? response.status_message : null);
                var payload = response && response.data ? response.data : {};
                var ok = payload.ok === true
                    || parseInt(payload.control_id, 10) > 0
                    || (parseInt(response.status, 10) === 200 && payload.ok !== false && payload.error === undefined);
                if (ok) {
                    window.setTimeout(function () { window.location.reload(); }, 700);
                    return;
                }
                if (typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage('Action failed.', false);
                }
            }).fail(function (xhr) {
                if (typeof retryCSRF === 'function' && retryCSRF(xhr, this)) {
                    return;
                }
                var res = xhr.responseJSON || {};
                ceProposalShowAlerts(res.status_message || null);
                if (!res.status_message && typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage('Action failed.', false);
                }
            });
        }

        $('body').on('click', '.ce-proposal-create-btn', function (e) {
            e.preventDefault();
            e.stopPropagation();
            ceProposalOpenModal($(this).data('risk-id'));
        });

        $('body').on('click', '#ce-proposal-save-draft-btn', function (e) {
            e.preventDefault();
            e.stopPropagation();
            ceProposalPostCreate(false, $(this));
        });

        $('body').on('click', '#ce-proposal-save-submit-btn', function (e) {
            e.preventDefault();
            e.stopPropagation();
            ceProposalPostCreate(true, $(this));
        });

        $('body').on('click', '.ce-proposal-submit-btn', function (e) {
            e.preventDefault();
            ceProposalPostSimple('/api/management/risk/ce/control-proposals/submit', {
                proposal_id: $(this).data('proposal-id'),
                id: $(this).data('risk-id')
            });
        });

        $('body').on('click', '.ce-proposal-approve-btn', function (e) {
            e.preventDefault();
            ceProposalPostSimple('/api/management/risk/ce/control-proposals/approve', {
                proposal_id: $(this).data('proposal-id')
            });
        });

        $('body').on('click', '.ce-proposal-reject-btn', function (e) {
            e.preventDefault();
            var reason = window.prompt('Rejection reason (optional):', '') || '';
            ceProposalPostSimple('/api/management/risk/ce/control-proposals/reject', {
                proposal_id: $(this).data('proposal-id'),
                reason: reason
            });
        });

        $('body').on('click', '.ce-proposal-promote-btn', function (e) {
            e.preventDefault();
            if (!window.confirm('Promote this proposal to the control library?')) {
                return;
            }
            ceProposalPostSimple('/api/management/risk/ce/control-proposals/promote', {
                proposal_id: $(this).data('proposal-id')
            });
        });

        $('body').on('click', '.ce-proposal-activate-btn', function (e) {
            e.preventDefault();
            if (!window.confirm('Promote this approved control to ACTIVE on this risk? Current risk will be recalculated.')) {
                return;
            }
            ceProposalPostSimple('/api/management/risk/ce/control-proposals/activate', {
                proposal_id: $(this).data('proposal-id'),
                id: $(this).data('risk-id')
            });
        });
    }

    /* P6.8 — Target CE change proposals */
    if (!window.__ceTargetCeProposalUiBound) {
        window.__ceTargetCeProposalUiBound = true;

        ensureTargetCeProposalModal();

        $('body').on('click', '#ce-target-proposal-submit-btn', function (e) {
            e.preventDefault();
            submitTargetCeProposalCreates(true);
        });

        $('body').on('hidden.bs.modal', '#ceTargetCeProposalModal', function () {
            if (targetCeProposalSubmitSucceeded) {
                targetCeProposalSubmitSucceeded = false;
                return;
            }
            revertTargetCeProposalPending();
            targetCeProposalPending = null;
        });

        function ceTargetProposalPost(url, data, confirmMsg) {
            if (confirmMsg && !window.confirm(confirmMsg)) {
                return;
            }
            if (!data.proposal_id) {
                if (typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage('Invalid proposal id.', false);
                }
                return;
            }
            $.ajax({
                type: 'POST',
                url: BASE_URL + url,
                data: data,
                dataType: 'json'
            }).done(function (res) {
                if (res.status_message && typeof showAlertsFromArray === 'function') {
                    showAlertsFromArray(res.status_message);
                }
                location.reload();
            }).fail(function (xhr) {
                if (!retryCSRF(xhr, this) && xhr.responseJSON && xhr.responseJSON.status_message
                    && typeof showAlertsFromArray === 'function') {
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            });
        }

        $('body').on('click', '.ce-target-ce-proposal-submit-btn', function (e) {
            e.preventDefault();
            ceTargetProposalPost('/api/management/risk/ce/target-ce-proposals/submit', {
                proposal_id: proposalIdFromElement($(this))
            });
        });

        $('body').on('click', '.ce-target-ce-proposal-approve-btn', function (e) {
            e.preventDefault();
            ceTargetProposalPost('/api/management/risk/ce/target-ce-proposals/approve', {
                proposal_id: proposalIdFromElement($(this))
            }, 'Approve and apply this target CE change?');
        });

        $('body').on('click', '.ce-target-ce-proposal-reject-btn', function (e) {
            e.preventDefault();
            ceTargetProposalPost('/api/management/risk/ce/target-ce-proposals/reject', {
                proposal_id: proposalIdFromElement($(this))
            }, 'Reject this target CE change proposal?');
        });
    }

    /* P7 — Auto control mapping & CE suggestions */
    if (!window.__ceP7UiBound) {
        window.__ceP7UiBound = true;

        function ceP7BaseUrl() {
            return (typeof BASE_URL !== 'undefined') ? BASE_URL : '';
        }

        function ceP7GetEnabledPatterns($panel) {
            var patterns = [];
            $panel.find('.ce-p7-suggestion-toggle:checked').each(function () {
                var pid = String($(this).data('pattern-id') || '');
                if (pid) {
                    patterns.push(pid);
                }
            });
            return patterns;
        }

        function ceP7BuildSimulateForm(riskId, $panel) {
            var form = new FormData();
            form.append('id', String(riskId));
            var patterns = ceP7GetEnabledPatterns($panel);
            if (patterns.length === 0) {
                form.append('enabled_patterns', '');
            } else {
                patterns.forEach(function (pid) {
                    form.append('enabled_patterns[]', pid);
                });
            }
            return form;
        }

        function ceP7SelectTargetControl(controlId) {
            var $select = $('select.target_controls').first();
            if (!$select.length || !controlId) {
                return false;
            }
            var val = String(controlId);
            if ($select.find('option[value="' + val + '"]').length) {
                $select.multiselect('select', val);
                $select.multiselect('refresh');
                $select.trigger('change');
                return true;
            }
            return false;
        }

        function ceP7RenderSimResult($panel, response) {
            var $out = $panel.find('.ce-p7-sim-result');
            if (!$out.length) {
                return;
            }
            var sim = (response && response.data && response.data.simulation) ? response.data.simulation : null;
            if (!sim) {
                $out.text('');
                return;
            }
            var baseline = parseInt(sim.baseline_target_score, 10);
            var withGhosts = parseInt(sim.target_score_with_ghosts, 10);
            var delta = parseInt(sim.delta_risk, 10);
            $out.html(
                'Target <strong>' + baseline + '</strong> → <strong>' + withGhosts + '</strong>'
                + ' (Δ ' + delta + ')'
            );
        }

        $('body').on('change', '.ce-p7-suggestion-toggle', function () {
            var $panel = $(this).closest('.ce-p7-suggestions-panel');
            var riskId = parseInt($panel.data('risk-id'), 10);
            if (!riskId) {
                return;
            }
            var form = ceP7BuildSimulateForm(riskId, $panel);
            $.ajax({
                type: 'POST',
                url: ceP7BaseUrl() + '/api/management/risk/ce/control-suggestions/simulate?id=' + riskId,
                data: form,
                contentType: false,
                processData: false,
                dataType: 'json'
            }).done(function (response) {
                ceP7RenderSimResult($panel, response);
            });
        });

        $('body').on('click', '.ce-p7-compare-impact-btn', function (e) {
            e.preventDefault();
            var $btn = $(this);
            var $panel = $btn.closest('.ce-p7-suggestions-panel');
            var riskId = parseInt($btn.data('risk-id'), 10);
            if (!riskId) {
                return;
            }
            var form = ceP7BuildSimulateForm(riskId, $panel);
            $.ajax({
                type: 'POST',
                url: ceP7BaseUrl() + '/api/management/risk/ce/control-suggestions/simulate?id=' + riskId,
                data: form,
                contentType: false,
                processData: false,
                dataType: 'json'
            }).done(function (response) {
                ceP7RenderSimResult($panel, response);
                if (typeof showAlertFromMessage === 'function' && response && response.data && response.data.simulation) {
                    var sim = response.data.simulation;
                    showAlertFromMessage(
                        'Simulation: target ' + sim.baseline_target_score + ' → ' + sim.target_score_with_ghosts
                        + ' (Δ ' + sim.delta_risk + '). Review before adopting.',
                        true
                    );
                }
            });
        });

        $('body').on('click', '.ce-p7-add-to-plan-btn', function (e) {
            e.preventDefault();
            var cid = parseInt($(this).data('control-id'), 10);
            if (ceP7SelectTargetControl(cid)) {
                if (typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage('Control #' + cid + ' added to target plan.', true);
                }
            } else if (typeof showAlertFromMessage === 'function') {
                showAlertFromMessage('Control #' + cid + ' not in Add Target Control list.', false);
            }
        });

        $('body').on('click', '.ce-p7-create-proposal-btn', function (e) {
            e.preventDefault();
            if (typeof window.ceOpenProposalFromRecommendation === 'function') {
                window.ceOpenProposalFromRecommendation(
                    $(this).data('title'),
                    $(this).data('ce-l'),
                    $(this).data('ce-i'),
                    $(this).data('risk-id')
                );
            }
        });

        function cePromotionPost(payload) {
            var csrf = $('#ce_portfolio_csrf_token').val()
                || $('input[name="csrf_token"]').val()
                || $('meta[name="csrf-token"]').attr('content')
                || '';
            return fetch((typeof BASE_URL !== 'undefined' ? BASE_URL : '') + '/api/ce_promote_controls.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrf
                },
                body: JSON.stringify(payload)
            }).then(function (res) {
                return res.json().catch(function () {
                    return { success: false, error: 'invalid_json' };
                });
            });
        }

        window.cePromotionPost = cePromotionPost;

        $('body').on('click', '.ce-p7-promote-plan-btn', function (e) {
            e.preventDefault();
            var $btn = $(this);
            var controlId = $btn.data('control-id') || $btn.data('framework-ref');
            if (!controlId) {
                return;
            }
            if (!window.confirm('Promote this suggested control to planned (P6)? CE values are carried forward unchanged.')) {
                return;
            }
            $btn.prop('disabled', true);
            cePromotionPost({
                risk_id: parseInt($btn.data('risk-id'), 10) || 0,
                source: 'p7_suggestions',
                action: 'approve',
                target_state: 'planned',
                controls: [{
                    control_id: String(controlId),
                    title: String($btn.data('title') || ''),
                    ce_l: parseFloat($btn.data('ce-l')) || 0,
                    ce_i: parseFloat($btn.data('ce-i')) || 0
                }]
            }).then(function (data) {
                $btn.prop('disabled', false);
                var ok = data && data.success && data.result;
                var msg = ok
                    ? 'Control promoted to planned (P6).'
                    : ((data && data.error) || (data && data.result && data.result.errors && data.result.errors[0] && data.result.errors[0].error) || 'Promotion failed.');
                if (typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage(msg, !!ok);
                }
            }).catch(function () {
                $btn.prop('disabled', false);
                if (typeof showAlertFromMessage === 'function') {
                    showAlertFromMessage('Promotion request failed.', false);
                }
            });
        });
    }

    // --- Smart CE suggestion (OCE prefill hint + optional API) ---
    function ceSuggestAjaxData(payload) {
        var data = {
            control_id: payload.control_id,
            risk_id: payload.risk_id,
            status: payload.status || 'current'
        };
        if (typeof csrfMagicName !== 'undefined' && csrfMagicName && typeof csrfMagicToken !== 'undefined' && csrfMagicToken) {
            data[csrfMagicName] = csrfMagicToken;
        }
        return data;
    }

    function ceSuggestAjaxHeaders() {
        var token = (typeof csrfMagicToken !== 'undefined' && csrfMagicToken)
            ? csrfMagicToken
            : ($('input[name="__csrf_magic"]').val() || '');
        return token ? { 'CSRF-TOKEN': token } : {};
    }

    function callSuggestCE(controlId, riskId, status) {
        controlId = parseInt(controlId, 10) || 0;
        riskId = parseInt(riskId, 10) || 0;
        if (controlId <= 0 || riskId <= 0) {
            return $.Deferred().reject({ message: 'invalid_params' }).promise();
        }
        var endpoint = (window.CONTROL_LIFECYCLE_ENABLED === true)
            ? '/api/controls/suggest_oce'
            : '/api/controls/suggest_ce';
        return $.ajax({
            url: BASE_URL + endpoint,
            type: 'POST',
            data: ceSuggestAjaxData({
                control_id: controlId,
                risk_id: riskId,
                status: status || 'current'
            }),
            dataType: 'json',
            headers: ceSuggestAjaxHeaders()
        });
    }

    window.callSuggestCE = callSuggestCE;

    function applyCeSuggestionToRow($tr, res) {
        if (!$tr || !$tr.length || !res) {
            return;
        }
        var ceL = parseFloat(res.OCE_L != null ? res.OCE_L : res.CE_L);
        var ceI = parseFloat(res.OCE_I != null ? res.OCE_I : res.CE_I);
        if (isNaN(ceL) || isNaN(ceI)) {
            return;
        }
        var lPct = Math.round(ceL * 1000) / 10;
        var iPct = Math.round(ceI * 1000) / 10;
        var $l = $tr.find('.mitigation-ce-input-l');
        var $i = $tr.find('.mitigation-ce-input-i');
        if ($l.length) {
            $l.val(lPct.toFixed(1));
        }
        if ($i.length) {
            $i.val(iPct.toFixed(1));
        }
        $tr.attr('data-ce-l', lPct.toFixed(1));
        $tr.attr('data-ce-i', iPct.toFixed(1));
        $tr.attr('data-ce-user-edited', '1');
        if (res.confidence != null) {
            $tr.attr('data-ce-suggest-confidence', String(Math.round(parseFloat(res.confidence) * 100)));
        }
        $tr.attr('data-ce-suggest-source', res.source || 'suggestion_hook');
        if (typeof window.mitigationCeRecalcFromTable === 'function') {
            window.mitigationCeRecalcFromTable();
        }
    }

    function mitigationCeScrollToControlOce(controlId) {
        controlId = parseInt(controlId, 10) || 0;
        if (controlId <= 0) {
            return;
        }
        var $tr = $('tr.mitigation-ce-data-row[data-control-id="' + controlId + '"]');
        if (!$tr.length) {
            return;
        }
        var $detail = $('tr.mitigation-ce-detail-row[data-detail-for="' + controlId + '"]');
        if ($detail.hasClass('d-none')) {
            $tr.find('.mitigation-ce-expand').trigger('click');
        }
        $('html, body').animate({ scrollTop: $tr.offset().top - 80 }, 200);
        setTimeout(function () {
            var $input = $tr.find('.mitigation-ce-input-l').first();
            if ($input.length) {
                $input.trigger('focus');
            }
        }, 250);
    }

    function mitigationCeOpenGovernanceControl(controlId) {
        controlId = parseInt(controlId, 10) || 0;
        if (controlId <= 0) {
            return;
        }
        try {
            sessionStorage.setItem('ce_open_control_id', String(controlId));
        } catch (e) { /* ignore */ }
        window.open(BASE_URL + '/governance/index.php#controls-tab', '_blank');
    }

    function mitigationCeShowQuickCreateLifecycleBanner(control) {
        var L = window.MITIGATION_CE_LANG || {};
        var id = control && control.id ? control.id : 0;
        var html = "<div class='alert alert-warning control-lifecycle-quick-banner mt-2 mb-0'>"
            + "<div><strong>&#10003;</strong> " + (L.controlLifecycleCreated || 'Control created') + "</div>"
            + "<div><strong>&#9888;</strong> " + (L.controlLifecycleNotEffective || 'Not effective yet') + "</div>"
            + "<div class='small'>" + (L.controlLifecycleNoCeImpact || 'OCE not set → no risk reduction') + "</div>"
            + "<div class='d-flex flex-wrap gap-2 mt-2'>"
            + "<button type='button' class='btn btn-sm btn-primary control-lifecycle-set-oce' data-control-id='" + id + "'>"
            + (L.controlLifecycleSetOce || 'Set OCE') + "</button>"
            + "<button type='button' class='btn btn-sm btn-outline-secondary control-lifecycle-complete-control' data-control-id='" + id + "'>"
            + (L.controlLifecycleCompleteControl || 'Complete Control') + "</button>"
            + "</div></div>";
        var $mount = $('.mitigation-ce-unified-table').first().closest('.table-responsive, .mitigation-section, form').find('.control-lifecycle-banner-mount').first();
        if (!$mount.length) {
            $mount = $("<div class='control-lifecycle-banner-mount mb-2'></div>");
            $('.mitigation-ce-unified-table').first().closest('.table-responsive').before($mount);
        }
        $mount.html(html);
    }

    $(document).on('click', '.control-lifecycle-set-oce', function () {
        mitigationCeScrollToControlOce($(this).data('control-id'));
    });

    $(document).on('click', '.control-lifecycle-complete-control', function () {
        mitigationCeOpenGovernanceControl($(this).data('control-id'));
    });

    $(document).on('click', '.control-lifecycle-suggest-apply', function () {
        var controlId = parseInt($(this).data('control-id'), 10) || 0;
        var $tr = $('tr.mitigation-ce-data-row[data-control-id="' + controlId + '"]');
        var riskId = parseInt($('input[name=id]').val() || $('input[name=risk_id]').val(), 10) || 0;
        var L = window.MITIGATION_CE_LANG || {};
        var $btn = $(this);
        $btn.prop('disabled', true);
        callSuggestCE(controlId, riskId, 'current').done(function (res) {
            applyCeSuggestionToRow($tr, res);
        }).fail(function () {
            if (typeof showAlertFromMessage === 'function') {
                showAlertFromMessage(L.ceSuggestApplyFailed || 'Could not load CE suggestion.', false);
            }
        }).always(function () {
            $btn.prop('disabled', false);
        });
    });

    $(document).on('input change', '.mitigation-ce-data-row .mitigation-ce-input-l, .mitigation-ce-data-row .mitigation-ce-input-i', function () {
        var $tr = $(this).closest('tr.mitigation-ce-data-row');
        if ($tr.length) {
            $tr.attr('data-ce-user-edited', '1');
        }
    });

    // --- Quick Create Control (inline modal, mitigation / target CE flow) ---
    function ensureQuickCreateModalMount() {
        var $modals = $('body').find('#ceQuickCreateControlModal');
        if ($modals.length === 0) {
            $modals = $('#ceQuickCreateControlModal');
        }
        if ($modals.length > 1) {
            $modals.slice(0, -1).remove();
            $modals = $('#ceQuickCreateControlModal');
        }
        var $modal = $modals.first();
        if ($modal.length && !$modal.parent().is('body')) {
            $modal.appendTo(document.body);
        }
        return $modal;
    }

    function quickCreateShowModal() {
        var $modal = ensureQuickCreateModalMount();
        if (!$modal.length) {
            return false;
        }
        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance($modal[0]).show();
        } else {
            $modal.modal('show');
        }
        return true;
    }

    function quickCreateHideModal() {
        var $modal = $('#ceQuickCreateControlModal');
        if (!$modal.length) {
            return;
        }
        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance($modal[0]).hide();
        } else {
            $modal.modal('hide');
        }
    }

    var quickCreateDupTimer = null;
    var quickCreateLastSuggestions = [];

    function quickCreateCsrfToken() {
        if (typeof csrfMagicToken !== 'undefined' && csrfMagicToken) {
            return csrfMagicToken;
        }
        var magic = $('input[name="__csrf_magic"]').val();
        if (magic) {
            return magic;
        }
        return $('#ce_portfolio_csrf_token').val()
            || $('input[name="csrf_token"]').val()
            || $('meta[name="csrf-token"]').attr('content')
            || '';
    }

    function quickCreateAjaxData(payload) {
        var data = {
            name: payload.name,
            control_owner: payload.control_owner,
            force_create: payload.force_create ? '1' : '0',
            create_anyway: payload.force_create ? '1' : '0'
        };
        if (payload.design_effectiveness != null && payload.design_effectiveness !== '') {
            data.design_effectiveness = payload.design_effectiveness;
        }
        if (typeof csrfMagicName !== 'undefined' && csrfMagicName && quickCreateCsrfToken()) {
            data[csrfMagicName] = quickCreateCsrfToken();
        }
        return data;
    }

    function quickCreateAjaxHeaders() {
        var token = quickCreateCsrfToken();
        var headers = {};
        if (token) {
            headers['CSRF-TOKEN'] = token;
        }
        return headers;
    }

    function quickCreateClampDe(v) {
        if (v === '' || v == null) {
            return null;
        }
        var f = parseFloat(v);
        if (isNaN(f)) return window.CONTROL_LIFECYCLE_ENABLED === true ? null : 0.5;
        if (f < 0) f = 0;
        if (f > 1) f = 1;
        return Math.round(f * 100) / 100;
    }

    function quickCreateSyncDe(raw) {
        var v = quickCreateClampDe(raw);
        if (v === null) {
            $('#quick_de_slider').val('0');
            $('#quick_de_input').val('');
            $('#quick_de_percent').text('—');
            return;
        }
        $('#quick_de_slider').val(v.toFixed(2));
        $('#quick_de_input').val(v.toFixed(2));
        $('#quick_de_percent').text(Math.round(v * 100) + '%');
    }

    function quickCreateHideDup() {
        $('#ceQuickCreateDupSuggestions').addClass('d-none');
        quickCreateLastSuggestions = [];
    }

    function quickCreateShowError(msg) {
        var $el = $('#ceQuickCreateControlModal .ce-quick-create-error');
        if (!msg) {
            $el.addClass('d-none').text('');
            return;
        }
        $el.removeClass('d-none').text(msg);
    }

    function quickCreateRenderDupList(items) {
        var $box = $('#ceQuickCreateDupSuggestions');
        var $list = $box.find('.ce-quick-create-dup-list');
        $list.empty();
        quickCreateLastSuggestions = items || [];
        if (!quickCreateLastSuggestions.length) {
            quickCreateHideDup();
            return;
        }
        quickCreateLastSuggestions.forEach(function (item) {
            $list.append(
                $('<li/>').append(
                    $('<button type="button" class="btn btn-link btn-sm p-0 ce-quick-create-pick"/>')
                        .text(item.name)
                        .attr('data-id', item.id)
                )
            );
        });
        $box.removeClass('d-none');
    }

    function quickCreateSearchDup(query) {
        if (!query || query.trim().length < 2) {
            quickCreateHideDup();
            return;
        }
        $.ajax({
            url: BASE_URL + '/api/controls/search',
            type: 'GET',
            data: { query: query.trim() },
            dataType: 'json',
            success: function (res) {
                if (res && res.suggestions && res.suggestions.length) {
                    quickCreateRenderDupList(res.suggestions);
                } else {
                    quickCreateHideDup();
                }
            }
        });
    }

    function quickCreateResolveSelect($trigger) {
        var $form = $trigger.closest('form');
        if (!$form.length) {
            $form = $('form[name=mitigation], form[name=target_risk]').first();
        }
        var ctx = $('input[name=link_context]:checked', '#ceQuickCreateControlModal').val()
            || $trigger.data('link-context')
            || 'current';
        var isPlanned = ctx === 'planned';
        var $select = isPlanned
            ? $form.find('select.target_controls')
            : $form.find('select.mitigation_controls');
        if (!$select.length) {
            $select = $form.find(isPlanned ? '[name="target_controls[]"]' : '[name="mitigation_controls[]"]');
        }
        return { $form: $form, $select: $select, ctx: ctx };
    }

    function quickCreateAppendAndSelect($trigger, control) {
        var resolved = quickCreateResolveSelect($trigger);
        var $select = resolved.$select;
        var $form = resolved.$form;
        var id = String(control.id);
        var name = control.name || ('#' + id);
        if (!$select.length) {
            return;
        }
        if ($select.find('option[value="' + id + '"]').length === 0) {
            $select.append($('<option>', { value: id, text: name, title: name }));
        }
        if (typeof $select.multiselect === 'function') {
            if (!$select.data('multiselect') && typeof window.initMitigationControlSelects === 'function') {
                window.initMitigationControlSelects($form);
            }
            try {
                $select.multiselect('select', [id]);
                $select.multiselect('refresh');
            } catch (e) {
                $select.find('option[value="' + id + '"]').prop('selected', true);
            }
        } else {
            $select.find('option[value="' + id + '"]').prop('selected', true);
        }
        $select.trigger('change');
        if (typeof window.mitigationCeSyncFromSelect === 'function' && $form.length) {
            window.mitigationCeSyncFromSelect($form[0]);
        }
    }

    function quickCreateSubmit($trigger, payload) {
        ensureQuickCreateModalMount();
        var $submit = $('#ce-quick-create-submit');
        $submit.prop('disabled', true);
        quickCreateShowError('');
        $.ajax({
            url: BASE_URL + '/api/controls/quick_create',
            type: 'POST',
            data: quickCreateAjaxData(payload),
            dataType: 'json',
            headers: quickCreateAjaxHeaders(),
            success: function (res) {
                $submit.prop('disabled', false);
                if (res && res.success && res.control) {
                    quickCreateAppendAndSelect($trigger, res.control);
                    quickCreateHideModal();
                    if (window.CONTROL_LIFECYCLE_ENABLED === true) {
                        mitigationCeShowQuickCreateLifecycleBanner(res.control);
                    } else if (typeof showAlertFromMessage === 'function') {
                        showAlertFromMessage('Control created.', true);
                    }
                    return;
                }
                if (res && res.error === 'duplicate' && res.suggestions) {
                    quickCreateRenderDupList(res.suggestions);
                    quickCreateShowError(res.message || 'Duplicate control name.');
                    return;
                }
                quickCreateShowError((res && res.message) || 'Could not create control.');
            },
            error: function (xhr) {
                $submit.prop('disabled', false);
                if (typeof retryCSRF === 'function' && retryCSRF(xhr, this)) {
                    return;
                }
                var res = xhr.responseJSON || {};
                if (res.error === 'duplicate' && res.suggestions) {
                    quickCreateRenderDupList(res.suggestions);
                }
                quickCreateShowError(res.message || (window.MITIGATION_CE_LANG && window.MITIGATION_CE_LANG.controlQuickCreateNetworkError) || 'Request failed.');
            }
        });
    }

    $(document).on('click', '.btn-quick-create-control:not(:disabled)', function () {
        var ctx = $(this).data('link-context') || 'current';
        var $modal = ensureQuickCreateModalMount();
        if (!$modal.length) {
            return;
        }
        $modal.data('trigger-btn', $(this));
        var $form = $('#ce-quick-create-control-form');
        if ($form.length && $form[0]) {
            $form[0].reset();
        }
        $('#quick_force_create').val('0');
        if (window.CONTROL_LIFECYCLE_ENABLED === true) {
            quickCreateSyncDe('');
            $('#quick_de_input').val('');
            $('#quick_de_percent').text('—');
        } else {
            quickCreateSyncDe(0.5);
        }
        quickCreateHideDup();
        quickCreateShowError('');
        if (ctx === 'planned') {
            $('#quick_link_planned').prop('checked', true);
        } else {
            $('#quick_link_current').prop('checked', true);
        }
        quickCreateShowModal();
        setTimeout(function () {
            $('#quick_control_name').trigger('focus');
        }, 200);
    });

    $(document).on('shown.bs.modal', '#ceQuickCreateControlModal', function () {
        $('#quick_control_name').trigger('focus');
    });

    $(document).on('input', '#quick_de_slider', function () {
        quickCreateSyncDe($(this).val());
    });
    $(document).on('input', '#quick_de_input', function () {
        quickCreateSyncDe($(this).val());
    });

    $(document).on('input', '#quick_control_name', function () {
        var q = $(this).val();
        clearTimeout(quickCreateDupTimer);
        quickCreateDupTimer = setTimeout(function () {
            quickCreateSearchDup(q);
        }, 300);
    });

    $(document).on('click', '.ce-quick-create-pick', function () {
        var id = parseInt($(this).data('id'), 10);
        var item = quickCreateLastSuggestions.filter(function (s) { return parseInt(s.id, 10) === id; })[0];
        if (!item) {
            return;
        }
        var $trigger = $('#ceQuickCreateControlModal').data('trigger-btn') || $('.btn-quick-create-control').first();
        quickCreateAppendAndSelect($trigger, item);
        quickCreateHideModal();
    });

    $(document).on('click', '.ce-quick-create-use-existing', function () {
        var first = quickCreateLastSuggestions[0];
        if (!first) {
            return;
        }
        var $trigger = $('#ceQuickCreateControlModal').data('trigger-btn') || $('.btn-quick-create-control').first();
        quickCreateAppendAndSelect($trigger, first);
        quickCreateHideModal();
    });

    $(document).on('click', '.ce-quick-create-anyway', function () {
        $('#quick_force_create').val('1');
        quickCreateHandleSubmit();
    });

    function quickCreateHandleSubmit() {
        ensureQuickCreateModalMount();
        var $trigger = $('#ceQuickCreateControlModal').data('trigger-btn') || $('.btn-quick-create-control').first();
        var name = $.trim($('#quick_control_name').val());
        if (!name) {
            quickCreateShowError('Control name is required.');
            $('#quick_control_name').trigger('focus');
            return;
        }
        var de = quickCreateClampDe($('#quick_de_input').val());
        if (window.CONTROL_LIFECYCLE_ENABLED !== true) {
            if (de === null || de < 0 || de > 1) {
                quickCreateShowError('Design Effectiveness must be between 0 and 1.');
                $('#quick_de_input').trigger('focus');
                return;
            }
        } else if (de !== null && (de < 0 || de > 1)) {
            quickCreateShowError('Design Effectiveness must be between 0 and 1.');
            $('#quick_de_input').trigger('focus');
            return;
        }
        var payload = {
            name: name,
            control_owner: parseInt($('#quick_control_owner').val(), 10) || 0,
            link_context: $('#ceQuickCreateControlModal input[name=link_context]:checked').val() || 'current',
            force_create: $('#quick_force_create').val() === '1'
        };
        if (de !== null) {
            payload.design_effectiveness = de;
        }
        quickCreateSubmit($trigger, payload);
    }

    $(document).on('click', '#ce-quick-create-submit', function (e) {
        e.preventDefault();
        e.stopPropagation();
        quickCreateHandleSubmit();
    });

    $(document).on('submit', '#ce-quick-create-control-form', function (event) {
        event.preventDefault();
        event.stopPropagation();
        quickCreateHandleSubmit();
    });

})(jQuery);
