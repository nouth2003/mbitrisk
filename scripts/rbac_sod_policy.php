<?php

/**
 * Governance SoD policy — incompatible role combinations for continuous monitoring.
 *
 * @return list<array{name:string, deny_roles:list<list<string>>, severity:string}>
 */
return [
    [
        'name' => 'Owner cannot approve own risk',
        'deny_roles' => [
            ['RISK_OWNER', 'RISK_APPROVER_L2'],
        ],
        'severity' => 'CRITICAL',
    ],
    [
        'name' => 'Owner cannot be L1 reviewer',
        'deny_roles' => [
            ['RISK_OWNER', 'RISK_REVIEWER_L1'],
        ],
        'severity' => 'CRITICAL',
    ],
    [
        'name' => 'Auditor independence',
        'deny_roles' => [
            ['AUDITOR', 'RISK_MANAGER'],
        ],
        'severity' => 'CRITICAL',
    ],
    [
        'name' => 'Admin separation',
        'deny_roles' => [
            ['USER', 'GLOBAL_ADMIN'],
        ],
        'severity' => 'CRITICAL',
    ],
    [
        'name' => 'Auditor vs operational owner',
        'deny_roles' => [
            ['AUDITOR', 'RISK_OWNER'],
        ],
        'severity' => 'HIGH',
    ],
    [
        'name' => 'Auditor vs team lead',
        'deny_roles' => [
            ['AUDITOR', 'TEAM_LEAD'],
        ],
        'severity' => 'HIGH',
    ],
];
