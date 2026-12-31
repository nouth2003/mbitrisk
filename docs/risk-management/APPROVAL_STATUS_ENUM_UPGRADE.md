# Upgrade: `approval_status` ENUM & Pending Approvals

Tài liệu hướng dẫn nâng cấp database và ứng dụng cho:

- Cột `risks.approval_status` kiểu **ENUM** (`PENDING`, `APPROVED`, `REJECTED`)
- Tạo risk mới với `status = 'new'` và `approval_status = 'PENDING'`
- Trang **Pending Approvals** dưới Risk Management (`/risk/pending_approvals.php`)

**Liên quan:**

| Thành phần | Đường dẫn |
|------------|-----------|
| Upgrade tiếp theo | `docs/risk-management/APPROVAL_WORKFLOW_ENGINE_UPGRADE.md` (`20260718-001`) |
| Upgrade function | `includes/upgrade.php` → `upgrade_from_20260716001()` |
| Migration SQL (tham khảo) | `docs/migrations/028_approval_status_enum.sql` |
| Logic phê duyệt | `includes/risk_approval.php` |
| Trang pending | `risk/pending_approvals.php` |
| Tài liệu lifecycle | `docs/risk-management/RISK_APPROVAL_AND_LIFECYCLE.md` |

---

## 1. Phiên bản database

| Trước upgrade | Function | Sau upgrade |
|---------------|----------|-------------|
| `20260716-001` | `upgrade_from_20260716001` | `20260717-001` |

**Kỳ vọng sau khi chạy xong:** `settings.db_version = 20260717-001`

---

## 2. Thay đổi schema

### 2.1. `risks.approval_status`

| Trước | Sau |
|-------|-----|
| `VARCHAR(50)` với giá trị `draft`, `pending`, `approved`, `rejected` (chữ thường) | `ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING'` |

**Lưu ý:** Trạng thái `draft` **không còn** trong ENUM. Dữ liệu legacy `draft` / `pending` được chuẩn hóa thành `PENDING`.

### 2.2. `risks.approval_level`

- Risk `PENDING` có `approval_level >= 1` (mặc định `1` nếu thiếu).

### 2.3. `risks.status` (lifecycle kỹ thuật)

- **Không** dùng cho logic phê duyệt nữa.
- Risk đang `PENDING` với `status` legacy (`New`, `Untreated`, `Imported`) được cập nhật thành `status = 'new'`.

---

## 3. Thay đổi ứng dụng

### 3.1. Tạo risk mới (`submit_risk`)

Khi cột approval đã có:

```
status          = 'new'
approval_status = 'PENDING'
approval_level  = 1
```

Sau INSERT: `build_approval_chain()` chạy tự động để gán approver theo rule / team leader.

### 3.2. Pending Approvals page

| Cũ | Mới |
|----|-----|
| `/reports/approval_dashboard.php` (Reporting) | `/risk/pending_approvals.php` (Risk Management) |
| Lọc theo `status` / scope reporting | Lọc `approval_status = 'PENDING'` + `is_user_approver()` |

URL cũ redirect 301 sang trang mới.

### 3.3. Access control

Chỉ hiển thị risk khi:

```php
is_user_approver($user_id, $risk_id) === true
```

(Team leader của owner, user trong approval rule, hoặc approver explicit trong `risk_approvals`.)

---

## 4. Chạy upgrade

### 4.1. Qua Admin UI

1. Đăng nhập **System Admin**
2. **Admin → Database Upgrade**
3. Xác nhận log có dòng:
   - `Beginning approval_status ENUM upgrade from 20260716-001 to 20260717-001`
   - `Finished approval_status ENUM upgrade`

### 4.2. Qua CLI (Docker)

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php
```

### 4.3. SQL thủ công (chỉ khi cần)

Chạy nội dung `docs/migrations/028_approval_status_enum.sql`, sau đó cập nhật version:

```sql
UPDATE settings SET value = '20260717-001' WHERE name = 'db_version';
```

---

## 5. Kiểm tra sau upgrade

### 5.1. Database

```bash
docker exec mbrisk-db mariadb -u mbriskuser -p<password> mbriskdata -e "
  SELECT value FROM settings WHERE name='db_version';
  SHOW COLUMNS FROM risks LIKE 'approval_status';
  SELECT approval_status, COUNT(*) AS cnt FROM risks GROUP BY approval_status;
"
```

**Kỳ vọng:**

- `db_version` = `20260717-001`
- `approval_status` type = `enum('PENDING','APPROVED','REJECTED')`
- Không còn giá trị `draft` / `pending` (chữ thường)

### 5.2. Risk mới

1. Tạo risk từ **Risk Management → Submit Your Risks**
2. Kiểm tra DB:

```sql
SELECT id, status, approval_status, approval_level
FROM risks ORDER BY id DESC LIMIT 1;
```

**Kỳ vọng:** `status = 'new'`, `approval_status = 'PENDING'`, `approval_level = 1`

### 5.3. Pending Approvals UI

1. Đăng nhập user là approver (team leader / rule assignee)
2. Mở **Risk Management → Pending Approvals (N)**
3. Risk vừa tạo xuất hiện nếu user có quyền approve
4. Approve / Reject hoạt động; sau approve cấp cuối → `APPROVED`

### 5.4. Unit tests

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/risk_approval_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/risk_lifecycle_test.php
```

---

## 6. Map giá trị legacy → mới

| Legacy `approval_status` | Sau migration |
|--------------------------|---------------|
| `draft` | `PENDING` |
| `pending` | `PENDING` |
| `approved` | `APPROVED` |
| `rejected` | `REJECTED` |
| `NULL` / `''` | `PENDING` |

PHP dùng `risk_approval_normalize_status()` để so sánh an toàn trong code (hỗ trợ legacy tạm thời).

---

## 7. Breaking changes & lưu ý

1. **`draft` không còn là approval status** — risk mới vào thẳng `PENDING`; resubmit chỉ từ `REJECTED`.
2. **Giá trị ENUM viết hoa** — custom SQL/report cần dùng `'PENDING'` không phải `'pending'`.
3. **Không dùng `status IN ('new','imported')` cho approval** — dùng `approval_status = 'PENDING'`.
4. **Reporting menu** — approval dashboard đã bỏ khỏi Reporting; dùng Pending Approvals trong Risk Management.
5. **Chạy upgrade trước deploy code mới** — code mới ghi `PENDING` uppercase; DB cũ VARCHAR vẫn chấp nhận nhưng nên migrate sớm.

---

## 8. Rollback

Không có downgrade tự động. Rollback thủ công (chỉ môi trường dev):

```sql
ALTER TABLE risks MODIFY COLUMN approval_status VARCHAR(50) NULL DEFAULT 'draft';
UPDATE settings SET value = '20260716-001' WHERE name = 'db_version';
```

Sau rollback cần deploy lại code phiên bản trước `20260717-001`.

---

## 9. File index (thay đổi trong release này)

| File | Thay đổi |
|------|----------|
| `includes/upgrade.php` | `upgrade_from_20260716001` |
| `includes/risk_approval.php` | ENUM constants, `is_user_approver()`, pending query |
| `includes/functions.php` | `submit_risk()` set PENDING + build chain |
| `includes/risk_lifecycle.php` | `risk_lifecycle_submitted_where_sql()` dùng PENDING |
| `risk/pending_approvals.php` | Trang pending mới |
| `risk/approval_action.php` | POST approve/reject |
| `reports/approval_dashboard.php` | Redirect 301 |
| `sidebar.php` | Menu + badge Pending Approvals |

> **Bước tiếp theo:** Chạy upgrade workflow engine (`20260717-001` → `20260718-001`) theo `APPROVAL_WORKFLOW_ENGINE_UPGRADE.md`.
