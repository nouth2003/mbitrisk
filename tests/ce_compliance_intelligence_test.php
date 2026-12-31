<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
require_once dirname(__DIR__) . '/includes/ce_compliance_intelligence.php';
require_once dirname(__DIR__) . '/includes/ce_control_evidence.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_near(float $a, float $b, string $label, float $eps = 0.02): void
{
    if (abs($a - $b) > $eps) {
        fwrite(STDERR, "FAIL {$label} (got {$a}, expected {$b})\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

$base_scores = [
    'risk_id' => 1718,
    'internal_id' => 718,
    'inherent' => ['L' => 4, 'I' => 5, 'score' => 20],
    'current' => ['score' => 6],
    'target' => ['score' => 6],
    'audit' => ['CE_current_L' => 0.5, 'CE_current_I' => 0.5],
    'control_recommendations' => [
        [
            'control_id' => 'A.8.16',
            'name' => 'Monitoring activities',
            'priority' => 'high',
            'reason' => 'Likelihood dominant',
            'expected_effect' => ['CE_L' => 0.15, 'CE_I' => 0.05],
        ],
    ],
    'controls' => ['current' => [], 'current_count' => 0],
    'trend' => ['direction' => 'stable'],
];

// P — SoA correctness
$soa = ce_compliance_build_soa($base_scores, ['category' => 'network cyber']);
assert_true($soa !== [], 'P: SoA non-empty');
$found = false;
foreach ($soa as $row) {
    if (($row['control_id'] ?? '') === 'A.8.16') {
        $found = true;
        assert_true(!empty($row['applicable']), 'P: A.8.16 applicable');
        assert_true(empty($row['implemented']), 'P: A.8.16 not implemented without controls');
    }
}
assert_true($found, 'P: SoA includes recommended A.8.16');

// Q — gap detection
$base_scores['SoA'] = $soa;
$gaps = ce_compliance_build_control_gaps($base_scores);
assert_true($gaps !== [], 'Q: gaps detected');
assert_true(($gaps[0]['gap_type'] ?? '') === 'missing', 'Q: gap type missing');

// R — audit score calculation
$soa_impl = [
    ['applicable' => true, 'implemented' => true, 'effectiveness' => 0.8],
    ['applicable' => true, 'implemented' => false, 'effectiveness' => 0.0],
];
$ev_valid = [
    ['status' => 'valid'],
    ['status' => 'valid'],
    ['status' => 'missing'],
];
$audit = ce_compliance_calculate_audit_readiness($soa_impl, $ev_valid);
assert_true($audit['score'] > 0 && $audit['score'] <= 100, 'R: audit score in range');
assert_true($audit['gaps'] === 1, 'R: one implementation gap');

// S — evidence expiration logic
assert_true(ce_evidence_resolve_status('2026-01-01', '2020-01-01') === 'expired', 'S: expired');
assert_true(ce_evidence_resolve_status('2026-06-01', '2027-06-01') === 'valid', 'S: valid');
assert_true(ce_evidence_resolve_status('', null) === 'missing', 'S: missing');

// T — compliance alerts
$alerts = ce_compliance_build_alerts(
    array_merge($base_scores, ['SoA' => $soa]),
    [['control_id' => 'A.8.16', 'status' => 'expired']],
    $gaps
);
$types = array_column($alerts, 'type');
assert_true(in_array('expired_evidence', $types, true), 'T: expired evidence alert');
assert_true(in_array('missing_control', $types, true) || in_array('control_without_evidence', $types, true), 'T: control/evidence alert');

$enriched = ce_compliance_enrich_scores($base_scores);
assert_true(isset($enriched['SoA']) && isset($enriched['audit_readiness']) && isset($enriched['audit_advice']), 'P5 enrich keys');

echo "All compliance intelligence tests passed.\n";
