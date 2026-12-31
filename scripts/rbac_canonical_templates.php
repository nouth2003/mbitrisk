<?php

/**
 * Canonical role → permission key templates (catalog `permissions.key` values).
 *
 * Logical names like view_risks are resolved via `permission_aliases`.
 *
 * @return array{
 *   permission_aliases: array<string, list<string>>,
 *   templates: array<string, list<string>|string>,
 *   role_extensions: array<string, list<string>>,
 *   normalization_targets: list<string>,
 *   protected_roles: list<string>
 * }
 */
return [
    /**
     * Map logical / legacy template keys to catalog keys (first match wins at migration time).
     */
    'permission_aliases' => [
        'view_risks' => ['view_risk', 'risk.view', 'riskmanagement'],
        'risk.create' => ['risk.create', 'submit_risks'],
        'approve_risk' => ['approve_risk', 'approve_level1', 'approve_level2', 'risk.approve'],
        'risk.review' => ['risk.review', 'review_risk', 'review_risks'],
        'risk.assign' => ['risk.assign', 'assign_user'],
        'risk.edit' => ['risk.edit', 'modify_risks', 'edit_risk'],
    ],

    'protected_roles' => [
        'GLOBAL_ADMIN',
        'RISK_OWNER',
        'USER',
    ],

    'normalization_targets' => [
        'RISK_MANAGER',
        'TEAM_LEAD',
        'CENTER_DIRECTOR',
        'RISK_TEAM',
        'RISK_REVIEWER_L1',
        'RISK_APPROVER_L2',
    ],

    'templates' => [
        'GLOBAL_ADMIN' => ['*'],

        'RISK_MANAGER' => [
            'view_all_risks',
            'view_risks',
            'modify_risks',
            'risk.create',
            'risk.assign',
            'risk.review',
            'approve_risk',
            'risk_reporting',
            'reporting.view',
            'risk.list',
            'risk.dashboard',
            'comment_risk_management',
            'plan_mitigations',
            'close_risks',
            'risk_execution_limited',
        ],

        'CENTER_DIRECTOR' => [
            'view_all_risks',
            'view_risks',
            'modify_risks',
            'risk.review',
            'approve_risk',
            'risk_reporting',
            'reporting.view',
            'risk.list',
            'risk.dashboard',
            'comment_risk_management',
            'submit_risks',
            'plan_mitigations',
            'close_risks',
            'risk_execution_limited',
        ],

        'TEAM_LEAD' => [
            'view_risks',
            'modify_risks',
            'risk.assign',
            'risk.review',
            'approve_risk',
            'risk.list',
            'comment_risk_management',
            'submit_risks',
            'plan_mitigations',
            'risk_execution_limited',
        ],

        'RISK_TEAM' => [
            'view_all_risks',
            'view_risks',
            'modify_risks',
            'risk.create',
            'risk.assign',
            'risk.review',
            'approve_risk',
            'risk_reporting',
            'reporting.view',
            'risk.list',
            'comment_risk_management',
            'plan_mitigations',
            'close_risks',
            'risk_execution_limited',
            'thirdparty.template.view',
            'thirdparty.templateset.view',
            'thirdparty.report.view',
            'thirdparty.audit.view',
        ],

        'AUDITOR' => [
            'view_all_risks',
            'view_risk',
            'risk.view',
            'comment_risk_management',
            'reporting.view',
            'risk_reporting',
            'risk.list',
            'risk.dashboard',
            'governance.audit',
            'governance.view',
            'governance.reports',
        ],

        'REVIEWER' => [
            'view_all_risks',
            'view_risks',
            'comment_risk_management',
            'risk.review',
            'risk.list',
            'riskmanagement',
        ],

        'RISK_OWNER' => [
            'view_risks',
            'modify_risks',
            'risk.create',
            'comment_risk_management',
            'risk.list',
            'risk.dashboard',
            'plan_mitigations',
            'close_risks',
            'risk_execution_limited',
        ],

        'USER' => [
            'view_risks',
            'risk.create',
            'risk.list',
        ],
    ],

    /**
     * Extra catalog keys merged onto alias-resolved base template.
     */
    'role_extensions' => [
        'RISK_REVIEWER_L1' => [
            'approve_level1',
            'risk.approve.level1',
        ],
        'RISK_APPROVER_L2' => [
            'approve_level2',
            'risk.approve.level2',
        ],
    ],
];
