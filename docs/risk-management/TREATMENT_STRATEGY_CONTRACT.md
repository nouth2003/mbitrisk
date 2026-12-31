# Treatment Strategy System Contract

Strategy on `mitigations.treatment_strategy` is the **only execution authority** for target L/I, planned controls, and CE target persistence.

> **Related UI doc:** [RISK_VIEW_MITIGATION_TAB.md](./RISK_VIEW_MITIGATION_TAB.md) (tab layout, panels, save flows)  
> **Import:** [HYBRID_LI_IMPORT.md](./HYBRID_LI_IMPORT.md) (LI-based import without CE)

## UI layout (Risk View)

| Top tab | ID | Role | Strategy UI |
|---------|-----|------|-------------|
| **Mitigation Risk** | `#mitigation` | **Current** — inherent → current, `status=current` controls | Read-only **strategy banner** + link to Treatment tab (`risk_treatment_render_mitigation_strategy_banner()`) |
| **Treatment** | `#target_risk` | **Target** — strategy, target L/I, `status=planned` controls | Full UI: banner + sub-tabs **Strategy \| Target Risk \| Controls** |

**Rules:**

- Strategy is **edited only** on Treatment tab (sub-tab Strategy). Mitigation tab banner is informational.
- `planning_strategy` (legacy dropdown) is **not** the execution authority; `treatment_strategy` is.
- Sub-tabs render when `ce_mitigation_unified_ui_enabled()` && `risk_treatment_subtabs_enabled()` (schema ready).

**Modules:**

| File | Role |
|------|------|
| `includes/risk_treatment_strategy.php` | Behavior matrix, validation, scoring router hooks |
| `includes/risk_treatment_ui.php` | Sub-tab shell, shared strategy banner |
| `includes/risk_treatment_api.php` | `saveStrategy`, `saveTarget`, `saveControls` |
| `includes/risk_strategy_guard.php` | Write interceptor, DB triggers, permissions |
| `includes/risk_treatment_audit.php` | Audit events + admin metrics |
| `js/simplerisk/pages/treatment_strategy.js` | Capabilities fetch, banner, tab link from Mitigation |

## Behavior matrix

| Strategy | Controls | Target L/I | Scoring mode | Roles (when `treatment_strategy_restricted_roles=1`) |
|----------|----------|------------|--------------|------------------------------------------------------|
| `mitigate` | Yes | Editable | `inherit` (CE/LI) | `plan_mitigations` |
| `avoid` | No | Forced 1,1 | `forced_min` | Admin only |
| `transfer` | No | Frozen | `frozen` | Risk manager or Admin |
| `accept` | No | Frozen | `frozen` | Admin only |

## API endpoints

| Method | Route | Purpose |
|--------|-------|---------|
| POST | `/api/management/risk/treatment/saveStrategy` | Strategy, owner, team, due date, status |
| POST | `/api/management/risk/treatment/saveTarget` | Target L/I, solution/plan meta |
| POST | `/api/management/risk/treatment/saveControls` | Planned CE (mitigate only) |
| GET | `/api/management/risk/treatment/capabilities?risk_id=` | UI capability payload |
| GET | `/api/management/risk/treatment/metrics` | Admin observability metrics |

**Removed:** `POST /api/management/risk/saveTargetRisk` → returns HTTP 410. Client uses composite save in `risk.js`: `saveStrategy` → `saveTarget` → `saveControls` (see `saveTreatmentComposite()` / `saveTargetRiskMetaSilent()` for meta-only).

All treatment writes require header: `X-Strategy-Driven: true` (enforced when `treatment_api_require_strategy_header=1`).

## Validation rules

- Invalid payloads are **rejected** (HTTP 400/403), never silently corrected (`treatment_guard_strict_mode=1`).
- Target L ≤ Current L, Target I ≤ Current I (mitigate).
- Accept: no controls or target L/I changes.
- Transfer: `treatment_transfer_party` required.
- Avoid: target forced to 1,1 on save.

## DB enforcement

Triggers (see `strategy_guard_install_db_triggers`):

- `risk_scoring` BEFORE UPDATE: freeze target L/I for accept/transfer; force 1,1 for avoid.
- `risk_control_effectiveness` BEFORE INSERT/UPDATE: block `planned` when strategy ≠ mitigate.

Bypass only via `@treatment_guard_bypass=1` during controlled cleanup.

## Guard layer

`includes/risk_strategy_guard.php`:

- `strategy_guard_before_write()` — validate all writes
- `strategy_guard_before_target_li_write()` — target L/I gate
- `strategy_guard_before_ce_planned_write()` — planned CE gate
- `strategy_guard_assert_scores_routed()` — scoring must include `treatment.strategy`

## Audit events

`audit_log_treatment_event($risk_id, $event_type, $payload)`:

- `strategy_change`, `forced_avoid_li`, `controls_removed`
- `blocked_target_li`, `blocked_controls`, `permission_denied`
- `risk_converted_to_ce_based` (hybrid LI import → CE conversion)

Stored in `target_risk_audit_log` as `treatment_event:{type}`.

## Error codes

| HTTP | Meaning |
|------|---------|
| 400 | Validation failed (strategy rules) |
| 403 | Unauthorized strategy change |
| 410 | Deprecated `saveTargetRisk` endpoint |

## Settings

| Key | Default | Description |
|-----|---------|-------------|
| `treatment_strategy_guard_enabled` | 1 | Master guard |
| `treatment_guard_strict_mode` | 1 | No silent sanitization |
| `treatment_strategy_restricted_roles` | 1 | Role-based strategy changes |
| `treatment_api_require_strategy_header` | 0 | Strict API header mode |

## Cleanup

```bash
php scripts/cleanup_invalid_treatment_states_cli.php
php scripts/cleanup_invalid_treatment_states_cli.php --dry-run
```

## Import enforcement (hybrid LI mode)

Risk import uses the same strategy matrix at **preview + execute** — invalid rows are rejected, not silently corrected.

> **Full doc:** [HYBRID_LI_IMPORT.md](./HYBRID_LI_IMPORT.md)

| Strategy | Import rule |
|----------|-------------|
| `avoid` | Explicit target ≠ 1,1 → reject; missing target → default 1,1 |
| `accept` / `transfer` | Explicit target ≠ current L/I → reject; missing → default to current |
| `mitigate` | Target ≤ current; custom target allowed |

**Persist on import:**

- `mitigations.treatment_strategy` from `treatment_strategy` (or `planning_strategy` fallback)
- `risk_scoring` current/target L/I + `manual_override_* = 1`
- `risks.risk_mode = RISK_BASED`, `calculation_method = LI_BASED`
- **No** `risk_control_effectiveness` rows

**Scoring on read:** `risk_try_build_stored_li_scores()` + `ce_scores_apply_strategy_target_routing()` (same routing as live risks).

**Conversion:** `convert_risk_to_ce_based()` → audit event `risk_converted_to_ce_based`.

## Migrations (reference)

| Version | File | Summary |
|---------|------|---------|
| `20260725-001` | `docs/migrations/022_target_treatment_strategy.sql` | `treatment_strategy`, justification, owner, due date, transfer party |
| `20260726-001` | `docs/migrations/023_treatment_status.sql` | `treatment_status` lifecycle enum |
| `20260727-001` | `docs/migrations/024_strategy_guard.sql` | DB triggers on `risk_scoring` / `risk_control_effectiveness` |
| `20260728-001` | (upgrade.php) | `treatment_version` optimistic concurrency on mitigations |
