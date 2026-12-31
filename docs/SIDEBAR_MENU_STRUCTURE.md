# Sidebar Menu Structure

Mô tả cấu trúc menu sidebar (`sidebar.php`) sau khi tái cấu trúc.

## Nguyên tắc chung

- Mỗi menu cha (`sidebar-item`) hiển thị theo các gate RBAC trong `includes/sidebar_visibility.php` qua hàm `can_show_sidebar_menu($key, $uid)`.
- Các menu con được highlight thông qua cặp biến `$active_sidebar_menu` (menu cha) và `$active_sidebar_submenu` (menu con), truyền vào `render_header_and_sidebar(...)`.
- Theme chỉ hỗ trợ **2 cấp** (`first-level`). Không dùng cấp 3.
- Label lấy từ `$lang[...]`; một số key ít dùng có fallback `?? '...'` để tránh lỗi thiếu bản dịch.

## Sơ đồ menu

```
Governance                          (fa-gavel)   gate: governance
├── Define Control Frameworks                     governance/index.php
├── ISO Control Library                           governance/ce_control_library.php
├── Document Program                              governance/documentation.php
├── Document Exceptions                           governance/document_exceptions.php
└── Review Cycles                                 governance/review_cycles.php   (gate: review_cycle_management)

Risk Management                    (fa-shield-alt) gate: risk_management || pending_approvals
├── Submit Your Risks                             management/index.php
├── Plan Your Mitigations                         management/my_plan_mitigations.php
├── Review Risks Regularly                        management/my_review_risks.php
├── Perform Management Reviews                    management/my_management_review.php
└── Pending Approvals (n)                         risk/pending_approvals.php

Vendor Risk Management             (fa-building)   gate: sidebar_vrm_section_visible()
                                                  → can_show_sidebar_menu('vrm_module') = vrm_user_can_access_vrm_module()
├── Vendors & Assessments                         vrm/vendors.php
├── Approval Workflow                             vrm/approval_workflow.php
├── Risk Templates                                vrm/vendor_risk_templates.php
├── Template Sets                                 vrm/risk_template_tables.php
├── Risk Reports                                  vrm/vendor_risk_report.php
└── Audit Log                                     vrm/audit_log.php

AI Classification                  (fa-robot)      gate: ai_classification
├── AI Systems                                    ai_classification/index.php
├── Run Assessment                                ai_classification/assess.php
└── Questions                                     ai_classification/questions.php

Asset Management                   (fa-boxes)      gate: asset_management
├── Manage Assets                                 assets/manage_assets.php
└── Manage Asset Groups                           assets/manage_asset_groups.php

Compliance                         (fa-balance-scale) gate: compliance
├── Define Tests                                  compliance/index.php
├── Initiate Audits                               compliance/audit_initiation.php
├── Active Audits                                 compliance/active_audits.php
└── Past Audits                                   compliance/past_audits.php

My Reporting                       (fa-chart-bar)  gate: my_reporting
├── Overview                                      reports/index.php
├── Dynamic Risk Report                           reports/dynamic_my_risk_report.php
├── High Risks                                    reports/my_high.php
├── Closed Risks By Date                          reports/my_closed_by_date.php
├── Open Risks Needing Review                     reports/my_review_needed.php
├── Mitigations By Date                           reports/my_mitigations_by_date.php
└── Open Risks By Team                            reports/my_risks_open_by_team.php

Reporting Admin                    (fa-chart-line) gate: reporting_admin
├── Overview / Dashboards                         admin_index, dashboard, risk_dashboard_v2, risk_analytics
├── Risk Reports                                  dynamic_risk_report, risk_appetite, trend, graphical_risk_analysis,
│                                                 connectivity_visualizer, risk_average_baseline_metric, likelihood_impact, riskadvice
├── Portfolio / AI (có điều kiện)                  portfolio_risk_strategy, portfolio_uncertainty, ai_dashboard
├── Cross-Reference                               risks_and_assets, risks_and_controls, risks_and_issues
├── By Team / Date                                risks_open_by_team, high, submitted_by_date, mitigations_by_date,
│                                                 mgmt_reviews_by_date, closed_by_date, recent_commented, review_needed
└── Compliance / Governance                       dynamic_audit_report, audit_timeline, control_gap_analysis

Configure                          (fa-cog)        gate: configure || configure_organization_controls
├── Settings                                      admin/index.php
├── Risk & Threat Catalog                         admin/risk_catalog.php
├── Configure Risk Formula                        admin/configure_risk_formula.php
├── Configure Review Settings                     admin/review_settings.php
├── Approval Rules                                admin/approval_rules.php
├── Add & Remove Values                           admin/add_remove_values.php
├── Redefine Naming Conventions                   admin/custom_names.php
├── Centers                                       admin/centers.php
├── Role Management                               admin/business_role_management.php
├── Organization Controls                         configure/organization_controls.php
└── AI Settings                                   admin/artificial_intelligence.php

System Admin                       (fa-cogs)       gate: configure
├── User Management                               admin/user_management.php
├── Access Control Management                     admin/access_control_management.php
├── SoD Violations Report                         admin/sod_violations_report.php
├── Audit Trail                                   admin/audit_trail.php
├── Audit Dashboard                               governance/audit_dashboard.php
├── Import Risks                                  governance/all_risks.php
├── Asset Valuation                               admin/assetvaluation.php
├── Third-Party Risk Management                   vrm/risk_assessments.php
├── Standard Controls                             admin/delete_iso_controls.php
├── Delete Risks                                  admin/delete_risks.php
├── Delete Review Cycles                          governance/delete_all_review_cycles.php
├── Health Check                                  admin/health_check.php
└── About                                         admin/about.php
```

## Các thay đổi so với cấu trúc cũ

| Hạng mục | Trước | Sau |
|---|---|---|
| Review Cycles | Menu riêng `ReviewCycleManagement` (icon `fa-gavel`) | Gộp vào `Governance` (item "Review Cycles") |
| Configure | Một menu ~30 mục lẫn lộn chức năng | Tách thành `Configure` + `System Admin` |
| Reporting Admin | Không có highlight parent | Thêm `selected`/`active`/`in`, sắp xếp theo chủ đề |
| Organization Controls | Trùng lặp vị trí | Xuất hiện đúng 1 lần |

## Ánh xạ `active_sidebar_menu`

| Trang | active_sidebar_menu | active_sidebar_submenu |
|---|---|---|
| `governance/review_cycles.php` | `ReviewCycleManagement` (alias của Governance) | `ReviewCycles` |
| `admin/approval_rules.php` | `Configure` | `ApprovalRules` |
| `admin/access_control_management.php` | `SystemAdmin` | `UserScopeManagement` |
| `admin/sod_violations_report.php` | `SystemAdmin` | `SoDViolationsReport` |
| Các trang reports/ | `Reporting` | — |

> Lưu ý: menu cha `Governance` nhận diện **cả** `Governance` và `ReviewCycleManagement` để giữ highlight cho các trang review cycles cũ. Nếu sau này đổi `active_sidebar_menu` của các trang `review_cycles*.php` thành `Governance`, có thể bỏ alias này.

## Các lỗi đã sửa

- Chính tả class `hide-men` → `hide-menu` (2 nơi).
- Thụt lề lệch `ps-3` → `ps-4`.
- Xoá ~15 khối code bị comment dồn lại.
- Gộp icon trùng lặp (`fa-book` → `fa-list` cho ISO Control Library).
