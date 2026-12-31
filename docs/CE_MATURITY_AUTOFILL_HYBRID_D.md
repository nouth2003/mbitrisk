# Maturity → CE Autofill (Hybrid D)

**Phase:** P1  
**Status:** Implemented  
**Last updated:** 2026-05-29  
**Platform:** mbrisk (SimpleRisk fork + CE risk scoring engine)

Tài liệu mô tả triển khai **Hybrid D**: dùng mức trưởng thành kiểm soát trên catalog (`framework_controls`) làm **giá trị CE mặc định** trên từng risk, đồng thời **giữ override thủ công** trên tab Giảm thiểu. Công thức tổng hợp CE trên risk **không thay đổi**.

---

## 1. Mục tiêu

| Mục tiêu | Mô tả |
|----------|--------|
| Bridge catalog → risk | `control_maturity` / `desired_maturity` → `risk_control_effectiveness` |
| Manual wins | CE đã lưu thủ công không bị ghi đè khi link control hoặc sync mặc định |
| Target risk | CE `planned` lấy từ `desired_maturity` khi chưa có dòng |
| Backward compatible | CE engine (`ce_risk_scoring.php`) và aggregation `1 − Π(1 − CEᵢ)` giữ nguyên |
| Provenance | Theo dõi nguồn CE: `manual` \| `maturity` \| `inferred` |

---

## 2. Kiến trúc Hybrid D

```
Governance catalog                    Risk mitigation
─────────────────────                 ───────────────────────────────────
framework_controls                    mitigations + mitigation_to_controls
  control_maturity (current)    ──►     risk_control_effectiveness (status=current)
  desired_maturity (target)     ──►     risk_control_effectiveness (status=planned)
                                              │
                                              ▼
                                    ce_risk_scoring.php (aggregation unchanged)
                                              │
                                              ▼
                                    current_risk / target_risk (L×I pipeline)
```

**Quy tắc ưu tiên**

1. Không có dòng CE → tạo từ maturity (`ce_source = maturity`).
2. Đã có dòng CE thủ công → **bỏ qua** (sync mặc định).
3. User lưu CE trên tab Giảm thiểu → `ce_source = manual`.
4. Sync API với `overwrite=1` → cập nhật dòng **không phải manual** từ maturity.

---

## 3. Chuẩn hóa maturity → CE score

Bảng lookup `control_maturity` (0–5) map sang phân số 0–1:

| Level | Tên (DB) | Score |
|------:|----------|------:|
| 0 | Not Performed | 0.0 |
| 1 | Performed | 0.2 |
| 2 | Documented | 0.4 |
| 3 | Managed | 0.6 |
| 4 | Reviewed | 0.8 |
| 5 | Optimizing | 1.0 |

**Hàm:** `normalize_control_maturity($value)` — file `includes/functions_control_maturity.php`

**Default CE theo control:**

| Mode | Nguồn DB | Dùng cho |
|------|----------|----------|
| `current` | `framework_controls.control_maturity` | CE hiện tại |
| `target` / `planned` | `framework_controls.desired_maturity` | CE mục tiêu (planned) |

Cả `effectiveness_likelihood` và `effectiveness_impact` đều được gán cùng giá trị normalized (Hybrid D đơn giản; có thể tách L/I sau).

---

## 4. File đã tạo / sửa

### 4.1 File mới

| File | Vai trò |
|------|---------|
| `includes/functions_control_maturity.php` | Normalize maturity, `get_default_ce_from_control()` |
| `includes/ce_autofill.php` | `ensure_ce_exists()`, `sync_ce_from_maturity()`, hooks, manual marking |
| `docs/migrations/005_ce_maturity_autofill.sql` | SQL thêm cột provenance |
| `tests/ce_maturity_autofill_test.php` | Unit test normalization + aggregation compatibility |

### 4.2 File đã sửa

| File | Thay đổi |
|------|----------|
| `includes/functions.php` | Hook `ce_autofill_after_mitigation_controls_saved()` sau `save_mitigation_controls()` |
| `includes/ce_risk_scoring.php` | SELECT thêm `ce_source`, `inferred_from_maturity` (nếu cột tồn tại) |
| `includes/ce_risk_scoring_ui.php` | Badge nguồn CE, nút sync, AJAX + toast, `ce_autofill_mark_manual()` |
| `includes/api.php` | `syncCeFromMaturityApi()` + thông báo kết quả |
| `includes/upgrade.php` | `upgrade_from_20260529002()` → DB `20260529-003` |
| `api/index.php` | Route POST sync |
| `api/v2/index.php` | Route POST sync |
| `languages/vi/lang.vi.php` | Chuỗi UI tiếng Việt |

---

## 5. Schema database

Migration: `docs/migrations/005_ce_maturity_autofill.sql`  
Upgrade: `upgrade_from_20260529002` (version `20260529-002` → `20260529-003`)

```sql
ALTER TABLE risk_control_effectiveness
  ADD COLUMN ce_source ENUM('manual','maturity','inferred') NOT NULL DEFAULT 'manual' AFTER status,
  ADD COLUMN inferred_from_maturity TINYINT(1) NOT NULL DEFAULT 0 AFTER ce_source;
```

**Bảng liên quan (không đổi schema):**

- `framework_controls` — `control_maturity`, `desired_maturity`
- `mitigation_to_controls` — liên kết control ↔ mitigation (PK: `mitigation_id` + `control_id`, **không có** cột `id`)
- `risk_control_effectiveness` — CE theo risk + control + status

---

## 6. Luồng runtime

### 6.1 Auto-seed khi gán control

Hook: `save_mitigation_controls()` → `ce_autofill_after_mitigation_controls_saved()`

Với mỗi `control_id` vừa lưu:

```
ensure_ce_exists(risk_id, control_id, 'current')   // từ control_maturity
ensure_ce_exists(risk_id, control_id, 'planned')   // từ desired_maturity
```

Chỉ **INSERT** nếu chưa có dòng `(risk_id, control_id, status)`.  
Nếu có thay đổi → `persist_risk_scores_from_ce()`.

### 6.2 Lưu CE thủ công (tab Giảm thiểu)

`ce_ui_save_from_post()` → `ce_upsert_control_effectiveness()` → `ce_autofill_mark_manual()`  
→ `ce_source = manual`, `inferred_from_maturity = 0`.

### 6.3 Sync thủ công (nút UI)

**Vị trí:** Tab Giảm thiểu → accordion *Hiệu quả kiểm soát hiện tại* (view mode).

**API:**

```
POST /api/management/risk/ce/sync-from-maturity?id={display_risk_id}
POST /api/risks/ce/sync-from-maturity?id={display_risk_id}
```

**Body (FormData):** `id`, optional `overwrite=1`

**Quyền:** `api_guard_risk_mitigation_tab()` (`plan_mitigations` + scope risk).

**Response `data`:**

```json
{
  "risk_id": 1719,
  "created": 2,
  "updated": 0,
  "skipped": 2,
  "status": "ok"
}
```

**UX (đã cập nhật):**

- Nút hiển thị spinner *"Đang nhập từ trưởng thành…"*
- Toast kết quả (toastr)
- **Reload trang** chỉ khi `created > 0` hoặc `updated > 0`
- Nếu không có gì mới → toast thông báo, **không reload**

---

## 7. UI — badge nguồn CE

Trong bảng CE (view):

| `ce_source` | Badge |
|-------------|-------|
| `maturity` | Xanh info — *Trưởng thành* |
| `manual` | Xanh success — *Thủ công* |

Lang keys: `CESourceMaturity`, `CESourceManual`, `ImportCEFromMaturity`, …

---

## 8. Tích hợp risk engine (không đổi công thức)

Aggregation vẫn trong `ce_risk_scoring.php`:

```
CE_L = 1 − Π(1 − CE_L_i)
CE_I = 1 − Π(1 − CE_I_i)

continuous_L = inherent_L × (1 − CE_L)
continuous_I = inherent_I × (1 − CE_I)
```

Target risk: planned CE áp dụng trên continuous levels sau current CE.

Autofill chỉ **điền** `risk_control_effectiveness`; không sửa `ce_build_leg()` / `ce_compute_aggregate_from_controls()`.

---

## 9. An toàn & tương thích

| Quy tắc | Trạng thái |
|---------|------------|
| Không ghi đè CE manual (sync mặc định) | ✅ |
| Không xóa `mitigation_percent` catalog | ✅ |
| CE engine aggregation giữ nguyên | ✅ |
| Mixed mode manual + maturity trên cùng risk | ✅ |
| Cột provenance optional (code check `field_exists_in_table`) | ✅ |

**Lưu ý schema:** `mitigation_to_controls` không có `id` — ORDER BY dùng `control_id` (đã sửa bug runtime).

---

## 10. Triển khai

### Docker (`.env` mbrisk)

```bash
# Migration SQL
docker exec -i mbrisk-db mariadb -u mbriskuser -p*** mbriskdata \
  < code-mbrisk/docs/migrations/005_ce_maturity_autofill.sql

# Hoặc admin upgrade → 20260529-003

# Unit tests
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_maturity_autofill_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_scoring_logic_test.php
```

### Setting bắt buộc

- Bảng `risk_control_effectiveness` tồn tại
- `settings.risk_scoring_engine = control_effectiveness` (hoặc rỗng → CE active)

---

## 11. Test cases (P1)

| # | Kịch bản | Kỳ vọng |
|---|----------|---------|
| 1 | Risk mới + gán control | CE `current` + `planned` auto-created, `ce_source=maturity` |
| 2 | CE manual đã tồn tại | Sync mặc định không đổi |
| 3 | Nút Import CE | Chỉ tạo dòng thiếu; toast + reload nếu có thay đổi |
| 4 | Target risk | Planned CE từ `desired_maturity` |
| 5 | Nhiều control | Aggregation CE không đổi công thức |

---

## 12. Hạn chế & Phase tiếp theo

| Hạn chế | Ghi chú |
|---------|---------|
| CE L/I cùng giá trị từ maturity | Có thể tách theo `control_class` ở P2 |
| Không có CE history | Cần bảng `risk_control_effectiveness_history` |
| `overwrite=1` chưa có nút UI | Chỉ qua API |
| Catalog maturity ≠ đo lường thực tế | CE risk vẫn là proxy; cần audit/test linkage |

**P2 đề xuất:** Orphan control report, CE timeline, nút *Re-sync (non-manual only)*, setting `ce_maturity_autofill` on/off.

---

## 13. Tham chiếu nhanh — hàm chính

```php
// Normalize 0–5 → 0.0–1.0
normalize_control_maturity(int $value): float

// Default CE từ catalog
get_default_ce_from_control(int $control_id, string $mode = 'current'): float

// Tạo nếu chưa có
ensure_ce_exists(int $internal_risk_id, int $control_id, string $status = 'current'): bool

// Bulk sync
sync_ce_from_maturity(int $internal_risk_id, bool $overwrite = false): array

// API entry
syncCeFromMaturityApi()
```

---

## 14. Phase P2 — CE split, confidence, coverage (Implemented)

### 14.1 CE split by control class

Hàm `derive_ce_li($control_id, $base_ce)` trong `functions_control_maturity.php`:

| Class | EL | EI |
|-------|----|----|
| Technical | base | base × 0.3 |
| Operational | base × 0.6 | base × 0.6 |
| Management | base × 0.4 | base × 0.8 |
| default | base | base |

**Chỉ áp dụng** cho CE mới / autofill (`ensure_ce_exists`, `ce_autofill_update_from_maturity`). CE manual hiện có **không đổi**.

### 14.2 CE confidence

Migration `docs/migrations/006_ce_p2_confidence_split.sql` — cột `ce_confidence DECIMAL(3,2) DEFAULT 1.00`.

Tại aggregation (`ce_row_effective_fraction`):

```
effective_CE_L = effectiveness_likelihood × ce_confidence
effective_CE_I = effectiveness_impact × ce_confidence
```

Công thức tổng hợp `1 − Π(1 − CE_i)` **giữ nguyên**. Rows cũ không có cột → confidence = 1.0.

### 14.3 Control coverage API

```
GET /api/controls/coverage?id={control_id}
GET /api/governance/controls/coverage?id={control_id}
```

Response:

```json
{
  "control_id": 37,
  "risk_count": 12,
  "avg_ce": 0.63,
  "high_risk_coverage": 8,
  "coverage_level": "strong|partial|none"
}
```

Module: `includes/ce_control_coverage.php` — `ce_get_control_coverage()`.

### 14.4 UI Governance Controls tab

Panel *Phủ sóng rủi ro* trên mỗi control block (bottom panel): linked risks, avg CE, high-risk count, coverage badge.

### 14.5 Upgrade

`upgrade_from_20260529003()` → DB version `20260529-004`.

### 14.6 Tests

```bash
php tests/ce_p2_logic_test.php
```

---

*Tài liệu này phản ánh implementation Phase P1 + P2 trong codebase `code-mbrisk`.*



Các chỉ số nền
Trước khi gán badge, hệ thống tính:

Chỉ số	Ý nghĩa
Rủi ro liên kết (risk_count)
Số risk có gắn control này qua mitigation (mitigation_to_controls)
Phủ rủi ro cao (high_risk_coverage)
Trong số đó, bao nhiêu risk có rủi ro inherent ≥ ngưỡng High (từ bảng risk_levels)
CE trung bình (avg_ce)
Trung bình hiệu quả CE hiện tại (status=current) trên các risk đã link, sau confidence
1. Chưa phủ sóng (none)
Điều kiện: risk_count = 0

Ý nghĩa GRC:

Control tồn tại trên catalog (Governance) nhưng chưa được dùng làm kiểm soát giảm thiểu trên risk nào.
Về ISO 27001 / GRC: control có trên SoA/catalog nhưng chưa map vào treatment → orphan control về mặt vận hành.
CE trung bình = 0 vì không có dữ liệu CE theo risk.
Hành động gợi ý: map control vào mitigation của các risk liên quan, hoặc xem lại control có còn cần thiết.

2. Phủ sóng một phần (partial)
Điều kiện: risk_count ≥ 1 và không đạt tiêu chí “tốt”:

chưa phủ ít nhất 1 rủi ro cao, hoặc
CE trung bình < 50%
Ý nghĩa GRC:

Control đã được dùng trên ít nhất một risk (có liên kết mitigation).
Nhưng chưa đủ mạnh theo hai chiều:
Phạm vi: chưa (hoặc chưa đủ) bao phủ các rủi ro inherent cao, hoặc
Chất lượng: CE thực tế trên các risk thấp (< 50%) → kiểm soát link nhưng hiệu quả kém / chưa đo / maturity thấp.
Ví dụ:

Link 5 risk trung bình/thấp, không có risk High → partial
Link 2 risk High nhưng CE trung bình 30% → partial
Link 1 risk thấp, CE 60% → vẫn partial (vì không có risk High)
Hành động gợi ý: mở rộng mapping sang risk cao, nâng maturity/CE, hoặc bổ sung control bổ trợ.

3. Phủ sóng tốt (strong)
Điều kiện: risk_count ≥ 1 và high_risk_coverage ≥ 1 và avg_ce ≥ 0.5 (≥ 50%)

Ý nghĩa GRC:

Control vừa có phạm vi vừa có chất lượng:
Phạm vi: ít nhất một rủi ro inherent cao đang dùng control này trong mitigation.
Chất lượng: CE trung bình trên các liên kết ≥ 50% → kiểm soát không chỉ “có trên giấy” mà còn đóng góp giảm rủi ro ở mức chấp nhận được.
Hành động gợi ý: duy trì, review định kỳ; có thể dùng làm control mẫu cho domain tương tự.

Tóm tắt nhanh
Badge	Control đang thể hiện điều gì?
Chưa phủ sóng
Catalog-only — chưa gắn risk
Phủ sóng một phần
Đã gắn risk, nhưng thiếu phạm vi (risk cao) hoặc thiếu hiệu quả (CE thấp)
Phủ sóng tốt
Gắn ít nhất 1 risk cao và CE trung bình ≥ 50%
Lưu ý khi đọc badge
Badge dựa trên rủi ro inherent (calculated_risk), không phải residual sau CE.
CE trung bình chỉ tính các dòng CE current đã lưu — risk link control nhưng chưa có CE vẫn kéo avg xuống hoặc = 0.
Ngưỡng High lấy từ cấu hình risk_levels của hệ thống (mặc định fallback ~ 7.0 nếu không tìm thấy level “High”).
Logic nằm trong ce_get_control_coverage() — file includes/ce_control_coverage.php (khoảng dòng 151–157).

---

## 15. Hybrid D Full Model (Current + Target CE)

**Module:** `includes/ce_hybrid_scoring.php`

### Dual-status + fallback

| status | Catalog source | Risk leg |
|--------|----------------|----------|
| `current` | `control_maturity` | Current risk |
| `planned` | `desired_maturity` | Target risk (CE_target) |

**Read fallback** (`ce_hybrid_resolve_controls_for_scoring`):

- CE_current: DB → maturity → 0  
- CE_planned: DB manual planned → desired_maturity → CE_current  

**Formulas** (aggregation `1 − Π(1 − CE_i)` unchanged):

```
L_current = inherent_L × (1 − CE_current_L)
L_target  = L_current × (1 − CE_target_L)
```

### Backfill

```bash
php scripts/run_ce_hybrid_backfill.php [internal_risk_id]
```

Import CE button → `sync_ce_from_maturity()` creates both statuses.

### UI

- Current CE table: manual input + column **Target CE (from maturity)** read-only preview  
- Target Risk tab: planned CE edit (manual override)

### Safety

Manual CE never overwritten; mixed mode supported; no residual % reintroduced.

---

## 16. Phase 7 — Drift detection & promote planned → current

**Module:** `includes/ce_drift.php`

### 16.1 Drift detection

Compares **persisted** `status=current` CE rows against catalog `control_maturity` (split L/I via `derive_ce_li`).

| Condition | Reason badge |
|-----------|--------------|
| `ce_source=manual` and gap > threshold | Manual CE override |
| `ce_source=maturity` and gap > threshold | Catalog maturity changed since CE was saved |

- Default threshold: **15%** (`ce_drift_threshold()`; optional setting `ce_drift_threshold` 0–1).
- Virtual rows (no DB current CE) are not flagged — scoring already uses catalog maturity.
- UI: warning panel + per-row **Drift** badge on Mitigation → Current CE (view mode).

**API:**

```
GET /api/management/risk/ce/drift?id={display_risk_id}
GET /api/risks/ce/drift?id={display_risk_id}
```

### 16.2 Control Implementation Workflow (replaces direct Apply)

**Replaces** immediate maturity promotion and CE_planned → CE_current copy. **Create plan** inserts tracked actions; **Complete** applies maturity and recalculates CE + risk.

**Table:** `control_actions` (migration `007_control_actions.sql`, upgrade `20260529-004` → `20260529-005`)

| Column | Purpose |
|--------|---------|
| `control_id` | Framework control (nullable for future new-control actions) |
| `risk_id` | Internal `risk_scoring.id` |
| `action_type` | `upgrade` \| `new_control` |
| `current_maturity` / `target_maturity` | Catalog levels at plan time |
| `status` | `planned` → `in_progress` → `implemented` → `verified` |
| `owner_user_id`, `due_date` | Assignment from create-plan modal |

**Create plan** (`ce_create_implementation_plan()` via `ce_apply_target_controls()` alias):

1. For each linked mitigation control (optional `control_id` / `control_ids`):
   - Resolve `target_maturity` from `desired_maturity` or planned CE inference
   - Skip if open action exists or no headroom
   - `INSERT control_actions` with `status=planned`
   - Audit log on risk
2. **Does not** update `framework_controls.control_maturity`, CE, or risk scores

**Complete action** (`ce_complete_control_action()`):

1. `UPDATE framework_controls SET control_maturity = target_maturity`
2. `UPDATE control_actions SET status = implemented`
3. `ce_recompute_current_ce_for_control()` (skips manual CE)
4. `persist_risk_scores_from_ce()` per affected risk

**UI (Target Risk tab):**

- **Implementation plan** panel: owner, due date, status, Start / Complete
- **Create Implementation Plan** button + modal (owner, due date)
- Recommended Controls → **Plan** / **Create Plan for Recommended Set**

**API:**

```
POST /api/management/risk/ce/create-implementation-plan?id={display_risk_id}
POST /api/risks/ce/create-implementation-plan?id={display_risk_id}
Optional POST: control_id, control_ids, owner_user_id, due_date
Legacy alias: POST .../ce/apply-target-controls (same behavior)

GET  /api/management/risk/control-actions?id={display_risk_id}
POST /api/control-actions/complete  (id=action_id)
POST /api/control-actions/status    (id, status=in_progress|...)
```

**Safety:** manual CE never overwritten on complete; duplicate open actions prevented; full audit trail.

**Tests:** `tests/ce_control_actions_test.php`

**Module:** `includes/ce_control_actions.php`, UI: `includes/ce_control_actions_ui.php`

---

## 17. Decision Intelligence — Control Recommendations

**Module:** `includes/ce_control_recommendations.php`

Read-only simulation on top of the control implementation workflow. Uses the same CE pipeline as production (`ce_recompute_from_controls`, Hybrid D resolved controls).

**Two simulation paths** (picks best ΔRisk per control):

1. **Maturity** — `control_maturity → desired_maturity` when catalog headroom exists (skips manual CE for this path).
2. **Planned CE** — replace current CE with hybrid **planned** CE when planned differs from current (covers Target Risk when `desired_maturity = 0`).

Plan action: creates `control_actions` rows only (no DB maturity/CE/risk writes until **Complete**).

### Functions

| Function | Purpose |
|----------|---------|
| `simulate_control_impact(risk_id, control_id)` | ΔRisk if `control_maturity → desired_maturity` (respects manual CE) |
| `rank_controls_by_impact(risk_id)` | Sort by `delta_risk DESC`, `efficiency_score DESC` |
| `recommend_controls_for_target(risk_id, target_risk?)` | Greedy cumulative simulation until target risk reached |
| `ce_get_control_recommendations(risk_id, target_risk?)` | API payload: ranked list + recommendation set |

**Efficiency:** `efficiency_score = delta_risk / (desired_maturity − control_maturity)` (raw L×I scale).

### API

```
GET /api/management/risk/control-recommendations?id={display_risk_id}
GET /api/management/risk/control-recommendations?id={id}&target_risk=4.1
```

### UI

Target Risk tab → **Recommended Controls** panel (above Planned CE):

- Current / target / expected risk summary
- Ranked table: maturity transition, ΔRisk, **Plan** per control
- **Create Plan for Recommended Set** (batch via `control_ids` on create-implementation-plan API)

**Tests:** `tests/ce_control_recommendations_test.php`

---

## 18. Future enhancements (optional)

Not implemented in this phase:

- Evidence upload per `control_actions` row
- Approval workflow before Complete
- Verified status workflow (mark `verified` after review)

Status `verified` is supported in schema and status API for manual progression.