<?php

/**
 * Role slug aliases for template normalization and capability policy lookup.
 *
 * Keys and values are uppercase canonical slugs.
 *
 * @return array<string, string>
 */
return [
    'RISK_REVIEWER_L1' => 'REVIEWER',
    'RISK_APPROVER_L2' => 'REVIEWER',
    'DEPARTMENT_HEAD' => 'TEAM_LEAD',
    'RISK_ANALYST' => 'RISK_TEAM',
    'BR_RISK_TEAM' => 'RISK_TEAM',
    'SYSTEM_ADMIN' => 'GLOBAL_ADMIN',
    'ADMIN' => 'GLOBAL_ADMIN',
];
