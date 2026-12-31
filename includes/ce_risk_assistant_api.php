<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_risk_assistant.php';

/**
 * Portfolio priority API payload.
 *
 * @return array<string, mixed>
 */
function ce_assistant_portfolio_priority_api(?int $limit = 10): array
{
    return [
        'portfolio_priority' => get_portfolio_risk_priority($limit ?? 10),
        'generated_at' => date('c'),
    ];
}

/**
 * Single-risk assistant API (extends P3 api block).
 *
 * @param array<string, mixed>|false $scores
 * @return array<string, mixed>|false
 */
function ce_assistant_risk_api($scores)
{
    if ($scores === false || !is_array($scores)) {
        return false;
    }

    return [
        'risk_id' => (int) ($scores['risk_id'] ?? 0),
        'control_recommendations' => (array) ($scores['control_recommendations'] ?? []),
        'ai_explain' => function_exists('ce_risk_ai_explain_as_text')
            ? ce_risk_ai_explain_as_text($scores['ai_explain'] ?? '')
            : (is_string($scores['ai_explain'] ?? '') ? $scores['ai_explain'] : ''),
        'trend' => (array) ($scores['trend'] ?? []),
        'smart_advice' => (array) ($scores['smart_advice'] ?? []),
        'simulation' => null,
        'SoA' => (array) ($scores['SoA'] ?? []),
        'control_gaps' => (array) ($scores['control_gaps'] ?? []),
        'evidence' => (array) ($scores['evidence'] ?? []),
        'audit_readiness' => (array) ($scores['audit_readiness'] ?? []),
        'compliance_alerts' => (array) ($scores['compliance_alerts'] ?? []),
        'audit_advice' => (array) ($scores['audit_advice'] ?? []),
    ];
}

/**
 * @return array<string, mixed>
 */
function ce_compliance_portfolio_api(?int $limit = 10): array
{
    if (!function_exists('ce_compliance_portfolio_summary')) {
        require_once __DIR__ . '/ce_compliance_intelligence.php';
    }

    return ce_compliance_portfolio_summary($limit);
}
