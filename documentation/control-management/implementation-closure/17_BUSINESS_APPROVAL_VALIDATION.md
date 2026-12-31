# 17 — BUSINESS APPROVAL VALIDATION (PHASE 1)

**Timestamp kiểm tra:** `2026-12-17 17:15 (+07:00)`  
**Nguồn đối chiếu:** `06_BUSINESS_REVIEW_PACKAGE.md`, `business-approval/08_APPROVAL_WORKSHEET.md` (`L1–48`), `15_APPROVAL_AND_GATE_ACTION_TRACKER.md`.  
**Kết quả Phase 1:** **`BUSINESS REVIEW PENDING` — `0 / 14 APPROVED` (`14 / 14 PENDING APPROVAL`, `0 REJECTED`)**.

---

## 1. Xác minh 14 Quyết định Nghiệp vụ

| Decision ID | Nội dung quyết định | Phương án đã trình | Phương án được chọn | Thẩm quyền duyệt | Bằng chứng / Ngày duyệt | Trạng thái |
| :--- | :--- | :--- | :---: | :--- | :---: | :---: |
| `BLK-01` | `1,316` dòng `rce` orphan | A (Preserve) / B (Flag) / C (Archive) | *(chưa chọn)* | Data Owner | *(trống)* | `PENDING APPROVAL` |
| `BLK-02` | Target CE `current ∪ planned` + non-degradation | A+C (Preserve+Shadow) / B (Redesign) | *(chưa chọn)* | Risk Committee | *(trống)* | `PENDING APPROVAL` |
| `BLK-03A` | **Critical Measure Gate & Caps** | 1 / 2 / 3 / 4 (Hard Gate + Exception) | *(chưa chọn)* | Risk Committee / CISO | *(trống)* | `PENDING APPROVAL` |
| `BLK-03B` | **Approved Exception (TTL & Cap)** | A (Time-bound + Cap + Auto-revert) / B | *(chưa chọn)* | Risk Mgr / CISO | *(trống)* | `PENDING APPROVAL` |
| `BLK-03C` | **Coverage Model** | A (`× Coverage`) / B (KPI) / C (Tiers) | *(chưa chọn)* | Risk Committee | *(trống)* | `PENDING APPROVAL` |
| `BLK-03D` | `Weight_L` / `Weight_I` governance | A (2 trục `SUM(w)` versioned) / B (`SUM=1`) | *(chưa chọn)* | Risk Manager | *(trống)* | `PENDING APPROVAL` |
| `BLK-04A` | `200` dòng `risk_controls` orphan | A (Preserve tới M6) / B (Archive) / C | *(chưa chọn)* | Data Owner | *(trống)* | `PENDING APPROVAL` |
| `BLK-04B` | `37` cặp `en` translations orphan (`74` dòng) | A (Preserve, hoãn FK M1) / B / C | *(chưa chọn)* | Catalog Owner | *(trống)* | `PENDING APPROVAL` |
| `BLK-04C` | `2` dòng `project_risks` dangling (P937) | A (Preserve trong CM) / B (Gỡ riêng) | *(chưa chọn)* | Project Owner + SysAdmin | *(trống)* | `PENDING APPROVAL` |
| `CC-01` | Bridge `framework_controls` | A (1:1 bridge) / B (đổi `rce.control_id`) | *(chưa chọn)* | Architect + Risk Mgr | *(trống)* | `PENDING APPROVAL` |
| `CC-02` | Grandfathering `12` live `rce` `draft` | A (Grandfathering) / B (Force reassess) | *(chưa chọn)* | Risk Manager | *(trống)* | `PENDING APPROVAL` |
| `CC-03` | Catalog Ownership & Versioning | A (Maker–Checker) / B (Admin direct) | *(chưa chọn)* | CISO / Governance | *(trống)* | `PENDING APPROVAL` |
| `CC-04` | Scope Taxonomy & Option C Team | A (5 cấp + Option C) / B (2 cấp) | *(chưa chọn)* | Architect + Risk Mgr | *(trống)* | `PENDING APPROVAL` |
| `CC-05` | **Unified RBAC `cm.*`, SoD & Audit Retention** | A (10 quyền + `cm_audit_log`) / B (Legacy) | *(chưa chọn)* | CISO / Internal Audit | *(trống)* | `PENDING APPROVAL` |

---

## 2. Xác minh 4 nhóm tham số bắt buộc (`0 / 4 Đã chốt`)

1. **`BLK-03A` (Critical Measure Gate Caps):** **CHƯA CHỐT** (`NOT_IMPLEMENTED`, `FAILED`, `NOT_ASSESSED` L/I đều trống trên `08_APPROVAL_WORKSHEET.md:34-36`).
2. **`BLK-03B` (Approved Exception TTL & Cap):** **CHƯA CHỐT** (`08_APPROVAL_WORKSHEET.md:37` trống).
3. **`BLK-03C` (Coverage Model):** **CHƯA CHỐT** (`08_APPROVAL_WORKSHEET.md:38` trống).
4. **`CC-05` (Audit Retention):** **CHƯA CHỐT** (chưa có thời hạn lưu nóng online & lưu lạnh archive).

**Hành động yêu cầu:** Business Owner / Risk Committee / CISO / Data Owner ký điền đầy đủ Phần 1 & Phần 2 của `code-mbrisk/documentation/control-management/business-approval/08_APPROVAL_WORKSHEET.md`. Không tự phê duyệt thay người có thẩm quyền.
