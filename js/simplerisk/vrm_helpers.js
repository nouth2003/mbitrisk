/**
 * Shared VRM UI helpers (DataTables + risk level / score cells).
 * Loaded via CUSTOM:vrm_helpers.js — depends on jQuery for DataTables pages only.
 */
(function (global) {
    'use strict';

    var VrmRiskUi = {
        levelInfo: function (label) {
            var map = {
                'Very Low': { num: 1, text: 'Rất thấp' },
                Low: { num: 2, text: 'Thấp' },
                Medium: { num: 3, text: 'Trung bình' },
                High: { num: 4, text: 'Cao' },
                'Very High': { num: 5, text: 'Rất cao' }
            };
            return map[label] || null;
        },

        /** Risk score color from window.RISK_COLOR_CONFIG bands (SSOT: config/risk_colors.php). */
        colorByScore25: function (score) {
            var n = parseFloat(score);
            if (isNaN(n) || n <= 0) {
                return '#6c757d';
            }
            var cfg = (typeof global !== 'undefined' && global.RISK_COLOR_CONFIG) ? global.RISK_COLOR_CONFIG : null;
            if (cfg && Array.isArray(cfg.bands) && cfg.bands.length) {
                var color = cfg.bands[0].color || '#6c757d';
                for (var i = 0; i < cfg.bands.length; i++) {
                    if (n >= cfg.bands[i].min) {
                        color = cfg.bands[i].color;
                    }
                }
                return color;
            }
            var map = (typeof global !== 'undefined' && global.RISK_COLOR_MAP) ? global.RISK_COLOR_MAP : {};
            if (n <= 5) return map.low || '#6c757d';
            if (n <= 10) return map.medium || '#6c757d';
            if (n >= 12) return map.very_high || map.high || '#6c757d';
            return map.high || '#6c757d';
        },

        pointBox: function (score, tip, decimals) {
            var n = parseFloat(score);
            if (isNaN(n) || n <= 0) {
                return '<span class="text-muted">—</span>';
            }
            var text = decimals === 1 ? n.toFixed(1) : (n % 1 === 0 ? n.toFixed(0) : n.toFixed(1));
            var color = VrmRiskUi.colorByScore25(n);
            return '<span title="' + tip + '" style="display:inline-block;min-width:42px;padding:2px 6px;text-align:center;color:#000;background:' + color + ';border:1px solid #000;border-radius:4px;font-weight:600;font-size:12px;">' + text + '</span>';
        },

        levelCell: function (label) {
            var info = VrmRiskUi.levelInfo(label);
            if (!info) {
                return '<span class="text-muted">Not Set</span>';
            }
            return '<div class="d-flex flex-column justify-content-center align-items-center gap-1 text-center">' +
                '<span>' + info.text + '</span>' +
                VrmRiskUi.pointBox(info.num, 'Thang điểm mức độ 1-5', 0) +
                '</div>';
        },

        riskFmtRaw25: function (score) {
            var n = score == null ? NaN : parseFloat(score);
            if (isNaN(n) || n <= 0) {
                return '<span class="text-muted">—</span>';
            }
            return n.toFixed(n % 1 === 0 ? 0 : 1);
        },

        riskLabelByScore25: function (score) {
            var n = parseFloat(score);
            if (isNaN(n) || n <= 0) {
                return 'Chưa đánh giá';
            }
            if (n <= 5) {
                return 'Thấp';
            }
            if (n <= 10) {
                return 'Trung bình';
            }
            return 'Cao';
        },

        riskBadgeRaw25: function (score) {
            var n = score == null ? NaN : parseFloat(score);
            if (isNaN(n) || n <= 0) {
                return '<span class="text-muted">—</span>';
            }
            var label = VrmRiskUi.riskLabelByScore25(n);
            return '<div class="d-flex flex-column justify-content-center align-items-center gap-1 text-center">' +
                '<span>' + label + '</span>' +
                VrmRiskUi.pointBox(n, 'Risk Score (1-25 scale)', 1) +
                '</div>';
        },

        /** Row field numeric score (inherent_risk_score / residual_risk_score). */
        riskCellFromItem: function (item, key) {
            var v = item[key];
            var n = typeof v === 'number' ? v : parseFloat(v);
            if (isNaN(n) || n <= 0) {
                return '<span class="text-muted">—</span>';
            }
            return '<div class="d-flex flex-column justify-content-center align-items-center gap-1 text-center">' +
                '<span>' + VrmRiskUi.riskLabelByScore25(n) + '</span>' +
                VrmRiskUi.pointBox(n, 'Risk Score (L × I, 1-25 scale)', 1) +
                '</div>';
        },

        // Legacy aliases (call sites unchanged)
        colorByScore10: function (score) { return VrmRiskUi.colorByScore25(score); },
        riskFmtNorm10: function (score) { return VrmRiskUi.riskFmtRaw25(score); },
        riskLabelByScore10: function (score) { return VrmRiskUi.riskLabelByScore25(score); },
        riskBadgeNorm10: function (score) { return VrmRiskUi.riskBadgeRaw25(score); },

        escapeHtml: function (str) {
            if (str == null || str === '') return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }
    };

    function vrmDtAjaxDataSrc(json) {
        if (json && json.success && Array.isArray(json.data)) {
            return json.data;
        }
        return [];
    }

    global.VrmRiskUi = VrmRiskUi;
    global.vrmDtAjaxDataSrc = vrmDtAjaxDataSrc;
})(typeof window !== 'undefined' ? window : this);
