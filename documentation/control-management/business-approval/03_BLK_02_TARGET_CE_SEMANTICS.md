# 03 — Decision Dossier: BLK-02 — Target CE Semantics

## Decision ID & Title
**`BLK-02` — Bảo toàn ngữ nghĩa tính Target CE (`current ∪ planned` + non-degradation) khi tích hợp Control Management**

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
Trong quá trình kiểm toán mã nguồn `phase4_unified`, phát hiện điểm khác biệt quan trọng giữa giả định thông thường ("Target chỉ tính trên planned controls độc lập") với hành vi thực tế của code: khi `planned_controls` khác rỗng, hàm `compute_ce_pipeline_stages()` tính Target CE trên **trạng thái tương lai `current ∪ planned`** (cùng `control_id`: `planned` ghi đè `current` nhưng có cơ chế **non-degradation** để Target không bị yếu hơn Current); khi `planned` rỗng, Target mirror Current (trừ trường hợp có migrated manual Target CE hoặc chiến lược `avoid`/`accept`/`transfer`). Cần phê duyệt chính thức việc giữ nguyên ngữ nghĩa này để tránh gây hồi quy hàng loạt trên `target_risk`.

### 3. Verified Facts
- `[VERIFIED FACT]` `CE_PIPELINE_MODE = 'phase4_unified'` là hằng bất biến trong `includes/ce_pipeline.php:17-20, 780-794` — Nguồn: `03_CE_PIPELINE_AUDIT.md §1`, `13_SOURCE_TRACEABILITY.md L12`.
- `[VERIFIED FACT]` `ce_merge_controls_for_target_future_state()` (`includes/ce_pipeline.php:178-215`) gộp `current ∪ planned` khi có ít nhất 1 `planned` control hợp lệ, và `ce_pipeline_target_row_apply_non_degradation()` (`L225-271`) giữ giá trị `current` nếu `planned` yếu hơn (khi policy không cho phép degradation) — Nguồn: `03_CE_PIPELINE_AUDIT.md §3`, `13_SOURCE_TRACEABILITY.md L16`.
- `[VERIFIED FACT]` Khi `planned` rỗng, `compute_ce_pipeline_stages()` (`L303-312`) và `ce_scores_mirror_target_when_planned_empty()` (`includes/ce_risk_scoring.php:167, 1756`) mirror Current sang Target — Nguồn: `03_CE_PIPELINE_AUDIT.md §3`, `13_SOURCE_TRACEABILITY.md L17`.
- `[VERIFIED FACT]` Các trigger DB `rce_treatment_guard_planned_insert`, `rce_treatment_guard_planned_update` và `risk_scoring_treatment_guard_update` đang chặn ghi `planned`/Target sai chiến lược (`accept`/`transfer`) ở cấp MariaDB — Nguồn: `01_DATABASE_AUDIT.md §2`, `03_CE_PIPELINE_AUDIT.md §1`.
- `[VERIFIED FACT]` `planned` **không bao giờ** đi vào `compute_ce_pipeline_current()` — Current Risk luôn độc lập với Planned Measures — Nguồn: `03_CE_PIPELINE_AUDIT.md §3`.

### 4. Business Impact
- **Risk Management & Current/Target Risk:** Thay đổi thuật toán Target sẽ làm thay đổi `target_risk` trên các Risk đang có `current` + `planned`, phá vỡ tính liên tục của `target_risk_scoring_history` (`7.015` dòng) và báo cáo xu hướng/khẩu vị rủi ro.
- **Control Management:** Nếu giữ nguyên `current ∪ planned`, lớp đồng bộ Control Management chỉ cần đẩy `stage = 'current'` vào `rce.status = 'current'` và `stage = 'target'` vào `rce.status = 'planned'` (chỉ khi đã `APPROVED` và hợp lệ với chiến lược xử lý rủi ro).
- **CE Pipeline & DB Triggers:** Giữ nguyên ngữ nghĩa giúp tôn trọng 100% DB triggers (`rce_treatment_guard_planned_*`) và không phải tạo CE Engine thứ hai.
- **Audit & Approval Workflow:** Đảm bảo chỉ kết quả đánh giá đã qua Maker–Checker approval mới được phép đồng bộ sang `risk_control_effectiveness`.

### 5. Available Options

| Tiêu chí | Option A — Preserve Existing Semantics | Option B — Redesign Target Semantics (Chỉ tham chiếu so sánh) | Option C — Transitional Compatibility (Adapter + Shadow Calculation) |
|---|---|---|---|
| **Mô tả** | Giữ nguyên 100% `current ∪ planned`, non-degradation, empty-planned fallback và DB triggers. Control Management chỉ đồng bộ dữ liệu đã phê duyệt vào `rce`. | Thiết kế lại công thức Target CE (vd: tách hoàn toàn khỏi `current` hoặc bỏ non-degradation). Yêu cầu dự án thay đổi CE Pipeline riêng. | Giữ nguyên semantics hiện tại (như Option A), bổ sung lớp adapter idempotent + chạy **Shadow Calculation** so sánh `current_risk`/`target_risk` cũ vs. mới trên toàn bộ `598` Risk trước khi bật live sync. |
| **Ưu điểm** | Rủi ro hồi quy CE thấp nhất; giữ đúng Decision 7 (1 CE Engine); tương thích DB triggers. | Phản ánh chính xác hơn nếu nghiệp vụ thực sự muốn bỏ future-posture merge. | Kết hợp toàn bộ ưu điểm của Option A + có bằng chứng đối soát định lượng (0 sai lệch ngoài dự kiến) trước cutover. |
| **Nhược điểm** | Không thay đổi cách tính hiện tại nếu nghiệp vụ có hiểu nhầm trước đây về `planned`-only. | Rủi ro hồi quy rất cao; phá vỡ `ce_pipeline_hardening_test.php`; cần cập nhật DB triggers, báo cáo và lịch sử. | Tăng nhẹ thời gian chuẩn bị ở Migration 5 do phải chạy và đối chiếu Shadow Mode. |
| **Rủi ro** | Thấp | Rất cao (không phù hợp phạm vi dự án hiện tại) | Thấp nhất |
| **Chi phí / Độ phức tạp** | Thấp | Rất cao | Trung bình |
| **Khả năng Rollback** | Cao (tắt feature flag sync) | Rất thấp | Rất cao (chưa bật live sync cho tới khi đạt ngưỡng nghiệm thu) |
| **Tác động dữ liệu lịch sử** | Không làm thay đổi lịch sử | Phá vỡ khả năng so sánh lịch sử `target_risk_scoring_history` | Bảo toàn 100% lịch sử |

### 6. Technical Recommendation (`TECHNICAL RECOMMENDATION`)
Khuyến nghị phê duyệt **Option A kết hợp Option C** (`Preserve Existing Semantics + Adapter & Shadow Calculation`):
- Giữ nguyên `current ∪ planned`, non-degradation và fallback khi `planned` rỗng.
- Chỉ đồng bộ dữ liệu đã `APPROVED` từ `cm_risk_control_assessments` sang `risk_control_effectiveness`.
- Bắt buộc chạy Shadow Calculation so sánh trên `598` Risk và ký nghiệm thu sai lệch trước khi bật live sync.

### 7. Decision Required (`BUSINESS DECISION REQUIRED`)
1. Cấp có thẩm quyền có xác nhận **giữ nguyên** logic Target CE `current ∪ planned` hiện hành không?
2. Có xác nhận **giữ nguyên** cơ chế non-degradation (Target không yếu hơn Current trừ khi được cấu hình cho phép) không?
3. Có xác nhận quy tắc: Control Management **chỉ được đồng bộ** các bản ghi Assessment/Mapping đã ở trạng thái `APPROVED` vào `risk_control_effectiveness` không?
4. Có bắt buộc thực hiện **Shadow Calculation** và đối soát trước khi go-live không?

### 8. Approval Record
- **Decision:** `[ ] Approve  [ ] Reject  [ ] Defer  [ ] Request Changes`
- **Selected Option:** `____________________________`
- **Conditions:** `____________________________`
- **Approver:** `____________________________`
- **Approver Role:** `____________________________`
- **Approval Date:** `____________________________`
- **Reference / Meeting Minutes:** `____________________________`
- **Comments:** `____________________________`

### 9. Acceptance Criteria
- `CE_PIPELINE_MODE = 'phase4_unified'` và `includes/ce_pipeline.php` không bị thay đổi thuật toán; `tests/ce_pipeline_hardening_test.php` pass `100%`.
- Planned Measures không làm thay đổi `current_risk` trong mọi test case (`CT-01`).
- Báo cáo Shadow Calculation trên `598` Risk xác nhận `0` sai lệch ngoài các thay đổi đã được phê duyệt.

### 10. Implementation Boundary
- **Cho phép:** Chốt hợp đồng tích hợp giữa Control Management mới và `risk_control_effectiveness` / `compute_ce_pipeline()`.
- **KHÔNG cho phép:** Chỉnh sửa thuật toán CE Pipeline, tắt DB treatment triggers, tạo CE Engine thứ hai, hay tự động triển khai.

### 11. Dependencies
- Không phụ thuộc quyết định trước đó. Là điều kiện tiên quyết cho `BLK-03C`, `CC-02` và `Gate D (CE Compatibility)`.
