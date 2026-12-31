# SSOT Phase 1 — Release Gate & Baseline Contract

**Status:** LOCKED  
**Phase:** 1 (L/I-based scoring, discrete 1–5 grid)  
**Single source of truth:** `get_risk_scores(int $display_risk_id)`

Tài liệu này mô tả kiến trúc SSOT Phase 1 đã khóa, hợp đồng regression (A–K), và release gate bắt buộc trước mỗi lần deploy.

---

## 1. Tổng quan

Phase 1 đảm bảo:

| Thành phần | Vai trò |
|------------|---------|
| `get_risk_scores()` | **Duy nhất** nguồn tính điểm (SSOT) |
| `risk_scoring.*` / `risks.*_cached` | Cache / persistence — **không** là authority |
| `risk_li_audit_log` | Audit trail đầy đủ L/I |
| `risk_calculation_version` | Version guard → invalidate cache khi lệch |
| Import strip | Không cho inject score từ file |

**Nguyên tắc cứng:** DB score fields = cache only. Logic **không** đọc `*_cached` để ra quyết định.

---

## 2. API Contract (bắt buộc)

### 2.1 Tính điểm

```php
$scores = get_risk_scores($display_risk_id);
```

- `$display_risk_id` = display risk ID via `risk_get_display_id(risks.id)`
- Trả về inherent / current / target với `score`, `L`, `I`, `calculation_version`

### 2.2 Ghi cache (non-authoritative)

```php
risk_calculation_persist_risks_score_cache($internal_risk_id, $scores);
```

- `$internal_risk_id` = `risks.id` — **không** convert display id
- **Không** dùng logic `risk_parse_input_id()` (regression đã fix)

### 2.3 Cột cache trên `risks`

| Cột | Mô tả |
|-----|--------|
| `current_risk_cached` | Hint current score |
| `target_risk_cached` | Hint target score (**không** phải `residual_risk_cached`) |
| `score_last_calculated_at` | Thời điểm cache ghi |
| `risk_calculation_version` | Version engine (vd. `v1`) |

### 2.4 Refresh sau khi đổi L/I

```php
risk_calculation_refresh_after_li_update($display_risk_id);
```

Luồng: version guard → invalidate memo → `get_risk_scores()` → persist cache + `risk_scoring` columns.

### 2.5 Mapping L/I (Phase 1)

Fractional → discrete 1–5:

| Fraction | Grid |
|----------|------|
| 0.9 | 5 |
| 0.7 | 4 |
| 0.5 | 3 |
| 0.3 | 2 |
| 0.1 | 1 |

Score = L × I (classic matrix).

---

## 3. ID: Internal vs Display

| Loại | Công thức | Dùng cho |
|------|-----------|----------|
| Internal | `risks.id` | DB writes, audit, `persist_risks_score_cache()` |
| Display | `risk_get_display_id(internal)` | UI, API, `get_risk_scores()` |

**Lưu ý:** Khi `internal_id` lớn (≥ `CE_RISK_DISPLAY_ID_OFFSET`), vẫn truyền **internal** vào persist — không parse như display ID (`risk_parse_input_id()`).

---

## 4. Chuỗi tin cậy (Reporting / API)

Các surface không gọi `get_risk_scores()` trực tiếp phải đi qua helper:

```
risk_calculation_datatable_score_values()
  → risk_calculation_ssot_leg_scores()
    → get_risk_scores($display_risk_id)
```

| File | Quy tắc |
|------|---------|
| `includes/display.php` | Gọi `get_risk_scores()` trực tiếp |
| `includes/reporting.php` | SSOT helper chain |
| `includes/api.php` | SSOT helper chain |
| `reports/dynamic_risk_report.php` | Delegate qua `reporting.php` — **không** tính score local |

**Cấm** trong 4 file trên: `calculate_risk_score(`

---

## 5. Release Gate

### 5.1 Script chính

```bash
# Docker (khuyến nghị)
docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_ssot_release_gate.php

# Local / CI
php scripts/risk_ssot_release_gate.php [--audit-limit=50]
```

Gate chạy 2 bước:

1. **Contract A–K** — `tests/risk_ssot_full_lifecycle_test.php`
2. **Fleet audit** — `scripts/risk_ssot_audit.php --limit=50`

### 5.2 Khi pass

```
FINAL RESULT: ALL TESTS PASSED
RELEASE GATE: AUTHORIZED — Phase 2 entry criteria met.
```

Exit code: `0`

### 5.3 Khi fail (chính sách cứng)

```
ARCHITECTURE REGRESSION DETECTED
RELEASE BLOCKED
[FAIL] <part>
```

Exit code: non-zero → **không deploy**

---

## 6. Hợp đồng Regression (A → K)

| Part | Nội dung |
|------|----------|
| **A** | Tạo risk chỉ L/I — không persist score authority |
| **B** | `get_risk_scores(display_id)` — tính động, không phụ thuộc DB score |
| **C** | `persist_risks_score_cache(internal_id, scores)` — 4 cột cache |
| **D** | Đổi current L/I → score recalculate qua SSOT |
| **E** | Re-persist cache + timestamp refresh |
| **F** | Audit: `risk_li_audit_fetch_legs`, mapping `CLASSIC_*` → `classic_*`, delta logged |
| **G** | Version mismatch → cache ignored → refresh realign |
| **H** | Import strip: `current_risk` / `target_risk` luôn bị unset (kể cả NULL) |
| **I** | `internal_id` lớn (≥ offset) — persist đúng row, không nhầm display ID |
| **J** | CLI audit sample — 0 mismatches |
| **K** | Codebase contract K1–K4 (xem §7) |

Chạy riêng contract:

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/risk_ssot_full_lifecycle_test.php
```

---

## 7. Part K — Codebase Contract

### K1 — Forbidden function

Trong `display.php`, `reporting.php`, `api.php`, `dynamic_risk_report.php`:

- **Không** có `calculate_risk_score(`

### K2 — Display layer

- `display.php` **phải** gọi `get_risk_scores(`

### K3 — Reporting/API chain

- Dùng `risk_calculation_datatable_score_values` hoặc `risk_calculation_prefetch_ssot_bulk`
- Chain trong `risk_calculation.php` intact → `get_risk_scores()`

### K4 — Delegation

- `dynamic_risk_report.php` include `reporting.php`
- **Không** gọi `get_risk_scores(` hay `risk_calculation_datatable_score_values(` trong file report

---

## 8. CLI Fleet Audit

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_ssot_audit.php --limit=50
```

Output mong đợi:

```
SSOT audit complete: checked=N mismatches=0
```

So sánh cột `risk_scoring` (stored) với SSOT bulk prefetch. `mismatches > 0` = drift.

---

## 9. CI/CD

Workflow: `.github/workflows/ssot-release-gate.yml`

- Trigger: thay đổi scoring / display / reporting / api / import / tests SSOT
- MariaDB + `run_db_upgrade_cli.php`
- Chạy `risk_ssot_release_gate.php --audit-limit=50`

---

## 10. File tham chiếu

| File | Vai trò |
|------|---------|
| `includes/risk_calculation.php` | SSOT helpers, cache persist, version guard, import strip |
| `includes/ce_risk_scoring.php` | `get_risk_scores()` implementation |
| `includes/ce_guard.php` | Memo invalidation sau L/I update |
| `includes/risk_li_audit.php` | Audit trail L/I |
| `includes/risk_import_mode.php` | Import refresh hook |
| `tests/risk_ssot_full_lifecycle_test.php` | Contract A–K |
| `tests/risk_ssot_e2e_test.php` | E2E bổ sung |
| `tests/risk_calculation_test.php` | Unit helpers |
| `scripts/risk_ssot_release_gate.php` | Release gate orchestrator |
| `scripts/risk_ssot_audit.php` | Fleet drift audit |
| `docs/migrations/035_phase1_hardening_score_cache_audit.sql` | Migration cache + audit |

---

## 11. Phase 2 Entry Criteria

Chỉ tiếp tục Phase 2 (control effectiveness, residual modeling) khi:

- [ ] Release gate: **ALL TESTS PASSED**
- [ ] CLI audit: **0 mismatch**
- [ ] Contract K1: không `calculate_risk_score()` trên display/reporting/api/dynamic report
- [ ] Không bypass `get_risk_scores()` trên scoring paths

---

## 12. Cảnh báo cho thay đổi tương lai

**Không được:**

- Thêm hàm scoring mới song song SSOT
- Đọc score từ DB làm source of truth
- Bypass `get_risk_scores()` trên UI/API/report
- Inject score qua import
- Dùng display id trong `persist_risks_score_cache()`

**Mọi thay đổi liên quan scoring** → chạy release gate trước merge/release.

---

## 13. Lệnh nhanh

```bash
# Full gate (bắt buộc trước release)
docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_ssot_release_gate.php

# Contract only
docker exec mbrisk-web php /var/www/simplerisk/tests/risk_ssot_full_lifecycle_test.php

# Fleet audit
docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_ssot_audit.php --limit=50

# Unit tests
docker exec mbrisk-web php /var/www/simplerisk/tests/risk_calculation_test.php
```

---

*Baseline contract — foundation của toàn bộ risk engine. Phase 1 SSOT LOCKED.*
