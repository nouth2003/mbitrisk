# 08 — OCE Formula Specification

**Status:** Technical Design Specification. Parameters marked `PROPOSED – BUSINESS APPROVAL REQUIRED` are illustrative initial values and NOT official policy until formally approved.

---

## 1. Measure-Level OCE (`cm_measure_assessments`)

- `OCE_L` and `OCE_I` are assessed **independently** per Implementation Measure per period.
- Scale compatibility: Aligns with verified `settings.ce_scale_json` and `includes/ce_scale.php:48-54` buckets: **`0.1, 0.3, 0.5, 0.7, 0.9`** (plus `0.0` for `NOT_IMPLEMENTED` / `FAILED`).
- **DE Rule (Confirmed):** `de_percent` is stored for design governance only and **NEVER** converts into or modifies `OCE_L` / `OCE_I`.

### Measure State Treatment in Weighted Average & Denominator

| `assessment_state` | Included in Denominator? | Effective `OCE_L` / `OCE_I` | Triggers Critical Gate? (`PROPOSED – BUSINESS APPROVAL REQUIRED`) |
|---|---|---|---|
| `VALIDATED` | Yes | Approved `oce_l` / `oce_i` (`0.1..0.9`) | No (if meets threshold) |
| `NOT_IMPLEMENTED` | **Yes** (mandatory/applicable measures are NEVER dropped to inflate average) | `0.0` | Yes → Gate cap `0.1` (`PROPOSED`) |
| `FAILED` | **Yes** | `0.0` | Yes → Gate cap `0.1` (`PROPOSED`) |
| `NOT_ASSESSED` | **Yes** (conservative) | `0.0` | Yes → Gate cap `0.3` (`PROPOSED`) |
| `NOT_APPLICABLE` | **No** (excluded from numerator & denominator; requires justification) | N/A | No |
| `APPROVED_EXCEPTION` | Configurable (`PROPOSED`: excluded or capped per exception policy) | Per exception approval | Gate waived/relaxed to exception cap (`0.3` or `0.5`, `PROPOSED`) |

---

## 2. Weighted Control Implementation OCE (`cm_control_assessments`)

For all applicable measures `m ∈ M_app` (with `weight_l >= 0`, `weight_i >= 0`):

$$\text{Weighted\_OCE}_L = \frac{\sum_{m \in M_{\text{app}}} w_{L,m} \cdot \text{OCE}_{L,m}}{\sum_{m \in M_{\text{app}}} w_{L,m}}, \qquad \text{Weighted\_OCE}_I = \frac{\sum_{m \in M_{\text{app}}} w_{I,m} \cdot \text{OCE}_{I,m}}{\sum_{m \in M_{\text{app}}} w_{I,m}}$$

### Edge-Case Rules
- **Weight = 0 on one axis:** Measure contributes `0` to that axis's numerator and denominator (e.g. a purely preventive measure has `w_L > 0, w_I = 0`).
- **Sum of weights = 0 or no applicable measures:** `Weighted_OCE = 0.0` and flag `INCOMPLETE_ASSESSMENT`.
- **Missing evidence on high OCE (> 0.70):** Blocked from approval (`workflow_status` cannot transition to `approved`).
- **Rounding:** Store intermediate weighted values to `4` decimal places (`DECIMAL(5,4)`).

---

## 3. Critical Measure Gate (`PROPOSED – BUSINESS APPROVAL REQUIRED`)

Evaluated independently per dimension (`L` and `I`) across all applicable Critical Measures `c ∈ C_crit`:

$$\text{Gate}_L = \min_{c \in C_{\text{crit}}} \text{gate\_cap}_{L}(c), \qquad \text{Gate}_I = \min_{c \in C_{\text{crit}}} \text{gate\_cap}_{I}(c)$$

$$\text{Final\_OCE}_L = \min(\text{Weighted\_OCE}_L, \text{Gate}_L), \qquad \text{Final\_OCE}_I = \min(\text{Weighted\_OCE}_I, \text{Gate}_I)$$

- If multiple Critical Measures fail/are unassessed, the **strictest (minimum)** cap wins (`min`).
- Gate caps (`0.1` for `NOT_IMPLEMENTED`/`FAILED`, `0.3` for `NOT_ASSESSED`) are **`PROPOSED – BUSINESS APPROVAL REQUIRED`** and must be stored in configuration (`cm_control_measure_map.gate_cap_l/i` or policy table), never hardcoded.

### Worked Numeric Example (Weighted OCE + Critical Gate)

Suppose Control `ISO27001-A.8.5` (Authentication) has 4 applicable Measures:

| Measure | Critical? | State | `w_L` | `OCE_L` | `w_I` | `OCE_I` |
|---|---|---|---|---|---|---|
| M1 (MFA) | **Yes** | `NOT_IMPLEMENTED` | `0.40` | `0.00` | `0.20` | `0.00` |
| M2 (Password Policy) | No | `VALIDATED` | `0.25` | `0.70` | `0.20` | `0.50` |
| M3 (Account Lockout) | No | `VALIDATED` | `0.20` | `0.90` | `0.10` | `0.30` |
| M4 (Session Timeout) | No | `VALIDATED` | `0.15` | `0.70` | `0.50` | `0.70` |

1. `Weighted_OCE_L = (0.40×0 + 0.25×0.70 + 0.20×0.90 + 0.15×0.70) / 1.00 = (0 + 0.175 + 0.180 + 0.105) = 0.4600`.
2. `Weighted_OCE_I = (0.20×0 + 0.20×0.50 + 0.10×0.30 + 0.50×0.70) / 1.00 = (0 + 0.100 + 0.030 + 0.350) = 0.4800`.
3. M1 is Critical and `NOT_IMPLEMENTED` → `Gate_L = 0.10` (`PROPOSED`), `Gate_I = 0.30` (`PROPOSED`, assuming MFA is critical for L and moderate for I).
4. `Final_OCE_L = min(0.4600, 0.1000) = 0.1000`; `Final_OCE_I = min(0.4800, 0.3000) = 0.3000`.

---

## 4. Risk-Level OCE & Coverage (`PROPOSED – BUSINESS APPROVAL REQUIRED`)

$$\text{OCE\_Risk}_L = \text{Final\_OCE}_{\text{Impl},L} \times \text{Coverage}_L, \qquad \text{OCE\_Risk}_I = \text{Final\_OCE}_{\text{Impl},I} \times \text{Coverage}_I$$

- **Applicability vs. Coverage:** If `applicability = 'not_applicable'`, the Control is NOT synced to `risk_control_effectiveness` (never use `coverage = 0` as a substitute for `not_applicable`).
- **Coverage bounds:** `Coverage_L, Coverage_I ∈ (0, 1]`, requires written `justification` and approval.
- **Worked Example:** If `Final_OCE_Impl_L = 0.70`, `Coverage_L = 0.50` (control covers 50% of risk scope) → `OCE_Risk_L = 0.3500`.
- **Handoff to Existing CE Pipeline (No Second Engine):** Approved `OCE_Risk_L` / `OCE_Risk_I` syncs into `risk_control_effectiveness.effectiveness_likelihood` / `effectiveness_impact` (`status = 'current'` or `'planned'`), where existing `compute_ce_pipeline()` applies ceiling buckets (`0.1..0.9`), correlation (`ρ = 0.7`), rank dampening (`α = 0.5`), product `1 - Π(1 - CE_eff_i)`, and `0.95` cap.
  - *Note on double-counting:* Because `compute_ce_pipeline()` already applies `ρ = 0.7` and rank dampening `α = 0.5`, do NOT apply a second overlap penalty inside `cm_control_assessments`.

---

## 5. Current vs. Target Isolation

- **Current Stream (`stage = 'current'`):** Only Measures with `implementation_status IN ('implemented','validated')` and `workflow_status = 'approved'` enter `cm_control_assessments` for `current` sync. `planned` measures are excluded completely.
- **Target Stream (`stage = 'target'`):** Evaluates planned + existing measures per target assessment, syncing to `risk_control_effectiveness.status = 'planned'`. Existing `compute_ce_pipeline_stages()` merges `current ∪ planned` (with non-degradation) when `planned` is non-empty, and mirrors Current when `planned` is empty.
