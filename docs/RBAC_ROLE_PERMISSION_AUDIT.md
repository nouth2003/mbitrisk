# RBAC Role & Permission Security Audit

**Dự án:** mBrisk / SimpleRisk custom  
**Ngày:** 2026-05-21  
**Kiến trúc hiện tại:** Unified RBAC (`roles` + `role_permissions` + `role_scopes`), strict mode, VIEW `rbac_assignments` → `role_scopes`  
**Legacy (archive):** `_archive_rbac_assignments`, `_archive_role_responsibilities`, `user_business_roles`, `permission_to_user`

---

## Tóm tắt điều hành

| Chỉ số | Giá trị |
|--------|---------|
| Permission catalog | **98** keys |
| Roles trong `roles` | **16** |
| `role_scopes` assignments | **23** (2 users active) |
| User có `user.role_id` (business role) | **2** (chủ yếu ADMIN) |
| Role slug NULL (legacy business name) | **8** — cần backfill `slug` |

**Kết luận chính:** Nghiệp vụ tổ chức (Coordinator / Team Lead / Center Director / Supervisor / Asset Owner / Auditor) **chưa được mô hình hóa tách bạch**. Nhiều role hiện tại **OVER-PERMISSION** (đặc biệt `DEPARTMENT_HEAD`, `RISK_MANAGER`). Thiếu 3 role chuẩn: **RISK_SUPERVISOR**, **ASSET_OWNER**, **AUDITOR**.

---

## Mô hình mục tiêu (tách Permission vs Scope)

```
Permission (role_permissions)     Scope (role_scopes)
─────────────────────────────     ─────────────────────
risk.view, risk.submit              GLOBAL / CENTER / TEAM
review_cycle.create                 + center_id, team_id
vrm.assessment.view
```

- **Permission** = *làm được gì* (module/action).
- **Scope** = *dữ liệu nào* (org boundary). Không thay thế nhau.

Enforcement: `rbac_can($uid, $permission)` + `rbac_can_access_scope($uid, $resource)` / SQL scope fragment từ `role_scopes`.

---

## NHIỆM VỤ 1 — INVENTORY

### 1.1 Bảng `roles` (unified catalog)

| Role (slug / name) | # Permission | Admin flag | Scope đang gán (`role_scopes`) | Nhận xét |
|--------------------|-------------|------------|--------------------------------|----------|
| GLOBAL_ADMIN | 91 | 1 | GLOBAL (1 user) | System — toàn quyền |
| SYSTEM_ADMIN | 91 | 1 | — | Trùng GLOBAL_ADMIN |
| ADMIN (legacy name) | 91 | 1 | — | Trùng business ADMIN, slug NULL |
| RISK_MANAGER | 59 | 0 | — | **Overload** — gần admin, có `system_admin` perm |
| DEPARTMENT_HEAD | 48 | 0 | TEAM ×12 | **Team Lead** thực tế — quá nhiều quyền |
| CENTER_DIRECTOR | 38 | 0 | CENTER ×8 | L2 approve — hợp lý hướng nghiệp vụ |
| RISK_COORDINATOR | 16 | 0 | **Không có** scope row | Chỉ permission, thiếu TEAM scope |
| RISK_ANALYST | 13 | 0 | — | Analyst — không map nghiệp vụ mới |
| governance_manager | 10 | 0 | — | Legacy, slug NULL |
| RISK_OWNER | 6 | 0 | — | Gần **Asset Owner** nhưng thiếu `asset` module đầy đủ |
| team_lead | 4 | 0 | — | **Trùng** DEPARTMENT_HEAD — nên merge |
| RISK_MGMT_VIEWER | 3 | 0 | GLOBAL (1 user) | Gần **Auditor** nhưng quá ít quyền |
| user | 1 | 0 | — | Chỉ `view_risk` |
| compliance_officer | 0 | 0 | — | Rỗng |
| guest | 0 | 0 | — | Rỗng |

### 1.2 `user_business_roles` (legacy catalog — UI Business Role Management)

| value | name | admin | Ghi chú |
|-------|------|-------|---------|
| 1 | ADMIN | 1 | Default system role |
| 6 | RISK_MGMT_VIEWER | 0 | |
| 7 | RISK_COORDINATOR | 0 | |
| 8 | RISK_OWNER | 0 | |
| 9 | DEPARTMENT_HEAD | 0 | |
| 10 | CENTER_DIRECTOR | 0 | |
| 11 | RISK_MANAGER | 0 | |
| 12 | RISK_ANALYST | 0 | |
| 13 | SYSTEM_ADMIN | 1 | |

**Gap:** 8 role trong `roles` không có `legacy_business_role_value` (governance_manager, team_lead, …). User chỉ gán business role qua `user.role_id` (2 users) — phần lớn quyền hiệu lực từ **`role_scopes` + role của scope role**.

### 1.3 Permission catalog (98 keys) — nhóm chính

| Nhóm | Ví dụ keys | Count ~ |
|------|------------|--------|
| Core access | `access`, `system_admin` | 2 |
| Risk (legacy) | `riskmanagement`, `modify_risks`, `submit_risks`, `viewrisks`, `view_all_risks` | 15+ |
| Risk (dotted — mới) | `risk.view`, `risk.create`, `risk.edit`, `risk.submit`, `risk.approve` | 9 |
| Review cycle | `review_cycle_create`, `manage_review_cycle`, `review_cycle_*` | 6 |
| Approve levels | `approve_level1`, `approve_level2`, `review_cycle_approve` | 3 |
| Governance / compliance | `governance`, `governance.*`, `compliance`, `asset` | 15+ |
| VRM (dual namespace) | `vrm.assessment.*` **và** `vrm_assessment_*` | 16 |
| Admin module | `admin.users`, `admin.roles`, … | 4 |

---

## NHIỆM VỤ 2 — PHÂN LOẠI THEO NGHIỆP VỤ MỤC TIÊU

| Role nghiệp vụ | Map hiện tại | Phân loại | Lý do |
|----------------|--------------|-----------|-------|
| **Risk Coordinator** | `RISK_COORDINATOR` | **UNDER + MISALIGNED** | Có submit/modify nhưng **không có `role_scopes` TEAM**; có VRM approve (sai) |
| **Team Lead (L1)** | `DEPARTMENT_HEAD` @ TEAM | **OVER-PERMISSION** | Có `approve_level2`, `manage_review_cycle`, VRM admin, governance write |
| **Center Director (L2)** | `CENTER_DIRECTOR` @ CENTER | **PARTIAL OK** | Có `approve_level2`; vẫn thừa governance/modify framework |
| **Risk Supervisor** | `RISK_MANAGER` (lệch) | **MISALIGNED + OVER** | Có approve L1/L2, `system_admin` perm; thiếu tách supervisor thuần |
| **Asset Owner** | `RISK_OWNER` | **UNDER** | Thiếu `asset` đầy đủ; không có scope pattern rõ |
| **Auditor** | `RISK_MGMT_VIEWER` @ GLOBAL | **UNDER** | Chỉ 3 permission; thiếu compliance/governance read |

| Role hệ thống | Phân loại |
|---------------|-----------|
| GLOBAL_ADMIN / SYSTEM_ADMIN / ADMIN | OK (system) — giữ tách biệt với nghiệp vụ |

---

## NHIỆM VỤ 3 — ĐỀ XUẤT CHUẨN HÓA TỪNG ROLE

### Risk Coordinator → giữ `RISK_COORDINATOR` (slug chuẩn hóa)

| Hành động | Chi tiết |
|-----------|----------|
| **Giữ** | Slug `RISK_COORDINATOR` |
| **Sửa** | Permission set thu gọn; **bắt buộc** gán `role_scopes` TEAM |
| **Remove** | `vrm.assessment.approve_*`, `vrm.template.admin`, `approve_level*` |

**Permission chuẩn (đề xuất):**

- `risk.view`, `risk.create`, `risk.edit`, `risk.submit` (hoặc alias legacy: `viewrisks`, `modify_risks`, `submit_risks`)
- `riskmanagement` (sidebar)
- `vrm.assessment.view`, `vrm.assessment.create`, `vrm.assessment.edit`, `vrm.assessment.submit` (nếu coordinator làm VRM operational)

**Scope:** `TEAM` only (mỗi user 1+ team assignment).

---

### Team Lead → chuẩn hóa `TEAM_LEAD` (thay alias `DEPARTMENT_HEAD`)

| Hành động | Chi tiết |
|-----------|----------|
| **Tách** | Đổi slug `DEPARTMENT_HEAD` → `TEAM_LEAD` (migration alias row) |
| **Merge** | Xóa role `team_lead` (4 perms) vào `TEAM_LEAD` |
| **Remove** | `approve_level2`, `manage_review_cycle`, `review_cycle_create/delete`, VRM template admin, governance write |

**Permission chuẩn:**

- `risk.view`, `risk.approve.level1` (map từ `approve_level1`)
- `review_cycle.view` (read-only on cycles)
- Optional: `vrm.assessment.approve_l1` only

**Scope:** `TEAM` — **không** GLOBAL/CENTER.

---

### Center Director → giữ `CENTER_DIRECTOR`

**Permission chuẩn:**

- `risk.view`, `risk.approve.level2` (`approve_level2`)
- `governance.view`, `review_cycle.view`
- Optional read-only compliance: `compliance`, `view_exception`

**Remove:** `modify_risks`, `submit_risks`, `manage_review_cycle`, `review_cycle_create/delete`, VRM write/admin.

**Scope:** `CENTER` only.

---

### Risk Supervisor → **TẠO MỚI** `RISK_SUPERVISOR`

| Hành động | Chi tiết |
|-----------|----------|
| **Tạo mới** | Role slug `RISK_SUPERVISOR` |
| **Tách** | Tách permission từ `RISK_MANAGER` — **không** migrate users tự động |

**Permission chuẩn:**

- `risk.view`, `risk.edit`, `view_all_risks` (xem/sửa mọi risk — scope GLOBAL)
- `review_cycle.create`, `review_cycle.update`, `review_cycle.delete`
- `third_party_risk.create`, `third_party_risk.update`, `third_party_risk.delete` (map `vrm.assessment.*` không approve)
- `riskmanagement`, `risk_reporting`, `governance.view`

**Explicit DENY (không gán):**

- `approve_level1`, `approve_level2`, `review_cycle_approve`, `vrm.assessment.approve_l1/l2`

**Scope:** `GLOBAL` only.

---

### Asset Owner → **TẠO MỚI** `ASSET_OWNER` (hoặc rename `RISK_OWNER`)

**Permission chuẩn:**

- `asset` (module)
- `risk.view` (scoped)
- `viewrisks` (legacy alias)
- Không: `modify_risks` toàn cục, không approve

**Scope:** `TEAM` hoặc `CENTER` (theo asset ownership).

---

### Auditor → **TẠO MỚI** `AUDITOR`

**Permission chuẩn:**

- `risk.view`, `view_all_risks` (read)
- `compliance`, `governance.view`, `governance.reports`
- `review_cycle.view`
- `vrm.assessment.view`
- Không: mọi `modify_*`, `submit_*`, `approve_*`, `delete_*`

**Scope:** `GLOBAL` | `CENTER` | `TEAM` (read-only, chọn một tier per assignment).

> **Cập nhật 2026-08-17:** allowlist strict của AUDITOR trong `includes/config.php`
> (`$GLOBALS['rbac_role_allowed_permissions']`) đã được bổ sung đầy đủ key VRM/third-party/TPRM để
> admin có thể gán các quyền này qua **User Responsibilities** nếu cần (trước đó bị
> `rbac_store_enforce_role_allowed_permissions()` xoá). Các quyền VRM/Third-Party/TPRM cũng được gom
> vào permission group **"VRM / Third-Party"** (migration `120_vrm_permissions_group.sql`). Việc AUDITOR
> *mặc định* vẫn là read-only; allowlist chỉ nới giới hạn gán quyền, không tự cấp quyền.
> Xem [CHANGELOG_2026-08-17_VRM_RBAC.md](./CHANGELOG_2026-08-17_VRM_RBAC.md).

---

## NHIỆM VỤ 4 — CHUẨN HÓA NAMING PERMISSION

### 4.1 Chuẩn đề xuất (dotted, namespaced)

| Domain | Chuẩn mới | Legacy hiện có (giữ alias) |
|--------|-----------|---------------------------|
| Risk | `risk.view`, `risk.create`, `risk.edit`, `risk.submit`, `risk.delete` | `viewrisks`, `modify_risks`, `submit_risks`, `riskmanagement` |
| Approve | `risk.approve.level1`, `risk.approve.level2` | `approve_level1`, `approve_level2` |
| Review cycle | `review_cycle.view`, `review_cycle.create`, `review_cycle.update`, `review_cycle.delete` | `review_cycle_create`, `manage_review_cycle`, `review_cycle_delete`, `review_cycle_approve` |
| Third party / VRM | `third_party_risk.view`, `.create`, `.update`, `.delete`, `.approve.l1`, `.approve.l2` | `vrm.assessment.*`, `vrm_assessment_*` (trùng) |
| Asset | `asset.view`, `asset.update` | `asset` |
| Governance | `governance.view`, `governance.edit`, `governance.reports` | `governance`, `governance.*` |
| System | `system.admin` | `system_admin`, `admin` |

### 4.2 Trùng / legacy / nên deprecate

| Issue | Keys | Đề xuất |
|-------|------|---------|
| VRM duplicate | `vrm.assessment.view` vs `vrm_assessment_view` | Chỉ dùng `vrm.*`; alias trong `RBAC_UNIFIED_PERMISSION_ALIASES` |
| Risk duplicate | `risk.edit` vs `modify_risks` vs `updaterisks` | Alias → một canonical `risk.edit` |
| Approve duplicate | `risk.approve` vs `approve_level1` vs `review_cycle_approve` | Tách rõ L1/L2/cycle |
| Unused / empty roles | `compliance_officer`, `guest` | Không gán hoặc xóa role row |
| Dangerous | `system_admin` on **RISK_MANAGER** | **Remove ngay** khỏi non-system roles |

---

## NHIỆM VỤ 5 — SCOPE VALIDATION (`role_scopes`)

### 5.1 Phân bố hiện tại

| scope_type | role slug | count |
|------------|-----------|-------|
| GLOBAL | GLOBAL_ADMIN | 1 |
| GLOBAL | RISK_MGMT_VIEWER | 1 |
| CENTER | CENTER_DIRECTOR | 8 |
| TEAM | DEPARTMENT_HEAD | 12 |

**Không có scope row:** `RISK_COORDINATOR`, `RISK_MANAGER`, `RISK_OWNER`, `RISK_ANALYST`.

### 5.2 Sai / rủi ro scope

| Vấn đề | Evidence | Mức độ |
|--------|----------|--------|
| User `admin` (id=9) vừa GLOBAL_ADMIN vừa 7× CENTER_DIRECTOR vừa 12× DEPARTMENT_HEAD | `role_scopes` query | **HIGH** — xung đột segregation of duty |
| Team Lead role có permission L2 (`approve_level2` in DEPARTMENT_HEAD set) | `role_permissions` | **HIGH** |
| Coordinator không có TEAM scope | No rows | **MEDIUM** — scope chỉ từ SQL risk.owner? |
| RISK_MGMT_VIEWER = GLOBAL read | OK nếu là Auditor org-wide | LOW |

### 5.3 Quy tắc scope chuẩn (đề xuất enforce trong API)

| Role | Allowed scope_type |
|------|-------------------|
| RISK_COORDINATOR | TEAM |
| TEAM_LEAD | TEAM |
| CENTER_DIRECTOR | CENTER |
| RISK_SUPERVISOR | GLOBAL |
| ASSET_OWNER | TEAM or CENTER |
| AUDITOR | GLOBAL, CENTER, or TEAM (read-only) |
| GLOBAL_ADMIN | GLOBAL |

---

## NHIỆM VỤ 6 — RỦI RO BẢO MẬT

| # | Rủi ro | Evidence | Khuyến nghị |
|---|--------|----------|-------------|
| 1 | **Non-admin role có `system_admin` permission** | `RISK_MANAGER` → `system_admin` in `role_permissions` | Remove; audit all roles |
| 2 | **Team scope + L2 approve** | `DEPARTMENT_HEAD` has `approve_level2` | Remove L2 from TEAM_LEAD set |
| 3 | **Auditor có thể modify** | Nếu gán nhầm `RISK_MANAGER` permissions | Role AUDITOR template read-only only |
| 4 | **Supervisor có approve** | `RISK_MANAGER` has `approve_level1/2` | Tách RISK_SUPERVISOR without approve keys |
| 5 | **Multi-role SoD violation** | User 9: GLOBAL + CENTER + TEAM roles | Tách user admin system vs business personas |
| 6 | **Hardcode role strings** | `review_cycles.php`: `DEPARTMENT_HEAD`, `COORDINATOR`, `GLOBAL_ADMIN` | Đổi sang `TEAM_LEAD`, `RISK_COORDINATOR`, constants |
| 7 | **Dual permission paths** | `check_permission()` shim + `rbac_can()` | Migrate API → `rbac_authorize()` only |
| 8 | **98 permissions, role có 48–91** | Khó audit | Template per role (≤15 per role) |

---

## NHIỆM VỤ 7 — OUTPUT FIX (ĐỀ XUẤT, KHÔNG APPLY TRỰC TIẾP)

### 7.1 SQL migration — **đã triển khai** (`migrations/unified_rbac/006_rbac_business_roles_normalize.sql`)

```sql
-- A) New permissions (dotted naming)
INSERT IGNORE INTO permissions (`key`, `name`, `description`, `order`) VALUES
('risk.approve.level1', 'Approve Risk L1', 'Team Lead approval', 200),
('risk.approve.level2', 'Approve Risk L2', 'Center Director approval', 201),
('review_cycle.view', 'View Review Cycles', '', 210),
('review_cycle.create', 'Create Review Cycle', '', 211),
('review_cycle.update', 'Update Review Cycle', '', 212),
('review_cycle.delete', 'Delete Review Cycle', '', 213),
('third_party_risk.view', 'View Third Party Risk', '', 220),
('third_party_risk.create', 'Create Third Party Risk', '', 221),
('third_party_risk.update', 'Update Third Party Risk', '', 222),
('third_party_risk.delete', 'Delete Third Party Risk', '', 223),
('asset.view', 'View Assets', '', 230),
('asset.update', 'Update Assets', '', 231);

-- B) New roles
INSERT IGNORE INTO roles (slug, name, description, is_system_admin) VALUES
('RISK_SUPERVISOR', 'Risk Supervisor', 'Global oversight, no approval', 0),
('TEAM_LEAD', 'Team Lead', 'Approve L1, TEAM scope', 0),
('ASSET_OWNER', 'Asset Owner', 'Asset and related risk read/update', 0),
('AUDITOR', 'Auditor', 'Read-only audit and reporting', 0);

-- C) Remove dangerous permission from RISK_MANAGER (example)
DELETE rp FROM role_permissions rp
INNER JOIN roles r ON r.id = rp.role_id
INNER JOIN permissions p ON p.id = rp.permission_id
WHERE r.name = 'RISK_MANAGER' AND p.`key` = 'system_admin';

-- D) Template role_permissions: use scripts/seed_rbac_business_templates.php
--    (per-role INSERT SELECT from permissions WHERE key IN (...))
```

**Backward compatibility:** Giữ alias trong `rbac_unified_resolve_permission()`; không xóa legacy keys ngay.

### 7.2 Files cần sửa (ưu tiên)

| Ưu tiên | File | Lý do |
|---------|------|-------|
| P0 | `includes/review_cycles.php` | Hardcode `rbac_assignments` / role slugs; approve L1/L2 |
| P0 | `includes/permissions.php` | `can_approve_level_*`, `get_risk_scope_filter` |
| P0 | `admin/business_role_management.php` | CRUD `role_responsibilities` legacy |
| P1 | `includes/api.php`, `api/v2/includes/*.php` | `check_permission` → `rbac_api_authorize` |
| P1 | `includes/display.php`, `includes/menu_config.php` | Menu gates |
| P1 | `vrm/includes/vrm_rbac.php` | Role slug COORDINATOR vs RISK_COORDINATOR |
| P2 | `includes/review_cycles.php` (INSERT rbac_assignments) | Ghi `role_scopes` only |
| P2 | `admin/access_control_management.php` | UI role list → `roles.slug` |
| P2 | `scripts/seed_rbac_test_data.php` | Test data alignment |

**`check_permission` call sites (~35+):** `display.php`, `api/v2/governance.php`, `api/v2/assets.php`, `api/v2/compliance.php`, `api/v2/risks.php`, `api/v2/reporting.php` — thay bằng `rbac_can` / `rbac_authorize`.

### 7.3 Before / After (ví dụ TEAM_LEAD)

| | Before (`DEPARTMENT_HEAD`) | After (`TEAM_LEAD`) |
|---|---------------------------|---------------------|
| Permissions | 48 (governance, VRM admin, L2, …) | ~6–8 (view, approve L1, cycle view) |
| Scope | TEAM | TEAM |
| Approve L2 | Có | **Không** |
| VRM template admin | Có | **Không** |

---

## NHIỆM VỤ 8 — FINAL MATRIX (TARGET STATE)

| Role | Permission chính | Scope | Mô tả |
|------|------------------|-------|-------|
| **RISK_COORDINATOR** | `risk.view`, `risk.create`, `risk.edit`, `risk.submit` | TEAM | Điều phối rủi ro trong team |
| **TEAM_LEAD** | `risk.view`, `risk.approve.level1` | TEAM | Phê duyệt cấp 1 |
| **CENTER_DIRECTOR** | `risk.view`, `risk.approve.level2`, `governance.view` | CENTER | Phê duyệt cấp 2 / center |
| **RISK_SUPERVISOR** | `risk.view`, `risk.edit`, `review_cycle.*`, `third_party_risk.*` (no approve) | GLOBAL | Giám sát toàn cục, không approve |
| **ASSET_OWNER** | `asset.view`, `asset.update`, `risk.view` | TEAM / CENTER | Tài sản và risk liên quan |
| **AUDITOR** | `risk.view`, `compliance`, `governance.view`, `governance.reports` | GLOBAL / CENTER / TEAM | Chỉ đọc, báo cáo |
| **GLOBAL_ADMIN** | `system.admin` (+ break-glass) | GLOBAL | Quản trị hệ thống |

---

## Kiến trúc enforcement (đã có — nên duy trì)

```
Request → api_secure_init() → rbac_authorize($perm, $resource?)
                ↓                      ↓
           401 unauthenticated    rbac_can (role_permissions)
                                    rbac_can_access_scope (role_scopes)
```

- **Không** session permission fallback (`RBAC_UNIFIED_STRICT=true`).
- **Không** dùng `user.admin` làm cổng chính.
- API: 401/403 JSON chuẩn (`api_rbac_forbidden`).

---

## Lộ trình triển khai đề xuất (không phá prod)

| Phase | Việc | BC |
|-------|------|-----|
| 1 | Remove `system_admin` từ non-system roles | An toàn ngay |
| 2 | INSERT permissions dotted + alias map | Giữ legacy keys |
| 3 | Tạo roles mới + template `role_permissions` | Song song |
| 4 | Migrate `role_scopes` (TEAM_LEAD rename) | VIEW `rbac_assignments` |
| 5 | Refactor `review_cycles.php` hardcode | Cần test |
| 6 | API `check_permission` → `rbac_authorize` | Theo module |
| 7 | Deprecate duplicate `vrm_assessment_*` keys | Sau VRM cutover |

---

## SUCCESS CRITERIA — Đánh giá hiện trạng

| Tiêu chí | Đạt? |
|----------|------|
| Mỗi role đúng nghiệp vụ | ❌ Cần phase 2–3 |
| Không over-permission | ❌ DEPARTMENT_HEAD, RISK_MANAGER |
| Scope hợp lý | ⚠️ Một phần — thiếu scope cho Coordinator |
| Audit / compliance ready | ⚠️ Cần template + SoD rules |
| Unified RBAC, no session fallback | ✅ Đã bật strict |
| API 401/403 | ✅ `api_rbac_*` / `rbac_authorize` |

---

*Tài liệu đề xuất — không thay đổi code/runtime. Thực thi qua migration + PR có test plan và rollback (`006` + revert role_permissions).*
