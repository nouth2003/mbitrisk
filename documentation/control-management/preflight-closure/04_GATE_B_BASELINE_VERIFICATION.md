# 04 — GATE B: BASELINE DATA VERIFICATION & RECONCILIATION PROTOCOL

**Ngày lập:** 2026-12-17  
**Trạng thái Gate B:** **`NOT PASSED` (`NOT VERIFIED LIVE IN THIS SESSION`)**  
**Nguyên nhân:** Môi trường sandbox không có kết nối trực tiếp tới container `mbrisk-db` (`permission denied` trên `unix:///var/run/docker.sock`). Mọi con số dưới đây là **snapshot tham chiếu** từ `technical-design/01_DATABASE_AUDIT.md` (ngày `2026-12-17`) và `docs/go-live-closure/G0` (`2026-12-14`), **không mặc định là số liệu live tại thời điểm chạy Migration 0**.

---

## 1. Bảng đối chiếu Baseline tham chiếu (`mbriskdata`) & Trạng thái xác minh

| Bảng / Nhóm | Snapshot tham chiếu (`2026-12-17`) | Đơn vị / Phân rã chi tiết | Trạng thái xác minh hiện tại |
| :--- | :---: | :--- | :---: |
| `risks` | `598` | `598` dòng sống | `NOT VERIFIED LIVE` |
| `risk_scoring` | `598` | Bất biến `1:1` với `risks` (`0` orphan, `0` missing) | `NOT VERIFIED LIVE` |
| `ce_control_library` | `37` | `37` ISO/IEC 27001:2022 controls (`status = 'active'`) | `NOT VERIFIED LIVE` |
| `ce_control_library_translations` | **`148` dòng** | Phân tách rõ **số dòng** vs **số cặp** (xem Mục 2.2) | `NOT VERIFIED LIVE` |
| `framework_controls` | `3,051` tổng | `1,802` live (`deleted = 0`), `1,249` deleted; **`1,801 / 1,802` live có `is_implicit = 1`** (`1` explicit) | `NOT VERIFIED LIVE` |
| `risk_control_effectiveness` (`rce`) | **`1,328` dòng** | Phân rã đầy đủ 8 chiều (xem Mục 2.1) | `NOT VERIFIED LIVE` |
| `risk_controls` | `200` | **`200 / 200` (`100%`) orphan** (`risk_id` không tồn tại trong `risks`) | `NOT VERIFIED LIVE` |
| `project_risks` | `2` | **`2 / 2` dangling** thuộc Project `937` (`id=28 → risk 2739`, `id=44 → risk 2997`) | `NOT VERIFIED LIVE` |
| `roles` | `12` (`11` trong G3 `2026-12-14`) | Cần đối chiếu Role #12 (`DISC-06`) | `NOT VERIFIED LIVE` |
| `permissions` / `role_permissions` / `role_scopes` | `137` / `411` / `396` | Unified RBAC; `permission_to_user` (`2,058`) không dùng | `NOT VERIFIED LIVE` |
| `risk_scoring_history` / `target_risk_scoring_history` | `1,687` / `7,015` | Bảng lịch sử bất biến | `NOT VERIFIED LIVE` |
| `ce_change_log` / `ce_effectiveness_audit_log` | `2,706` / `624` | Bảng audit CE bất biến | `NOT VERIFIED LIVE` |
| `target_risk_audit_log` / `audit_log` | `92,780` / `315,800` | Bảng audit lõi bất biến | `NOT VERIFIED LIVE` |
| `centers` / `team` / `assets` / `projects` | `16` / `57` / `5` / `1` | Master data phạm vi (`CC-04`) | `NOT VERIFIED LIVE` |

---

## 2. Phân rã bắt buộc cho `risk_control_effectiveness` và `ce_control_library_translations`

### 2.1 Phân rã 8 chiều của `risk_control_effectiveness` (`BLK-01` & `CC-02`)
| Chiều phân rã | Số liệu tham chiếu (`2026-12-17`) | Ghi chú kiểm toán |
| :--- | :---: | :--- |
| **1. Tổng số dòng (`total`)** | `1,328` | `0` trùng lặp trên `uq_rce_risk_control_status (risk_id, control_id, status)` |
| **2. Trạng thái `current`** | `923` | Bao gồm cả live và orphan |
| **3. Trạng thái `planned`** | `405` | Bao gồm cả live và orphan |
| **4. Live (`INNER JOIN risks`)** | **`12`** | Thuộc đúng **`7` Risks sống**: `1046, 1059, 1061, 1062, 1064, 1555, 2998` |
| **5. Orphan theo `risks` (`LEFT JOIN risks IS NULL`)** | **`1,316`** (`99.1%`) | Trỏ tới Risk đã xóa trước migration `136_risk_deletion_integrity.sql` (`2026-12-12`) |
| **6. Orphan theo `framework_controls`** | **`1,304`** (`98.2%`) | Trỏ tới `framework_controls.id` không tồn tại (hoặc đã xóa) |
| **7. `lifecycle_status = 'draft'`** | **`1,328`** (`100%`) | Cả `12` dòng live đều là `draft` (`CC-02`) |
| **8. `lifecycle_status = 'approved'`** | **`0`** (`0%`) | Chưa có bản ghi nào qua quy trình duyệt |

### 2.2 Phân rã rõ **Số dòng** vs **Số cặp** của `ce_control_library_translations` (`BLK-04B`)
*(Không cộng gộp hay đánh đồng "số dòng" và "số cặp"!)*

| Chỉ số | Đơn vị | Số liệu tham chiếu (`2026-12-17`) | Giải thích chính xác |
| :--- | :---: | :---: | :--- |
| **Tổng số dòng thực tế** | **dòng (rows)** | `148` dòng | Mỗi bản dịch của 1 `control_id` gồm **2 dòng**: `1` dòng `title` + `1` dòng `description` |
| **Số cặp ngôn ngữ `en` (title + description)** | **cặp (pairs)** | `74` cặp `en` (`= 148 dòng`) | `74` dòng `en/title` + `74` dòng `en/description` |
| **Số cặp ngôn ngữ `vi`** | **cặp (pairs)** | `0` cặp (`[VERIFY LIVE]`) | Snapshot `01_DATABASE_AUDIT.md` chỉ ghi nhận cặp `en`; cần kiểm tra live bằng `GROUP BY language, field_name` |
| **Translation của `37` Control active** | **cặp / dòng** | **`37` cặp `en` = `74` dòng** | Khớp `ce_control_library.control_id` |
| **Translation orphan (không có trong `ce_control_library`)** | **cặp / dòng** | **`37` cặp `en` = `74` dòng** | Không có FK; bảo toàn nguyên trạng qua M1 theo `BLK-04B Option A` |

---

## 3. Bộ truy vấn SQL Read-Only chuẩn để đóng Gate B trên Live `mbriskdata`

*(Chỉ chạy `SELECT` — tuyệt đối không `INSERT`/`UPDATE`/`DELETE`.)*

```sql
-- A. Phân rã 8 chiều của risk_control_effectiveness
SELECT
    COUNT(*) AS rce_total,
    SUM(CASE WHEN rce.status = 'current' THEN 1 ELSE 0 END) AS rce_current,
    SUM(CASE WHEN rce.status = 'planned' THEN 1 ELSE 0 END) AS rce_planned,
    SUM(CASE WHEN r.id IS NOT NULL THEN 1 ELSE 0 END) AS rce_live,
    SUM(CASE WHEN r.id IS NULL THEN 1 ELSE 0 END) AS rce_orphan_risk,
    SUM(CASE WHEN fc.id IS NULL OR fc.deleted = 1 THEN 1 ELSE 0 END) AS rce_orphan_fc,
    SUM(CASE WHEN rce.lifecycle_status = 'draft' THEN 1 ELSE 0 END) AS rce_draft,
    SUM(CASE WHEN rce.lifecycle_status = 'approved' THEN 1 ELSE 0 END) AS rce_approved
FROM risk_control_effectiveness rce
LEFT JOIN risks r ON r.id = rce.risk_id
LEFT JOIN framework_controls fc ON fc.id = rce.control_id;

-- B. Phân rã dòng vs cặp ngôn ngữ của ce_control_library_translations
SELECT
    t.language,
    CASE WHEN c.control_id IS NOT NULL THEN 'ACTIVE_CONTROL' ELSE 'ORPHAN' END AS match_status,
    COUNT(*) AS row_count,
    COUNT(DISTINCT t.control_id) AS distinct_control_pairs
FROM ce_control_library_translations t
LEFT JOIN ce_control_library c ON c.control_id = t.control_id
GROUP BY t.language, match_status
ORDER BY t.language, match_status;

-- C. Xác minh các bảng lõi, RBAC và Audit/History
SELECT 'risks' AS tbl, COUNT(*) AS cnt FROM risks
UNION ALL SELECT 'risk_scoring', COUNT(*) FROM risk_scoring
UNION ALL SELECT 'ce_control_library', COUNT(*) FROM ce_control_library
UNION ALL SELECT 'framework_controls_total', COUNT(*) FROM framework_controls
UNION ALL SELECT 'framework_controls_live', COUNT(*) FROM framework_controls WHERE deleted = 0
UNION ALL SELECT 'framework_controls_live_implicit', COUNT(*) FROM framework_controls WHERE deleted = 0 AND is_implicit = 1
UNION ALL SELECT 'risk_controls_total', COUNT(*) FROM risk_controls
UNION ALL SELECT 'risk_controls_orphan', COUNT(*) FROM risk_controls rc LEFT JOIN risks r ON r.id = rc.risk_id WHERE r.id IS NULL
UNION ALL SELECT 'project_risks_total', COUNT(*) FROM project_risks
UNION ALL SELECT 'project_risks_dangling', COUNT(*) FROM project_risks pr LEFT JOIN risks r ON r.id = pr.risk_id WHERE r.id IS NULL
UNION ALL SELECT 'roles_total', COUNT(*) FROM roles
UNION ALL SELECT 'roles_active', COUNT(*) FROM roles WHERE is_active = 1
UNION ALL SELECT 'role_permissions', COUNT(*) FROM role_permissions
UNION ALL SELECT 'role_scopes', COUNT(*) FROM role_scopes
UNION ALL SELECT 'risk_scoring_history', COUNT(*) FROM risk_scoring_history
UNION ALL SELECT 'target_risk_scoring_history', COUNT(*) FROM target_risk_scoring_history
UNION ALL SELECT 'ce_change_log', COUNT(*) FROM ce_change_log
UNION ALL SELECT 'ce_effectiveness_audit_log', COUNT(*) FROM ce_effectiveness_audit_log
UNION ALL SELECT 'target_risk_audit_log', COUNT(*) FROM target_risk_audit_log
UNION ALL SELECT 'audit_log', COUNT(*) FROM audit_log;
```
