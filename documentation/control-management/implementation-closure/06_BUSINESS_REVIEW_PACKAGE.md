# 06 — BUSINESS REVIEW PACKAGE (14 DECISIONS — PHASE 2)

**Ngày lập:** 2026-12-17  
**Mục đích:** Gói hồ sơ trình duyệt đầy đủ cho Ban Lãnh đạo / Risk Committee / CISO / Data Owner / Enterprise Architect / Internal Audit để thực hiện ký phê duyệt tại `business-approval/08_APPROVAL_WORKSHEET.md`.  
**Trạng thái hiện tại:** **`0 / 14 APPROVED — 14 / 14 PENDING APPROVAL`**. Tuyệt đối không tự chọn phương án hay tham số thay người có thẩm quyền.

---

## 1. Phân tích sâu 4 nhóm tham số trọng yếu (Không tự ấn định giá trị)

### 1.1 `BLK-03A` — Critical Measure Gate Caps *(Giá trị `0.10` / `0.30` chỉ là đề xuất tham khảo)*
- **Vấn đề nghiệp vụ:** Nếu một Control có 4 Measures nhưng Measure trọng yếu nhất (ví dụ MFA cho tài khoản đặc quyền) chưa triển khai (`NOT_IMPLEMENTED`), trung bình trọng số vẫn có thể đạt `0.4600` (gây ảo giác kiểm soát đạt yêu cầu).
- **Tác động từng phương án:**
  - *Option 1 (Hard Gate không ngoại lệ):* Chặt nhất, không cho ngoại lệ — có thể gây cứng nhắc khi đã có compensating control hợp lệ.
  - *Option 2 (Soft Gate — chỉ cảnh báo):* Không chặn lạm phát điểm (`0.4600` vẫn đi vào `current_risk`) — rủi ro tuân thủ cao.
  - *Option 3 (Approver tự bật/tắt):* Thiếu nhất quán giữa các đơn vị/trung tâm.
  - *Option 4 (Khuyến nghị kỹ thuật — Hard Gate động theo trục L/I + Exception có duyệt qua `cm_gate_policy_rules`):* Cân bằng kỷ luật kiểm soát và linh hoạt có kiểm soát.
- **Tác động lựa chọn ngưỡng cap (Business Owner tự quyết định):**
  - Ngưỡng `0.10` cho `NOT_IMPLEMENTED`/`FAILED` kéo điểm Control về bucket thấp nhất (`0.1` trong `ce_scale.php`), phản ánh đúng việc mất kiểm soát trọng yếu.
  - Ngưỡng `0.30` cho `NOT_ASSESSED` khuyến khích kiểm chứng định kỳ mà không phạt nặng bằng `FAILED`.
  - Business Owner có thể chọn ngưỡng khác (ví dụ `0.10`/`0.20` hoặc `0.10`/`0.30`) — hệ thống lưu động trong `cm_gate_policy_rules`, không hardcode.

### 1.2 `BLK-03B` — Approved Exception *(TTL `90`/`180` ngày và Cap `0.30`/`0.50` chỉ là tham khảo)*
- **Vấn đề nghiệp vụ:** Khi Measure trọng yếu tạm thời chưa thể triển khai nhưng có biện pháp bù đắp (compensating control), cần cơ chế ngoại lệ có kiểm soát.
- **So sánh phương án:**
  - *Option A (Khuyến nghị kỹ thuật — Có thời hạn + Compensating Control + SoD + Cap thứ cấp + Auto-revert khi hết hạn):* Ngăn lạm dụng ngoại lệ vô thời hạn; tự động hoàn nguyên khi quá hạn kèm ghi `cm_audit_log`.
  - *Option B (Miễn Gate hoàn toàn trong hạn):* Có nguy cơ che giấu lỗ hổng trọng yếu nếu compensating control không tương đương.
- **Thông số Business Owner cần chốt:** (1) TTL tối đa (tham khảo: `90` ngày cho High/Critical Risk, `180` ngày cho Medium/Low); (2) Cap ngoại lệ (tham khảo: `0.30` hoặc `0.50`); (3) Cấp phê duyệt chính thức (`RISK_MANAGER` / `CENTER_DIRECTOR` / `CISO`, bắt buộc SoD ≠ requester).

### 1.3 `BLK-03C` — Coverage Model & Phân tích nguy cơ Double Penalty với `ρ = 0.7`, `α = 0.5`
- **Vấn đề nghiệp vụ:** Cùng một Control Implementation (ví dụ PAM đạt `Final_OCE = 0.70`) nhưng chỉ phủ `50%` phạm vi hệ thống của Risk A — hiệu quả áp dụng lên Risk A phải khác với Risk B (phủ `100%`).
- **So sánh đầy đủ 3 phương án:**
  - *Option A (`Applied_OCE = Final_OCE × Coverage`, `Coverage ∈ (0, 1]`):* Phản ánh chính xác tỷ lệ bao phủ, nhưng (i) cần kiểm soát tính chủ quan bằng `justification` + Maker–Checker, và (ii) tương tác với ceiling bucket `ce_scale.php` (vd `0.70 × 0.50 = 0.35` sẽ làm tròn lên bucket `0.50`).
  - *Option B (KPI độc lập, không nhân vào OCE):* Tránh chủ quan và làm tròn bucket, nhưng một Control chỉ phủ `30%` phạm vi vẫn được tính `100%` điểm OCE vào `current_risk` (thổi phồng hiệu quả).
  - *Option C (Bậc chuẩn rời rạc `1.0` Full / `0.7` Substantial / `0.4` Partial nhân vào OCE):* Giảm tính chủ quan so với tự nhập `0–100%`, vẫn giữ được giảm trừ theo phạm vi.
- **Phân tích nguy cơ Double Penalty với `ρ = 0.7`, `α = 0.5` (`includes/ce_aggregation_safeguards.php`):**
  - `ρ = 0.7` (hệ số tương quan) và `α = 0.5` (rank dampening) trong CE Pipeline hiện hữu được thiết kế để chống cộng dồn quá mức **giữa nhiều Control khác nhau** trên cùng 1 Risk — **KHÔNG** đo lường mức độ bao phủ phạm vi của từng Control riêng lẻ.
  - Tuy nhiên, nếu vừa giảm trừ theo `Coverage` ở tầng CM **vừa** áp thêm một hệ số phạt overlap thứ hai ở tầng CM, thì khi đi qua `ρ = 0.7` và `α = 0.5` sẽ xảy ra **double penalty** làm giảm quá mức điểm CE. Do đó thiết kế **cấm tuyệt đối** thêm overlap penalty ở tầng CM; `Coverage` chỉ phản ánh phạm vi áp dụng của riêng cặp Risk–Control đó.

### 1.4 `CC-05` — Audit Retention Policy *(Không mặc định 5 năm)*
- **Các yếu tố Business Owner & Pháp chế/Kiểm toán cần cân nhắc trước khi chốt:**
  1. **Yêu cầu pháp lý & Ngân hàng:** Quy định lưu trữ chứng từ/nhật ký kiểm toán an toàn thông tin trong lĩnh vực ngân hàng (thường dao động từ 3 năm, 5 năm đến 10 năm tùy phân loại hồ sơ và quy định NHNN/nội bộ MB).
  2. **Yêu cầu Kiểm toán nội bộ:** Khả năng truy vết đầy đủ chuỗi thay đổi Catalog, Trọng số, Assessment, Exception và CE Sync qua nhiều chu kỳ đánh giá rủi ro.
  3. **Dung lượng lưu trữ & Khả năng triển khai:** Hiện host đang ở `97%` dung lượng đĩa (`10 GiB` trống) và `audit_log` đã có `315,800` dòng (`mbriskdata = 295.13 MB`). Cần xác định rõ thời hạn lưu nóng (online trên `cm_audit_log`) và thời hạn lưu lạnh (archived/off-host) thay vì giữ vô hạn trên cùng 1 volume nhỏ.
- **Khuyến nghị trình duyệt:** Chốt rõ 2 mốc: **(a) Thời hạn lưu nóng online** trên `cm_audit_log` và **(b) Thời hạn lưu trữ tổng (bao gồm archive lạnh)** theo chính sách lưu trữ hồ sơ ngân hàng.

---

## 2. Tóm tắt toàn bộ 14 Quyết định trình Business Review

| ID | Vấn đề | Hiện trạng hệ thống | Tác động Dữ liệu & Bảo mật | Phương án & Khuyến nghị kỹ thuật (Ưu/Nhược) | Rủi ro nếu không quyết định | Thẩm quyền ký | Trạng thái |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :---: |
| **`BLK-01`** | `1,316` `rce` orphan | Không FK; 5 hàm runtime đọc không join `risks` (`DISC-08`) | Mất truy vết ngược nếu xóa; sai đếm nếu không vá join | A (Preserve M0–M5 — **KN**: an toàn, nhưng cần vá 5 hàm) / B (Flag) / C (Archive) | Chặn Gate B & M4–M5 | Data Owner | `PENDING` |
| **`BLK-02`** | Target CE `current ∪ planned` | `ce_merge_controls_for_target_future_state()` + 3 triggers | Bảo toàn `7,015` dòng `target_risk_scoring_history` | A+C (Bảo toàn + Adapter + Shadow 598 Risks — **KN**) / B (Viết lại — rủi ro rất cao) | Chặn CE Adapter & Gate D | Risk Committee | `PENDING` |
| **`BLK-03A`** | Critical Gate & Caps | Chưa có Gate | Chặn đánh bóng điểm; log `gate_triggered_*` | 1 / 2 / 3 / 4 (Hard Gate động + Exception — **KN**; chốt cap) | Không thể cài OCE Engine (M4) | Risk Committee / CISO | `PENDING` |
| **`BLK-03B`** | Approved Exception | `document_exceptions` = `0` dòng | Bắt buộc SoD, TTL, compensating control | A (Có hạn + Cap + Auto-revert — **KN**) / B (Miễn hoàn toàn) | Lạm dụng ngoại lệ hoặc tắc `BLK-03A` | Risk Mgr / CISO | `PENDING` |
| **`BLK-03C`** | Coverage Model | Chưa có Coverage | Lưu `coverage_l/i` & `justification` | A (`× Coverage` — **KN**) / B (KPI) / C (Tiers `1.0/0.7/0.4`) | Không tính được `applied_oce` (M3–M4) | Risk Committee | `PENDING` |
| **`BLK-03D`** | `Weight_L` / `Weight_I` | Chưa có Measure weights | Versioned + Maker–Checker; không sửa kỳ cũ | A (2 trục chuẩn hóa `SUM(w)` — **KN**) / B (Cứng `SUM=1`) | Gãy công thức khi có `NOT_APPLICABLE` | Risk Manager | `PENDING` |
| **`BLK-04A`** | `200` `risk_controls` orphan | 2 deletion guards chặn xóa giả (`DISC-08`) | `0` báo cáo/AI dùng; giữ lịch sử tới M6 | A (Preserve tới M6 + vá 2 guards — **KN**) / B (Archive) / C (Không khả thi) | Chặn xóa giả ISO controls | Data Owner | `PENDING` |
| **`BLK-04B`** | `37` cặp `en` translations orphan (`74` dòng) | Không FK trên `translations` | `37` cặp active nguyên vẹn | A (Preserve, hoãn FK ở M1 — **KN**) / B (Archive) / C (Khôi phục) | Chặn thêm FK M1 | Catalog Owner | `PENDING` |
| **`BLK-04C`** | `2` `project_risks` dangling (Project `937`) | Project 937 có `0` live risks | CM đọc qua `INNER JOIN risks` | A (Preserve trong CM, tách luồng Project Owner — **KN**) / B (Gỡ riêng) | Lệch phạm vi `APPLICATION` trên P937 | Project Owner + SysAdmin | `PENDING` |
| **`CC-01`** | `framework_controls` bridge | `1,801/1,802` live `is_implicit=1` | Giữ nguyên `framework_controls` & view cũ | A (1:1 `framework_control_id` bridge — **KN**) / B (Đổi `rce.control_id` — gãy CE) | Không sync được vào `rce` | Architect + Risk Mgr | `PENDING` |
| **`CC-02`** | `12` live `rce` `draft` (`7` Risks) | 100% live `rce` là `draft` | Không tự approve; tránh nhảy điểm cutover | A (Grandfathering trong Shadow Mode — **KN**) / B (Ép đánh giá lại) | Nhảy điểm bất ngờ 7 Risks lúc cutover | Risk Manager | `PENDING` |
| **`CC-03`** | Catalog Ownership & Versioning | `ce_control_library` chưa có version/duyệt | Maker–Checker `approved_by <> created_by` | A (`RISK_MANAGER` tạo, `CENTER_DIRECTOR`/`GLOBAL_ADMIN` duyệt — **KN**) / B (Admin tự sửa) | Thiếu quản trị danh mục tập trung | CISO / Governance | `PENDING` |
| **`CC-04`** | Scope Taxonomy & Option C Team | `assets=5`, `projects=1`; Option C đã chạy ở MVP | Validate `scope_id`; `cm_implementation_teams` | A (Đủ 5 cấp, ưu tiên ORG/CENTER/TEAM + Option C — **KN**) / B (Chỉ 2 cấp) | Nghẽn mở rộng System/Application | Architect + Risk Mgr | `PENDING` |
| **`CC-05`** | RBAC `cm.*`, SoD & Immutable Audit | `0` quyền `cm.*`; Role #12 chưa verify live | `0` dùng `permission_to_user`; triggers chặn sửa/xóa log | A (10 quyền `cm.*` + SoD + `cm_audit_log` + chốt retention — **KN**) / B (Dùng quyền cũ) | Vi phạm SoD & kiểm toán ngân hàng | CISO / Internal Audit | `PENDING` |

*(Trường ghi nhận quyết định thực tế cho tất cả 14 mục nằm nguyên trạng tại `code-mbrisk/documentation/control-management/business-approval/08_APPROVAL_WORKSHEET.md` — không điền sẵn chữ ký giả định.)*
