# 00 — Business Decision Executive Summary
## MBIT Risk Management System — Control Management

**Classification:** Business Decision & Approval Dossier (Documentation Only)  
**Input Basis:** All 14 Technical Design documents (`00_EXECUTIVE_SUMMARY.md` – `13_SOURCE_TRACEABILITY.md`) verified present and cross-checked  
**Implementation Status:** **NOT AUTHORIZED** (requires Gate A–E sign-off; zero code/DB changes executed)

---

## 1. Mục tiêu & Phạm vi

Hồ sơ này trình cấp có thẩm quyền xem xét và phê duyệt các quyết định nghiệp vụ và quản trị dữ liệu còn tồn đọng trước khi cấp phép chuyển sang giai đoạn Implementation cho mô hình Control Management mới:

`Control Catalog → Control Measures → Control Implementation → OCE Assessment → Risk–Control Mapping → Existing CE Pipeline (phase4_unified)`

**Nguyên tắc bất biến (VERIFIED FACT / Baseline cần bảo toàn):**
- Giữ nguyên **CE Engine duy nhất**: `CE_PIPELINE_MODE = phase4_unified` (`includes/ce_pipeline.php:17-20`), không tạo CE Engine thứ hai.
- DE chỉ mang tính thông tin (`uses_de = false`), không tham gia công thức CE.
- Giữ nguyên thang bucket `0.1 / 0.3 / 0.5 / 0.7 / 0.9`, clamp `[0.01, 0.9]`, `ρ = 0.7`, `α = 0.5`, trần `CE_TOTAL_CAP = 0.95`.
- Không xóa dữ liệu lịch sử, không tự động sửa orphan/dangling data, và không xem phê duyệt quyết định nghiệp vụ là giấy phép triển khai tự động.

---

## 2. Tổng hợp số lượng quyết định cần phê duyệt

Tổng số quyết định trong hồ sơ: **14 quyết định** — toàn bộ đang ở trạng thái **`PENDING APPROVAL`** (`0` APPROVED tự động):

| Nhóm | Số lượng | Mức độ nghiêm trọng | Tài liệu chi tiết |
|---|---:|---|---|
| **BLK-01** — Legacy `risk_control_effectiveness` Orphan Data (`1,316` / `1,328` dòng) | 1 | **CRITICAL** | `02_BLK_01_RCE_ORPHAN_DATA.md` |
| **BLK-02** — Target CE Semantics (`current ∪ planned` + non-degradation) | 1 | **CRITICAL** | `03_BLK_02_TARGET_CE_SEMANTICS.md` |
| **BLK-03A..D** — Critical Measure Gate, Approved Exception, Coverage, Weights | 4 | **CRITICAL / HIGH** | `04_BLK_03_CRITICAL_GATE_COVERAGE_WEIGHTS.md` |
| **BLK-04A..C** — Other Legacy Orphans (`risk_controls`, `translations`, `project_risks`) | 3 | **HIGH / MEDIUM** | `05_BLK_04_LEGACY_ORPHAN_DATA.md` |
| **CC-01..05** — Cross-Cutting Governance (Bridge `framework_controls`, Live Draft RCE, Catalog Ownership, Scope Taxonomy, RBAC/SoD) | 5 | **HIGH / MEDIUM** | `06_CROSS_CUTTING_BUSINESS_DECISIONS.md` |

---

## 3. Các vấn đề Critical & Khuyến nghị chính (`TECHNICAL RECOMMENDATION`)

1. **`BLK-01` (CRITICAL — 1,316 dòng RCE orphan):** Khuyến nghị **Option A (Preserve nguyên trạng)** trong giai đoạn đầu; chỉ tách/archive snapshot sau khi kiểm tra đầy đủ phụ thuộc báo cáo/audit và có phê duyệt riêng của Data Owner.
2. **`BLK-02` (CRITICAL — Target CE Semantics):** Khuyến nghị **Option A kết hợp Option C (Preserve `current ∪ planned` + non-degradation + Shadow Calculation)**; chỉ đồng bộ dữ liệu đã `APPROVED`, không thay đổi thuật toán CE Pipeline hiện hành.
3. **`BLK-03A..D` (CRITICAL — OCE Gate / Exception / Coverage / Weights):**
   - `BLK-03A` (Gate): Khuyến nghị **Option 4 (Hard Gate cấu hình động kết hợp Approval-based Exception)** — lưu ý ngưỡng `0.10`/`0.30` là `PROPOSED – BUSINESS APPROVAL REQUIRED`, tuyệt đối không áp dụng khi chưa phê duyệt. Không loại Measure `NOT_IMPLEMENTED`/`NOT_ASSESSED` khỏi mẫu số.
   - `BLK-03B` (Exception): Yêu cầu phê duyệt chính sách thời hạn, người duyệt (`Risk Manager`/`CISO`), bằng chứng bắt buộc và cơ chế tự động hết hạn.
   - `BLK-03C` (Coverage): Khuyến nghị **Option A** (`OCE_Risk = Final_OCE_Impl × Coverage`, `Coverage ∈ (0, 1]` có bằng chứng & phê duyệt; tách biệt hoàn toàn `Applicability`) nếu nghiệp vụ muốn phản ánh phạm vi che phủ vào điểm rủi ro, hoặc **Option B** (chỉ số độc lập) nếu muốn tránh rủi ro đánh giá chủ quan.
   - `BLK-03D` (Weights): Khuyến nghị trọng số riêng `weight_l` / `weight_i` trên quan hệ M:N `Control–Measure`, có versioning & effective date, không bắt buộc tổng = 1 (chuẩn hóa tự động theo `SUM(weight)`), yêu cầu Maker–Checker approval.
4. **`BLK-04A..C` (HIGH/MEDIUM — Other Orphans):** Phân tách xử lý riêng từng bảng; mặc định **Preserve nguyên trạng** cho `risk_controls` (`200`), `ce_control_library_translations` (`37` cặp) và `project_risks` (`2` dòng dangling `2739`/`2997`) cho tới khi có phê duyệt archive riêng.

---

## 4. Điều kiện chuyển sang Implementation

Chỉ được chuyển sang giai đoạn Implementation khi thỏa mãn đầy đủ **5 cổng kiểm soát (Gate A – Gate E)** trong `07_IMPLEMENTATION_ENTRY_CRITERIA.md`, trong đó **Gate E (Implementation Authorization)** là phê duyệt độc lập, tách biệt với việc phê duyệt các quyết định nghiệp vụ `BLK-01`..`CC-05`.
