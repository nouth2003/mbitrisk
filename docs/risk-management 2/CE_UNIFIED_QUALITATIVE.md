# CE thống nhất: Phần trăm + Định tính (Tốt/Khá/Trung bình/Yếu/Kém)

Tài liệu mô tả triển khai **Unified Control Effectiveness** — hỗ trợ đồng thời nhập **% (0–1)** và **mức định tính 1–5**, đồng bộ Excel ↔ hệ thống, không đổi pipeline tính rủi ro CE hiện có.

**Ngày:** 2026-05-29

---

## 1. Mục tiêu

| Yêu cầu | Cách đáp ứng |
|---------|----------------|
| `ce_percent` PRIMARY (0–1) | Lưu tại `effectiveness_likelihood` / `effectiveness_impact` (như trước) |
| `ce_level` OPTIONAL (1–5) | Cột mới `ce_level_l`, `ce_level_i` |
| Chọn level → percent | `ce_scale_percent_from_level()` |
| Nhập percent → level | `ce_scale_level_from_percent()` (nearest) |
| Tính rủi ro | Pipeline CE hiện tại: `inherent × (1 − CE)` theo L/I — **không sửa** `get_risk_scores()` |
| Import Excel | Text → level → percent; số → percent trực tiếp |
| Export | `percent` \| `level` \| `label` qua setting `ce_export_format` |

---

## 2. Thang CE (CE_SCALE)

Mặc định (có thể ghi đè bằng setting `ce_scale_json`):

| Level | Label | Percent |
|-------|-------|---------|
| 5 | Tốt | 0.9 |
| 4 | Khá | 0.7 |
| 3 | Trung bình | 0.5 |
| 2 | Yếu | 0.3 |
| 1 | Kém | 0.1 |

**Module:** `includes/ce_scale.php`

---

## 3. Phase 1 — Data model

**Migration:** `upgrade_from_20260603001` → version `20260603-002`  
**SQL tham chiếu:** `docs/migrations/009_ce_qualitative_levels.sql`

```sql
ALTER TABLE risk_control_effectiveness
  ADD ce_level_l TINYINT UNSIGNED NULL,
  ADD ce_level_i TINYINT UNSIGNED NULL;
```

**Settings mới:**

- `ce_scale_json` — JSON thang CE
- `ce_export_format` — `percent` (default) \| `level` \| `label`

Backfill: level suy ra từ fraction hiện có khi migrate.

---

## 4. Phase 2 — Config

```php
ce_scale_get_definitions();      // đọc scale (setting hoặc default)
ce_scale_percent_from_level(4);  // → 0.7
ce_scale_label_from_level(4);    // → "Khá"
```

Chạy upgrade admin hoặc:

```bash
docker exec mbrisk-web php /var/www/simplerisk/admin/upgrade.php
```

---

## 5. Phase 3 — Input handling (UI)

**File:** `includes/ce_risk_scoring_ui.php`

- Edit mode: mỗi ô L/I có **input %** + **dropdown level**
- JS `display_ce_level_sync_script()`: đổi level → cập nhật %; đổi % → chọn level gần nhất
- Save: `ce_ui_parse_post_row_values()` → `ce_scale_normalize_dimension_input()`  
  - Level được chọn **ưu tiên** hơn percent
- View mode: `70.0% (Khá)` qua `ce_scale_format_display()`

**Upsert:** `ce_upsert_control_effectiveness()` ghi cả fraction và level.

---

## 6. Phase 4 — Risk calculation

Không thay đổi công thức pipeline:

```
inherent L/I → × (1 − CE_L aggregate) → current L/I → score
current continuous → × (1 − CE_planned) → target
```

`ce_percent` = `effectiveness_likelihood` / `effectiveness_impact` per control.  
Aggregate: `CE = 1 − Π(1 − CEᵢ)`.

---

## 7. Phase 5 — Import Excel

**Mapping** (`includes/import/MappingEngine.php`):

| Field | Alias ví dụ |
|-------|-------------|
| `ce_likelihood` | CE Likelihood, hiệu quả kiểm soát khả năng |
| `ce_impact` | CE Impact, hiệu quả kiểm soát tác động |
| `ce_level` | Mức hiệu quả kiểm soát (áp cả L và I) |
| `ce_level_l` / `ce_level_i` | Mức theo từng chiều |

**Transform:** `TransformationEngine::transformControlEffectiveness()`  
- Text `"Khá"` → 0.7, level 4  
- Số `72` hoặc `0.72` → fraction 0.72  

**Apply:** `ImportService::applyControlEffectiveness()` — gán CE cho **tất cả** kiểm soát mitigation đã liên kết, rồi `persist_risk_scores_from_ce()`.

---

## 8. Phase 6 — Export

**Module:** `includes/ce_export.php`

```php
ce_export_risk_summary($display_risk_id, 'label');
// → ['ce_likelihood' => '36:Khá; 37:Tốt', 'ce_impact' => ...]
```

Setting `ce_export_format`:

| Value | Ví dụ output |
|-------|--------------|
| `percent` | `0.7` |
| `level` | `4` |
| `label` | `Khá` |

Tích hợp báo cáo: gọi `ce_export_risk_summary()` khi build cột export tùy chỉnh.

---

## 9. File thay đổi

| File | Vai trò |
|------|---------|
| `includes/ce_scale.php` | **Mới** — scale, parse, normalize, export format |
| `includes/ce_export.php` | **Mới** — helper export |
| `includes/ce_risk_scoring.php` | Load/upsert `ce_level_*` |
| `includes/ce_risk_scoring_ui.php` | UI dropdown + sync JS |
| `includes/upgrade.php` | Migration `20260603-002` |
| `includes/import/MappingEngine.php` | Cột import CE |
| `includes/import/TransformationEngine.php` | Parse CE |
| `includes/import/ImportService.php` | Áp CE sau import |
| `tests/ce_scale_logic_test.php` | **Mới** — unit tests |
| `languages/en/lang.en.php`, `vi/...` | i18n |

---

## 10. Kiểm thử

```bash
php code-mbrisk/tests/ce_scale_logic_test.php
```

**Thủ công:**

1. Chạy DB upgrade → xác nhận cột `ce_level_l`, `ce_level_i`.
2. Risk view → Mitigation → CE table: chọn **Khá** → % = 70; đổi % = 50 → level **Trung bình**.
3. Import Excel cột `CE Level` = `Khá` → kiểm soát có fraction 0.7.
4. Export: đặt `ce_export_format` = `label` trong settings → `ce_export_risk_summary()` trả nhãn.

---

## 11. Audit & nhất quán

- **Nguồn sự thật cho tính toán:** luôn là fraction 0–1 trong DB.
- **Level:** lưu để audit / hiển thị; tự sync khi chỉ nhập %.
- **Import text vs số:** cùng một parser `ce_scale_parse_input()` → không lệch risk giữa Excel và UI.

---

## 12. Ổn định dual-input (20260603-003)

| Phase | Triển khai |
|-------|------------|
| Single source of truth | `effectiveness_*` = ce_percent; level luôn khớp `CE_SCALE[level].percent` sau reconcile |
| Sync | `ce_scale_reconcile_dimension_input()` — authority `percent` \| `level` |
| Chống lệch | Không lưu cặp lệch; canonical percent ghi đè trước upsert |
| `ce_input_mode` | `flexible` (default), `strict_level`, `strict_percent` (settings) |
| Justification | CE &lt; 10% hoặc &gt; 90% → bắt buộc `ce_justification_l/i` |
| `ce_source` | `manual_percent`, `mapped_from_level`, `calculated` (+ maturity/inferred) |
| UI | Badge nguồn, highlight `table-warning`, tooltip option, textarea giải trình |

**Upgrade:** `upgrade_from_20260603002` → DB `20260603-003`

---

## 13. Giới hạn / bước tiếp theo

- Chưa có trang admin UI riêng để sửa `ce_scale_json` / `ce_export_format` (có thể cập nhật trực tiếp bảng `settings`).
- Export báo cáo động cần gắn thêm cột gọi `ce_export_risk_summary()` nếu muốn hiện trên XLSX mặc định.
- Refresh script CE (multiselect mitigation) chưa rebuild dropdown level — cần mở rộng nếu dùng flow “chọn control trước save”.
