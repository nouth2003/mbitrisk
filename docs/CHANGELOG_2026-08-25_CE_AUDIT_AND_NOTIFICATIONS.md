# Changelog — 2026-08-25 — CE audit flood & Notification badge

Tài liệu ghi lại hai lỗi được khắc phục trong phiên làm việc ngày 2026-08-25:
(1) trang Pending Approvals bị `ERR_TOO_MANY_RETRIES` sau khi import risk do tràn
bảng `audit_log` từ quá trình chấm điểm CE; (2) badge notification vẫn báo unread
dù không còn message unread.

> Phạm vi: `includes/ce_scale.php`, `includes/notifications.php`, `includes/risk_approval.php`.

---

## 1. CE scoring → tràn `audit_log` → `ERR_TOO_MANY_RETRIES`

**Triệu chứng**

Sau khi import risk, mở `https://localhost/risk/pending_approvals.php` báo:
`This site can't be reached … ERR_TOO_MANY_RETRIES`.

Container `mbrisk-web` bị bão hoà CPU (~263%), ~30 tiến trình Apache treo, bảng
`audit_log` phình lên **~11 triệu dòng (~1GB)**, supervisor liên tục báo
`Illegal seek` do log stdout/stderr quá lớn.

**Nguyên nhân gốc**

1. `pending_approvals.php` → `get_pending_approval_risks_for_user()` trigger **full CE
   scoring** (`get_risk_scores()`) cho **từng risk đang chờ duyệt** (428 risk).
2. Trong lúc scoring, `ce_sanitize_ce_i_log_extreme()` (`includes/ce_scale.php`) gọi
   `write_log()` = **INSERT đồng bộ vào `audit_log`** cho **mỗi control có CE_i ≈ 0**
   (control 0% hiệu quả — rất phổ biến với risk import), kèm `try_encrypt()` trên
   từng message.
3. Kết quả: DB bị tràn + CPU bão hoà → Apache không phản hồi → trình duyệt retry
   nhiều lần → `ERR_TOO_MANY_RETRIES`.

**Sửa**

| File | Thay đổi |
|------|----------|
| `includes/ce_scale.php` | `ce_sanitize_ce_i_log_extreme()` ghi `error_log()` (dedup 1 lần/request) thay vì `write_log()` (DB). Không còn INSERT vào `audit_log` trên hot path. |

**Khôi phục (đã thực hiện)**

- `docker restart mbrisk-web` để kill các tiến trình Apache treo.
- Xoá ~11.1 triệu dòng spam `CE_i sanitize` khỏi `audit_log` (giữ lại ~182k dòng hợp lệ).

**Kết quả**

- `get_pending_approval_risks_for_user()` hoàn tất trong ~6s (trước đó treo vô hạn).
- Trang phản hồi `HTTP 302` trong ~0.3s.

---

## 2. Bell notification vẫn báo unread dù không còn message unread

**Triệu chứng**

Icon chuông ở `reports/index.php` hiện badge unread (99+) dù đã xem hết / không còn
message unread.

**Nguyên nhân gốc**

- Badge đếm: `COUNT(*) WHERE is_read=0 AND is_actioned=0`.
- Loại thông báo `risk_approval` ("Risk X was approved/rejected") là thông báo
  **thông tin một chiều** gửi cho người tạo rủi ro, nhưng được tạo với
  `is_actioned=0` (nghĩa là "cần hành động") và **không có reconcile** nào cho loại
  này → chúng kẹt vĩnh viễn ở trạng thái unread+unactioned. Đợt phê duyệt hàng loạt
  đã tạo **863 thông báo kẹt**.

**Sửa**

| File | Thay đổi |
|------|----------|
| `includes/notifications.php` | `create_notification()` thêm tham số `$is_actioned` (mặc định `0`, giữ tương thích ngược). |
| `includes/risk_approval.php` | `log_risk_approval_history()` tạo thông báo `risk_approval` với `is_actioned: 1` (informational, không cần hành động). |

**Dọn dữ liệu (đã thực hiện)**

```sql
UPDATE user_notifications SET is_actioned = 1
 WHERE type = 'risk_approval' AND is_actioned = 0;   -- 866 dòng
```

**Kết quả**

- Badge của user 9 (admin) về 0.
- Các thông báo `risk_approval` mới trong tương lai không còn làm badge sáng.

---

## Kiểm thử / xác minh (đã chạy trong container `mbrisk-web`)

- `php -l includes/ce_scale.php`, `includes/notifications.php`, `includes/risk_approval.php` → OK.
- `tmp/_diag_pending.php`: `get_pending_approval_risks_for_user(9)` → `pending_rows=46 (6.078s)`.
- `curl -sk https://localhost/risk/pending_approvals.php` → `HTTP 302` trong ~0.3s.
- SQL: `SELECT user_id, COUNT(*) FROM user_notifications WHERE is_read=0 AND is_actioned=0 GROUP BY user_id` → user 9 = 0.
