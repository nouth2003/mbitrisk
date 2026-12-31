<?php

declare(strict_types=1);

/**
 * Target Risk Calculation Summary — Phase 4: Target CE (not OCE_L/OCE_I).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_target_ras_summary_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';

if (!isset($escaper) || !is_object($escaper)) {
    $escaper = new class {
        public function escapeHtml($s): string
        {
            return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    };
}

$lang = [
    'TargetEffectiveness' => 'Target Effectiveness',
    'TargetEffectivenessLikelihood' => 'Target Effectiveness (Likelihood)',
    'TargetEffectivenessImpact' => 'Target Effectiveness (Impact)',
    'TargetCeAggregatedTooltip' => 'Aggregated effectiveness of planned controls for this risk dimension.',
    'TargetManualOverrideExplainer' => 'Target Likelihood/Impact is manually overridden and is NOT calculated from Target Effectiveness. The CE values below are informational only.',
    'TargetRiskPlannedControlsNote' => 'Target Residual keeps Current controls and adds Planned controls (same control uses Planned CE).',
    'CurrentRisk' => 'Current Risk',
    'TargetRisk' => 'Target Risk',
    'TargetPlanning' => 'Target planning',
    'ChangeSummary' => 'Change Summary',
    'CurrentToTargetRisk' => 'Current Risk → Target Risk',
    'Likelihood' => 'Likelihood',
    'Impact' => 'Impact',
    'Score' => 'Score',
    'RiskLevel' => 'Risk Level',
    'RiskNoChange' => 'No change',
    'RiskAssessmentPoint' => 'point',
    'RiskAssessmentPoints' => 'points',
    'RiskAssessmentLevel' => 'level',
    'RiskAssessmentLevels' => 'levels',
    // Intentionally stale — UI must strip OCE_* even if old keys present.
    'OperationalEffectivenessL' => 'Operational effectiveness — Likelihood (OCE_L)',
    'OperationalEffectivenessI' => 'Operational effectiveness — Impact (OCE_I)',
];

require_once $root . '/includes/ce_mitigation_controls_ui.php';

$failures = 0;

function ras_assert(bool $ok, string $msg): void
{
    global $failures;
    if ($ok) {
        echo "PASS {$msg}\n";

        return;
    }
    $failures++;
    echo "FAIL {$msg}\n";
}

$scores = [
    'risk_id' => 1,
    'inherent' => ['L' => 5, 'I' => 5, 'score' => 25, 'level' => 'Very High', 'score_color' => '#c00', 'level_color' => '#c00'],
    'current' => ['L' => 3, 'I' => 3, 'score' => 9, 'level' => 'Medium', 'score_color' => '#fa0', 'level_color' => '#fa0', 'CE_L' => 0.4, 'CE_I' => 0.4],
    'target' => ['L' => 2, 'I' => 2, 'score' => 4, 'level' => 'Low', 'score_color' => '#0a0', 'level_color' => '#0a0', 'CE_L' => 0.55, 'CE_I' => 0.45],
    'CE_L_target' => 0.55,
    'CE_I_target' => 0.45,
    'ce' => [
        'current' => ['L' => 0.4, 'I' => 0.4],
        'target' => ['L' => 0.55, 'I' => 0.45],
    ],
    'ce_pipeline' => [
        'CE_L_target' => 0.55,
        'CE_I_target' => 0.45,
    ],
    // Noise: must not be shown / preferred over CE_L_target
    'de' => ['current' => 0.9, 'target' => 0.8],
];

$ctrl = ce_risk_assessment_summary_controls_target($scores);
ras_assert(abs((float) $ctrl['ce_l'] - 0.55) < 1e-9, 'T1 binds CE_L_target');
ras_assert(abs((float) $ctrl['ce_i'] - 0.45) < 1e-9, 'T1 binds CE_I_target');
ras_assert(abs((float) $ctrl['ce_l_target'] - 0.55) < 1e-9, 'T1 ce_l_target alias');
ras_assert((float) $ctrl['de'] === 0.0, 'T1 DE not used for Target summary');

// Prefer top-level CE_L_target over stale ce.target
$scores_pref = $scores;
$scores_pref['ce']['target']['L'] = 0.11;
$scores_pref['CE_L_target'] = 0.77;
$ctrl2 = ce_risk_assessment_summary_controls_target($scores_pref);
ras_assert(abs((float) $ctrl2['ce_l'] - 0.77) < 1e-9, 'T2 prefers scores.CE_L_target over ce.target.L');

// Empty planned mirrors Current CE via CE_L_target fields
$scores_mirror = $scores;
$scores_mirror['CE_L_target'] = 0.4;
$scores_mirror['CE_I_target'] = 0.4;
$ctrl3 = ce_risk_assessment_summary_controls_target($scores_mirror);
ras_assert(abs((float) $ctrl3['ce_l'] - 0.4) < 1e-9, 'T3 empty-planned still exposes CE_L_target');

ob_start();
ce_render_risk_assessment_summary($scores, 'current_target', ['show_title' => false]);
$html = (string) ob_get_clean();

ras_assert($html !== '', 'T4 summary HTML rendered');
ras_assert(!str_contains($html, 'OCE_L'), 'T4 no OCE_L in Calculation Summary');
ras_assert(!str_contains($html, 'OCE_I'), 'T4 no OCE_I in Calculation Summary');
ras_assert(!preg_match('/\bOCE\b/', $html), 'T4 no standalone OCE at risk-level summary');
ras_assert(str_contains($html, 'Target Effectiveness (Likelihood)'), 'T4 Target CE L label');
ras_assert(str_contains($html, 'Target Effectiveness (Impact)'), 'T4 Target CE I label');
ras_assert(!str_contains($html, 'Target Likelihood = Inherent'), 'T4 no L formula text');
ras_assert(!str_contains($html, 'Target Impact = Inherent'), 'T4 no I formula text');
ras_assert(!str_contains($html, 'From Target CE:'), 'T4 no From Target CE ordinals');
ras_assert(!str_contains($html, 'No planned controls'), 'T4 no mirrors-current note');
ras_assert(str_contains($html, 'Based on planned controls'), 'T4 planned-controls notification');
ras_assert(str_contains($html, 'ras-target-planned-note'), 'T4 planned note is alert notification');
ras_assert(str_contains($html, '55.0%') || str_contains($html, '55%'), 'T4 Target CE_L as percent');
ras_assert(str_contains($html, '45.0%') || str_contains($html, '45%'), 'T4 Target CE_I as percent');
ras_assert(str_contains($html, 'Aggregated effectiveness of planned controls'), 'T4 tooltip present');

// T5 — manual override: Likelihood drop must not be attributed to Target CE
$scores_ov = $scores;
$scores_ov['policy']['manual_override_target'] = true;
$scores_ov['target']['source'] = 'manual_override_target';
$scores_ov['target']['L'] = 1;
$scores_ov['target']['I'] = 1;
$scores_ov['target']['score'] = 1;
$scores_ov['controls'] = ['planned_count' => 0];
$scores_ov['ce']['target']['control_count'] = 0;
$scores_ov['ce']['target']['source'] = 'mirrors_current_no_planned';
ob_start();
ce_render_risk_assessment_summary($scores_ov, 'current_target', ['show_title' => false]);
$html_ov = (string) ob_get_clean();
ras_assert(str_contains($html_ov, 'manually overridden') || str_contains($html_ov, 'ras-target-override-banner'), 'T5 override banner');
ras_assert(str_contains($html_ov, 'NOT calculated from Target Effectiveness') || str_contains($html_ov, 'informational only'), 'T5 CE not driving L');
ras_assert(!str_contains($html_ov, 'From Target CE:'), 'T5 no CE-derived ordinals');
ras_assert(str_contains($html_ov, 'Based on planned controls'), 'T5 still shows planned-controls notification');

echo $failures === 0 ? "\nAll Target RAS summary tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
