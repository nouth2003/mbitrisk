# 04 — Decision Dossier: BLK-03 — Critical Measure Gate, Approved Exception, Coverage & Weights

Tài liệu này tách rõ **4 quyết định nghiệp vụ độc lập** (`BLK-03A`, `BLK-03B`, `BLK-03C`, `BLK-03D`) vì mỗi quyết định tác động trực tiếp đến công thức tính OCE và phải được phê duyệt riêng biệt.

---

## DECISION `BLK-03A` — Critical Measure Gate Policy & Thresholds

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
Nếu một Control có nhiều Measure đạt điểm cao nhưng thiếu một Measure trọng yếu (ví dụ: có Password Policy/Lockout tốt nhưng chưa triển khai MFA), trung bình có trọng số thuần túy vẫn có thể cho ra OCE cao (`~0.46–0.65`). Thiết kế kỹ thuật đề xuất cơ chế **Critical Measure Gate** (`Final_OCE = min(Weighted_OCE, Gate)`) với ngưỡng khởi tạo `0.10` (`NOT_IMPLEMENTED`/`FAILED`) và `0.30` (`NOT_ASSESSED`). Các ngưỡng này hiện là `PROPOSED – BUSINESS APPROVAL REQUIRED`, chưa phải chính sách chính thức.

### 3. Verified Facts
- `[VERIFIED FACT]` Thang OCE hiện tại trong `settings.ce_scale_json` và `includes/ce_scale.php:48-54` gồm 5 mức: `0.1 / 0.3 / 0.5 / 0.7 / 0.9` — Nguồn: `03_CE_PIPELINE_AUDIT.md §2`, `08_OCE_FORMULA_SPECIFICATION.md §1`.
- `[PROPOSED DESIGN]` `08_OCE_FORMULA_SPECIFICATION.md §3` đề xuất `Gate_L = min(gate_cap_L)` và `Gate_I = min(gate_cap_I)` độc lập hai chiều, lưu cấu hình động trong `cm_control_measure_map.gate_cap_l/i`, không hardcode — Nguồn: `05_DATABASE_DESIGN.md §2.2`, `08_OCE_FORMULA_SPECIFICATION.md §3`.
- `[PROPOSED DESIGN]` Measure `NOT_IMPLEMENTED`, `FAILED`, `NOT_ASSESSED` vẫn nằm trong mẫu số trung bình trọng số với giá trị `0.0` (không loại khỏi mẫu số để tránh thổi phồng điểm); chỉ `NOT_APPLICABLE` (có giải trình) mới loại khỏi mẫu số — Nguồn: `08_OCE_FORMULA_SPECIFICATION.md §1`.

### 4. Business Impact
- **Control & Risk Management:** Ảnh hưởng trực tiếp đến `Final_OCE_L`/`Final_OCE_I` đầu vào CE Pipeline → tác động đến `current_risk` và báo cáo mức độ tuân thủ kiểm soát.
- **Audit & Governance:** Ngăn chặn tình trạng "đánh bóng điểm kiểm soát" khi thiếu kiểm soát then chốt.

### 5. Available Options (Kèm ví dụ số minh họa)
Giả sử Control `ISO27001-A.8.5` có 4 Measure (`M1` Critical = `NOT_IMPLEMENTED`, `w_L=0.40`; `M2=0.70, w_L=0.25`; `M3=0.90, w_L=0.20`; `M4=0.70, w_L=0.15`) → `Weighted_OCE_L = 0.4600`:

| Option | Mô tả | Kết quả `Final_OCE_L` | Ưu điểm | Nhược điểm / Rủi ro | Rollback / Lịch sử |
|---|---|---:|---|---|---|
| **Option 1 — Hard Gate** | Tự động áp trần cứng (`0.10` cho `NOT_IMPLEMENTED`/`FAILED`, `0.30` cho `NOT_ASSESSED`) theo cấu hình, không cho ngoại lệ. | `0.1000` | Nghiêm ngặt, nhất quán, chống lạm phát OCE tối đa. | Cứng nhắc khi có kiểm soát bù trừ (compensating control) hợp lệ. | Cao (cấu hình versioned; không ghi đè lịch sử). |
| **Option 2 — Soft Gate** | Chỉ hiển thị cảnh báo cho người duyệt, không áp trần `Final_OCE`. | `0.4600` (kèm warning) | Linh hoạt, không gây sốc điểm khi chuyển đổi. | Không thực thi được Decision 5; rủi ro điểm OCE bị đánh giá quá cao. | Cao. |
| **Option 3 — Approval-based Gate** | Chỉ áp trần khi người phê duyệt xác nhận kích hoạt Gate cho kỳ đánh giá. | `0.1000` hoặc `0.4600` (tùy người duyệt) | Linh hoạt theo ngữ cảnh. | Dễ thiếu nhất quán giữa các đơn vị; tăng gánh nặng cho người duyệt. | Cao. |
| **Option 4 — Hard Gate + Approval-based Exception (Khuyến nghị)** | Mặc định áp Hard Gate (cấu hình động từng chiều L/I); chỉ nới/miễn Gate khi có `APPROVED_EXCEPTION` hợp lệ theo `BLK-03B`. | `0.1000` (mặc định) hoặc trần Exception (vd `0.30`) nếu được duyệt | Cân bằng tối ưu giữa kỷ luật kiểm soát và thực tế vận hành; minh bạch audit. | Phụ thuộc quy trình phê duyệt Exception (`BLK-03B`). | Cao (bảo toàn lịch sử theo `formula_version`). |

### 6. Technical Recommendation (`TECHNICAL RECOMMENDATION`)
Khuyến nghị **Option 4 (Hard Gate cấu hình động + Approval-based Exception)**, giữ nguyên quy tắc **không loại `NOT_IMPLEMENTED`/`NOT_ASSESSED` khỏi mẫu số**, và yêu cầu cấp có thẩm quyền chốt chính thức giá trị trần khởi tạo (`0.10` / `0.30` hoặc mức khác).

### 7. Decision Required (`BUSINESS DECISION REQUIRED`)
1. Phê duyệt mô hình Gate nào (Option 1 / 2 / 3 / 4)?
2. Phê duyệt ngưỡng trần cụ thể cho từng trạng thái (`NOT_IMPLEMENTED`, `FAILED`, `NOT_ASSESSED`) theo từng chiều `L` và `I`?
3. Khi một Control có nhiều Critical Measures không đạt, xác nhận quy tắc lấy `min(gate_cap)` (nghiêm ngặt nhất)?

### 8. Approval Record
- **Decision:** `[ ] Approve  [ ] Reject  [ ] Defer  [ ] Request Changes`
- **Selected Option:** `____________________________`
- **Approved Caps (L / I):** `____________________________`
- **Approver / Role / Date:** `____________________________`
- **Reference / Comments:** `____________________________`

### 9. Acceptance Criteria
- Các test case `GATE-01`..`GATE-05` trong `10_TEST_PLAN.md` pass `100%` với ngưỡng đã phê duyệt; `gate_triggered_measure_ids_json` ghi vết đầy đủ.

### 10. Implementation Boundary
- **Cho phép:** Cấu hình chính sách Gate vào đặc tả tính toán. **KHÔNG cho phép:** Hardcode ngưỡng chưa duyệt hoặc thay đổi CE Pipeline.

### 11. Dependencies
- Phụ thuộc `BLK-03B` nếu chọn Option 4.

---

## DECISION `BLK-03B` — Approved Exception Policy

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
Hệ thống hiện đã có bảng `document_exceptions` (`0` dòng) và quyền `create_exception` / `approve_exception`. Cần chốt chính sách nghiệp vụ cho trạng thái `APPROVED_EXCEPTION` của Measure: điều kiện chấp thuận, bằng chứng kiểm soát bù trừ, thời hạn hiệu lực, thẩm quyền phê duyệt và hành vi khi ngoại lệ hết hạn.

### 3. Verified Facts
- `[VERIFIED FACT]` Bảng `document_exceptions` và `document_exceptions_status` (`2` dòng) cùng quyền `create_exception`, `approve_exception` đã tồn tại trong `mbriskdata` — Nguồn: `01_DATABASE_AUDIT.md §2`, `11_RBAC_AUDIT_AND_DESIGN.md §1`.
- `[PROPOSED DESIGN]` `cm_implementation_measures.exception_id` có thể liên kết tới `document_exceptions.id`; `08_OCE_FORMULA_SPECIFICATION.md §1` để mở việc miễn Gate hoặc áp trần riêng (`0.30`/`0.50`) tùy phê duyệt — Nguồn: `05_DATABASE_DESIGN.md §2.4`, `12_OPEN_ISSUES_AND_DECISIONS.md PROP-02`.

### 4. Business Impact
- Tránh lạm dụng ngoại lệ để lách Critical Measure Gate; bảo đảm truy vết kiểm toán khi có rủi ro phát sinh trong thời gian miễn trừ.

### 5. Available Options
- **Option A (Khuyến nghị) — Strict Time-Bound Exception với Compensating Control:** Bắt buộc có bằng chứng kiểm soát bù trừ, thời hạn tối đa (vd: 90/180 ngày), người duyệt cấp `RISK_MANAGER` hoặc `CENTER_DIRECTOR`/`CISO` (SoD ≠ người đề xuất), áp trần Exception (vd: `0.30` hoặc `0.50` theo cấp độ rủi ro), và **tự động quay lại trạng thái `NOT_IMPLEMENTED`/`FAILED` khi hết hạn**.
- **Option B — Full Gate Waiver có thời hạn:** Miễn hoàn toàn Gate (dùng điểm Weighted OCE bình thường) trong thời hạn ngoại lệ, không áp trần phụ. (Rủi ro: có thể che khuất thiếu hụt nghiêm trọng).

### 6. Technical Recommendation (`TECHNICAL RECOMMENDATION`)
Khuyến nghị **Option A** (bắt buộc bằng chứng bù trừ + thời hạn + SoD + auto-expiry + áp trần Exception cấu hình được).

### 7. Decision Required (`BUSINESS DECISION REQUIRED`)
1. Chọn Option A hay Option B cho `APPROVED_EXCEPTION`?
2. Quy định thời hạn tối đa của một Exception, bằng chứng bắt buộc, thẩm quyền phê duyệt và mức trần OCE áp dụng trong thời gian ngoại lệ?
3. Khi Exception hết hạn, xác nhận hệ thống tự động hạ trạng thái về `NOT_IMPLEMENTED`/`FAILED` và kích hoạt cảnh báo đánh giá lại?

### 8. Approval Record
- **Decision:** `[ ] Approve  [ ] Reject  [ ] Defer  [ ] Request Changes`
- **Selected Option & Policy Parameters:** `____________________________`
- **Approver / Role / Date:** `____________________________`
- **Reference / Comments:** `____________________________`

### 9. Acceptance Criteria
- Test case `GATE-04` (UAT) xác nhận Exception hợp lệ được ghi nhận `exception_id`, audit trail đầy đủ, và hết hạn sẽ tự động khôi phục Gate.

### 10. Implementation Boundary
- **Cho phép:** Hoàn thiện luồng phê duyệt Exception trong thiết kế Control Management. **KHÔNG cho phép:** Tự động cấp miễn trừ hoặc bỏ qua SoD.

### 11. Dependencies
- Độc lập; là đầu vào cho `BLK-03A`.

---

## DECISION `BLK-03C` — Risk-Level Coverage Model

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
Một Control Implementation (vd: WAF triển khai tại cụm Web Portal) có thể bảo vệ nhiều Risk khác nhau với mức độ che phủ phạm vi khác nhau (`100%` cho Risk A, chỉ `50%` cho Risk B). Cần quyết định liệu `Coverage` có nhân trực tiếp vào OCE đầu vào CE Pipeline (`OCE_Risk = Final_OCE_Impl × Coverage`) hay chỉ đóng vai trò chỉ số giám sát độc lập.

### 3. Verified Facts
- `[VERIFIED FACT]` CE Pipeline hiện hành (`includes/ce_aggregation_safeguards.php:26, 29`) đã áp dụng điều chỉnh tương quan `ρ = 0.7` và giảm chấn theo hạng `α = 0.5` khi tổng hợp nhiều Control trên một Risk — Nguồn: `03_CE_PIPELINE_AUDIT.md §2`.
- `[PROPOSED DESIGN]` `cm_risk_control_mappings` tách biệt `applicability` (`applicable`/`not_applicable`) với `coverage_l`/`coverage_i` (`DECIMAL(5,4)`), yêu cầu `justification` và phê duyệt — Nguồn: `05_DATABASE_DESIGN.md §2.7`, `08_OCE_FORMULA_SPECIFICATION.md §4`.

### 4. Business Impact
- Nếu `Final_OCE_Impl_L = 0.70` và `Coverage_L = 0.50`:
  - **Option A** đưa `OCE_Risk_L = 0.3500` vào `rce` (sau bucket `ce_scale` snap lên `0.50` hoặc giữ theo quy tắc pipeline) → phản ánh trực tiếp phạm vi che phủ vào `current_risk`.
  - **Option B** đưa nguyên `0.7000` vào `rce` và hiển thị `Coverage = 50%` như KPI riêng → không làm giảm `current_risk` khi che phủ một phần.

### 5. Available Options
- **Option A — Coverage là hệ số nhân trực tiếp (`OCE_Risk = Final_OCE_Impl × Coverage`):**
  - *Ưu:* Phản ánh đúng thực tế Risk chỉ được bảo vệ một phần; tách biệt rõ `Applicability` (`not_applicable` không sync, cấm dùng `coverage = 0`).
  - *Nhược/Rủi ro:* Cần bằng chứng Coverage rõ ràng để tránh đánh giá chủ quan; cần lưu ý tương tác với ceiling bucket `0.1/0.3/0.5/0.7/0.9` trong `ce_scale.php` (vd: `0.35` snap lên `0.50`).
- **Option B — Coverage là chỉ số độc lập (KPI), không nhân vào OCE:**
  - *Ưu:* Đơn giản, tránh sai số do ước lượng Coverage chủ quan và tránh hiệu ứng làm tròn bucket.
  - *Nhược/Rủi ro:* Một Control chỉ che phủ 30% phạm vi Risk vẫn được hưởng 100% hiệu quả OCE khi tính `current_risk`.
- **Option C — Coverage theo bậc chuẩn hóa (Discrete Tiers: `1.0` Full / `0.7` Substantial / `0.4` Partial) nhân vào OCE:**
  - *Ưu:* Giảm tính chủ quan so với nhập tự do 0–100%, dễ kiểm toán.
  - *Nhược/Rủi ro:* Vẫn cần phê duyệt định nghĩa từng bậc và kiểm tra tương tác với ceiling bucket.

### 6. Technical Recommendation (`TECHNICAL RECOMMENDATION`)
Khuyến nghị **Option A** (hoặc **Option C** nếu nghiệp vụ muốn chuẩn hóa bậc Coverage) kèm 3 điều kiện cứng: (1) `applicability = not_applicable` không sync; (2) bắt buộc giải trình/bằng chứng & Maker–Checker approval cho mọi `Coverage < 1.0`; (3) không áp thêm hệ số phạt chồng lấn thứ hai ngoài `ρ = 0.7` và `α = 0.5` của CE Pipeline.

### 7. Decision Required (`BUSINESS DECISION REQUIRED`)
1. Phê duyệt mô hình Coverage nào (Option A / Option B / Option C)?
2. Nếu chọn Option A hoặc C, có bắt buộc bằng chứng/giải trình và phê duyệt cho mọi giá trị `Coverage < 1.0` không?

### 8. Approval Record
- **Decision:** `[ ] Approve  [ ] Reject  [ ] Defer  [ ] Request Changes`
- **Selected Option:** `____________________________`
- **Conditions:** `____________________________`
- **Approver / Role / Date:** `____________________________`
- **Reference / Comments:** `____________________________`

### 9. Acceptance Criteria
- Test cases `REUSE-02`, `RCM-01`, `RCM-03` trong `10_TEST_PLAN.md` pass `100%`.

### 10. Implementation Boundary
- **Cho phép:** Áp dụng công thức `applied_oce` trong `cm_risk_control_assessments`. **KHÔNG cho phép:** Sửa công thức `compute_ce_pipeline()`.

### 11. Dependencies
- Phụ thuộc `BLK-02` và `BLK-03A`.

---

## DECISION `BLK-03D` — Weight_L & Weight_I Governance

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
Một Measure có thể tham gia nhiều Control với tầm quan trọng khác nhau cho Likelihood và Impact. Cần phê duyệt quy tắc lưu trữ, chuẩn hóa, phiên bản hóa (versioning) và thẩm quyền thay đổi `weight_l` / `weight_i`.

### 3. Verified Facts
- `[PROPOSED DESIGN]` `cm_control_measure_map` lưu `weight_l` (`DECIMAL(6,4) >= 0`), `weight_i` (`DECIMAL(6,4) >= 0`), `effective_from`, `effective_to`, `version` trên quan hệ M:N Control–Measure — Nguồn: `05_DATABASE_DESIGN.md §2.2`, `08_OCE_FORMULA_SPECIFICATION.md §2`.
- `[PROPOSED DESIGN]` Công thức chuẩn hóa tự động `SUM(w × OCE) / SUM(w)` hỗ trợ `weight = 0` trên một chiều (ví dụ Measure phòng ngừa thuần túy có `w_L > 0, w_I = 0`); nếu `SUM(w) = 0` trả về `0.0000` + cờ `INCOMPLETE_ASSESSMENT` — Nguồn: `08_OCE_FORMULA_SPECIFICATION.md §2`.

### 4. Business Impact
- Thay đổi trọng số không có versioning/effective date sẽ làm thay đổi hồi tố các kỳ đánh giá cũ, vi phạm tính bất biến kiểm toán.

### 5. Available Options
- **Option A (Khuyến nghị) — Trọng số riêng L/I trên quan hệ M:N, chuẩn hóa tự động theo `SUM(w)`, áp dụng theo `version` + `effective_from`:**
  - *Ví dụ:* Measure M1 (`w_L=3, w_I=1`, `OCE_L=0.7, OCE_I=0.5`) và M2 (`w_L=1, w_I=3`, `OCE_L=0.3, OCE_I=0.9`) → `Weighted_OCE_L = (3×0.7 + 1×0.3)/4 = 0.6000`; `Weighted_OCE_I = (1×0.5 + 3×0.9)/4 = 0.8000`.
  - *Ưu:* Không bị lỗi khi một Measure được đánh dấu `NOT_APPLICABLE` (mẫu số tự điều chỉnh); thay đổi trọng số chỉ áp dụng cho kỳ mới, bảo toàn 100% kỳ cũ.
  - *Nhược:* Cần UI giải thích tỷ trọng chuẩn hóa (`w / SUM(w)`).
- **Option B — Bắt buộc tổng trọng số `SUM(w) = 1.0000` cứng:**
  - *Ưu:* Trực quan ngay khi nhập liệu.
  - *Nhược:* Dễ gây xung đột khi thêm/bớt Measure hoặc khi có Measure `NOT_APPLICABLE`.

### 6. Technical Recommendation (`TECHNICAL RECOMMENDATION`)
Khuyến nghị **Option A**: Trọng số riêng `weight_l`/`weight_i` trên `cm_control_measure_map`, tự chuẩn hóa theo `SUM(w)`, thay đổi chỉ có hiệu lực theo `version` / `effective_from` mới, yêu cầu quyền `cm.catalog.manage` + Maker–Checker `cm.catalog.approve` + ghi audit trail đầy đủ.

### 7. Decision Required (`BUSINESS DECISION REQUIRED`)
1. Phê duyệt Option A (tự chuẩn hóa theo `SUM(w)`) hay Option B (ép tổng = `1.0`)?
2. Xác nhận thay đổi trọng số **chỉ có hiệu lực từ kỳ đánh giá mới** (theo `version` / `effective_from`), không tự động tính lại các kỳ lịch sử đã phê duyệt?
3. Xác nhận yêu cầu Maker–Checker approval (`cm.catalog.approve`) cho mọi thay đổi trọng số và tính bắt buộc (`is_mandatory` / `criticality`)?

### 8. Approval Record
- **Decision:** `[ ] Approve  [ ] Reject  [ ] Defer  [ ] Request Changes`
- **Selected Option:** `____________________________`
- **Conditions:** `____________________________`
- **Approver / Role / Date:** `____________________________`
- **Reference / Comments:** `____________________________`

### 9. Acceptance Criteria
- Test cases `OCE-01`..`OCE-04`, `REUSE-01`, `CT-03` trong `10_TEST_PLAN.md` pass `100%`.

### 10. Implementation Boundary
- **Cho phép:** Triển khai schema & logic tính trọng số cho `cm_control_measure_map` và `cm_control_assessments`. **KHÔNG cho phép:** Tính lại hồi tố các kỳ lịch sử đã chốt.

### 11. Dependencies
- Không phụ thuộc quyết định trước đó; liên kết quyền với `CC-05`.
