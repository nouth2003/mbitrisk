# 08 — SCHEMA FREEZE FINAL VERIFICATION (PHASE 3)

**Ngày kiểm tra:** 2026-12-17  
**Trạng thái Schema Freeze:** **`BLOCKED — NOT SIGNED`** *(Thiết kế kỹ thuật 12 bảng `cm_*` đã đạt 100% yêu cầu kiến trúc, nhưng **chưa thể ký Schema Freeze** vì Gate A có `0/14 APPROVED`)*.

---

## 1. Kiểm tra tuân thủ 19 yêu cầu kiến trúc bắt buộc trên 12 bảng `cm_*`

| # | Yêu cầu kiến trúc bắt buộc | Ánh xạ Schema (`next-steps/04_DATABASE_DESIGN.md`) | Đạt thiết kế? | Blocker ký Freeze |
| :-: | :--- | :--- | :---: | :--- |
| 1 | Không tạo competing master Control Catalog | Tái sử dụng + mở rộng additive `ce_control_library` (giữ 37 IDs) | **Đạt** | `CC-03`, `BLK-04B` |
| 2 | Control có nhiều Measures; M:N `weight_l`/`weight_i` | `cm_measure_catalog` + `cm_control_measure_map` (`weight_l`, `weight_i >= 0`) | **Đạt** | `BLK-03D` |
| 3 | Có `version` và `effective_from`/`effective_to` | Trên `ce_control_library`, `cm_measure_catalog`, `cm_control_measure_map`, `cm_gate_policy_rules` | **Đạt** | `CC-03`, `BLK-03D` |
| 4 | Có Implementation Scope 5 cấp | `cm_control_implementations.scope_type ENUM('ORGANIZATION','CENTER','TEAM','SYSTEM','APPLICATION')` | **Đạt** | `CC-04` |
| 5 | Primary Team & Supporting Teams | `cm_implementation_teams` (`PRIMARY`/`SUPPORTING`, `UNIQUE (implementation_id, team_id)`) | **Đạt** | `CC-04`, Gate C |
| 6 | Measure Team Inheritance Option C (`INHERITED`/`OVERRIDDEN`) | `cm_implementation_measures.primary_team_mode` — đổi Primary chỉ cập nhật `INHERITED`, bảo toàn `OVERRIDDEN` & lịch sử | **Đạt** | `CC-04` |
| 7 | Tách bạch Implementation vs Validation vs Effectiveness | `implementation_status` (`NOT_IMPLEMENTED`/`IN_PROGRESS`/`IMPLEMENTED`/`NOT_APPLICABLE`) ≠ `validation_status` ≠ `assessment_state` ≠ `final_oce_*` | **Đạt** | `BLK-03A` |
| 8 | Có Evidence, Findings, Gate & Assessment Snapshot | `cm_evidence_attachments`, `cm_measure_assessments.findings`, `cm_gate_policy_rules`, `cm_control_assessments` (`weights_snapshot_json`, `gate_triggered_measure_ids_json`) | **Đạt** | `BLK-03A/B`, Gate C |
| 9 | Optimistic locking (`row_version`) | Đã bổ sung `row_version INT UNSIGNED NOT NULL DEFAULT 1` trên toàn bộ bảng mutable (`DISC-03`) | **Đạt** | Gate C |
| 10 | Immutable Audit Trail | `cm_audit_log` + 2 triggers `BEFORE UPDATE`/`BEFORE DELETE` (`SQLSTATE '45000'`) | **Đạt** | `CC-05` |
| 11 | Maker–Checker & SoD | `approved_by <> created_by`, `approver_id <> assessor_id`, `approved_by <> submitted_by` + Unified RBAC 10 quyền `cm.*` | **Đạt** | `CC-05`, `DISC-06` |
| 12 | Project Hybrid Option C (Catalog + Project-Local) & không tự promote | Giữ `projects/mvp/` (`mvp_project_risk_controls`: `LIBRARY`/`PROJECT_LOCAL`) cô lập; không tự đưa `PROJECT_LOCAL` vào `ce_control_library` | **Đạt** | `DISC-01` (Gate C) |
| 13 | Bảo toàn Project MVP & Project 937 | Không sửa 5 bảng `mvp_*`; không tự sửa 2 dangling `project_risks`; không tạo Risk giả | **Đạt** | `BLK-04C` |
| 14 | Tích hợp CE Pipeline qua Adapter (không tạo CE Engine thứ 2) | `cm_risk_control_mappings` + `cm_risk_control_assessments` (`sync_hash`) → `framework_control_id` bridge → `rce` → `compute_ce_pipeline()` (`phase4_unified`, Shadow Calc 598 Risks) | **Đạt** | `BLK-02`, `BLK-03C`, `CC-01`, `CC-02`, `DISC-08` |

---

## 2. Danh sách Blocker chặn ký Schema Freeze

1. **Gate A (`0 / 14 APPROVED`):** Chưa chốt `BLK-01..04C` và `CC-01..05` (đặc biệt `BLK-03A/B/C/D` ảnh hưởng trực tiếp đến `cm_gate_policy_rules`, `cm_control_measure_map`, `cm_risk_control_mappings`, `cm_risk_control_assessments`).
2. **Gate C Sign-Off:** Chưa có chữ ký phê duyệt chính thức cho 4 bảng bổ sung (`cm_implementation_teams`, `cm_gate_policy_rules`, `cm_evidence_attachments`, `cm_audit_log`) và cột `row_version`.
3. **Không tạo DDL `.sql` hay Migration** trước khi Schema Freeze được ký và Gate E được cấp.
