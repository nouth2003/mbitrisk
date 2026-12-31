<?php

/**
 * Role Capability Policy — expected business responsibilities per role slug.
 *
 * Scope values: GLOBAL | CENTER | TEAM | OWNED | false (denied)
 * Action values: scope string, true (allowed without scope escalation), or false (denied)
 *
 * @return array{
 *   policies: array<string, array<string, array<string, string|bool>>>,
 *   role_aliases: array<string, string>,
 *   sod: array<string, array{forbidden_actions: list<string>, forbidden_permissions: list<string>, description: string}>
 * }
 */
return [
    'policies' => [
        'GLOBAL_ADMIN' => [
            'risk' => [
                'view' => 'GLOBAL',
                'edit' => 'GLOBAL',
                'delete' => 'GLOBAL',
                'approve' => 'GLOBAL',
                'create' => true,
                'comment' => true,
            ],
        ],
        'RISK_MANAGER' => [
            'risk' => [
                'view' => 'GLOBAL',
                'edit' => 'TEAM',
                'delete' => false,
                'approve' => 'TEAM',
                'create' => true,
                'comment' => true,
            ],
        ],
        'CENTER_DIRECTOR' => [
            'risk' => [
                'view' => 'CENTER',
                'edit' => 'CENTER',
                'delete' => false,
                'approve' => 'CENTER',
                'create' => true,
                'comment' => true,
            ],
        ],
        'TEAM_LEAD' => [
            'risk' => [
                'view' => 'TEAM',
                'edit' => 'TEAM',
                'delete' => false,
                'approve' => 'TEAM',
                'create' => true,
                'comment' => true,
            ],
        ],
        'RISK_COORDINATOR' => [
            'risk' => [
                'view' => 'TEAM',
                'edit' => 'TEAM',
                'delete' => false,
                'approve' => false,
                'create' => true,
                'comment' => true,
            ],
        ],
        'RISK_TEAM' => [
            'risk' => [
                'view' => 'TEAM',
                'edit' => 'TEAM',
                'delete' => false,
                'approve' => 'TEAM',
                'create' => true,
                'comment' => true,
            ],
        ],
        'AUDITOR' => [
            'risk' => [
                'view' => 'GLOBAL',
                'edit' => false,
                'delete' => false,
                'approve' => false,
                'create' => false,
                'comment' => true,
            ],
        ],
        'REVIEWER' => [
            'risk' => [
                'view' => 'GLOBAL',
                'edit' => false,
                'delete' => false,
                'approve' => true,
                'create' => false,
                'comment' => true,
            ],
        ],
        'RISK_MGMT_VIEWER' => [
            'risk' => [
                'view' => 'GLOBAL',
                'edit' => false,
                'delete' => false,
                'approve' => false,
                'create' => false,
                'comment' => false,
            ],
        ],
        'RISK_OWNER' => [
            'risk' => [
                'view' => 'OWNED',
                'edit' => 'OWNED',
                'delete' => false,
                'approve' => false,
                'create' => true,
                'comment' => true,
            ],
        ],
        'USER' => [
            'risk' => [
                'view' => 'OWNED',
                'edit' => false,
                'delete' => false,
                'approve' => false,
                'create' => true,
                'comment' => false,
            ],
        ],
        'ASSET_OWNER' => [
            'risk' => [
                'view' => 'OWNED',
                'edit' => false,
                'delete' => false,
                'approve' => false,
                'create' => false,
                'comment' => false,
            ],
        ],
    ],

    /**
     * Map DB role slugs to canonical policy keys when no dedicated policy exists.
     */
    'role_aliases' => (static function (): array {
        $aliases = require __DIR__ . '/rbac_role_aliases.php';

        return array_merge($aliases, [
            'RISK_SUPERVISOR' => 'RISK_MGMT_VIEWER',
        ]);
    })(),

    /**
     * Separation-of-duty: forbidden capabilities / permission keys per role (CRITICAL if violated).
     */
    'sod' => [
        'AUDITOR' => [
            'description' => 'Read-only oversight — no write or approve on operational risks',
            'forbidden_actions' => ['edit', 'delete', 'approve', 'create'],
            'forbidden_permissions' => ['modify_risks', 'delete_risks', 'approve_risk', 'submit_risks', 'manage_roles'],
        ],
        'RISK_OWNER' => [
            'description' => 'Owned-risk stewardship — no org-wide view or approval authority',
            'forbidden_actions' => ['approve'],
            'forbidden_permissions' => ['view_all_risks', 'approve_risk', 'approve_level1', 'approve_level2', 'manage_roles', 'system_admin'],
        ],
        'USER' => [
            'description' => 'Minimal submitter — no broad read or write on others\' risks',
            'forbidden_actions' => ['edit', 'delete', 'approve'],
            'forbidden_permissions' => ['view_all_risks', 'modify_risks', 'delete_risks', 'manage_roles'],
        ],
        'REVIEWER' => [
            'description' => 'Approval workflow — read broadly but must not modify risk records',
            'forbidden_actions' => ['edit', 'delete'],
            'forbidden_permissions' => ['modify_risks', 'delete_risks', 'manage_roles'],
        ],
        'RISK_MGMT_VIEWER' => [
            'description' => 'Read-only reporting persona',
            'forbidden_actions' => ['edit', 'delete', 'approve', 'create'],
            'forbidden_permissions' => ['modify_risks', 'delete_risks', 'submit_risks', 'manage_roles'],
        ],
    ],
];
