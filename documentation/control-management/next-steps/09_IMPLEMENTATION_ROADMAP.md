# 09 — MIGRATION & IMPLEMENTATION ROADMAP

**Ngày lập:** 2026-12-17  
**Cơ sở đối chiếu:** `technical-design/09_MIGRATION_PLAN.md` (Migration 0–6), `business-approval/07_IMPLEMENTATION_ENTRY_CRITERIA.md` (Gate A–E).  
**Nguyên tắc tuyệt đối:** Không thay đổi thứ tự Migration 0–6 đã thiết kế; **không chạy bất kỳ Migration hay viết code nào** trước khi đạt đủ Gate A–D và có cấp phép độc lập tại **Gate E** (riêng từng môi trường: Dev/Test → Staging/UAT → Production Go-Live Approval).

---

## 1. Bản đồ trình tự Migration 0–6 & Cổng kiểm soát (Gates)

```mermaid
flowchart LR
    GA["Gate A\nBusiness Approval\n(14 Decisions)"] --> GB["Gate B\nData Governance\n& Backup"]
    GB --> GC["Gate C\nArchitecture &\nSchema Freeze"]
    GC --> GD["Gate D\nCE Compat, RBAC,\nAudit, Test"]
    GD --> GE["Gate E\nIndependent Impl\nAuthorization"]
    GE --> M0["M0: Baseline &\nOrphan Preserve"]
    M0 --> M1["M1: Catalog &\nMeasures + RBAC"]
    M1 --> M2["M2: Implementations\n& Option C Teams"]
    M2 --> M3["M3: Assessments &\nEvidence + Audit"]
    M3 --> M4["M4: Risk-Control\nMapping & Bridge"]
    M4 --> M5["M5: Shadow Calc\n(598 Risks) & Sync"]
    M5 --> UAT["Formal UAT &\nGo-Live Gate"]
    UAT --> M6["M6: Legacy\nRead-Only"]
```

---

## 2. Chi tiết 10 Workstreams triển khai (Đối chiếu Migration 0–6)

| WS | Workstream | Migration | Scope & Deliverables chính | Database Impact | Source Code Impact | Dependencies | Business Approval & Gate Required |
| :-: | :--- | :---: | :--- | :--- | :--- | :--- | :--- |
| **WS-01** | **Baseline, Data Governance & RBAC Foundation** | **M0 + M1** | Xác minh live baseline (`mbriskdata`), `mariadb-dump` + restore drill, giữ nguyên `1,316` `rce` orphan + `200` `risk_controls` + `37` cặp translation + `2` `project_risks`; thêm 10 quyền `cm.*` vào Unified RBAC (sau khi xác minh role thứ 12). | Chỉ đọc ở M0; `INSERT` 10 quyền `cm.*` vào `permissions` & `role_permissions` ở M1 (additive). | Thêm constants quyền `cm.*` & guard helper gọi `rbac_can()`; không sửa `rbac_unified.php` lõi. | Chốt role thứ 12 (`DISC-06`) | `BLK-01`, `BLK-04A/B/C`, `CC-05`; **Gate A, B, D, E** |
| **WS-02** | **Immutable Audit Foundation** | **M1** | Tạo `cm_audit_log` + 2 triggers `BEFORE UPDATE/DELETE` chặn sửa/xóa; xây dựng `CmAuditService` (hỗ trợ `operation_id`, `before_json`, `after_json`). | `CREATE TABLE cm_audit_log` + 2 triggers. | `includes/cm/CmAuditService.php`. | WS-01 | `CC-05`; **Gate C, D, E** |
| **WS-03** | **Enterprise Control Catalog Governance** | **M1** | Mở rộng `ce_control_library` (objective, version, effective_from, approval_status, approved_by/at, row_version); UI/API quản lý Catalog + Maker–Checker `Draft → Review → Approved → Deprecated`. | Additive `ALTER TABLE ce_control_library` (giữ nguyên 37 ID/bản ghi). | `includes/cm/CmCatalogService.php`, UI `/control-management/catalog/`. | WS-01, WS-02 | `CC-03`, `BLK-04B`; **Gate A, C, E** |
| **WS-04** | **Measure Catalog, Mapping & Gate Policy Rules** | **M1** | Tạo `cm_measure_catalog`, `cm_control_measure_map`, `cm_gate_policy_rules`; UI/API quản lý Measure, trọng số `weight_l`/`weight_i`, Criticality, versioning & Maker–Checker. | `CREATE TABLE cm_measure_catalog`, `cm_control_measure_map`, `cm_gate_policy_rules`. | `includes/cm/CmMeasureCatalogService.php`, API/UI Measure Catalog. | WS-03 | `BLK-03A`, `BLK-03B`, `BLK-03D`, `CC-03`; **Gate A, C, E** |
| **WS-05** | **Control Implementations, Scope & Option C Teams** | **M2** | Tạo `cm_control_implementations`, `cm_implementation_teams`, `cm_implementation_measures`; triển khai Scope Taxonomy (`ORG/CENTER/TEAM/SYS/APP`), cầu nối `framework_control_id`, và Option C Team Inheritance/Override atomic cascade. | `CREATE TABLE cm_control_implementations`, `cm_implementation_teams`, `cm_implementation_measures`. | `includes/cm/CmImplementationService.php`, `CmTeamInheritanceService.php`, UI `/control-management/implementations/`. | WS-04 | `CC-01`, `CC-04`; **Gate A, C, E** |
| **WS-06** | **Evidence, Validation & OCE Assessment Engine** | **M3** | Tạo `cm_measure_assessments`, `cm_evidence_attachments`, `cm_control_assessments`; cài đặt công thức Weighted Average, Critical Measure Gate (config-driven), Exception auto-expiry job, Evidence download proxy, Maker–Checker & snapshot bất biến. | `CREATE TABLE cm_measure_assessments`, `cm_evidence_attachments`, `cm_control_assessments`. | `includes/cm/CmAssessmentService.php`, `CmOceCalculator.php`, `CmEvidenceService.php`, UI `/control-management/assessments/`. | WS-05 | `BLK-03A`, `BLK-03B`, `BLK-03D`, `CC-05`; **Gate A, C, D, E** |
| **WS-07** | **Risk–Control Mapping & Applied OCE** | **M4** | Tạo `cm_risk_control_mappings`, `cm_risk_control_assessments`; mở rộng nullable `rce` (`cm_risk_control_assessment_id`, `sync_hash`); UI/API quản lý Current/Target mapping, Coverage, Justification, Risk-specific Evidence. | `CREATE TABLE cm_risk_control_mappings`, `cm_risk_control_assessments`; additive `ALTER TABLE risk_control_effectiveness`. | `includes/cm/CmRiskMappingService.php`, UI `/control-management/risk-mappings/` + tab read-safe trên Risk Detail. | WS-06 | `BLK-01`, `BLK-02`, `BLK-03C`, `CC-02`; **Gate A, B, C, E** |
| **WS-08** | **Approved CE Adapter & Shadow Calculation** | **M5** | Xây dựng `CmCeAdapterService` (idempotent via `sync_hash`, `framework_control_id` bridge, Current/Target isolation, grandfathering 12 dòng `rce` live `draft`); chạy Shadow Calculation trên toàn bộ **598 Risks**; bật live sync theo feature flag sau ký duyệt Shadow. | Không đổi DDL; chỉ ghi `rce` khi `CM_CE_LIVE_SYNC_ENABLED = true` (sau Shadow sign-off). | `includes/cm/CmCeAdapterService.php`, CLI script Shadow Reconciliation. **0 dòng sửa đổi** trong `ce_pipeline.php` hay triggers. | WS-07 | `BLK-02`, `CC-01`, `CC-02`; **Gate D, E + Shadow Sign-off** |
| **WS-09** | **Project Control Integration (Phase 2)** | **Post-M4 / M5** | Giữ `projects/mvp/` cô lập vận hành ổn định; xây dựng cầu nối đọc-ghi có kiểm soát cho Catalog-based Project Controls (`scope_type='APPLICATION'`) và quy trình Promotion Request cho `PROJECT_LOCAL` Control; không tự sửa 2 dangling `project_risks` của Project 937. | Tùy chọn `cm_catalog_promotion_requests` (Phase 2); không sửa 5 bảng `mvp_*` đang chạy. | Mở rộng có kiểm soát trong `projects/mvp/` hoặc adapter riêng. | WS-05, WS-06, `BLK-04C` | `BLK-04C`, `CC-03`, `CC-04`; **Gate C, E** |
| **WS-10** | **Cross-Center Reporting & Legacy Transition** | **M5 + M6** | Báo cáo tổng hợp Control/OCE/Coverage/Exception/Audit (`cm.reports.cross_center`, read-only cho `AUDITOR`); quét static code toàn repo xác minh phụ thuộc `rce` orphan & `risk_controls` (`DISC-08`); đánh dấu `risk_controls` & `ce_risk_controls` read-only sau UAT (không xóa lịch sử). | Không xóa dữ liệu; chỉ khóa ghi legacy sau UAT Sign-off ở M6. | UI Reporting + read-only views/endpoints. | WS-08 + Formal UAT | `BLK-01`, `BLK-04A`, `CC-05`; **Formal UAT + Go-Live Gate** |

---

## 3. Kiểm thử, Rollback & Tiêu chí nghiệm thu theo từng pha Migration

| Pha | Test Cases bắt buộc | Chiến lược Rollback (Non-Destructive) | Tiêu chí nghiệm thu (Acceptance Criteria) |
| :--- | :--- | :--- | :--- |
| **M0** | Baseline count verification SQL + restore drill | Khôi phục từ `mariadb-dump` M0 | 100% khớp số liệu baseline; restore drill thành công trên DB cô lập; `0` dòng orphan bị xóa |
| **M1** | Catalog CRUD, Versioning, Maker–Checker, `cm.*` RBAC, `cm_audit_log` immutability | `DROP` 4 bảng mới M1; gỡ quyền `cm.*`; giữ nguyên 37 dòng `ce_control_library` | 37 controls gốc nguyên vẹn; `approved_by <> created_by`; `UPDATE`/`DELETE` trên `cm_audit_log` bị chặn bởi trigger |
| **M2** | `REUSE-03`, Scope validation, Primary/Supporting overlap check | `DROP` 3 bảng M2 | `0` team ID không hợp lệ; đổi Primary Team chỉ cập nhật `INHERITED`, giữ nguyên `OVERRIDDEN` + ghi `cm_audit_log` |
| **M3** | `OCE-01..04`, `GATE-01..05`, `CT-03`, `CONC-01`, Evidence IDOR/checksum | `DROP` 3 bảng M3 | 100% pass OCE & Gate theo chính sách đã duyệt tại Gate A; không sửa được bản ghi đã `approved`; `409 Conflict` khi đụng độ |
| **M4** | `REUSE-02`, `RCM-01..03`, `CT-01` | `DROP` 2 bảng M4; xóa 2 cột nullable trên `rce` (nếu cần) | `not_applicable` bị loại sạch; `coverage < 1.0` thiếu lý do bị chặn; `0` orphan đưa vào `cm_risk_control_mappings` |
| **M5** | Shadow Calc 598 Risks, `CT-01..02`, `REG-01`, Idempotent retry (`CONC-01`) | Tắt feature flag `CM_CE_LIVE_SYNC_ENABLED = false` (`rce` giữ nguyên trạng thái ổn định gần nhất) | `0` chênh lệch ngoài dự kiến trên 598 Risks (kể cả 7 Risks có 12 dòng `rce` grandfathered); 100% pass regression CE Pipeline |
| **M6** | Full UAT Sign-off + Static code dependency scan | Mở lại quyền ghi legacy (nếu cần) | Biên bản UAT + Go-Live Approval; `0` xóa dữ liệu lịch sử (`audit_log`, `ce_change_log`, `risk_scoring_history`) |
