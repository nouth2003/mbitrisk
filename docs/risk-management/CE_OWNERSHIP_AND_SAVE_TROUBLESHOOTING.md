# CE Ownership & Save — Troubleshooting

Tài liệu mô tả mô hình **ownership lifecycle** (Current vs Target), các rule validation khi save, và cách xử lý lỗi thường gặp trên tab **Mitigation Risk** / **Treatment** (`#target_risk`).

> **Liên quan:** [RISK_VIEW_MITIGATION_TAB.md](./RISK_VIEW_MITIGATION_TAB.md), [TREATMENT_STRATEGY_CONTRACT.md](./TREATMENT_STRATEGY_CONTRACT.md), migration `020_ownership_lifecycle_separation.sql`, `021_ce_target_proposal_workflow.sql`

---

## 1. Mô hình ownership

| Layer | Field owner | Field team | Lifecycle stage |
|-------|-------------|------------|-----------------|
| Risk | `owner` | `team_id` | — |
| Current mitigation | `current_mitigation_owner` | `current_mitigation_team` | `current` |
| Target mitigation | `target_mitigation_owner` | `target_mitigation_team` | `target` |
| Control catalog | `control_owner` | — | — |

**Deprecated (Phase 9 — không gửi qua POST):**

- `mitigation_owner` → dùng `current_mitigation_owner` hoặc `target_mitigation_owner`
- `mitigation_team` → dùng `current_mitigation_team` hoặc `target_mitigation_team`

### 1.1 Lưu trữ database (quan trọng)

mbrisk **không** dùng bảng `risk_mitigation` hay cột `current_mitigation_team` / `target_mitigation_team` trên `mitigations`.

| Dữ liệu | Bảng / cột |
|---------|------------|
| Current owner | `mitigations.current_mitigation_owner` → `user.value` |
| Target owner | `mitigations.target_mitigation_owner` → `user.value` |
| Current team | `mitigation_to_team` WHERE `lifecycle_stage = 'current'` |
| Target team | `mitigation_to_team` WHERE `lifecycle_stage = 'target'` |

```sql
-- Schema junction (migration 020)
SHOW COLUMNS FROM mitigation_to_team;
-- mitigation_id, team_id, lifecycle_stage ENUM('current','target')
```

**Đọc team khi render:** `get_mitigation_by_id()` JOIN `mitigation_to_team` hoặc `ownership_hydrate_mitigation_row_teams()` (graph cache path).

**Ghi team khi save:** `ownership_save_mitigation_teams($mitigation_id, $team_ids, $lifecycle)` trong `update_mitigation()` / `submit_mitigation()`.

**Module chính:**

| File | Vai trò |
|------|---------|
| `includes/ce_ownership.php` | Resolve owner/team từ POST, `ownership_save_mitigation_teams`, audit log, SQL fragments |
| `includes/ce_ownership_validation.php` | Rule validation khi save Mitigation / Target |
| `includes/ce_control_graph_cache.php` | Graph cache + `ownership_hydrate_mitigation_row_teams` khi đọc mitigation |
| `includes/displayrisks.php` | UI Owner/Team trong CE card (`render_team_select_grouped_html`) |
| `js/simplerisk/pages/risk.js` | `forceLifecycleTeamToFormData`, save Mitigation/Target |
| `scripts/ownership_migration_health.php` | Kiểm tra dữ liệu sau migration |
| `tests/ce_ownership_team_test.php` | Smoke test resolve POST + hydrate team |

---

## 2. Rule validation

### 2.1 Current Mitigation (tab Mitigation Risk)

**API:** `POST /api/management/risk/saveMitigation?id={risk_id}`  
**Hàm:** `ce_ownership_validate_current_mitigation_save()`

Risk **bắt buộc có Current Mitigation Owner** khi **có current controls**, tức một trong các điều kiện:

- Có bản ghi trong `mitigation_to_controls` hoặc `risk_control_effectiveness` (`status = 'current'`)
- POST có `mitigation_controls[]` / `mitigation_controls_present`
- POST có `ce_current`

**Thông báo lỗi:** `CurrentMitigationOwnerRequired`  
→ *"Current mitigation owner is required when current controls exist."*

### 2.2 Target Mitigation (tab Treatment)

**API (composite):**

1. `POST /api/management/risk/treatment/saveStrategy` — strategy, treatment owner/status, transfer/accept fields
2. `POST /api/management/risk/treatment/saveTarget` — target L/I, solution/plan meta
3. `POST /api/management/risk/treatment/saveControls` — planned CE (chỉ khi `treatment_strategy = mitigate`)

**Deprecated:** `POST /api/management/risk/saveTargetRisk` → HTTP 410.

**Hàm validation:** `ce_ownership_validate_target_mitigation_save()` (vẫn áp dụng khi có planned controls)

Bắt buộc **Target Mitigation Owner** khi có planned controls (`status = 'planned'` hoặc POST `ce_planned`).

**Strategy guard:** Target L/I và planned CE bị chặn theo `treatment_strategy` (xem contract). Accept/Avoid/Transfer không cho save controls hoặc sửa target L/I tùy strategy.

### 2.3 Target CE — Proposal workflow (P6.8)

Khi `CE_TARGET_CE_PROPOSAL_ENABLED = true`:

- **Không** ghi trực tiếp CE planned qua save thường
- Sửa CE planned → mở modal **Target CE Change Proposal** → tạo proposal → submit → approve → apply

**Module:** `includes/ce_target_ce_proposal.php`, `includes/ce_target_ce_proposal_ui.php`, `js/simplerisk/pages/mitigation_ce.js`

---

## 3. UI — Mitigation Owner / Team

### 3.1 Current (tab Mitigation Risk)

Với unified CE UI (`ce_mitigation_unified_ui_enabled()`), Owner / Team / Mitigation Date nằm **trong CE card** (full width 3 cột), không còn ở panel side cũ.

| Thành phần | ID / name | Widget |
|------------|-----------|--------|
| Current Mitigation Owner | `#current_mitigation_owner` / `name="current_mitigation_owner"` | `create_dropdown('enabled_users', …)` |
| Current Mitigation Team | `#current_mitigation_team` / `name="current_mitigation_team"` | `render_team_select_grouped_html()` — **single select** (không dùng `[]`) |
| Mitigation Date | `#mitigation_date` | Read-only |

### 3.2 Target (tab Treatment)

| Thành phần | ID / name | Widget |
|------------|-----------|--------|
| Treatment strategy | `name="treatment_strategy"` | Radio (sub-tab Strategy) — **execution authority** |
| Target Mitigation Owner | `name="target_mitigation_owner"` | `create_dropdown('enabled_users', …)` |
| Target Mitigation Team | `#target_mitigation_team` / `name="target_mitigation_team"` | `render_team_select_grouped_html()` — **single select** |
| Planning Strategy (legacy) | `name="planning_strategy"` | dropdown — không điều khiển strategy guard |

Tab **Mitigation Risk** hiển thị banner strategy read-only (không form) — link sang tab Treatment để chỉnh strategy.

**JS init:** `initMitigationOwnershipFields()` → `renderCurrentMitigationOwnerDropdown()` / `renderCurrentMitigationTeamDropdown()` / `renderTargetMitigationTeamDropdown()` (gọi từ `callbackAfterRefreshTab`).

**Auto-default owner:** Nếu risk có current controls nhưng `current_mitigation_owner` trống trong DB, UI tự chọn **Risk Owner** (`ce_ownership_resolve_display_current_owner()`).

**Required trên UI:** Dropdown Owner có `required` + dấu `*` khi risk đã có current controls (Mitigation tab).

**`data-selected-team`:** Select team có attribute này khi render — JS fallback nếu widget chưa bind giá trị.

---

## 4. Lỗi thường gặp & cách xử lý

### 4.1 `"field is required"` khi save CE / tab

**Triệu chứng:** Toast *"{field} field is required"* từ `checkAndSetValidation()` (`js/simplerisk/common.js`).

**Nguyên nhân (đã fix):** Modal `#ceTargetCeProposalModal` render trong `.tab-data` với textarea `#ce-target-proposal-reason` có attribute `required`. Khi save tab Target/Mitigation, validator quét toàn bộ form và chặn vì Reason trống — dù user không đang tạo proposal.

**Fix đã áp dụng:**

1. Bỏ `required` HTML trên textarea Reason (validate trong JS khi bấm Create Proposal)
2. `checkAndSetValidation()` bỏ qua field nằm trong `.modal`
3. Modal được append ra `document.body` khi load trang

**Kiểm tra:** Hard refresh (Ctrl+F5) → sửa CE planned → modal proposal chỉ validate Reason khi bấm **Create Proposal**, không chặn save tab.

---

### 4.2 `"Current mitigation owner is required when current controls exist."`

**Triệu chứng:** Save tab Mitigation trả 400 từ `saveMitigationForm()`.

**Nguyên nhân:**

1. Risk có current controls nhưng `current_mitigation_owner` NULL/0 trong DB (dữ liệu cũ sau migration)
2. Dropdown chưa bind → POST gửi owner rỗng
3. User xóa owner và save khi vẫn còn controls

**Fix đã áp dụng:**

1. Auto-default owner = Risk Owner trên UI khi có controls
2. Validation dùng `ce_ownership_resolve_effective_current_owner()` (POST + fallback DB)
3. JS luôn gửi `current_mitigation_owner` / `current_mitigation_team`, kể cả từ `data-selected-owner`

**Cách xử lý thủ công:**

1. Mở tab Mitigation → Edit
2. Chọn **Current Mitigation Owner** (và Team nếu cần)
3. Save

**Backfill hàng loạt (tùy chọn):**

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/ownership_migration_health.php
```

Script báo số mitigation thiếu owner khi đã có controls. Có thể backfill từ `mitigation_owner` legacy hoặc `risks.owner` tùy policy nội bộ.

---

### 4.3 `"Target mitigation owner is required when planned controls exist."`

Tương tự mục 4.2 nhưng trên tab **Treatment** — chọn **Target Mitigation Owner** trước khi save.

---

### 4.4 `"Target CE changes must use the CE Change Proposals workflow."`

Chỉ hiển thị khi **CE planned thực sự thay đổi** — không phải khi save các field meta (Planning Strategy, Target Owner/Team, Target Solution, Target Plan).

**Nguyên nhân (đã fix):** Form Treatment luôn chứa input `ce_planned[id][…]` từ bảng controls. `form.delete('ce_planned')` không xóa key lồng nhau → backend nhận `$_POST['ce_planned']` và chặn nhầm mọi lần save.

**Luồng đúng khi sửa Target CE (tab Treatment → Edit → sub-tab Controls):**

1. Sửa CE L/I trên control `planned`
2. Modal **Target CE Change Proposal** mở (hoặc mở sau CE Change modal nếu có governance reasons)
3. Nhập **Reason** → **Create Proposal**
4. Panel **CE Change Proposals** → Submit → Approve (user có quyền)

**Fix đã áp dụng:**

- Save Treatment tab **luôn lưu meta** (strategy, Owner, Team, Solution, Plan) — không chặn cả request khi CE dirty
- Bỏ commit gate Target Plan khi P6.8 workflow bật (CE qua proposal, meta save độc lập)
- `ceTargetPlanningValidateBeforeSave` bỏ qua gate khi workflow bật
- Trước khi submit CE proposal: `saveTreatmentMetaSilent()` / `saveTargetRiskMetaSilent()` lưu meta trước
- Cảnh báo (không chặn) nếu save tab còn CE dirty chưa qua proposal

**Tắt workflow (chỉ dev / legacy):** setting `ce_target_ce_proposal_workflow_enabled` = `0` trong bảng `settings`.

---

### 4.5 Current / Target Mitigation Team không lưu sau Save

**Triệu chứng:** Chọn team trên UI → Save Mitigation hoặc Save Target Risk → reload vẫn trống hoặc giá trị cũ.

**Không phải do thiếu cột** `current_mitigation_team` / `target_mitigation_team` trên `mitigations` — team lưu tại `mitigation_to_team.lifecycle_stage`.

**Nguyên nhân thường gặp (đã fix):**

| # | Layer | Mô tả |
|---|-------|--------|
| 1 | **JS POST** | Code cũ tìm `target_mitigation_team[]` (multiselect) trong khi HTML dùng `name="target_mitigation_team"` (single select) |
| 2 | **JS scope** | `FormData` chỉ quét trong `form`; dropdown team nằm trong tab pane `#mitigation` / `#target_risk` nhưng ngoài phạm vi form |
| 3 | **Hydration edit** | Light render defer summary → meta fields load async sau khi user Save → POST thiếu team |
| 4 | **Graph cache** | `ce_control_graph_mitigation_by_id_rows()` ghi đè team = `''` sau save — hiển thị sai dù DB đã có |
| 5 | **mitigation_id** | `risks.mitigation_id = 0` nhưng row `mitigations` tồn tại → team save dùng sai id |

**Fix đã áp dụng:**

1. `forceLifecycleTeamToFormData()` + `riskTabPaneScope()` — luôn gửi `current_mitigation_team` / `target_mitigation_team` trong FormData
2. `ce_hydration_should_defer_section(..., 'edit')` → **không defer** khi `mode = edit`
3. `ownership_hydrate_mitigation_row_teams()` — đọc team từ `mitigation_to_team` khi dùng graph cache
4. `update_mitigation()` — dùng `mitigation_id` từ mitigation row trước khi save team
5. `ownership_apply_team_post_to_payload()` — đảm bảo team key có trong whitelist payload API
6. Audit log team changes qua `ownership_write_change_log()`

**Kiểm tra nhanh:**

```bash
# Smoke test PHP
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_ownership_team_test.php
```

```sql
-- Sau save, kiểm tra DB (thay <internal_risk_id>)
SELECT m.risk_id, mtt.lifecycle_stage, mtt.team_id, t.name
FROM mitigation_to_team mtt
JOIN mitigations m ON m.id = mtt.mitigation_id
LEFT JOIN team t ON t.value = mtt.team_id
WHERE m.risk_id = <internal_risk_id>
ORDER BY mtt.lifecycle_stage;
```

**DevTools:** Network → `saveMitigation` / `treatment/saveStrategy` (+ `saveTarget`, `saveControls`) → Form Data phải có:

- `current_mitigation_team=<team_id>` (Mitigation save)
- `target_mitigation_team=<team_id>` (Treatment save)

**Lưu ý:** Hard refresh (Ctrl+F5) sau deploy JS mới.

---

## 5. Luồng save (tóm tắt)

```text
Tab Mitigation — Save
    │
    ├─► checkAndSetValidation(tabContainer)     ← bỏ qua .modal
    ├─► resolveMitigationForm() + mitigationFieldScope (#mitigation pane)
    ├─► forceMitigationOwnerToFormData('current_mitigation_owner')
    ├─► forceLifecycleTeamToFormData('current_mitigation_team')
    └─► POST saveMitigation
            ├─► ownership_apply_team_post_to_payload()
            ├─► ce_ownership_validate_current_mitigation_save()
            └─► update_mitigation()
                    └─► ownership_save_mitigation_teams(..., 'current')

Tab Treatment — Save
    │
    ├─► buildTargetRiskFormData() + targetRiskFieldScope (#target_risk pane)
    ├─► forceLifecycleTeamToFormData('target_mitigation_team')
    ├─► stripFormDataKeysByPrefix('ce_planned') khi P6.8 bật
    └─► POST treatment/saveStrategy → saveTarget → saveControls (mitigate only)
            ├─► strategy_guard_before_write() per endpoint
            ├─► ownership_apply_team_post_to_payload()
            └─► update_mitigation() / risk_target_treatment_persist_from_post()
                    └─► ownership_save_mitigation_teams(..., 'target')

Inline CE save (bảng controls)
    │
    └─► POST /api/management/risk/ce/save-control
            └─► KHÔNG qua ownership validation Mitigation tab
            (chỉ validate CE governance / lifecycle)

Tab Treatment — sửa CE planned (P6.8)
    │
    ├─► saveTreatmentMetaSilent() / saveTargetRiskMetaSilent() trước proposal (meta only)
    ├─► debouncedSave → openTargetCeProposalModal()
    └─► POST target-ce-proposals/create + submit
```

---

## 6. Test plan

| # | Scenario | Kỳ vọng |
|---|----------|---------|
| 1 | Risk có current controls, owner trống DB → Edit Mitigation | Owner dropdown pre-fill Risk Owner |
| 2 | Save Mitigation với owner đã chọn | 200, không lỗi ownership |
| 3 | Save Mitigation, xóa owner, vẫn có controls | 400 + `CurrentMitigationOwnerRequired` |
| 4 | Target tab, chưa mở proposal modal → Save Target | Không báo "field is required" từ Reason textarea |
| 5 | Sửa CE planned → modal proposal → Create Proposal không Reason | Lỗi trong modal, không save tab |
| 6 | Inline save CE current (Mitigation tab) | Không yêu cầu save Mitigation tab trước |
| 7 | Edit Mitigation → chọn Current Team → Save | `mitigation_to_team` có row `lifecycle_stage=current` |
| 8 | Edit Target → chọn Target Team → Save | `mitigation_to_team` có row `lifecycle_stage=target` |
| 9 | Save Target chỉ meta (không đổi CE) khi P6.8 bật | 200, không báo proposal workflow block |
| 10 | Reload sau save team | View hiển thị đúng team name |

---

## 7. Hybrid LI import (CE inactive)

Khi risk được import qua **Hybrid LI mode**, hệ thống **không** tạo `risk_control_effectiveness` tại thời điểm import. Điểm dùng L/I đã lưu (`manual_override_current/target = 1`).

| Tình huống | Hành vi |
|------------|---------|
| Tab Mitigation — CE panel | Có thể hiển thị; cảnh báo `.import-hybrid-ce-notice` |
| Save CE current/planned | Không ảnh hưởng điểm cho đến khi convert |
| Current owner required | Chỉ khi **có** current controls trong DB — import LI thường **không** kích hoạt |
| Convert sang CE | `convert_risk_to_ce_based()` — tạo implicit control + CE rows, clear manual override |

**CLI:**

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/convert_imported_risks_to_ce.php --dry-run
```

> Chi tiết: [HYBRID_LI_IMPORT.md](./HYBRID_LI_IMPORT.md)

---

## 8. DB & migration

| Version | Migration | Nội dung |
|---------|-----------|----------|
| `20260707-001` | `020_ownership_lifecycle_separation.sql` | `current_mitigation_owner`, `target_mitigation_owner`, `mitigation_to_team.lifecycle_stage` |
| `20260708-001` | `021_ce_target_proposal_workflow.sql` | Bảng `ce_proposals` (Target CE proposal workflow) |

**Upgrade CLI:**

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php
```

**Kiểm tra team lifecycle sau upgrade:**

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/ownership_migration_health.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_ownership_team_test.php
```

---

## 9. Lang keys

| Key | EN |
|-----|-----|
| `CurrentMitigationOwner` | Current Mitigation Owner |
| `CurrentMitigationOwnerRequired` | Current mitigation owner is required when current controls exist. |
| `CeTargetProposalDirectWriteBlocked` | Target CE changes require a proposal and approval. |
| `CeChangeProposalsTitle` | CE Change Proposals |
| `ImportHybridCeInactiveNotice` | Control Effectiveness is not active for this risk. |
| `ImportHybridLIBasedBadge` | LI-Based (Imported) |

Thêm bản dịch VI trong `languages/vi/lang.vi.php` nếu cần.
