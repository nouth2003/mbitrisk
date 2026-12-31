/* Deprecated — risk scores are server-authoritative via get_risk_scores() / hydrate-panel. */
(function (global) {
    'use strict';

    function deprecatedCompute() {
        if (global.console && typeof global.console.warn === 'function') {
            global.console.warn(
                '[CeRiskEngine] Client-side risk calculation is disabled. Use server hydrate API for scores.'
            );
        }
        return { current: null, target: null };
    }

    var api = {
        cePercentToFraction: function () { return 0; },
        ceSnapToLevel: function () { return 1; },
        computeRisk: deprecatedCompute,
        syncRisk: deprecatedCompute,
        lockDerivedField: function () {},
    };

    global.CeRiskEngine = api;
    global.ceComputeRisk = deprecatedCompute;
    global.ceSyncRisk = deprecatedCompute;
}(typeof window !== 'undefined' ? window : this));
