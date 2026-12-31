# P6.6 – CE Change Control: Assessment, GAP Analysis & Phased Roadmap

**System:** SimpleRisk (mbrisk customized)  
**Scope:** Control Effectiveness (CE L/I), current/target risk, mitigation lifecycle  
**Status date:** 2026-06-12  
**Related:** [CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md](./CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md), [CONTROL_LIFECYCLE_AND_LAYERED_RISK.md](./CONTROL_LIFECYCLE_AND_LAYERED_RISK.md)

---

## Executive summary

| Area | Status |
|------|--------|
| CE per risk context | ✅ Implemented (`risk_control_effectiveness`) |
| Independent target risk (P6.5) | ✅ Default `independent` mode |
| CE recalc on inline save | ✅ Fixed (`ce_recalculate_*` + UI `afterSaveRiskScores`) |
| High-CE justification | ✅ Partial (>70% without evidence) |
| Structured CE value audit | ✅ `ce_effectiveness_audit_log` |
| Approval lock (current controls) | ✅ Review-cycle `Approved` |
| Tab/lifecycle guards | ✅ `ce_control_lifecycle.php` |
| Dedicated `ce_change_log` | ❌ Not implemented |
| Mandatory justification on **all** CE changes | ❌ Not implemented |
| Import/API anti-bypass (uniform) | ⚠️ Partial |
| `under_review` edit-lock in UI guard | ⚠️ Dead branch / incomplete |

---

# PHASE 0 – CURRENT STATE ASSESSMENT

## 0.1 CE Data Model Inventory

### Primary storage (SSOT)

| Table | Scope | Key CE fields | Status values |
|-------|--------|---------------|---------------|
| **`risk_control_effectiveness`** | **Per risk × control** | `effectiveness_likelihood`, `effectiveness_impact`, `ce_likelihood`, `ce_impact`, `ce_level_l`, `ce_level_i`, `ce_justification_l/i` | `current`, `planned` |
| `mitigation_to_controls` | Per mitigation (control membership only) | — | — |
| `framework_controls` | Global catalog | `de_l`, `de_i`, `ce_design_percent` | — |
| `control_global_effectiveness` | Global per control (enhancement workflow) | `ce_l`, `ce_i` | — |
| `ce_risk_controls` | P5 parallel (optional) | `effectiveness_L/I`, `phase` | `current`, `target` |

**There is no table named `risk_controls`.** Production SSOT is `risk_control_effectiveness` with unique key `(risk_id, control_id, status)`.

### Field naming map (spec → implementation)

| Spec name | Implementation |
|-----------|----------------|
| `ce_likelihood_current` | RCE row `status=current` → `ce_likelihood` / `effectiveness_likelihood` |
| `ce_impact_current` | RCE row `status=current` → `ce_impact` / `effectiveness_impact` |
| `ce_likelihood_target` | RCE row `status=planned` → same columns |
| `ce_impact_target` | RCE row `status=planned` → same columns |
| UI `ce_l` / `ce_i` | Computed in PHP row builders (`ce_mitigation_build_rows`) |

### Per-risk vs global

| Model | Verdict |
|-------|---------|
| CE global per control only | ❌ Not the default path |
| CE per risk context | ✅ Default via `risk_control_effectiveness` |
| Global CE propagation | ✅ Opt-in via `enhancement_scope=global` → `control_upgrade_requests` |

### Temporary / cache UI state

| Store | Purpose |
|-------|---------|
| `risk_ce_state_cache` | Aggregated CE cache per risk |
| `ce_event_queue` | Async recompute events |
| Session / `sessionStorage` | P6 simulation bridge to target preview |
| Guard snapshot (`ce_guard_snapshot`) | Render-safe preload, lock flags |

---

## 0.2 CE Flow Trace

### Add control (mitigation tab)

```
UI multiselect → POST sync-controls API
  → ce_mitigation_sync_linked_controls()
  → save_mitigation_controls() + ce_ui_ensure_control_effectiveness_rows()
  → ce_recalculate_full() | ce_recalculate_risk_from_controls()
  → response: table_body_html, summary, risk_scores, lifecycle
```

**Storage:** `mitigation_to_controls` + RCE `status=current` (default CE from autofill/maturity).

### Edit mitigation (metadata)

```
update_mitigation() → ce_ui_save_from_request() (if CE POST present)
  → persist_risk_scores_from_ce()
When ce_mitigation_skip_legacy_assessment_writes(): final legacy recalc skipped
```

**Gap:** Metadata-only mitigation save may not recalc if no CE/control list change.

### Edit CE in UI (inline)

```
mitigation_ce.js input → POST /api/management/risk/ce/save-control
  → ce_mitigation_save_control_ce()
  → ce_upsert_control_effectiveness()
  → ce_recalculate_full() | ce_recalculate_risk_from_controls(persist=true)
  → ce_mitigation_summary_apply_risk_recalc()
  → response: row, summary, risk_scores, lifecycle
  → JS: afterSaveRiskScores() + applyLifecycleSnapshot()
```

**Guards:** tab context, approval lock, high-CE justification, DE>CE justification, lifecycle block.

### Import data

```
ImportService::commitImport()
  → applyImportedControlEffectiveness()
  → ce_upsert_control_effectiveness (current + planned)
  → persist_risk_scores_from_ce()
```

**Gaps:** Skips if `!ce_ui_is_active()`; no mandatory change justification; preview formula ≠ production overlap mode.

### Target tab (planned CE)

```
Same save-control API with ce_status=planned, tab_context=target_risk
Non-degradation: ce_control_lifecycle_block_invalid_target_changes()
P6.6 lifecycle: target layer derived (not persisted) when ce_lifecycle_sync_enabled
```

---

## 0.3 Risk Calculation Logic

### Canonical formulas (P6.5 `independent` — default)

```
CE_current_L/I  = aggregate(controls where status=current)   [overlap mode]
CE_target_L/I   = aggregate(controls where status=planned)   [or lifecycle-derived target]

current_leg  = snap( L₀ × (1 − CE_current_L),  I₀ × (1 − CE_current_I) )
target_leg   = snap( L₀ × (1 − CE_target_L),   I₀ × (1 − CE_target_I) )

current_risk = discrete_L × discrete_I   (from current_leg)
target_risk  = discrete_L × discrete_I   (from target_leg)
```

**Validation:**

| Rule | Status |
|------|--------|
| `target = f(inherent, CE_target)` from planned OCE | ✅ `ce_build_target_leg_independent()` / V2 `compute_target_ce()` |
| `target = f(current, CE_target)` (Current + Planned) | ❌ Removed (Phase 3) |
| `current = f(inherent, CE_current)` | ✅ |
| Design Effectiveness in Target score | ❌ Never |

### Target mode (setting `ce_target_calculation_mode`)

| Mode | Behavior |
|------|----------|
| `independent` | **Only allowed** — Target from L₀/I₀ + planned OCE |
| `incremental` / `union` | Rejected — healed to `independent` (strict mode throws) |

### Key files

- `includes/ce_risk_calculator.php` — `ce_recalculate_risk_from_controls()`
- `includes/ce_risk_scoring.php` — `get_risk_scores()`, `ce_build_target_leg_independent()`
- `includes/ce_compute_ce.php` — `ce_compute_ce()` aggregation
- `includes/ce_lifecycle_sync.php` — P6.6 three-layer target derivation

---

## 0.4 Recalculation Triggers

| Path | Triggers recalc? | Mechanism | Cache bust? |
|------|------------------|-----------|-------------|
| Inline CE save (AJAX) | ✅ Yes | `ce_recalculate_*` | ✅ `ce_risk_bust_score_caches` |
| Control sync (add/remove) | ✅ Yes | `ce_recalculate_*` | ✅ |
| Batch CE form POST | ✅ Yes | `persist_risk_scores_from_ce` | ⚠️ Depends on prior bust |
| `save_mitigation_controls()` | ✅ Yes | `persist_risk_scores_from_ce` | ⚠️ |
| Import | ✅ Yes | `persist_risk_scores_from_ce` | ⚠️ No explicit bust |
| Autofill / implicit / drift | ✅ Yes | `persist_risk_scores_from_ce` | ⚠️ |
| Mitigation metadata-only save | ⚠️ Maybe not | Skips legacy recalc in unified mode | — |
| Event cache hit (`dirty=0`) | ⚠️ Stale risk | Simplified recompute from cache | ❌ Until dirty |

**Critical cache path:** `ce_event_state_cache` can serve scores without full `get_risk_scores` compute when `dirty_flag=0`. Mutations must call `ce_risk_bust_score_caches()` / `ce_cache_mark_dirty()`.

---

## 0.5 Audit & Change Control (actual)

| Capability | Implementation | Coverage |
|------------|----------------|----------|
| CE value change log | `ce_effectiveness_audit_log` | Per dimension L/I, old/new %, user, justification |
| DE vs CE audit | `ce_de_ce_audit_log()` | When DE mode enabled |
| Governance deviation | `ce_governance_audit_log()` | When governance enabled |
| Approval snapshot | `risk_control_snapshot` | Frozen at review-cycle approval |
| Proposal promotion | `control_promotion_log` | Proposal workflow |
| Global CE upgrade | `control_upgrade_requests` | Cross-risk enhancement |
| Human-readable log | `write_log()` / `audit_log` | Mirror of some CE events |
| **Dedicated change control log** | — | **Missing** (`ce_change_log` not created) |
| Control add/remove audit | — | **Missing** structured log |
| Tab violation / sync wipe audit | — | **Missing** |

### Justification enforcement (actual)

| Rule | Enforced? | Where |
|------|-----------|-------|
| CE > 70% without evidence | ✅ | `ce_scale_requires_justification()` |
| DE > CE operating | ✅ (if setting on) | `ce_de_ce_validate_row()` |
| Governance deviation / role limits | ✅ (if governance on) | `ce_governance_validate_dimension_input()` |
| **Any CE change requires reason** | ❌ | Not implemented |
| Low CE justification | ❌ | Setting exists, not enforced |

---

## 0.6 Phase 0 Output — Structured Report

### CE data model (summary)

- **SSOT:** `risk_control_effectiveness` — per `(internal_risk_id, control_id, status)`.
- **Membership:** `mitigation_to_controls` links controls to mitigation; does not store CE.
- **Design CE:** `framework_controls.de_l/de_i` (global catalog).
- **No `risk_controls` table**; P5 `ce_risk_controls` is optional parallel store.

### CE lifecycle (actual behavior)

```
Mitigation tab  → edit current CE + link current controls
Target tab      → edit planned CE + link target-only controls (strict)
Review Approved → lock current controls + current CE mutations
P6.6 lifecycle  → current / mitigation(planned) / target(derived) layers
Proposals       → suggested → planned → proposal → approved → active (P6.1b)
```

### Risk calculation (summary)

- **Current** = inherent L₀/I₀ reduced by aggregated **current** CE (overlap + snap + L×I).
- **Target** = inherent L₀/I₀ reduced by aggregated **planned** CE (**independent** by default).
- Lifecycle sync can override target CE aggregate from merged layers.

### Missing controls (Phase 0 findings)

1. No unified `ce_change_log` (membership + value + source).
2. Not all CE changes require justification.
3. Event cache can serve stale scores if dirty not set.
4. Import bypasses some UI governance paths.
5. `under_review` edit rules not wired to guard snapshot.
6. `ce_target_planning_audit_log()` defined but never called.
7. Some persist paths skip explicit cache bust.

---

# PHASE 1 – GAP ANALYSIS

## 1.1 Target CE Change Control Model

| Required capability | Current state |
|---------------------|---------------|
| Mandatory justification | ⚠️ Partial (high CE, DE exceed, governance only) |
| Audit log (who/when/what/why) | ⚠️ Partial (`ce_effectiveness_audit_log` for values only) |
| CE per risk context | ✅ |
| Separation CE current / CE target | ✅ (`status` column + tab guards) |
| Risk recalculation trigger | ✅ (main paths; cache caveats remain) |
| Approval lock | ✅ (current layer via review cycles) |
| No bypass (UI/API/import) | ⚠️ Partial |

---

## 1.2 GAP Register

### GAP-1: No Universal Justification Enforcement

| Field | Value |
|-------|-------|
| **Severity** | High (governance / audit) |
| **Description** | CE can be changed without reason unless high-CE or DE/governance rules fire |
| **Impact** | ISO 27001 audit finding: changes not attributable |
| **Affected modules** | `ce_mitigation_save_control_ce`, import, autofill, bulk POST |
| **Priority** | P1 |
| **Phase** | 3.1 |

---

### GAP-2: No Unified Audit Trail

| Field | Value |
|-------|-------|
| **Severity** | High |
| **Description** | No `ce_change_log`; control add/remove/sync not structurally logged; `ce_target_planning_audit_log` unused |
| **Impact** | Incomplete forensic trail; cannot reconstruct risk state changes |
| **Affected modules** | `ce_mitigation_sync_*`, lifecycle, import, API |
| **Priority** | P1 |
| **Phase** | 2.2, 3.2 |

---

### GAP-3: Incorrect Risk Calculation (legacy)

| Field | Value |
|-------|-------|
| **Severity** | Critical (if `incremental` mode active) |
| **Description** | Legacy `incremental` mode derives target from current continuous values |
| **Impact** | Target risk coupled to current — violates independence principle |
| **Affected modules** | `ce_build_target_leg_layered_on_current`, event cache shortcut |
| **Priority** | P0 (verify setting) |
| **Phase** | 3.3 — **Mitigated:** default is `independent` (P6.5) |
| **Status** | ✅ Fixed for default; ⚠️ cache path still simplified |

---

### GAP-4: Missing / Inconsistent Recalculation Trigger

| Field | Value |
|-------|-------|
| **Severity** | Critical |
| **Description** | Some paths called `persist_risk_scores_from_ce` without cache bust; UI did not refresh scores after CE save |
| **Impact** | Stale current risk displayed and persisted |
| **Affected modules** | `ce_mitigation_save_control_ce`, `ce_event_state_cache`, metadata-only saves |
| **Priority** | P0 |
| **Phase** | 2.4 |
| **Status** | ✅ Fixed inline CE + sync; ⚠️ import/metadata paths remain |

---

### GAP-5: Incomplete Lifecycle Control

| Field | Value |
|-------|-------|
| **Severity** | High |
| **Description** | No RCE `draft/reviewed/approved` status; `under_review` lock branch dead; UI `can_edit` vs `user_can_edit` mismatch (fixed for CE inputs) |
| **Impact** | CE editable in wrong phase; inconsistent UI vs API lock |
| **Affected modules** | `ce_guard_snapshot`, `ce_lifecycle_enforce_edit_lock`, review cycles |
| **Priority** | P1 |
| **Phase** | 4 |

---

### GAP-6: Context Leakage (global CE)

| Field | Value |
|-------|-------|
| **Severity** | Medium |
| **Description** | Global enhancement can propagate CE across risks via approval workflow |
| **Impact** | Intended feature — risk if used without approval |
| **Affected modules** | `ce_control_enhancement.php`, `control_global_effectiveness` |
| **Priority** | P2 |
| **Phase** | 5 (workflow hardening) |
| **Status** | ⚠️ Controlled by `enhancement_scope=global` + `control_upgrade_requests` |

---

### GAP-7: Import / API Bypass

| Field | Value |
|-------|-------|
| **Severity** | High |
| **Description** | Import skips CE when UI inactive; no justification validation on import; P5 API paths may persist without full governance |
| **Impact** | Backdoor CE overwrite |
| **Affected modules** | `ImportService`, `ce_p5_api.php`, direct `ce_upsert_*` callers |
| **Priority** | P1 |
| **Phase** | 5.1, 5.2 |

---

## 1.3 GAP Severity Summary

| Severity | GAP IDs | Count |
|----------|---------|-------|
| **Critical** | GAP-3 (legacy mode), GAP-4 | 2 (4 largely fixed) |
| **High** | GAP-1, GAP-2, GAP-5, GAP-7 | 4 |
| **Medium** | GAP-6 | 1 |

---

## 1.4 Phase 1 Output — GAP Report (priority order)

| ID | Priority | Phase fix | Effort |
|----|----------|-----------|--------|
| GAP-4 | P0 | 2.4 | ✅ Done (main paths) |
| GAP-3 | P0 | 3.3 | ✅ Default independent; verify DB setting |
| GAP-2 | P1 | 2.2 → 3.2 | Medium |
| GAP-1 | P1 | 3.1 | Medium |
| GAP-5 | P1 | 4 | Medium–High |
| GAP-7 | P1 | 5 | Medium |
| GAP-6 | P2 | 5 / 6 | Low (workflow exists) |

---

# PHASE 2 – FOUNDATION (safe layer introduction)

**Goal:** Log and hook without breaking production.

| Task | Spec | Current status | Action |
|------|------|----------------|--------|
| 2.1 New fields on risk_controls | `ce_justification`, `ce_evidence`, `ce_change_source`, `last_ce_changed_*` | Partial: `ce_justification_l/i`, `updated_at` on RCE; no `ce_change_source` | Migration: add nullable columns to RCE |
| 2.2 `ce_change_log` table | New table, no enforce | ❌ Missing | Create table + indexes |
| 2.3 Guard layer soft mode | `detect_ce_change()`, `log_ce_change()` | Partial: audit on save; no detect/log helpers | Add `ce_change_control.php` wrapper |
| 2.4 Recalc hook | ON CE change → recalc | ✅ Main paths | Extend to import + batch POST with bust |
| 2.5 Output | Log only, no block | Partial | Wire log on all `ce_upsert_*` paths |

### Proposed `ce_change_log` schema

```sql
CREATE TABLE ce_change_log (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  risk_id INT NOT NULL,
  control_id INT NULL,
  change_type ENUM('ce_value','control_link','control_unlink','sync','import','autofill','global_upgrade') NOT NULL,
  status ENUM('current','planned') NULL,
  dimension ENUM('likelihood','impact','both') NULL,
  old_value_l DECIMAL(8,4) NULL,
  new_value_l DECIMAL(8,4) NULL,
  old_value_i DECIMAL(8,4) NULL,
  new_value_i DECIMAL(8,4) NULL,
  justification TEXT NULL,
  change_source VARCHAR(32) NULL,  -- ui, api, import, system
  user_id INT NULL,
  request_id VARCHAR(64) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_risk_created (risk_id, created_at),
  KEY idx_control (control_id)
);
```

---

# PHASE 3 – ENFORCEMENT (control activation)

| Task | Spec | Current status |
|------|------|----------------|
| 3.1 Mandatory justification on **any** CE change | Require non-empty reason | ❌ Only high-CE / DE / governance |
| 3.2 Activate audit logging | All changes → log | ⚠️ Value changes only |
| 3.3 Fix risk calculation | Independent current/target | ✅ P6.5 default |
| 3.4 Block invalid flows | No silent overwrite | ⚠️ Sync payload guard exists; import gaps |

### Recommended enforcement gate (single entry point)

```
ce_change_control_apply($ctx):
  1. ce_change_control_detect_delta($before, $after)
  2. if delta && !justification → reject (when setting ce_change_require_justification=1)
  3. ce_upsert_control_effectiveness(...)
  4. ce_change_log_insert(...)
  5. ce_recalculate_full() | ce_recalculate_risk_from_controls()
```

Wrap: `ce_mitigation_save_control_ce`, `ce_ui_save_from_post`, import apply, sync paths.

---

# PHASE 4 – LIFECYCLE CONTROL

| Task | Spec | Current status |
|------|------|----------------|
| 4.1 CE status draft/reviewed/approved | RCE or risk-level state | ❌ Only review-cycle + proposal `control_state` |
| 4.2 Approval lock | Block CE when approved | ✅ Current controls via `is_risk_locked_by_cycle` |
| 4.3 UI integration | Justification on change only | ⚠️ High-CE expand row only |

### Recommended lifecycle matrix

| Risk / cycle state | Current CE | Planned CE | Control link |
|--------------------|------------|------------|--------------|
| Open | Edit (mitigation tab) | Edit (target tab) | Allowed |
| Under review | Read-only | Edit | No current changes |
| Approved | Locked | Edit planned? (policy) | Locked current |

**Fix required:** Wire `under_review` into `ce_guard_snapshot_load()` and `ce_lifecycle_enforce_edit_lock()` outside render-safe mode.

---

# PHASE 5 – HARDENING & ANTI-BYPASS

| Task | Action |
|------|--------|
| 5.1 Import validation | Route through `ce_change_control_apply`; reject CE delta without justification when enforced |
| 5.2 API enforcement | Audit all `ce_upsert_control_effectiveness` callers (grep); centralize |
| 5.3 Security | Document: no direct SQL on RCE; service-layer only |

### API caller inventory (must use central gate)

- `ce_mitigation_controls_ui.php`
- `ce_risk_scoring_ui.php`
- `ImportService.php`
- `ce_autofill.php`
- `ce_implicit_controls.php`
- `ce_hybrid_scoring.php`
- `ce_drift.php`
- `ce_control_enhancement.php`
- `control_proposal_engine.php`
- `ce_p5_api.php`
- `ce_control_actions.php`

---

# PHASE 6 – ADVANCED GOVERNANCE (optional)

| Task | Current state |
|------|---------------|
| 6.1 Reason catalog | ❌ Free text only |
| 6.2 Evidence attachment | ⚠️ `mitigation_to_controls.validation_details` |
| 6.3 Approval workflow for high-risk CE | ⚠️ Global upgrade requests; not per-risk high CE |

---

# IMPLEMENTATION ROADMAP (phased execution)

## Sprint A — Verify & harden (no schema) — **1 week**

- [ ] Confirm `ce_target_calculation_mode = independent` in production settings
- [ ] Confirm `ce_lifecycle_sync_enabled` policy
- [ ] Add cache bust before every `persist_risk_scores_from_ce` outside `ce_recalculate_*`
- [ ] Wire `ce_target_planning_audit_log()` to target sync/save events
- [ ] Fix `under_review` in guard snapshot (read `risk_review_cycles.status`)
- [ ] Tests: recalc after import, batch POST, metadata save

## Sprint B — Foundation (soft log) — **IMPLEMENTED**

- [x] Migration `20260702-001`: `ce_change_log` table + settings
- [x] Module `includes/ce_change_control.php`: `ce_detect_change()`, `ce_log_change()`, `ce_process_change()`
- [x] Central hook in `ce_upsert_control_effectiveness()` + prune removals + autofill seed
- [x] Context: UI save, batch POST, import, control sync (`source`: ui/import/sync/system)
- [x] Settings: `ce_change_log_enabled=1`, `ce_change_require_justification=0`
- [ ] Deferred: RCE columns `ce_change_source`, `last_ce_changed_at`, `last_ce_changed_by` (optional Sprint C)
- [x] Test: `tests/ce_change_control_test.php`

## Sprint C — Enforcement — **IMPLEMENTED (default: soft)**

- [x] Settings: `ce_change_require_justification=1`, `ce_change_enforce_mode=soft|partial|strict`
- [x] `ce_change_control_enforce_justification($old, $new, $meta)` — required / min length / sudden +30%
- [x] Central gate in `ce_change_control_gate_upsert()` → `ce_upsert_control_effectiveness()`
- [x] Source-aware: soft=log; partial=block UI; strict=block all (except system/import bypass)
- [x] Import: `bypass_enforcement=true`
- [x] API + UI feedback (`justification_required`, `ce_justification_too_short`, `ce_sudden_increase`)
- [ ] Rollout: set `ce_change_enforce_mode` to `partial` then `strict` when ready

## Sprint D — Lifecycle control + approval workflow — **IMPLEMENTED**

- [x] Migration `20260704-001`: `risk_control_effectiveness.lifecycle_status`, `ce_change_requests`, `ce_snapshot`
- [x] Module `includes/ce_lifecycle_control.php`: lifecycle matrix, change requests, audit snapshots
- [x] Gate: `ce_lifecycle_control_gate()` in `ce_change_control_gate_upsert()` (before justification)
- [x] Lifecycle matrix: draft=edit all; under_review/approved=lock current; finalized=lock all
- [x] Under review + current CE change → `ce_change_requests` row + `CE_PENDING_APPROVAL` (no direct write)
- [x] Approve/reject API: `GET …/ce/change-requests`, `POST …/change-request/approve|reject`
- [x] Snapshot on review-cycle approval via `ce_lifecycle_set_risk_state(approved)` + `ce_snapshot_create()`
- [x] UI: lock icon on CE cells, lifecycle badge, “Pending approval” badge
- [x] Setting: `ce_lifecycle_control_enabled=1`
- [x] Test: `tests/ce_lifecycle_control_test.php`
- [ ] Planned-control policy after approval (editable vs locked — business decision for Sprint E)

## Sprint E — CE governance (reason + evidence + audit view) — **IMPLEMENTED**

- [x] Migration `20260705-001`: `ce_change_reasons`, `ce_change_log.reason_id` + `evidence_url`, `ce_change_requests` extensions
- [x] Seed reasons: CONTROL_IMPLEMENTED, CONTROL_IMPROVED, TEST_RESULT, RISK_REASSESSMENT, DATA_CORRECTION
- [x] Module `includes/ce_governance.php`: catalog, enforcement helpers, audit timeline
- [x] Enforcement: `CE_REASON_REQUIRED`, `CE_EVIDENCE_REQUIRED` in `ce_change_control_enforce_justification()`
- [x] SQL view `ce_audit_view` — single query for auditor (log + reason + approval + snapshot score)
- [x] UI: reason dropdown + evidence URL in CE expand panel; risk-level audit timeline table
- [x] API: `GET …/ce/change-reasons`, `GET …/ce/audit-timeline?id={risk}`
- [x] Setting: `ce_change_require_reason=1`
- [x] Test: `tests/ce_governance_test.php`
- [ ] Optional: file upload, Jira ticket link, timeline graph (Sprint F backlog)

---

# VERIFICATION CHECKLIST

```bash
# Risk recalc
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_recalc_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_calculator_test.php

# Lifecycle & guards
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_lifecycle_sync_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_lifecycle_control_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_control_lifecycle_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_guard_snapshot_test.php

# Change control (Sprint B/C)
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_change_control_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_governance_test.php

# CE edit permissions
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_mitigation_ce_edit_test.php
```

### Manual E2E

1. Edit CE (K)/(T) on mitigation tab → current risk updates without reload
2. Add control → risk recalculates; reload persists
3. Approved review cycle → current CE blocked (API 403)
4. Target tab → cannot edit current rows; planned CE saves
5. Import with CE columns → scores match UI after commit
6. (After Sprint B) `ce_change_log` row for each CE edit

---

# FINAL EXPECTED OUTCOME (target state)

| Outcome | Target |
|---------|--------|
| CE changes fully auditable | `ce_change_log` + `ce_effectiveness_audit_log` |
| Risk calculation always correct | Independent mode + cache bust on all mutations |
| No manipulation possible | Central `ce_change_control_apply` gate |
| ISO 27001 alignment | Justification + user/timestamp + before/after |
| Safe phased rollout | Settings flags per phase (log-only → enforce) |

---

# APPENDIX — Key file index

| Concern | File |
|---------|------|
| CE save (API) | `includes/ce_mitigation_controls_ui.php` |
| CE upsert SSOT | `includes/ce_risk_scoring.php` |
| Risk recalc | `includes/ce_risk_calculator.php` |
| Lifecycle guards | `includes/ce_control_lifecycle.php` |
| P6.6 layer sync | `includes/ce_lifecycle_sync.php` |
| UI guard / lock flags | `includes/ce_guard_snapshot.php` |
| Value audit | `includes/ce_governance.php`, `includes/ce_de_ce_relationship.php` |
| Approval snapshot | `includes/ce_risk_control_snapshot.php` |
| Lifecycle + approval (Sprint D) | `includes/ce_lifecycle_control.php` |
| Change control gate | `includes/ce_change_control.php` |
| Governance (Sprint E) | `includes/ce_governance.php` |
| Frontend CE | `js/simplerisk/pages/mitigation_ce.js`, `ce_hydration.js` |
| Import | `includes/import/ImportService.php` |
| Schema migrations | `includes/upgrade.php` |
