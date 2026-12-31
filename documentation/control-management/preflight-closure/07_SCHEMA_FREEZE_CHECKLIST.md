# 07 — SCHEMA FREEZE CHECKLIST (WORKSTREAM 6)

**Ngày rà soát:** 2026-12-17  
**Phạm vi đối chiếu:** 12 bảng `cm_*` đề xuất (`next-steps/04_DATABASE_DESIGN.md`, `05_TARGET_ERD.md`) + 2 bảng mở rộng additive (`ce_control_library`, `risk_control_effectiveness`) đối chiếu với `technical-design/04..11` và `DISC-01`–`DISC-08`.  
**Ranh giới an toàn:** Chỉ là checklist đánh giá sẵn sàng Schema Freeze — **KHÔNG** tạo file DDL `.sql` và **KHÔNG** tạo migration.

---

## 1. Bảng Schema Freeze Checklist (14 thành phần cốt lõi & `DISC-01`–`DISC-08`)

| # | Thành phần / Bảng / Cơ chế | Liên kết DISC / Decision | Trạng thái | Bằng chứng & Điều kiện để đạt `READY` (Schema Freeze) |
| :-: | :--- | :--- | :---: | :--- |
| 1 | **`ce_control_library` (Additive Extend)** | `CC-03`, `BLK-04B` | **`READY WITH CONDITIONS`** | Giữ nguyên 37 bản ghi/ID; thêm cột nullable/default (`control_objective`, `owner_user_id`, `version`, `effective_from`, `approval_status`, `approved_by/at`, `row_version`); không thêm FK lên `translations` ở M1. Chờ duyệt `CC-03` & `BLK-04B`. |
| 2 | **`cm_measure_catalog`** | `CC-03` | **`READY WITH CONDITIONS`** | Đã đủ trường nghiệp vụ (Implementation/Evidence Requirement, Expected Outcome, Assessment Criteria, Criticality, `version`, `effective_from`, `lifecycle_status`, `row_version`). Chờ duyệt `CC-03`. |
| 3 | **`cm_control_measure_map`** | `BLK-03D`, `BLK-03A` | **`BLOCKED`** | Thiết kế `weight_l`/`weight_i` (`DECIMAL(6,4) >= 0`), `version`, `effective_from/to`, `gate_cap_override_l/i` đã khớp. Bị chặn bởi `BLK-03D` & `BLK-03A` (`PENDING APPROVAL`). |
| 4 | **`cm_gate_policy_rules`** *(mới bổ sung)* | **`DISC-04`**, `BLK-03A/B` | **`BLOCKED`** | Giải quyết triệt để mâu thuẫn 1 cặp cột `gate_cap_l/i` vs multi-state caps (`05` vs `08`). Cần ký duyệt Gate C (Schema Freeze) và chốt ngưỡng số học tại `BLK-03A`/`BLK-03B`. |
| 5 | **`cm_control_implementations` + Scope Taxonomy + Bridge** | `CC-01`, `CC-04` | **`READY WITH CONDITIONS`** | Hỗ trợ đủ 5 `scope_type` (`ORGANIZATION`, `CENTER`, `TEAM`, `SYSTEM`, `APPLICATION`), `UNIQUE (library_control_id, scope_type, scope_id)`, cầu nối 1:1 `framework_control_id`, `row_version`. Chờ duyệt `CC-01` & `CC-04`. |
| 6 | **`cm_implementation_teams`** *(mới bổ sung)* | **`DISC-02`**, `CC-04` | **`READY WITH CONDITIONS`** | Chuẩn hóa Primary/Supporting Teams thay JSON (`UNIQUE (implementation_id, team_id)`), đồng bộ mẫu `mvp_project_control_teams`. Cần ký bổ sung vào Gate C Schema Freeze. |
| 7 | **`cm_implementation_measures` + Team Inheritance Option C** | `CC-04`, `BLK-03B`, **`DISC-03`** | **`READY WITH CONDITIONS`** | Hỗ trợ `primary_team_mode ENUM('INHERITED','OVERRIDDEN')`, tách bạch `implementation_status` khỏi `assessment_state`, có `exception_id`/`exception_expires_at` và `row_version`. Chờ duyệt `CC-04` & `BLK-03B`. |
| 8 | **`cm_measure_assessments`** | `BLK-03A/B`, **`DISC-03`** | **`READY WITH CONDITIONS`** | Append-only sau `approved`, tách `de_percent` (informational), có `validation_status`, `findings`, `assessor_id <> approver_id`, `row_version`. Chờ duyệt `BLK-03A/B` & `CC-05`. |
| 9 | **`cm_evidence_attachments`** *(mới bổ sung)* | **`DISC-05`**, `CC-05` | **`READY WITH CONDITIONS`** | Giải quyết mâu thuẫn Evidence giữa `07_ERD.md` và `05_DATABASE_DESIGN.md`; hỗ trợ `sha256_checksum`, `entity_type`, `validation_state`, soft-archive `is_archived`. Cần ký bổ sung Gate C & `CC-05`. |
| 10 | **`cm_control_assessments` (OCE Snapshots)** | `BLK-03A/B/D`, **`DISC-03`** | **`BLOCKED`** | Append-only, đóng băng `weighted_oce_*`, `gate_*`, `gate_triggered_measure_ids_json`, `weights_snapshot_json`, `final_oce_*`, `formula_version`, `valid_until`, `row_version`. Bị chặn bởi `BLK-03A/B/D`. |
| 11 | **`cm_risk_control_mappings` & `cm_risk_control_assessments`** | `BLK-02`, `BLK-03C`, **`DISC-03`** | **`BLOCKED`** | Hỗ trợ `stage ENUM('current','target')`, `applicability`, `coverage_l/i`, `justification`, `applied_oce_l/i`, `sync_hash`, `synced_rce_id`, `row_version`. Bị chặn bởi `BLK-02` & `BLK-03C`. |
| 12 | **`risk_control_effectiveness` (2 cột traceability nullable)** | `BLK-01`, `CC-02`, **`DISC-08`** | **`BLOCKED`** | Chỉ thêm 2 cột nullable (`cm_risk_control_assessment_id`, `sync_hash`), không FK cứng, không xóa 1.316 orphan. Bị chặn bởi `BLK-01`, `CC-02` và cần xử lý 5 hàm đọc orphan (`DISC-08`). |
| 13 | **`cm_audit_log` (Immutable + Triggers)** | **`DISC-02`**, `CC-05`, **`DISC-06`** | **`READY WITH CONDITIONS`** | Đã chuẩn hóa DDL (`operation_id`, `before_json`, `after_json`, `ip_address`, `user_agent`) + 2 triggers `BEFORE UPDATE/DELETE`. Chờ duyệt `CC-05` (retention) & xác minh live Role #12 (`DISC-06`). |
| 14 | **Project-local Control Promotion & `projects/mvp/` Boundary** | **`DISC-01`**, `BLK-04C` | **`READY WITH CONDITIONS`** | Giữ 5 bảng `mvp_*` (Migration 142) cô lập hoàn toàn ở Phase 1; không tự sửa 2 dangling `project_risks` (Project 937); bảng `cm_catalog_promotion_requests` tách sang Phase 2 sau khi Enterprise CM ổn định. |

---

## 2. Kết luận Schema Freeze Readiness

- **Tổng kết trạng thái 14 hạng mục:** `0 READY` | `9 READY WITH CONDITIONS` | `5 BLOCKED` | `0 NOT VERIFIED` (về mặt thiết kế; riêng dữ liệu live DB & Role #12 vẫn là `NOT VERIFIED LIVE`).
- **Kết luận:** **CHƯA ĐẠT SCHEMA FREEZE.** Về mặt kỹ thuật thiết kế đã khắc phục đầy đủ `DISC-01`–`DISC-05`, nhưng vẫn bị chặn cứng bởi **Gate A** (`BLK-01`, `BLK-02`, `BLK-03A/B/C/D`, `CC-01..05`) và yêu cầu ký duyệt **Gate C**.
