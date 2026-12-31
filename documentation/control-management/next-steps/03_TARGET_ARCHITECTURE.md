# 03 — TARGET ARCHITECTURE (CONTROL MANAGEMENT MODULE)

**Ngày lập:** 2026-12-17  
**Cơ sở tham chiếu:** `technical-design/04_TARGET_ARCHITECTURE.md`, `business-approval/00..10`, `code-mbrisk/projects/mvp/`, `code-mbrisk/includes/ce_pipeline.php`, `code-mbrisk/includes/rbac_unified.php`.  
**Nguyên tắc bất biến:** Một Control Catalog tập trung (`ce_control_library` mở rộng), một CE Engine duy nhất (`CE_PIPELINE_MODE = 'phase4_unified'`), thiết kế DB additive-only, tách bạch rõ Catalog ↔ Implementation ↔ Assessment ↔ Risk Mapping, không phá vỡ Risk Management & Project MVP hiện hữu.

---

## 1. Kiến trúc tổng thể 4 lớp + Tích hợp Project & CE Pipeline

```mermaid
flowchart LR
    subgraph L1["Lớp 1: Enterprise Catalog Layer (Versioned, Maker-Checker)"]
        CL["ce_control_library\n(Extended: objective, version, approval)"]
        MC["cm_measure_catalog\n(Standardized Measures)"]
        CMM["cm_control_measure_map\n(M:N, weight_l/i, criticality, effective dates)"]
        GPR["cm_gate_policy_rules\n(Config-driven Gate Caps - Pending BLK-03A/B)"]
        CL --- CMM --- MC
    end

    subgraph L2["Lớp 2: Implementation Layer (Scoped + Option C Teams)"]
        CI["cm_control_implementations\n(ORG/CENTER/TEAM/SYS/APP + framework_control_id bridge)"]
        CIT["cm_implementation_teams\n(PRIMARY + SUPPORTING Teams)"]
        IM["cm_implementation_measures\n(INHERITED / OVERRIDDEN + Status + Exception)"]
        CL --> CI
        CI --- CIT
        CI --> IM
        MC --> IM
    end

    subgraph L3["Lớp 3: Evidence & Control-Level OCE Assessment (Append-Only)"]
        EV["cm_evidence_attachments\n(Evidence + Validation + Findings)"]
        MA["cm_measure_assessments\n(Period, OCE_L/I, state, workflow)"]
        CA["cm_control_assessments\n(Weighted OCE + Critical Gate = Final OCE)"]
        IM --> MA
        MA --- EV
        MA --> CA
        GPR -.-> CA
    end

    subgraph L4["Lớp 4: Risk-Control Mapping & Approved CE Adapter"]
        RCM["cm_risk_control_mappings\n(risk_id, impl_id, current/target, coverage)"]
        RCA["cm_risk_control_assessments\n(Applied OCE = Final OCE x Coverage, sync_hash)"]
        ADP["Approved CE Adapter\n(Idempotent Sync + Shadow Mode)"]
        RCE["Existing: risk_control_effectiveness\n(via framework_control_id bridge)"]
        CEP["Existing: compute_ce_pipeline()\n(phase4_unified, uses_de=false, rho=0.7, alpha=0.5, cap=0.95)"]
        RS["Existing: risk_scoring & History"]
        CA --> RCA
        RCM --> RCA
        RCA --> ADP --> RCE --> CEP --> RS
    end

    subgraph PRJ["Project Control Management (Option C: Catalog + Project-Local)"]
        MVP["projects/mvp/\n(mvp_project_risk_controls: LIBRARY / PROJECT_LOCAL)"]
        CL -. "Read-only Snapshot" .-> MVP
        MVP -. "Optional Promotion Proposal (Phase 2)" .-> CL
    end
```

---

## 2. Giải quyết 9 bài toán cốt lõi về Mô hình nghiệp vụ & Kiến trúc

### 2.1 Enterprise Control và Project-local Control (Phương án C)
- **Enterprise Control (`ce_control_library`):** Quản lý tập trung cấp doanh nghiệp, độc lập với từng Risk hay Project, có vòng đời `Draft → Review → Approved → Deprecated`, có phiên bản (`version`) và ngày hiệu lực (`effective_from`), bắt buộc Maker–Checker (`approved_by ≠ created_by`).
- **Catalog-based Project Control:**
  - Trong phạm vi `projects/mvp/` hiện tại: tạo bản ghi `mvp_project_risk_controls` với `control_source = 'LIBRARY'`, liên kết `library_control_id`, lưu `snapshot_json` read-only.
  - Khi tích hợp lên Enterprise Control Management (sau Gate E): triển khai bằng `cm_control_implementations` với `scope_type = 'APPLICATION'`, `scope_id = projects.value`, tham chiếu `library_control_id` và `library_version_snapshot`.
- **Project-local Control:**
  - Cho phép tạo Control cục bộ trong Project (`control_source = 'PROJECT_LOCAL'`) khi Enterprise Catalog chưa có Control phù hợp.
  - **Không tự động** đưa vào `ce_control_library`.
  - Ở giai đoạn mở rộng (Phase 2), hỗ trợ luồng **Catalog Promotion Request**: Project Owner đề xuất → `RISK_MANAGER` rà soát chuẩn hóa (`cm.catalog.manage`) → `CENTER_DIRECTOR`/`GLOBAL_ADMIN` phê duyệt (`cm.catalog.approve`, SoD ≠ người tạo) → sinh Control chính thức trong `ce_control_library` và ghi nhận liên kết nguồn.

### 2.2 Catalog Control và Control Instance (Implementation)
- **Catalog Control (`ce_control_library`):** Định nghĩa chuẩn ("cái gì cần kiểm soát", mục tiêu, khung tiêu chuẩn, hướng dẫn triển khai). Không chứa trạng thái triển khai hay điểm OCE.
- **Control Instance (`cm_control_implementations`):** Một lần áp dụng cụ thể của Catalog Control tại một phạm vi tổ chức `(library_control_id, scope_type, scope_id)`. Một Catalog Control có thể có nhiều Instance ở nhiều Center/Team/System/Application khác nhau, mỗi Instance có Primary Team, Supporting Teams, chu kỳ đánh giá và tiến độ triển khai riêng.

### 2.3 Control và Measures (Quan hệ M:N có trọng số & phiên bản)
- `cm_measure_catalog` lưu danh mục Measure chuẩn có thể tái sử dụng giữa nhiều Control.
- `cm_control_measure_map` liên kết M:N giữa `ce_control_library` và `cm_measure_catalog` kèm `is_mandatory`, `criticality` (`normal`/`high`/`critical`), `weight_l`, `weight_i`, `version`, `effective_from`, `effective_to`.
- Một Measure có thể mang trọng số và mức độ Criticality khác nhau ở hai Control khác nhau (ví dụ: MFA là `critical` ở Control Quản lý tài khoản đặc quyền nhưng `high` ở Control Truy cập ứng dụng nội bộ).

### 2.4 Control Implementation và Measure Implementation
- Khi khởi tạo `cm_control_implementations`, hệ thống tự động sinh tập `cm_implementation_measures` tương ứng với các Measure đang hiệu lực trong `cm_control_measure_map`.
- **Tách bạch trạng thái triển khai vs kiểm chứng vs hiệu quả (không đồng nhất):**
  - **Trạng thái triển khai thực tế (`implementation_status`):** `NOT_IMPLEMENTED`, `IN_PROGRESS`, `IMPLEMENTED`, `NOT_APPLICABLE`.
  - **Trạng thái kiểm chứng & đánh giá (`assessment_state` trên `cm_measure_assessments`):** `NOT_ASSESSED`, `NOT_IMPLEMENTED`, `FAILED`, `NOT_APPLICABLE`, `APPROVED_EXCEPTION`, `VALIDATED`.
  - Một Measure có thể đã `IMPLEMENTED` (Team đã làm xong) nhưng vẫn ở `NOT_ASSESSED` (chưa kiểm chứng) hoặc `FAILED` (kiểm chứng không đạt) — do đó **không bao giờ** suy diễn `IMPLEMENTED ⇒ VALIDATED ⇒ OCE cao`.

### 2.5 Control-Level OCE và Risk–Control Applied OCE
- **Lớp A — Control-Level OCE (`cm_control_assessments`):** Đánh giá hiệu quả nội tại của một `cm_control_implementations` theo kỳ đánh giá (`assessment_period`, ví dụ `2026-Q4`), tổng hợp từ các `cm_measure_assessments` đã duyệt qua công thức Weighted Average + Critical Measure Gate → ra `final_oce_l`, `final_oce_i`. Độc lập hoàn toàn với Risk.
- **Lớp B — Risk–Control Applied OCE (`cm_risk_control_assessments`):** Một Control Implementation có thể gán cho nhiều Risk thông qua `cm_risk_control_mappings` (mỗi cặp có `stage ∈ {current, target}`, `applicability`, `coverage_l`, `coverage_i`, `justification`). Applied OCE phản ánh mức độ giảm thiểu thực tế của Control đó đối với riêng Risk đó (công thức Coverage phụ thuộc quyết định `BLK-03C`).

### 2.6 Control Version và Assessment Snapshot (Bất biến lịch sử)
- Mọi thay đổi cấu trúc Catalog/Measure/Weight (`CC-03`, `BLK-03D`) tạo phiên bản mới với `effective_from` trong tương lai hoặc kỳ mới; **tuyệt đối không** tính lại hay ghi đè các kỳ Assessment đã `approved`.
- Mỗi bản ghi `cm_control_assessments` và `cm_risk_control_assessments` là **append-only** (không sửa sau khi `approved`; đánh giá lại tạo bản ghi mới và đánh dấu bản cũ `superseded`) và đóng băng `formula_version`, `methodology_version`, `catalog_version_snapshot`, `weights_snapshot_json`, `gate_triggered_measure_ids_json`.

### 2.7 Primary Team và Supporting Teams
- Mỗi `cm_control_implementations` có chính xác **1 Primary Team** chịu trách nhiệm tổng thể và **0..N Supporting Teams** phối hợp thực hiện.
- Chuẩn hóa thành bảng quan hệ `cm_implementation_teams` (`assignment_type ENUM('PRIMARY','SUPPORTING')`, `UNIQUE (implementation_id, team_id)`) — tương đồng hoàn toàn với mẫu đã kiểm chứng trong `mvp_project_control_teams`, ngăn trùng lặp 1 Team vừa là Primary vừa là Supporting.

### 2.8 Measure Inherited Team và Overridden Team (Phương án C)
- Mỗi `cm_implementation_measures` có `owner_team_id` và `primary_team_mode ENUM('INHERITED','OVERRIDDEN') DEFAULT 'INHERITED'`.
- **Luồng cập nhật nguyên tử (Atomic Transaction):**
  1. Khi đổi Primary Team của `cm_control_implementations`: trong cùng 1 transaction, cập nhật `owner_team_id` **chỉ** cho các `cm_implementation_measures` có `primary_team_mode = 'INHERITED'`.
  2. Các Measure đang ở trạng thái `OVERRIDDEN` được **bảo toàn nguyên trạng**.
  3. Hỗ trợ thao tác `overridePrimary(team_id)` (chuyển sang `OVERRIDDEN`) và `restoreInheritance()` (trả về `INHERITED` + đồng bộ lại Primary Team của Control).
  4. Mọi lần đổi Team (cả trực tiếp và cascade) đều ghi bản ghi bất biến vào `cm_audit_log` kèm `before_json`/`after_json`.

### 2.9 Mô hình Phạm vi Tổ chức (`Scope Taxonomy`)
- Hỗ trợ 5 cấp `scope_type` trong `cm_control_implementations` (theo `CC-04` — `PENDING APPROVAL`):
  - `ORGANIZATION` (`scope_id = 0`) — Áp dụng toàn doanh nghiệp.
  - `CENTER` (`scope_id → centers.id`, 16 bản ghi) — Áp dụng cấp Trung tâm/Khối.
  - `TEAM` (`scope_id → team.value`, 57 bản ghi) — Áp dụng cấp Phòng/Team.
  - `SYSTEM` (`scope_id → assets.id`, 5 bản ghi) — Áp dụng cấp Hệ thống/Tài sản.
  - `APPLICATION` (`scope_id → projects.value`, 1 bản ghi) — Áp dụng cấp Ứng dụng/Dự án.
- **Kế thừa phạm vi (Scope Inheritance):** Một Risk thuộc Team T (trong Center C, thuộc Organization) có thể ánh xạ tới Control Implementation ở cấp `ORGANIZATION`, `CENTER = C`, `TEAM = T`, hoặc `SYSTEM`/`APPLICATION` liên quan thông qua `cm_risk_control_mappings`, với `coverage_l`/`coverage_i` phản ánh mức độ bao phủ thực tế tại phạm vi của Risk đó. Phase 1 vận hành ưu tiên trên `ORGANIZATION`/`CENTER`/`TEAM` do dữ liệu master `assets`/`projects` còn mỏng.

---

## 3. Luồng dữ liệu chính (Data, Assessment, Approval & Audit Flow)

```mermaid
sequenceDiagram
    autonumber
    actor Maker as Assessor / Team Lead
    actor Checker as Risk Manager / Center Director
    participant CM as Control Management Service
    participant DB as cm_* Tables + cm_audit_log
    participant Adapter as Approved CE Adapter
    participant CE as Existing CE Pipeline (phase4_unified)

    Maker->>CM: Nhập Measure Assessment + Upload Evidence (draft)
    CM->>DB: Validate RBAC/Scope + Optimistic Lock (row_version) + Ghi cm_measure_assessments & cm_audit_log
    Maker->>CM: Submit Assessment (draft -> submitted)
    CM->>DB: Chuyển workflow_status='submitted' + Tính preview Weighted OCE & Critical Gate
    Checker->>CM: Review & Approve Control Assessment (cm.assessment.approve)
    CM->>DB: Kiểm tra hard SoD (approver_id != assessor_id) + Lưu cm_control_assessments (approved, snapshot) + cm_audit_log
    Checker->>CM: Approve Risk-Control Mapping & Applied OCE (cm.risk_mapping.approve)
    CM->>DB: Lưu cm_risk_control_assessments (approved) + tính sync_hash (SHA-256)
    alt Shadow Mode (Migration 5)
        CM->>Adapter: Chạy Shadow Calculation (không ghi rce)
        Adapter->>CE: So sánh current_risk / target_risk dự kiến vs baseline 598 Risks
    else Live Sync (Sau Gate E & Shadow Sign-off)
        CM->>Adapter: Đồng bộ idempotent (chỉ bản ghi approved)
        Adapter->>DB: Upsert risk_control_effectiveness (qua framework_control_id bridge) + ce_change_log
        Adapter->>CE: Gọi compute_ce_pipeline() hiện hữu
        CE->>DB: Cập nhật risk_scoring & scoring_history (tôn trọng DB triggers)
    end
```

---

## 4. Nguyên tắc tích hợp với các phân hệ hiện hữu

1. **Tích hợp Risk Engine:** Chỉ đọc `risks` (`INNER JOIN` để lọc sạch orphan), không thay đổi cấu trúc `risks` hay `risk_scoring`, tôn trọng toàn bộ trigger bảo vệ treatment (`accept`/`transfer`/`avoid`).
2. **Tích hợp CE Pipeline:** Duy trì `CE_PIPELINE_MODE = 'phase4_unified'`, `uses_de = false`, `ρ = 0.7`, `α = 0.5`, `CE_TOTAL_CAP = 0.95`, buckets `0.1/0.3/0.5/0.7/0.9`. Adapter chỉ truyền `applied_oce_l/i` đã duyệt vào `rce` thông qua cầu nối `framework_control_id` (`CC-01`).
3. **Tích hợp Project Management (`projects/mvp/`):** Giữ nguyên cô lập 5 bảng `mvp_*` trong suốt giai đoạn MVP; Project 937 giữ nguyên 2 dòng dangling `project_risks` (`BLK-04C`); các tính năng Enterprise kết nối thông qua `scope_type = 'APPLICATION'` và cầu nối read-only sang `ce_control_library`.
4. **Tích hợp Unified RBAC:** Toàn bộ API/UI Control Management gọi `rbac_can($uid, 'cm.*')` và `get_user_scope($uid)` trên `role_scopes` (`RBAC_UNIFIED_STRICT = true`), không dùng `permission_to_user`.
