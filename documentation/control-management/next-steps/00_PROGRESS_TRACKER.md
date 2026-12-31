# 00 — CONTROL MANAGEMENT: PROGRESS TRACKER

**Hệ thống:** MBIT Risk Management System (`code-mbrisk`)  
**Phạm vi:** Documentation & Design Preparation — Control Management End-to-End Design Review  
**Ngày hoàn tất:** 2026-12-17  
**Trạng thái tổng thể:** `COMPLETED (DOCUMENTATION & DESIGN PREPARATION)` — **`READY FOR BUSINESS REVIEW` / `BLOCKED FOR IMPLEMENTATION`** (14/14 Business Decisions `PENDING APPROVAL`; Gate A–E chưa được phê duyệt)

---

## 1. Bảng theo dõi tiến độ các giai đoạn (Stages 1–11)

| Giai đoạn | Hạng mục | Status | Output File | Evidence chính | Blockers | Next Action |
| :--- | :--- | :---: | :--- | :--- | :--- | :--- |
| **Stage 0** | Progress Tracker | `DONE` | `00_PROGRESS_TRACKER.md` | Theo dõi xuyên suốt 11 giai đoạn + Safety Guardrails | Không | Duy trì khi bước sang vòng Business Review |
| **Stage 1** | Repository & Documentation Audit | `DONE` | `01_CURRENT_STATE_AUDIT.md` | Đọc 11 Business Approval docs, 14 Technical Design docs, `projects/mvp/*`, `database/migrations/126..142`, `includes/ce_*.php`, `includes/rbac_*.php`, `tests/*`; ghi nhận 8 mâu thuẫn `DISC-01..08` | Không có kết nối MariaDB trực tiếp trong sandbox (ghi rõ `[NOT VERIFIED LIVE IN THIS SESSION]` cho số liệu hàng DB) | Xác minh live DB trước M0 (Gate B) |
| **Stage 2** | Business & Architecture Gap Analysis | `DONE` | `02_GAP_ANALYSIS.md` | Đối chiếu 18 thành phần nghiệp vụ/kiến trúc kèm phân loại trạng thái chuẩn | 14/14 Business Decisions `PENDING APPROVAL`; `DISC-01..08` | Dùng làm tài liệu đầu vào Business Review |
| **Stage 3** | Target Architecture | `DONE` | `03_TARGET_ARCHITECTURE.md` | Kiến trúc 4 lớp, Mermaid Flowchart & Sequence Diagram, giải quyết 9 bài toán cốt lõi (Enterprise vs Project-local Option C, Team Inheritance Option C, Scope Taxonomy, 2 lớp OCE) | Chờ `CC-01..05`, `BLK-02`, `BLK-03A..D` | Trình duyệt Schema & Architecture Freeze tại Gate C |
| **Stage 4** | Database Design & Target ERD | `DONE` | `04_DATABASE_DESIGN.md`, `05_TARGET_ERD.md` | Rà soát 8 bảng `cm_*` gốc + chuẩn hóa 4 bảng thiếu (`cm_implementation_teams`, `cm_gate_policy_rules`, `cm_evidence_attachments`, `cm_audit_log`), bổ sung `row_version`, Mermaid ERD Enterprise & Project MVP | Chờ Gate C & `BLK-03A/B/D`, `CC-01/03/04/05` | Chốt Schema Freeze trước khi viết bất kỳ SQL migration nào |
| **Stage 5** | UI/UX & Workflow Specification | `DONE` | `06_UI_UX_AND_WORKFLOW_SPECIFICATION.md` | Thiết kế 6 phân hệ màn hình (Catalog, Detail, Implementation, OCE Assessment, Risk–Control Mapping, Project Control), tách bạch `IMPLEMENTED` vs `VALIDATED` vs `OCE`, Maker–Checker & xử lý `409 Conflict` | Phụ thuộc `BLK-03A..D`, `CC-03..05` | Trình Business/Product Owner duyệt UX cùng Gate A/C |
| **Stage 6** | OCE & CE Integration Specification | `DONE` | `07_OCE_CE_INTEGRATION_SPECIFICATION.md` | Luồng tính toán 6 tầng, công thức Weighted Average + Critical Gate + Coverage, bảo toàn 100% `phase4_unified` (`uses_de=false`, `ρ=0.7`, `α=0.5`, `CE_TOTAL_CAP=0.95`, triggers), quy trình Shadow Calculation 598 Risks | `BLK-02`, `BLK-03A..D`, `CC-01`, `CC-02` đang `PENDING APPROVAL` | Trình Risk Committee chốt các tham số `PROPOSED` tại Gate A |
| **Stage 7** | RBAC & Security Design | `DONE` | `08_RBAC_SECURITY_DESIGN.md` | 10 quyền `cm.*` trên Unified RBAC (`role_scopes`), `AUDITOR` chỉ đọc, Maker–Checker SoD, CSRF/IDOR/SQLi/TOCTOU, Evidence Access Control, `cm_audit_log` bất biến (triggers) | `CC-05` `PENDING APPROVAL`; cần truy vấn role thứ 12 (`DISC-06`) | Xác minh role thứ 12 trên `mbriskdata.roles` & chốt `CC-05` (Gate D) |
| **Stage 8** | Migration & Implementation Roadmap | `DONE` | `09_IMPLEMENTATION_ROADMAP.md` | 10 Workstreams (`WS-01..WS-10`) bám sát Migration 0–6, Rollback không phá hủy, Acceptance Criteria & ánh xạ Gate A–E | Gate A–E chưa được phê duyệt | Chờ Gate A–D và Gate E độc lập (`Dev/Test Only`) |
| **Stage 9** | Test Strategy & Acceptance | `DONE` | `10_TEST_STRATEGY_AND_ACCEPTANCE.md` | 27 nhóm kiểm thử bao phủ đầy đủ nghiệp vụ, bảo mật, concurrency, shadow calc, rollback & regression; phân tách rõ `Test Designed`/`Test Ready`/`Executed`/`Passed`/`UAT Approved` | Chưa có code `cm_*`; chưa được phép chạy test trên DB | Viết & chạy toàn bộ test trên `mbrisk_test123` sau Gate E |
| **Stage 10** | Remaining Business Decisions | `DONE` | `11_REMAINING_BUSINESS_DECISIONS.md` | Ma trận đầy đủ 14 quyết định `PENDING APPROVAL` (`BLK-01..04C`, `CC-01..05`) + 4 nhóm kỹ thuật phát sinh (`DISC-01..08`) | `0 / 14` quyết định được phê duyệt | Tổ chức phiên Business Review & ký `08_APPROVAL_WORKSHEET.md` |
| **Stage 11** | Final Readiness Assessment | `DONE` | `12_IMPLEMENTATION_READINESS_REPORT.md` | Đánh giá 7 trụ cột sẵn sàng, Gate A–E, trả lời 6 câu hỏi điều hành & Safety Attestation (`0` mutation) | Gate A, B, D, E = `BLOCKED`; Gate C = `READY WITH CONDITIONS` | Trình hồ sơ Business Review — **tuyệt đối không triển khai khi chưa có Gate E** |

---

## 2. Safety & Compliance Guardrails (Xác nhận cuối cùng)

| Chỉ số an toàn | Giá trị thực tế | Yêu cầu | Kết quả |
| :--- | :---: | :---: | :---: |
| Source files modified (PHP/JS/CSS) | `0` | `0` | PASS |
| Database writes (INSERT/UPDATE/DELETE) | `0` | `0` | PASS |
| Migrations created or executed | `0` | `0` | PASS |
| RBAC / `role_scopes` changes | `0` | `0` | PASS |
| CE Pipeline / Trigger changes | `0` | `0` | PASS |
| Production changes | `0` | `0` | PASS |
| Business Decisions marked `APPROVED` | `0 / 14` | `0 / 14` | PASS |
| Deliverables created in `documentation/control-management/next-steps/` | `13` files | `13` files | PASS |
