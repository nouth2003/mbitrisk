# Upgrade: Approval Workflow Engine (`20260718-001`)

Hướng dẫn nâng cấp database và ứng dụng cho **Approval Workflow Engine** — lớp phê duyệt tách biệt khỏi `risk.status`, hỗ trợ:

- **Initial approval** (chu kỳ v1 khi tạo risk)
- **Re-approval** (khi sửa trường quan trọng sau khi đã APPROVED)
- **SLA tracking** (`due_date` trên từng bước)
- **Escalation** (quá hạn SLA → chuyển approver mới)
- **Audit trail** (`approval_logs`)

**Liên quan:**

| Thành phần | Đường dẫn |
|------------|-----------|
| Upgrade function | `includes/upgrade.php` → `upgrade_from_20260717001()` |
| Migration SQL (tham khảo) | `docs/migrations/029_approval_workflow_engine.sql` |
| Engine API | `includes/approval_workflow_engine.php` |
| Logic phê duyệt (legacy + bridge) | `includes/risk_approval.php` |
| Tài liệu kiến trúc | `docs/risk-management/APPROVAL_WORKFLOW_ENGINE.md` |
| Upgrade trước đó (ENUM) | `docs/risk-management/APPROVAL_STATUS_ENUM_UPGRADE.md` |
| Lifecycle tổng quan | `docs/risk-management/RISK_APPROVAL_AND_LIFECYCLE.md` |

---

## 1. Phiên bản database

| Trước upgrade | Function | Sau upgrade |
|---------------|----------|-------------|
| `20260717-001` | `upgrade_from_20260717001` | `20260718-001` |

**Tiền đề:** Đã chạy xong `20260717-001` (`approval_status` ENUM, pending-on-create). Nếu DB đang ở `20260716-001` hoặc thấp hơn, upgrade script sẽ chạy tuần tự các bước trước.

**Kỳ vọng sau khi chạy xong:** `settings.db_version = 20260718-001`

---

## 2. Thay đổi schema

### 2.1. Bảng `risks` (bổ sung / mở rộng)

| Cột | Kiểu | Mô tả |
|-----|------|-------|
| `approval_status` | `VARCHAR(20)` DEFAULT `'PENDING'` | Thêm giá trị `ESCALATED` (mở rộng từ ENUM `20260717-001`) |
| `approval_required` | `TINYINT(1)` DEFAULT `1` | Risk có bắt buộc qua approval hay không |
| `last_approval_at` | `DATETIME NULL` | Thời điểm phê duyệt hoàn tất gần nhất |

**Lưu ý:** `approval_status` **không** phụ thuộc `risks.status`. Lifecycle kỹ thuật (`new`, `Mitigation Planned`, …) giữ nguyên.

### 2.2. Bảng mới `approval_instances`

Mỗi **chu kỳ phê duyệt** (initial hoặc re-approval):

| Cột | Mô tả |
|-----|-------|
| `risk_id` | FK logic → `risks.id` |
| `version` | Tăng mỗi lần re-approval (1, 2, 3, …) |
| `status` | `PENDING`, `APPROVED`, `REJECTED` |
| `created_at` / `completed_at` | Bắt đầu / kết thúc chu kỳ |

### 2.3. Bảng mới `approval_steps`

Từng **bước approver** trong một instance:

| Cột | Mô tả |
|-----|-------|
| `approval_instance_id` | FK → `approval_instances.id` |
| `approver_user_id` | User được gán approve |
| `step_order` | Thứ tự cấp (multi-level tương lai) |
| `status` | `PENDING`, `APPROVED`, `REJECTED`, `ESCALATED` |
| `due_date` | Hạn SLA |
| `escalated_to` | User nhận escalation |
| `escalation_level` | Số lần đã escalate (0 = ban đầu) |

### 2.4. Bảng mới `approval_logs`

Audit trail độc lập `risk_approval_history`:

| `action` | Ý nghĩa |
|----------|---------|
| `SUBMITTED` | Chu kỳ mới (v1) |
| `REOPENED` | Re-approval (v > 1) |
| `APPROVED` | Bước / chu kỳ được duyệt |
| `REJECTED` | Từ chối |
| `ESCALATED` | Quá SLA, chuyển approver |

### 2.5. Bảng legacy (giữ nguyên)

| Bảng | Vai trò sau upgrade |
|------|---------------------|
| `risk_approvals` | Rule engine chain — engine mới **sync steps** từ chain khi tạo instance |
| `risk_approval_history` | Lịch sử cấp legacy — vẫn ghi khi approve/reject qua UI |

---

## 3. Thay đổi ứng dụng

### 3.1. Tạo risk (`submit_risk`)

Sau `build_approval_chain()`:

```php
approval_workflow_start_on_risk_created($db, $internal_risk_id, $actor_user_id);
```

→ Tạo `approval_instances` v1 + `approval_steps` với `due_date = NOW + SLA`.

### 3.2. Approve / Reject

`approve_risk()` / `reject_risk()`:

1. Nếu có **active instance** (`approval_instances.status = PENDING`):
   - Cập nhật `approval_steps` trước
   - User phải có step `PENDING` gán cho mình (`can_user_approve_risk`)
2. Đồng bộ legacy chain + `risk_approval_history` + lifecycle

### 3.3. Re-approval

Khi risk **đã APPROVED** và user sửa trường trong `APPROVAL_REAPPROVAL_FIELD_KEYS`:

- `update_risk()` — owner, team, assessment, CIA impacts, …
- `update_mitigation()` — `current_solution`, `planning_strategy`, …

→ `trigger_re_approval()` tạo instance mới (version + 1), reset `approval_status = PENDING`.

### 3.4. SLA & Escalation (cron)

| Script | Schedule mặc định |
|--------|-------------------|
| `cron/check_approval_sla.php` | Hourly (`cron_approval_sla`) |

Logic: step `PENDING` quá `due_date` → `ESCALATED` + step mới cho center director / team leader / admin.

### 3.5. UI Pending Approvals

`/risk/pending_approvals.php` hiển thị thêm:

- Approval status badge (kể cả `ESCALATED`)
- Due date
- SLA badge: **On time** / **Due soon** / **Overdue**
- Escalation level

Sidebar badge dùng đếm step workflow (nhanh hơn sync legacy).

### 3.6. Access control

```php
can_user_approve_risk($user_id, $risk_id)
```

Ưu tiên: user có `approval_steps.status = PENDING` trên active instance.  
Fallback: team leader / rule engine / `risk_approvals` chain (khi engine chưa sẵn sàng).

---

## 4. Settings mới (tự tạo khi upgrade)

| Setting | Default | Mô tả |
|---------|---------|-------|
| `risk_approval_sla_days` | `3` | Số ngày tính `due_date` |
| `risk_approval_due_soon_hours` | `24` | Cảnh báo "Due soon" trước hạn |
| `risk_approval_sla_cron_schedule` | `hourly` | Lịch cron SLA check |

Có thể chỉnh trong bảng `settings` hoặc Admin (nếu đã expose UI).

---

## 5. Chạy upgrade

### 5.1. Qua Admin UI

1. Đăng nhập **System Admin**
2. **Admin → Database Upgrade**
3. Xác nhận log có dòng:
   - `Beginning approval workflow engine upgrade from 20260717-001 to 20260718-001`
   - `Creating approval_instances table` (nếu chưa có)
   - `Backfilling approval instances from legacy pending risks`
   - `Finished approval workflow engine upgrade`

### 5.2. Qua CLI (Docker)

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php
```

**Lưu ý:** Nếu `db_version` đã là `20260718-001` nhưng `APP_VERSION` thấp hơn, CLI có thể in *"The specified database upgrade function could not be found"* — **bỏ qua** nếu version đã đúng.

### 5.3. SQL thủ công (chỉ khi cần)

Chạy nội dung `docs/migrations/029_approval_workflow_engine.sql` (điều chỉnh `ADD COLUMN IF NOT EXISTS` nếu MariaDB cũ không hỗ trợ), sau đó:

```sql
UPDATE settings SET value = '20260718-001' WHERE name = 'db_version';
```

Chạy backfill (từ container web):

```bash
docker exec mbrisk-web php -r "
require_once '/var/www/simplerisk/includes/authenticate.php';
require_once '/var/www/simplerisk/includes/functions.php';
require_once '/var/www/simplerisk/includes/approval_workflow_engine.php';
\$db = db_open();
approval_workflow_backfill_from_legacy(\$db);
db_close(\$db);
echo 'Backfill done\n';
"
```

---

## 6. Kiểm tra sau upgrade

### 6.1. Database

```bash
docker exec mbrisk-db mariadb -u mbriskuser -p<password> mbriskdata -e "
  SELECT value FROM settings WHERE name='db_version';
  SHOW COLUMNS FROM risks LIKE 'approval%';
  SHOW TABLES LIKE 'approval_%';
  SELECT status, COUNT(*) FROM approval_instances GROUP BY status;
  SELECT status, COUNT(*) FROM approval_steps GROUP BY status;
"
```

**Kỳ vọng:**

- `db_version` = `20260718-001`
- Cột `approval_required`, `last_approval_at` tồn tại
- `approval_status` type = `varchar(20)`
- Bảng `approval_instances`, `approval_steps`, `approval_logs` tồn tại
- Risk đang PENDING có ít nhất 1 instance + step (sau backfill)

### 6.2. Risk mới

```sql
SELECT r.id, r.approval_status, i.version, i.status AS instance_status,
       s.approver_user_id, s.due_date, s.escalation_level
FROM risks r
LEFT JOIN approval_instances i ON i.risk_id = r.id AND i.status = 'PENDING'
LEFT JOIN approval_steps s ON s.approval_instance_id = i.id AND s.status = 'PENDING'
ORDER BY r.id DESC LIMIT 5;
```

**Kỳ vọng:** Risk mới có `approval_status = PENDING`, instance `version = 1`, step có `due_date`.

### 6.3. Pending Approvals UI

1. Đăng nhập user là approver (có row trong `approval_steps`)
2. **Risk Management → Pending Approvals (N)**
3. Cột Due date, SLA, Escalation hiển thị
4. Approve / Reject cập nhật `approval_instances` + `risks.approval_status`

### 6.4. Cron SLA

```bash
docker exec mbrisk-web php /var/www/simplerisk/cron/check_approval_sla.php
```

Không lỗi; log debug (nếu bật) báo số breached / escalated.

### 6.5. Unit tests

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/risk_approval_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/risk_lifecycle_test.php
```

### 6.6. Syntax check

```bash
docker exec mbrisk-web php -l /var/www/simplerisk/includes/approval_workflow_engine.php
docker exec mbrisk-web php -l /var/www/simplerisk/includes/risk_approval.php
```

---

## 7. `approval_status` sau upgrade

| Giá trị | Ý nghĩa |
|---------|---------|
| `PENDING` | Đang chờ phê duyệt |
| `APPROVED` | Đã duyệt xong chu kỳ hiện tại |
| `REJECTED` | Bị từ chối |
| `ESCALATED` | Có step quá SLA, đã chuyển approver (vẫn chờ hành động) |

PHP: `risk_approval_normalize_status()`, `risk_approval_is_escalated()`, `risk_approval_is_actionable()`.

---

## 8. Backward compatibility

| Tình huống | Hành vi |
|------------|---------|
| Bảng workflow chưa có | `approval_workflow_engine_ready()` = false → logic cũ (`risk_approvals`, `can_approve()`) |
| DB đã upgrade, code cũ | Code cũ vẫn đọc `approval_status`; không ghi instances — nên deploy code mới cùng lúc upgrade |
| `risk.status` | Không đổi; approval không dùng `status IN ('new','imported')` |

---

## 9. Breaking changes & lưu ý

1. **`approval_status` không còn ENUM** — chuyển sang `VARCHAR(20)` để hỗ trợ `ESCALATED`. Custom report/SQL dùng giá trị uppercase.
2. **Approver gating** — khi engine active, chỉ user có `approval_steps` pending mới approve được (không còn chỉ dựa `isRiskTeam()`).
3. **Re-approval** — sửa severity/owner/team/mitigation trên risk APPROVED sẽ mở chu kỳ mới; cần thông báo nghiệp vụ cho user.
4. **Cron** — đăng ký `cron_approval_sla` trong crontab hệ thống (qua SimpleRisk cron hoặc OS cron).
5. **Hai lớp audit** — `approval_logs` (engine) + `risk_approval_history` (legacy); cả hai được ghi khi approve/reject qua UI chuẩn.

---

## 10. Rollback

Không có downgrade tự động. Rollback thủ công (**chỉ dev**):

```sql
DROP TABLE IF EXISTS approval_logs;
DROP TABLE IF EXISTS approval_steps;
DROP TABLE IF EXISTS approval_instances;
ALTER TABLE risks DROP COLUMN IF EXISTS approval_required;
ALTER TABLE risks DROP COLUMN IF EXISTS last_approval_at;
ALTER TABLE risks MODIFY COLUMN approval_status
  ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING';
UPDATE settings SET value = '20260717-001' WHERE name = 'db_version';
```

Deploy lại code trước `20260718-001`.

---

## 11. File index (release `20260718-001`)

| File | Thay đổi |
|------|----------|
| `includes/upgrade.php` | `upgrade_from_20260717001`, version list |
| `includes/approval_workflow_engine.php` | **Mới** — instances, steps, SLA, escalation, re-approval |
| `includes/risk_approval.php` | `ESCALATED`, workflow bridge trong approve/reject/can_approve |
| `includes/risk_approval_ui.php` | SLA badge, escalated badge |
| `includes/functions.php` | `submit_risk`, `update_risk`, `update_mitigation` hooks |
| `includes/cron.php` | `cron_approval_sla` |
| `cron/check_approval_sla.php` | **Mới** — entry point SLA |
| `cron/cron_approval_sla.php` | **Mới** — cron script |
| `risk/pending_approvals.php` | Cột SLA, due date, escalation |
| `docs/migrations/029_approval_workflow_engine.sql` | Migration tham khảo |
| `docs/risk-management/APPROVAL_WORKFLOW_ENGINE.md` | Tài liệu kiến trúc |
| `docs/risk-management/APPROVAL_WORKFLOW_ENGINE_UPGRADE.md` | Tài liệu này |

---

## 12. Troubleshooting

### 12.1. Pending Approvals trống dù có risk PENDING

**Kiểm tra:**

```sql
SELECT r.id, r.approval_status,
       (SELECT COUNT(*) FROM approval_instances i WHERE i.risk_id = r.id AND i.status = 'PENDING') AS instances,
       (SELECT COUNT(*) FROM approval_steps s
        JOIN approval_instances i ON i.id = s.approval_instance_id
        WHERE i.risk_id = r.id AND s.status = 'PENDING') AS steps
FROM risks r
WHERE r.approval_status IN ('PENDING','ESCALATED')
LIMIT 20;
```

**Fix:** Chạy lại backfill (mục 5.3) hoặc tạo risk mới sau upgrade.

### 12.2. User team leader không thấy menu Pending Approvals

Xem `risk_approval_user_can_access_dashboard()` — cần potential approver hoặc pending count > 0. Kiểm tra `approval_steps.approver_user_id` và `team.team_leader_user_id`.

### 12.3. Approve báo "No pending approval step"

User không có row trong `approval_steps` cho active instance. Kiểm tra `build_approval_chain()` và `approval_workflow_sync_steps_from_chain()`.

### 12.4. CLI: upgrade function not found

`db_version` đã `20260718-001` — migration đã xong. Cập nhật `APP_VERSION` trong `includes/version.php` nếu cần đồng bộ.
