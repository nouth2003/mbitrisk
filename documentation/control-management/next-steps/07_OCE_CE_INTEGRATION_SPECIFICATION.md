# 07 — OCE & CE PIPELINE INTEGRATION SPECIFICATION

**Ngày lập:** 2026-12-17  
**Cơ sở đối chiếu:** `technical-design/08_OCE_FORMULA_SPECIFICATION.md`, `technical-design/03_CE_PIPELINE_AUDIT.md`, `business-approval/03_BLK_02_TARGET_CE_SEMANTICS.md`, `business-approval/04_BLK_03_CRITICAL_GATE_COVERAGE_WEIGHTS.md`, `code-mbrisk/includes/ce_pipeline.php`, `code-mbrisk/includes/ce_aggregation_safeguards.php`, `code-mbrisk/includes/ce_compute_ce.php`.  
**Cảnh báo tuân thủ:** Mọi tham số chính sách đang ở trạng thái **`PROPOSED — BUSINESS APPROVAL REQUIRED`** (`BLK-02`, `BLK-03A`, `BLK-03B`, `BLK-03C`, `BLK-03D`) **tuyệt đối không được hardcode** và phải giữ nguyên trạng thái `PENDING` cho tới khi có Approval Record hợp lệ tại Gate A.

---

## 1. Chuỗi luồng tính toán đầu-cuối (End-to-End Calculation Pipeline)

```text
[1] Measure Assessment (cm_measure_assessments: oce_l, oce_i, assessment_state)
        │  (Chỉ dùng bản ghi đã kiểm chứng & duyệt; DE chỉ mang tính thông tin)
        ▼
[2] Control-Level OCE (cm_control_assessments)
        │  Weighted Average (weight_l, weight_i) + Critical Measure Gate (cm_gate_policy_rules)
        │  => final_oce_l, final_oce_i (4 chữ số thập phân DECIMAL(5,4))
        ▼
[3] Risk–Control Applied OCE (cm_risk_control_assessments)
        │  Áp dụng Coverage theo từng cặp (risk_id, implementation_id, stage) [PENDING BLK-03C]
        │  => applied_oce_l, applied_oce_i (chỉ khi applicability = 'applicable' & approved)
        ▼
[4] Approved CE Adapter (Idempotent Sync via sync_hash + framework_control_id bridge [PENDING CC-01])
        │  stage='current' -> rce.status='current' (chỉ Measure implemented/validated)
        │  stage='target'  -> rce.status='planned' (tôn trọng DB treatment triggers)
        ▼
[5] Existing CE Pipeline (compute_ce_pipeline() — CE_PIPELINE_MODE = 'phase4_unified')
        │  uses_de=false | buckets {0.1,0.3,0.5,0.7,0.9} | clamp [0.01,0.90]
        │  rho=0.7 | alpha=0.5 | CE_TOTAL_CAP=0.95 | current ∪ planned + non-degradation [PENDING BLK-02]
        ▼
[6] Existing Risk Scoring & History (risk_scoring, current/target_risk_scoring_history)
```

---

## 2. Đặc tả chi tiết từng tầng tính toán

### 2.1 Tầng 1 — Đầu vào Measure Assessment (`cm_measure_assessments`)
- **Hai chiều độc lập:** `OCE_L` (giảm khả năng xảy ra — Likelihood) và `OCE_I` (giảm mức độ tác động — Impact).
- **Thang điểm:** Đồng nhất với `settings.ce_scale_json` & `includes/ce_scale.php`: `{0.1, 0.3, 0.5, 0.7, 0.9}` cho `VALIDATED`; bắt buộc `0.0` cho `NOT_IMPLEMENTED`, `FAILED`, `NOT_ASSESSED`.
- **Quy tắc DE:** `de_percent` chỉ lưu để tham khảo, **tuyệt đối không** tham gia phép tính OCE hay CE (`includes/ce_compute_ce.php:39-47` khóa `uses_de = false`).
- **Quy tắc xử lý trạng thái `assessment_state`:**

| `assessment_state` | Tham gia mẫu số `Σw`? | Giá trị `OCE_L/I` đưa vào | Kích hoạt Critical Gate? | Trạng thái phê duyệt |
| :--- | :---: | :---: | :--- | :--- |
| `VALIDATED` | **Có** | Điểm đã duyệt (`0.1..0.9`) | Không | Đã thống nhất |
| `NOT_IMPLEMENTED` | **Có** (không bỏ khỏi mẫu số) | `0.0000` | Có — đề xuất cap `0.10` | **`PENDING BLK-03A`** |
| `FAILED` | **Có** | `0.0000` | Có — đề xuất cap `0.10` | **`PENDING BLK-03A`** |
| `NOT_ASSESSED` | **Có** (bảo thủ) | `0.0000` | Có — đề xuất cap `0.30` | **`PENDING BLK-03A`** |
| `NOT_APPLICABLE` | **Không** (loại khỏi tử & mẫu số; bắt buộc lý do) | N/A | Không | Đã thống nhất |
| `APPROVED_EXCEPTION` | Theo chính sách duyệt | Theo chính sách duyệt | Miễn hoặc nới cap (`0.30`/`0.50`) có thời hạn | **`PENDING BLK-03B`** |

- **Kiểm tra hợp lệ đầu vào (Validation):**
  - Mọi Measure có `OCE_L > 0.70` hoặc `OCE_I > 0.70` **bắt buộc** có tối thiểu 1 bản ghi `cm_evidence_attachments` hợp lệ (`is_archived = 0`), nếu không chặn `Submit`/`Approve`.
  - Mọi `APPROVED_EXCEPTION` phải liên kết `exception_id` còn hiệu lực (`exception_expires_at >= CURRENT_DATE`) và có bằng chứng biện pháp bù đắp (compensating control); khi quá hạn phải tự động hết hạn và hoàn nguyên trạng thái.

### 2.2 Tầng 2 — Control-Level OCE (`cm_control_assessments`)
- **Công thức Trung bình Trọng số (`[PENDING BLK-03D]` — Khuyến nghị Option A):**
  $$\text{Weighted\_OCE}_L = \frac{\sum_{m \in M_{\text{app}}} w_{L,m} \cdot \text{OCE}_{L,m}}{\sum_{m \in M_{\text{app}}} w_{L,m}}, \qquad \text{Weighted\_OCE}_I = \frac{\sum_{m \in M_{\text{app}}} w_{I,m} \cdot \text{OCE}_{I,m}}{\sum_{m \in M_{\text{app}}} w_{I,m}}$$
  - Trọng số $w_{L,m}, w_{I,m} \ge 0$ (`DECIMAL(6,4)`), tự động chuẩn hóa theo tổng mẫu số $\sum w$ (hỗ trợ Measure thuần phòng ngừa $w_L > 0, w_I = 0$ mà không gãy khi thêm/bớt Measure hoặc đánh dấu `NOT_APPLICABLE`).
  - **Trường hợp biên:** Nếu $\sum w = 0$ hoặc $M_{\text{app}} = \emptyset$ → trả về `0.0000`, gắn cờ `incomplete_flag = 1` (`INCOMPLETE_ASSESSMENT`) và **chặn phê duyệt**.
- **Critical Measure Gate (`[PENDING BLK-03A / BLK-03B]` — Khuyến nghị Option 4):**
  - Với tập các Measure trọng yếu vi phạm $C_{\text{crit}}$:
    $$\text{Gate}_L = \min_{c \in C_{\text{crit}}} \text{cap}_L(c), \qquad \text{Gate}_I = \min_{c \in C_{\text{crit}}} \text{cap}_I(c)$$
  - Ngưỡng `cap_L(c)` / `cap_I(c)` được tra cứu động từ bảng `cm_gate_policy_rules` (có thể override theo `cm_control_measure_map.gate_cap_override_l/i` khi được duyệt), **không hardcode trong mã nguồn**.
  - Kết quả cuối cùng ở mức Control:
    $$\text{Final\_OCE}_L = \min(\text{Weighted\_OCE}_L,\ \text{Gate}_L), \qquad \text{Final\_OCE}_I = \min(\text{Weighted\_OCE}_I,\ \text{Gate}_I)$$
  - Ghi nhận toàn bộ ID các Measure kích hoạt Gate vào `gate_triggered_measure_ids_json` và đóng băng bảng trọng số vào `weights_snapshot_json`.

### 2.3 Tầng 3 — Risk–Control Applied OCE (`cm_risk_control_assessments`)
- **Điều kiện đầu vào:**
  - `cm_control_assessments.workflow_status = 'approved'` và chưa hết hạn (`valid_until IS NULL OR valid_until >= CURRENT_DATE`) — nếu hết hạn hoặc chưa duyệt, **chặn đồng bộ** (`RCM-02`).
  - `cm_risk_control_mappings.applicability = 'applicable'` (nếu `not_applicable` thì loại hoàn toàn khỏi đồng bộ `rce`, **cấm** dùng `coverage = 0` thay cho `not_applicable` — `RCM-01`).
  - Mọi `coverage_l < 1.0` hoặc `coverage_i < 1.0` bắt buộc có `justification` và duyệt Maker–Checker (`RCM-03`).
- **Công thức Coverage (`[PENDING BLK-03C]`):**
  - *Option A (Đề xuất):* $\text{Applied\_OCE}_L = \text{Final\_OCE}_L \times \text{Coverage}_L$, $\text{Applied\_OCE}_I = \text{Final\_OCE}_I \times \text{Coverage}_I$ với $\text{Coverage} \in (0, 1]$. *(Lưu ý tương tác với ceiling bucket `ce_scale.php`: ví dụ `0.70 × 0.50 = 0.35` sẽ làm tròn lên bucket `0.50` trong CE Pipeline — cần trình rõ khi duyệt `BLK-03C`.)*
  - *Option B (Thay thế):* Giữ `Applied_OCE = Final_OCE`, hiển thị `Coverage` như KPI độc lập.
  - *Option C (Thay thế):* Dùng bậc chuẩn rời rạc (`1.0` Full / `0.7` Substantial / `0.4` Partial) nhân vào `Final_OCE`.
- **Không chồng thêm hệ số phạt trùng lặp:** Không áp thêm overlap penalty ở tầng CM vì CE Pipeline hiện hữu đã áp `ρ = 0.7` và `α = 0.5`.

### 2.4 Tầng 4 — Approved CE Adapter & Bảo toàn CE Pipeline hiện hữu
- **Hợp đồng đồng bộ Adapter:**
  1. **Chỉ đồng bộ bản ghi `approved`:** Bản ghi `draft`/`submitted`/`rejected` không bao giờ chạm vào `risk_control_effectiveness`.
  2. **Cách ly Current vs Target:**
     - `stage = 'current'`: chỉ đồng bộ sang `rce.status = 'current'` khi Implementation có Measure đã `IMPLEMENTED`/`VALIDATED`. Planned Controls **không bao giờ** đi vào `compute_ce_pipeline_current()`.
     - `stage = 'target'`: đồng bộ sang `rce.status = 'planned'`.
  3. **Cầu nối `framework_control_id` (`[PENDING CC-01]`):** Ghi vào `rce.control_id` bằng `cm_control_implementations.framework_control_id` (1:1 bridge với `framework_controls.id`), giữ nguyên toàn bộ `1,801` dòng `is_implicit = 1` hiện có.
  4. **Idempotency (`sync_hash`):** Tính `SHA-256(risk_id | framework_control_id | status | applied_oce_l | applied_oce_i | control_assessment_id)`. Nếu trùng `rce.sync_hash` → bỏ qua (no-op), tránh ghi trùng và tránh trigger tính lại vô ích.
  5. **Ghi nhận Audit song song:** Mỗi lần sync ghi đồng thời vào `cm_audit_log` (`action = 'CE_SYNC'`) và giữ nguyên cơ chế ghi `ce_change_log` / `ce_effectiveness_audit_log`.
- **Các bất biến của CE Pipeline được bảo toàn 100% (không sửa code lõi):**
  - `CE_PIPELINE_MODE = 'phase4_unified'` (`code-mbrisk/includes/ce_pipeline.php:17-20`).
  - `uses_de = false` (`includes/ce_compute_ce.php:39-47`).
  - Buckets `{0.1, 0.3, 0.5, 0.7, 0.9}`, clamp `[0.01, 0.90]`, log `CE_BUCKET_JUMP` khi chênh $\ge 0.15$.
  - `ρ = 0.7` (`CE_CORRELATION_FACTOR_DEFAULT`), `α = 0.5` (`CE_DAMPENING_ALPHA_DEFAULT`), `CE_TOTAL_CAP = 0.95` (`includes/ce_aggregation_safeguards.php:23-29`).
  - Target semantics `current ∪ planned` (`ce_merge_controls_for_target_future_state()`) + non-degradation (`ce_pipeline_target_row_apply_non_degradation()`) + mirroring khi `planned` rỗng (`[PENDING BLK-02]`).
  - Giữ nguyên 3 DB triggers: `rce_treatment_guard_planned_insert`, `rce_treatment_guard_planned_update`, `risk_scoring_treatment_guard_update`.

---

## 3. Cơ chế Shadow Calculation & Xử lý lỗi (Error Handling)

### 3.1 Quy trình Shadow Calculation bắt buộc (Migration 5 — Trước khi bật Live Sync)
1. Khóa feature flag `CM_CE_LIVE_SYNC_ENABLED = false`, bật `CM_CE_SHADOW_MODE = true`.
2. Chạy mô phỏng tính toán trên **toàn bộ 598 Risks hiện hữu** (so sánh `baseline risk_scoring.current_risk / target_risk` vs kết quả dự kiến khi đưa dữ liệu `cm_risk_control_assessments` + 12 dòng `rce` grandfathered theo `CC-02` qua `compute_ce_pipeline()`).
3. Xuất báo cáo đối chiếu chi tiết cho từng Risk có `|delta| > 0.0001`:
   - 591 Risks không có live `rce` cũ và chưa có CM Assessment mới → bắt buộc `delta = 0.0000` (100% trùng khớp).
   - 7 Risks có `12` dòng `rce` live `draft` (`1046, 1059, 1061, 1062, 1064, 1555, 2998`) → `delta = 0.0000` nhờ cơ chế Grandfathering (`CC-02`) cho tới khi Risk Owner duyệt đánh giá CM chính thức.
4. Chỉ sau khi Risk Manager ký biên bản nghiệm thu Shadow Calculation + đạt Gate E mới được bật `CM_CE_LIVE_SYNC_ENABLED = true`.

### 3.2 Xử lý lỗi & Fail-Closed
| Tình huống lỗi | Hành vi bắt buộc (Fail-Closed) |
| :--- | :--- |
| DB trigger `rce_treatment_guard_planned_*` từ chối (`accept`/`transfer`) | Rollback transaction sync, giữ nguyên `cm_risk_control_assessments`, trả thông báo nghiệp vụ rõ ràng (không bypass trigger). |
| `cm_control_assessments` hết hạn (`valid_until < TODAY`) hoặc `superseded` | Chặn sync sang `rce`, trả mã lỗi `CM_ASSESSMENT_EXPIRED`. |
| Mất kết nối hoặc retry giữa chừng khi sync | Transaction nguyên tử + kiểm tra `sync_hash` đảm bảo retry hoàn toàn idempotent. |
| `SUM(weight) = 0` hoặc `OCE > 0.70` thiếu Evidence | Chặn chuyển trạng thái `draft → submitted` / `submitted → approved`. |
| Dữ liệu `rce` orphan (`1,316` dòng) | Mọi truy vấn CM luôn `INNER JOIN risks` hoặc lọc theo `cm_risk_control_assessment_id IS NOT NULL`; tuyệt đối không sửa/xóa orphan. |

---

## 4. Danh sách Quyết định Nghiệp vụ bắt buộc (`Decision Required`) cho tích hợp OCE–CE

| Decision ID | Nội dung chưa được chốt | Phương án đề xuất | Trạng thái |
| :--- | :--- | :--- | :---: |
| **`BLK-02`** | Bảo toàn Target CE `current ∪ planned` + non-degradation | Option A + C (Bảo toàn + Adapter + Shadow Calculation 598 Risks) | `PENDING APPROVAL` |
| **`BLK-03A`** | Chính sách & ngưỡng Critical Measure Gate (`0.10` / `0.30`) | Option 4 (Hard Gate động theo trục + Exception có duyệt) | `PENDING APPROVAL` |
| **`BLK-03B`** | Chính sách Approved Exception (TTL, Approver, Cap, Auto-expiry) | Option A (Có thời hạn + Compensating Control + SoD + Auto-revert) | `PENDING APPROVAL` |
| **`BLK-03C`** | Công thức Coverage ở mức Risk (`Final_OCE × Coverage` vs KPI vs Tiers) | Option A (hoặc Option C chuẩn hóa bậc) kèm bắt buộc giải trình & SoD | `PENDING APPROVAL` |
| **`BLK-03D`** | Quản trị `weight_l`/`weight_i` (chuẩn hóa tự động + versioning) | Option A (Riêng 2 trục, chuẩn hóa `SUM(w)`, versioned + Maker–Checker) | `PENDING APPROVAL` |
| **`CC-01`** | Cầu nối `framework_control_id` với `framework_controls` | Option A (Bridge 1:1, không chuyển đổi 1.801 dòng `is_implicit=1`) | `PENDING APPROVAL` |
| **`CC-02`** | Grandfathering 12 dòng live `rce` trạng thái `draft` | Option A (Giữ read-only grandfathering trong Shadow Mode) | `PENDING APPROVAL` |
