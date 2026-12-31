# 04 — GATE B: FINAL LIVE BASELINE EVIDENCE

**Timestamp kiểm tra:** `2026-12-17 16:37 (+07:00)`  
**Environment / Database mục tiêu:** Local Docker (`mbrisk-db`, MariaDB `10.11.16`) — Database `mbriskdata`  
**Người thực hiện / Quyền truy cập:** Antigravity (Sandbox Read-Only — **không có quyền truy cập `unix:///var/run/docker.sock`**, không có CLI `mysql` trên host)  
**Kết luận Gate B:** **`NOT PASSED` — `NOT VERIFIED LIVE`** *(tuyệt đối không dùng snapshot cũ để đánh dấu PASS)*.

---

## 1. Bảng đối chiếu 15 nhóm bảng Baseline (`Expected` vs `Actual Live`)

| # | Nhóm bảng / Chỉ số | Expected (Snapshot `2026-12-17` trong `01_DATABASE_AUDIT.md`) | Actual Result (`2026-12-17 16:37`) | Difference | SQL Query chuẩn (Read-Only) |
| :-: | :--- | :---: | :---: | :---: | :--- |
| 1 | `risks` | `598` | `NOT VERIFIED LIVE` | `N/A` | `SELECT COUNT(*) FROM risks;` |
| 2 | `risk_scoring` | `598` (`1:1` với `risks`) | `NOT VERIFIED LIVE` | `N/A` | `SELECT COUNT(*) FROM risk_scoring;` |
| 3 | `ce_control_library` | `37` (active) | `NOT VERIFIED LIVE` | `N/A` | `SELECT COUNT(*) FROM ce_control_library;` |
| 4 | `ce_control_library_translations` | `148` dòng = `74` cặp `en` (`37` cặp active + `37` cặp orphan) | `NOT VERIFIED LIVE` | `N/A` | Xem `preflight-closure/04_GATE_B_BASELINE_VERIFICATION.md §3.B` |
| 5 | `framework_controls` | `3,051` tổng (`1,802` live; `1,801` `is_implicit=1`) | `NOT VERIFIED LIVE` | `N/A` | `SELECT COUNT(*), SUM(deleted=0), SUM(deleted=0 AND is_implicit=1) FROM framework_controls;` |
| 6 | `risk_control_effectiveness` (`rce`) | `1,328` tổng (`923` current, `405` planned, `12` live, `1,316` orphan risk, `1,304` orphan fc, `1,328` draft, `0` approved) | `NOT VERIFIED LIVE` | `N/A` | Xem `preflight-closure/04_GATE_B_BASELINE_VERIFICATION.md §3.A` |
| 7 | `risk_controls` | `200` tổng (`200` / `100%` orphan) | `NOT VERIFIED LIVE` | `N/A` | `SELECT COUNT(*) FROM risk_controls rc LEFT JOIN risks r ON r.id=rc.risk_id WHERE r.id IS NULL;` |
| 8 | `project_risks` | `2` tổng (`2` dangling: Project `937`, Risk `2739` & `2997`) | `NOT VERIFIED LIVE` | `N/A` | `SELECT COUNT(*) FROM project_risks pr LEFT JOIN risks r ON r.id=pr.risk_id WHERE r.id IS NULL;` |
| 9 | `roles` | `12` (`11` trong G3 `2026-12-14`; Role #12 chưa xác minh) | `NOT VERIFIED LIVE` | `N/A` | `SELECT id, slug, name, is_active FROM roles ORDER BY id;` |
| 10 | `permissions` / `role_permissions` | `137` / `411` | `NOT VERIFIED LIVE` | `N/A` | `SELECT COUNT(*) FROM permissions; SELECT COUNT(*) FROM role_permissions;` |
| 11 | `role_scopes` | `396` | `NOT VERIFIED LIVE` | `N/A` | `SELECT COUNT(*) FROM role_scopes;` |
| 12 | `risk_scoring_history` / `target_risk_scoring_history` | `1,687` / `7,015` | `NOT VERIFIED LIVE` | `N/A` | `SELECT COUNT(*) FROM risk_scoring_history; SELECT COUNT(*) FROM target_risk_scoring_history;` |
| 13 | `ce_change_log` / `ce_effectiveness_audit_log` | `2,706` / `624` | `NOT VERIFIED LIVE` | `N/A` | `SELECT COUNT(*) FROM ce_change_log; SELECT COUNT(*) FROM ce_effectiveness_audit_log;` |
| 14 | `target_risk_audit_log` / `audit_log` | `92,780` / `315,800` | `NOT VERIFIED LIVE` | `N/A` | `SELECT COUNT(*) FROM target_risk_audit_log; SELECT COUNT(*) FROM audit_log;` |
| 15 | `centers` / `team` / `assets` / `projects` | `16` / `57` / `5` / `1` | `NOT VERIFIED LIVE` | `N/A` | `SELECT COUNT(*) FROM centers; ...` |

---

## 2. Điều kiện đóng Gate B (Phần Baseline)

Quản trị viên có quyền Read-Only trên `mbrisk-db` thực thi bộ truy vấn tại `preflight-closure/04_GATE_B_BASELINE_VERIFICATION.md §3`, lưu output nguyên văn kèm timestamp, người chạy và quyền truy cập, sau đó điền vào cột `Actual Result` và `Difference` ở bảng trên. Không tự sửa dữ liệu để ép khớp snapshot cũ.
