# Advanced Risk Intelligence (P3)

Extends the P2 CE engine (`get_risk_scores()`) with traceability, overlap modeling, what-if simulation, delta analytics, decision support, and audit-grade explain — **without changing P2 defaults**.

Module: `includes/ce_risk_intelligence.php`

## 1. Control-level traceability

`get_risk_scores()['controls']` includes:

| Key | Content |
|-----|---------|
| `current` | Per-control `id`, `name`, `CE_L`, `CE_I` |
| `planned` | Planned control rows (same shape) |
| `incremental_effective` | Per planned control: `delta_L/I`, `status` (`applied` \| `ignored` \| `reduced`) |

Legacy count fields (`current_count`, `planned_count`) are preserved.

## 2. Overlap-aware effectiveness

**Settings** (Admin → Risk Configuration → Advanced risk intelligence):

| Setting | Default | Values |
|---------|---------|--------|
| `ce_control_overlap_mode` | `independent` | `independent` \| `capped` \| `diminishing` |
| `ce_overlap_factor` | `0.3` | 0–1 (diminishing mode) |
| `ce_overlap_cap` | `1.0` | 0–1 (capped mode) |

| Mode | Formula |
|------|---------|
| **independent** | `1 − Π(1 − CE_i)` — identical to P2 |
| **capped** | `min(Σ CE_i, cap)` |
| **diminishing** | Sequential: `CE_total += CE_n × (1 − CE_total × factor)` |

Applied per axis (Likelihood / Impact) via `ce_intelligence_aggregate_ce()`.

## 3. Scenario simulation (what-if)

```php
simulate_risk_from_ce($risk_id, $ce_L, $ce_I, $internal_id = false);
```

- Does **not** persist
- Uses inherent L₀/I₀
- Returns `simulation.input`, `simulation.output.risk_score`, `delta_vs_current`, `delta_vs_target`

UI: **What-if** tab on mitigation/target CE summary with CE sliders.

## 4. Risk delta analytics

```json
"delta": {
  "current_vs_inherent": -14,
  "target_vs_current": 0,
  "direction": "reduced | increased | unchanged"
}
```

Signed as **new score − prior score** (negative = improvement).

## 5. Enhanced explain mode

`explain` adds:

- **attribution** — marginal risk reduction per current control
- **ignored_controls** — weaker planned CE ignored (non-degradation policy)
- **overlap** — mode/factor when overlap ≠ independent
- **recommendation** / **appetite** surfaced in UI explain panel

## 6. Decision support

```json
"recommendation": {
  "suggested_CE_L": 0.65,
  "suggested_CE_I": 0.55,
  "estimated_risk": 4,
  "dominant_axis": "likelihood | impact",
  "advice": "..."
}
```

Identifies weaker residual axis; estimates CE to reach **risk appetite** threshold.

## 7. Risk appetite

| Setting | Default |
|---------|---------|
| `ce_risk_appetite_threshold` | `8` |

```json
"appetite": {
  "threshold": 8,
  "within_appetite": true,
  "gap": -2
}
```

`gap` = target_score − threshold (negative when within appetite).

## 8. API shape

`get_risk_scores()` returns P2 fields plus:

- `controls.current` / `planned` / `incremental_effective`
- `delta`, `recommendation`, `appetite`
- `policy.overlap_mode`, `policy.appetite_threshold`
- `api` — flattened via `ce_risk_scores_to_api()`

`simulation` is **on-demand** via `simulate_risk_from_ce()`, not embedded in every score call.

## 9. Tests

- `tests/ce_risk_intelligence_test.php` — cases G (overlap), H (simulation), I (recommendation), J (delta)
- `tests/ce_target_accumulation_test.php` — P2 target CE (regression)

## 10. P4 AI Risk Assistant

See [AI Risk Assistant (P4)](AI_RISK_ASSISTANT.md) for ISO control recommendations, CE learning, trend, `ai_explain`, portfolio priority, and `smart_advice`.

## 11. Related

- P2 flow: `docs/risk-management/CE_RISK_CALCULATION_FLOW.md`
- UI: `includes/ce_mitigation_controls_ui.php` — movement, delta badges, what-if, explain, AI assistant
- External LLM (Anthropic / multi-provider): `code-mbrisk/docs/AI_MULTI_PROVIDER_REFACTOR.md`
