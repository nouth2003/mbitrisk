# Báo cáo rủi ro kỹ thuật — Hệ thống GRC mbrisk

**Vai trò:** Security Architecture + ISO 27001 audit lens  
**Nguồn:** Source code `code-mbrisk/` + [TỔNG QUAN](./TONG_QUAN_TINH_NANG_HE_THONG.md) · [ISO Mapping](./ISO27001_MAPPING.md)  
**Phương pháp:** Root cause chỉ ghi khi có tham chiếu file/function/flag trong repo  
**Thang:** Impact / Likelihood = **Cao (H)** · **Trung bình (M)** · **Thấp (L)**

---

# 🔴 PHẦN 1 — P0 ROOT CAUSE (Impact = H)

| Risk | Root Cause (code-level) | Impact | Likelihood | Recommendation |
|------|---------------------------|--------|------------|----------------|
| **Scope leakage trên risk register** | `includes/config.php` L30–37: `RBAC_COMPAT_MODE` default `true` nếu env không set. `permissions.php` `get_risk_scope_filter()` L1972–1974: `$include_legacy_owner = RBAC_COMPAT_MODE`. L2037–2045: thêm `(risks.owner = $user_id)` vào OR scope. L1991–1998: user **không** có `rbac_assignments` → chỉ còn owner clause. | User truy cập/sửa risk ngoài center/team được giao. **ISO 8.1, A.8.3** | **H** | Prod: `RBAC_COMPAT_MODE=false` (env). Test matrix: user có assignment vs không; verify SQL `0=1` khi không assignment. |
| **Phê duyệt Review Cycle bypass SoD** | `includes/review_cycles.php` `rbac_can_approve_cycle()` L1866–1876: nếu `RBAC_COMPAT_MODE && has_permission('review_cycle_approve')` → `return true` **không** qua `can_approve_level_1/2`. `permissions.php` L239–241: `has_permission()` **chỉ** kiểm `$_SESSION[$permission] == 1` (không RBAC DB). | Approve L1/L2 không đúng DEPARTMENT_HEAD/CENTER_DIRECTOR. **ISO A.5.3, 9.3** | **H** (compat on) | Tắt compat; xóa nhánh L1866–1876 sau migration; chỉ `can_approve_level_1()` / `can_approve_level_2()` (`permissions.php` L1852–1956). |
| **Xem Review Cycle ngoài scope** | `review_cycles.php` `review_cycle_user_can_view()` L2715–2724: cùng pattern `RBAC_COMPAT_MODE && has_permission('review_cycle_approve')`. | Lộ cycle/risk approval ngoài phạm vi. **A.8.3** | **H** (compat on) | Cùng cutover compat; gate chỉ `review_cycle_user_has_rbac_view_scope()` + reviewer. |
| **VRM truy cập qua session không RBAC** | `includes/config.php` L40–49: `VRM_COMPAT_MODE` default theo `RBAC_COMPAT_MODE`. `vrm/includes/vrm_compat.php` L14–23: `vrm_compat_mode_enabled()` → `RBAC_COMPAT_MODE`. `vrm/includes/vrm_ui_access.php` L44–49: nếu compat, bất kỳ session perm `VRM_PERM_*` → `vrm_user_can_access_vrm_module()` true. L65–67: approval UI qua session `APPROVE_L1/L2` khi compat. | Vendor assessment/approve không map `rbac_assignments`. **A.5.19–22, A.5.3** | **H** (compat on) | `VRM_COMPAT_MODE=false`; chạy `vrm/scripts/vrm_precutover_validate.php`; gán `rbac_assignments`. |
| **Risk score không comparable** | `includes/functions.php` `recalculate_current_risk_and_residual_risk_new()` L5307–5314: nhánh A `scoring_method === 1` + current/target → `calculate_risk()`; nhánh B `calculated_risk * (100 - mitigation%)`. Không có flag enforce một nhánh. | Báo cáo appetite/trend/6.1.2 sai. **Clause 6.1.2, 9.1** | **H** | Config/policy + validation khi save; từ chối ghi nếu mixed path trên cùng risk. |
| **Hai cơ chế scope SQL khác nhau** | API/datatable: `get_risk_scope_filter()` (`permissions.php`) — owner compat, role filter DEPARTMENT_HEAD/COORDINATOR only team. View All: `includes/reporting_viewer.php` L74–88 dùng `build_scope_condition()` (`rbac_scope.php` L310+) — empty assignments → `build_legacy_scope_condition()` L314–316; **không** đọc `RBAC_COMPAT_MODE` trực tiếp. | Cùng user, khác màn hình → khác tập risk. **9.1, A.8.3** | **M** | Hợp nhất một hàm scope; gọi từ API + reports + `includes/api.php` L87, L13913. |

---

# 🟠 PHẦN 2 — RBAC RISK

| Risk | Root Cause | Impact | Likelihood | Recommendation |
|------|------------|--------|------------|----------------|
| **Scope leakage (owner)** | Xem P0 — `get_risk_scope_filter()` + `RBAC_COMPAT_MODE` | H | H | P0 |
| **GLOBAL scope = toàn bộ risk** | `get_risk_scope_filter()` L2007–2008: `GLOBAL_ADMIN` + `GLOBAL` → `"1=1"`. `build_scope_condition()` L325–327: `GLOBAL` → `1=1`. | Đúng thiết kế nhưng rủi ro gán nhầm GLOBAL_ADMIN | M | Quy trình cấp/quyết assignment; audit `rbac_assignments` |
| **CENTER_DIRECTOR không thấy team scope trong get_risk_scope_filter** | L2011–2014: chỉ push `center_id` khi role `CENTER_DIRECTOR`. Team scope L2017–2020 chỉ `DEPARTMENT_HEAD`, `COORDINATOR`. | Director chỉ filter `center_id`, không `team_id` — **cần xác minh** nghiệp vụ có đúng không | M | Xác nhận business rule; align với `build_scope_condition` (OR center + team) |
| **Submit risk: session bypass RBAC** | `management/index.php` L11–17: `$submit_risks` từ `$_SESSION["submit_risks"]`. `includes/api.php` L3749: cùng check session. Sidebar: `sidebar_visibility.php` L120–122 dùng `rbac_user_has_module_permission('submit_risks')`. | AJAX submit khi session=1 nhưng RBAC DB deny | M | H Gate submit chỉ `api_rbac_can('submit_risks')` / `rbac_user_has_module_permission` |
| **check_permission vs has_permission** | `permissions.php` `check_permission()` L74–136: RBAC trước, fallback `$_SESSION[$permission]`. `has_permission()` L239–241: **session only**. Review cycle dùng `has_permission()` trong compat path. | Legacy approve/view chỉ cần session bit | H (compat) | Deprecate `has_permission()` cho security paths; dùng `check_permission` hoặc `user_has_permission` |
| **Legacy admin bypass** | `check_permission()` L120–122: `$_SESSION['admin']` → true mọi permission. `get_risk_scope_filter()` L1976–1977: `is_admin($user_id)` → `1=1`. `functions.php` `is_admin()` L19489–19500: session `admin` strict type. `rbac_user_is_legacy_admin()` `sidebar_visibility.php` L20–33: `admin == 1` **hoặc** `'1'`. | Admin column bypass toàn RBAC | M | Inventory `user.admin`; break-glass + MFA |
| **Menu test ≠ UI** | UI: `sidebar.php` + `can_show_sidebar_menu()`. `menu_rbac.php` `get_menu_for_user()` L215–255: load `menu_config.php`, `get_user_rbac_role()` **1 row** L229–234, roles `ADMIN`/`RISK_MANAGER`… — **không** gọi từ sidebar. Chỉ thấy `tests/import/integration/test_rbac_menu.php`. | Audit menu sai | M | Không dùng `get_menu_for_user` cho compliance; CI so khớp sidebar keys |
| **permission_to_user song song RBAC** | `get_permissions_of_user_rbac()` L507–564: map từ `rbac_assignments`. `user_has_permission()` L597–622: query `permission_to_user`. `check_permission()` thử RBAC module rồi session. | Quyền effect = union không tài liệu hóa | M | Migration xóa `permission_to_user` trùng; single source `rbac_assignments` |
| **View All: gate ≠ data scope function** | `reports/view-all-risks.php` L12–16: `can_show_sidebar_menu('my_reporting_view_all_risks')` — `viewrisks` hoặc `is_risk_mgmt_viewer_role()`. Data: `reporting_viewer.php` + `build_scope_condition()` — không `get_risk_scope_filter()`. | Viewer role vs scope logic lệch | M | Audit `is_risk_mgmt_viewer_role()` + `build_scope_condition`; align với `get_risk_scope_filter` |
| **API RBAC** | `includes/api_rbac.php`: `api_rbac_require()`, `api_rbac_can()`. Không phải mọi endpoint đã migrate — ví dụ `includes/api.php` scope L87 dùng `get_risk_scope_filter` nhưng submit L3749 session. | Endpoint lệch chuẩn | M | Grep `$_SESSION[` permission trong `api/` và `includes/api.php` |

---

# 🟡 PHẦN 3 — DATA INTEGRITY RISK

| Risk | Root Cause | Impact | Likelihood | Recommendation |
|------|------------|--------|------------|----------------|
| **Dual scoring path** | `functions.php` `recalculate_current_risk_and_residual_risk_new()` L5307–5314 (xem P0) | H | H | P0 |
| **Inherent stored separately** | `risk_scoring.calculated_risk` vs `current_risk` / `residual_risk_new`; `update_classic_score()` trong `functions.php` | Nhầm inherent/current trên export | M | Fixed labels; export schema |
| **Import bulk** | `api/import_risks.php` L76–84: role `GLOBAL_ADMIN`, `CENTER_DIRECTOR`, `DEPARTMENT_HEAD`, `COORDINATOR` via `ImportService::userHasRole`; else `can_create_risk()`. POST `action` preview/import L103–106. | Sai center/team/mapping | M | Preview mandatory; restrict GLOBAL_ADMIN only; post-import validation |
| **Bulk delete** | `admin/delete_risks.php`, `governance/delete_all_review_cycles.php` — system admin menu only | Mất record / evidence | L | Soft delete; backup; dual control |
| **Audit log phân mảnh** | Bảng `audit_log` (`migrations/create_audit_log_table.sql`); `admin/audit_trail.php`; `vrm/audit_log.php`; `rbac_menu_access_log` (`menu_rbac.php` `log_menu_access`); review `log_review_cycle_event()`; `/exceptions/audit_log` | Khó correlate sự kiện | M | Job export audit hợp nhất; retention |
| **Debug log trên viewer** | `reporting_viewer.php` L76–84, L90: `error_log()` ghi user id, assignments, scope SQL | Lộ PII/scope trong server log | M | Remove/guard `error_log` prod |
| **risk_code uniqueness** | DB `uk_risk_code` (tổng quan §6); import có thể conflict — **cần xác minh** handler trong `ImportService` | Trùng mã | M | Verify import error handling |

---

# 🔵 PHẦN 4 — WORKFLOW RISK

| Risk | Root Cause | Impact | Likelihood | Recommendation |
|------|------------|--------|------------|----------------|
| **RC approve bypass** | `rbac_can_approve_cycle()` L1866–1876 + `has_permission()` session-only | H | H (compat) | P0 |
| **RC view bypass** | `review_cycle_user_can_view()` L2715–2724 | H | H (compat) | P0 |
| **RC state machine ambiguity** | `review_cycles.php` `get_valid_cycle_transitions()` L51–59: `Submitted` kept; L69–71 submit Draft→Submitted valid nhưng target `Level1 Reviewing` | Báo cáo status sai | M | Chuẩn hóa enum + migration; UI chỉ canonical states |
| **RC monolith** | `includes/review_cycles.php` ~2766 lines; export `governance/download_review_cycle.php` → `review_cycle_enforce_view_access()` | Khó review security thay đổi | M | Tách service + unit test transitions/approve |
| **VRM module access compat** | `vrm_ui_access.php` L44–49 | H | H (compat) | P0 |
| **VRM approval UI compat** | `vrm_ui_access.php` L65–67 session approve | H | H (compat) | P0 |
| **VRM vs enterprise risk** | Schema tách `vendor_risk_*` vs `risks` — không FK trong tài liệu | Gap correlation | M | Process; optional link field (future) |
| **VRM assessment API** | `vrm/api/assessments_api.php`: `vrm_verify_csrf()` on mutating; `rbac_can_create_vrm_assessment` — logic trong `vrm_api_security.php` | Bypass nếu compat | M | Cutover VRM RBAC |
| **Exception approve** | `api/index.php` `/exceptions/approve`; governance `document_exceptions.php` — module `governance` gate; scope **cần xác minh** | Approve ngoài đơn vị | M | Code audit exception approve path |

---

# 🟣 PHẦN 5 — COMPLIANCE RISK (ISO 27001:2022)

| Risk | ISO Clause | Root Cause | Impact | Recommendation |
|------|------------|------------|--------|----------------|
| SoD yếu | **A.5.3** | `RBAC_COMPAT_MODE`; `rbac_can_approve_cycle` legacy; `is_admin` → approve all levels (`can_approve_level_1` L1862–1864) | Major NC potential | P0 compat off + SoD matrix vs `rbac_assignments` |
| Roles & responsibilities | **A.5.2** | `rbac_assignments` + `access_control_management.php`; đồng thời `business_role_management.php`, `permission_to_user` | Khó truy vết effective role | Single source RBAC; export assignment report |
| Supplier risk | **A.5.19–A.5.22** | VRM module + compat session path | Supplier assessment không kiểm soát | P0 VRM cutover |
| Access restriction | **A.8.3** | `get_risk_scope_filter` owner OR; `build_scope_condition` legacy fallback | Leakage cross center/team | Unify scope; disable compat |
| Asset inventory (partial) | **A.8.1** | `admin/assetvaluation.php`; `reports/risks_and_assets.php`; `api/v2` assets — không trong sidebar §1.2 | Evidence asset incomplete in UI | Xác nhận extra/API prod |
| Logging | **A.8.15** | Nhiều nguồn log (§3) | Audit trail gap | Central export |
| Risk assessment | **Clause 6.1.2** | Dual scoring `recalculate_*` L5307–5314 | Assessment không nhất quán | Single calculation policy |
| Monitoring | **Clause 9.1** | Reports + `my_dashboard.php`; scope functions không thống nhất | False monitoring assurance | Scope test pack per report |
| Internal audit tooling | **Clause 9.2** | `dynamic_audit_report.php`, `audit_timeline.php` — gate `compliance` + system admin; full test workflow **không liệt kê** trong menu doc | 9.2 evidence partial | Inventory `api/index.php` compliance routes |
| Management review | **Clause 9.3** | `my_management_review.php`; Review Cycle L1/L2; export XLSX | MR depth **cần xác minh** | Mandatory MR fields |
| Policy documents | **A.5.1** | `documentation.php` CRUD — version control **cần xác minh** | A.5.1 evidence weak | Process hoặc doc versioning |

---

# 🟢 PHẦN 6 — ROADMAP

| Priority | Action | Expected Outcome |
|----------|--------|------------------|
| **P0** | Set `RBAC_COMPAT_MODE=false`, `VRM_COMPAT_MODE=false` on production (`includes/config.php` env) | Loại owner/session bypass; VRM/RC legacy paths vô hiệu |
| **P0** | Remove or guard `review_cycles.php` L1866–1876, L2715–2724 after approver migration | RC approve/view chỉ RBAC assignment |
| **P0** | Remove `vrm_ui_access.php` L44–49, L65–67 compat branches after `vrm_precutover_validate.php` clean | VRM chỉ `rbac_assignments` |
| **P0** | Document + enforce single branch in `recalculate_current_risk_and_residual_risk_new()` | `current_risk`/`residual_risk_new` comparable — **6.1.2** |
| **P0** | Unify `get_risk_scope_filter()` và `build_scope_condition()` (hoặc wrapper chung) | Một tập risk trên API + reports — **A.8.3** |
| **P1** | Replace `management/index.php` L11–17 và `api.php` L3749 session checks with `rbac_user_has_module_permission('submit_risks')` | Submit aligned RBAC |
| **P1** | Deprecate `has_permission()` for security; use `check_permission` / `api_rbac_require` only | Không approve bằng session bit alone |
| **P1** | Restrict `api/import_risks.php` to `GLOBAL_ADMIN` only; mandatory preview | Giảm import corruption |
| **P1** | Remove `error_log` debug in `reporting_viewer.php` L76–90 prod | Giảm log leakage |
| **P2** | Retire `menu_config.php` / `get_menu_for_user()` for compliance testing; use `scripts/rbac_sidebar_test.php` | Menu audit = UI |
| **P2** | Central audit export (`audit_log` + trail + VRM + review cycle events) | **9.2** evidence |
| **P2** | RC status enum cleanup (`get_valid_cycle_transitions`) | Báo cáo cycle nhất quán |
| **P2** | CI: `tests/import/integration/test_rbac_menu.php` + scope regression tests | Prevent RBAC regression |

---

## Phụ lục — File/function index (P0)

| Issue | File | Function / line |
|-------|------|-----------------|
| RBAC compat default | `includes/config.php` | L30–37 `RBAC_COMPAT_MODE` |
| VRM compat default | `includes/config.php` | L40–49 `VRM_COMPAT_MODE` |
| Scope owner OR | `includes/permissions.php` | `get_risk_scope_filter()` L1969–2060 |
| RC approve legacy | `includes/review_cycles.php` | `rbac_can_approve_cycle()` L1866–1876 |
| RC view legacy | `includes/review_cycles.php` | `review_cycle_user_can_view()` L2715–2724 |
| Session has_permission | `includes/permissions.php` | `has_permission()` L239–241 |
| VRM session gate | `vrm/includes/vrm_ui_access.php` | L44–49, L65–67 |
| Dual score | `includes/functions.php` | `recalculate_current_risk_and_residual_risk_new()` L5307–5314 |
| Submit session | `management/index.php` | L11–17; `includes/api.php` L3749 |
| Scope split | `includes/rbac_scope.php` | `build_scope_condition()` vs `permissions.php` `get_risk_scope_filter()` |
| Menu orphan | `includes/menu_rbac.php` | `get_menu_for_user()` — not `sidebar.php` |

---

## Tài liệu liên quan

- [TỔNG QUAN TÍNH NĂNG HỆ THỐNG](./TONG_QUAN_TINH_NANG_HE_THONG.md)
- [ISO27001_MAPPING.md](./ISO27001_MAPPING.md)
- [GRC_SYSTEM_RISK_ASSESSMENT.md](./GRC_SYSTEM_RISK_ASSESSMENT.md)
- [SYSTEM_DIAGRAMS.md](./SYSTEM_DIAGRAMS.md)

---

*Likelihood trên production phụ thuộc giá trị env `RBAC_COMPAT_MODE` / `VRM_COMPAT_MODE` — **bắt buộc xác minh** trước khi đóng P0.*
