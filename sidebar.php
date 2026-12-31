<?php
require_once(realpath(__DIR__ . '/header.php'));
require_once(realpath(__DIR__ . '/includes/sidebar_visibility.php'));
require_once(realpath(__DIR__ . '/includes/risk_approval.php'));
$sidebar_uid = (int) ($_SESSION['uid'] ?? 0);
$pending_approval_count = risk_approval_columns_ready()
    ? get_user_pending_approval_count($sidebar_uid)
    : 0;

$show_full_configure = can_show_sidebar_menu('configure', $sidebar_uid);
$show_org_controls_menu = can_show_sidebar_menu('configure_organization_controls', $sidebar_uid);

$sidebar_show_risk_management = can_show_sidebar_menu('risk_management', $sidebar_uid)
    || can_show_sidebar_menu('pending_approvals', $sidebar_uid);

// GOV-CM-03: Control Management visibility driven strictly by cm.catalog.view (decoupled from legacy governance)
$sidebar_show_governance = can_show_sidebar_menu('governance', $sidebar_uid);
$sidebar_show_control_management = can_show_sidebar_menu('control_management', $sidebar_uid);
if (isset($_SERVER['SCRIPT_NAME']) && strpos((string) $_SERVER['SCRIPT_NAME'], '/control-management/') !== false) {
    $active_sidebar_menu = 'Governance';
    $active_sidebar_submenu = 'ControlManagement';
}
?>
<aside class="left-sidebar" data-sidebarbg="skin5">
    <!-- Sidebar scroll-->
    <div class="scroll-sidebar">
        <!-- Sidebar navigation-->
        <nav class="sidebar-nav">
            <ul id="sidebarnav">
    <?php if ($sidebar_show_governance || $sidebar_show_control_management): ?>
                <li class="sidebar-item <?= (in_array($active_sidebar_menu, ['Governance', 'ReviewCycleManagement'], true))?'selected':''; ?>">
                    <a class="sidebar-link has-arrow waves-effect waves-dark <?= (in_array($active_sidebar_menu, ['Governance', 'ReviewCycleManagement'], true))?'active':''?>" href="javascript:void(0)" aria-expanded="false">
                        <i class="fas fa-gavel"></i>
                        <span class="hide-menu"><?=  $escaper->escapeHtml($lang['Governance']);?></span>
                    </a>
                    <ul aria-expanded="false" class="collapse first-level <?= (in_array($active_sidebar_menu, ['Governance', 'ReviewCycleManagement'], true))?'in':''; ?>">
                        <?php if ($sidebar_show_governance): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu =='index')?'active':''; ?>">
                            <a href="../governance/index.php" class="sidebar-link">
                                <i class="fas fa-sitemap"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['DefineControlFrameworks']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'ISOControlLibrary')?'active':''; ?>">
                            <a href="../governance/ce_control_library.php" class="sidebar-link">
                                <i class="fas fa-list"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ISOControlLibrary']);?></span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if ($sidebar_show_control_management): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'ControlManagement')?'active':''; ?>">
                            <a href="../control-management/index.php" class="sidebar-link">
                                <i class="fas fa-shield-alt"></i>
                                <span class="hide-menu ps-4">Control Management</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if ($sidebar_show_governance): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'DocumentProgram')?'active':''; ?>">
                            <a href="../governance/documentation.php" class="sidebar-link">
                                <i class="fas fa-book"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['DocumentProgram']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item  <?= ($active_sidebar_submenu == 'DocumentExceptions')?'active':''; ?>">
                            <a href="../governance/document_exceptions.php" class="sidebar-link">
                                <i class="fas fa-exclamation-triangle"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['DocumentExceptions']);?></span>
                            </a>
                        </li>
    <?php if (can_show_sidebar_menu('review_cycle_management', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'ReviewCycles')?'active':''; ?>">
                            <a href="../governance/review_cycles.php" class="sidebar-link">
                                <i class="fas fa-clipboard-check"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ReviewCycles']);?></span>
                            </a>
                        </li>
    <?php endif; ?>
                        <?php endif; ?>
                    </ul>
                </li>
    <?php endif; ?>
    <?php if ($sidebar_show_risk_management): ?>
                <li class="sidebar-item  <?= ($active_sidebar_menu =="RiskManagement")?'selected':''; ?>">
                    <a class="sidebar-link has-arrow waves-effect waves-dark <?= ($active_sidebar_menu =="RiskManagement")?'active':''?>" href="javascript:void(0)" aria-expanded="false">
                        <i class="fas fa-shield-alt"></i>
                        <span class="hide-menu"><?= $escaper->escapeHtml($lang['RiskManagement']);?></span>
                    </a>
                    <ul aria-expanded="false" class="collapse first-level <?= ($active_sidebar_menu =='RiskManagement')?'in':''; ?>">
    <?php if (can_show_sidebar_menu('risk_submit', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'SubmitYourRisks')?'active':''; ?>">
                            <a href="../management/index.php" class="sidebar-link">
                                <i class="fas fa-plus-circle"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['SubmitYourRisks']);?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('risk_plan_mitigations', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'PlanYourMitigations')?'active':''; ?>">
                            <a href="../management/my_plan_mitigations.php" class="sidebar-link">
                                <i class="fas fa-tasks"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['PlanYourMitigations']);?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('risk_review_risks', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'MyReviewRisksRegularly')?'active':''; ?>">
                            <a href="../management/my_review_risks.php" class="sidebar-link">
                                <i class="fas fa-calendar-check"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['MyReviewRisksRegularly']);?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('risk_management_review', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'PerformManagementReviews')?'active':''; ?>">
                            <a href="../management/my_management_review.php" class="sidebar-link">
                                <i class="fas fa-user-check"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['PerformManagementReviews']);?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('pending_approvals', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'PendingApprovals')?'active':''; ?>">
                            <a href="../risk/pending_approvals.php" class="sidebar-link">
                                <i class="fas fa-check-circle"></i>
                                <span class="hide-menu ps-4"><?php
                            $pending_label = $lang['PendingApprovals'] ?? 'Pending Approvals';
                            if ($pending_approval_count > 0) {
                                $pending_label .= ' (' . $pending_approval_count . ')';
                            }
                            echo $escaper->escapeHtml($pending_label);
                        ?></span>
                            </a>
                        </li>
    <?php endif; ?>
                    </ul>
                </li>
    <?php endif; ?>

    <?php if (sidebar_vrm_section_visible($sidebar_uid)): ?>
                <li class="sidebar-item  <?= ($active_sidebar_menu =="VendorRiskManagement")?'selected':''; ?>">
                    <a class="sidebar-link has-arrow waves-effect waves-dark <?= ($active_sidebar_menu =="VendorRiskManagement")?'active':''?>" href="javascript:void(0)" aria-expanded="false">
                        <i class="fas fa-building"></i>
                        <span class="hide-menu"><?= $escaper->escapeHtml($lang['VendorRiskManagement'] ?? 'Vendor Risk Management') ?></span>
                    </a>
                    <ul aria-expanded="false" class="collapse first-level <?= ($active_sidebar_menu =='VendorRiskManagement')?'in':''; ?>">
    <?php if (can_show_sidebar_menu('vrm_vendors', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'VRMVendors')?'active':''; ?>">
                            <a href="../vrm/vendors.php" class="sidebar-link">
                                <i class="fas fa-building"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['VRMVendors'] ?? 'Vendors & Assessments') ?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('vrm_approval', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'VRMApproval')?'active':''; ?>">
                            <a href="../vrm/approval_workflow.php" class="sidebar-link">
                                <i class="fas fa-user-check"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['VRMApproval'] ?? 'Approval Workflow') ?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('vrm_templates', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'VRMTemplates')?'active':''; ?>">
                            <a href="../vrm/vendor_risk_templates.php" class="sidebar-link">
                                <i class="fas fa-clipboard-list"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['VRMTemplates'] ?? 'Risk Templates') ?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('vrm_template_sets', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'VRMTemplateSets')?'active':''; ?>">
                            <a href="../vrm/risk_template_tables.php" class="sidebar-link">
                                <i class="fas fa-table"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['VRMTemplateSets'] ?? 'Template Sets') ?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('vrm_reports', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'VRMReports')?'active':''; ?>">
                            <a href="../vrm/vendor_risk_report.php" class="sidebar-link">
                                <i class="fas fa-chart-bar"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['VRMReports'] ?? 'Risk Reports') ?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('vrm_audit', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'VRMAuditLog')?'active':''; ?>">
                            <a href="../vrm/audit_log.php" class="sidebar-link">
                                <i class="fas fa-history"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['VRMAuditLog'] ?? 'Audit Log') ?></span>
                            </a>
                        </li>
    <?php endif; ?>
                    </ul>
                </li>
    <?php endif; ?>

    <?php if (can_show_sidebar_menu('ai_classification', $sidebar_uid)): ?>
                <li class="sidebar-item  <?= ($active_sidebar_menu =="AIClassification")?'selected':''; ?>">
                    <a class="sidebar-link has-arrow waves-effect waves-dark <?= ($active_sidebar_menu =="AIClassification")?'active':''?>" href="javascript:void(0)" aria-expanded="false">
                        <i class="fas fa-robot"></i>
                        <span class="hide-menu"><?= $escaper->escapeHtml($lang['AiClassificationMenu'] ?? 'AI Classification') ?></span>
                    </a>
                    <ul aria-expanded="false" class="collapse first-level <?= ($active_sidebar_menu =='AIClassification')?'in':''; ?>">
    <?php if (can_show_sidebar_menu('ai_classification_systems', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'AIClassificationSystems')?'active':''; ?>">
                            <a href="../ai_classification/index.php" class="sidebar-link">
                                <i class="fas fa-cubes"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['AiClassificationSystemsMenu'] ?? 'AI Systems') ?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('ai_classification_assess', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'AIClassificationAssess')?'active':''; ?>">
                            <a href="../ai_classification/assess.php" class="sidebar-link">
                                <i class="fas fa-clipboard-check"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['AiClassificationAssessMenu'] ?? 'Run Assessment') ?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('ai_classification_questions', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'AIClassificationQuestions')?'active':''; ?>">
                            <a href="../ai_classification/questions.php" class="sidebar-link">
                                <i class="fas fa-question-circle"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['AiClassificationQuestionsMenu'] ?? 'Questions') ?></span>
                            </a>
                        </li>
    <?php endif; ?>
                    </ul>
                </li>
    <?php endif; ?>

    <?php if (can_show_sidebar_menu('asset_management', $sidebar_uid)): ?>
                <li class="sidebar-item <?= ($active_sidebar_menu == 'AssetManagement') ? 'selected' : ''; ?>">
                    <a class="sidebar-link has-arrow waves-effect waves-dark <?= ($active_sidebar_menu == 'AssetManagement') ? 'active' : '' ?>" href="javascript:void(0)" aria-expanded="false">
                        <i class="fas fa-boxes"></i>
                        <span class="hide-menu"><?= $escaper->escapeHtml($lang['AssetManagement']); ?></span>
                    </a>
                    <ul aria-expanded="false" class="collapse first-level <?= ($active_sidebar_menu == 'AssetManagement') ? 'in' : ''; ?>">
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'ManageAssets') ? 'active' : ''; ?>">
                            <a href="../assets/manage_assets.php" class="sidebar-link">
                                <i class="fas fa-cubes"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ManageAssets']); ?></span>
                            </a>
                        </li>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'ManageAssetGroups') ? 'active' : ''; ?>">
                            <a href="../assets/manage_asset_groups.php" class="sidebar-link">
                                <i class="fas fa-layer-group"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ManageAssetGroups']); ?></span>
                            </a>
                        </li>
                    </ul>
                </li>
    <?php endif; ?>

    <?php if (can_show_sidebar_menu('compliance', $sidebar_uid)): ?>
                <li class="sidebar-item <?= ($active_sidebar_menu =="Compliance")?'selected':''; ?>">
                    <a class="sidebar-link has-arrow waves-effect waves-dark <?= ($active_sidebar_menu =="Compliance")?'active':''?>" href="javascript:void(0)" aria-expanded="false">
                        <i class="fas fa-balance-scale"></i>
                        <span class="hide-menu"><?= $escaper->escapeHtml($lang['Compliance']);?></span>
                    </a>
                    <ul aria-expanded="false" class="collapse first-level <?= ($active_sidebar_menu =='Compliance')?'in':''; ?>">
    <?php if (can_show_sidebar_menu('compliance_define_tests', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'DefineTests')?'active':''; ?>">
                            <a href="../compliance/index.php" class="sidebar-link">
                                <i class="fas fa-clipboard-list"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['DefineTests']);?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('compliance_initiate_audits', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'InitiateAudits')?'active':''; ?>">
                            <a href="../compliance/audit_initiation.php" class="sidebar-link">
                                <i class="fas fa-play-circle"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['InitiateAudits']);?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('compliance_active_audits', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'ActiveAudits')?'active':''; ?>">
                            <a href="../compliance/active_audits.php" class="sidebar-link">
                                <i class="fas fa-tasks"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ActiveAudits']);?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('compliance_past_audits', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'PastAudits')?'active':''; ?>">
                            <a href="../compliance/past_audits.php" class="sidebar-link">
                                <i class="fas fa-history"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['PastAudits']);?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('compliance_assignments', $sidebar_uid)): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'Assignments')?'active':''; ?>">
                            <a href="../compliance/assignments.php" class="sidebar-link">
                                <i class="fas fa-tasks"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ComplianceAssignments'] ?? 'Assignments');?></span>
                            </a>
                        </li>
    <?php endif; ?>
                    </ul>
                </li>
    <?php endif; ?>

    <?php if (can_show_sidebar_menu('project_management', $sidebar_uid)): ?>
                <li class="sidebar-item <?= ($active_sidebar_menu == 'ProjectManagement')?'selected':''; ?>">
                    <a class="sidebar-link has-arrow waves-effect waves-dark <?= ($active_sidebar_menu == 'ProjectManagement')?'active':''; ?>" href="javascript:void(0)" aria-expanded="false">
                        <i class="fas fa-project-diagram"></i>
                        <span class="hide-menu"><?= $escaper->escapeHtml('Project Management');?></span>
                    </a>
                    <ul aria-expanded="false" class="collapse first-level <?= ($active_sidebar_menu == 'ProjectManagement')?'in':''; ?>">
                        <li class="sidebar-item">
                            <a href="../projects/management.php" class="sidebar-link">
                                <i class="fas fa-list"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml('Projects');?></span>
                            </a>
                        </li>
                    </ul>
                </li>
    <?php endif; ?>

    <?php if (can_show_sidebar_menu('my_reporting', $sidebar_uid)): ?>
                <li class="sidebar-item">
                    <a class="sidebar-link has-arrow  waves-effect waves-dark" href="javascript:void(0)" aria-expanded="false">
                        <i class="fas fa-chart-bar"></i>
                        <span class="hide-menu"><?= $escaper->escapeHtml($lang['MyReporting']);?></span>
                    </a>
                    <ul aria-expanded="false" class="collapse first-level">
                        <li class="sidebar-item">
                            <a href="../reports/index.php" class="sidebar-link">
                                <i class="fas fa-eye"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['MyOverview']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/security_portfolio.php" class="sidebar-link">
                                <i class="fas fa-chart-pie"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml('Portfolio Security Posture');?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/my_risk_analytics.php" class="sidebar-link">
                                <i class="fas fa-users"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['MyRiskDashboard']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/dynamic_my_risk_report.php" class="sidebar-link">
                                <i class="fas fa-table"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['MyDynamicRiskReport']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'MyHigh')?'active':''; ?>">
                            <a href="../reports/my_high.php" class="sidebar-link">
                                <i class="fas fa-calendar-check"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['MyRiskLevelReport']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/my_closed_by_date.php" class="sidebar-link">
                                <i class="fas fa-calendar-times"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ClosedRisksByDate']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/my_review_needed.php" class="sidebar-link">
                                <i class="fas fa-bell"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['AllOpenRisksNeedingReview']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/my_mitigations_by_date.php" class="sidebar-link">
                                <i class="fas fa-clipboard-check"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['MyMitigationsByDate']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/my_risks_open_by_team.php" class="sidebar-link">
                                <i class="fas fa-users"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['OpenRisksByTeam']);?></span>
                            </a>
                        </li>
                    </ul>
                </li>
    <?php endif; ?>

    <?php if (can_show_sidebar_menu('reporting_admin', $sidebar_uid)): ?>
                <li class="sidebar-item <?= ($active_sidebar_menu =="Reporting")?'selected':''; ?>">
                    <a class="sidebar-link has-arrow  waves-effect waves-dark <?= ($active_sidebar_menu =="Reporting")?'active':''?>" href="javascript:void(0)" aria-expanded="false">
                        <i class="fas fa-chart-line"></i>
                        <span class="hide-menu"><?= $escaper->escapeHtml($lang['ReportingAdmin']);?></span>
                    </a>
                    <ul aria-expanded="false" class="collapse first-level <?= ($active_sidebar_menu =='Reporting')?'in':''; ?>">
                        <li class="sidebar-item">
                            <a href="../reports/admin_index.php" class="sidebar-link">
                                <i class="fas fa-eye"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['Overview']);?></span>
                            </a>
                        </li>
                        <!-- <li class="sidebar-item">
                            <a href="../reports/dashboard.php" class="sidebar-link">
                                <i class="fas fa-tachometer-alt"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RiskDashboard']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/risk_dashboard_v2.php" class="sidebar-link">
                                <i class="fas fa-layer-group"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RiskDashboardV2Title'] ?? 'Risk Dashboard v2');?></span>
                            </a>
                        </li> -->
                        <li class="sidebar-item">
                            <a href="../reports/risk_analytics.php" class="sidebar-link">
                                <i class="fas fa-users"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RiskDashboard']);?></span>
                               <!-- <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RiskInsights']);?></span> -->
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/dynamic_risk_report.php" class="sidebar-link">
                                <i class="fas fa-table"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['DynamicRiskReport']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/risk_appetite.php" class="sidebar-link">
                                <i class="fas fa-balance-scale"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RiskAppetiteReport']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/trend.php" class="sidebar-link">
                                <i class="fas fa-chart-line"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RiskTrend']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/graphical_risk_analysis.php" class="sidebar-link">
                                <i class="fas fa-chart-pie"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['GraphicalRiskAnalysis']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/connectivity_visualizer.php" class="sidebar-link">
                                <i class="fas fa-project-diagram"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ConnectivityVisualizer']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/risk_average_baseline_metric.php" class="sidebar-link">
                                <i class="fas fa-chart-area"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RiskAverageOverTime']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/likelihood_impact.php" class="sidebar-link">
                                <i class="fas fa-th"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['LikelihoodImpact']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/riskadvice.php" class="sidebar-link">
                                <i class="fas fa-lightbulb"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RiskAdvice']);?></span>
                            </a>
                        </li>
                        <?php
                        $ceRiskUi = realpath(__DIR__ . '/includes/ce_risk_scoring_ui.php');
                        if ($ceRiskUi !== false) {
                            require_once $ceRiskUi;
                            if (function_exists('ce_ui_is_active') && ce_ui_is_active()) {
                        ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'Reporting_PortfolioRiskStrategy') ? 'active' : ''; ?>">
                            <a href="../reports/portfolio_risk_strategy.php" class="sidebar-link">
                                <i class="fas fa-bullseye"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['PortfolioRiskStrategyTitle'] ?? 'Portfolio Risk Strategy'); ?></span>
                            </a>
                        </li>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'Reporting_PortfolioUncertainty') ? 'active' : ''; ?>">
                            <a href="../reports/portfolio_uncertainty.php" class="sidebar-link">
                                <i class="fas fa-dice"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['CEPortfolioUncertaintyTitle'] ?? 'Portfolio Uncertainty'); ?></span>
                            </a>
                        </li>
                        <?php
                            }
                        }
                        ?>
                        <?php
                        $aiDashUi = realpath(__DIR__ . '/includes/ce_ai/ce_risk_decision_panel_ui.php');
                        if ($aiDashUi !== false) {
                            require_once $aiDashUi;
                            if (function_exists('ce_ai_reporting_dashboard_sidebar_visible')
                                && ce_ai_reporting_dashboard_sidebar_visible((int) $sidebar_uid)) {
                        ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'Reporting_AIDashboard') ? 'active' : ''; ?>">
                            <a href="../reports/ai_dashboard.php" class="sidebar-link">
                                <i class="fas fa-chart-bar"></i>
                                <span class="hide-menu ps-4">AI Decision Dashboard</span>
                            </a>
                        </li>
                        <?php
                            }
                        }
                        ?>
                        <li class="sidebar-item">
                            <a href="../reports/risks_and_assets.php" class="sidebar-link">
                                <i class="fas fa-server"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RisksAndAssets']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/risks_and_controls.php" class="sidebar-link">
                                <i class="fas fa-sliders-h"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RisksAndControls']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/risks_and_issues.php" class="sidebar-link">
                                <i class="fas fa-bug"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RisksAndIssues']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/risks_open_by_team.php?id=true&risk_status=true&subject=true&calculated_risk=true&submission_date=true&team=true&mitigation_planned=true&management_review=true&owner=true" class="sidebar-link">
                                <i class="fas fa-users"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['AllOpenRisksByTeamByLevel']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/high.php" class="sidebar-link">
                                <i class="fas fa-exclamation-circle"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['HighRiskReport']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/submitted_by_date.php" class="sidebar-link">
                                <i class="fas fa-calendar-alt"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['SubmittedRisksByDate']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/mitigations_by_date.php" class="sidebar-link">
                                <i class="fas fa-clipboard-check"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['MitigationsByDate']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/mgmt_reviews_by_date.php" class="sidebar-link">
                                <i class="fas fa-user-check"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ManagementReviewsByDate']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/closed_by_date.php" class="sidebar-link">
                                <i class="fas fa-calendar-times"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ClosedRisksByDate']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/recent_commented.php" class="sidebar-link">
                                <i class="fas fa-comments"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['CurrentRiskComments']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/review_needed.php" class="sidebar-link">
                                <i class="fas fa-bell"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['AllOpenRisksNeedingReview']);?></span>
                            </a>
                        </li>
    <?php if (can_show_sidebar_menu('reporting_admin_compliance', $sidebar_uid)): ?>
                        <li class="sidebar-item">
                            <a href="../reports/dynamic_audit_report.php" class="sidebar-link">
                                <i class="fas fa-file-alt"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['DynamicAuditReport']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../reports/audit_timeline.php" class="sidebar-link">
                                <i class="fas fa-project-diagram"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['AuditTimeline']);?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if (can_show_sidebar_menu('reporting_admin_governance', $sidebar_uid)): ?>
                        <li class="sidebar-item">
                            <a href="../reports/control_gap_analysis.php" class="sidebar-link">
                                <i class="fas fa-chart-pie"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ControlGapAnalysis']);?></span>
                            </a>
                        </li>
    <?php endif; ?>
                    </ul>
                </li>
    <?php endif; ?>
 <?php if ($show_full_configure): ?>
                <li class="sidebar-item <?= ($active_sidebar_menu =="SystemAdmin")?'selected':''; ?>">
                    <a class="sidebar-link has-arrow waves-effect waves-dark <?= ($active_sidebar_menu =="SystemAdmin")?'active':''; ?>" href="javascript:void(0)" aria-expanded="false">
                        <i class="fas fa-cogs"></i>
                        <span class="hide-menu"><?= $escaper->escapeHtml($lang['SystemAdmin'] ?? 'System Admin'); ?></span>
                    </a>
                    <ul aria-expanded="false" class="collapse first-level <?= ($active_sidebar_menu =='SystemAdmin')?'in':''; ?>">
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'UserManagement')?'active':''; ?>">
                            <a href="../admin/user_management.php" class="sidebar-link">
                                <i class="fas fa-users-cog"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['UserManagement']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../admin/business_role_management.php" class="sidebar-link">
                                <i class="fas fa-user-tag"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RoleManagement']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'UserScopeManagement')?'active':''; ?>">
                            <a href="../admin/access_control_management.php" class="sidebar-link">
                                <i class="fas fa-globe"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['UserScopeManagement']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'ManageLeaders')?'active':''; ?>">
                            <a href="../admin/centers.php" class="sidebar-link">
                                <i class="fas fa-building"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ConfigureCenter']);?></span>
                            </a>
                        </li>
                        
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'SoDViolationsReport')?'active':''; ?>">
                            <a href="../admin/sod_violations_report.php" class="sidebar-link">
                                <i class="fas fa-shield-alt"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['SoDViolationsReport']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'ApprovalRules')?'active':''; ?>">
                            <a href="../admin/approval_rules.php" class="sidebar-link">
                                <i class="fas fa-check-double"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ApprovalRules']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item <?= ($active_sidebar_submenu =='AuditTrail')?'active':''; ?>">
                            <a href="../admin/audit_trail.php" class="sidebar-link">
                                <i class="fas fa-history"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['AuditTrail']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../governance/audit_dashboard.php" class="sidebar-link">
                                <i class="fas fa-user-check"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['AuditDashboard']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../governance/all_risks.php" class="sidebar-link">
                                <i class="fas fa-file-import"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ImportRisks']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../admin/assetvaluation.php" class="sidebar-link">
                                <i class="fas fa-dollar-sign"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['AssetValuation']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'VRMRiskAssessments')?'active':''; ?>">
                            <a href="../vrm/risk_assessments.php" class="sidebar-link">
                                <i class="fas fa-building"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['VRMRiskAssessments'] ?? 'Third-Party Risk Management') ?></span>
                            </a>
                        </li>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'OrganizationControls')?'active':''; ?>">
                            <a href="../configure/organization_controls.php" class="sidebar-link">
                                <i class="fas fa-shield-alt"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['OrganizationControls'] ?? 'Organization Controls');?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../admin/delete_iso_controls.php" class="sidebar-link">
                                <i class="fas fa-list"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['StandardControls']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../admin/delete_risks.php" class="sidebar-link">
                                <i class="fas fa-trash"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['DeleteRisks']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../governance/delete_all_review_cycles.php" class="sidebar-link">
                                <i class="fas fa-trash"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['DeleteReviewCycles']);?></span>
                            </a>
                        </li>
                        
                    </ul>
                </li>
    <?php endif; ?>
    <?php if ($show_full_configure || $show_org_controls_menu): ?>
                <li class="sidebar-item <?= ($active_sidebar_menu =="Configure")?'selected':''; ?>">
                    <a class="sidebar-link has-arrow waves-effect waves-dark <?= ($active_sidebar_menu =="Configure")?'active':''; ?>" href="javascript:void(0)" aria-expanded="false">
                        <i class="fas fa-cog"></i>
                        <span class="hide-menu"><?= $escaper->escapeHtml($lang['Configure']);?></span>
                    </a>
                    <ul aria-expanded="false" class="collapse first-level <?= ($active_sidebar_menu =='Configure')?'in':''; ?>">
    <?php if ($show_full_configure): ?>
                        <li class="sidebar-item">
                            <a href="../admin/index.php" class="sidebar-link">
                                <i class="fas fa-sliders-h"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['Settings']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../admin/risk_catalog.php" class="sidebar-link">
                                <i class="fas fa-book"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RiskAndThreatCatalog']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../admin/configure_risk_formula.php" class="sidebar-link">
                                <i class="fas fa-calculator"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ConfigureRiskFormula']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../admin/review_settings.php" class="sidebar-link">
                                <i class="fas fa-user-cog"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ConfigureReviewSettings']);?></span>
                            </a>
                        </li>
                        
                        <li class="sidebar-item">
                            <a href="../admin/add_remove_values.php" class="sidebar-link">
                                <i class="fas fa-list"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['AddAndRemoveValues']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../admin/custom_names.php" class="sidebar-link">
                                <i class="fas fa-newspaper"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['RedefineNamingConventions']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'ArtificialIntelligence')?'active':''; ?>">
                            <a href="../admin/artificial_intelligence.php" class="sidebar-link">
                                <i class="fas fa-robot"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['ArtificialIntelligence']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../admin/health_check.php" class="sidebar-link">
                                <i class="fas fa-heartbeat"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['HealthCheck']);?></span>
                            </a>
                        </li>
                        <li class="sidebar-item">
                            <a href="../admin/about.php" class="sidebar-link">
                                <i class="fas fa-info-circle"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['About']);?></span>
                            </a>
                        </li>
    <?php endif; ?>
    <?php if ($show_org_controls_menu && !$show_full_configure): ?>
                        <li class="sidebar-item <?= ($active_sidebar_submenu == 'OrganizationControls')?'active':''; ?>">
                            <a href="../configure/organization_controls.php" class="sidebar-link">
                                <i class="fas fa-shield-alt"></i>
                                <span class="hide-menu ps-4"><?= $escaper->escapeHtml($lang['OrganizationControls'] ?? 'Organization Controls');?></span>
                            </a>
                        </li>
    <?php endif; ?>
                    </ul>
                </li>
    <?php endif; ?>

   
            </ul>
        </nav>
        <!-- End Sidebar navigation -->
    </div>
    <!-- End Sidebar scroll-->
</aside>
<!-- End Left Sidebar - style you can find in sidebar.scss  -->

<!-- ============================================================== -->
<!-- Page wrapper  -->
<div class="page-wrapper">
    <div class="scroll-content">
        <div class="content-wrapper">
            <div class="page-breadcrumb">
                <div class="row">
                    <div class="col-12 d-flex no-block align-items-center">
                        <h4 class="page-title">
    <?php
        if (!empty($breadcrumb_title_key)) {
            echo            $escaper->escapeHtml($lang[$breadcrumb_title_key] ?? $breadcrumb_title_key);
        } else {
    ?>
<script>
    $('#script_sidebarmenu').on('load', function () {
        $(function() {
            $('div.page-breadcrumb h4.page-title').text($('ul.first-level a.sidebar-link.active > span').text());
        });
    });
</script>
    <?php
        }
    ?>
                        </h4>
    <?php
        if (!empty($breadcrumb_title_key)) {
            if (!empty($active_sidebar_menu) && !empty($active_sidebar_submenu)) {
    ?>
                        <div class="ms-auto text-end">
                            <nav aria-label="breadcrumb">
                                <ol class="breadcrumb">
                                    <li class="breadcrumb-item menu"></li>
                                    <li class="breadcrumb-item submenu"><a href="#"></a></li>
                                    <li class="breadcrumb-item thirdmenu d-none"><a href="#"></a></li>
                                    <li class="breadcrumb-item">
                                        <!-- according to the existence of '$lang[$breadcrumb_title_key]'. -->
                                        <?=$escaper->escapeHtml($lang[$breadcrumb_title_key] ?? $breadcrumb_title_key)?>
                                    </li>
                                </ol>
                            </nav>
                        </div>
<script>
    $('#script_sidebarmenu').on('load', function () {
        $(function() {


            if ($('li.sidebar-item.selected > a.sidebar-link.active').length) {

                $('div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.menu').text($('li.sidebar-item.selected > a.sidebar-link.active > span').text());

            } else {

                $('div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.menu').text('<?= $escaper->escapeHtml($lang[$active_sidebar_menu] ?? $active_sidebar_menu) ?>');
                
            }
            
            if ($('ul.first-level li.sidebar-item.active a.sidebar-link').length) {

                if ($('ul.first-level li.sidebar-item.detail-active').length) {
                    $('div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.submenu > a').attr('href', $('ul.first-level li.sidebar-item.active a.sidebar-link').eq(0).attr('href'));
                    $('div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.submenu > a').text($('ul.first-level li.sidebar-item.active a.sidebar-link > span').eq(0).text());

                    $('div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.thirdmenu').removeClass('d-none');
                    $('div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.thirdmenu > a').attr('href', $('ul.first-level li.sidebar-item.active a.sidebar-link').eq(1).attr('href'));
                    $('div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.thirdmenu > a').text($('ul.first-level li.sidebar-item.active a.sidebar-link > span').eq(1).text());
                
                } else {
                    $('div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.submenu > a').attr('href', $('ul.first-level li.sidebar-item.active a.sidebar-link').eq(0).attr('href'));
                    $('div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.submenu > a').text($('ul.first-level li.sidebar-item.active a.sidebar-link > span').eq(0).text());
                }

            } else {

                $('div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.submenu > a').attr('href', '#');
                $('div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.submenu > a').text('<?= $escaper->escapeHtml($lang[$active_sidebar_submenu] ?? $active_sidebar_submenu) ?>');

            }

        });
    });
</script>
    <?php
            }
        }
    ?>
                    </div>
                </div>
            </div>
            <!-- container - It's the direct container of all the -->
            <div class="content container-fluid">
