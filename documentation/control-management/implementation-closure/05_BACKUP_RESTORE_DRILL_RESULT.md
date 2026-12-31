# 05 — BACKUP & RESTORE DRILL RESULT (PHASE 1)

**Timestamp kiểm tra hạ tầng:** `2026-12-17 16:37 (+07:00)`  
**Trạng thái Restore Drill cho M0:** **`NOT EXECUTED — NOT VERIFIED LIVE`** *(không báo PASS; không chạy backup/restore khi chưa có quyền truy cập container `mbrisk-db` và phê duyệt phạm vi cleanup)*.

---

## 1. Kết quả kiểm tra điều kiện tiên quyết (Pre-Drill Checks)

| Hạng mục kiểm tra | Kết quả xác minh | Bằng chứng cụ thể | Đánh giá rủi ro |
| :--- | :--- | :--- | :--- |
| **1. `df -h` (Live Host Disk)** | **`10 GiB` trống / `280 GiB` (`97%` sử dụng)** | `df -h /Users/code_prj/mbrisk` chạy lúc `16:37`: `/dev/disk1s1 280Gi 251Gi 10Gi 97%` | **CẢNH BÁO (`97%`):** Đủ cho 1 dump (~`200 MB`) + 1 restore (~`250 MB`), nhưng bắt buộc dọn bớt archive cũ hoặc lưu off-host để tránh đầy đĩa. |
| **2. Dung lượng DB nguồn** | `mbriskdata = 295.13 MB` (`G0` snapshot) | `G0:L43-L45` (cần đo lại live trước khi chạy) | Thấp (thời gian import tham chiếu G1: ~`43s`). |
| **3. Container & Volume** | `mbrisk-db` (`mariadb:10.11`), `./db_data:/var/lib/mysql` | `docker-compose.yml:2-23` (không truy cập được docker socket từ sandbox) | **BLOCKED IN SANDBOX** — cần DBA chạy trực tiếp trên host. |
| **4. Lỗi View DEFINER `F-G1-01`** | 7 views dùng `DEFINER=mbriskuser@%` → lỗi `1356` khi restore sang schema khác tên | `G1:L243-L259` | **BẮT BUỘC** chạy `GRANT SELECT, SHOW VIEW ON mbrisk_restore_drill.* TO 'mbriskuser'@'%';` trước khi kiểm tra views. |
| **5. `log_bin = OFF`** | Không có binary log (không PITR) | `G2:L83-L107` | Mọi thay đổi M0–M6 phụ thuộc 100% vào full snapshot `mariadb-dump` trước mỗi pha. |
| **6. `backup-for-vps.sh` (`--databases`)** | Dùng `--databases "$MYSQL_DATABASE"` → chèn `CREATE DATABASE` / `USE mbriskdata` | `backup-for-vps.sh:90-99`, `G2:L122-L133` | **NGUY HIỂM CAO:** Cấm dùng script này cho M0 restore drill; bắt buộc dùng lệnh `mariadb-dump` không `--databases` tại `preflight-closure/05_BACKUP_RESTORE_READINESS.md §3` + kiểm tra `grep` trả về `0`. |

---

## 2. Kết quả Thực diễn Restore Drill (`mbrisk_restore_drill`)

- **Backup File & SHA-256:** `NOT EXECUTED`
- **Import Exit Code / Stderr:** `NOT EXECUTED`
- **Đối chiếu số bảng (`329` base tables), `7` views (DEFINER), `8` triggers, `90` FKs, indexes & row counts (`g1_validate_restore.php`):** `NOT EXECUTED`
- **Xác nhận `CHECKSUM TABLE` của `mbriskdata` trước/sau không đổi:** `NOT EXECUTED`
- **Kết luận:** Gate B (phần Backup & Restore Drill) giữ nguyên **`NOT PASSED`**.


---

## 3. KẾT QUẢ THỰC DIỄN M0 BACKUP & RESTORE DRILL (`2026-12-17 17:25–17:26 +07:00`) — **`GATE B = PASS`**

- **Backup File:** `/Users/code_prj/mbrisk/backups/cm_m0_pre_migration_mbriskdata_20261217.sql` (`200 MB`)
- **SHA-256:** `5f8a0712af2f8080048174dec7df38e88454e4b013ac62ce637f0bacbb56b749`
- **Kiểm tra an toàn `--databases`:** `HAZARD_USE_COUNT = 0` (0 lệnh `CREATE DATABASE` / `USE mbriskdata`).
- **Restore vào `mbrisk_restore_drill` (+ `GRANT SELECT, SHOW VIEW` cho `mbriskuser`):** Thành công trong `34s`, `exit code = 0`.
- **Đối chiếu `CHECKSUM TABLE` (7 bảng lõi — trước/sau `mbriskdata` vs `mbrisk_restore_drill`):** Khớp **100% (7/7)**: `risks=2162853207`, `risk_scoring=2221838576`, `ce_control_library=508880854`, `rce=3025495223`, `risk_controls=350101328`, `project_risks=4023494292`, `roles=3937363722` → **chứng minh `0` thay đổi trên `mbriskdata`**.
- **Output `g1_validate_restore.php` (`DB_DATABASE=mbrisk_restore_drill`):** `base_tables=329`, `views=7`, `foreign_keys=90`, `risks=598`, `rce=1,328` (`1,316` orphan), `risk_controls=200`, `project_risks=2`, `audit_log=277,887`, `risk_team_center_mismatch=0`, `orphan_risk_team=0`, `duplicate_operation_audit_keys=0`.
- **Kết luận Gate B:** **`PASS (VERIFIED LIVE)`**.
