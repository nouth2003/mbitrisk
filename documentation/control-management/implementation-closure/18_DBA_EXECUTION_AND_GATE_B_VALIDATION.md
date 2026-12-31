# 18 — DBA EXECUTION & GATE B VALIDATION (PHASE 2)

**Timestamp kiểm tra:** `2026-12-17 17:15 (+07:00)`  
**Kết quả Phase 2:** **`NOT EXECUTED — DBA EVIDENCE PENDING` (`GATE B = NOT PASSED / NOT VERIFIED`)**

---

## 1. Kết quả kiểm tra 6 bước DBA (`15_APPROVAL_AND_GATE_ACTION_TRACKER.md §B`)

| Bước | Nội dung | Trạng thái | Lý do / Bằng chứng |
| :-: | :--- | :---: | :--- |
| 1 | Live baseline 15 nhóm bảng (`risks`, `rce` 8 chiều, `translations` dòng vs cặp, `framework_controls`, `risk_controls`, `project_risks`, RBAC, Audit) | **`NOT EXECUTED`** | Sandbox không có quyền kết nối `unix:///var/run/docker.sock` tới `mbrisk-db` |
| 2 | Xác minh Role #12 (`DISC-06`: `SELECT id, slug, name, is_active FROM roles ORDER BY id;`) | **`NOT EXECUTED`** | Như trên (`roles.is_active` đã xác minh tồn tại trong schema; danh tính Role #12 vẫn **`NOT VERIFIED LIVE`**) |
| 3 | Schema, Indexes, Views & Triggers baseline | **`NOT EXECUTED`** | Chưa trích xuất live từ `information_schema` |
| 4 | M0 `mariadb-dump` (không `--databases`, kiểm tra `grep = 0`, `.sha256`) | **`NOT EXECUTED`** | Chờ DBA chạy trực tiếp trên host (đĩa trống đo lúc `16:37`: `10 GiB` / `97%`) |
| 5 | Restore Drill vào DB cô lập `mbrisk_restore_drill` (+ vá `F-G1-01` View DEFINER) | **`NOT EXECUTED`** | Chưa có quyền DBA và chưa có file dump M0 |
| 6 | Reconciliation sau Restore (`g1_validate_restore.php` + `CHECKSUM TABLE` nguồn `mbriskdata`) | **`NOT EXECUTED`** | Phụ thuộc Bước 5 |

---

## 2. Đánh giá Gate B Acceptance

- **5 output bắt buộc từ DBA:** **`0 / 5` đã nhận**.
- **Gate B Status:** **`NOT PASSED` (`DBA EVIDENCE PENDING`)**.
- **Hướng dẫn thực thi:** DBA chạy nguyên gói lệnh tại `15_APPROVAL_AND_GATE_ACTION_TRACKER.md §B.1–B.2` và gửi lại đủ 5 output để cập nhật vào báo cáo này.


---

## 3. KẾT QUẢ THỰC THI LIVE READ-ONLY (`2026-12-17 10:20:28 UTC` / `17:20:28 +07:00`)

- **Database:** `mbriskdata` (`10.11.16-MariaDB-ubu2204`, `295.31 MB`, `329` base tables, `7` views, `8` triggers, `90` FKs).
- **Bước 1 (Live Baseline 15 nhóm bảng) — `VERIFIED LIVE`:**
  - Khớp 100% (`delta = 0`): `risks = 598`, `risk_scoring = 598`, `ce_control_library = 37`, `framework_controls = 3,051` (`1,802` live, `1,801` `is_implicit=1`), `rce = 1,328` (`923` current, `405` planned, `12` live, `1,316` orphan risk, `1,304` orphan fc, `1,328` draft, `0` approved), `ce_control_library_translations = 148 rows` (`en ACTIVE: 74 rows / 37 pairs`, `en ORPHAN: 74 rows / 37 pairs`), `risk_controls = 200` (`200` orphan), `project_risks = 2` (`2` dangling), `role_permissions = 411`, `centers = 16`, `team = 57`, `assets = 5`, `projects = 1`.
  - Chênh lệch thực tế so với snapshot `01_DATABASE_AUDIT.md`: `roles = 11` (`-1`), `permissions = 150` (`+13`), `role_scopes = 410` (`+14`), `risk_scoring_history = 1,858` (`+171`), `target_risk_scoring_history = 7,194` (`+179`), `ce_change_log = 2,937` (`+231`), `ce_effectiveness_audit_log = 786` (`+162`), `target_risk_audit_log = 97,569` (`+4,789`), `audit_log = 277,887` (`-37,913`, do snapshot cũ dùng ước lượng InnoDB).
- **Bước 2 (Role #12 — `DISC-06`) — `VERIFIED LIVE & CLOSED`:** `11 / 11` active roles khớp chính xác `11_RBAC_AUDIT_AND_DESIGN.md:5` (không có Role #12).
- **Bước 3 (Schema/Triggers/FKs) — `VERIFIED LIVE`:** Đủ `329` bảng, `7` views, `8` triggers (bao gồm 3 treatment guards trên `rce`/`risk_scoring` và 4 immutable audit triggers), `90` FKs.
- **Bước 4–6 (M0 Backup + Restore Drill vào `mbrisk_restore_drill` + `g1_validate_restore.php`) — `NOT EXECUTED`:** Chờ xác nhận chạy M0 dump & restore vào `mbrisk_restore_drill` (hiện đang ở `264.38 MB` / `331` objects từ G1).
- **Trạng thái Gate B sau kiểm tra live:** **`PARTIALLY VERIFIED (3/6 STEPS DONE — STILL NOT PASSED UNTIL M0 BACKUP & RESTORE DRILL COMPLETED)`**.


---

## 4. CẬP NHẬT ĐÓNG GATE B (`2026-12-17 17:26 +07:00`) — **`GATE B = PASS`**

Đã hoàn tất Bước 4–6 (M0 Backup `200 MB`, SHA-256 `5f8a0712...`, `HAZARD_USE_COUNT=0`, Restore Drill `34s` vào `mbrisk_restore_drill`, `CHECKSUM TABLE` khớp 7/7 với `mbriskdata`, `g1_validate_restore.php` xác nhận `329` bảng / `7` views / `90` FKs / `598` risks / `0` mismatch). **`GATE B = PASS`**.
