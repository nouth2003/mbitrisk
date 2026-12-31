<?php

declare(strict_types=1);

/**
 * Phase 3F — risk treatment decision dashboard tests.
 *
 * Run: docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/ai_risk_treatment_dashboard_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_ai/bootstrap.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_risk_treatment_dashboard.php';

function artd_assert(bool $cond, string $label): void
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
function artd_sample_input(bool $aligned = true): array
{
    $recommendation = $aligned
        ? [
            'recommended_action' => 'enhance_control',
            'target_control_id' => 99710,
            'confidence' => 0.82,
            'reasoning' => 'Control is Pareto-optimal with low effectiveness.',
        ]
        : [
            'recommended_action' => 'monitor',
            'target_control_id' => 0,
            'confidence' => 0.45,
            'reasoning' => 'Insufficient data to recommend aggressive treatment.',
        ];

    return [
        'risk' => [
            'risk_id' => 99701,
            'risk_name' => 'Executive Dashboard Test Risk',
            'inherent_risk_score' => 16.0,
            'residual_risk_score' => 12.0,
        ],
        'recommendation' => $recommendation,
        'simulation' => [
            'baseline' => ['risk_score' => 12.0],
            'scenarios' => [
                [
                    'action' => 'enhance_control',
                    'target_control_id' => 99710,
                    'before' => ['risk_score' => 12.0],
                    'after' => ['risk_score' => 9.5],
                    'impact' => ['risk_reduction_absolute' => 2.5, 'risk_reduction_percent' => 20.83],
                    'confidence' => 0.80,
                ],
                [
                    'action' => 'add_control',
                    'target_control_id' => 99711,
                    'before' => ['risk_score' => 12.0],
                    'after' => ['risk_score' => 10.2],
                    'impact' => ['risk_reduction_absolute' => 1.8, 'risk_reduction_percent' => 15.0],
                    'confidence' => 0.65,
                ],
                [
                    'action' => 'transfer_risk',
                    'target_control_id' => 0,
                    'before' => ['risk_score' => 12.0],
                    'after' => ['risk_score' => 9.0],
                    'impact' => ['risk_reduction_absolute' => 3.0, 'risk_reduction_percent' => 25.0],
                    'confidence' => 0.72,
                ],
                [
                    'action' => 'accept_risk',
                    'target_control_id' => 0,
                    'before' => ['risk_score' => 12.0],
                    'after' => ['risk_score' => 12.0],
                    'impact' => ['risk_reduction_absolute' => 0.0, 'risk_reduction_percent' => 0.0],
                    'confidence' => 0.90,
                ],
                [
                    'action' => 'monitor',
                    'target_control_id' => 0,
                    'before' => ['risk_score' => 12.0],
                    'after' => ['risk_score' => 11.9],
                    'impact' => ['risk_reduction_absolute' => 0.1, 'risk_reduction_percent' => 0.83],
                    'confidence' => 0.75,
                ],
            ],
            'ranking' => [
                'best_scenario' => ['action' => 'enhance_control', 'target_control_id' => 99710],
                'most_efficient' => ['action' => 'transfer_risk', 'target_control_id' => 0],
                'safest' => ['action' => 'accept_risk', 'target_control_id' => 0],
            ],
        ],
    ];
}

update_setting('ai_risk_treatment_dashboard_enabled', '1');

artd_assert(class_exists('RiskTreatmentDashboardService'), 'Test1: dashboard service exists');

$aligned = RiskTreatmentDashboardService::build(artd_sample_input(true));
artd_assert($aligned['summary']['current_risk_score'] === 12.0, 'Test2: summary current risk');
artd_assert($aligned['summary']['best_possible_risk_score'] === 9.0, 'Test2: summary best possible');
artd_assert($aligned['recommendation_panel']['alignment']['is_best'] === true, 'Test2: recommendation aligns with best');
artd_assert($aligned['top_scenarios']['best']['after_risk_score'] === 9.5, 'Test2: top best scenario per ranking');
artd_assert(count($aligned['scenarios']) === 5, 'Test2: all scenarios listed');
artd_assert($aligned['flags']['recommendation_mismatch'] === false, 'Test2: no mismatch when aligned');

$mismatch = RiskTreatmentDashboardService::build(artd_sample_input(false));
artd_assert($mismatch['flags']['recommendation_mismatch'] === true, 'Test3: mismatch when monitor vs best');
artd_assert($mismatch['flags']['low_confidence'] === true, 'Test3: low confidence flag');
artd_assert(count($mismatch['insights']['key_messages']) > 0, 'Test3: insights generated');

$fallback = RiskTreatmentDashboardService::fallbackPayload(99799);
artd_assert($fallback['summary'] === null, 'Test4: fallback summary null');
artd_assert($fallback['scenarios'] === [], 'Test4: fallback empty scenarios');

$apiPayload = ce_ai_format_risk_treatment_dashboard_response($aligned);
artd_assert($apiPayload['status'] === 'ok', 'Test5: API status ok');
artd_assert(isset($apiPayload['recommendation_panel']['alignment']), 'Test5: API has alignment');

update_setting('ai_decision_log_enabled', '1');
$beforeCount = 0;
if (function_exists('table_exists') && (bool) table_exists('decision_log')) {
    $db = db_open();
    $beforeCount = (int) $db->query('SELECT COUNT(*) FROM decision_log WHERE decision_type = "risk_treatment_dashboard_generated"')->fetchColumn();
    db_close($db);
}
RiskTreatmentDashboardService::logDashboard(99701, $aligned);
if (function_exists('table_exists') && (bool) table_exists('decision_log')) {
    $db = db_open();
    $afterCount = (int) $db->query('SELECT COUNT(*) FROM decision_log WHERE decision_type = "risk_treatment_dashboard_generated"')->fetchColumn();
    db_close($db);
    artd_assert($afterCount === $beforeCount + 1, 'Test6: dashboard decision log entry');
}

update_setting('ai_risk_treatment_dashboard_enabled', '0');
artd_assert(!ce_ai_risk_treatment_dashboard_enabled(), 'Test7: feature flag disabled');

echo "\nAll risk treatment dashboard tests passed.\n";
