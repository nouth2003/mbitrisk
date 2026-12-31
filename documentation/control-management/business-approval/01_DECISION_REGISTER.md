# 01 — Business Decision Register

**Trạng thái mặc định:** Tất cả 14 quyết định mới đều ở trạng thái `PENDING APPROVAL`. Không có quyết định nào được tự động đánh dấu `APPROVED`.

| Decision ID | Topic | Severity | Recommended Option (`TECHNICAL RECOMMENDATION`) | Status | Dependencies | Dossier File |
|---|---|---|---|---|---|---|
| `BLK-01` | Legacy `risk_control_effectiveness` Orphan Data (`1,316` / `1,328` dòng) | **CRITICAL** | Option A — Preserve nguyên trạng (chưa archive/xóa ở Migration 0) | `PENDING APPROVAL` | None | `02_BLK_01_RCE_ORPHAN_DATA.md` |
| `BLK-02` | Target CE Semantics (`current ∪ planned` + non-degradation) | **CRITICAL** | Option A + Option C — Preserve semantics + Adapter & Shadow Calculation | `PENDING APPROVAL` | None | `03_BLK_02_TARGET_CE_SEMANTICS.md` |
| `BLK-03A` | Critical Measure Gate Policy & Caps (`0.10` / `0.30` proposed) | **CRITICAL** | Option 4 — Hard Gate (cấu hình động) + Approval-based Exception | `PENDING APPROVAL` | `BLK-03B` | `04_BLK_03_CRITICAL_GATE_COVERAGE_WEIGHTS.md` |
| `BLK-03B` | Approved Exception Policy (TTL, Approver, Evidence, Expiry) | **CRITICAL** | Policy-governed Exception linked to `document_exceptions` + auto-expiry | `PENDING APPROVAL` | None | `04_BLK_03_CRITICAL_GATE_COVERAGE_WEIGHTS.md` |
| `BLK-03C` | Risk-Level Coverage Model (`OCE_Risk = Final_OCE_Impl × Coverage` vs. Independent KPI) | **CRITICAL** | Option A (Multiplier với bắt buộc bằng chứng + Approval) hoặc Option B (nếu ưu tiên tránh chủ quan) | `PENDING APPROVAL` | `BLK-02`, `BLK-03A` | `04_BLK_03_CRITICAL_GATE_COVERAGE_WEIGHTS.md` |
| `BLK-03D` | Weight_L & Weight_I Governance (Normalization, Versioning, Approval) | **HIGH** | Per-axis weights trên M:N `cm_control_measure_map`, tự chuẩn hóa theo `SUM(w)`, version + effective date | `PENDING APPROVAL` | None | `04_BLK_03_CRITICAL_GATE_COVERAGE_WEIGHTS.md` |
| `BLK-04A` | Legacy `risk_controls` Orphan Data (`200` / `200` dòng) | **HIGH** | Preserve nguyên trạng (chỉ Snapshot Archive sau phê duyệt riêng) | `PENDING APPROVAL` | `BLK-01` | `05_BLK_04_LEGACY_ORPHAN_DATA.md` |
| `BLK-04B` | `ce_control_library_translations` Orphan Pairs (`37` cặp `en`) | **MEDIUM** | Preserve nguyên trạng (chỉ Archive trước khi thêm FK nếu được duyệt) | `PENDING APPROVAL` | None | `05_BLK_04_LEGACY_ORPHAN_DATA.md` |
| `BLK-04C` | `project_risks` Dangling Links (`2` dòng: Risk `2739`, `2997`) | **MEDIUM** | Preserve nguyên trạng trong MVP; tách phê duyệt archive riêng cho Project 937 | `PENDING APPROVAL` | None | `05_BLK_04_LEGACY_ORPHAN_DATA.md` |
| `CC-01` | `framework_controls` Operational Bridge (`1,801` / `1,802` `is_implicit = 1`) | **HIGH** | Giữ nguyên `framework_controls`; dùng `cm_control_implementations.framework_control_id` làm bridge vào `rce.control_id` | `PENDING APPROVAL` | `BLK-01` | `06_CROSS_CUTTING_BUSINESS_DECISIONS.md` |
| `CC-02` | Grandfathering Policy cho `12` dòng Live `rce` đang ở `lifecycle_status = 'draft'` | **MEDIUM** | Grandfathering read-only trong Shadow Mode; chỉ chuyển sang luồng mới sau khi đánh giá & phê duyệt | `PENDING APPROVAL` | `BLK-02`, `CC-01` | `06_CROSS_CUTTING_BUSINESS_DECISIONS.md` |
| `CC-03` | Enterprise Control & Measure Catalog Ownership, Versioning & Approval | **HIGH** | `RISK_MANAGER` / `GLOBAL_ADMIN` quản lý; Maker–Checker approval cho thay đổi trọng số/criticality/version | `PENDING APPROVAL` | `CC-05` | `06_CROSS_CUTTING_BUSINESS_DECISIONS.md` |
| `CC-04` | Control Implementation Scope Taxonomy & Team Inheritance (Option C) | **HIGH** | Phê duyệt 5 loại Scope (`ORGANIZATION`, `CENTER`, `TEAM`, `SYSTEM`, `APPLICATION`) + Option C Inheritance | `PENDING APPROVAL` | None | `06_CROSS_CUTTING_BUSINESS_DECISIONS.md` |
| `CC-05` | RBAC `cm.*` Permission Set, Maker–Checker SoD & Immutable Audit Retention | **HIGH** | Bổ sung bộ quyền `cm.*` trên unified RBAC (`role_scopes`), cấm self-approval, audit bất biến | `PENDING APPROVAL` | None | `06_CROSS_CUTTING_BUSINESS_DECISIONS.md` |
