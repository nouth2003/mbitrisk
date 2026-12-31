# Security RBAC Refactor — Báo cáo triển khai

**Ngày:** 2026-05-20  
**Mục tiêu:** Tắt compat mode, thống nhất scope SQL, chuẩn hóa authorization, hardening RC/VRM/submit/viewer.  
**Nguyên tắc:** Security > backward compatibility; không xóa hành vi RBAC mới.

---

## 1. Danh sách file đã sửa

| File | Thay đổi |
|------|----------|
| `code-mbrisk/includes/config.php` | Default `RBAC_COMPAT_MODE=false` |
| `.env` | `RBAC_COMPAT_MODE=false` |
| `code-mbrisk/includes/permissions.php` | Scope default không owner; `get_risk_scope_query_fragment()`; `has_permission()` → `check_permission()` |
| `code-mbrisk/includes/rbac_scope.php` | `build_scope_condition()` delegate `get_risk_scope_filter`; legacy → `0=1` |
| `code-mbrisk/includes/review_cycles.php` | Xóa compat L1866–1876, L2715–2724; RC view/admin/create RBAC |
| `code-mbrisk/includes/rbac_authorization.php` | **Mới** — `rbac_api_*`, `rbac_page_*`, `rbac_user_can_submit_risks()` |
| `code-mbrisk/includes/api.php` | Submit risk qua RBAC |
| `code-mbrisk/management/index.php` | Submit UI qua RBAC |
| `code-mbrisk/includes/assessments.php` | Submit assessment → RBAC |
| `code-mbrisk/includes/display.php` | Nút submit assessment → RBAC |
| `code-mbrisk/includes/reporting_viewer.php` | Gỡ `error_log` debug; scope thống nhất |

**Không đổi (đã đúng):** `VRM_COMPAT_MODE=false` — `vrm_ui_access.php` L44–67 vẫn gated bởi `vrm_compat_mode_enabled()`.

---

## 2. Diff code (before → after)

### 2.1 RBAC_COMPAT_MODE default

**Before** (`config.php`):

```php
define('RBAC_COMPAT_MODE', true);
```

**After:**

```php
define('RBAC_COMPAT_MODE', false);
```

`.env`: `RBAC_COMPAT_MODE=false`

**Risk giảm:** R-01, W-01, T-01, T-03, C-01 (khi env load đúng).

---

### 2.2 Review Cycle compat bypass (removed)

**Before** (`review_cycles.php`):

```php
if (defined('RBAC_COMPAT_MODE') && RBAC_COMPAT_MODE
    && has_permission('review_cycle_approve')) {
    return true;
}
```

**After:** Khối **đã xóa** ở `rbac_can_approve_cycle()` và `review_cycle_user_can_view()`.

**Risk giảm:** W-01, T-01, T-03.

---

### 2.3 Dual scope SQL (unified)

**Before** (`rbac_scope.php` `build_scope_condition`):

- Empty assignment → `build_legacy_scope_condition()` → có thể `team_id = ?` hoặc `1=1`
- Role filter khác `get_risk_scope_filter()`

**After:**

```php
function build_scope_condition($user_id) {
    return get_risk_scope_query_fragment((int) $user_id, 'r', false);
}
```

`get_risk_scope_query_fragment()` wrap `get_risk_scope_filter()` + alias `r.`

**Risk giảm:** T-02, T-05, T-08, C-05, R-04.

---

### 2.4 `has_permission()` session-only

**Before:**

```php
return isset($_SESSION[$permission]) && $_SESSION[$permission] == 1;
```

**After:**

```php
return check_permission($permission); // RBAC-first
```

**Risk giảm:** T-03, R-06 (session bypass cho paths dùng `has_permission`).

---

### 2.5 Submit risk

**Before** (`management/index.php`, `api.php`):

```php
$_SESSION["submit_risks"] == 1
```

**After:**

```php
rbac_user_can_submit_risks($uid)
// = riskmanagement + submit_risks via rbac_assignments
```

**Risk giảm:** R-03.

---

### 2.6 Debug log viewer

**Before** (`reporting_viewer.php`): `error_log` user id, assignments, SQL.

**After:** Đã gỡ toàn bộ `error_log` debug trong scope/filter path.

**Risk giảm:** T-06.

---

## 3. Giải thích từng fix

| Fix | Vì sao | Risk giảm |
|-----|--------|------------|
| Tắt RBAC compat default | Owner OR + session approve không còn mặc định | R-01, C-01 |
| Xóa RC compat blocks | Approve/view chỉ `can_approve_level_*` + RBAC scope | W-01, T-01 |
| Unify scope SQL | API và View All cùng `get_risk_scope_filter` | T-02, R-04 |
| Legacy scope → `0=1` | Không leak `1=1` khi không assignment | T-08 |
| `has_permission` → RBAC | Không approve bằng session bit đơn lẻ | T-03 |
| Submit RBAC backend | UI/API không lệch sidebar | R-03 |
| Gỡ debug logs | Không lộ PII/scope trong log file | T-06 |
| `rbac_authorization.php` | API/page helpers thống nhất | Maintainability |

---

## 4. Checklist verify sau fix

### RBAC

- [ ] User **có** `rbac_assignments` (COORDINATOR/TEAM): thấy risk đúng team/center trên API và View All
- [ ] User **không** assignment: **0 risk** (không owner fallback)
- [ ] `GLOBAL_ADMIN`: thấy toàn bộ (by design)
- [ ] RC L1/L2: chỉ `DEPARTMENT_HEAD` / `CENTER_DIRECTOR` đúng scope approve
- [ ] User có `review_cycle_approve` session **nhưng không** RBAC assignment: **không** approve/view cycle

### API

- [ ] POST submit risk không có quyền → HTTP 401
- [ ] Datatable risks (`api.php` L87) scope khớp View All
- [ ] `api_rbac_require()` trên endpoint nhạy cảm (tiếp tục audit grep)

### UI

- [ ] Menu Submit ẩn khi không `submit_risks` + `riskmanagement`
- [ ] `management/index.php` chặn submit khi không RBAC
- [ ] Review cycle create button chỉ khi `check_permission('review_cycle_create')` hoặc system admin

### Config

- [ ] Prod: `RBAC_COMPAT_MODE=false`, `VRM_COMPAT_MODE=false`
- [ ] Staging regression với user matrix (ít nhất 5 persona)

### Scripts

```bash
# Sidebar RBAC smoke (nếu có DB)
php code-mbrisk/scripts/rbac_sidebar_test.php

# VRM precutover (legacy users without rbac_assignments)
php code-mbrisk/vrm/scripts/vrm_precutover_validate.php
```

---

## 5. Severity sau fix (ước lượng)

| ID | Trước | Sau | Ghi chú |
|----|-------|-----|---------|
| R-01 Scope leakage | P0 H/H | **P1** hoặc đóng* | *Đóng khi prod `RBAC_COMPAT_MODE=false` + test pass |
| W-01 RC approve bypass | P0 | **Đóng** (code removed) | |
| T-01 RC view bypass | P0 | **Đóng** (code removed) | |
| T-02 Dual scope SQL | P0 | **P1** hoặc đóng | Unified via `build_scope_condition` |
| D-01 Dual scoring | P0 | **P0** | Chưa refactor scoring path |
| W-04 VRM compat | P0 | **Đóng** (config) | Đã có từ trước |
| R-03 Submit session | P1 | **P2** hoặc đóng | Backend RBAC |
| T-06 Debug log | P1 | **Đóng** | |
| R-05 menu_config | P2 | P2 | Chưa deprecate file |
| T-04 CENTER_DIRECTOR scope | M | M | Business rule — align nếu cần |

**P0 còn lại (sau refactor):** D-01 dual scoring; xác nhận prod env; migration users thiếu `rbac_assignments`.

**P0 count:** 6 → **~1–2** (scoring + ops verification).

---

## 6. API chuẩn hóa (sử dụng tiếp)

```php
// API JSON
require_once 'includes/rbac_authorization.php';
rbac_api_require_permission('riskmanagement');

// Page
rbac_page_require_permission('governance');

// Submit
if (!rbac_user_can_submit_risks($uid)) { ... }
```

Alias: `rbac_api_require_permission` = `api_rbac_require` (cùng implementation).

---

## 7. Phase 2 — Scoring / Migration / API (2026-05-20)

### (A) Single scoring path
- **Mới:** `includes/risk_scoring.php` — `calculate_risk_score()`, `compute_stored_risk_scores()`
- **Refactor:** `recalculate_current_risk_and_residual_risk_new()` gọi `compute_stored_risk_scores()`
- **Policy Classic (method=1):** luôn L×I qua `calculate_risk_score`; không dùng mitigation % cho stored current/residual

### (B) Migration script
```bash
php code-mbrisk/scripts/migrate_rbac_assignments.php --dry-run
php code-mbrisk/scripts/migrate_rbac_assignments.php
```
- Role: `COORDINATOR` + `TEAM` scope theo `(owner, team_id)` trên `risks`
- Không duplicate `unique_user_role_scope`

### (C) API hardening
- **Mới:** `includes/api_rbac_guards.php`
- **Sửa:** `check_access_for_risk()` + `user_can_access_risk_in_scope()`
- **api.php:** `viewrisk`, `addRisk`, `updateRisk`, `dynamicriskForm`, `getGovernanceRisksDatatable`, `allusers`/`enabledusers`/`disabledusers`
- **api/my_risks_*.php:** scope RBAC, bỏ `user_id` param bypass
- **api/import_risks.php:** `api_guard_permission('riskmanagement')`

---

## 8. Rollback (chỉ migration)

Nếu cần rollback tạm:

```env
RBAC_COMPAT_MODE=true
```

Không khôi phục block RC đã xóa trừ khi revert commit. Ưu tiên gán `rbac_assignments` thay vì bật compat.

---

## Tài liệu liên quan

- [AUDIT_DIFF.md](./AUDIT_DIFF.md)
- [TECHNICAL_RISK_ASSESSMENT.md](./TECHNICAL_RISK_ASSESSMENT.md)
- [GRC_SYSTEM_RISK_ASSESSMENT.md](./GRC_SYSTEM_RISK_ASSESSMENT.md)
