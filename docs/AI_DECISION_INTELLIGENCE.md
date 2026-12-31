# AI Decision & Control Intelligence (Phase 3)

Master reference for Phase 3A–3G: decision logging through treatment feedback and continuous improvement signals.

**Current app version:** `20260759-001` (`includes/version.php`)

Phase 3 does **not** change CE calculation formulas, risk scoring, or mitigation lifecycle. All new behavior is additive, feature-flagged, and read-only unless explicitly documented otherwise.

---

## Architecture pipeline

```
Risk + Controls
      |
      v
Control Intelligence (3B) -----> AI Control Analysis (3B.1)
      |                                    |
      |                                    v
      |                          Analysis History + Governance (3B.2–3B.3)
      v
Optimization Intelligence (3C)
  |-- Pareto per risk (3C.1)
  |-- Portfolio under budget (3C.2)
  `-- Cross-risk strategic ranking (3C.3)
      |
      v
AI Risk Treatment Advisor (3D) -----> Treatment Simulation (3E) -----> Decision Dashboard (3F) -----> Decision Feedback (3G) -----> Decision Log (3A)
```

| Phase | Question | Engine |
|-------|----------|--------|
| 3A | What was decided and who acted? | `decision_log` |
| 3B | What do controls look like and how do they cover risks? | Control intelligence + AI decomposition |
| 3B.2–3B.3 | What did AI analyze and can we audit/replay it? | `control_ai_analysis_history` |
| 3C.1 | Which controls are Pareto-optimal for a risk? | Deterministic `ParetoEngine` |
| 3C.2 | Which controls fit the budget? | Deterministic `PortfolioOptimizer` |
| 3C.3 | Which controls matter strategically enterprise-wide? | Deterministic `CrossRiskOptimizer` |
| 3D | What treatment action should we take? | AI advisory (`AIRiskTreatmentService`) |
| 3E | What happens to residual risk if we apply that action? | Deterministic `RiskTreatmentSimulationService` |
| 3F | How do we present recommendation vs simulation for executives? | Deterministic `RiskTreatmentDashboardService` |
| 3G | How did the human decision perform vs AI/simulation? | Deterministic `RiskTreatmentDecisionFeedbackService` |

---

## Upgrade & migration reference

Run the standard SimpleRisk DB upgrade (`upgrade.php` or Admin → Upgrade Database) until application and database versions match `20260759-001`.

| From | To | Upgrade function | What changes |
|------|-----|------------------|--------------|
| `20260746-001` | `20260747-001` | `upgrade_from_20260746001` | `decision_log` table, `ai_decision_log_enabled`, `ai_decision_manage` |
| `20260747-001` | `20260748-001` | `upgrade_from_20260747001` | `control_optimization_metrics`, `control_risk_coverage`, `control_intelligence_manage` |
| `20260748-001` | `20260749-001` | `upgrade_from_20260748001` | `control_risk_coverage.confidence_score` |
| `20260749-001` | `20260750-001` | `upgrade_from_20260749001` | `control_ai_analysis_history`, `ai_control_analysis_history_enabled` |
| `20260750-001` | `20260751-001` | `upgrade_from_20260750001` | Governance columns on history; raw/diff/retention settings |
| `20260751-001` | `20260752-001` | `upgrade_from_20260751001` | Pareto indexes; `ai_pareto_optimization_enabled` |
| `20260752-001` | `20260753-001` | `upgrade_from_20260752001` | Portfolio indexes; `ai_portfolio_optimization_enabled` |
| `20260753-001` | `20260754-001` | `upgrade_from_20260753001` | Cross-risk permissions; `ai_cross_risk_optimization_enabled` |
| `20260754-001` | `20260755-001` | `upgrade_from_20260754001` | `ai_risk_treatment_enabled` |
| `20260755-001` | `20260756-001` | `upgrade_from_20260755001` | `ai_risk_treatment_simulation_enabled` |
| `20260756-001` | `20260757-001` | `upgrade_from_20260756001` | `ai_risk_treatment_dashboard_enabled` |
| `20260757-001` | `20260758-001` | `upgrade_from_20260757001` | `ai_risk_treatment_decision_feedback_enabled` |
| `20260758-001` | `20260759-001` | `upgrade_from_20260758001` | `ai_decision_feedback_history`, `ai_risk_treatment_calibration_enabled` |

### Feature flags (defaults)

| Setting | Default | Helper | Phase |
|---------|---------|--------|-------|
| `ai_decision_log_enabled` | `0` | `ce_ai_decision_logging_enabled()` | 3A |
| `ai_control_analysis_history_enabled` | `0` | `ce_ai_control_history_enabled()` | 3B.2 |
| `ai_raw_analysis_storage_enabled` | `1` | `ce_ai_raw_analysis_storage_enabled()` | 3B.3 |
| `ai_analysis_diff_enabled` | `1` | `ce_ai_analysis_diff_enabled()` | 3B.3 |
| `ai_history_retention_enabled` | `0` | `ce_ai_history_retention_enabled()` | 3B.3 |
| `ai_control_history_retention_days` | `365` | — | 3B.3 |
| `ai_pareto_optimization_enabled` | `0` | `ce_ai_pareto_optimization_enabled()` | 3C.1 |
| `ai_portfolio_optimization_enabled` | `0` | `ce_ai_portfolio_optimization_enabled()` | 3C.2 |
| `ai_cross_risk_optimization_enabled` | `0` | `ce_ai_cross_risk_optimization_enabled()` | 3C.3 |
| `ai_risk_treatment_enabled` | `0` | `ce_ai_risk_treatment_enabled()` | 3D |
| `ai_risk_treatment_simulation_enabled` | `0` | `ce_ai_risk_treatment_simulation_enabled()` | 3E |
| `ai_risk_treatment_dashboard_enabled` | `0` | `ce_ai_risk_treatment_dashboard_enabled()` | 3F |
| `ai_risk_treatment_decision_feedback_enabled` | `0` | `ce_ai_risk_treatment_decision_feedback_enabled()` | 3G |
| `ai_risk_treatment_calibration_enabled` | `0` | `ce_ai_risk_treatment_calibration_enabled()` | 3G calibration |
| `ai_risk_treatment_portfolio_budget` | unset | — | 3D (optional portfolio context) |
| `ai_use_new_provider_layer` | `0` | `ce_ai_use_new_provider_layer()` | Provider refactor |

### API endpoints

| Method | Path | Permission | Feature flag |
|--------|------|------------|--------------|
| POST | `/api/v2/ai/decision` | `ai_decision_manage` | `ai_decision_log_enabled` (writes) |
| POST | `/api/v2/ai/control-analysis` | `control_intelligence_manage` | AI configured |
| GET | `/api/v2/ai/control-analysis-history` | `control_intelligence_manage` | history enabled for writes |
| GET | `/api/v2/ai/control-analysis-history/compare` | `control_intelligence_manage` | — |
| GET | `/api/v2/ai/optimization/pareto` | `control_intelligence_manage` | `ai_pareto_optimization_enabled` |
| POST | `/api/v2/ai/optimization/portfolio` | `control_intelligence_manage` | `ai_portfolio_optimization_enabled` |
| GET | `/api/v2/ai/optimization/cross-risk` | `control_intelligence_view` / `ai_decision_view` | `ai_cross_risk_optimization_enabled` |
| GET | `/api/v2/ai/risk/treatment` | `ai_decision_view` / `control_intelligence_view` | `ai_risk_treatment_enabled` |
| POST | `/api/v2/ai/risk/treatment/simulate` | `ai_decision_view` / `control_intelligence_view` | `ai_risk_treatment_simulation_enabled` |
| POST | `/api/v2/ai/risk/treatment/simulate/compare` | `ai_decision_view` / `control_intelligence_view` | `ai_risk_treatment_simulation_enabled` |
| POST | `/api/v2/ai/risk/treatment/dashboard` | `ai_decision_view` / `control_intelligence_view` | `ai_risk_treatment_dashboard_enabled` |
| POST | `/api/v2/ai/risk/treatment/decision/feedback` | `ai_decision_manage` | `ai_risk_treatment_decision_feedback_enabled` |
| GET | `/api/v2/ai/risk/treatment/decision/insights` | `ai_decision_view` / `control_intelligence_view` | `ai_risk_treatment_calibration_enabled` |

Fallback: manage permissions (`control_intelligence_manage`, `ai_decision_manage`) grant access where noted.

### Test suite

```bash
docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/ai_decision_log_test.php
docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/control_intelligence_test.php
docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/control_ai_integration_test.php
docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/control_analysis_history_test.php
docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/control_ai_governance_test.php
docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/pareto_engine_test.php
docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/portfolio_optimizer_test.php
docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/cross_risk_optimizer_test.php
docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/ai_risk_treatment_test.php
docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/ai_risk_treatment_simulation_test.php
docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/ai_risk_treatment_dashboard_test.php
docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/ai_risk_treatment_decision_feedback_test.php
docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/scripts/validate_ai_hardening.php
```

### Production enablement (example)

```sql
-- Decision logging
UPDATE settings SET value = '1' WHERE name = 'ai_decision_log_enabled';

-- Control analysis history
UPDATE settings SET value = '1' WHERE name = 'ai_control_analysis_history_enabled';

-- Optimization (enable as needed)
UPDATE settings SET value = '1' WHERE name = 'ai_pareto_optimization_enabled';
UPDATE settings SET value = '1' WHERE name = 'ai_portfolio_optimization_enabled';
UPDATE settings SET value = '1' WHERE name = 'ai_cross_risk_optimization_enabled';

-- AI treatment advisor (requires AI API key)
UPDATE settings SET value = '1' WHERE name = 'ai_risk_treatment_enabled';

-- Treatment simulation (deterministic; no AI key required)
UPDATE settings SET value = '1' WHERE name = 'ai_risk_treatment_simulation_enabled';

-- Executive decision dashboard
UPDATE settings SET value = '1' WHERE name = 'ai_risk_treatment_dashboard_enabled';

-- Post-decision feedback and calibration signals
UPDATE settings SET value = '1' WHERE name = 'ai_risk_treatment_decision_feedback_enabled';
UPDATE settings SET value = '1' WHERE name = 'ai_risk_treatment_calibration_enabled';
```

---

## Phase 3A — Decision Intelligence Foundation

Phase 3A introduces traceability, audit logging, and a decision lifecycle foundation for AI recommendations.

## Decision lifecycle

```
AI Provider
     |
     v
AI Recommendation Event (ai_generated)
     |
     v
Decision Log (decision_log table)
     |
     v
Risk / Control entity linkage (entity_type + entity_id)
     |
     v
User action (accept / reject / modify)
     |
     v
Audit history
```

### Questions this layer answers

1. What did AI recommend?
2. When was it generated?
3. Which provider/model generated it?
4. For which risk/control?
5. Did the user accept, reject, or modify it?
6. What changed after applying the recommendation? *(before_state / after_state — populated in later phases)*
7. Who made the decision?

## Feature flag

| Setting | Default | Behavior |
|---------|---------|----------|
| `ai_decision_log_enabled` | `false` | When `false`, no `decision_log` writes occur |

Helper: `ce_ai_decision_logging_enabled()`

## Database schema

Table: `decision_log`

| Column | Type | Purpose |
|--------|------|---------|
| `id` | INT PK | Decision log entry ID (used as `recommendation_id`) |
| `entity_type` | VARCHAR(50) | e.g. `ai_recommendation`, `risk`, `control` |
| `entity_id` | INT NULL | Linked entity ID |
| `decision_type` | VARCHAR(50) | Event type (see below) |
| `before_state` | JSON | State before user action |
| `after_state` | JSON | State after user action |
| `ai_recommendation` | TEXT | Full recommendation text (generation events only) |
| `user_action` | VARCHAR(50) | `accepted`, `rejected`, `edited` |
| `user_id` | INT | Acting user |
| `provider` | VARCHAR(50) | AI provider ID |
| `model` | VARCHAR(100) | Model name |
| `metadata` | JSON | Extra context (e.g. `recommendation_id`) |
| `created_at` | TIMESTAMP | Event timestamp |

Indexes: `idx_entity`, `idx_created`, `idx_decision_type`

Migration: `upgrade_from_20260746001` → version `20260747-001`

## Event types

| `decision_type` | Trigger | Notes |
|-----------------|---------|-------|
| `ai_generated` | Successful recommendation generation | Stores full HTML recommendation |
| `ai_viewed` | User views AI recommendations page | Does **not** store HTML again |
| `ai_accept` | API accept action | `user_action = accepted` |
| `ai_reject` | API reject action | `user_action = rejected` |
| `ai_modify` | API modify action | `user_action = edited` |
| `control_ai_analyzed` | Control AI analysis completes | Includes `analysis_history_id` when history enabled |
| `control_pareto_generated` | Pareto API with `audit=true` | Portfolio/cross-risk use separate types |
| `control_portfolio_optimization_generated` | Portfolio API with `audit=true` | |
| `control_cross_risk_optimization_generated` | Cross-risk API with `audit=true` | |
| `risk_treatment_recommended` | Risk treatment advisor call | Logged when `ai_decision_log_enabled=1` |
| `risk_treatment_simulated` | Treatment simulation API call | Logged when `ai_decision_log_enabled=1` |
| `risk_treatment_compared` | Multi-scenario comparison API call | Logged when `ai_decision_log_enabled=1` |
| `risk_treatment_dashboard_generated` | Decision dashboard API call | Logged when `ai_decision_log_enabled=1` |
| `risk_treatment_decision_feedback` | Human decision feedback evaluation | Logged when `ai_decision_log_enabled=1` |

## Core components

| File | Role |
|------|------|
| `includes/ce_ai/models/AIDecisionEvent.php` | DTO for decision events |
| `includes/ce_ai/optimization/DecisionLogService.php` | Persist and query decision log |
| `includes/ce_ai/services/RecommendationService.php` | Logs `ai_generated` after success |
| `artificial_intelligence/index.php` | Logs `ai_viewed` on page view |
| `api/v2/ai/decision.php` | Accept/reject/modify API placeholder |
| `api/v2/includes/ai_decision.php` | API handler + RBAC |

## API — POST `/api/v2/ai/decision`

**RBAC:** `ai_decision_manage` (or `ai_access` as fallback). For `entity_type=risk`, also requires `riskmanagement`.

**Request:**

```json
{
  "action": "accept",
  "entity_type": "risk",
  "entity_id": 123,
  "recommendation_id": 456
}
```

**Response (success):**

```json
{
  "status": 200,
  "status_message": "SUCCESS",
  "data": {
    "decision_log_id": 789,
    "decision_type": "ai_accept",
    "user_action": "accepted",
    "entity_type": "risk",
    "entity_id": 123
  }
}
```

Unauthorized users receive HTTP 403.

## Permissions

| Permission | Purpose |
|------------|---------|
| `ai_access` | View AI menu (existing) |
| `ai_decision_manage` | Record accept/reject/modify; manage-level optimization APIs |
| `ai_decision_view` | Read-only optimization/treatment views (3C.3, 3D) |
| `control_intelligence_manage` | Control analysis, Pareto, portfolio APIs |
| `control_intelligence_view` | Cross-risk ranking, treatment advisor (fallback) |

---

## Phase 3B — Control Intelligence

Phase 3B adds structured control metadata, risk↔control coverage mapping, and AI control decomposition.

| Component | Path |
|-----------|------|
| `Control` / `ControlCoverage` DTOs | `includes/ce_ai/models/` |
| `ControlIntelligenceService` | metrics + coverage persistence |
| `ControlAnalysisService` | AI analysis (no auto DB writes) |
| `ControlDecompositionPromptBuilder` | JSON-only AI prompt |
| API | `POST /api/v2/ai/control-analysis` |

### Tables

- `control_optimization_metrics` — cost, DE/OCE/CE scores, risk reduction per control
- `control_risk_coverage` — control↔risk effectiveness mapping

### RBAC

`control_intelligence_manage` (fallback: `ai_decision_manage`)

Migration: `upgrade_from_20260747001` → `20260748-001`

### Phase 3B.1 — Quality Hardening

| Enhancement | Detail |
|-------------|--------|
| CE consistency | `CE = 1 - ((1-DE)*(1-OCE))`; auto-correct if AI CE off by >0.05 |
| Versioning | `AIControlAnalysisConfig` — analysis v1.0, prompt `control-analysis-v1` |
| Coverage confidence | `confidence_score` column; AI=0.5, manual=1.0, imported=0.9, inferred=0.4 |
| RBAC scope | `rbac_can_access_control()` — GLOBAL, owner, team, linked risk scope |
| Integration tests | `tests/control_ai_integration_test.php` — mock provider, full flow |

Migration: `upgrade_from_20260748001` → `20260749-001`

### Phase 3B.2 — Control Analysis History

Permanent audit trail for AI control analysis (`control_ai_analysis_history`), input hashing, compare API, feature flag `ai_control_analysis_history_enabled`.

Migration: `upgrade_from_20260749001` → `20260750-001`

### Phase 3B.3 — AI Analysis Governance

Raw response storage, failed analysis history, coverage snapshots, processing time, diff engine, retention foundation.

Migration: `upgrade_from_20260750001` → `20260751-001`

## Phase 3C.1 — Pareto Frontier Engine

Phase 3C.1 identifies **non-dominated controls** for a given risk — controls where no other candidate is strictly better across all optimization dimensions.

### Purpose

Answer: *For controls covering a risk, which provide the best trade-off between lowest cost, highest risk reduction, highest CE, and highest confidence?*

### Algorithm

A control **A dominates** control **B** when:

- `A.cost <= B.cost`
- `A.riskReduction >= B.riskReduction`
- `A.ceScore >= B.ceScore`
- `A.confidenceScore >= B.confidenceScore`
- At least one dimension is **strictly** better

The Pareto frontier is the set of controls not dominated by any other candidate. Equal score tuples are deduplicated deterministically (lowest `control_id` kept).

Pure calculation in `ParetoEngine` — no database access, fully unit-testable.

### Input sources

| Source | Fields used |
|--------|-------------|
| `control_risk_coverage` | `control_id`, `risk_id`, `effectiveness`, `confidence_score`, `source` |
| `control_optimization_metrics` | `cost`, `risk_reduction`, `ce_score`, `de_score` |

**Normalization fallbacks:**

| Missing field | Fallback |
|---------------|----------|
| `cost` | High sentinel (excluded from appearing artificially cheap) |
| `risk_reduction` | Coverage `effectiveness` |
| `ce_score` | Coverage `effectiveness` (normalized 0–1) |
| `confidence_score` | `0.5` or source-based default |

### Components

| File | Role |
|------|------|
| `ControlOptimizationScore` | Optimization DTO (`fromArray` / `toArray`) |
| `ParetoEngine` | Non-dominated set computation |
| `ControlOptimizationService` | DB load + normalization + Pareto orchestration |
| `api/v2/includes/ai_optimization.php` | REST endpoint |

### Feature flag

| Setting | Default | Behavior |
|---------|---------|----------|
| `ai_pareto_optimization_enabled` | `0` | `0` = API returns disabled; `1` = compute frontier |

Helper: `ce_ai_pareto_optimization_enabled()`

### API usage

```
GET /api/v2/ai/optimization/pareto?risk_id=123
GET /api/v2/ai/optimization/pareto?risk_id=123&audit=true
```

**Permission:** `control_intelligence_manage` (fallback: `ai_decision_manage`)

**Scope:** `user_can_access_risk_in_scope()` when `risk_id` is supplied.

**Audit logging:** Only when `audit=true` AND `ai_decision_log_enabled=true` — writes `control_pareto_generated` to `decision_log`.

### Output example

```json
{
  "status": "ok",
  "risk_id": 123,
  "count": 2,
  "candidate_count": 8,
  "pareto_controls": [
    {
      "control_id": 10,
      "cost": 5000,
      "risk_reduction": 80,
      "ce_score": 0.85,
      "confidence_score": 0.9
    },
    {
      "control_id": 15,
      "cost": 12000,
      "risk_reduction": 92,
      "ce_score": 0.91,
      "confidence_score": 0.7
    }
  ]
}
```

### Migration

`upgrade_from_20260751001` → `20260752-001`

Adds indexes:

- `control_risk_coverage.idx_crc_control_risk (control_id, risk_id)`
- `control_optimization_metrics.idx_com_entity (entity_type, entity_id)`

### Limitations

- No UI yet — API only
- Single-risk Pareto via API; portfolio merge available in service (`getPortfolioPareto`)
- Does not auto-apply controls or create mitigations
- Does not call AI providers

## Phase 3C.2 — Portfolio Control Optimization Engine

Phase 3C.2 selects an **optimal control portfolio** across multiple risks under a fixed budget — decision support only, no auto-apply.

### Objective

Answer: *Given a portfolio of risks and a limited budget, which combination of controls provides the highest overall risk reduction?*

### Algorithm

Deterministic **greedy optimization** (not ML):

1. **Pareto filter** — remove dominated controls via `ParetoEngine::compute()`
2. **Efficiency score** — `(risk_reduction × confidence_score × coverage_count) / cost`
3. **Sort** descending by efficiency (tie-break: lowest `control_id`)
4. **Greedy select** while `total_cost <= budget`
5. **Risk reduction estimate** — marginal contribution per newly covered risk (no double counting)

### Edge cases

| Case | Behavior |
|------|----------|
| Zero budget | Empty portfolio |
| Missing cost | Excluded from automatic selection |
| Duplicate risk coverage | Counted once in reduction estimate |
| Multi-risk control | Counted once; `coverage_count` boosts efficiency |
| No candidates | Empty result |

### Data sources

| Table | Fields |
|-------|--------|
| `control_risk_coverage` | `control_id`, `risk_id`, `effectiveness`, `confidence_score` |
| `control_optimization_metrics` | `cost`, `risk_reduction`, `ce_score`, `de_score` |

### Components

| File | Role |
|------|------|
| `PortfolioOptimizationResult` | Result DTO |
| `PortfolioOptimizer` | Greedy budget optimizer |
| `PortfolioOptimizationService` | DB load + orchestration |
| `api/v2/includes/ai_portfolio_optimization.php` | REST endpoint |

### Feature flag

| Setting | Default | Behavior |
|---------|---------|----------|
| `ai_portfolio_optimization_enabled` | `0` | `0` = API disabled; `1` = enable optimizer |

Helper: `ce_ai_portfolio_optimization_enabled()`

### API usage

```
POST /api/v2/ai/optimization/portfolio
Content-Type: application/json

{
  "risk_ids": [1, 2, 3],
  "budget": 500000,
  "audit": true
}
```

**Permission:** `control_intelligence_manage` (fallback: `ai_decision_manage`)

**Scope:** `user_can_access_risk_in_scope()` for every `risk_id`

**Audit:** `audit: true` + `ai_decision_log_enabled=true` → `control_portfolio_optimization_generated`

### Output example

```json
{
  "status": "ok",
  "budget": 500000,
  "selected_controls": [
    {
      "control_id": 100,
      "cost": 50000,
      "risk_reduction": 80,
      "ce_score": 0.85,
      "confidence_score": 0.9,
      "covered_risks": [1, 2, 3]
    }
  ],
  "summary": {
    "selected_count": 5,
    "total_cost": 450000,
    "estimated_risk_reduction": 76,
    "covered_risk_count": 20,
    "coverage_score": 0.6667
  }
}
```

### Migration

`upgrade_from_20260752001` → `20260753-001`

Adds indexes:

- `control_risk_coverage.idx_crc_risk_control (risk_id, control_id)`
- `control_optimization_metrics.idx_com_entity_id_type (entity_id, entity_type)`

### Limitations

- Greedy algorithm — not guaranteed globally optimal (knapsack approximation)
- No UI yet
- Does not modify controls, mitigations, or risk scores
- Does not call AI providers

## Phase 3C.3 — Cross-Risk Control Optimization

Phase 3C.3 ranks controls by **enterprise strategic value** — reuse across risks, impact, and cost efficiency. This is **not** budget optimization (see Phase 3C.2).

### Objective

Answer: *Across the system, which controls provide the highest strategic value based on reuse, coverage, and impact?*

### Reuse concept

A control linked to many risks has higher **reuse_score** (`covered_risk_count`). Strategic prioritization favors controls that amortize investment across the enterprise.

### Scoring model

| Score | Formula |
|-------|---------|
| Reuse | `covered_risk_count` |
| Impact | `avg_risk_reduction × avg_confidence` |
| Cost efficiency | `impact_score / cost` (0 if cost missing) |
| Strategic (final) | `reuse×0.4 + impact×0.4 + efficiency×0.2` |

Sorted descending by `strategic_score`.

### Difference vs portfolio optimization

| Dimension | Portfolio (3C.2) | Cross-risk (3C.3) |
|-----------|----------------|-------------------|
| Question | What to buy under budget? | What matters most strategically? |
| Constraint | Budget limit | None |
| Algorithm | Greedy knapsack + Pareto | Weighted strategic ranking |
| Output | Selected portfolio | Ranked control list |

### Components

| File | Role |
|------|------|
| `CrossRiskControlScore` | Strategic ranking DTO |
| `CrossRiskAggregationService` | Coverage graph aggregation |
| `CrossRiskOptimizer` | Score computation + sort |
| `CrossRiskOptimizationService` | Orchestration + API formatting |

### Feature flag

| Setting | Default | Helper |
|---------|---------|--------|
| `ai_cross_risk_optimization_enabled` | `0` | `ce_ai_cross_risk_optimization_enabled()` |

### API usage

```
GET /api/v2/ai/optimization/cross-risk?risk_ids=1,2,3&limit=20&audit=true
GET /api/v2/ai/optimization/cross-risk?limit=50
```

**Permission:** `control_intelligence_view` (fallback: `ai_decision_view`, or manage permissions)

**Scope:** Risk IDs validated via `user_can_access_risk_in_scope()`; results filtered by control/risk scope.

### Output example

```json
{
  "status": "ok",
  "risk_scope": [1, 2, 3],
  "count": 2,
  "controls": [
    {
      "control_id": 100,
      "covered_risk_count": 35,
      "avg_risk_reduction": 78,
      "avg_confidence": 0.88,
      "reuse_score": 35,
      "impact_score": 68.64,
      "strategic_score": 72.1,
      "risk_ids": [1, 2, 3, 4]
    }
  ]
}
```

### Migration

`upgrade_from_20260753001` → `20260754-001`

- Ensures `idx_crc_control_risk` index
- Adds `control_intelligence_view` and `ai_decision_view` permissions
- Seeds `ai_cross_risk_optimization_enabled = 0`

### Limitations

- Weighted linear model — not ML or simulation
- No UI yet
- Read-only decision support — no auto-apply
- Full-system scan when `risk_ids` omitted may be heavy on large tenants

## Phase 3D — AI Risk Treatment Advisor

Phase 3D is the **first AI-driven decision recommendation** layer. It advises what treatment action to take for a risk — it does **not** execute changes.

### Role of AI vs deterministic engines

| Layer | Question | Engine |
|-------|----------|--------|
| 3C.1 Pareto | Which controls are non-dominated for a risk? | Deterministic |
| 3C.2 Portfolio | Which controls fit the budget? | Deterministic greedy |
| 3C.3 Cross-risk | Which controls matter strategically? | Weighted ranking |
| **3D Treatment** | **What should we do about this risk?** | **AI advisory** |

### Safety constraints

- Read-only and advisory only
- No risk score changes
- No control/mitigation creation or updates
- No auto-apply of recommendations
- Strict JSON validation with safe fallback (`monitor`, confidence `0`)
- `target_control_id` must exist in provided control scope (anti-hallucination)

### Recommendation types

| Action | Meaning |
|--------|---------|
| `enhance_control` | Improve an existing linked control |
| `add_control` | Introduce a new control |
| `accept_risk` | Accept residual risk |
| `transfer_risk` | Transfer risk (e.g. insurance) |
| `monitor` | Continue monitoring (safe fallback) |

### Inputs to AI

Risk summary, linked controls, Pareto results (3C.1), optional portfolio (3C.2), cross-risk ranking (3C.3), and control analysis history (3B.2).

### Feature flag

| Setting | Default | Helper |
|---------|---------|--------|
| `ai_risk_treatment_enabled` | `0` | `ce_ai_risk_treatment_enabled()` |

### API usage

```
GET /api/v2/ai/risk/treatment?risk_id=123
```

**Permission:** `ai_decision_view` (fallback: `control_intelligence_view`, or manage permissions)

**Audit:** Always logs `risk_treatment_recommended` when `ai_decision_log_enabled=true`

### Output example

```json
{
  "status": "ok",
  "risk_id": 123,
  "recommendation": {
    "recommended_action": "enhance_control",
    "target_control_id": 100,
    "confidence": 0.82,
    "reasoning": "Control exists but effectiveness is low while it is Pareto-optimal and widely reused.",
    "supporting_data": {
      "pareto_rank": 1,
      "cross_risk_rank": 3
    }
  }
}
```

### Migration

`upgrade_from_20260754001` → `20260755-001` — seeds `ai_risk_treatment_enabled = 0`

### Limitations

- Requires configured AI provider API key
- Recommendations are advisory — human approval required
- Portfolio context only included when `ai_risk_treatment_portfolio_budget` setting is configured
- Does not execute treatment — use Phase 3E simulation to estimate impact

## Phase 3E — Risk Treatment Simulation Engine

Phase 3E estimates **before/after residual risk** for a proposed treatment action using only provided intelligence data. It is **deterministic** (no LLM) and suitable for audit and decision support.

### Components

| File | Role |
|------|------|
| `includes/ce_ai/services/RiskTreatmentSimulationService.php` | Simulation engine |
| `includes/ce_ai/models/RiskTreatmentSimulationResult.php` | Result DTO |
| `includes/ce_ai/config/RiskTreatmentSimulationConfig.php` | Constants and version |
| `api/v2/includes/ai_risk_treatment_simulation.php` | API handler |
| `api/v2/ai/risk/treatment/simulate.php` | Single-scenario route |
| `includes/ce_ai/models/RiskTreatmentComparisonResult.php` | Multi-scenario comparison DTO |
| `api/v2/ai/risk/treatment/simulate/compare.php` | Comparison route entry |
| `tests/ai_risk_treatment_simulation_test.php` | Unit tests |

### Supported actions

`enhance_control`, `add_control`, `accept_risk`, `transfer_risk`, `monitor`

### Simulation model

1. **Baseline** — `residual_risk_score` (or `residual_risk` / `current_risk`) as before state
2. **enhance_control** — diminishing-return effectiveness gain × coverage × base applicability
3. **add_control** — average peer effectiveness × target coverage (control must be in `allowed_control_ids`)
4. **accept_risk** / **monitor** — minimal or no reduction
5. **transfer_risk** — impact reduction via `calculate_risk()` when likelihood/impact available; fixed factor otherwise
6. **Optimization multipliers** — Pareto rank 1 (+20%), portfolio selected (+10%), cross-risk top 3 (+5%)

### API usage

```
POST /api/v2/ai/risk/treatment/simulate
Content-Type: application/json

{
  "risk_id": 123,
  "recommended_action": {
    "action": "enhance_control",
    "target_control_id": 100
  }
}
```

Optional: pass full `context` object for offline/testing. No AI API key required.

**Permission:** `ai_decision_view` (fallback: `control_intelligence_view`, or manage permissions)

**Audit:** Logs `risk_treatment_simulated` when `ai_decision_log_enabled=true`

### Multi-scenario comparison

Simulates **all valid actions** for a risk and ranks trade-offs:

- `enhance_control` — each linked control in `allowed_control_ids`
- `add_control` — each allowed control not currently effective (&lt;40% or unlinked)
- `accept_risk`, `transfer_risk`, `monitor` — one scenario each

```
POST /api/v2/ai/risk/treatment/simulate/compare
Content-Type: application/json

{ "risk_id": 123 }
```

**Ranking:**

| Key | Selection criteria |
|-----|-------------------|
| `best_scenario` | Lowest `after.risk_score` |
| `most_efficient` | Highest `risk_reduction_absolute / cost` (falls back to highest absolute reduction) |
| `safest` | Highest confidence |

**Audit:** Logs `risk_treatment_compared` when `ai_decision_log_enabled=true`

### Output example

```json
{
  "status": "ok",
  "risk_id": 123,
  "simulation": {
    "scenario": "enhance_control",
    "target_control_id": 100,
    "before": { "risk_score": 12.0 },
    "after": { "risk_score": 10.44 },
    "impact": {
      "risk_reduction_absolute": 1.56,
      "risk_reduction_percent": 13.0
    }
  },
  "confidence": 0.82,
  "explanation": {
    "summary": "Simulated enhance control for control 100 reduces residual risk from 12.00 to 10.44 (1.56 absolute, 13.0%).",
    "factors": ["Enhancing control 100: effectiveness gain 15 pts with coverage 80%."]
  },
  "assumptions": ["Effectiveness improves by up to 15 percentage points."]
}
```

### Migration

`upgrade_from_20260755001` → `20260756-001` — seeds `ai_risk_treatment_simulation_enabled = 0`

### Limitations

- Estimates only — does not modify risks, controls, or mitigations
- Uses heuristic model, not Monte Carlo or CE formula changes
- Insufficient data returns zero-confidence fallback payload

## Phase 3F — Executive Decision Dashboard

Phase 3F synthesizes **AI recommendation (3D)** and **simulation comparison (3E)** into a unified executive dashboard. It does not reinterpret simulation results or generate new recommendations.

### Components

| File | Role |
|------|------|
| `includes/ce_ai/services/RiskTreatmentDashboardService.php` | Dashboard assembler |
| `includes/ce_ai/config/RiskTreatmentDashboardConfig.php` | Version and thresholds |
| `api/v2/includes/ai_risk_treatment_dashboard.php` | API handler |
| `api/v2/ai/risk/treatment/dashboard.php` | Route entry |
| `tests/ai_risk_treatment_dashboard_test.php` | Unit tests |

### API usage

**Orchestrated** (requires `ai_risk_treatment_enabled`, `ai_risk_treatment_simulation_enabled`, AI API key):

```
POST /api/v2/ai/risk/treatment/dashboard
{ "risk_id": 123 }
```

**Pre-computed** (pass 3D + 3E payloads directly — no AI call):

```
POST /api/v2/ai/risk/treatment/dashboard
{
  "risk": { "risk_id": 123, "residual_risk_score": 12.0, ... },
  "recommendation": { "recommended_action": "enhance_control", ... },
  "simulation": { "baseline": {...}, "scenarios": [...], "ranking": {...} }
}
```

**Audit:** Logs `risk_treatment_dashboard_generated` when `ai_decision_log_enabled=true`

### Dashboard sections

| Section | Source |
|---------|--------|
| `summary` | Baseline + min scenario after-score |
| `recommendation_panel` | 3D output + alignment flags |
| `top_scenarios` | 3E ranking lookup |
| `scenarios` | Simplified 3E scenario list |
| `insights` | Deterministic trade-off messages |
| `flags` | `recommendation_mismatch`, `low_confidence`, `high_variance` |

### Migration

`upgrade_from_20260756001` → `20260757-001` — seeds `ai_risk_treatment_dashboard_enabled = 0`

### Limitations

- Assembly only — does not call AI or re-run simulation math when pre-computed payloads supplied
- Orchestrated mode requires both 3D and 3E enabled
- Missing required sections returns fallback payload with null panels

## Phase 3G — Decision Feedback & Calibration

Phase 3G records and evaluates **human treatment decisions** against AI recommendations (3D) and simulation predictions (3E). It does not judge or override human choices.

### Components

| File | Role |
|------|------|
| `includes/ce_ai/services/RiskTreatmentDecisionFeedbackService.php` | Feedback evaluator |
| `includes/ce_ai/config/RiskTreatmentDecisionFeedbackConfig.php` | Tolerance thresholds |
| `api/v2/includes/ai_risk_treatment_decision_feedback.php` | API handler |
| `tests/ai_risk_treatment_decision_feedback_test.php` | Unit tests |

### API usage

```
POST /api/v2/ai/risk/treatment/decision/feedback
{
  "risk": { "risk_id": 123, "risk_name": "..." },
  "decision": {
    "selected_action": "enhance_control",
    "target_control_id": 100,
    "decision_maker": "user@example.com",
    "timestamp": "2026-07-13T12:00:00Z"
  },
  "recommendation": {
    "recommended_action": "monitor",
    "target_control_id": 0,
    "confidence": 0.85
  },
  "simulation": {
    "expected_after_risk_score": 10.0,
    "expected_reduction_percent": 16.67
  },
  "best_scenario": { "action": "enhance_control", "target_control_id": 100 },
  "actual_outcome": {
    "after_risk_score": 9.2,
    "measured_at": "2026-08-01T09:00:00Z"
  }
}
```

Optional `best_scenario` enables `matches_best_scenario` alignment check.

**Permission:** `ai_decision_manage` (fallback: `control_intelligence_manage`)

**Audit:** Logs `risk_treatment_decision_feedback` when `ai_decision_log_enabled=true`

### Evaluation model

| Output | Logic |
|--------|--------|
| `alignment` | Action + control ID match vs recommendation and best scenario |
| `performance` | Actual vs expected after-score (±5% tolerance; lower is better) |
| `decision_quality.score` | Weighted: best-scenario alignment, recommendation match, outcome closeness, confidence |
| `flags` | `recommendation_ignored`, `underperformed`, `overperformed`, `insufficient_data` |
| `learning_signals` | `should_adjust_confidence`, `should_review_model`, notes |

### Migration

`upgrade_from_20260757001` → `20260758-001` — seeds `ai_risk_treatment_decision_feedback_enabled = 0`

### Limitations

- Does not modify risks, controls, or recommendations
- Without `actual_outcome`, performance is `unknown` and quality score is `0.0`
- Learning signals are advisory only — no automatic model retraining

### Calibration layer (3G extension)

When `ai_risk_treatment_calibration_enabled=1`, feedback with outcomes is persisted to `ai_decision_feedback_history` and drives deterministic calibration.

| Component | Role |
|-----------|------|
| `DecisionFeedbackHistoryService.php` | Longitudinal feedback store |
| `RiskTreatmentCalibrationService.php` | Confidence factors ∈ [0.7, 1.2] |
| `DecisionPatternDetector.php` | Repeatable pattern signals |

**Insights API:**

```
GET /api/v2/ai/risk/treatment/decision/insights
```

Returns `summary`, `calibration`, `patterns`, `risk_hotspots`.

**Propagation (ranking/confidence only — never raw CE/DE/OCE or stored risk scores):**

| Consumer | Effect |
|----------|--------|
| Phase 3D `AIRiskTreatmentService` | `confidence × calibration_factor` |
| Phase 3E `ControlOptimizationService` / `PortfolioOptimizer` | `risk_reduction × control_factor` |
| Phase 3E `RiskTreatmentSimulationService` | Scenario ranking penalty for underperforming controls |
| Phase 3F `RiskTreatmentDashboardService` | `calibration_widgets` (trends, alignment, reliability, deviations) |

**Patterns detected:** recommendation ignored with better outcome; followed with worse outcome; control-type underperformance; high-variance risks.

**Migration:** `upgrade_from_20260758001` → `20260759-001`

When calibration is **disabled**, Phase 3G evaluator and all downstream scoring behave exactly as before.

---

## Database tables (Phase 3)

| Table | Phase | Purpose |
|-------|-------|---------|
| `decision_log` | 3A | Audit trail for AI and optimization events |
| `control_optimization_metrics` | 3B | Per-control cost, CE, risk reduction |
| `control_risk_coverage` | 3B | Control↔risk effectiveness mapping |
| `control_ai_analysis_history` | 3B.2+ | AI analysis audit trail with governance columns |
| `ai_decision_feedback_history` | 3G calibration | Post-decision outcomes for calibration learning |

No new tables after 3B.2 except `ai_decision_feedback_history` — 3C through 3G reuse or extend existing data.

## Related documentation

- [AI Multi-Provider Refactor](AI_MULTI_PROVIDER_REFACTOR.md)
- [AI Risk Assistant](risk-management/AI_RISK_ASSISTANT.md)
