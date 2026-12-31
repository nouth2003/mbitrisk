# AI Risk Assistant (P4)

> **Note:** P4 is the **in-process CE/ISO assistant** (`ce_risk_assistant.php`). It does **not** call external LLMs.
> For Anthropic / multi-provider LLM integration (admin config, recommendations cron, API v2), see
> [AI Multi-Provider Refactor](../AI_MULTI_PROVIDER_REFACTOR.md).

Extends P3 (`ce_risk_intelligence.php`) with ISO-aligned control recommendations, CE learning, trend prediction, natural-language explain, portfolio prioritization, and smart advice.

Modules:

| File | Role |
|------|------|
| `ce_iso_control_library.php` | Annex A control mapping (`affects`, `type`, default CE) |
| `ce_risk_assistant.php` | Core P4 engine |
| `ce_risk_assistant_api.php` | Portfolio + assistant API helpers |

## 1. Control recommendation

**Input:** risk category, technology/asset type, CIA impacts, P3 `dominant_axis`, existing controls.

**Output:** `control_recommendations[]` with ISO ref, name, type, `expected_effect`, priority, reason.

Matching scores ISO controls by:

- Dominant axis (L → detective/preventive on L; I → impact controls)
- CIA emphasis (confidentiality → impact controls)
- Category keyword overlap

## 2. CE learning

Table: `ce_control_effectiveness_learning` (lazy-created).

```php
ce_learned_effectiveness($control_id);  // active when sample_count >= 3
```

Updated on `persist_risk_scores_from_ce()` via marginal attribution.

Setting `ce_learning_apply_to_scoring` (default off) — future hook for scoring override.

## 3. Trend prediction

Source: `current_risk_scoring_history` / `target_risk_scoring_history`.

```php
ce_assistant_build_trend($scores);
// → direction, velocity (score/day), forecast_30d, history[]
```

Simple linear regression on time series.

## 4. Natural language explain

```php
generate_ai_explain($scores);  // → ai_explain string
```

Combines inherent/current/target, attribution, ignored planned, appetite, trend.

## 5. Portfolio prioritization

```php
get_portfolio_risk_priority($limit = 10);
// → portfolio_priority[] (separate endpoint via ce_assistant_portfolio_priority_api())
```

**Formula (normalized 0–1):**

```
priority = 0.35 × (inherent/25)
         + 0.30 × appetite_gap
         + control_coverage_gap
         + trend_worsening_bonus
```

## 6. Smart advice

`smart_advice` merges P3 recommendation, ISO controls, trend, appetite:

```json
{
  "summary": "Risk is under control but close to appetite threshold",
  "actions": ["Add monitoring control (A.8.16)", "..."]
}
```

## 7. API (`get_risk_scores()`)

New fields (P3 unchanged):

- `control_recommendations`
- `ai_explain`
- `trend`
- `smart_advice`

Portfolio: `ce_assistant_portfolio_priority_api($limit)`.

## 8. UI

`ce_mitigation_controls_ui.php`:

- `ce_render_ai_assistant_panel()` — recommendations + smart advice + NL explain
- `ce_render_risk_trend_panel()` — sparkline + forecast
- `ce_render_portfolio_priority_panel()` — top-N table (dashboard)

## 9. Tests

`tests/ce_risk_assistant_test.php` — cases K–O.

## 10. P5 Compliance Intelligence

See [Compliance Intelligence (P5)](COMPLIANCE_INTELLIGENCE.md) for SoA, control gaps, evidence, audit readiness, and compliance alerts.

## 11. Backward compatibility

- P3 fields and default scoring unchanged
- P4 runs after `ce_assistant_enrich_scores()` inside `ce_intelligence_enrich_scores()`
- ISO library is additive; no change to `ce_compute_aggregate_from_controls` unless learning apply enabled

## 12. External LLM integration

P4 `smart_advice` and `ai_explain` are **rule-based**. Phase 3 connects external LLM output to CE data via `includes/ce_ai/` (feature-flagged):

| Hook | Doc |
|------|-----|
| `DecisionLogService` | [AI Decision Intelligence §3A](../AI_DECISION_INTELLIGENCE.md#phase-3a--decision-intelligence-foundation) |
| `ControlAnalysisService` | [§3B](../AI_DECISION_INTELLIGENCE.md#phase-3b--control-intelligence) |
| `ParetoEngine` / `PortfolioOptimizer` / `CrossRiskOptimizer` | [§3C](../AI_DECISION_INTELLIGENCE.md#phase-3c1--pareto-frontier-engine) |
| `AIRiskTreatmentService` | [§3D](../AI_DECISION_INTELLIGENCE.md#phase-3d--ai-risk-treatment-advisor) |
| `RiskTreatmentSimulationService` | [§3E](../AI_DECISION_INTELLIGENCE.md#phase-3e--risk-treatment-simulation-engine) |
| `RiskTreatmentDashboardService` | [§3F](../AI_DECISION_INTELLIGENCE.md#phase-3f--executive-decision-dashboard) |
| `RiskTreatmentDecisionFeedbackService` | [§3G](../AI_DECISION_INTELLIGENCE.md#phase-3g--decision-feedback--calibration) |
| `RiskTreatmentCalibrationService` | [§3G calibration](../AI_DECISION_INTELLIGENCE.md#calibration-layer-3g-extension) |
| Provider layer | [AI Multi-Provider Refactor](../AI_MULTI_PROVIDER_REFACTOR.md) |
