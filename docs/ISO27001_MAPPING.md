# Mapping ISO/IEC 27001:2022 — Hệ thống mbrisk (SimpleRisk fork)

**Nguồn phân tích:** [TỔNG QUAN TÍNH NĂNG HỆ THỐNG](./TONG_QUAN_TINH_NANG_HE_THONG.md) (code `code-mbrisk/`, schema `database.sql`, migrations)  
**Phạm vi:** Chỉ tính năng và gap đã ghi trong tài liệu tổng quan; không suy đoán thêm  
**Ngày:** 2026-05-20

**Ghi chú:** Mapping này mô tả **công cụ GRC hỗ trợ** điều khoản/chỉ số kiểm soát — **không** thay thế chứng nhận ISO 27001. Cột **Risk** = rủi ro tuân thủ/audit khi gap tồn tại (theo phân tích nội bộ).

---

## 1. Mapping theo clause (ISO/IEC 27001:2022)

### 4.4 — ISMS (processes & documentation)

| Control | Feature | Evidence | Gap | Risk |
|---------|---------|----------|-----|------|
| **4.4** — Thiết lập, vận hành, duy trì ISMS (processes) | **Governance:** framework/control CRUD; Document Program; Document Exceptions + approve | UI: `governance/index.php`, `documentation.php`, `document_exceptions.php`; API: `/governance/*`, `/documents/*`, `/exceptions/*` | Scope center/team trên framework: **cần xác minh** (gate module `governance` only) | Không chứng minh được phạm vi ISMS theo đơn vị nếu scope không enforce trên governance |
| **4.4** — Cấu trúc tổ chức ISMS | **Configure:** Centers, Team Leaders, Org Hierarchy*; **RBAC:** `access_control_management.php` | DB: `centers`, `rbac_assignments`, `team`; API: `get_organization_tree.php`, `rbac_assignment.php` | Org Hierarchy phụ thuộc `organizational_hierarchy_extra()` — **cần xác minh** runtime | Menu/org chart có thể không có trên môi trường không bật extra |
| **4.4** — Master data & công thức risk | **Configure:** Risk formula, catalog, review settings, naming | `admin/configure_risk_formula.php`, `risk_catalog.php`, `review_settings.php`; DB: `impact`, `likelihood`, `risk_levels` | — | — |
| **4.4** — Traceability thay đổi | **Audit Trail**, **Audit Dashboard**; `audit_log`; `rbac_menu_access_log` | `admin/audit_trail.php`, `governance/audit_dashboard.php`; bảng `audit_log`, `rbac_menu_access_log` | Forensic columns: migrations có trong repo — **cần xác minh** đã apply trên DB prod | Audit trail không đầy đủ nếu migration chưa chạy |

\* Extra SimpleRisk — hiển thị khi `organizational_hierarchy_extra()` = true ([TỔNG QUAN §1.2](./TONG_QUAN_TINH_NANG_HE_THONG.md#12-submenu-đầy-đủ-sidebar-thực-tế)).

---

### 6.1 — Actions to address risks and opportunities

| Control | Feature | Evidence | Gap | Risk |
|---------|---------|----------|-----|------|
| **6.1.2** — Risk assessment | Submit risk; scoring inherent (`calculated_risk`); current/target (`current_risk`, `residual_risk_new`, `current_*`, `target_*`) | `management/index.php`; DB `risks`, `risk_scoring`; `calculate_risk()`, `recalculate_current_risk_and_residual_risk_new()`; API `/management/risk/add`, `saveScore`, `saveDetails` | **Hai đường tính điểm** (assessment vs mitigation %); code không enforce một chuẩn | Báo cáo risk không nhất quán; khó so sánh audit period |
| **6.1.2** — Risk identification | `risk_code` unique; `center_id`/`team_id`; CIA fields trên `risks` | DB `risks.risk_code`, `center_id`, `team_id`, CIA columns; export/reports | — | — |
| **6.1.3** — Risk treatment | Plan mitigations; link controls; `planned_mitigation_percent`; accept mitigation | `my_plan_mitigations.php`; API `saveMitigation`, `acceptMitigation`; reports `mitigations_by_date` | — | — |
| **6.1** — Supplier-related risk (organizational) | **VRM:** vendors, assessments, risk items, L1/L2 approval | `vrm/vendors.php`, `approval_workflow.php`; DB `vendors`, `vendor_risk_*`; `vrm/api/assessments_api.php` | `VRM_COMPAT_MODE` / session fallback; user VRM không `rbac_assignments` (script `vrm_precutover_validate.php`) | Đánh giá vendor thiếu SoD / sai scope |
| **6.1** — Programme review có phê duyệt | **Review Cycle:** cycle theo center/year/framework; L1/L2 per risk | `governance/review_cycles.php`, `review_cycle_approval.php`; DB `risk_review_cycles`, `review_cycle_risk_approvals`; export `download_review_cycle.php` | Trạng thái `Submitted` vs `Level1 Reviewing` (backward compat); `RBAC_COMPAT_MODE` + `review_cycle_approve` legacy | Evidence cycle status khó đọc; approve bypass compat |

---

### 8.1 — Operational planning and control

| Control | Feature | Evidence | Gap | Risk |
|---------|---------|----------|-----|------|
| **8.1** — Triển khai kiểm soát (operational) | Map risk ↔ controls; mitigation planned | Reports **Risks And Controls**; governance framework controls; mitigation workflow | Enforcement “control implemented” ngoài app — **cần xác minh** quy trình ngoài hệ thống | Gap analysis control chỉ phản ánh dữ liệu đã nhập |
| **8.1** — Vận hành risk register | Lifecycle: New → Mitigation Planned → Treated/Closed; reopen | `risks.status`; API `closerisk`, `reopen` | Submit gate: `$_SESSION["submit_risks"]` song song RBAC | User submit khi session lệch RBAC |
| **8.1** — Phạm vi dữ liệu operational | Scope filter center/team trên risks | `get_risk_scope_filter()`, `user_can_access_risk_in_scope()` | `RBAC_COMPAT_MODE=true` (default): owner fallback | Rủi ro xem/sửa ngoài phạm vi giao |

---

### 9.1 — Monitoring, measurement, analysis, evaluation

| Control | Feature | Evidence | Gap | Risk |
|---------|---------|----------|-----|------|
| **9.1** — Theo dõi risk | **My Reporting:** dashboard, dynamic report, high, review needed, open by team | `reports/my_dashboard.php`, `dynamic_my_risk_report.php`, `my_review_needed.php`; API `/reports/my_risks_dynamic`, `my_open_risk` | Scope filter trên mọi report: tài liệu yêu cầu **bổ sung bằng chứng prod** | Report “my” có thể lộ dữ liệu nếu compat/viewer scope sai |
| **9.1** — Metrics tổng hợp | **Reporting Admin:** trend, appetite, risk average, graphical analysis | `reports/trend.php`, `risk_appetite.php`, `risk_average_baseline_metric.php`, `graphical_risk_analysis.php` | Chủ yếu **system admin** view; không thấy scope center trong tài liệu | Center director không có metric tập trung trong app (nếu không admin) |
| **9.1** — Lịch sử điểm | `current_risk_scoring_history` | DB bảng `current_risk_scoring_history`; hàm recalculate ghi history | — | — |
| **9.1** — Control monitoring | **Control Gap Analysis** (governance + admin) | `reports/control_gap_analysis.php` | Phụ thuộc dữ liệu framework/control đã maintain | Báo cáo gap sai nếu framework lỗi thời |

---

### 9.2 — Internal audit

| Control | Feature | Evidence | Gap | Risk |
|---------|---------|----------|-----|------|
| **9.2** — Lập kế hoạch & báo cáo audit (tooling) | **Reporting Admin (Compliance):** Dynamic Audit Report, Audit Timeline | `reports/dynamic_audit_report.php`, `audit_timeline.php`; gate: system admin + module `compliance` | Module compliance test/audit đầy đủ (initiate, active/past audits): **không liệt kê chi tiết** trong tài liệu — **cần xác minh** menu/API compliance ngoài 2 report | Không kết luận được end-to-end internal audit programme chỉ từ 2 report |
| **9.2** — Evidence audit trail | Audit Trail, Audit Dashboard; `audit_log`; exception audit API | `admin/audit_trail.php`, `governance/audit_dashboard.php`; `/exceptions/audit_log`; `api/audit_logs` | VRM audit tách `vrm/audit_log.php` — evidence phân mảnh | Auditor phải truy vết nhiều nguồn log |
| **9.2** — Active Assessments* | Configure → Active Assessments | `admin/active_assessments.php` | Phụ thuộc `assessments_extra()` — **cần xác minh** license/runtime | Tính năng audit/assessment có thể không có |

---

### 9.3 — Management review

| Control | Feature | Evidence | Gap | Risk |
|---------|---------|----------|-----|------|
| **9.3** — Input management review | **Perform Management Reviews**; report **Management Reviews By Date** | `management/my_management_review.php`; API `/risk_management/my_management_review`; `reports/mgmt_reviews_by_date.php` | Nội dung MR (minutes, decisions) — **cần xác minh** field/workflow trong SimpleRisk core | Evidence MR có thể chỉ ở mức “đã review” |
| **9.3** — Programme review có sign-off | **Review Cycle** + export XLSX | `review_cycles.php`; `download_review_cycle.php` (`review_cycle_enforce_view_access`); DB cycle status + approvals | Không REST API riêng cho cycle — chủ yếu PHP monolith | Khó tích hợp BI; phụ thuộc export/manual |
| **9.3** — Oversight cấp cao | Reporting Admin: Overview, Dashboard, High Risk, Closed/Submitted by date | `admin_index.php`, `dashboard.php`, `high.php`, `closed_by_date.php` | Global view — system admin; không scope center trong tài liệu | Ban lãnh đạo phụ thuộc role admin hoặc export |

---

## 2. Mapping Annex A (nhóm liên quan)

### A.5 — Organizational controls

| Control | Feature | Evidence | Gap | Risk |
|---------|---------|----------|-----|------|
| **A.5.1** — Policies for information security | **Document Program** (governance documents) | `governance/documentation.php`; API `/documents/create`, `update`, `delete` | Quản lý version/approval policy trong app — **cần xác minh** (tài liệu chỉ CRUD) | Policy lifecycle có thể nằm ngoài tool |
| **A.5.2** — Information security roles and responsibilities | **RBAC:** `rbac_assignments`; roles GLOBAL_ADMIN, CENTER_DIRECTOR, DEPARTMENT_HEAD, COORDINATOR, RISK_MGMT_VIEWER; User/Scope admin | `admin/access_control_management.php`, `user_management.php`, `business_role_management.php`; DB `rbac_assignments` | Ba stack permission (RBAC + `permission_to_user` + session); legacy `menu_config` roles khác DB | Truy vết “ai được quyền gì” phức tạp; sai sót audit |
| **A.5.3** — Segregation of duties | L1/L2 review cycle; L1/L2 VRM approval; module gates | `can_approve_level_1/2`; `rbac_can_approve_cycle`; VRM `approval_workflow.php` | `RBAC_COMPAT_MODE` / VRM compat bypass; legacy admin approve all | SoD yếu khi compat bật |
| **A.5.9** — Inventory of information (governance) | Framework + control inventory | `governance/index.php`; `/governance/frameworks`, controls datatable | — | — |
| **A.5.19–A.5.22** — Supplier / ICT supply chain | **VRM** module | `vrm/vendors.php`, templates, assessments, reports; DB `vendors`, `vendor_risk_assessments`, `vendor_risk_items` | Assessment approval schema gốc + RBAC mở rộng — cutover **cần xác minh** prod | Supplier risk register tách khỏi enterprise `risks` — correlation thủ công |
| **A.5.23** — Cloud services (nếu áp dụng) | Không có module cloud riêng trong tài liệu | — | **Không thấy** feature cloud-specific trong tài liệu | Phải dùng VRM/risk register chung hoặc ngoài hệ thống |
| **A.5.37** — Documented operating procedures | Document Program + framework documentation | `documentation.php`, governance docs API | — | — |

---

### A.8 — Technological controls

| Control | Feature | Evidence | Gap | Risk |
|---------|---------|----------|-----|------|
| **A.8.1** — Inventory of information and other associated assets | Asset valuation; **Risks And Assets** report; API v2 assets (SimpleRisk) | `admin/assetvaluation.php`; `reports/risks_and_assets.php`; `api/v2/*` assets | Chi tiết CRUD asset trong UI sidebar — **không liệt kê** trong menu §1.2 | Asset inventory có thể chỉ qua API/extra — **cần xác minh** |
| **A.8.2** — Privileged access rights | RBAC system admin; `GLOBAL_ADMIN` | `rbac_sidebar_is_system_admin`; Configure menu | PAM / privileged account lifecycle — **không thấy** trong tài liệu | Kiểm soát privileged nằm ngoài GRC app |
| **A.8.3** — Information access restriction | Scope filter risks; module permissions; menu gates | `get_risk_scope_filter()`; `sidebar_visibility.php`; `api_rbac_require` | Compat owner fallback; `RISK_MGMT_VIEWER` + `view-all-risks.php` scope **cần xác minh** | Truy cập trái phạm vi |
| **A.8.8** — Management of technical vulnerabilities | Risk catalog / threat catalog; CVE lookup JS trên submit | `admin/risk_catalog.php`; `management/index.php` + `cve_lookup.js` | Quản lý vulnerability lifecycle (scan, SLA) — **không mô tả** trong tài liệu | Chỉ hỗ trợ ghi nhận risk, không thay VM tool |
| **A.8.10** — Information deletion | Delete risks (admin); delete review cycles | `admin/delete_risks.php`, `governance/delete_all_review_cycles.php` | Retention/legal hold workflow — **không thấy** | Xóa hàng loạt — destructive |
| **A.8.11** — Data masking | CIA impacts trên risk | DB columns trên `risks` (§6.2 tổng quan) | Masking kỹ thuật — **không thấy** | Chỉ qualitative impact, không masking engine |
| **A.8.12** — Data leakage prevention | Không mô tả trong tài liệu | — | **Không thấy** feature DLP | N/A trong phạm vi tool |
| **A.8.15** — Logging | `audit_log`; Audit Trail; VRM Audit Log; `rbac_menu_access_log` | Bảng `audit_log`; `admin/audit_trail.php`, `vrm/audit_log.php`; `GET /audit_logs` | Log tập trung vs phân mảnh VRM/RBAC | Correlation sự kiện khó |

---

### A.12 — Operational controls

| Control | Feature | Evidence | Gap | Risk |
|---------|---------|----------|-----|------|
| **A.12.1** — Operational procedures and responsibilities | Mitigation planning; management review; periodic review | `my_plan_mitigations.php`, `my_review_risks.php`, `my_management_review.php` | Procedure document linkage — **cần xác minh** | Operational procedure evidence có thể ngoài app |
| **A.12.4** — Logging and monitoring | Audit logs; reporting monitoring (§9.1) | `audit_log`, `audit_trail`, reports dashboard/trend | Real-time SIEM integration — **không thấy** trong tài liệu | Log trong DB/app, không chứng minh central monitoring |
| **A.12.6** — Technical vulnerability management | Xem A.8.8 | — | — | — |
| **A.12.7** — Information systems audit considerations | Dynamic Audit Report; Audit Timeline; Audit Dashboard | Reports compliance; `audit_dashboard.php` | Full audit test workflow — **cần xác minh** | Tool hỗ trợ báo cáo hơn là thực thi audit |
| **A.12.8** — Management of technical vulnerabilities | Risk treatment / mitigation | Mitigation workflow (risk lifecycle §4.2 tổng quan) | — | — |

---

### A.18 — Compliance controls

| Control | Feature | Evidence | Gap | Risk |
|---------|---------|----------|-----|------|
| **A.18.1** — Identification of applicable requirements | Framework mapping trên risk (`regulation` field); review cycle frameworks | `risks.regulation`; `review_cycle_frameworks`, JSON frameworks trên cycle | Legal register riêng — **không thấy** | Compliance obligation tracking thủ công |
| **A.18.2** — Intellectual property rights | Không mô tả trong tài liệu | — | **Không thấy** | N/A trong phạm vi tool |
| **A.18.4** — Privacy and protection of PII | CIA / risk subject text | Fields trên `risks` | DPIA / privacy module — **không thấy** | Privacy programme ngoài GRC |
| **A.18.5** — Regulation of cryptographic controls | Không mô tả trong tài liệu | — | **Không thấy** | N/A |
| **A.18.6** — Compliance with policies, rules, standards | **Document Exceptions** + approve workflow | `document_exceptions.php`; `/exceptions/approve`, `audit_log` | Exception không map tự động tới Annex A control ID — **cần xác minh** | Evidence exception có; mapping control thủ công |
| **A.18.7** — Documented operating procedures (compliance) | Document Program + governance | `documentation.php` | — | — |

---

## 3. Tổng hợp gap & risk (theo [TỔNG QUAN §8](./TONG_QUAN_TINH_NANG_HE_THONG.md#8-nhận-xét--gaps))

| # | Gap (đã ghi trong phân tích) | Clause / Annex liên quan | Risk (audit) |
|---|------------------------------|--------------------------|--------------|
| 1 | `RBAC_COMPAT_MODE=true` mặc định | 8.1, A.5.2, A.5.3, A.8.3 | Sai phạm vi truy cập; SoD yếu |
| 2 | Hai đường tính risk score | 6.1.2, 9.1 | Metrics không so sánh được |
| 3 | Hai nguồn menu (`menu_config` vs `sidebar`) | 4.4, A.5.2 | Tài liệu quyền ≠ UI thực tế |
| 4 | Session vs RBAC (`submit_risks`) | 8.1, 6.1 | Submit trái policy |
| 5 | VRM compat / thiếu `rbac_assignments` | 6.1, A.5.19–22 | Supplier assessment không kiểm soát |
| 6 | Scope report/export chưa chứng minh đầy đủ | 9.1, 9.3 | Evidence monitoring không đủ |
| 7 | Compliance audit workflow ngoài 2 report | 9.2, A.12.7 | Internal audit programme không cover bởi tool |
| 8 | Asset/PAM/DLP/privacy không mô tả | A.8.x | Phải chứng minh bằng hệ thống khác |
| 9 | Extras (`import_export`, `assessments`, org hierarchy) | 4.4, 9.2 | Feature có/không tùy license — **cần xác minh** prod |

---

## 4. Kết luận mapping

| Clause | Mức hỗ trợ từ hệ thống (theo code đã phân tích) |
|--------|--------------------------------------------------|
| **4.4** | **Cao** — governance, org, RBAC, audit trail |
| **6.1** | **Cao** — register 3-tier, treatment, VRM, review cycle |
| **8.1** | **Trung bình–cao** — mitigation/controls; gap scope compat |
| **9.1** | **Cao** — reporting/dashboard; gap proof scope |
| **9.2** | **Trung bình** — reports + logs; gap full audit workflow |
| **9.3** | **Trung bình–cao** — MR + review cycle + admin reports |

**Annex A:** Hỗ trợ rõ nhất **A.5** (roles, documents, supplier/VRM), **một phần A.8** (assets link, access scope, logging), **A.12** (operations qua mitigation/review), **A.18** (exceptions, framework). Nhiều control **A.8** kỹ thuật (PAM, DLP, crypto) **không nằm trong phạm vi** tài liệu tính năng.

---

## 5. Bằng chứng cần bổ sung khi audit (từ tổng quan)

- Trạng thái `RBAC_COMPAT_MODE` / `VRM_COMPAT_MODE` trên production  
- Policy nội bộ chọn **một** đường tính risk score  
- Proof **scope filter** trên mọi export/report (không chỉ menu visibility)  
- License/runtime của extras: `organizational_hierarchy_extra`, `import_export_extra`, `assessments_extra`  

---

## Tài liệu liên quan

| Tài liệu | Mô tả |
|----------|--------|
| [TONG_QUAN_TINH_NANG_HE_THONG.md](./TONG_QUAN_TINH_NANG_HE_THONG.md) | Tổng quan tính năng, menu, RBAC, data model, API |
| `code-mbrisk/includes/config.php` | `RBAC_COMPAT_MODE`, `VRM_COMPAT_MODE` defaults |
| `code-mbrisk/vrm/scripts/vrm_precutover_validate.php` | Kiểm tra VRM vs RBAC assignments |

---

*Cập nhật mapping khi thay đổi `TONG_QUAN_TINH_NANG_HE_THONG.md` hoặc release lớn RBAC/VRM/Review Cycle.*
