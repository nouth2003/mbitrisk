<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_governance.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

$ranges = ce_governance_level_ranges();
assert_true(isset($ranges[4]['min']) && $ranges[4]['max'] > $ranges[4]['min'], 'level 4 range');

$sev = ce_governance_deviation_severity(0.03);
assert_true($sev === CE_GOV_SEVERITY_OK, 'deviation 3% OK');

$sev2 = ce_governance_deviation_severity(0.10);
assert_true($sev2 === CE_GOV_SEVERITY_WARNING, 'deviation 10% warning');

$sev3 = ce_governance_deviation_severity(0.20);
assert_true($sev3 === CE_GOV_SEVERITY_APPROVAL, 'deviation 20% approval');

$assess = ce_governance_assess_raw_input([
    'effectiveness_likelihood' => 72,
    'ce_level_l' => 4,
], 'likelihood');
assert_true(abs($assess['deviation'] - 0.02) < 1e-6, '72% vs level 4 standard 70% → 2% deviation');
assert_true($assess['in_range'] === true, '72% in level 4 band');

$assess_bad = ce_governance_assess_raw_input([
    'effectiveness_likelihood' => 10,
    'ce_level_l' => 5,
], 'likelihood');
assert_true($assess_bad['in_range'] === false, '10% out of level 5 band');

$limits = ce_governance_role_deviation_limits();
assert_true($limits[CE_GOV_ROLE_USER] <= $limits[CE_GOV_ROLE_RISK_OWNER], 'user limit <= risk_owner');

echo "All CE governance logic tests passed.\n";
