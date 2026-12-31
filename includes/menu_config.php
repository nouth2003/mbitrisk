<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * RBAC Menu Configuration
 * Centralized menu structure with role-based access control
 */

return [
    [
        'key' => 'Governance',
        'label' => 'Governance',
        'icon' => 'fa-gavel',
        'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR'],
        'children' => [
            [
                'key' => 'DefineControlFrameworks',
                'label' => 'DefineControlFrameworks',
                'icon' => 'fa-sitemap',
                'url' => '../governance/index.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ],
            [
                'key' => 'DocumentProgram',
                'label' => 'DocumentProgram',
                'icon' => 'fa-book',
                'url' => '../governance/documentation.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ],
            [
                'key' => 'DocumentExceptions',
                'label' => 'DocumentExceptions',
                'icon' => 'fa-exclamation-triangle',
                'url' => '../governance/document_exceptions.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ],
            [
                'key' => 'ReviewCycles',
                'label' => 'ReviewCycles',
                'icon' => 'fa-clipboard-check',
                'url' => '../governance/review_cycles.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD']
            ]
        ]
    ],
    [
        'key' => 'RiskManagement',
        'label' => 'RiskManagement',
        'icon' => 'fa-shield-alt',
        'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR'],
        'children' => [
            [
                'key' => 'SubmitYourRisks',
                'label' => 'SubmitYourRisks',
                'icon' => 'fa-plus-circle',
                'url' => '../management/index.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ],
            [
                'key' => 'PlanYourMitigations',
                'label' => 'PlanYourMitigations',
                'icon' => 'fa-tasks',
                'url' => '../management/my_plan_mitigations.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ],
            [
                'key' => 'MyReviewRisksRegularly',
                'label' => 'MyReviewRisksRegularly',
                'icon' => 'fa-calendar-check',
                'url' => '../management/my_review_risks.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ],
            [
                'key' => 'PerformManagementReviews',
                'label' => 'PerformManagementReviews',
                'icon' => 'fa-user-check',
                'url' => '../management/my_management_review.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ]
        ]
    ],
    [
        'key' => 'MyReporting',
        'label' => 'MyReporting',
        'icon' => 'fa-chart-bar',
        'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR'],
        'children' => [
            [
                'key' => 'MyOverview',
                'label' => 'MyOverview',
                'icon' => 'fa-eye',
                'url' => '../reports/index.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ],
            [
                'key' => 'MyDynamicRiskReport',
                'label' => 'MyDynamicRiskReport',
                'icon' => 'fa-table',
                'url' => '../reports/dynamic_my_risk_report.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ],
            [
                'key' => 'MyHigh',
                'label' => 'MyHigh',
                'icon' => 'fa-calendar-check',
                'url' => '../reports/my_high.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ],
            [
                'key' => 'ClosedRisksByDate',
                'label' => 'ClosedRisksByDate',
                'icon' => 'fa-calendar-times',
                'url' => '../reports/my_closed_by_date.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ],
            [
                'key' => 'AllOpenRisksNeedingReview',
                'label' => 'AllOpenRisksNeedingReview',
                'icon' => 'fa-bell',
                'url' => '../reports/my_review_needed.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ],
            [
                'key' => 'MyMitigationsByDate',
                'label' => 'MyMitigationsByDate',
                'icon' => 'fa-clipboard-check',
                'url' => '../reports/my_mitigations_by_date.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ],
            [
                'key' => 'OpenRisksByTeam',
                'label' => 'OpenRisksByTeam',
                'icon' => 'fa-users',
                'url' => '../reports/risks_open_by_team.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ],
            [
                'key' => 'ViewAllRisks',
                'label' => 'ViewAllRisks',
                'icon' => 'fa-folder-open',
                'url' => '../reports/view_all_risk.php',
                'roles' => ['ADMIN', 'RISK_MANAGER', 'RISK_SUPERVISOR', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'RISK_COORDINATOR']
            ]
        ]
    ],
    [
        'key' => 'ReportingAdmin',
        'label' => 'ReportingAdmin',
        'icon' => 'fa-chart-line',
        'roles' => ['ADMIN', 'RISK_MANAGER'],
        'children' => [
            [
                'key' => 'Reporting_RiskManagement',
                'label' => 'RiskManagement',
                'icon' => 'fa-shield-alt',
                'url' => 'javascript:void(0)',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'Overview',
                'label' => 'Overview',
                'icon' => 'fa-eye',
                'url' => '../reports/admin_index.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'RiskDashboard',
                'label' => 'RiskDashboard',
                'icon' => 'fa-tachometer-alt',
                'url' => '../reports/dashboard.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'Reporting_PortfolioRiskStrategy',
                'label' => 'PortfolioRiskStrategyTitle',
                'icon' => 'fa-bullseye',
                'url' => '../reports/portfolio_risk_strategy.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'Reporting_PortfolioUncertainty',
                'label' => 'CEPortfolioUncertaintyTitle',
                'icon' => 'fa-dice',
                'url' => '../reports/portfolio_uncertainty.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'RiskAppetiteReport',
                'label' => 'RiskAppetiteReport',
                'icon' => 'fa-balance-scale',
                'url' => '../reports/risk_appetite.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'RiskTrend',
                'label' => 'RiskTrend',
                'icon' => 'fa-chart-line',
                'url' => '../reports/trend.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'DynamicRiskReport',
                'label' => 'DynamicRiskReport',
                'icon' => 'fa-table',
                'url' => '../reports/dynamic_risk_report.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'GraphicalRiskAnalysis',
                'label' => 'GraphicalRiskAnalysis',
                'icon' => 'fa-chart-pie',
                'url' => '../reports/graphical_risk_analysis.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'ConnectivityVisualizer',
                'label' => 'ConnectivityVisualizer',
                'icon' => 'fa-project-diagram',
                'url' => '../reports/connectivity_visualizer.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'RiskAverageOverTime',
                'label' => 'RiskAverageOverTime',
                'icon' => 'fa-chart-area',
                'url' => '../reports/risk_average_baseline_metric.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'LikelihoodImpact',
                'label' => 'LikelihoodImpact',
                'icon' => 'fa-th',
                'url' => '../reports/likelihood_impact.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'RiskAdvice',
                'label' => 'RiskAdvice',
                'icon' => 'fa-lightbulb',
                'url' => '../reports/riskadvice.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'RisksAndAssets',
                'label' => 'RisksAndAssets',
                'icon' => 'fa-server',
                'url' => '../reports/risks_and_assets.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'RisksAndControls',
                'label' => 'RisksAndControls',
                'icon' => 'fa-sliders-h',
                'url' => '../reports/risks_and_controls.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'RisksAndIssues',
                'label' => 'RisksAndIssues',
                'icon' => 'fa-bug',
                'url' => '../reports/risks_and_issues.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'AllOpenRisksNeedingReview_Admin',
                'label' => 'AllOpenRisksNeedingReview',
                'icon' => 'fa-bell',
                'url' => '../reports/review_needed.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'AllOpenRisksByTeamByLevel',
                'label' => 'AllOpenRisksByTeamByLevel',
                'icon' => 'fa-users',
                'url' => '../reports/risks_open_by_team.php?id=true&risk_status=true&subject=true&calculated_risk=true&submission_date=true&team=true&mitigation_planned=true&management_review=true&owner=true',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'HighRiskReport',
                'label' => 'HighRiskReport',
                'icon' => 'fa-exclamation-circle',
                'url' => '../reports/high.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'SubmittedRisksByDate',
                'label' => 'SubmittedRisksByDate',
                'icon' => 'fa-calendar-alt',
                'url' => '../reports/submitted_by_date.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'MitigationsByDate',
                'label' => 'MitigationsByDate',
                'icon' => 'fa-clipboard-check',
                'url' => '../reports/mitigations_by_date.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'ManagementReviewsByDate',
                'label' => 'ManagementReviewsByDate',
                'icon' => 'fa-user-check',
                'url' => '../reports/mgmt_reviews_by_date.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'ClosedRisksByDate_Admin',
                'label' => 'ClosedRisksByDate',
                'icon' => 'fa-calendar-times',
                'url' => '../reports/closed_by_date.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'CurrentRiskComments',
                'label' => 'CurrentRiskComments',
                'icon' => 'fa-comments',
                'url' => '../reports/recent_commented.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'DynamicAuditReport',
                'label' => 'DynamicAuditReport',
                'icon' => 'fa-file-alt',
                'url' => '../reports/dynamic_audit_report.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'AuditTimeline',
                'label' => 'AuditTimeline',
                'icon' => 'fa-project-diagram',
                'url' => '../reports/audit_timeline.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ],
            [
                'key' => 'ControlGapAnalysis',
                'label' => 'ControlGapAnalysis',
                'icon' => 'fa-chart-pie',
                'url' => '../reports/control_gap_analysis.php',
                'roles' => ['ADMIN', 'RISK_MANAGER']
            ]
        ]
    ],
    [
        'key' => 'Configure',
        'label' => 'Configure',
        'icon' => 'fa-cog',
        'roles' => ['ADMIN'],
        'children' => [
            [
                'key' => 'Settings',
                'label' => 'Settings',
                'icon' => 'fa-sliders-h',
                'url' => '../admin/index.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'RiskAndThreatCatalog',
                'label' => 'RiskAndThreatCatalog',
                'icon' => 'fa-book',
                'url' => '../admin/risk_catalog.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'ConfigureRiskFormula',
                'label' => 'ConfigureRiskFormula',
                'icon' => 'fa-calculator',
                'url' => '../admin/configure_risk_formula.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'ConfigureReviewSettings',
                'label' => 'ConfigureReviewSettings',
                'icon' => 'fa-user-cog',
                'url' => '../admin/review_settings.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'AddAndRemoveValues',
                'label' => 'AddAndRemoveValues',
                'icon' => 'fa-list',
                'url' => '../admin/add_remove_values.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'ConfigureTeamLeaderDirectors',
                'label' => 'ConfigureTeamLeaderDirectors',
                'icon' => 'fa-users-cog',
                'url' => '../governance/manage_leaders.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'ConfigureCenter',
                'label' => 'ConfigureCenter',
                'icon' => 'fa-users-cog',
                'url' => '../admin/centers.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'OrganizationManagement',
                'label' => 'OrganizationManagement',
                'icon' => 'fa-sitemap',
                'url' => '../admin/organizational_hierarchy.php',
                'roles' => ['ADMIN'],
                'extra' => 'organizational_hierarchy_extra'
            ],
            [
                'key' => 'RoleManagement',
                'label' => 'RoleManagement',
                'icon' => 'fa-user-tag',
                'url' => '../admin/role_management.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'UserManagement',
                'label' => 'UserManagement',
                'icon' => 'fa-users-cog',
                'url' => '../admin/user_management.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'UserScopeManagement',
                'label' => 'UserScopeManagement',
                'icon' => 'fa-globe',
                'url' => '../admin/user_scope_management.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'SoDViolationsReport',
                'label' => 'SoDViolationsReport',
                'icon' => 'fa-shield-alt',
                'url' => '../admin/sod_violations_report.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'RedefineNamingConventions',
                'label' => 'RedefineNamingConventions',
                'icon' => 'fa-i-cursor',
                'url' => '../admin/custom_names.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'AssetValuation',
                'label' => 'AssetValuation',
                'icon' => 'fa-dollar-sign',
                'url' => '../admin/assetvaluation.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'DeleteRisks',
                'label' => 'DeleteRisks',
                'icon' => 'fa-trash',
                'url' => '../admin/delete_risks.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'DeleteISOControls',
                'label' => 'DeleteISOControls',
                'icon' => 'fa-trash',
                'url' => '../admin/delete_iso_controls.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'ImportCEControls',
                'label' => 'ImportControls',
                'icon' => 'fa-file-import',
                'url' => '../admin/import_controls.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'ImportRisks',
                'label' => 'ImportRisks',
                'icon' => 'fa-trash',
                'url' => '../governance/all_risks.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'DeleteReviewCycles',
                'label' => 'DeleteReviewCycles',
                'icon' => 'fa-trash',
                'url' => '../governance/delete_all_review_cycles.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'AuditTrail',
                'label' => 'AuditTrail',
                'icon' => 'fa-history',
                'url' => '../admin/audit_trail.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'ImportExport',
                'label' => 'ImportExport',
                'icon' => 'fa-file-import',
                'url' => '../admin/importexport.php',
                'roles' => ['ADMIN'],
                'extra' => 'import_export_extra'
            ],
            [
                'key' => 'ActiveAssessments',
                'label' => 'ActiveAssessments',
                'icon' => 'fa-clipboard-check',
                'url' => '../admin/active_assessments.php',
                'roles' => ['ADMIN'],
                'extra' => 'assessments_extra'
            ],
            [
                'key' => 'HealthCheck',
                'label' => 'HealthCheck',
                'icon' => 'fa-heartbeat',
                'url' => '../admin/health_check.php',
                'roles' => ['ADMIN']
            ],
            [
                'key' => 'About',
                'label' => 'About',
                'icon' => 'fa-info-circle',
                'url' => '../admin/about.php',
                'roles' => ['ADMIN']
            ]
        ]
    ]
];
