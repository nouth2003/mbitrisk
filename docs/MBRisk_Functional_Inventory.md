# MBRisk – Functional Inventory (Code-Verified)

> Tài liệu này là kết quả khảo sát codebase MBRisk (`code-mbrisk`), một bản customize sâu của SimpleRisk.
> Nguồn chính: `sidebar.php` (navigation), `includes/sidebar_visibility.php` (gate hiển thị), các page tương ứng và `includes/upgrade.php` (schema).
> Trạng thái ghi theo quy ước:
> - **[CODE VERIFIED]** – xác minh trực tiếp trong code.
> - **[PARTIALLY VERIFIED]** – có code/UI nhưng chưa đủ bằng chứng toàn bộ flow.
> - **[NOT FOUND]** – không tìm thấy implementation.
>
> Cập nhật ngày khảo sát: 15/09/2026.

---

## 1. Cấu trúc navigation tổng thể

Sidebar chỉ hỗ trợ **2 cấp menu** (menu cha + submenu). Mỗi menu cha hiển thị theo gate RBAC qua `can_show_sidebar_menu($key, $uid)` trong `includes/sidebar_visibility.php`. Các item con cũng có gate riêng. Label lấy từ `$lang[...]`.

| Module (Menu cha) | Gate hiển thị | Nguồn |
|---|---|---|
| Governance | `governance` (permission module) | sidebar.php:22 |
| Risk Management | `risk_management` **hoặc** `pending_approvals` | sidebar.php:13-14,64 |
| Vendor Risk Management | `sidebar_vrm_section_visible()` (gộp nhiều gate VRM) | sidebar.php:121 |
| AI Classification | `ai_classification` | sidebar.php:180 |
| Asset Management | `asset_management` | sidebar.php:215 |
| Compliance | `compliance` | sidebar.php:238 |
| My Reporting | `my_reporting` | sidebar.php:281 |
| Reporting Admin | `reporting_admin` (permission `reporting_admin_access`) | sidebar.php:340 |
| Configure | `configure` (system admin) **hoặc** `configure_organization_controls` | sidebar.php:551 |
| System Admin | `configure` (system admin) | sidebar.php:633 |

> Lưu ý: các menu `dashboard.php` và `risk_dashboard_v2.php` cũ đã bị comment trong sidebar (sidebar.php:353-364). Chức năng thay thế là `risk_analytics.php` ("Risk Dashboard").

---

## 2. Inventory theo module

Trạng thái ký hiệu:
- **IMPLEMENTED** – chức năng hoạt động trong code
- **PARTIAL** – có code/UI nhưng một phần chưa đầy đủ
- **CONFIG** – cấu hình/quản trị hệ thống
- **REPORTING** – báo cáo/analytics
- **WORKFLOW** – approval/review/mitigation/review cycle
- **UNKNOWN** – chưa đủ bằng chứng

---

### 2.1 Governance

| Menu / Submenu | Page/File | Chức năng thực tế | Thao tác người dùng | Data object | Permission gate | Status | Evidence |
|---|---|---|---|---|---|---|---|
| Define Control Frameworks | governance/index.php | Quản lý framework + control: tạo/sửa/xóa framework, control; bảng Controls có cột DE (design effectiveness); tab "Control Pending Approval" (duyệt control lifecycle draft); tab Risks + link import Excel | CRUD framework/control, duyệt control draft | `frameworks`, `framework_controls`, `framework_control_mappings`, `control_class/phase/priority`, `family`, `control_type`, `control_maturity` | session flags `add_new_frameworks/delete_frameworks/delete_controls/modify_frameworks` | IMPLEMENTED | governance/index.php:15-200; includes/governance.php:691-812 |
| ISO Control Library | governance/ce_control_library.php | Thư viện control chuẩn hoá (catalog) song ngữ EN/VI: lọc theo framework/domain, thêm/sửa control, mã CIA, CSF function, link threat catalog; soft-delete | CRUD control catalog, tìm kiếm/lọc | `ce_control_library`, `ce_control_library_translations` | permission module `governance` | IMPLEMENTED (chỉ có nội dung ISO 27001 được seed) | ce_control_library.php:39-130; ce_control_library_db.php:957,1475,1578,1735; ce_control_library_seed.php (toàn bộ seed ISO27001-*) |
| Document Program | governance/documentation.php | Quản lý tài liệu chính sách (Policies, Guidelines, Standards, Procedures): tài liệu gắn control_id, framework_id, tần suất review, người duyệt, upload file | CRUD tài liệu, phân nhóm tab | `documents` | permission module `governance` | IMPLEMENTED | documentation.php:31-35; includes/governance.php:2348-2656 |
| Document Exceptions | governance/document_exceptions.php | Tạo/phê duyệt/từ chối exception cho compliance gắn policy/framework/control/risk; tải audit log thay đổi | Tạo exception, duyệt/từ chối, xem lịch sử | `document_exceptions`, tham chiếu `documents/frameworks/framework_controls/risks` | permission module `governance` | IMPLEMENTED | document_exceptions.php; includes/governance.php:3016,3143,3242,3389 |
| Review Cycles | governance/review_cycles.php (+ detail, approval) | Vòng review rủi ro định kỳ theo **center + năm + framework** (seeded: ISO/IEC 27001:2022, SWIFT CSP, NIST CSF, PCI DSS); trạng thái Draft → Submitted → In Review → Approved/Rejected; chụp snapshot điểm risk bất biến khi duyệt; approval cấp-1 từng risk, bulk action | Tạo cycle, thêm risk, chuyển trạng thái, duyệt level-1 | `risk_review_cycles`, `review_cycle_risks`, `review_cycle_centers`, `review_cycle_frameworks`, `risk_review_snapshots`, `review_cycle_risk_approvals` | `review_cycle_management` / `review_cycles` (monitor role hoặc governance) | IMPLEMENTED / WORKFLOW | review_cycles.php; includes/review_cycles.php:81,388,548,840,2148; includes/upgrade.php:380-580 |
| (System Admin) Audit Dashboard | governance/audit_dashboard.php | Dashboard đọc-only thống kê audit log: tổng log, log hôm nay, anomaly `ANOMALY_%`, top users, hoạt động gần đây | Xem thống kê | `audit_log`, `user`, `rbac_assignments` | GLOBAL_ADMIN / CENTER_DIRECTOR / admin | IMPLEMENTED | audit_dashboard.php:45-88 |
| (System Admin) Import Risks | governance/all_risks.php | Trang quản trị framework/control (gần giống governance/index.php) + link import risk Excel; **không phải** trang import risk riêng | CRUD framework/control, vào import | `frameworks`, `framework_controls` | `configure` (system admin) | IMPLEMENTED (trùng lặp entry point) | all_risks.php:15-200 |
| (ngoài menu) Import Controls | governance/import_controls.php | Import Excel control vào `framework_controls`, kèm control→framework (`framework_control_mappings`), control→asset (`framework_control_to_assets`), type mapping | Upload Excel, map cột | `framework_controls`, `framework_control_mappings`, `framework_control_to_assets` | admin | IMPLEMENTED | import_controls.php:31-355 |
| (ngoài menu) Import Risks | governance/import_risks.php, import_risks_new.php | Import risk Excel/CSV/XLS có map cột + preview; UPSERT theo `external_id`→`reference_id`→subject+assessment+team; chế độ scoring CE/LI/AUTO (mặc định AUTO); tạo synthetic target control khi cần | Upload, map cột, preview, xác nhận import | `risks`, `risk_scoring`, `risk_control_effectiveness`, `external_id` | admin | IMPLEMENTED | import_risks.php:67-802; includes/import/ImportService.php:1403-1798,2107-2117; ce_import_helper.php:427-525 |
| (ngoài menu) Manage Leaders | governance/manage_leaders.php | CRUD team (tên + center_id); ghi chú "Use User Scope Management for leaders" | CRUD team | `team`, `role_scopes` | admin | IMPLEMENTED (đơn giản) | manage_leaders.php:47-76 |

---

### 2.2 Risk Management

| Menu / Submenu | Page/File | Chức năng thực tế | Thao tác người dùng | Data object | Permission gate | Status | Evidence |
|---|---|---|---|---|---|---|---|
| Submit Your Risks | management/index.php | Tạo risk mới: bắt buộc team + owner + assessment; form scoring theo 6 phương pháp (Classic/CVSS/DREAD/OWASP/Custom/Contributing); status khởi tạo `New`; tạo version risk | Khai báo rủi ro, nhập scoring, submit | `risks`, `risk_scoring`, `risk_scoring_history`, `risk_versions` | `risk_submit` = `riskmanagement` + `submit_risks` | IMPLEMENTED | management/index.php:32,57-78,163,192-195; includes/functions.php:7171,7564-7733 |
| Plan Your Mitigations | management/my_plan_mitigations.php (và m_plan_mitigations.php) | Danh sách mitigation cần lập kế hoạch (DataTable) cho user; gọi API `/api/risk_management/plan_mitigation` | Xem/lập kế hoạch mitigation | `mitigations`, `mitigation_to_controls` | `risk_management` | PARTIAL (UI + API listing) | functions.php:29864; display.php:11368 |
| Review Risks Regularly | management/my_review_risks.php | Danh sách risk cần review định kỳ (DataTable); gọi API `/api/risk_management/review_risk` | Review định kỳ | `reviews`, `risks` | `risk_management` | PARTIAL (UI + API listing) | functions.php:30228; display.php:11722 |
| Perform Management Reviews | management/my_management_review.php | Danh sách management review (DataTable); gọi API `/api/risk_management/managment_review` | Thực hiện management review | `reviews`, `risks` | `risk_management` | PARTIAL (UI + API listing) | functions.php:30046; display.php:11545 |
| Pending Approvals (n) | risk/pending_approvals.php | Hộp thư duyệt risk: danh sách risk đang chờ duyệt của user (có filter team/owner); bulk approve/bulk submit; đếm số lượng hiển thị trên menu | Duyệt/từ chối/submit, bulk approve | `risk_approvals`, `approval_instances`, `approval_steps`, `risks` | `pending_approvals` = `risk_approval_user_can_access_dashboard` | IMPLEMENTED / WORKFLOW | risk/pending_approvals.php:153-168; includes/risk_approval.php:1251,1489,2248,2275 |
| (liên kết) Approval action | risk/approval_action.php, management/approval_action.php | Xử lý hành động `submit/approve/reject/bulk_approve/bulk_submit` | — | `risk_approval_history`, `approval_instances/steps` | approver | IMPLEMENTED | risk/approval_action.php:105; risk_approval.php:581,676,940 |
| (liên kết) View/Edit risk | management/view.php + partials | Xem chi tiết risk với 7 tabs: details, mitigation, target_risk, review, score_overtime, comments, audit_trail | Xem/sửa risk, comments | `risks`, `risk_scoring`, `mitigations`, `reviews`, `audit_log` | `check_risk_access_permission` | IMPLEMENTED | management/view.php; partials/details.php:25-35 |
| (liên kết) Duplicate risk | management/duplicate_risk.php | Tạo bản sao risk độc lập với code/reference mới; tuỳ chọn copy current/target controls | Nhân bản risk | `risks`, `risk_control_effectiveness` | RBAC | IMPLEMENTED | includes/risk_duplicate.php:367,675-676 |
| (liên kết) Reopen risk | management/reopen.php | Mở lại risk đã đóng: status=`Reopened`, clear close_id, sync lifecycle | Reopen | `risks` | `check_risk_access_permission` | IMPLEMENTED | includes/functions.php:14847; reopen.php:45 |
| (liên kết) Close risk | management/partials/close.php | Đóng risk | Close | `risks` | RBAC | IMPLEMENTED | includes/functions.php:14760 |
| (liên kết) Prioritize Planning | management/prioritize_planning.php | **Planner dự án/portfolio** (project CRUD + tabs), KHÔNG phải engine ưu tiên risk | CRUD project | `projects` | — | PARTIAL (UI/project) | prioritize_planning.php:23-48 |
| (liên kết) Rating popups | management/cvss_rating.php, dread_rating.php, owasp_rating.php, contributingrisk_rating.php | Popup calculator (client-side) trả giá trị về form submit; phép tính server-side nằm ở `submit_risk_scoring()` | Chọn chỉ số | `risk_scoring` | — | PARTIAL (popup + server math) | functions.php:7564-7733 |

**Workflow approval (tổng hợp):** chuỗi approval cấu hình được qua `approval_rules` (theo min/max risk score, team, category, required levels → business role, priority) + `approval_rule_levels`; engine mới dùng `approval_instances`/`approval_steps` với SLA (mặc định 3 ngày), escalation, tự động re-approval khi thay đổi các field quan trọng (owner/team/category/assessment/scoring…). Actor: RISK_TEAM (leader-only), Risk Owner, Risk Manager, CISO, CENTER_DIRECTOR/RISK_MANAGER khi escalate. Chặn self-approval của owner.
- Evidence: includes/approval_rule_engine.php:929,1050,1118; approval_workflow_engine.php:181,530,691,812,905; config/approval.php:15-26; includes/upgrade.php:2746-3181.

---

### 2.3 Vendor Risk Management (VRM)

| Menu / Submenu | Page/File | Chức năng thực tế | Thao tác người dùng | Data object | Permission gate | Status | Evidence |
|---|---|---|---|---|---|---|---|
| Vendors & Assessments | vrm/vendors.php (+ risk_assessment.php, risk_assessments.php, vendor_risk_detail.php) | Quản lý nhà cung cấp + đánh giá: tạo vendor, tạo assessment (Draft), tạo/clone risk items từ template set, sửa risk item (chỉ ở trạng thái editable), đính kèm tài liệu ký (Signed) | CRUD vendor, tạo/chỉnh assessment, cập nhật risk items | `vendors`, `vendor_risk_assessments`, `vendor_risk_items`, `vrm_signed_documents` | `vrm_vendors` → `vrm_user_can_access_vrm_module` | IMPLEMENTED / WORKFLOW | vrm/actions/create_vendor.php:80; api/assessments_api.php:70; includes/vrm_assessment_lifecycle.php:126 |
| Approval Workflow | vrm/approval_workflow.php | Giao diện phê duyệt đánh giá vendor: chuỗi approval per-assessment (`vrm_approval_steps`) hoặc từ `approval_matrix` (module=vrm, theo team + risk-level band) hoặc template mặc định (TEAM_LEAD, hoặc TEAM_LEAD→CENTER_DIRECTOR→GLOBAL_ADMIN khi `vrm_approval_chain_mode=extended`); ghi `vrm_approval_history` | Phê duyệt/từ chối step, xem chuỗi | `vrm_approval_steps`, `vrm_approval_history`, `approval_matrix` | `vrm_approval` → `vrm_user_can_access_vrm_approval_ui` | IMPLEMENTED / WORKFLOW | includes/vrm_approval_engine.php:20,158-191; vrm_approval_steps.php:59-131,365 |
| Risk Templates | vrm/vendor_risk_templates.php | Quản lý template rủi ro vendor: title, description, default impact/likelihood, category | CRUD template | `vendor_risk_templates`, `vrm_template_category` | `vrm_templates` → VRM_CAP_THIRDPARTY_TEMPLATE_VIEW | IMPLEMENTED | includes/vrm_risk_templates_panel.php; includes/vrm_template_categories.php:218 |
| Template Sets | vrm/risk_template_tables.php | Quản lý bộ template: gom nhiều template với `order_index`, `is_mandatory`; khi tạo assessment theo set, template được clone thành `vendor_risk_items` | CRUD template set | `risk_template_tables`, `risk_template_table_items` | `vrm_template_sets` → VRM_CAP_THIRDPARTY_TEMPLATESET_VIEW | IMPLEMENTED | includes/risk_template_tables.php:109,243,537 |
| Risk Reports | vrm/vendor_risk_report.php | Báo cáo vendor: executive summary (tổng vendor active, assessment approved, high/critical vendor, open risk items), top risks theo residual score, vendor summary, template comparison; filter vendor/year/category/status; RBAC-scoped theo tầm nhìn | Xem/export báo cáo | `vendors`, `vendor_risk_assessments`, `vendor_risk_items`, `vendor_risk_templates` | `vrm_reports` → `vrm_user_can_access_vrm_reports` | IMPLEMENTED / REPORTING | vrm/api/reporting_api.php:50-233; vrm_reporting_sql.php:19-120 |
| Audit Log | vrm/audit_log.php | Lịch sử hoạt động VRM đầy đủ Who/What/When/Before/After/Object/IP: `audit_logs(user_id, action_type, entity_type, entity_id, old_value, new_value, ip_address)`; track assignment, review, approval, version, security denied | Xem/tìm audit log | `audit_logs` | `vrm_audit` → VRM_CAP_THIRDPARTY_AUDIT_VIEW | IMPLEMENTED | includes/vrm_audit.php:12-39,138-191; database/migrations/039_vrm_audit_logs.sql |
| (System Admin) Third-Party Risk Management | vrm/risk_assessments.php | Danh sách quản trị assessment + tab risk template; yêu cầu quyền admin VRM | Quản trị assessment | `vendor_risk_assessments` | `vrm_risk_assessments` → `rbac_can_admin_vrm` | IMPLEMENTED | vrm/risk_assessments.php |
| (ngoài menu) Dashboard | vrm/dashboard.php | Dashboard tổng quan VRM | Xem | các bảng VRM | module | IMPLEMENTED | vrm/dashboard.php |

**Lifecycle VRM thực tế (2 dòng tồn tại song song trong code):**
- Legacy: Draft → Assigned → Under_Review → Review_Completed → Pending_Approval → Approved → Signed
- Phase 11 (mới): Draft → ASSIGNED_TO_TEAM_LEADER → IN_REVIEW → REVIEW_IN_PROGRESS → PENDING_TEAM_LEADER_APPROVAL → FINAL_APPROVED → (reopen) REVIEW_IN_PROGRESS
- Actor: Owner/Risk Coordinator (tạo, gán Team Leader), Team Leader (gán reviewer + phê duyệt cuối), Reviewer (team-scoped), Admin.
- Evidence: vrm/includes/vrm_assessment_lifecycle.php:9-90; vrm/lib/VrmWorkflowService.php:22-39,321-444; includes/vrm_assignment_workflow.php:234,270,311,447,854; vrm_assessment_versioning.php:800.

---

### 2.4 AI Classification

| Menu / Submenu | Page/File | Chức năng thực tế | Thao tác người dùng | Data object | Permission gate | Status | Evidence |
|---|---|---|---|---|---|---|---|
| AI Systems | ai_classification/index.php | Đăng ký/liệt kê hệ thống AI: tạo `ai_systems` (name, description, owner, purpose, environment, metadata); update chỉ cho phép đổi **name**; **không có delete** | Tạo/liệt kê/xem AI system | `ai_systems` | `ai_classification` → `ai_classify_user_can_access_module` | IMPLEMENTED (CRUD: C/R + partial U, no D) | api/ai_classification_api.php:129,171,213 |
| Run Assessment | ai_classification/assess.php | Wizard đánh giá AI system: tạo assessment (append-only version, snapshot rule-set version), trả lời câu hỏi YES/NO theo bước, **evidence bắt buộc cho mọi câu YES**, submit chạy rule engine deterministic → phân loại **HIGH/MEDIUM/LOW**, lưu `classification_result`, `matched_rule`, `explanation` (JSON per-rule), `ai_classification_rule_results` | Chạy đánh giá, nhập câu trả lời + evidence, xem kết quả phân loại | `ai_classification_assessments`, `ai_classification_answers`, `ai_classification_evidence`, `ai_classification_rule_results` | `ai_classification_assess` | IMPLEMENTED | assess.php; api/ai_classification_api.php:273,339,394,441-530; includes/ai_classification_engine.php:155,331 |
| Questions | ai_classification/questions.php | Quản trị question/rule engine: CRUD câu hỏi, nhóm bước (wizard_step), rule (TRIGGER/COMPOSITE), condition group (ALL/ANY/NONE), condition ANSWER/RULE | CRUD câu hỏi & rule | `ai_classification_questions`, `ai_classification_rules`, `ai_classification_condition_groups`, `ai_classification_rule_conditions`, `ai_classification_rule_sets`, `ai_classification_rule_set_versions` | `ai_classification_questions` → `AI_CLASSIFY_PERM_ADMIN` | IMPLEMENTED | api/ai_classification_api.php:535-921 |

> **Bản chất "AI" ở đây:** là phân loại **deterministic, rule-based** các hệ thống AI theo quy định (baseline Vietnam AI PL). KHÔNG gọi LLM/AI API, KHÔNG có scoring số học, KHÔNG kết nối module CE/risk/VRM. "AI" = hệ thống AI được phân loại, không phải AI thực hiện phân loại.

---

### 2.5 Asset Management

| Menu / Submenu | Page/File | Chức năng thực tế | Thao tác người dùng | Data object | Permission gate | Status | Evidence |
|---|---|---|---|---|---|---|---|
| Manage Assets | assets/manage_assets.php | CRUD asset: tạo/sửa/verify/discard/delete; tab Verified/Unverified; map asset→control (kèm control maturity); gán risk cho asset; định giá asset | CRUD asset, verify, map control, gán risk, định giá | `assets`, `asset_values`, `risks_to_assets`, `control_to_assets`, `control_to_asset_groups` | `asset_management` → permission `asset` | IMPLEMENTED | includes/assets.php:268,383,406,471,728,798,839,1312; includes/upgrade.php:7324-7749 |
| Manage Asset Groups | assets/manage_asset_groups.php | Nhóm asset theo cây (treegrid): tạo/đổi tên/xóa nhóm, chuyển asset giữa nhóm | CRUD nhóm, gán asset | `assets_asset_groups`, `asset_groups` | `asset_management` | IMPLEMENTED | includes/assets.php:1809,1837,1862,2059 |
| (ngoài menu) Discovery | assets/index.php | Quét dải IP (`discover_assets`) tạo asset chưa verify | Quét mạng | `assets` | admin | IMPLEMENTED | includes/assets.php:19,95 |
| (System Admin) Asset Valuation | admin/assetvaluation.php | Định giá asset theo bucket `asset_values` | Cập nhật giá trị | `asset_values` | system admin | IMPLEMENTED | includes/assets.php:1526,1687; upgrade.php:7739-7749 |

---

### 2.6 Compliance

| Menu / Submenu | Page/File | Chức năng thực tế | Thao tác người dùng | Data object | Permission gate | Status | Evidence |
|---|---|---|---|---|---|---|---|
| Define Tests | compliance/index.php | Định nghĩa test tuân thủ cho framework control: tester, frequency, last/next date, objective, test steps, expected results, teams, tags; edit/delete; filter framework/family | CRUD test | `framework_control_tests`, `test_status` | `compliance_define_tests` | IMPLEMENTED | compliance/index.php:70,203,261; includes/compliance.php:146 |
| Initiate Audits | compliance/audit_initiation.php | Khởi tạo audit từ test: `initiate_framework_control_tests` copy test → audit instance (`framework_control_test_audits`), pre-tạo row `framework_control_test_results`, copy risk association trước đó | Khởi tạo audit theo framework/control/test | `framework_control_test_audits`, `framework_control_test_results` | `compliance_initiate_audits` | IMPLEMENTED (audit = bản sao test, không phải thực thể audit riêng) | includes/compliance.php:715,813-858 |
| Active Audits | compliance/active_audits.php | Danh sách audit đang mở (status <> closed_audit_status); | Xem danh sách, vào testing | `framework_control_test_audits` | `compliance_active_audits` | IMPLEMENTED | includes/compliance.php:644,879,916-921 |
| Past Audits | compliance/past_audits.php | Danh sách audit đã đóng (status = closed, mặc định 5) | Xem | `framework_control_test_audits` | `compliance_past_audits` | IMPLEMENTED | includes/compliance.php:2140 |
| (liên kết) Testing / Evidence | compliance/testing.php | Ghi kết quả test: audit status, result Pass/Inconclusive/Fail, tester, date, teams, summary, comments, đính kèm file, gán/remove risk; đóng audit → tính lại next_date; **Pass → đóng risk liên quan** | Ghi evidence, gán risk, đóng audit | `framework_control_test_results`, `framework_control_test_comments`, `compliance_files`, `framework_control_test_results_to_risks` | compliance + test | IMPLEMENTED | includes/compliance.php:1241,1286,1826,1927,1982,2950,3026 |

> Trạng thái test (seed): 1 Pending Evidence → 2 Evidence Submitted/Pending Review → 3 Passed Internal QA → 4 Remediation Required → 5 Closed. Kết quả: Pass/Inconclusive/Fail.

---

### 2.7 My Reporting (cá nhân)

Tất cả các báo cáo "My" giới hạn theo owner (thường `owner = uid` hoặc `submitted_by`). Gate: `my_reporting` (cho phép khi có access hoặc role dashboard).

| Submenu | Page/File | Chức năng thực tế | Status | Evidence |
|---|---|---|---|---|
| Overview | reports/index.php | Tổng quan "My Risks" (datatable owner-scoped) | REPORTING | reports/index.php:86,92; api.php:14134,14249 |
| My Risk Dashboard | reports/my_risk_analytics.php | Risk analytics cá nhân (biểu đồ approval status, inherent/current/target pies, heatmap L×I) theo owner | REPORTING | my_risk_analytics.php:27; risk_analytics.php:559 |
| Dynamic Risk Report | reports/dynamic_my_risk_report.php | Dynamic report scope "my risks" | REPORTING | api.php:145; cloned_functions.php:881-936 |
| Risk Level Report | reports/my_high.php | Risk cao cá nhân (inherent/current/target) | REPORTING | my_high.php:39-43; api.php:12370-12377 |
| Closed Risks By Date | reports/my_closed_by_date.php | Risk đã đóng theo ngày (owner) | REPORTING | reporting.php:4195; api.php:14485,14588 |
| Open Risks Needing Review | reports/my_review_needed.php | Risk mở cần review (owner) | REPORTING | reporting.php:1099 |
| Mitigations By Date | reports/my_mitigations_by_date.php | Mitigation theo ngày (owner filter) | REPORTING | my_mitigations_by_date.php:17 |
| Open Risks By Team | reports/my_risks_open_by_team.php | Risk mở theo team (dùng chung datatable; **không thấy owner-scope riêng**) | REPORTING / PARTIAL | my_risks_open_by_team.php:292 |

> Lưu ý: `my_risk_appetite.php` và `my_risks_open_by_team.php` dùng chung hàm/API không owner-scoped rõ ràng → cần xác nhận thêm.

---

### 2.8 Reporting Admin (quản lý)

Gate: `reporting_admin_access`. Các báo cáo compliance/audit thêm gate `compliance`; control gap thêm gate `governance`.

| Submenu | Page/File | Chức năng thực tế | Nguồn dữ liệu / chiều phân tích | Status |
|---|---|---|---|---|
| Overview | reports/admin_index.php | Tổng quan quản lý + datatable risk (filter lifecycle + approval status) | risks | REPORTING |
| Risk Dashboard | reports/risk_analytics.php | Analytics: pie theo approval status, pie inherent/current/target, heatmap L×I | filter team | REPORTING |
| Dynamic Risk Report | reports/dynamic_risk_report.php | Dynamic report nhóm theo status/team/owner/category, filter cột | risks + custom fields | REPORTING |
| Risk Appetite Report | reports/risk_appetite.php | So sánh `residual_risk > risk_appetite` (ngoài khẩu vị) / `<=` (trong khẩu vị); setting `risk_appetite` | residual vs appetite setting | REPORTING |
| Risk Trend | reports/trend.php | Trend open/closed theo ngày (cumulative) | opened/closed arrays | REPORTING |
| Graphical Risk Analysis | reports/graphical_risk_analysis.php | Biểu đồ tuỳ chọn (chart type + X/Y axis), lưu selection | risks | REPORTING |
| Connectivity Visualizer | reports/connectivity_visualizer.php | Đồ thị quan hệ thực thể (Risk/Asset/Framework/Control/Test/Document) | graphology | REPORTING |
| Risk Average Over Time | reports/risk_average_baseline_metric.php | Trung bình điểm theo thời gian (day/month/year), inherent/current/target | risk_scoring | REPORTING |
| Likelihood & Impact | reports/likelihood_impact.php | Ma trận L×I classic (CLASSIC) cho toàn bộ risk | CLASSIC L/I | REPORTING |
| Risk Advice | reports/riskadvice.php | Pie risk level (inherent/current/residual) + lời khuyên | open risks | REPORTING |
| Portfolio Risk Strategy | reports/portfolio_risk_strategy.php | Dashboard chiến lược danh mục CRO (có nhúng uncertainty) – **chỉ hiện khi CE UI active** | CE | REPORTING / conditional |
| Portfolio Uncertainty | reports/portfolio_uncertainty.php | Monte-Carlo uncertainty của danh mục CE – conditional | ce_monte_carlo_engine | REPORTING / conditional |
| AI Decision Dashboard | reports/ai_dashboard.php | Dashboard quyết định có AI hỗ trợ (permission `ai_decision_view`) – conditional | CE AI | REPORTING / conditional |
| Risks & Assets | reports/risks_and_assets.php | Cross-reference risk↔asset (filter asset_tags/projects, XLSX) | risks_to_assets | REPORTING |
| Risks & Controls | reports/risks_and_controls.php | Cross-reference risk↔control (filter framework/family/class/phase/priority/owner) | risk_control_effectiveness | REPORTING |
| Risks & Issues | reports/risks_and_issues.php | Cross-reference risk↔issue (risk tags + date range) | risks | REPORTING |
| Open Risks By Team By Level | reports/risks_open_by_team.php | Risk mở theo team/level, nhiều cột điểm | teams (center-aware) | REPORTING |
| High Risk Report | reports/high.php | Risk High/Very High, selector inherent/residual, pie | risks | REPORTING |
| Submitted Risks By Date | reports/submitted_by_date.php | Risk submit theo ngày | risks | REPORTING |
| Mitigations By Date | reports/mitigations_by_date.php | Mitigation theo ngày | mitigations | REPORTING |
| Management Reviews By Date | reports/mgmt_reviews_by_date.php | Management review theo ngày | reviews | REPORTING |
| Closed Risks By Date | reports/closed_by_date.php | Risk đóng theo ngày | risks | REPORTING |
| Current Risk Comments | reports/recent_commented.php | Bình luận gần đây | comments | REPORTING |
| Open Risks Needing Review | reports/review_needed.php | Risk cần review (overdue) | risks/reviews | REPORTING |
| Dynamic Audit Report | reports/dynamic_audit_report.php | Báo cáo audit tuỳ chọn cột (gate `compliance`) | view `dynamic_audit_report` | REPORTING / COMPLIANCE |
| Audit Timeline | reports/audit_timeline.php | Timeline test audit: last result/next date (gate `compliance`) | framework_control_test_* | REPORTING / COMPLIANCE |
| Control Gap Analysis | reports/control_gap_analysis.php | Phân tích gap control: `control_maturity < desired_maturity` per framework, spider chart (gate `governance`) | framework_control_mappings | REPORTING / GOVERNANCE |

---

### 2.9 Configure (cấu hình)

Gate cha: `configure` (system admin) hoặc `configure_organization_controls` (RISK_TEAM). Khi user chỉ có `configure_organization_controls` mà không phải system admin, menu Configure chỉ hiển thị **Organization Controls** (sidebar.php:621-628).

| Submenu | Page/File | Chức năng thực tế | Loại cấu hình | Status |
|---|---|---|---|---|
| Settings | admin/index.php | Cài đặt chung hệ thống | business/system | IMPLEMENTED |
| Risk & Threat Catalog | admin/risk_catalog.php | Catalog rủi ro + mối đe dọa (nhóm, event, description, function) | business | IMPLEMENTED |
| Configure Risk Formula | admin/configure_risk_formula.php | Risk model/formula, risk-level method, CE layered-3D, CE overlap mode/factor/cap/appetite, target-degradation policy, calculation mode (CE-only), default calculation method, L×I resync | **scoring** | IMPLEMENTED |
| Configure Review Settings | admin/review_settings.php | Tần suất review theo risk level | workflow | IMPLEMENTED |
| Approval Rules | admin/approval_rules.php | Rule duyệt: min/max risk score, team, category, required levels → business roles, priority | **workflow** | IMPLEMENTED |
| Add & Remove Values | admin/add_remove_values.php | Thêm/xóa giá trị lookup (team, technology, location, test_status, risk_grouping…) có guard in-use | business | IMPLEMENTED |
| Redefine Naming Conventions | admin/custom_names.php | Đổi tên nhãn `mitigation_effort`, `control_maturity` | business | IMPLEMENTED |
| Configure Center | admin/centers.php | Center + team; prefix risk code; cấu trúc "Teams → L1 TEAM_LEAD, Centers → L2 CENTER_DIRECTOR" | **organization** | IMPLEMENTED |
| Role Management | admin/business_role_management.php | CRUD business role + gán permission (role_permissions) + policy SoD | **RBAC** | IMPLEMENTED |
| AI Settings | admin/artificial_intelligence.php | AI extra enable/disable + settings; Anthropic API key | AI | IMPLEMENTED |
| Organization Controls | configure/organization_controls.php | Quản lý `framework_controls` (cùng bảng với Governance/import), search/status filter, bulk soft-delete | organization/controls | IMPLEMENTED |

---

### 2.10 System Admin

Gate: `configure` (system admin).

| Submenu | Page/File | Chức năng thực tế | Status | Evidence |
|---|---|---|---|---|
| User Management | admin/user_management.php | Quản lý user | CONFIG | user_management.php |
| Access Control Management | admin/access_control_management.php | Gán role + scope cho user qua `role_scopes` (org tree centers→teams, multi-assignment), link SoD | CONFIG / RBAC | access_control_management.php:59; includes/rbac_scope.php:91-125 |
| SoD Violations Report | admin/sod_violations_report.php | Phát hiện vi phạm separation-of-duties + stats + log + remediation | CONFIG / REPORTING | sod_violations_report.php:26-29; includes/rbac_sod.php; rbac_permission_sod.php |
| Audit Trail | admin/audit_trail.php | Lịch sử audit (filter 7-36500 ngày), XLSX (gated admin.settings). Nắm Who/What/When/Action/Object; Before/After chỉ ở table riêng | CONFIG / AUDIT | admin/audit_trail.php:94; functions.php:15193; includes/audit_log.php:66-167 |
| Audit Dashboard | governance/audit_dashboard.php | Xem thống kê audit log | REPORTING | audit_dashboard.php:45-88 |
| Import Risks | governance/all_risks.php | Quản trị framework/control + link import risk | CONFIG | all_risks.php:15-200 |
| Asset Valuation | admin/assetvaluation.php | Định giá asset | CONFIG | includes/assets.php:1526,1687 |
| Third-Party Risk Management | vrm/risk_assessments.php | Quản trị assessment vendor | CONFIG | risk_assessments.php; rbac_can_admin_vrm |
| Organization Controls | configure/organization_controls.php | Quản lý control tổ chức | CONFIG | organization_controls.php:26; ce_control_library_db.php:1805 |
| Standard Controls | admin/delete_iso_controls.php | Xóa hàng loạt CE/ISO control (có bảo vệ in-use) | CONFIG | delete_iso_controls.php:46-60 |
| Delete Risks | admin/delete_risks.php | Xóa risk hàng loạt (filter center/team/risk_id) | CONFIG | delete_risks.php:12-38 |
| Delete Review Cycles | governance/delete_all_review_cycles.php | Xóa review cycles | CONFIG | delete_all_review_cycles.php |
| Health Check | admin/health_check.php | Kiểm tra sức khỏe hệ thống | CONFIG | includes/healthcheck.php |
| About | admin/about.php | Thông tin hệ thống | CONFIG | about.php |

---

## 3. Module không nằm trong sidebar chính (chỉ truy cập URL / extras)

| Module | File | Ghi chú |
|---|---|---|
| Assessments / Questionnaires | assessments/* | Extra SimpleRisk cổ điển (questionnaire), không có trong sidebar |
| Incidents | incidents/* | Extra incident management, không trong sidebar |
| Vulnerabilities | vulnerabilities/* | Extra vulnerability, không trong sidebar |
| Artificial Intelligence (extra) | artificial_intelligence/*, admin/artificial_intelligence.php | Extra AI (Anthropic) qua admin/extras.php |
| CE AI Decision Panel | includes/ce_ai/*, api/ce_ai_treatment.php, reports/ai_dashboard.php | AI hỗ trợ quyết định (recommendation control, smart advice) – feature-flag gated |
| Notifications | migrations/20260761-62_user_notifications.sql, api/notifications/* | Bảng `user_notifications` + API list/mark_read tồn tại; **chưa đủ bằng chứng trigger end-to-end** |

---

## 4. Tổng hợp trạng thái

| Trạng thái | Số lượng (ước theo submenu đã khảo sát) | Ghi chú |
|---|---|---|
| IMPLEMENTED | ~60 | Chức năng chính của risk/approval/governance/compliance/assets/VRM/AI/RBAC/import |
| PARTIAL | ~8 | Mitigation/review/mgmt-review (UI+API), rating popups, prioritize planning (projects), vài report "My" không owner-scoped |
| CONFIG | ~25 | Configure + System Admin |
| REPORTING | ~36 | My Reporting + Reporting Admin |
| WORKFLOW | ~15 | Approval risk, VRM lifecycle, review cycles, control lifecycle |
| UNKNOWN | 2 | Notification trigger end-to-end; AI decision panel end-to-end (flag-gated) |