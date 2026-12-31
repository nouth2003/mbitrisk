# Cấu trúc trang Risk View — Tab Mitigation

Tài liệu mô tả **cấu trúc trang** `/management/view.php?code={RISK_CODE}#mitigation` — cách trang được ghép từ PHP partials, các tab chính, và **toàn bộ panel** trong tab **Mitigation Risk** (`#mitigation`).

> **Ví dụ URL:** `/management/view.php?code=DEV-1905#mitigation`  
> **Entry point:** `management/view.php`  
> **Partial chính:** `management/partials/viewhtml.php` → `details.php`  
> **Render mitigation:** `includes/display.php` → `view_mitigation_details()`

| Module | File | Vai trò |
|--------|------|---------|
| Routing | `management/view.php` | Resolve `?code=` → internal ID, load risk data |
| Layout | `management/partials/viewhtml.php` | Overview + tabs + accordion Comments/Audit |
| Tabs | `management/partials/details.php` | 4 tab: Details, Mitigation Risk, Treatment, Review |
| Mitigation view | `includes/display.php` | `view_mitigation_details()`, meta fields |
| Treatment UI | `includes/risk_treatment_ui.php` | Strategy banner (Mitigation), sub-tabs (Treatment) |
| CE UI | `includes/ce_mitigation_controls_ui.php` | Risk Flow Card, unified controls, intelligence panels |
| CE scoring | `includes/ce_risk_scoring.php` | `get_risk_scores()` cho các panel CE |
| V2 simulation API | `includes/api.php` | `POST /api/risk/simulate_v2` (read-only) |
| V2 analysis UI | `js/simplerisk/pages/risk_*_v2.js` | Scenario / Sensitivity / Optimizer |
| Custom fields | `includes/displayrisks.php` | `display_main_mitigation_fields_by_panel_view()` |
| Ownership | `includes/ce_ownership.php` | Owner/team lifecycle, `mitigation_to_team` persist |
| Lazy load | `includes/ce_hydration.php` | Defer summary/controls qua AJAX (view only) |
| Optimization | `modules/ce_optimizer/ce_optimizer_ui.php` | Control Optimization panel (Phase 3.2+) |
| Legacy optimization | `includes/ce_optimization_ui.php` | Recommend Controls panel (P6.2c, fallback) |
| Save (client) | `js/simplerisk/pages/risk.js` | `saveMitigation`, treatment composite save, team FormData |
| Treatment (client) | `js/simplerisk/pages/treatment_strategy.js` | Capabilities, strategy banner, link Mitigation → Treatment |

---

## 1. Luồng routing

```text
GET /management/view.php?code=DEV-1905#mitigation
    │
    ├─► validate_risk_code_format('DEV-1905')
    ├─► get_risk_by_code() → $_GET['id'] = risk_get_display_id(db_id)
    ├─► get_risk_by_id(), get_mitigation_by_id(), get_review_by_id()
    ├─► enforce_risk_access()
    └─► include partials/viewhtml.php
            ├─► overview.php
            └─► details.php  ← tab #mitigation nằm ở đây
```

Hash `#mitigation` được xử lý phía client (Bootstrap tabs + `ce_hydration.js`) để kích hoạt tab `tab_mitigation` → pane `#mitigation`.

**Quan trọng (CE hydration):** Server chỉ render đầy đủ nội dung tab active. Hash **không** gửi lên server — cần thêm query `tab=mitigation` để unified panel + Explain UI mount ngay khi load:

```text
/management/view.php?type=1&id={DISPLAY_ID}&tab=mitigation#mitigation
```

Ví dụ: `/management/view.php?type=1&id=6394&tab=mitigation#mitigation`

---

## 2. Cấu trúc tổng thể trang

```text
┌─────────────────────────────────────────────────────────────────┐
│  Header + Sidebar (render_header_and_sidebar)                   │
└─────────────────────────────────────────────────────────────────┘
┌─────────────────────────────────────────────────────────────────┐
│  OVERVIEW (overview.php)                                        │
│  ├─ view_top_table — ID, subject, status, scores, mitigation %  │
│  ├─ Accordion: Show Risk Scoring Details (score.php)            │
│  └─ Accordion: Show Risk Score Over Time (score-overtime.php)   │
└─────────────────────────────────────────────────────────────────┘
┌─────────────────────────────────────────────────────────────────┐
│  TABS CHÍNH (details.php)                                       │
│  [ Details ] [ Mitigation Risk ] [ Treatment ] [ Review ]         │
│  ┌───────────────────────────────────────────────────────────┐  │
│  │  #details | #mitigation | #target_risk | #review          │  │
│  └───────────────────────────────────────────────────────────┘  │
└─────────────────────────────────────────────────────────────────┘
┌─────────────────────────────────────────────────────────────────┐
│  ACCORDION DƯỚI CÙNG (viewhtml.php)                            │
│  ├─ Comments (#comments-accordion-body)                         │
│  └─ Audit Trail (#audit-trail-accordion-body)                   │
└─────────────────────────────────────────────────────────────────┘
┌─────────────────────────────────────────────────────────────────┐
│  Modal: AI Recommendations (#modal-ai-recommendations-risk)     │
└─────────────────────────────────────────────────────────────────┘
```

### 2.1 Bốn tab chính

| Tab ID | Nav link | Label (lang key) | Hàm render chính |
|--------|----------|------------------|------------------|
| `#details` | `tab_details` | `Details` | `view_risk_details()` / `edit_risk_details()` |
| `#mitigation` | `tab_mitigation` | `MitigationRisk` | `view_mitigation_details()` / `edit_mitigation_details()` |
| `#target_risk` | `tab_target_risk` | `Treatment` (lang `Treatment`, fallback `TargetRisk`) | `view_mitigation_target_details()` / `edit_mitigation_target_details()` |
| `#review` | `tab_review` | `Review` | `view_review_details()` / `edit_review_submission()` |

---

## 3. Tab `#mitigation` — cấu trúc panel

Tab Mitigation Risk hiển thị trạng thái **Current** (giảm thiểu hiện tại). Entry: `view_mitigation_details()` trong `includes/display.php`.

```text
#mitigation
│
├─► [Header] Mitigation Current + Re-assess Risk (nếu bật) + Edit Mitigation
│
├─► [Strategy banner — read-only]  ← khi CE unified + treatment schema ready
│       Strategy: {mitigate|avoid|transfer|accept} — {strategy message}
│       Link: "Managed in the {Treatment} tab" → #tab_target_risk
│       Hàm: risk_treatment_render_mitigation_strategy_banner()
│
├─► [CE Summary Top]  ← khi ce_ui_is_active() && ce_mitigation_unified_ui_enabled()
│   │
│   ├─► Risk Flow Card (ce_mitigation_render_risk_flow_card)
│   │       Header Inherent → Current + Explain Risk Calculation (full width, collapse)
│   │
│   ├─► Below Risk Flow Card (display_mitigation_tab_ce_below_risk_flow_card)
│   │   ├─ Current Mitigation Owner + Team + Date (CE card meta row)
│   │   ├─ Current Solution + Current L/I meta
│   │   ├─ Unified Controls Panel
│   │   └─ Risk Simulation / What-if Panel
│   │
│   └─► CE Intelligence Panels (.ce-intelligence-panels)
│       ├─ Degradation Warning
│       ├─ AI Assistant
│       ├─ P5 Risk Controls
│       ├─ Compliance Dashboard
│       ├─ SOA (Statement of Applicability)
│       ├─ Evidence Tracker
│       ├─ Risk Trend
│       └─ Recommend Controls (Optimization)
│
├─► [Mitigation Details]  ← khi customization_extra() bật
│   ├─ Mitigation Effort (top)
│   ├─ Left panel  (col-6)
│   ├─ Right panel (col-6)
│   ├─ Bottom panel (col-12)
│   └─ Hàng cuối: Planning Date / Planned Mitigation % | Security Req / Recommendations
│
└─► [Fallback]  ← khi CE unified UI tắt
    ├─ Current Solution + Current L/I + Mitigation %
    ├─ Mitigation Controls table + Control Effectiveness
    └─ Recommend Controls (Optimization) — nếu không dùng unified UI
```

---

## 4. Chi tiết từng panel (tab Mitigation)

### 4.1 Header tab

| Thành phần | Hàm / vị trí | Ghi chú |
|------------|--------------|---------|
| Tiêu đề | `risk_tab_title_row_begin('MitigationCurrent')` | Label: **Mitigation Current** |
| Re-assess Risk | `<button name="reassess_risk">` | Khi `risk_reassessment_ui_enabled()` |
| Nút Edit | `<button name="edit_mitigation">` | Chỉ khi `has_permission('plan_mitigations')` và không phải `risk_mgmt_viewer` |

### 4.1b Strategy banner (read-only)

**Hàm:** `risk_treatment_render_mitigation_strategy_banner()` — `includes/risk_treatment_ui.php`

| Điều kiện | Mô tả |
|-----------|--------|
| CE unified UI | `ce_ui_is_active()` && `ce_mitigation_unified_ui_enabled()` |
| Schema | `risk_treatment_subtabs_enabled()` (`treatment_strategy` column exists) |
| Vị trí | Ngay dưới header, trước Risk Flow Card |

Banner dùng chung markup với tab Treatment (`.treatment-strategy-banner`). **Không** có form chọn strategy trên tab này — chỉnh strategy tại tab **Treatment** → sub-tab **Strategy**.

**JS:** Click `.treatment-strategy-goto-treatment-tab` → `$('#tab_target_risk').tab('show')` (`treatment_strategy.js`).

### 4.1c Hybrid LI import indicators

Khi risk được import ở chế độ **LI-based** (`risk_mode = RISK_BASED`, `calculation_method = LI_BASED`):

| Thành phần | Hàm | Vị trí |
|------------|-----|--------|
| Badge **LI-Based (Imported)** | `risk_import_mode_render_badge()` | Header / score badge (`.badge.bg-info`) |
| Cảnh báo CE inactive | `risk_import_hybrid_render_ce_inactive_notice()` | Tab Mitigation (view + edit), class `.import-hybrid-ce-notice` |
| Nút Convert to CE-based | `risk_import_mode_render_convert_form()` | Form POST tách rời → `management/convert_import_risk.php` |

**Ý nghĩa:** Điểm hiện tại / mục tiêu lấy từ L/I đã import (`manual_override_* = 1`); CE panel có thể hiển thị nhưng **không điều khiển điểm** cho đến khi convert.

> Chi tiết import, validation, CLI: [HYBRID_LI_IMPORT.md](./HYBRID_LI_IMPORT.md)

### 4.2 Risk Flow Card

**Hàm:** `ce_mitigation_render_risk_flow_card()` — `includes/ce_mitigation_controls_ui.php`

Card gồm **header tóm tắt** và **một panel Explain full width** (`.risk-flow-card__split > .col-12`). Không còn 3 cột split (Current risk L/I, Current control effectiveness, Explain).

| Thành phần | Mô tả |
|------------|-------|
| From pill | **Inherent Risk** (mitigation) hoặc **Current Risk** (treatment target) — score + level, màu theo matrix |
| To pill | **Current Risk** (mitigation) hoặc **Target Risk** (treatment target) |
| Control count badge | Số controls liên kết (`mitigation-ce-val-count`) |
| Mini bar | So sánh trực quan From → To (1–25) |
| Subline | L: from → to \| I: from → to \| Δ Score (đọc nhanh L/I và chênh lệch điểm) |
| Explain panel | `ce_render_risk_explain_panel()` — **full width**, collapse mặc định |
| Risk Assessment Summary | `ce_render_risk_assessment_summary()` — dashboard đầu Explain: 2 card Inherent/Current, 4 KPI, bảng so sánh |
| Explain detail (bên dưới) | V2 trace, inherent/current/planned/target, control contribution, decision support — giữ nguyên |

**V2 Explain + Analysis UI (2026-07)** — khi `score_explain` có trong payload V2, expand Explain panel sẽ mount thêm (client-side, pure renderer):

| Thành phần | Host CSS | Mô tả |
|------------|----------|--------|
| V2 score explain | `.v2-score-explain-ui` | Current/Target toggle, impact flow, score breakdown |
| Scenario comparison | `.v2-scenario-compare-host` | So sánh Base vs simulation columns (`simulate_v2`) |
| Sensitivity analysis | `.v2-sensitivity-host` | Tornado chart + ranking (one-factor-at-a-time) |
| Risk Optimizer | `.v2-optimizer-host` | Gợi ý action giảm score (`simulate_v2`) |

Payload cached embed: `<script class="v2-risk-scores-payload">` trong explain body. Mount: `afterSaveRiskScores()` (load trang + sau save CE).

> Chi tiết API, overrides, troubleshooting: [V2_SIMULATION_API_AND_ANALYSIS_UI.md](./V2_SIMULATION_API_AND_ANALYSIS_UI.md)

**Đã bỏ khỏi card (2026-07):**

| Thành phần cũ | Lý do |
|---------------|-------|
| Cột **Current risk** (`ce_mitigation_render_risk_flow_lia_panel`) | Trùng L/I trong subline và Explain |
| Cột **Current control effectiveness** (`.risk-flow-card__controls`, top controls) | CE aggregate / top controls nằm trong Explain |

Chi tiết CE per-control vẫn ở **Unified Controls Panel** (§4.5) bên dưới card.

**Wrapper CSS:** `.mitigation-ce-summary-top` — `data-ce-panel-id` theo risk. Explain inline: `.risk-flow-explain-panel`, toggle `.risk-flow-explain-toggle`.

### 4.3 Current Mitigation Owner / Team / Date (dưới Risk Flow Card)

**Hàm:** `display_current_mitigation_meta_view()` / `display_current_mitigation_meta_edit()` — `includes/display.php` → `displayrisks.php`

| Field | POST name | Element ID | Widget |
|-------|-----------|------------|--------|
| Current Mitigation Owner | `current_mitigation_owner` | `#current_mitigation_owner` | `create_dropdown('enabled_users', …)` |
| Current Mitigation Team | `current_mitigation_team` | `#current_mitigation_team` | `render_team_select_grouped_html()` — **single select** |
| Mitigation Date | `mitigation_date` | `#mitigation_date` | Read-only (edit) |

**Wrapper CSS:** `.mitigation-current-meta`, `.current-mitigation-meta`

**Lưu DB:** Owner → cột `mitigations.current_mitigation_owner`. Team → bảng junction `mitigation_to_team` với `lifecycle_stage = 'current'` (không phải cột trên `mitigations`).

**JS init:** `initMitigationOwnershipFields()` → `renderCurrentMitigationOwnerDropdown()` / `renderCurrentMitigationTeamDropdown()` (trong `callbackAfterRefreshTab`).

### 4.4 Current Solution meta (dưới Owner/Team row)

**Hàm:** `display_mitigation_current_risk_meta_view()` — `includes/display.php`

| Field | Lang key |
|-------|----------|
| Current Solution | `CurrentSolution` |
| Current Likelihood | `CurrentLikelihood` *(ẩn khi CE UI active)* |
| Current Impact | `CurrentImpact` *(ẩn khi CE UI active)* |
| Mitigation Percent | `MitigationPercent` |

**Wrapper CSS:** `.mitigation-current-meta`, `.mitigation-tab-solution`

### 4.5 Unified Controls Panel

**Hàm:** `display_mitigation_unified_controls_panel()` — `includes/ce_mitigation_controls_ui.php`

| Thành phần | Mô tả |
|------------|-------|
| Panel wrapper | `#mitigation-ce-unified-r{risk_id}` — class `.mitigation-ce-unified-panel` |
| Bảng controls | DE, CE (L/I), effective CE, trạng thái `current` |
| Drift warning | `display_ce_drift_warning_panel()` — khi có drift (view mode) |
| Import CE actions | Nút import/sync CE từ thư viện |

**Data attributes:** `data-risk-id`, `data-mode`, `data-ce-status="current"`, `data-tab-context="mitigation"`

### 4.5b Control Optimization (Phase 3.2+)

**Hàm:** `display_ce_optimizer_panel()` — label: **Control Optimization** (`CEOptimizerPanelTitle`)

| Thành phần | Mô tả |
|------------|-------|
| Impact columns | ΔR, Cost, ROI, Interaction, Sandbox toggle trong bảng controls |
| Budget + constraints | Slider, max controls, deps/exclusions/group caps |
| Optimize Portfolio | `POST /api/optimizer/optimize` |
| Explore Trade-offs | Pareto frontier — `GET /api/optimizer/frontier` |
| What-if Sandbox | Toggle controls → `POST /api/optimizer/simulate` (debounced) |
| Last decision | `GET /api/optimizer/decision-log` |
| Cross-Risk Portfolio | `POST /api/optimizer/global` |

**Wrapper:** `#ce-optimizer-panel-v32`  
**JS:** `js/simplerisk/pages/ce_optimizer.js`  
**Chi tiết:** [CE_CONTROL_OPTIMIZER.md](./CE_CONTROL_OPTIMIZER.md)

### 4.6 Risk Simulation (What-if)

**Hàm:** `ce_render_whatif_panel()` — label: **Risk Simulation** (`SimulationPanel`)

| Thành phần | Mô tả |
|------------|-------|
| Sliders CE L/I | Điều chỉnh CE để xem score thay đổi |
| Presets | Các kịch bản từ `decision_intelligence` |
| Appetite threshold | Ngưỡng risk appetite |

**Wrapper CSS:** `.mitigation-whatif-below-panel`

### 4.7 CE Intelligence Panels

**Container:** `.ce-intelligence-panels` — render trong `display_mitigation_ce_summary_top()` khi `get_risk_scores()` thành công.

| # | Panel | Hàm | Điều kiện hiển thị |
|---|-------|-----|-------------------|
| 1 | Degradation Warning | `ce_render_degradation_warning_panel()` | Target > Current (thường ở Target tab; mitigation tab ít gặp) |
| 2 | AI Assistant | `ce_render_ai_assistant_panel()` | Luôn (khi có scores) |
| 3 | P5 Risk Controls | `ce_render_p5_risk_controls_panel()` | Luôn |
| 4 | Compliance Dashboard | `ce_render_compliance_dashboard_panel()` | Luôn |
| 5 | SOA | `ce_render_soa_panel()` | Luôn |
| 6 | Evidence Tracker | `ce_render_evidence_tracker_panel()` | Luôn |
| 7 | Risk Trend | `ce_render_risk_trend_panel()` | Luôn |
| 8 | Control Optimization | `display_ce_optimizer_panel()` | Chỉ **view mode**, tab mitigation, unified UI |
| 8b | Recommend Controls (legacy) | `display_ce_optimization_panel()` | Fallback khi không dùng unified UI |

### 4.8 Mitigation Details (Customization extra)

Khi `customization_extra()` bật, các field mitigation được phân bố theo template group (`template_group_id`) qua `display_main_mitigation_fields_by_panel_view()`.

**Layout panel:**

| Panel | CSS class | Cột | Field có thể chứa |
|-------|-----------|-----|-------------------|
| Top | `top-panel` | col-12 | Mitigation Effort (render riêng phía trên) |
| Left | `left-panel` | col-6 | MitigationDate, PlanningStrategy, Owner, Team, Cost… |
| Right | `right-panel` | col-6 | Field template gán `panel_name = right` |
| Bottom | `bottom-panel` | col-12 | Field template gán `panel_name = bottom` |

**Field cố định (tab_index = 2):**

| Field name | Hàm hiển thị |
|------------|--------------|
| `MitigationDate` | `display_mitigation_submission_date_view()` |
| `MitigationPlanning` | `display_mitigation_planning_date_view()` |
| `PlanningStrategy` | `display_mitigation_planning_strategy_view()` |
| `MitigationEffort` | `display_mitigation_effort_view()` |
| `MitigationCost` | `display_mitigation_cost_view()` |
| `MitigationOwner` | `display_mitigation_owner_view()` |
| `MitigationTeam` | `display_mitigation_team_view()` |
| `MitigationPercent` | `display_mitigation_percent_view()` |
| `PlannedMitigationPercent` | `display_planned_mitigation_percent_view()` |
| `CurrentSolution` | `display_current_solution_view()` |
| `SecurityRequirements` | `display_security_requirements_view()` |
| `SecurityRecommendations` | `display_security_recommendations_view()` |
| `MitigationSupportingDocumentation` | `display_supporting_documentation_view()` |
| `MitigationControlsList` | `print_mitigation_controls_table()` |
| `AcceptMitigation` | `display_accept_mitigation_view()` |

**Hàng cuối (sau hr):**

- Trái: Planning Date, Planned Mitigation Percent  
- Phải: Security Requirements, Security Recommendations  

**Section wrapper (CE unified):** `.mitigation-section-details` — tiêu đề **Mitigation Details**

### 4.9 Fallback (CE UI tắt)

Khi `!ce_ui_is_active()` hoặc `!ce_mitigation_unified_ui_enabled()`:

| Thành phần | Hàm |
|------------|-----|
| Current meta | `display_mitigation_current_risk_meta_view()` — hiện cả L/I |
| Controls table | `print_mitigation_controls_table()` trong `display_mitigation_tab_ce_footer()` |
| Control Effectiveness | `display_control_effectiveness_section()` |
| Optimization | `display_ce_optimization_panel()` — footer, không unified (legacy P6.2c) |

---

## 5. Lazy hydration (CE)

Một số section có thể **defer** qua AJAX khi `ce_hydration_should_defer_section()` trả về true (light render bật cho `view.php` hoặc AJAX `editdetails`):

| Section key | Nội dung hydrate | Ghi chú |
|-------------|------------------|---------|
| `summary` | Risk Flow Card + **below-card** (Owner/Team, Current Solution, Unified Controls, What-if) + intelligence panels | Callback: `ce_hydration_mitigation_after_risk_flow_card_callback()` |
| `controls` | Footer CE (khi không dùng unified UI) | Unified controls nằm trong summary below-card |

**Quan trọng — chế độ Edit:** Khi `mode = 'edit'`, hydration **không defer** summary/controls. Meta fields (Owner, Team, Solution…) phải có trong HTML ban đầu để `form` POST và save hoạt động đúng.

**API:** `GET /api/management/risk/ce/hydrate-panel?section=summary&tab=mitigation&mode=view`

Client-side: `js/simplerisk/pages/ce_hydration.js` — `ceHydrationRun()` hydrate placeholder theo thứ tự summary → controls; `#mitigation` hash kích hoạt tab qua `activateTabFromHash()`.

---

## 6. Chế độ Edit & Save

Kích hoạt khi:
- POST `edit_mitigation`, hoặc
- GET `?action=editmitigation` (AJAX `editdetails`)

**Hàm:** `edit_mitigation_details()` — form `name="mitigation"` trong `details.php`.

| Hành động | API | JS |
|-----------|-----|-----|
| Save Mitigation | `POST /api/management/risk/saveMitigation?id={risk_id}` | `updateMitigation()` trong `risk.js` |
| Save Treatment (composite) | `POST …/treatment/saveStrategy` → `saveTarget` → `saveControls` | `saveTreatmentComposite()` / `updateTargetRisk()` trong `risk.js` |
| Save Treatment meta only | `saveStrategy` + `saveTarget` (skip controls) | `saveTargetRiskMetaSilent()` / `saveTreatmentMetaSilent()` |

**Deprecated:** `POST /api/management/risk/saveTargetRisk` → HTTP 410. Xem [TREATMENT_STRATEGY_CONTRACT.md](./TREATMENT_STRATEGY_CONTRACT.md).

**Team trong FormData:** `forceLifecycleTeamToFormData()` đọc select trong tab pane (`#mitigation` / `#target_risk`), không chỉ trong `form` — tránh mất giá trị khi layout CE đặt meta adjacent form.

Sau edit, `callbackAfterRefreshTab(tabContainer, 1)` re-init multiselect, datepicker, ownership dropdowns.

---

## 7. Tab Treatment (`#target_risk`) — cấu trúc panel

Entry: `view_mitigation_target_details()` / `edit_mitigation_target_details()` — form `name="target_risk"`.

Khi CE unified + treatment schema ready, tab render qua `risk_treatment_render_unified_tab()` với **3 sub-tab**:

```text
#target_risk
│
├─► [Strategy banner]  (read/write context — cùng component với Mitigation banner)
│
├─► Sub-tabs: [ Strategy ] [ Target Risk ] [ Controls ]
│   │
│   ├─► #treatment-strategy
│   │       treatment_strategy (mitigate|avoid|transfer|accept), status, owner, due date
│   │       transfer party / accept justification (theo strategy)
│   │       Target Solution + Target Plan meta
│   │
│   ├─► #treatment-target
│   │       Risk Flow Card (Current → Target) — cùng layout Explain full width
│   │       Target planning panel (target L/I — ẩn/khóa theo strategy)
│   │
│   └─► #treatment-controls  (ẩn khi strategy ≠ mitigate)
│           Planned CE unified panel, lifecycle workflow, supplementary plan panels
│
└─► [Fallback]  ← khi sub-tabs tắt: layout Target Risk cũ (planning strategy dropdown, CE panels)
```

**Capabilities:** `GET /api/management/risk/treatment/capabilities?risk_id=` — điều khiển hiển thị Controls tab, target L/I, banner message (`treatment_strategy.js`).

### 7.1 Meta fields (Treatment tab)

| Field | POST name | Ghi chú |
|-------|-----------|---------|
| Treatment strategy | `treatment_strategy` | **Authority** — `mitigations.treatment_strategy` |
| Planning Strategy (legacy) | `planning_strategy` | Dropdown cũ; không điều khiển guard/scoring |
| Target Mitigation Owner | `target_mitigation_owner` | |
| Target Mitigation Team | `target_mitigation_team` | `#target_mitigation_team` |
| Target Solution | `security_recommendations` | textarea |
| Target Plan | `security_requirements` | textarea |
| Treatment status | `treatment_status` | draft / planned / in_progress / completed / cancelled |

**Lưu DB:** Owner → `mitigations.target_mitigation_owner`. Team → `mitigation_to_team` với `lifecycle_stage = 'target'`.

**P6.8:** Khi `ce_target_ce_proposal_workflow_enabled = 1`, save Treatment vẫn lưu meta; CE planned đi qua proposal workflow (xem [CE_OWNERSHIP_AND_SAVE_TROUBLESHOOTING.md](./CE_OWNERSHIP_AND_SAVE_TROUBLESHOOTING.md)).

**Contract:** [TREATMENT_STRATEGY_CONTRACT.md](./TREATMENT_STRATEGY_CONTRACT.md)

---

## 8. So sánh nhanh: Mitigation vs Treatment tab

| Khía cạnh | `#mitigation` (Current) | `#target_risk` (Treatment / Target) |
|-----------|---------------------------|-------------------------------------|
| Tiêu đề tab | Mitigation Current | Treatment (sub-tab Target Risk: **Target Risk**) |
| Strategy UI | Banner **read-only** + link sang Treatment | Sub-tab **Strategy** (chỉnh `treatment_strategy`) |
| Risk Flow | Inherent → **Current** + Explain (full width) | **Current** → Target + Explain (full width) |
| CE status | `current` | `planned` |
| Controls | `status = current` | `status = planned` (sub-tab Controls, mitigate only) |
| Meta fields | Current Owner/Team, Current Solution, Current L/I | Strategy, Target Owner/Team, Target Solution/Plan, treatment status |
| Team DB stage | `mitigation_to_team.lifecycle_stage = 'current'` | `mitigation_to_team.lifecycle_stage = 'target'` |
| Panel bổ sung | — | Lifecycle workflow, Implementation Plan, Recommendations |
| Summary top | `display_mitigation_ce_summary_top()` | `display_target_tab_ce_summary_top()` (trong sub-tab Target) |

---

## 9. File tham chiếu nhanh

```text
management/
├── view.php                          # Entry, routing ?code=
└── partials/
    ├── viewhtml.php                  # Overview + details + accordion
    ├── overview.php                  # Top table + score accordions
    └── details.php                   # 4 tabs (#mitigation tại đây)

includes/
├── display.php                       # view/edit mitigation + treatment tab
├── risk_treatment_ui.php             # Strategy banner, Treatment sub-tabs
├── risk_treatment_strategy.php       # Strategy engine + capabilities
├── risk_treatment_api.php            # saveStrategy / saveTarget / saveControls
├── risk_strategy_guard.php           # Write guards + DB triggers
├── risk_import_li_hybrid.php         # Hybrid LI import validation + CE conversion
├── risk_import_mode.php              # Import mode badge, convert form, stored L/I scores
├── displayrisks.php                  # display_main_mitigation_fields_by_panel_*
├── ce_mitigation_controls_ui.php     # Risk Flow Card, unified panel, intelligence
├── ce_risk_scoring.php               # get_risk_scores()
├── modules/ce_optimizer/             # Phase 3 ΔR optimizer (core, API, UI)
│   ├── ce_optimizer_ui.php           # display_ce_optimizer_panel()
│   └── ce_optimizer_api.php          # REST handlers
├── ce_optimization_ui.php            # Legacy Recommend Controls (P6.2c)
├── ce_ownership.php                  # Owner/team lifecycle, mitigation_to_team save
├── ce_hydration.php                  # Lazy-load sections (view only)
└── ce_risk_scoring_ui.php            # ce_ui_is_active()

js/simplerisk/pages/
├── risk.js                           # Save Mitigation / Treatment composite
├── mitigation_ce.js                  # CE unified table, V2ExplainRenderer, analysis mount
├── ce_optimizer.js                   # Phase 3 optimizer UI (impact, simulate, frontier)
├── risk_scenarios_v2.js              # Scenario comparison UI
├── risk_sensitivity_v2.js            # Sensitivity tornado UI
├── risk_optimizer_v2.js              # Risk optimizer UI
├── treatment_strategy.js             # Capabilities, banner, Mitigation → Treatment link
├── ce_hydration.js                   # Hash routing + AJAX hydrate
└── ce_panel_audit.js                 # Panel audit markers

tests/
├── ce_optimizer_engine_test.php      # Phase 3 core validation
├── ce_optimizer_interaction_test.php # Phase 3.1 interactions
├── ce_optimizer_explain_test.php     # Phase 3.2 explain layer
├── ce_optimizer_ui_test.php          # Phase 3.2 UI/engine consistency
├── ce_optimizer_phase33_test.php     # Phase 3.3 frontier, log, global
├── ce_ownership_team_test.php        # Team POST resolve + DB hydrate smoke test
├── risk_treatment_strategy_test.php  # Strategy behavior scenarios
└── risk_treatment_governance_test.php # Permissions, strict mode, concurrency
```

---

## 10. Changelog (Risk Flow Card)

| Ngày | Thay đổi |
|------|----------|
| 2026-07-07 | UX | Bỏ 2 cột split Current risk / Current control effectiveness; Explain full width (`col-12`) |
| 2026-07-07 | UX | Explain panel: thêm **Risk Assessment Summary** dashboard (2 card + KPI + bảng) phía trên nội dung chi tiết |
| 2026-07-13 | Phase 3.2 | Control Optimization panel (`display_ce_optimizer_panel`), impact columns, `ce_optimizer.js` |
| 2026-07-13 | Phase 3.3 | Pareto frontier, decision log, cross-risk global optimizer — xem [CE_CONTROL_OPTIMIZER.md](./CE_CONTROL_OPTIMIZER.md) |

---

## 11. Liên kết tài liệu liên quan

- [HYBRID_LI_IMPORT.md](./HYBRID_LI_IMPORT.md) — Import L/I without CE, strategy validation, conversion CLI
- [TREATMENT_STRATEGY_CONTRACT.md](./TREATMENT_STRATEGY_CONTRACT.md) — Strategy matrix, API, guards, audit, settings
- [CE_OWNERSHIP_AND_SAVE_TROUBLESHOOTING.md](./CE_OWNERSHIP_AND_SAVE_TROUBLESHOOTING.md) — Validation, save flow, lỗi team không lưu
- [CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md](./CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md) — Công thức Inherent / Current / Target
- [CE_RISK_CALCULATION_FLOW.md](./CE_RISK_CALCULATION_FLOW.md) — Luồng tính CE chi tiết
- [CONTROL_LIFECYCLE_AND_LAYERED_RISK.md](./CONTROL_LIFECYCLE_AND_LAYERED_RISK.md) — Lifecycle controls (current vs planned)
- [ADVANCED_RISK_INTELLIGENCE.md](./ADVANCED_RISK_INTELLIGENCE.md) — Intelligence panels (P5, compliance, SOA…)
- [CE_CONTROL_OPTIMIZER.md](./CE_CONTROL_OPTIMIZER.md) — Phase 3 ΔR optimizer: API, UI, frontier, decision log, global
- [V2_SIMULATION_API_AND_ANALYSIS_UI.md](./V2_SIMULATION_API_AND_ANALYSIS_UI.md) — `simulate_v2` API, Scenario/Sensitivity/Optimizer UI
