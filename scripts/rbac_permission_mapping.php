<?php

/**
 * Maps Role Capability Policy actions to SimpleRisk permission catalog keys.
 *
 * Keys are lowercase catalog `permissions.key` values (before alias normalization).
 *
 * @return array{
 *   capability_permissions: array<string, list<string>>,
 *   scope_view_permissions: array<string, list<string>>,
 *   drift_ignore: list<string>,
 *   admin_wildcard: list<string>
 * }
 */
return [
    /**
     * Capability → permission keys that grant the capability (any match = granted).
     */
    'capability_permissions' => [
        'risk.view' => [
            'viewrisks',
            'view_risk',
            'risk.view',
            'riskmanagement',
            'risk.list',
        ],
        'risk.edit' => [
            'modify_risks',
            'edit_risk',
            'risk.edit',
            'updaterisks',
        ],
        'risk.delete' => [
            'delete_risk',
            'risk.delete',
            'delete_risks',
        ],
        'risk.approve' => [
            'approve_risk',
            'approve_level1',
            'approve_level2',
            'risk.approve',
            'risk.approve.level1',
            'risk.approve.level2',
            'review_cycle_approve',
            'review_risk',
            'review_risks',
            'risk.review',
        ],
        'risk.create' => [
            'submit_risks',
            'risk.create',
            'risk.submit',
        ],
        'risk.comment' => [
            'comment_risk_management',
            'comment_compliance',
        ],
    ],

    /**
     * Org-wide read permission — effective scope is enforced by role_scopes in runtime RBAC.
     * Audit treats this as GLOBAL only when assigned to OWNED-only roles (SoD / scope escalation).
     */
    'view_all_permission_keys' => [
        'view_all_risks',
        'view_all_risk',
        'risk.view_all',
    ],

    /**
     * Legacy scope buckets (reserved for future module capabilities).
     */
    'scope_view_permissions' => [
        'GLOBAL' => [],
        'CENTER' => [],
        'TEAM' => [],
        'OWNED' => [
            'viewrisks',
            'view_risk',
            'risk.view',
            'riskmanagement',
        ],
    ],

    /**
     * Permissions that imply GLOBAL edit (org-wide modify) — CRITICAL on OWNED/TEAM-only roles.
     */
    'global_edit_signals' => [
        'modify_all_risks',
        'system_admin',
    ],

    /**
     * Module/menu keys that do not imply capability drift on their own.
     */
    'drift_ignore' => [
        'access',
        'risk_execution',
        'risk_execution_limited',
        'risk_governance',
        'risk_reporting',
        'reporting.view',
        'risk.dashboard',
        'risk.list',
        'plan_mitigations',
        'close_risks',
        'accept_mitigation',
        'asset',
        'asset.view',
        'asset.update',
    ],

    /** Admin roles implicitly hold all capabilities. */
    'admin_wildcard' => [
        'GLOBAL_ADMIN',
        'SYSTEM_ADMIN',
        'ADMIN',
    ],
];
