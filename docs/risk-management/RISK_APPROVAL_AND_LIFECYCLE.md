# Risk Lifecycle & Multi-Level Approval Workflow

Tài liệu mô tả mô hình **lifecycle nghiệp vụ** (`lifecycle_stage`), lớp **phê duyệt** (`approval_status`) tách khỏi **trạng thái kỹ thuật** SimpleRisk (`status`), cùng UI và reporting liên quan.

**Liên quan:**

- Migration SQL: `docs/migrations/022_risk_lifecycle_stage.sql`, `docs/migrations/023_risk_approval_workflow.sql`, `docs/migrations/024_approval_rule_engine.sql`, `docs/migrations/025_approval_rule_business_roles.sql`, `docs/migrations/026_approval_rule_legacy_column_cleanup.sql`, `docs/migrations/027_approval_team_leader_assignments.sql`, `docs/migrations/028_approval_status_enum.sql`, `docs/migrations/029_approval_workflow_engine.sql`
- Upgrade: `includes/upgrade.php` (`upgrade_from_20260710001` … `upgrade_from_20260717001`)
- **Upgrade guide (ENUM + Pending Approvals):** `docs/risk-management/APPROVAL_STATUS_ENUM_UPGRADE.md`
- **Upgrade guide (Workflow Engine + SLA):** `docs/risk-management/APPROVAL_WORKFLOW_ENGINE_UPGRADE.md`
- **Kiến trúc workflow engine:** `docs/risk-management/APPROVAL_WORKFLOW_ENGINE.md`
- Config: `config/approval.php`
- Admin: `/admin/approval_rules.php`, `/admin/business_role_management.php`
- Pending approvals: `/risk/pending_approvals.php` (legacy `/reports/approval_dashboard.php` → redirect)

---

## 1. Tổng quan kiến trúc

SimpleRisk gốc dùng một trường `status` cho nhiều mục đích (lifecycle, mitigation, governance). Refactor này **bổ sung** (additive), không xóa hay đổi tên `status`.

| Khái niệm | Trường DB | Vai trò |
|-----------|-----------|---------|
| **Technical status** | `risks.status` | Workflow gốc SimpleRisk: New, Mitigation Planned, Closed, … |
| **Approval workflow** | `risks.approval_status`, `approval_level`, … | Phê duyệt đa cấp, tách khỏi status |
| **Business lifecycle** | `risks.lifecycle_stage` | Dashboard, pie chart, báo cáo nghiệp vụ |

```
status (kỹ thuật)  ──┐
                      ├──► derive_lifecycle_stage() ──► lifecycle_stage
approval_status  ────┘         (sync sau mỗi thay đổi)
```

---

## 2. Lifecycle stages

| `lifecycle_stage` | Nhãn UI | Nguồn |
|-------------------|---------|-------|
| `draft` | Draft | `approval_status = REJECTED`; `Untreated` không còn map sang submitted |
| `submitted` | Submitted | `approval_status = PENDING` |
| `approved` | Approved | `approval_status = APPROVED` **hoặc** `status = Mgmt Reviewed` |
| `active` | Active | `status = Mitigation Planned` |
| `treated` | Treated | `status = Treated` |
| `closed` | Closed | `status = Closed` |
| `reopened` | Reopened | `status = Reopened` |

**Ưu tiên:** Trạng thái mitigation/đóng (`Closed`, `Mitigation Planned`, …) vẫn do `status` quyết định để không phá workflow mitigation hiện có.

---

## 3. Approval workflow

### 3.1. Trạng thái phê duyệt

| `approval_status` | Ý nghĩa |
|-------------------|---------|
| `PENDING` | Đang chờ phê duyệt tại `approval_level` hiện tại (risk mới tạo cũng là PENDING) |
| `APPROVED` | Đã phê duyệt đủ cấp |
| `REJECTED` | Bị từ chối (có thể gửi lại) |
| `ESCALATED` | Quá hạn SLA; step đã chuyển approver khác (vẫn chờ hành động) |

> **Từ `20260717-001`:** `draft` không còn trong ENUM. Xem `APPROVAL_STATUS_ENUM_UPGRADE.md`.  
> **Từ `20260718-001`:** Workflow engine (instances/steps/SLA). Xem `APPROVAL_WORKFLOW_ENGINE_UPGRADE.md`.

### 3.2. Luồng đa cấp (mặc định 2 cấp)

Setting: `risk_approval_max_level` (mặc định `2`).

```
PENDING (L1) ──approve L1──► PENDING (L2) ──approve L2──► APPROVED
     │                              │
     └──────── reject ──────────────┴──► REJECTED ──submit──► PENDING (L1)
```

- **Tạo risk:** `status = new`, `approval_status = PENDING`, `approval_level = 1` — chain build tự động.
- **Submit (resubmit):** Chỉ từ `REJECTED` → `PENDING`, `approval_level = 1`.
- **Approve L1** (khi `max_level > 1`): tăng `approval_level` lên 2, vẫn `PENDING`.
- **Approve cấp cuối:** `approval_status = APPROVED`, ghi `approved_by`, `approved_at`.
- **Reject:** `approval_status = REJECTED`, `approval_level = 0` — bắt buộc comment.

### 3.3. Bảng audit

`risk_approval_history` ghi mọi transition:

| Cột | Mô tả |
|-----|-------|
| `action` | `submit`, `approve`, `reject` |
| `approval_level` | Cấp tại thời điểm hành động |
| `from_approval_status` / `to_approval_status` | Chuyển trạng thái phê duyệt |
| `from_status` / `to_status` | `status` kỹ thuật (thường không đổi) |
| `actor_user_id`, `comments`, `created_at` | Người thực hiện, ghi chú, thời gian |

---

## 4. Database

### 4.1. Migration lifecycle (`20260711-001`)

```sql
ALTER TABLE risks ADD COLUMN lifecycle_stage VARCHAR(50);
-- Backfill qua upgrade_from_20260710001
```

### 4.2. Migration approval (`20260712-001`)

```sql
ALTER TABLE risks ADD COLUMN approval_status VARCHAR(50) DEFAULT 'draft';
ALTER TABLE risks ADD COLUMN approval_level TINYINT UNSIGNED DEFAULT 0;
ALTER TABLE risks ADD COLUMN approved_by INT UNSIGNED NULL;
ALTER TABLE risks ADD COLUMN approved_at DATETIME NULL;

CREATE TABLE risk_approval_history ( ... );
```

### 4.3. Chạy upgrade

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php
```

Kiểm tra:

```bash
docker exec mbrisk-db mariadb -u mbriskuser -p<password> mbriskdata \
  -e "SELECT value FROM settings WHERE name='db_version';
      SHOW COLUMNS FROM risks LIKE 'approval%';
      SHOW COLUMNS FROM risks LIKE 'lifecycle_stage';"
```

Kỳ vọng: `db_version >= 20260718-001` (workflow engine + SLA).

### 4.4. Migration approval_status ENUM (`20260717-001`)

**File:** `docs/migrations/028_approval_status_enum.sql`  
**Guide:** `docs/risk-management/APPROVAL_STATUS_ENUM_UPGRADE.md`

| Thay đổi | Chi tiết |
|----------|----------|
| `risks.approval_status` | `ENUM('PENDING','APPROVED','REJECTED')` DEFAULT `PENDING` |
| Backfill | `draft`/`pending` → `PENDING`; `approved` → `APPROVED`; `rejected` → `REJECTED` |
| `submit_risk()` | Risk mới: `status=new`, `approval_status=PENDING`, auto `build_approval_chain()` |
| UI | Pending Approvals tại `/risk/pending_approvals.php` |

### 4.4b. Migration approval workflow engine (`20260718-001`)

**File:** `docs/migrations/029_approval_workflow_engine.sql`  
**Guide:** `docs/risk-management/APPROVAL_WORKFLOW_ENGINE_UPGRADE.md`  
**Architecture:** `docs/risk-management/APPROVAL_WORKFLOW_ENGINE.md`

| Thay đổi | Chi tiết |
|----------|----------|
| `risks` | `approval_required`, `last_approval_at`; `approval_status` → `VARCHAR(20)` (+ `ESCALATED`) |
| Bảng mới | `approval_instances`, `approval_steps`, `approval_logs` |
| `submit_risk()` | `approval_workflow_start_on_risk_created()` sau chain build |
| Re-approval | `trigger_re_approval()` từ `update_risk()` / `update_mitigation()` |
| Cron | `cron/check_approval_sla.php` (hourly) |
| Access | `can_user_approve_risk()` ưu tiên `approval_steps` pending |

### 4.5. Migration approval rule engine (`20260713-001`)

**File:** `docs/migrations/024_approval_rule_engine.sql`

| Bảng | Mô tả |
|------|-------|
| `approval_rules` | Rule theo score range, team, category, priority |
| `risk_approvals` | Chain phê duyệt per-risk (approver, level, status) |
| `approval_rule_logs` | Audit rule match khi submit / tạo risk |

Phiên bản đầu dùng cột string `approver_level_*_role` — **đã thay bằng business roles** ở `20260714-001`.

### 4.6. Migration business roles (`20260714-001` → `20260715-001`)

**Files:** `docs/migrations/025_approval_rule_business_roles.sql`, `026_approval_rule_legacy_column_cleanup.sql`

| Thay đổi | Chi tiết |
|----------|----------|
| Bảng mới | `approval_rule_levels` (`rule_id`, `level`, `business_role_id`) |
| Bổ sung | `risk_approvals.business_role_id` (audit + RBAC) |
| Bỏ cột | `approval_rules.approver_level_1_role`, `_2_`, `_3_` |

**Upgrade functions:**

| `db_version` trước | Function | `db_version` sau |
|--------------------|----------|------------------|
| `20260712-001` | `upgrade_from_20260712001` | `20260713-001` |
| `20260713-001` | `upgrade_from_20260713001` | `20260714-001` |
| `20260714-001` | `upgrade_from_20260714001` | `20260715-001` |

### 4.7. Kiểm tra sau upgrade

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php
```

```bash
docker exec mbrisk-db mariadb -u mbriskuser -p<password> mbriskdata -e "
  SELECT value FROM settings WHERE name='db_version';
  SHOW TABLES LIKE 'approval%';
  SHOW COLUMNS FROM approval_rules;
  SELECT COUNT(*) AS level_rows FROM approval_rule_levels;
  SELECT value, name FROM user_business_roles ORDER BY name;
"
```

Kỳ vọng:

- `db_version` = `20260718-001` (hoặc cao hơn)
- `approval_rules` **không** còn cột `approver_level_*_role`
- `approval_rule_levels` tồn tại
- `user_business_roles` có dữ liệu (dropdown admin dùng bảng này)

---

## 5. Module backend

### 5.1. `includes/risk_lifecycle.php`

| Hàm | Mô tả |
|-----|-------|
| `derive_lifecycle_stage($status, $approval_status, $approval_level)` | **Single source of truth** cho lifecycle |
| `map_status_to_lifecycle($status)` | Legacy fallback khi chưa có cột approval |
| `sync_risk_lifecycle_stage()` | Deprecated → gọi `sync_lifecycle_from_approval_and_status()` |
| `risk_lifecycle_open_where_sql()` / `risk_lifecycle_closed_where_sql()` | SQL filter open/closed cho reporting |
| `risk_lifecycle_submitted_where_sql()` | KPI “Submitted risks” |

### 5.2. `includes/risk_approval.php`

| Hàm | Mô tả |
|-----|-------|
| `submit_for_approval($risk_id, $user_id, $comments?)` | Gửi phê duyệt |
| `approve_risk($risk_id, $user_id, $comments?)` | Phê duyệt cấp hiện tại |
| `reject_risk($risk_id, $user_id, $comments)` | Từ chối (bắt buộc comment) |
| `can_user_approve_risk($user_id, $risk_id)` | User có `approval_steps` pending hoặc legacy approver |
| `can_approve($user_id, $level, $risk?)` | RBAC: `approve_level1` / `approve_level2` + scope |
| `sync_lifecycle_from_approval_and_status($db, $risk_id)` | Cập nhật `lifecycle_stage` |
| `risk_approval_is_edit_locked($risk)` | `true` khi `approval_status = approved` |
| `get_risk_approval_history_rows($display_risk_id)` | Lịch sử phê duyệt |

**Sync lifecycle** được gọi sau mọi thay đổi `status` trong `includes/functions.php` (`submit_risk`, `submit_mitigation`, `close_risk`, `reopen_risk`, `update_risk_status`, …) và sau mỗi hành động approval.

### 5.3. `includes/approval_workflow_engine.php`

| Hàm | Mô tả |
|-----|-------|
| `create_approval_instance()` | Chu kỳ phê duyệt mới (v1 hoặc re-approval) |
| `approveRisk()` / `rejectRisk()` | Cập nhật `approval_steps` + instance |
| `trigger_re_approval()` | Mở lại approval khi sửa trường quan trọng |
| `check_sla()` / `escalateApproval()` | Cron SLA và escalation |
| `approval_workflow_engine_ready()` | False khi thiếu bảng → fallback legacy |

---

## 6. UI

### 6.1. Trang chi tiết risk

**File:** `management/view.php` → `partials/overview.php`

Panel approval (khi cột DB sẵn sàng):

- Badge trạng thái (xám / vàng / xanh / đỏ)
- Progress: `L1 → L2 → Approved`
- Nút: Submit for Approval / Approve L{n} / Reject
- Bảng Approval History

### 6.2. Controller

**File:** `management/approval_action.php`

| POST `approval_action` | Hành động |
|------------------------|-----------|
| `submit` | `submit_for_approval()` |
| `approve` | `approve_risk()` |
| `reject` | `reject_risk()` |

- CSRF: `include_csrf_magic()`
- Session + `check_risk_access_permission()`
- Approve/Reject: kiểm tra `can_approve()`
- Redirect về risk detail + flash alert

### 6.3. UI helpers

**File:** `includes/risk_approval_ui.php`

- `render_approval_badge()`
- `render_approval_progress()`
- `render_approval_actions()`
- `render_approval_history()`
- `render_approval_panel()`
- `render_approval_edit_lock_warning()`

### 6.4. Khóa chỉnh sửa khi approved

Khi `approval_status = approved`:

- Ẩn nút **Edit Details**
- Chặn edit tab Details & inherent scoring (UI + API)
- API `saveDetails` và `api_ce_update_score` trả 403 qua `risk_approval_guard_edit_or_fail()`

**Không khóa** tab Mitigation / Target Risk / Review.

---

## 7. RBAC

### 7.1. Legacy permission-based approval

| Hành động | Quyền |
|-----------|-------|
| Submit | Owner risk **hoặc** `modify_risks` |
| Approve L1 | `can_approve($user, 1, $risk)` → `approve_level1` + team scope |
| Approve L2 | `can_approve($user, 2, $risk)` → `approve_level2` + center scope |
| System admin | Bypass qua `rbac_can('system_admin')` |

Không tự phê duyệt risk do chính mình submit (`can_approve_level_1/2`).

### 7.2. Business role chain (khi `risk_approvals` chain tồn tại)

Khi risk đã submit và `build_approval_chain()` tạo rows trong `risk_approvals`:

- `can_approve()` ưu tiên `approval_rule_user_can_approve_at_level()` — user phải có row `pending` tại level hiện tại **và** vẫn giữ business role tương ứng (`user.role_id` hoặc `risk.owner` cho role Risk Owner).
- Đổi gán business role trong User Management → ảnh hưởng approval **khi submit lại** risk (chain được rebuild).

---

## 8. Dynamic Approval Rule Engine

### 8.1. Tổng quan

Rule engine chọn rule theo context risk (score, team, category, asset, `condition_json`), rồi resolve approvers từ **Business Roles** đã cấu hình trong Business Role Management.

```
business_role_management.php
        ↓
user_business_roles (catalog: value, name)
        ↓
approval_rule_levels.business_role_id
        ↓
user.role_id (+ team filter FIND_IN_SET)
        ↓
resolve_approvers_by_business_role()
        ↓
risk_approvals (approver_id, business_role_id, level, status)
```

**Không** tạo hệ role mới — reuse `user_business_roles` từ `/admin/business_role_management.php`.

> **Lưu ý:** Bảng `business_roles` (rename legacy) có thể tồn tại nhưng **rỗng**. Engine luôn ưu tiên `user_business_roles`.

### 8.2. Bảng `approval_rules`

| Cột | Mô tả |
|-----|-------|
| `name` | Tên rule |
| `min_risk_score` / `max_risk_score` | Khoảng điểm (nullable = any) |
| `team_id` / `risk_category` / `asset_id` | Filter tùy chọn |
| `required_levels` | Số cấp cao nhất (derived từ levels) |
| `priority` | Rule cụ thể hơn = priority cao hơn |
| `condition_json` | Điều kiện nâng cao (AND/OR, score, field) |
| `is_active` | Bật/tắt rule |

### 8.3. Bảng `approval_rule_levels`

| Cột | Mô tả |
|-----|-------|
| `rule_id` | FK → `approval_rules.id` |
| `level` | 1, 2, 3, … |
| `business_role_id` | FK → `user_business_roles.value` |

Ví dụ rule 2 cấp:

| Level | Business Role |
|-------|---------------|
| 1 | Risk Reviewer Level 1 |
| 2 | Risk Approver Level 2 |

### 8.4. Bảng `risk_approvals` (chain)

| `status` | Ý nghĩa |
|----------|---------|
| `waiting` | Chưa tới lượt (level > current) |
| `pending` | Đang chờ hành động tại level này |
| `approved` | Đã phê duyệt |
| `rejected` | Đã từ chối |

Một level có thể có **nhiều approver** (nhiều user cùng business role). **Một người approve là đủ** để hoàn thành level; các peer còn lại được đánh dấu `skipped`.

### 8.5. Module `includes/approval_rule_engine.php`

| Hàm | Mô tả |
|-----|-------|
| `approval_get_all_business_roles()` | Load roles cho dropdown admin |
| `get_rule_levels($rule)` | Đọc levels từ `approval_rule_levels` |
| `get_applicable_approval_rule($risk)` | Chọn rule theo specificity + priority |
| `resolve_approvers_by_business_role($role_id, $context)` | Users có `role_id`; Risk Owner → `risk.owner` |
| `build_approval_chain($display_risk_id)` | Tạo/rebuild `risk_approvals` rows |
| `approval_rule_user_can_approve_at_level()` | RBAC: chain row + business role |
| `approval_rule_save()` / `approval_rule_save_levels()` | CRUD admin |

**Hooks:**

- `submit_for_approval()` → `build_approval_chain()`
- `submit_risk()` / `submit_risk_scoring()` → log rule match
- Risk created → `approval_rule_engine_on_risk_created()`

### 8.6. Config mặc định (`config/approval.php`)

Khi không có rule match:

```php
'default_business_role_level_1_name' => 'Risk Manager',
'default_business_role_level_2_name' => 'CISO',
'risk_owner_role_name' => 'Risk Owner',
```

Tên role resolve qua `user_business_roles.name` — **không hardcode ID**.

### 8.7. Admin UI

| Trang | Mô tả |
|-------|-------|
| `/admin/approval_rules.php` | CRUD rules; section **Approval Levels** động (Level # + Business Role dropdown) |
| `/admin/business_role_management.php` | Quản lý catalog roles + permissions |
| `/risk/pending_approvals.php` | Hàng đợi phê duyệt (badge count, approve/reject) |

---

## 9. Reporting

**File:** `includes/reporting.php`

| Tính năng | Mô tả |
|-----------|-------|
| Pie charts | Nhóm theo `lifecycle_stage` (không còn `status` thuần) |
| Filter | `lifecycle_stage`, `approval_status`, `approval_level` (+ giữ `risk_status`) |
| KPI Submitted | `get_submitted_risks_count()` trên `dashboard.php`, `my_dashboard.php` |
| Dynamic report group 2 | Group theo `lifecycle_stage` khi cột tồn tại |

Open/closed filter dùng `lifecycle_stage != 'closed'` khi cột lifecycle có sẵn.

---

## 10. Backward compatibility

- `status` **không** bị xóa, đổi tên hay ghi đè bởi approval.
- Nếu `approval_status` / `lifecycle_stage` chưa có (pre-migration): helpers trả về fallback an toàn (`risk_*_column_ready()`).
- `Untreated` **không** còn map sang `submitted`; chỉ `approval_status = PENDING` mới tạo lifecycle `submitted`.

---

## 11. Kiểm thử

### 11.1. Unit tests

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/risk_lifecycle_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/risk_approval_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/approval_rule_engine_test.php
```

### 11.2. Kịch bản thủ công

| # | Kịch bản | Kỳ vọng |
|---|----------|---------|
| 1 | Draft → Submit → Approve L1 → Approve L2 | `approval_status = approved`, `lifecycle_stage = approved` |
| 2 | Pending → Reject (có comment) | `rejected`, lifecycle `draft`, history ghi nhận |
| 3 | User không có quyền approve | Không thấy nút Approve/Reject |
| 4 | Risk approved | Không edit description/likelihood/impact; mitigation vẫn hoạt động |
| 5 | Mitigation Planned | `lifecycle_stage = active` bất kể approval |
| 6 | Dashboard pie | Slice theo Draft / Submitted / Approved / Active / … |

| 7 | Tạo rule L1=Risk Reviewer, L2=Risk Approver | Save OK; bảng list hiển thị level labels |
| 8 | Submit risk match rule | `risk_approvals` có rows; approver = user có `role_id` tương ứng |
| 9 | Đổi user business role → resubmit | Chain mới reflect role assignment |

---

## 12. File index

| File | Vai trò |
|------|---------|
| `includes/risk_lifecycle.php` | Derive & sync lifecycle |
| `includes/risk_approval.php` | Logic phê duyệt + audit + chain integration |
| `includes/approval_workflow_engine.php` | Instances, steps, SLA, escalation, re-approval |
| `includes/risk_approval_ui.php` | Render UI |
| `includes/approval_rule_engine.php` | Rule matching, business role resolve, chain build |
| `config/approval.php` | Default levels / role names |
| `admin/approval_rules.php` | Admin CRUD rules + level rows |
| `admin/business_role_management.php` | Business role catalog |
| `management/approval_action.php` | POST controller |
| `reports/approval_dashboard.php` | Redirect → `/risk/pending_approvals.php` |
| `risk/pending_approvals.php` | Pending approvals queue (SLA, escalation) |
| `cron/check_approval_sla.php` | SLA breach scan |
| `risk/approval_action.php` | Approve/reject POST handler |
| `management/partials/overview.php` | Panel approval trên risk detail |
| `management/partials/details.php` | Edit lock |
| `management/partials/score.php` | Score edit lock |
| `includes/reporting.php` | Charts, filters, KPI |
| `includes/upgrade.php` | DB migrations |
| `tests/risk_lifecycle_test.php` | Test mapping lifecycle |
| `tests/risk_approval_test.php` | Test approval derivation |
| `tests/approval_rule_engine_test.php` | Test rule engine |
| `docs/risk-management/APPROVAL_WORKFLOW_ENGINE_UPGRADE.md` | Hướng dẫn upgrade `20260718-001` |

---

## 13. Ghi chú vận hành

- **APP_VERSION vs db_version:** Nếu `db_version` cao hơn `APP_VERSION` trong `includes/version.php`, script upgrade CLI có thể báo *"upgrade function could not be found"* sau khi migration chạy xong — migration vẫn thành công nếu `db_version` đã tăng (ví dụ `20260715-001`).
- **Resubmit sau reject:** User có thể Submit lại từ `rejected` hoặc `draft`; chain được rebuild.
- **Lifecycle vs Mgmt Reviewed:** `status = Mgmt Reviewed` vẫn map lifecycle `approved` độc lập với approval workflow — hai khái niệm governance khác nhau có thể cùng tồn tại.
- **Business role assignment:** User gán role qua `user.role_id` → `user_business_roles.value`. Không dùng bảng `user_business_roles` kiểu user_id/role_id mapping.
- **Risk Owner role:** Role tên khớp `risk_owner_role_name` trong config resolve từ `risks.owner`, không từ `user.role_id`.
- **Team filter:** Khi risk có `team_id`, approver resolve filter `FIND_IN_SET(team_id, user.teams)` (hoặc `teams = 'all'` / admin).

---

## 14. Troubleshooting

### 14.1. Dropdown Business Role trống

**Triệu chứng:** `/admin/approval_rules.php` — select Business Role chỉ có "— Select role —".

**Nguyên nhân:** Engine đọc nhầm bảng `business_roles` (rỗng) thay vì `user_business_roles`.

**Kiểm tra:**

```bash
docker exec mbrisk-web php -r "
require_once '/var/www/simplerisk/includes/authenticate.php';
require_once '/var/www/simplerisk/includes/functions.php';
require_once '/var/www/simplerisk/includes/approval_rule_engine.php';
echo approval_business_role_catalog_table() . PHP_EOL;
print_r(approval_get_all_business_roles());
"
```

**Kỳ vọng:** `catalog: user_business_roles`, count > 0.

**Fix:** Đảm bảo code dùng `approval_business_role_catalog_table()` ưu tiên `user_business_roles`. Tạo roles trong Business Role Management nếu catalog trống.

### 14.2. Save rule báo 500 Internal Server Error

**Triệu chứng:** `POST /admin/approval_rules.php` → 500.

**Nguyên nhân:** Cột legacy `approver_level_1_role` (NOT NULL) vẫn còn trên `approval_rules` sau upgrade `20260714-001` bị skip.

**Kiểm tra:**

```bash
docker exec mbrisk-db mariadb -u mbriskuser -p<password> mbriskdata \
  -e "SHOW COLUMNS FROM approval_rules LIKE 'approver_level%';"
```

**Fix:** Chạy upgrade tới `20260715-001`:

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php
```

Hoặc thủ công: `docs/migrations/026_approval_rule_legacy_column_cleanup.sql`.

### 14.3. Submit risk — "No approvers resolved"

**Nguyên nhân:** Không có user nào có `role_id` khớp business role của level, hoặc team filter loại hết users.

**Fix:**

1. Gán business role cho user trong User Management.
2. Kiểm tra user `teams` bao gồm team của risk.
3. Với role Risk Owner — đảm bảo `risks.owner` được set.

### 14.5. Approve / Submit báo 500 — Unknown column `teams`

**Triệu chứng:** `POST /reports/approval_action.php` hoặc `submit_for_approval()` → 500, log: `Unknown column 'teams' in 'WHERE'`.

**Nguyên nhân:** `resolve_approvers_by_business_role()` filter team qua cột legacy `user.teams`, nhưng schema hiện tại dùng bảng `user_to_team`.

**Fix:** Engine dùng `approval_rule_fetch_user_ids_by_role()` — JOIN `user_to_team` khi bảng tồn tại.

### 14.6. Approve báo "Not authorized" dù user có business role

**Nguyên nhân:** `get_risk_by_id()` trả `id` **internal** (ví dụ `1906`), nhưng `can_approve()` parse lại như display ID → sai internal → không tìm thấy chain.

**Fix:** Dùng `risk_approval_resolve_internal_id()` trong `can_approve()` và `risk_approval_effective_max_level()`.

