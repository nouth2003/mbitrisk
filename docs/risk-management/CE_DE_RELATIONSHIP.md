# Design (DE) vs operating (CE) relationship

> **Phase 3 authoritative override (2026):** Scoring **does not** use `DE × CE`.  
> - **Current CE** = aggregate(current OCE)  
> - **Target CE** = aggregate(planned OCE) only  
> - **DE** = design-quality metadata (control detail); not used in Target/Current residual math  
> See `docs/risk-management/CE_RISK_CALCULATION_FLOW.md` Phase 3 lock.

## Model (historical / UI metadata)

Per control and dimension (Likelihood / Impact):

| Mode | Formula |
|------|---------|
| Default (legacy docs) | `effective_ce = DE × CE` — **removed from scoring SSOT** |
| Strict (`ce_de_ce_strict_mode=1`) | `effective_ce = MIN(DE, CE)` — **display/audit only** |

- **DE** — `framework_controls.ce_design_percent` (catalog design).
- **CE** — operating values in `risk_control_effectiveness` (EL/EI), including confidence if set.

## Risk score (Phase 4)

Full pipeline: **docs/risk-management/CE_RISK_CALCULATION_FLOW.md**

```
Total_CE = 1 − Π(1 − OCE_i)     per axis
L_current = L₀ × (1 − CE_L_current)
L_target  = L₀ × (1 − CE_L_target)   // future state: current ∪ planned (non-degradation)
```

- **DE** — informational (`framework_controls.de_l` / `de_i` or legacy `ce_design_percent`).
- **OCE** — operating values in `risk_control_effectiveness` (EL/EI).

Aggregation uses **OCE** fractions via `ce_row_axis_aggregate_fraction()` / `v2_aggregate_ce()` — product per axis.

## Validation (Phase 2)

When **CE > DE** on save:

- Warning alert (always).
- Optional required justification if `ce_de_ce_require_justification=1`.

## UI (Phase 5 / Phase 3 Target)

- **Current Risk table:** may show DE columns (metadata).
- **Target Risk table:** DE hidden at risk level; DE + Planned OCE remain in control expand detail.
- Effective columns reflect OCE (Phase 2C semantic lock).

## Audit (Phase 6)

`ce_de_ce_audit_log()` writes to `ce_effectiveness_audit_log` (columns `design_percent`, `operating_percent`, `effective_percent`, `de_deviation`) and risk activity log.

## Settings

| Name | Default |
|------|---------|
| `ce_de_ce_relationship` | `1` |
| `ce_de_ce_strict_mode` | `0` |
| `ce_de_ce_gap_warning_threshold` | `0.15` |
| `ce_de_ce_require_justification` | `0` |

## Tests

`tests/ce_de_ce_relationship_test.php`
