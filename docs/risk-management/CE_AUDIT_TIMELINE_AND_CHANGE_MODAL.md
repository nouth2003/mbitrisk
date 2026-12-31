# CE Audit Timeline & Change Modal — Mitigation / Target Risk

**System:** SimpleRisk (mbrisk customized)  
**Scope:** Tab Mitigation Risk và Target Risk — panel edit control effectiveness, audit timeline, popup governed CE change  
**Status date:** 2026-06-12  
**Related:** [CE_CHANGE_CONTROL_P66.md](./CE_CHANGE_CONTROL_P66.md), [RISK_VIEW_MITIGATION_TAB.md](./RISK_VIEW_MITIGATION_TAB.md), [CE_GOVERNANCE.md](./CE_GOVERNANCE.md)

---

## Tóm tắt

| Tính năng | Mitigation (`current`) | Target Risk (`planned`) |
|-----------|------------------------|-------------------------|
| Panel editor (collapse) | ✅ `.risk-flow-editor-wrap` | ✅ (P6.2 parity) |
| Bảng CE L/I — % + dropdown mức | ✅ | ✅ |
| Popup `#ceChangeModal` (reason / basis / evidence) | ✅ | ✅ (shared JS) |
| CE L/I trong modal — % + dropdown mức | ✅ | ✅ |
| Risk-level audit timeline | ✅ `status_context=current` | ✅ `status_context=target` |
| Cột Control / User — tên thay vì ID | ✅ | ✅ |
| Sắp xếp mới nhất trên cùng | ✅ | ✅ |

---

## 1. Vị trí trên trang

```text
Tab Mitigation (#mitigation) — Edit mode
└── display_mitigation_unified_controls_panel()
    └── ce_mitigation_unified_panel_render_controls_table()
        ├── .risk-flow-editor-wrap  (toggle "Edit control effectiveness")
        ├── Bảng mitigation-ce-unified-table
        └── ce_governance_render_risk_audit_panel(..., 'current')

Tab Target Risk (#target_risk) — Edit mode
└── display_target_unified_controls_panel()
    └── ce_target_render_planning_controls_table()
        ├── .risk-flow-editor-wrap  (toggle "Edit planned control effectiveness")
        ├── Bảng ce-target-planning-table (+ layers Current / Target)
        └── ce_governance_render_risk_audit_panel(..., 'target')
```

**Scripts (một lần / page):** `management/partials/viewhtml.php` → `display_mitigation_ce_unified_script()`  
→ `mitigation_ce.js`, `ce_governance_emit_change_modal_once()` → `#ceChangeModal`

Modal **không** render bên trong panel hydration (tránh nested modal / pointer-events). Chỉ mount từ `viewhtml.php`; JS `ensureCeChangeModalMount()` di chuyển modal lên `document.body`.

---

## 2. Bảng CE change audit timeline

### 2.1 Hành vi UI

- Panel card **collapsed mặc định** (Bootstrap collapse).
- Badge hiển thị số entry.
- Bảng cuộn ngang khi rộng vượt panel (`.ce-audit-timeline-scroll`).
- Font chữ bảng: **11px** (`th` / `td`).

### 2.2 Thứ tự cột

| # | Cột | Ghi chú |
|---|-----|---------|
| 1 | Control | Tên control (`control_number` + `short_name`) |
| 2 | CE (L) | `old → new` % |
| 3 | CE (I) | `old → new` % |
| 4 | Reason | Từ `ce_change_reasons` |
| 5 | Basis (K) | `basis_likelihood` |
| 6 | Basis (T) | `basis_impact` |
| 7 | Evidence | Rộng bằng cột Control (~14rem), link URL |
| 8 | User | Tên user (`user.name`) |
| 9 | Date | `changed_at` — cột cuối |

### 2.3 Sắp xếp

- SQL: `ORDER BY changed_at DESC, log_id DESC` (hoặc `l.id DESC` fallback).
- PHP: `ce_audit_timeline_sort_entries()` sau enrich — đảm bảo mới nhất trên cùng.

### 2.4 Lọc theo tab

| Tab | Tham số | Filter `ce_change_log.status_context` |
|-----|---------|--------------------------------------|
| Mitigation | `'current'` | `current` hoặc NULL / rỗng (legacy) |
| Target Risk | `'target'` | Chỉ `target` |

Hàm: `ce_audit_timeline_for_risk($internal_risk_id, $limit, ?$status_context)`  
Render: `ce_governance_render_risk_audit_panel($internal_id, $risk_display_id, ?$status_context)`

### 2.5 Enrich dữ liệu hiển thị

| Field API/UI | Nguồn |
|--------------|-------|
| `control_label` | `get_framework_controls()` batch — format giống bảng CE |
| `changed_by_name` | Batch query `user` (`value` → `name`) |

Helpers: `ce_audit_timeline_enrich_entries()`, `ce_governance_control_display_label()`, `ce_audit_timeline_user_labels()`.

### 2.6 Nguồn dữ liệu

1. **`ce_audit_view`** (nếu tồn tại) — migration `20260706-001`
2. Fallback: JOIN trực tiếp `ce_change_log` + `ce_change_reasons` + optional `ce_change_requests`

API: `GET /api/management/risk/ce/audit-timeline?id={display_risk_id}` → `listCeAuditTimelineApi()`

---

## 3. Popup `#ceChangeModal` (Sprint F.1)

### 3.1 Khi nào mở

`mitigation_ce.js` — sau debounce input CE, nếu:

- `ceChangeUsesModal()` = true (modal + `CE_CHANGE_REASONS` có trên page)
- `rowCeDirty($tr)` — giá trị L/I khác `data-ce-committed-l/i`

Flow: intercept save → modal → validate → `postCeSave()` với reason / basis / evidence.

### 3.2 Trường trong modal

| Trường | ID / class | Bắt buộc |
|--------|------------|----------|
| CE (L) | `#ce-change-modal-l` + `#ce-change-modal-level-l` | — |
| CE (I) | `#ce-change-modal-i` + `#ce-change-modal-level-i` | — |
| Reason | `#ce-change-modal-reason` | ✅ |
| Basis (K) | `#ce-change-modal-basis-l` | Theo reason (`requires_basis`) |
| Basis (T) | `#ce-change-modal-basis-i` | Theo reason |
| Evidence URL | `#ce-change-modal-evidence` | Theo reason (`requires_evidence`) |

**CE L/I trong modal** dùng cùng pattern bảng control:

- Input % + `<select>` mức CE (`ce_ui_level_select_options()`)
- Chọn mức → midpoint % từ `MITIGATION_CE_SCALE`
- Nhập % → sync mức qua `ceLevelFromPercent()`
- Hidden `#ce-change-modal-authority-l/i` (`percent` | `level`)

### 3.3 Save payload (bổ sung governance)

```javascript
{
  ce_l_percent, ce_i_percent,
  ce_level_l, ce_level_i,
  authority_l, authority_i,
  reason_id, evidence_url,
  basis_likelihood, basis_impact
}
```

Backend: `POST …/ce/save-control` → `ce_mitigation_save_control_ce()` → `ce_log_change()` (append-only).

---

## 4. Bảng control — CE (L) / CE (I)

### Mitigation row (`ce_mitigation_render_table_row`)

```html
<div class="d-flex … mitigation-ce-ce-edit-l">
  <input class="mitigation-ce-input mitigation-ce-input-l" … />
  <select class="mitigation-ce-level-select mitigation-ce-level-l">…</select>
</div>
<input type="hidden" class="mitigation-ce-authority-l" value="percent" />
```

### Target row (`ce_target_render_planning_table_row`)

- Cùng class/input/select cho hàng **Target (editable)**.
- Hàng **Current (locked)** — chỉ hiển thị read-only.
- `name='ce_planned[{id}][effectiveness_likelihood|impact]'` cho form target risk.

JS chung: `.mitigation-ce-level-select` change → set % + `authority=level`; `.mitigation-ce-input` input → sync level + `authority=percent`.

---

## 5. File tham chiếu

| File | Vai trò |
|------|---------|
| `includes/ce_governance.php` | Audit timeline, enrich, sort, modal HTML, change fields expand |
| `includes/ce_mitigation_controls_ui.php` | Mitigation panel, table row, CSS audit timeline, script bundle |
| `includes/ce_target_planning_controls.php` | Target panel parity (editor wrap, level select, audit) |
| `includes/ce_change_control.php` | `ce_log_change()`, `status_context` mapping |
| `js/simplerisk/pages/mitigation_ce.js` | Save, modal, level sync, committed row tracking |
| `management/partials/viewhtml.php` | Load scripts + modal once |
| `includes/upgrade.php` | Migration `20260706-001` — basis columns, `ce_audit_view` |

### Hàm PHP chính

```text
ce_governance_render_risk_audit_panel()
ce_audit_timeline_for_risk()
ce_audit_timeline_enrich_entries()
ce_governance_emit_change_modal_once()
ce_ui_level_select_options()
ce_target_render_planning_controls_table()
ce_mitigation_unified_panel_render_controls_table()
```

---

## 6. CSS classes (audit timeline)

```css
.ce-audit-timeline-panel          /* card wrapper */
.ce-audit-timeline-toggle         /* collapsed header */
.ce-audit-timeline-scroll         /* overflow-x: auto */
.ce-audit-timeline-table          /* min-width, table-layout: fixed */
.ce-audit-col-control / -evidence /* width 14rem */
.ce-audit-col-ce / -reason / …    /* column widths */
```

Định nghĩa trong `ce_mitigation_unified_assets_emit_once()` — áp dụng cả hai tab (assets emit once).

---

## 7. Khác biệt cố ý — Target vs Mitigation

Target Risk **giữ** các panel riêng:

- Layers Current (locked) / Target (planned)
- Cột Contribution, Δ risk, Impact, Remove
- P6.1b Target Preview, lifecycle proposals, implementation plan

Target Risk **không** có (Mitigation-only):

- Import CE from Maturity
- Drift warning panel
- What-if simulation
- CE optimization panel (summary view)

---

## 8. Kiểm tra nhanh

1. **Mitigation → Edit** — đổi CE (L) bằng dropdown mức → modal reason/basis → Save → audit timeline có dòng mới (tab current).
2. **Target Risk → Edit** — đổi CE trên hàng Target → modal tương tự → timeline target (không lẫn dòng mitigation current).
3. Audit timeline — Control/User hiển thị tên; Date cột cuối; scroll ngang nếu Evidence dài.
4. Reload page — modal vẫn click được (single `#ceChangeModal` on `body`).

---

## 9. Lang keys (gợi ý bổ sung `lang.vi.php`)

| Key | Default EN |
|-----|------------|
| `CEAuditTimeline` | CE change audit timeline |
| `CEAuditTimelineTarget` | Target CE change audit timeline |
| `CEAuditTimelineToggleHint` | Click to expand audit history |
| `CEAuditTimelineEmpty` | No CE changes recorded yet. |
| `CEChangeModalTitle` | Change control effectiveness |
| `CEBasisLikelihoodShort` | Basis (K) |
| `CEBasisImpactShort` | Basis (T) |
| `RiskFlowEditorTogglePlanned` | Edit planned control effectiveness |
