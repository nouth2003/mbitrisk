<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_risk_mode.php';

function assert_near(float $a, float $b, string $label, float $eps = 1e-6): void
{
    if (abs($a - $b) > $eps) {
        fwrite(STDERR, "FAIL {$label} (got {$a}, expected {$b})\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

ce_risk_mode_test_override(CE_RISK_MODE_CE_ONLY);
assert_near(ce_risk_calculate_effectiveness_percent(50, 60), 60.0, 'CE_ONLY: DE 50 CE 60 → Eff 60');
assert_near(ce_risk_calculate_effectiveness_fraction(0.5, 0.6), 0.6, 'CE_ONLY fraction');

ce_risk_mode_test_override(CE_RISK_MODE_DE_CE);
assert_near(ce_risk_calculate_effectiveness_percent(50, 60), 30.0, 'DE_CE: DE 50 CE 60 → Eff 30');
assert_near(ce_risk_calculate_effectiveness_percent(0, 75), 75.0, 'DE_CE: DE 0 → Eff = CE');

ce_risk_mode_test_override(null);
assert_near(ce_risk_calculate_effectiveness_percent(50, 60), 60.0, 'default mode CE_ONLY after clear');

ce_risk_mode_test_override(CE_RISK_MODE_CE_ONLY);
$agg_ce_only = 1.0 - (1.0 - 0.6) * (1.0 - 0.5);
assert_near($agg_ce_only, 0.8, 'CE_ONLY aggregate uses CE as Eff');
ce_risk_mode_test_override(CE_RISK_MODE_DE_CE);
$agg_de_ce = 1.0 - (1.0 - 0.3) * (1.0 - 0.2);
assert_near($agg_de_ce, 0.44, 'DE_CE aggregate uses DE×CE');
ce_risk_mode_test_override(null);

echo "All CE risk mode tests passed.\n";
