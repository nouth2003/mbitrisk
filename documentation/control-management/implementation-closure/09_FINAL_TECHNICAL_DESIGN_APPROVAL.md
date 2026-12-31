# 09 — FINAL TECHNICAL DESIGN APPROVAL RECORD (PHASE 3)

**Ngày chuẩn bị:** 2026-12-17  
**Trạng thái phê duyệt thiết kế kỹ thuật:** **`PENDING SIGN-OFF (BLOCKED BY GATE A & LIVE VERIFICATIONS)`**

---

## 1. Bộ hồ sơ Thiết kế Kỹ thuật trình ký duyệt (Gate C & Gate D)

1. Kiến trúc tổng thể: `next-steps/03_TARGET_ARCHITECTURE.md`
2. Thiết kế Cơ sở dữ liệu (12 bảng `cm_*` + 2 mở rộng additive): `next-steps/04_DATABASE_DESIGN.md` & `05_TARGET_ERD.md`
3. Đặc tả UI/UX & Workflow: `next-steps/06_UI_UX_AND_WORKFLOW_SPECIFICATION.md`
4. Đặc tả Tích hợp OCE & CE Pipeline: `next-steps/07_OCE_CE_INTEGRATION_SPECIFICATION.md`
5. Thiết kế RBAC, SoD, Evidence & Immutable Audit: `next-steps/08_RBAC_SECURITY_DESIGN.md`
6. Kế hoạch xử lý `DISC-08` & Ma trận Read/Write `rce`: `implementation-closure/02_DISC08_FINAL_REMEDIATION_PLAN.md` & `03_RCE_READ_WRITE_OWNERSHIP_MATRIX.md`
7. Lộ trình Migration M0–M6 & Chiến lược Kiểm thử: `preflight-closure/08_IMPLEMENTATION_BACKLOG.md` & `09_TEST_AND_ACCEPTANCE_MATRIX.md`

---

## 2. Biểu mẫu ký duyệt Thiết kế Kỹ thuật (Để trống — Không điền giả định)

| Vai trò phê duyệt | Phạm vi xác nhận | Quyết định (`Approve / Reject / Conditions`) | Họ tên | Ngày ký | Tham chiếu |
| :--- | :--- | :---: | :---: | :---: | :---: |
| **Principal Software Architect** | Target Architecture, CE Adapter, `DISC-01..08` | *(trống)* | *(trống)* | *(trống)* | *(trống)* |
| **Database Architect** | Schema Freeze 12 bảng `cm_*`, `row_version`, Indexing, M0–M6 | *(trống)* | *(trống)* | *(trống)* | *(trống)* |
| **Security & RBAC Reviewer** | 10 quyền `cm.*` (+ Role #12), SoD, IDOR/CSRF, Evidence, `cm_audit_log` | *(trống)* | *(trống)* | *(trống)* | *(trống)* |
| **CE Pipeline Owner** | Bảo toàn `phase4_unified`, triggers, RCE Write Ownership & Shadow Calc | *(trống)* | *(trống)* | *(trống)* | *(trống)* |
