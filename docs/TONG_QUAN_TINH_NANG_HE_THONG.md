# TỔNG QUAN TÍNH NĂNG HỆ THỐNG

**Hệ thống:** SimpleRisk fork (`code-mbrisk/`) — GRC tùy biến theo mô hình tổ chức Center/Team  
**Nguồn sự thật UI:** `code-mbrisk/sidebar.php` + `code-mbrisk/includes/sidebar_visibility.php`  
**Phạm vi:** Phân tích tĩnh từ code/SQL trong repo; không chạy môi trường live  
**Ngày tham chiếu code:** 2026-05-20

**Tài liệu liên quan:**

- [Mapping ISO/IEC 27001:2022](./ISO27001_MAPPING.md) — clause & Annex A (feature, evidence, gap, risk)
- [Sơ đồ Mermaid (menu, risk, review cycle, RBAC, VRM)](./SYSTEM_DIAGRAMS.md)
- [Đánh giá rủi ro hệ thống GRC](./GRC_SYSTEM_RISK_ASSESSMENT.md)
- [Báo cáo rủi ro kỹ thuật (code-level)](./TECHNICAL_RISK_ASSESSMENT.md)

---

## 1. Kiến trúc Menu thực tế

### 1.1 Menu cấp 1 và gate RBAC

| Menu | Gate (`can_show_sidebar_menu`) | Loại phụ thuộc |
|------|-------------------------------|----------------|
| **Governance** | Module `governance` | Module permission |
| **Risk Management** | Module `riskmanagement` | Module (+ `submit_risks` cho Submit) |
| **Vendor Risk Management** | `sidebar_vrm_section_visible()` | **Dynamic** — OR nhiều submenu VRM |
| **Review Cycle Management** | Module `governance` (key `review_cycle_management`) | Module (không tách permission riêng) |
| **My Reporting** | `rbac_user_has_access()` | Assignment RBAC **hoặc** legacy `access` |
| **Reporting Admin** | `rbac_sidebar_is_system_admin()` | **Role/system admin** |
| **Configure** | `rbac_sidebar_is_system_admin()` | **Role/system admin** |

**Insight:** Hệ thống dùng **hai lớp quyền menu** — module permission (GRC/Risk) và system admin (báo cáo/cấu hình toàn cục). VRM là lớp thứ ba với logic riêng trong `vrm/includes/`.

### 1.2 Submenu đầy đủ (sidebar thực tế)

**Governance**

- Define Control Frameworks → `governance/index.php`
- Document Program → `governance/documentation.php`
- Document Exceptions → `governance/document_exceptions.php`

**Risk Management**

- Submit Your Risks → `management/index.php` *(thêm `submit_risks`)*
- Plan Your Mitigations → `management/my_plan_mitigations.php`
- My Review Risks Regularly → `management/my_review_risks.php`
- Perform Management Reviews → `management/my_management_review.php`

**Vendor Risk Management**

- Vendors & Assessments → `vrm/vendors.php`
- Risk Templates → `vrm/vendor_risk_templates.php`
- Template Sets → `vrm/risk_template_tables.php`
- Approval Workflow → `vrm/approval_workflow.php`
- Risk Reports → `vrm/vendor_risk_report.php`
- Audit Log → `vrm/audit_log.php`

**Review Cycle Management**

- Review Cycles → `governance/review_cycles.php`

**My Reporting**

- My Overview → `reports/index.php`
- Risk Dashboard → `reports/my_dashboard.php` *(custom)*
- My Dynamic Risk Report → `reports/dynamic_my_risk_report.php`
- My High → `reports/my_high.php`
- Closed Risks By Date → `reports/my_closed_by_date.php`
- All Open Risks Needing Review → `reports/my_review_needed.php`
- My Mitigations By Date → `reports/my_mitigations_by_date.php`
- Open Risks By Team → `reports/risks_open_by_team.php`
- View All Risks → `reports/view-all-risks.php`

**Reporting Admin**

- Risk Management *(header, không link)*
- Overview → `reports/admin_index.php`
- Risk Dashboard → `reports/dashboard.php`
- Risk Appetite Report → `reports/risk_appetite.php`
- Risk Trend → `reports/trend.php`
- Dynamic Risk Report → `reports/dynamic_risk_report.php`
- Graphical Risk Analysis → `reports/graphical_risk_analysis.php`
- Connectivity Visualizer → `reports/connectivity_visualizer.php`
- Risk Average Over Time → `reports/risk_average_baseline_metric.php`
- Likelihood Impact → `reports/likelihood_impact.php`
- Risk Advice → `reports/riskadvice.php`
- Risks And Assets → `reports/risks_and_assets.php`
- Risks And Controls → `reports/risks_and_controls.php`
- Risks And Issues → `reports/risks_and_issues.php`
- All Open Risks Needing Review → `reports/review_needed.php`
- All Open Risks By Team By Level → `reports/risks_open_by_team.php` *(query params)*
- High Risk Report → `reports/high.php`
- Submitted Risks By Date → `reports/submitted_by_date.php`
- Mitigations By Date → `reports/mitigations_by_date.php`
- Management Reviews By Date → `reports/mgmt_reviews_by_date.php`
- Closed Risks By Date → `reports/closed_by_date.php`
- Current Risk Comments → `reports/recent_commented.php`
- *(Compliance — cần `compliance` + system admin)*
  - Dynamic Audit Report → `reports/dynamic_audit_report.php`
  - Audit Timeline → `reports/audit_timeline.php`
- *(Governance — cần `governance` + system admin)*
  - Control Gap Analysis → `reports/control_gap_analysis.php`

**Configure**

- Settings → `admin/index.php`
- Risk And Threat Catalog → `admin/risk_catalog.php`
- Configure Risk Formula → `admin/configure_risk_formula.php`
- Configure Review Settings → `admin/review_settings.php`
- Add And Remove Values → `admin/add_remove_values.php`
- Redefine Naming Conventions → `admin/custom_names.php`
- Configure Team Leader Directors → `governance/manage_leaders.php`
- Configure Center → `admin/centers.php`
- Organization Management → `admin/organizational_hierarchy.php` *(extra)*
- Role Management → `admin/business_role_management.php`
- User Management → `admin/user_management.php`
- User Scope Management → `admin/access_control_management.php`
- Audit Dashboard → `governance/audit_dashboard.php`
- Asset Valuation → `admin/assetvaluation.php`
- Delete Risks → `admin/delete_risks.php`
- Import Risks → `governance/all_risks.php`
- Delete Review Cycles → `governance/delete_all_review_cycles.php`
- Audit Trail → `admin/audit_trail.php`
- Import Export → `admin/importexport.php` *(extra)*
- Active Assessments → `admin/active_assessments.php` *(extra)*
- Health Check → `admin/health_check.php`
- About → `admin/about.php`

### 1.3 Menu ẩn / route nội bộ

| Route | Ghi chú |
|-------|---------|
| `governance/review_cycle_detail.php` | Chi tiết cycle (tab workflow) |
| `governance/review_cycle_approval.php` | Phê duyệt L1/L2 |
| `governance/download_review_cycle.php` | Export XLSX; gate `review_cycle_enforce_view_access()` |
| `management/plan_mitigations.php` | Comment trong sidebar — không hiển thị |
| `reports/view_all_risk.php` | Thay bằng `view-all-risks.php` trên sidebar |

### 1.4 So sánh `menu_config.php` vs sidebar — **KHÁC NHAU**

| Khía cạnh | `includes/menu_config.php` + `get_menu_for_user()` | `sidebar.php` (thực tế) |
|-----------|---------------------------------------------------|-------------------------|
| **Render UI** | **Không** — gọi tại `tests/import/integration/test_rbac_menu.php` + tài liệu nội bộ | **Có** |
| **Role filter** | `ADMIN`, `RISK_MANAGER`, `CENTER_DIRECTOR`, `DEPARTMENT_HEAD`, `RISK_COORDINATOR` | DB: `GLOBAL_ADMIN`, `CENTER_DIRECTOR`, `DEPARTMENT_HEAD`, `COORDINATOR`, `RISK_MGMT_VIEWER`, … |
| **Review Cycles** | Submenu **trong Governance** | Menu **riêng**; Governance không có link |
| **My Dashboard** | Không có | `reports/my_dashboard.php` |
| **View All Risks** | `view_all_risk.php` | `view-all-risks.php` + `RISK_MGMT_VIEWER` |
| **Role / Scope admin** | `role_management.php`, `user_scope_management.php` | `business_role_management.php`, `access_control_management.php` |
| **Audit Dashboard** | Không có | `governance/audit_dashboard.php` |
| **VRM** | Không có | Cả section VRM |
| **Reporting Compliance** | Luôn trong config | Thêm gate module `compliance` |

**Insight kiến trúc:** Hai mô hình menu song song — config cũ vs sidebar mới. Test/audit dựa `get_menu_for_user()` **không phản ánh UI** nếu không đồng bộ.

**`get_menu_for_user()`:** Khi chạy, ghi `rbac_menu_access_log`; lấy 1 role qua `get_user_rbac_role()` (ưu tiên GLOBAL → CENTER → TEAM) — **khác** `get_user_assignments()` dùng cho scope đa assignment.

---

## 2. Phân tích chi tiết theo Menu

### Governance

**Mục đích nghiệp vụ (GRC):** Khung kiểm soát và bằng chứng quản trị — map chương trình ISMS / Annex A (policy, control framework, ngoại lệ có phê duyệt).

**Tính năng chính:**

- **CRUD:** Framework, control (`/governance/add_control`, `update_control`, treegrid)
- **CRUD:** Documents (`/documents/create|update|delete`)
- **Workflow + Approval:** Document exceptions (`/exceptions/approve`, batch delete, audit log)

**Workflow:** Exception: create → approve/reject (`approve_exception` permission).

**Phân quyền:**

- Module: `governance`
- Scope center/team trên framework: **cần xác minh** — gate trang là module-level

**API / Backend:** `api/index.php` — `/governance/*`, `/exceptions/*`, `/datatable/framework_controls`

**File chính:** `governance/index.php`, `documentation.php`, `document_exceptions.php`, `includes/governance.php`

**Nhận xét:**

- **Mạnh:** Bám SimpleRisk Governance/Compliance chuẩn; API tách rõ
- **Bất thường:** Review Cycle tách menu riêng dù cùng permission `governance`

---

### Risk Management

**Mục đích nghiệp vụ:** Vận hành risk register — identify → assess → treat → monitor (ISO 6.1, 8.1).

**Tính năng chính:**

| Nhóm | Chức năng |
|------|-----------|
| CRUD | Submit risk (AJAX), edit details, scoring, close/reopen |
| Workflow | Mitigation, accept mitigation, management review, periodic review |
| Reporting | Datatable “my” views |

**Workflow:** `New` → `Mitigation Planned` → `Treated` / `Closed`; reopen qua `/management/risk/reopen`.

**Phân quyền:**

- Module: `riskmanagement`; submit: `submit_risks`
- Scope: `get_risk_scope_filter()` — GLOBAL / center / team trên `risks`
- **Gap:** `management/index.php` kiểm `$_SESSION["submit_risks"]` song song RBAC

**API:** `/management/risk/*`, `/risk_management/my_*`, `saveTargetRisk`, `saveMitigation`, `saveReview`

**File:** `management/*.php`, `includes/api.php`, `includes/functions.php`, `js/.../risk.js`

**Nhận xét:**

- **Mạnh:** Scope SQL cho datatable “my” khi áp filter
- **Rủi ro:** `RBAC_COMPAT_MODE` mặc định `true` (`includes/config.php`) — owner fallback nếu không tắt sau cutover

---

### Vendor Risk Management (VRM)

**Mục đích nghiệp vụ:** Third-party / supplier risk (ISO 27001 A.5.19–A.5.23).

**Tính năng chính:**

- **CRUD:** Vendors, assessments, risk items (template hoặc custom)
- **Workflow:** `Draft` → `Submitted` → `Approved` / `Rejected`
- **Approval:** L1/L2 — `approval_workflow.php`
- **Reporting / Audit:** `vendor_risk_report.php`, `audit_log.php`

**Phân quyền (dynamic):**

- Parent visible nếu bất kỳ submenu pass
- Templates: `rbac_can_admin_vrm`
- `VRM_COMPAT_MODE` / session fallback — `vrm/scripts/vrm_precutover_validate.php` cảnh báo user VRM session không có `rbac_assignments`

**API:** `vrm/api/*.php` + `vrm_api_security.php`, `vrm_verify_csrf()` trên mutating actions

**File:** `vrm/`, `migrations/create_vrm_tables.sql`, `migrations/create_risk_template_tables.sql`

**Nhận xét:**

- **Mạnh:** Module tách biệt; pattern L1/L2 giống Review Cycle
- **Rủi ro:** Compat mode — critical trước audit nếu chưa cutover

---

### Review Cycle Management

**Mục đích nghiệp vụ:** Rà soát rủi ro theo chu kỳ (center + năm + framework) với phê duyệt có cấp — gần risk review programme + management sign-off (ISO 9.3 / 6.1.2).

**Tính năng chính:**

- **CRUD:** Cycle; gắn risks (`review_cycle_risks`)
- **Workflow cycle** (`get_valid_cycle_transitions()`):

```
Draft → (submit) → Level1 Reviewing → Waiting Level2 → Approved
                              ↘ Rejected → Draft
Approved: locked (admin override → Draft)
```

- **Approval per risk:** `review_cycle_risk_approvals` — level 1 (Department), level 2 (Director)
- **Export:** `download_review_cycle.php` — `review_cycle_enforce_view_access()` + XLSX

**Phân quyền:**

- Tạo: `admin` hoặc `review_cycle_create`
- Approve: `rbac_can_approve_cycle()` → `can_approve_level_1` / `can_approve_level_2`
- Legacy: `RBAC_COMPAT_MODE` + `review_cycle_approve`

**File:** `governance/review_cycles.php`, `review_cycle_detail.php`, `review_cycle_approval.php`, `includes/review_cycles.php`

**Nhận xét:**

- **Mạnh:** State machine rõ; SoD L1/L2 theo org
- **Bất thường:** Enum `Submitted` vs thực tế chuyển `Level1 Reviewing` (backward compat)

---

### My Reporting

**Mục đích nghiệp vụ:** Giám sát cá nhân / phạm vi được giao.

**Tính năng:** Reporting + `my_dashboard.php`; cột inherent/current/residual.

**Phân quyền:**

- Menu: `rbac_user_has_access`
- View All: `viewrisks` hoặc `RISK_MGMT_VIEWER` (`is_risk_mgmt_viewer_role()`)

**API:** `/reports/my_risks_dynamic`, `my_open_risk`, `my_closed_risk`, …

**Nhận xét:** Scope filter trên `view-all-risks.php` — **cần xác minh** trên môi trường triển khai.

---

### Reporting Admin

**Mục đích nghiệp vụ:** Oversight toàn doanh nghiệp — appetite, trend, audit evidence.

**Phân quyền:** System admin; Compliance/Governance submenu cần module tương ứng.

**Insight ISO:** Dynamic Audit + Control Gap hỗ trợ evidence audit (9.2) và gap control (Annex A).

---

### Configure

**Mục đích nghiệp vụ:** Administration ISMS — master data, RBAC, công thức risk, bulk ops.

**Phân quyền:** `rbac_sidebar_is_system_admin` — `user.admin=1` hoặc `GLOBAL_ADMIN` + `GLOBAL`.

**Nhận xét:** Điểm tập trung rủi ro cao — import/delete hàng loạt, RBAC assignments.

---

## 3. Các Customize Quan Trọng

| Customize | Khác SimpleRisk | WHY | IMPACT |
|-----------|-----------------|-----|--------|
| `rbac_assignments` + scope | Permission user đơn giản | Tổ chức center/team | Bảo mật: data isolation; Audit: log assignment |
| Ba lớp điểm risk | Chủ yếu calculated + residual cũ | Inherent / hiện trạng / mục tiêu | ISO 6.1.2; 2 công thức tính (§4.1) |
| `center_id` / `team_id` / `risk_code` | `risk_to_team` mapping | Mã theo prefix center | Traceability; import theo center |
| Review Cycle L1/L2 | Không có | Programme review + sign-off | SoD submitter vs approver |
| VRM module | Không có | Supplier risk | Evidence riêng; dual RBAC |
| `sidebar_visibility.php` | Session trong sidebar | Chuẩn hóa gate | Maintain tốt nếu bỏ session cũ |
| `RBAC_COMPAT_MODE=true` default | N/A | Migration | Bypass scope nếu quên tắt |
| `menu_config` orphan | N/A | Refactor dở | Test/tài liệu sai vs UI |

---

## 4. Mô hình Quản lý Rủi ro (RISK MODEL)

### 4.1 Risk Scoring

**Công thức classic** (`calculate_risk()`, setting `risk_model`; DB impact/likelihood 5×5):

- Model 3: `risk = likelihood × impact` → max **25**
- Models 1–2, 4–5: biến thể (code trong `includes/functions.php`)

**Ba loại điểm (`risk_scoring`):**

| Khái niệm | Cột DB | Cách tính |
|-----------|--------|-----------|
| Inherent | `calculated_risk` | Classic/CVSS/…; `update_classic_score()` |
| Current | `current_risk` | `recalculate_current_risk_and_residual_risk_new()`: (A) `current_impact/likelihood` → `calculate_risk`; (B) `calculated × (100 - mitigation%)` |
| Residual (target) | `residual_risk_new` | (A) `target_impact/likelihood`; (B) `current × (100 - planned_mitigation%)` |

**Lịch sử:** `current_risk_scoring_history`

**ISO 27001:** Phù hợp inherent → current → target. **Gap:** Hai đường tính — cần policy nội bộ; code không enforce một chuẩn.

### 4.2 Risk Lifecycle

- Register: Submit → `risks` + `risk_scoring`
- Treatment: Mitigations, controls, `planned_mitigation_percent`
- Review: Periodic + management review
- Close/Reopen: API `closerisk`, `reopen`
- Identification: `risk_code` unique (vd. `DATA-167`)

### 4.3 Review Mechanism

| Cơ chế | Mục đích | Custom? |
|--------|----------|---------|
| My Review Risks | Monitoring định kỳ | SimpleRisk |
| Management Review | 9.3 input | SimpleRisk |
| Review Cycle | Programme + sign-off cấp | **Custom** |

---

## 5. Mô hình RBAC

### 5.1 Role trong DB (`rbac_assignments.role`)

| Role | Scope | Permission map (`get_permissions_of_user_rbac`) |
|------|-------|-----------------------------------------------|
| `GLOBAL_ADMIN` | GLOBAL | All `$possible_permissions` |
| `CENTER_DIRECTOR` | CENTER | access, riskmanagement, view/create/update/delete risks |
| `DEPARTMENT_HEAD` | TEAM | access, riskmanagement, view/create/update risks |
| `COORDINATOR` | TEAM | access, view/create/update risks |
| `RISK_MGMT_VIEWER` | trong assignments | View All Risks menu — ngoài map 4 role trên |

**Legacy:** `user.admin`, `permission_to_user`, session flags, `menu_config` roles `ADMIN`/`RISK_MANAGER`.

### 5.2 Enforce

| Lớp | Cơ chế |
|-----|--------|
| UI menu | `can_show_sidebar_menu()` |
| Page | `render_header_and_sidebar`, `rbac_page_require_*` |
| API | `api_rbac_require()`, `api_rbac_can()` |
| Data | `get_risk_scope_filter()` |

### 5.3 Approval scope (Review Cycle)

- **Level 1:** `can_approve_level_1` — `DEPARTMENT_HEAD` + `risk.team_id` match; `GLOBAL_ADMIN` / legacy admin all
- **Level 2:** `can_approve_level_2` — `CENTER_DIRECTOR` + `risk.center_id` match

### 5.4 Điểm có thể gây lỗi phân quyền

1. `RBAC_COMPAT_MODE=true` (default) — owner + legacy approve/view
2. Session vs DB trên submit risk
3. `get_user_rbac_role()` (1 role) vs multi-assignment scope
4. `is_admin()` vs `rbac_user_is_legacy_admin()` — type coercion edge case
5. VRM compat — session without `rbac_assignments`

---

## 6. Data Model

### 6.1 Bảng mới (critical)

| Domain | Bảng |
|--------|------|
| RBAC | `rbac_assignments`, `rbac_menu_access_log` |
| Org | `centers` |
| Review | `risk_review_cycles`, `review_cycle_risks`, `review_cycle_risk_approvals`, `review_cycle_centers`, `review_cycle_frameworks` |
| VRM | `vendors`, `vendor_risk_templates`, `vendor_risk_assessments`, `vendor_risk_items`, `risk_template_tables`, `risk_template_table_items` |
| Audit | `audit_log` |
| Scoring | `current_risk_scoring_history` |

### 6.2 Cột custom — ý nghĩa nghiệp vụ

**`risks`:** `risk_code` (định danh register) · `center_id`/`team_id` (phạm vi) · CIA impacts

**`risk_scoring`:** `current_*`/`target_*` · `current_risk`/`residual_risk_new` · `*_assessed_by/at`

### 6.3 Quan hệ critical

```
centers 1—* team (center_id)
team 1—* risks (team_id)
centers 1—* risks (center_id)
risks 1—1 risk_scoring
risk_review_cycles 1—* review_cycle_risks *—1 risks
review_cycle_risks → review_cycle_risk_approvals (L1/L2)
vendors 1—* vendor_risk_assessments 1—* vendor_risk_items
rbac_assignments → user, centers, team
```

**Tham chiếu schema:** `database.sql`, `migrations/`, `docs/rbac_phase2_create_tables.sql`, `docs/phase*_*.sql`

---

## 7. API & Tích hợp

### 7.1 Phân loại

| Loại | Ví dụ |
|------|-------|
| External REST | `api/index.php` — `/management/risk/view`, `add`, `update` |
| Internal AJAX | `/risk_management/my_*`, `/reports/my_risks_dynamic` |
| Import/Export | `api/import_risks.php`, `governance/all_risks.php`, `ImportService` |
| VRM JSON | `vrm/api/assessments_api.php` (action-based) |
| RBAC admin | `api/rbac_assignment.php`, `api/import_assignments.php` |
| SimpleRisk v2 | `api/v2/*` — assets, governance, reporting |

### 7.2 Endpoint quan trọng

**Risk:** `/management/risk/*`, `/risk_management/*`, `saveTargetRisk`

**Review:** Logic PHP trong `includes/review_cycles.php` (không REST riêng); export `download_review_cycle.php`

**VRM:** `vrm/api/vendors_api.php`, `assessments_api.php`, `approval_api.php`

**RBAC:** `api/rbac_assignment.php`, `api/save_assignment.php`, `get_organization_tree.php`

### 7.3 Security risk

| API | Risk |
|-----|------|
| `import_risks.php` | Bulk create — mapping sai |
| Delete risks / review cycles | Destructive admin |
| `/management/risk/add` | Integration surface |
| VRM submit/delete | Bypass nếu compat mode |
| `get_organization_tree_debug.php` | Disabled message trong code — **cần xác minh** deploy |

---

## 8. Nhận xét & Gaps

### 8.1 Vấn đề kiến trúc

- Hai nguồn menu không đồng bộ
- Ba stack permission: RBAC + `permission_to_user` + session
- `review_cycles.php` monolith ~2700 dòng
- Risk scoring dual path

### 8.2 Bảo mật / RBAC

- Compat mode mặc định bật
- Submit risk double gate không nhất quán
- `RISK_MGMT_VIEWER` — scope trên view-all **cần xác minh**
- Multi-assignment vs menu_config test

### 8.3 Vận hành

- URL/role naming khác config vs UI
- Extras (`import_export_extra`, …) — **cần xác minh** license/runtime
- Tooling: `scripts/rbac_sidebar_test.php`, `vrm_precutover_validate.php` — chưa thấy CI bắt buộc trong repo

### 8.4 Đề xuất cải tiến

| Ưu tiên | Hành động | Impact |
|---------|-----------|--------|
| **P0** | Tắt `RBAC_COMPAT_MODE` / `VRM_COMPAT_MODE` sau migration; chạy `vrm_precutover_validate.php` | Giảm bypass SoD |
| **P0** | Sync hoặc deprecate `menu_config.php` với `sidebar_visibility` | Menu test đúng UI |
| **P1** | Thống nhất gate `submit_risks` (RBAC only) | Loại session drift |
| **P1** | Policy + enforce một risk scoring path | ISO consistency |
| **P2** | Ma trận permission → page → API | Training / audit |
| **P2** | Tách service Review Cycle + tests state machine | Maintainability |
| **P3** | CI: `test_rbac_menu.php` + `rbac_sidebar_test.php` | Regression RBAC |

---

## Phụ lục A — File tham chiếu chính

| Thành phần | Path |
|------------|------|
| Sidebar UI | `code-mbrisk/sidebar.php` |
| Menu gates | `code-mbrisk/includes/sidebar_visibility.php` |
| Menu config (không render UI) | `code-mbrisk/includes/menu_config.php`, `menu_rbac.php` |
| Permissions / scope | `code-mbrisk/includes/permissions.php` |
| API RBAC | `code-mbrisk/includes/api_rbac.php` |
| Review cycles | `code-mbrisk/includes/review_cycles.php` |
| API router | `code-mbrisk/api/index.php` |
| VRM RBAC | `code-mbrisk/vrm/includes/vrm_rbac.php`, `vrm_ui_access.php` |
| Config compat flags | `code-mbrisk/includes/config.php` |
| Schema dump | `database.sql` |

---

## Phụ lục B — Kết luận audit ISO 27001

Hệ thống có building blocks: governance framework, risk register 3-tier scoring, treatment, periodic review, management review, programme review cycle, supplier VRM, audit trail.

**Bằng chứng cần bổ sung khi audit:** trạng thái compat flags trên production, policy scoring path, proof scope filter trên mọi export/report — không chỉ menu visibility.

**Chi tiết mapping:** xem bảng đầy đủ tại [ISO27001_MAPPING.md](./ISO27001_MAPPING.md).

---

*Tài liệu sinh từ phân tích codebase mbrisk. Cập nhật khi thay đổi `sidebar.php`, RBAC, hoặc schema.*
