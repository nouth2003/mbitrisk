# Changelog — 2026-08-17 — VRM & RBAC fixes

Tài liệu ghi lại toàn bộ thay đổi trong phiên làm việc ngày 2026-08-17 liên quan tới
Vendor Risk Management (VRM), Risk ID, Template Sets và RBAC/SoD.

> Phạm vi: `vrm/`, `includes/`, `js/simplerisk/`, `admin/`, `database/migrations/`.

---

## 1. RISK_TEAM xem toàn bộ Assessment

Cho phép user thuộc role **RISK_TEAM** xem mọi assessment ở
`vrm/approval_workflow.php` và các API list của approval workflow.

| File | Thay đổi |
|------|----------|
| `vrm/includes/vrm_api_security.php` | `vrm_sql_assessment_visibility()` trả `null` (không lọc) khi `vrm_user_is_risk_team_role($user_id)`. |
| `vrm/includes/vrm_rbac.php` | `rbac_can_view_vrm_assessment()` trả `true` sớm cho role RISK_TEAM. |

---

## 2. VRM — quyền vào menu & tạo assessment theo role

**Vấn đề:** user không có quyền VRM (ví dụ AUDITOR) vẫn thấy menu VRM và mở được
`vrm/vendors.php`, `vrm/approval_workflow.php`, thậm chí tạo assessment.

**Nguyên nhân:** `vrm_user_can_access_vrm_module()` cấp quyền module cho *bất kỳ*
RBAC assignment nào (kể cả scope GLOBAL/TEAM dùng cho audit risk). Và
`rbac_can_create_vrm_assessment()` lấy luôn "mở được module ⇒ được tạo".

**Sửa:**

| File | Thay đổi |
|------|----------|
| `vrm/includes/vrm_ui_access.php` | `vrm_user_can_access_vrm_module()` chỉ cấp quyền module từ scope khi role là VRM-capable: `RISK_COORDINATOR`, `COORDINATOR`, `TEAM_LEAD`, `CENTER_DIRECTOR`, `GLOBAL_ADMIN` (scope TEAM/CENTER/GLOBAL). Scope "trần" như AUDITOR không còn mở VRM. |
| `vrm/includes/vrm_rbac.php` | `rbac_can_create_vrm_assessment()` bỏ fallback "module access ⇒ create"; chỉ cho tạo khi có `tprm_access`, admin/`vrm.template.admin`, quyền `vrm.assessment.create`, role COORDINATOR/RISK_COORDINATOR/TEAM_LEAD/GLOBAL_ADMIN trên team, hoặc RISK_TEAM. |

**Hệ quả:** `vendors.php` (gate `vrm_page_require_module_access`) và
`approval_workflow.php` (gate `vrm_user_can_access_vrm_approval_ui`) đều bị chặn với
user không có quyền VRM. Truy cập hợp lệ (RISK_TEAM, coordinator, team lead, admin,
user có `vrm.*`/`tprm_access`) giữ nguyên.

---

## 3. Risk Templates — UI bảng (`vrm/vendor_risk_templates.php`)

- Bỏ cột **Risk ID**, **Inherent impact/likelihood**, **Residual impact/likelihood**, **Actions**.
- Cột **Risk template name** là hyperlink (xanh, gạch chân) → mở dialog **Edit**.
- Cột **description** rộng 52%.
- Các cờ mới trong panel: `$vrm_risk_templates_hide_id`, `$vrm_risk_templates_hide_actions`,
  `$vrm_risk_templates_hide_impact_likelihood`, `$vrm_risk_templates_description_width`.

File: `vrm/includes/vrm_risk_templates_panel.php`, `vrm/includes/vrm_risk_templates_scripts.inc.php`.

## 4. Add/Edit Risk Template — modal (`vrm/includes/vrm_risk_templates_modals.php`)

- Chuyển **Residual impact / Residual likelihood** lên ngay sau **Additional mitigation measures**.
- Bỏ trường **Implementation responsibility (team)**.
- **Implementation time** và **Active** nằm cùng một hàng.

JS: bỏ các call `loadTeamsForTemplateForm` và reset `#template_implementation_team_id`.

---

## 5. Risk ID — định dạng `TPR-YYMMDDHH-NN`

`vrm/includes/vrm_risk_code.php`:

- `vrm_format_vendor_risk_code(string $createdAt, int $seqNo)` → `TPR-{yymmddhh}-{seq}` (ví dụ `TPR-26081709-01`), timestamp lấy từ `vendor_risk_assessments.created_at`.
- `vrm_vendor_risk_code_prefix()` và `vrm_next_global_risk_code_seq()`: số thứ tự `NN` là **toàn cục theo giờ** (MAX suffix của mọi risk_code cùng prefix + 1), được tuần tự hoá bằng MySQL advisory lock (`GET_LOCK`/`RELEASE_LOCK`).
- `vrm_allocate_next_risk_code()` và `vrm_backfill_risk_codes_for_assessment()` dùng logic trên.

**Lý do:** `risk_code` có unique index toàn cục (`uq_vendor_risk_items_risk_code`); nếu
`NN` đánh theo từng assessment thì 2 assessment trong cùng giờ sẽ trùng mã.

---

## 6. Template Sets — residual & chọn nhanh

| File | Thay đổi |
|------|----------|
| `vrm/api/risk_template_tables_api.php` | `vendor_templates_picker`: select `residual_impact`/`residual_likelihood`, tính `residual_score` riêng (fallback default). |
| `vrm/includes/risk_template_tables.php` | `get_templates_by_table()` select thêm cột residual. |
| `vrm/risk_template_tables.php` | Preview tính residual từ residual (fallback default); thêm nút **Select All** / **Clear** (căn phải) ngay trên bảng picker. |

---

## 7. Clone risk khi tạo assessment — dùng residual mới nhất

`vrm/includes/vrm_risk_code.php`:

- `vrm_load_vendor_risk_template_clone_extras()` load thêm `residual_impact`/`residual_likelihood`.
- `vrm_insert_vendor_risk_item_cloned()` gán `residual_impact`/`residual_likelihood` của item từ template (fallback default) thay vì dùng chung default.

Áp dụng cho cả `apply_template_table_to_assessment()` và
`apply_all_active_vendor_templates_to_assessment()`.

---

## 8. Edit Risk Item — mặc định team "Trách nhiệm phối hợp"

- `vrm/risk_assessment.php`: tra team **"Phòng Quản lý đầu tư và đối tác - CIO"**, truyền
  `vrmDefaultCoordinatorTeamId` / `vrmDefaultCoordinatorTeamName` vào config JSON.
- `js/simplerisk/vrm_risk_assessment_page.js`: `vrmResolvedCoordinatorTeamIds()` — nếu item
  chưa có `coordinator_team_ids` thì chọn team mặc định; áp dụng cho cả template & custom.

---

## 9. "My Risks Open by Team" — risk theo team thành viên

`includes/reporting.php` (`make_full_risks_sql`, nhánh `$risks_by_team`):

- Scope filter: OR thêm `a.team_id IN (user_to_team của user)` để risk thuộc team mà user là
  thành viên (`user_to_team`) được hiển thị.
- Team filter mặc định = team thành viên (`get_user_teams`); fallback về tập RBAC-visible nếu
  user không có `user_to_team`.

---

## 10. User Responsibilities — permission VRM/Third-Party

**Vấn đề:** widget "User Responsibilities" (`admin/business_role_management.php`) chỉ hiển thị
permission thuộc một permission group. Hầu hết permission VRM/third-party/TPRM không có group
nên không thể gán.

**Sửa:**

- Migration `database/migrations/120_vrm_permissions_group.sql`: tạo group **"VRM / Third-Party"**,
  map toàn bộ permission `vrm.%`, `vrm_%`, `third%`, `tprm%` vào group; gỡ khỏi group "Assessments".
- `includes/config.php`: allowlist strict của **AUDITOR** (`$GLOBALS['rbac_role_allowed_permissions']`)
  bổ sung toàn bộ key VRM/third-party/TPRM để không bị `rbac_store_enforce_role_allowed_permissions()` xoá.
- `includes/rbac_unified_store.php`: `rbac_store_enforce_role_allowed_permissions()` so khớp theo
  **permission key đã resolve** (`rbac_unified_resolve_permission`) để giữ cả các dòng alias legacy
  (`vrm_assessment_view`, …).

Sau thay đổi: gán quyền VRM cho role trong User Responsibilities được lưu vào `role_permissions`
→ `rbac_can($user, 'vrm.assessment.*')` hoạt động.

---

## 11. SoD — bỏ xung đột "TPRM approve vs create"

**Vấn đề:** gán đồng thời `third_party_risk.create` (125) và `third_party_risk.approve.l1` (128)
cho một role bị chặn: `SoD conflict: permissions 125 and 128 (TPRM approve vs create)`.

**Sửa:**

- Migration `database/migrations/121_remove_tprm_approve_create_sod.sql`: xoá cặp khỏi bảng
  `rbac_permission_sod`.
- `includes/rbac_permission_sod.php`: bỏ cặp `third_party_risk.approve.l1` / `third_party_risk.create`
  khỏi `RBAC_PERMISSION_SOD_DEFAULT_PAIRS`.

Các rule SoD khác (risk create vs approve, submit vs approve, admin users vs roles) giữ nguyên.

---

## 12. Migrations & file chính

**Migrations mới**

| File | Mục đích |
|------|----------|
| `120_vrm_permissions_group.sql` | Group quyền VRM/Third-Party cho User Responsibilities |
| `121_remove_tprm_approve_create_sod.sql` | Bỏ SoD cặp TPRM approve vs create |

**File PHP chính**

- `vrm/includes/vrm_api_security.php`, `vrm/includes/vrm_rbac.php`, `vrm/includes/vrm_ui_access.php`
- `vrm/includes/vrm_risk_code.php`, `vrm/includes/risk_template_tables.php`
- `vrm/includes/vrm_risk_templates_panel.php`, `vrm/includes/vrm_risk_templates_modals.php`, `vrm/includes/vrm_risk_templates_scripts.inc.php`
- `vrm/risk_assessment.php`, `vrm/vendor_risk_templates.php`, `vrm/risk_template_tables.php`, `vrm/api/risk_template_tables_api.php`
- `includes/reporting.php`, `includes/config.php`, `includes/rbac_unified_store.php`, `includes/rbac_permission_sod.php`
- `js/simplerisk/vrm_risk_assessment_page.js`

---

## 13. Kiểm thử / xác minh (đã chạy trong container `mbrisk-web`)

- `vrm_user_can_access_vrm_module(122)` (AUDITOR) → `false`; admin/coordinator/RISK_TEAM → `true`.
- `rbac_can_create_vrm_assessment(122)` → `false`.
- `rbac_permission_sod_validate_for_role_save(..., [125, 128], false)` → không ném lỗi.
- Gán VRM/TPRM cho role AUDITOR → `role_permissions` lưu đúng (dotted + legacy alias).
- `get_grouped_permissions()` trả group "VRM / Third-Party" (37 permission).
