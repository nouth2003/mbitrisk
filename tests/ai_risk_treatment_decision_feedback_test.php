<?php

declare(strict_types=1);

/**
 * Phase 3G — risk treatment decision feedback tests.
 *
 * Run: docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/ai_risk_treatment_decision_feedback_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_ai/bootstrap.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_risk_treatment_decision_feedback.php';

function artf_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

/**
 * @return array<string, mixed>
 */
function artf_sample_input(bool $withOutcome = true): array
{
    $input = [
        'risk' => [
            'risk_id' => 99801,
            'risk_name' => 'Feedback Test Risk',
        ],
        'decision' => [
            'selected_action' => 'enhance_control',
            'target_control_id' => 99810,
            'decision_maker' => 'risk.owner@example.com',
            'timestamp' => '2026-07-13T12:00:00Z',
        ],
        'recommendation' => [
            'recommended_action' => 'monitor',
            'target_control_id' => 0,
            'confidence' => 0.85,
        ],
        'simulation' => [
            'expected_after_risk_score' => 10.0,
            'expected_reduction_percent' => 16.67,
        ],
        'best_scenario' => [
            'action' => 'enhance_control',
            'target_control_id' => 99810,
        ],
    ];

    if ($withOutcome) {
        $input['actual_outcome'] = [
            'after_risk_score' => 9.2,
            'measured_at' => '2026-08-01T09:00:00Z',
        ];
    }

    return $input;
}

update_setting('ai_risk_treatment_decision_feedback_enabled', '1');

artf_assert(class_exists('RiskTreatmentDecisionFeedbackService'), 'Test1: feedback service exists');

$complete = RiskTreatmentDecisionFeedbackService::evaluate(artf_sample_input(true));
artf_assert($complete['alignment']['matches_recommendation'] === false, 'Test2: recommendation mismatch detected');
artf_assert($complete['alignment']['matches_best_scenario'] === true, 'Test2: matches best scenario');
artf_assert($complete['performance']['status'] === 'better_than_expected', 'Test2: better than expected');
artf_assert($complete['flags']['recommendation_ignored'] === true, 'Test2: recommendation ignored flag');
artf_assert($complete['flags']['overperformed'] === true, 'Test2: overperformed flag');
artf_assert($complete['decision_quality']['score'] > 0.5, 'Test2: quality score computed');

$aligned = RiskTreatmentDecisionFeedbackService::evaluate(array_merge(artf_sample_input(true), [
    'recommendation' => [
        'recommended_action' => 'enhance_control',
        'target_control_id' => 99810,
        'confidence' => 0.82,
    ],
    'actual_outcome' => [
        'after_risk_score' => 10.1,
        'measured_at' => '2026-08-01T09:00:00Z',
    ],
]));
artf_assert($aligned['alignment']['matches_recommendation'] === true, 'Test3: aligned recommendation');
artf_assert($aligned['performance']['status'] === 'as_expected', 'Test3: as expected within tolerance');

$incomplete = RiskTreatmentDecisionFeedbackService::evaluate(artf_sample_input(false));
artf_assert($incomplete['performance']['status'] === 'unknown', 'Test4: unknown performance without outcome');
artf_assert($incomplete['flags']['insufficient_data'] === true, 'Test4: insufficient data flag');
artf_assert($incomplete['decision_quality']['score'] === 0.0, 'Test4: zero quality without outcome');

$worse = RiskTreatmentDecisionFeedbackService::evaluate(array_merge(artf_sample_input(true), [
    'actual_outcome' => ['after_risk_score' => 12.5, 'measured_at' => '2026-08-01T09:00:00Z'],
]));
artf_assert($worse['performance']['status'] === 'worse_than_expected', 'Test5: worse than expected');
artf_assert($worse['flags']['underperformed'] === true, 'Test5: underperformed flag');
artf_assert($worse['learning_signals']['should_review_model'] === true, 'Test5: model review signal');

$apiPayload = ce_ai_format_risk_treatment_decision_feedback_response($complete);
artf_assert($apiPayload['status'] === 'ok', 'Test6: API status ok');
artf_assert(isset($apiPayload['learning_signals']['notes']), 'Test6: learning signals present');

update_setting('ai_decision_log_enabled', '1');
$beforeCount = 0;
if (function_exists('table_exists') && (bool) table_exists('decision_log')) {
    $db = db_open();
    $beforeCount = (int) $db->query('SELECT COUNT(*) FROM decision_log WHERE decision_type = "risk_treatment_decision_feedback"')->fetchColumn();
    db_close($db);
}
RiskTreatmentDecisionFeedbackService::logFeedback(99801, $complete, $complete['decision_summary']);
if (function_exists('table_exists') && (bool) table_exists('decision_log')) {
    $db = db_open();
    $afterCount = (int) $db->query('SELECT COUNT(*) FROM decision_log WHERE decision_type = "risk_treatment_decision_feedback"')->fetchColumn();
    db_close($db);
    artf_assert($afterCount === $beforeCount + 1, 'Test7: decision log entry created');
}

update_setting('ai_risk_treatment_decision_feedback_enabled', '0');
artf_assert(!ce_ai_risk_treatment_decision_feedback_enabled(), 'Test8: feature flag disabled');

echo "\nAll risk treatment decision feedback tests passed.\n";

// --- Calibration layer (Phase 3G extension) ---

update_setting('ai_risk_treatment_calibration_enabled', '1');
DecisionFeedbackHistoryService::ensureSchema();

artf_assert(RiskTreatmentCalibrationService::getGlobalConfidenceFactor() === 1.0, 'Test9: factor 1.0 with no history');

$seedRows = [
    ['matches_rec' => true, 'under' => false, 'delta' => 1.0, 'quality' => 0.85],
    ['matches_rec' => true, 'under' => false, 'delta' => -2.0, 'quality' => 0.90],
    ['matches_rec' => true, 'under' => false, 'delta' => 0.5, 'quality' => 0.88],
    ['matches_rec' => true, 'under' => false, 'delta' => -1.0, 'quality' => 0.92],
];
foreach ($seedRows as $i => $seed) {
    $feedback = RiskTreatmentDecisionFeedbackService::evaluate(array_merge(artf_sample_input(true), [
        'actual_outcome' => ['after_risk_score' => 9.0 + $seed['delta'], 'measured_at' => '2026-08-01T09:00:00Z'],
    ]));
    $feedback['alignment']['matches_recommendation'] = $seed['matches_rec'];
    $feedback['flags']['underperformed'] = $seed['under'];
    $feedback['decision_quality']['score'] = $seed['quality'];
    DecisionFeedbackHistoryService::record(99800 + $i, $feedback, artf_sample_input(true));
}

$goodFactor = RiskTreatmentCalibrationService::getGlobalConfidenceFactor();
artf_assert($goodFactor >= 1.0 && $goodFactor <= 1.2, 'Test10: high accuracy increases factor within bounds');

$adjusted = RiskTreatmentCalibrationService::applyToConfidence(0.80, 'enhance_control', 99810);
artf_assert($adjusted >= 0.0 && $adjusted <= 1.0, 'Test10: adjusted confidence stays in range');

$patterns = DecisionPatternDetector::detect(DecisionFeedbackHistoryService::getRecent(50));
artf_assert(is_array($patterns), 'Test11: pattern detector returns array');

$insights = RiskTreatmentCalibrationService::getInsightsPayload();
artf_assert(isset($insights['summary']['total_decisions']), 'Test12: insights summary');
artf_assert(isset($insights['calibration']['global_confidence_factor']), 'Test12: insights calibration');

$extremeStats = [
    'sample_count' => 10,
    'accuracy_rate' => 0.2,
    'alignment_rate' => 0.3,
    'avg_delta_pct' => 15.0,
    'delta_variance' => 20.0,
    'underperform_rate' => 0.6,
    'avg_quality_score' => 0.4,
];
$lowFactor = RiskTreatmentCalibrationService::computeFactorFromStats($extremeStats);
artf_assert($lowFactor >= 0.7 && $lowFactor <= 1.2, 'Test13: stability bounds under bad stats');

$highStats = [
    'sample_count' => 10,
    'accuracy_rate' => 0.9,
    'alignment_rate' => 0.85,
    'avg_delta_pct' => 1.0,
    'delta_variance' => 2.0,
    'underperform_rate' => 0.05,
    'avg_quality_score' => 0.9,
];
$highFactor = RiskTreatmentCalibrationService::computeFactorFromStats($highStats);
artf_assert($highFactor >= 0.7 && $highFactor <= 1.2, 'Test13: stability bounds under good stats');

update_setting('ai_risk_treatment_calibration_enabled', '0');
artf_assert(RiskTreatmentCalibrationService::getGlobalConfidenceFactor() === 1.0, 'Test14: disabled calibration is neutral');

echo "\nAll risk treatment calibration tests passed.\n";
