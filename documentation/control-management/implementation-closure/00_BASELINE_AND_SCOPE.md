# 00 — BASELINE & SCOPE (PHASE 0 AUDIT)

**Ngày kiểm toán:** 2026-12-17 16:37 (+07:00)  
**Thư mục đầu ra:** `code-mbrisk/documentation/control-management/implementation-closure/` (không ghi đè hồ sơ lịch sử trong `business-approval/`, `technical-design/`, `next-steps/`, `preflight-closure/`).  
**Trạng thái Git:** Workspace `/Users/code_prj/mbrisk` không có thư mục `.git` tại root (`fatal: not a git repository`).

---

## 1. Kiểm kê & Đối chiếu toàn bộ Hồ sơ Nguồn (Phase 0)

| Nhóm hồ sơ | Thư mục thực tế | Số lượng | Thời điểm sửa gần nhất | Trạng thái thẩm quyền |
| :--- | :--- | :---: | :---: | :--- |
| **Business Approval Dossier** | `code-mbrisk/documentation/control-management/business-approval/` | `11` files | `2026-12-17 15:41` | **Nguồn thẩm quyền cho 14 quyết định & Gate A–E** (`08_APPROVAL_WORKSHEET.md`: **0/14 APPROVED**, **Gate E UNCHECKED/UNSIGNED**) |
| **Technical Design Suite** | `code-mbrisk/documentation/control-management/technical-design/` | `14` files | `2026-12-17 14:20` | **Nguồn thiết kế gốc** (ghi nhận 8 điểm lệch `DISC-01..08` cần bổ sung) |
| **Next-Steps Preparation** | `code-mbrisk/documentation/control-management/next-steps/` | `14` files (`00..13`) | `2026-12-17 16:08` | Chuẩn hóa 12 bảng `cm_*`, UI/UX, OCE–CE Adapter, RBAC, Roadmap, Test Strategy |
| **Pre-Flight Closure** | `code-mbrisk/documentation/control-management/preflight-closure/` | `10` files (`01..10`) | `2026-12-17 16:20` | Kết quả static scan `7,291` `.php` (`DISC-08`), `roles.is_active` (`DISC-06`), Gate B & Backup/Restore runbook |
| **Go-Live Closure & Infra** | `docs/go-live-closure/G0..G3`, `RBAC_DB_AUDIT.md`, `docker-compose.yml`, `backup-for-vps.sh`, `migrations/unified_rbac/`, `database/migrations/114..142` | Đầy đủ | `2026-12-14`–`17` | Bằng chứng hạ tầng (`mbrisk-db`, `mbriskdata = 295.13 MB`, G3 11 roles, G1 restore drill `g1_validate_restore.php`) |

---

## 2. Xác minh trạng thái thực tế trước khi thực hiện (Audit Before Change)

1. **Không có thay đổi mới nào trên `08_APPROVAL_WORKSHEET.md` sau Pre-Flight Closure:**
   - Đọc nguyên văn 48 dòng `code-mbrisk/documentation/control-management/business-approval/08_APPROVAL_WORKSHEET.md`: toàn bộ 14 dòng Phần 1 (`BLK-01..CC-05`) **trống**, Phần 2 (`BLK-03` tham số) **trống**, Phần 3 (`Gate E Decision`) **chưa tích và chưa ký**.
2. **Dung lượng đĩa thực tế đo được lúc `2026-12-17 16:37 (+07:00)` (`df -h /Users/code_prj/mbrisk`):**
   - `/dev/disk1s1`: `Size = 280Gi`, `Used = 251Gi`, **`Avail = 10Gi`**, **`Capacity = 97%`** *(cải thiện so với `3.2 GiB / 99%` tại G0, đủ cho dump ~`200 MB` + restore ~`250 MB` nhưng vẫn ở mức cảnh báo 97% cần giám sát)*.
3. **Kết nối Live MariaDB (`mbrisk-db`):** Sandbox chặn `unix:///var/run/docker.sock` (`permission denied`) và host không có CLI `mysql`/`php` → mọi truy vấn live DB (`DISC-06` Role #12, `Gate B` live baseline, Backup/Restore Drill M0) giữ nguyên trạng thái **`NOT VERIFIED LIVE`**.

---

## 3. Phạm vi được phép trong phiên này (Safety Boundary)

- **ĐƯỢC PHÉP:** Hoàn thiện toàn bộ **Phase 0 → Phase 5** (Read-Only audit sâu 8 đường ghi `rce` + 2 deletion guards `risk_controls`, hồ sơ Business Review, Schema Freeze Final, kiểm tra Gate A–D & Gate E) và tạo bộ 15 báo cáo trong `implementation-closure/`.
- **BỊ CHẶN CỨNG (Phase 6 KHÔNG THỰC HIỆN):** Do `08_APPROVAL_WORKSHEET.md` có `0/14 APPROVED`, Gate A–D = `NOT PASSED`, và Gate E = `NOT AUTHORIZED`, **tuyệt đối không sửa PHP/JS/CSS, không tạo/chạy SQL migration, không ghi DB, không thay đổi RBAC hay CE Pipeline**.
