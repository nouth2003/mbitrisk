# AI Multi-Provider Refactor & Phase 3 Optimization Foundation

**Status:** Provider layer implemented (feature-flagged); Phase 3A–3D complete — see [AI Decision & Control Intelligence](AI_DECISION_INTELLIGENCE.md)  
**Last updated:** 2026-07-13  
**Scope:** `code-mbrisk/` — SimpleRisk core AI integration + CE optimization hooks

---

## Related documentation

| Doc | Scope |
|-----|-------|
| [AI Risk Assistant (P4)](risk-management/AI_RISK_ASSISTANT.md) | **In-process** CE/ISO assistant (`ce_risk_assistant.php`) — no external LLM |
| [Advanced Risk Intelligence (P3)](risk-management/ADVANCED_RISK_INTELLIGENCE.md) | Overlap, simulation, appetite, decision support |
| [CE Control Optimizer](risk-management/CE_CONTROL_OPTIMIZER.md) | Control optimization engine |
| [AI Decision & Control Intelligence (Phase 3A–3D)](AI_DECISION_INTELLIGENCE.md) | Decision log, control intelligence, optimization engines, treatment advisor |
| This document | **External LLM** integration (Anthropic today) → multi-provider + CE AI module |

P3/P4 CE intelligence and external LLM integration converge in Phase 3 via `DecisionLogService`, `ParetoEngine`, `CrossRiskOptimizer`, and `ControlAnalysisService`. All are implemented under `includes/ce_ai/`; enable per feature flag in [AI_DECISION_INTELLIGENCE.md § Upgrade](AI_DECISION_INTELLIGENCE.md#upgrade--migration-reference).

---

## 1. Current state summary

1. **Two-tier architecture**: core in `includes/artificial_intelligence.php`; licensed extra in `extras/artificial_intelligence/` (not in repo) owns risk/document AI icons and per-feature toggles.
2. **Single provider**: `ClaudeAPIClient` hardcodes Anthropic URL, model `claude-3-7-sonnet-20250219`, headers, and response shape (`content[0].text`).
3. **Config**: plaintext `anthropic_api_key` in `settings` table; model and base URL are not persisted.
4. **Orchestration**: `ask_anthropic_for_recommendations()` embeds a 3-turn prompt chain and HTML output contract inline.
5. **Call sites**: admin key UI, cron (`cron/cron_ai.php`), API v2 (`GET /ai/recommendations`), recommendations page (`artificial_intelligence/index.php`).
6. **Parser**: `sanitize_json_response()` in `includes/functions.php` exists but is **unused** in core; recommendations echo raw HTML.
7. **Bottleneck**: no provider interface, no structured decision/optimization data model.
8. **Phase 3 blocker**: AI output is ephemeral HTML in `ai_display_recommendations` — not structured, not traceable, not linkable to controls/risks.
9. **Extra gap**: admin references undefined extra functions when `extras/artificial_intelligence/` is absent; all extra hooks must use `function_exists()` guards.
10. **Deploy constraint**: incremental phases; Anthropic remains default until explicitly switched.

### Phase 3 overlay (implemented)

Structured control analysis, optimization engines, and treatment advisory live in `includes/ce_ai/` behind feature flags. See [AI_DECISION_INTELLIGENCE.md](AI_DECISION_INTELLIGENCE.md). Legacy HTML recommendations (`ai_display_recommendations`) remain on the original path unless `ai_use_new_provider_layer=1`.

### Key files (current)

| File | Role |
|------|------|
| `admin/artificial_intelligence.php` | Config UI + POST handlers (extra lifecycle, API key, org context) |
| `includes/artificial_intelligence.php` | `ClaudeAPIClient`, context UI, recommendation pipeline |
| `cron/cron_ai.php` | Minutely cron; regenerates recommendations when context changes |
| `api/v2/includes/artificial_intelligence.php` | `api_v2_ai_recommendations()` |
| `artificial_intelligence/index.php` | Displays cached HTML recommendations |
| `includes/functions.php` | `artificial_intelligence_extra()`, `sanitize_json_response()` |

### Configuration model (current)

All values stored in the `settings` table via `get_setting()` / `update_setting()`:

```json
{
  "extra_artificial_intelligence": "true|false",
  "anthropic_api_key": "<plaintext>",
  "ai_display_recommendations": "<HTML blob>",
  "ai_context_last_saved": "<unix timestamp>",
  "ai_context_last_updated": "<unix timestamp>",
  "ai_context_org_name": "<json-encoded>",
  "ai_context_<field>": "..."
}
```

There is no `provider`, `model`, or `base_url` setting today.

### Data flow (current)

```
Admin → save API key → ClaudeAPIClient::test() → update_setting("anthropic_api_key")
Admin → save context → update_posted_settings_values(..., "ai_context_")
Cron / API → generate_anthropic_message_context() → ask_anthropic_for_recommendations()
           → 3× callClaudeAPI() → update_setting("ai_display_recommendations")
UI → get_setting("ai_display_recommendations") → echo HTML (unescaped)
```

### Anthropic coupling points

| Location | Coupling |
|----------|----------|
| `ClaudeAPIClient::$url` | `https://api.anthropic.com/v1/messages` |
| `ClaudeAPIClient::$model` | Hardcoded model ID |
| HTTP headers | `x-api-key`, `anthropic-version: 2023-06-01` |
| Response parsing | `$result['content'][0]['text']` |
| Setting name | `anthropic_api_key` |
| Function names | `generate_anthropic_*`, `ask_anthropic_*` |
| Admin UI | Anthropic-specific labels and console links |

### Functions defined in core

| Symbol | File |
|--------|------|
| `ClaudeAPIClient` | `includes/artificial_intelligence.php` |
| `display_anthropic_api_key_input()` | same |
| `display_artificial_intelligence_add_context()` | same |
| `get_artificial_intelligence_context_parameter_array()` | same |
| `generate_anthropic_message_context()` | same |
| `ask_anthropic_for_recommendations()` | same |
| `display_artificial_intelligence_icon()` | same (delegates to extra) |
| `artificial_intelligence_extra()` | `includes/functions.php` |
| `api_v2_ai_recommendations()` | `api/v2/includes/artificial_intelligence.php` |

### Functions expected from extra (not in repo)

- `enable_artificial_intelligence_extra()` / `disable_artificial_intelligence_extra()`
- `display_artificial_intelligence_settings()` / `update_artificial_intelligence_settings()`
- `display_artificial_intelligence()` / `artificial_intelligence_display_icon()`
- `get_artificial_intelligence_routes()`

Language keys `EnableAIAssistanceForRiskData` and `EnableAIAssistanceForDocumentData` imply the extra implements per-domain AI toggles and likely uses `sanitize_json_response()` for structured risk/document responses.

---

## 2. Target architecture

### 2.1 Provider layer

```
includes/ce_ai/
  contracts/
    AIProviderInterface.php
    AIChatMessage.php
    AICompletionOptions.php
    AICompletionResult.php
  providers/
    AnthropicProvider.php          # extracted from ClaudeAPIClient
    OpenAICompatibleProvider.php   # Ollama, LM Studio, vLLM
  AIProviderFactory.php
```

```php
interface AIProviderInterface {
    public function getId(): string;
    public function test(): bool;
    public function complete(array $messages, AICompletionOptions $options): AICompletionResult;
}
```

### 2.2 Service layer

```
includes/ce_ai/services/
  RecommendationService.php       # replaces ask_anthropic_for_recommendations orchestration
  ControlAnalysisService.php      # implemented — control decomposition (Phase 3B)
  AIRiskTreatmentService.php      # implemented — treatment advisor (Phase 3D)
  RiskSemanticService.php         # stub — risk embedding/summary (future)
```

### 2.3 Prompt layer

```
includes/ce_ai/prompts/
  ContextPromptBuilder.php              # from generate_anthropic_message_context
  RecommendationPromptBuilder.php       # 3-turn chain templates
  ControlDecompositionPromptBuilder.php # implemented (Phase 3B)
```

### 2.4 Parser layer

```
includes/ce_ai/parser/
  HtmlResponseParser.php
  JsonResponseParser.php              # refactor sanitize_json_response
  SafeExtractionEngine.php            # JSON fence detection, retry hints, fallbacks
```

### 2.5 Optimization layer (implemented)

```
includes/ce_ai/optimization/
  ParetoEngine.php              # Phase 3C.1
  PortfolioOptimizer.php        # Phase 3C.2
  CrossRiskOptimizer.php        # Phase 3C.3
  DecisionLogService.php        # Phase 3A
includes/ce_ai/models/
  Control.php, ControlCoverage.php, AIDecisionEvent.php
  ControlOptimizationScore.php, PortfolioOptimizationResult.php
  CrossRiskControlScore.php, RiskTreatmentRecommendation.php
```

See [AI_DECISION_INTELLIGENCE.md](AI_DECISION_INTELLIGENCE.md) for APIs, migrations (`20260747` → `20260755`), and feature flags.

### Target config schema

```json
{
  "provider": "anthropic",
  "api_key": "...",
  "model": "claude-3-7-sonnet-20250219",
  "base_url": "https://api.anthropic.com/v1/messages"
}
```

Stored as individual `settings` keys: `ai_provider`, `ai_api_key`, `ai_model`, `ai_base_url`. Dual-read/write `anthropic_api_key` during migration.

---

## 3. Step-by-step refactor plan

### Phase 1 — Safe extraction (no behavior change)

| Action | From | To |
|--------|------|-----|
| Extract class | `includes/artificial_intelligence.php` L15–185 | `includes/ce_ai/providers/AnthropicProvider.php` |
| Rename | `ClaudeAPIClient` | `AnthropicProvider` |
| Backward compat | `includes/artificial_intelligence.php` | `class_alias(AnthropicProvider::class, 'ClaudeAPIClient')` |
| Bootstrap | new | `includes/ce_ai/bootstrap.php` |

**Deliverable:** zero functional change; all existing call sites work.

### Phase 2 — Introduce interface

1. Create `AIProviderInterface` + DTOs
2. `AnthropicProvider implements AIProviderInterface`
3. Add `AIProviderFactory`
4. `ask_anthropic_for_recommendations()` uses factory internally; keep function name and signature

### Phase 3 — Config abstraction

Replace `get_setting("anthropic_api_key")` with `AIConfigRepository::getApiKey()` at:

- `includes/artificial_intelligence.php`
- `admin/artificial_intelligence.php`
- `cron/cron_ai.php`
- `api/v2/includes/artificial_intelligence.php`
- `artificial_intelligence/index.php`

`AIConfigRepository::getApiKey()` dual-reads `ai_api_key` → fallback `anthropic_api_key`.

Migration in `includes/upgrade.php`: seed `ai_provider=anthropic` when `anthropic_api_key` exists.

### Phase 4 — Prompt extraction

| Old | New | Wrapper kept |
|-----|-----|--------------|
| `generate_anthropic_message_context()` | `ContextPromptBuilder::build()` | Yes |
| `ask_anthropic_for_recommendations()` | `RecommendationService::generate()` | Yes |

Optional aliases: `generate_ai_message_context()`, `ask_ai_for_recommendations()`.

### Phase 5 — Response parser hardening

- `SafeExtractionEngine` replaces direct `$result['content'][0]['text']` access
- `sanitize_json_response()` delegates to `JsonResponseParser`
- `artificial_intelligence/index.php` uses `HtmlResponseParser::sanitizeForDisplay()` (gated by `ai_sanitize_html_output`)

Fallback order: structured path → JSON fence → regex → raw + warning log.

### Phase 6 — Local AI support

`OpenAICompatibleProvider` for Ollama / LM Studio / vLLM:

| Setting | Ollama default | LM Studio default |
|---------|----------------|-------------------|
| `ai_base_url` | `http://127.0.0.1:11434/v1/chat/completions` | `http://127.0.0.1:1234/v1/chat/completions` |
| `ai_model` | user-defined (e.g. `llama3`) | user-defined |

Setting `ai_recommendation_turns`: default `3` for Anthropic, `1` for local (avoid timeouts).

### Phase 7 — Admin UI upgrade

- `admin/partials/ai_provider_settings.php` — provider dropdown, model, base URL, API key, test button
- Refactor `display_anthropic_api_key_input()` → `display_ai_provider_settings()` (keep deprecated wrapper)
- Wrap all extra calls in `function_exists()` guards

---

## 4. Phase 3 optimization hooks

**Implemented.** Tables, services, and APIs are live behind feature flags. This section documents the original design; operational reference is [AI_DECISION_INTELLIGENCE.md](AI_DECISION_INTELLIGENCE.md).

### 4.1 Pareto frontier

```sql
CREATE TABLE control_optimization_metrics (
  id INT AUTO_INCREMENT PRIMARY KEY,
  entity_type ENUM('mitigation','control') NOT NULL,
  entity_id INT NOT NULL,
  cost DECIMAL(12,2) NULL,
  risk_reduction DECIMAL(5,2) NULL,
  ce_score DECIMAL(5,2) NULL,
  de_score DECIMAL(5,2) NULL,
  source ENUM('manual','ai','imported') DEFAULT 'manual',
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY (entity_type, entity_id)
);
```

```php
// includes/ce_ai/optimization/ParetoEngine.php
ParetoEngine::compute(array $controls): array  // non-dominated set
```

`ControlAnalysisService` populates metrics and coverage via `ControlDecompositionPromptBuilder` + `JsonResponseParser` / `SafeExtractionEngine`.

**API:** `GET /api/v2/ai/optimization/pareto?risk_id=` (flag: `ai_pareto_optimization_enabled`)

### 4.2 Decision log

```sql
CREATE TABLE decision_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  entity_type VARCHAR(50) NOT NULL,
  entity_id INT NULL,
  decision_type VARCHAR(50) NOT NULL,
  before_state JSON NULL,
  after_state JSON NULL,
  ai_recommendation TEXT NULL,
  user_action VARCHAR(50) NULL,
  user_id INT NULL,
  provider VARCHAR(50) NULL,
  model VARCHAR(100) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_entity (entity_type, entity_id),
  INDEX idx_created (created_at)
);
```

Log events (opt-in via `ai_decision_log_enabled`, default `false`). Additional event types: `control_ai_analyzed`, `control_pareto_generated`, `control_portfolio_optimization_generated`, `control_cross_risk_optimization_generated`, `risk_treatment_recommended` — see [event catalog](AI_DECISION_INTELLIGENCE.md#event-types).

### 4.3 Cross-risk optimization

```sql
CREATE TABLE control_risk_coverage (
  id INT AUTO_INCREMENT PRIMARY KEY,
  control_id INT NOT NULL,
  risk_id INT NOT NULL,
  effectiveness DECIMAL(5,2) NULL,
  coverage_type ENUM('primary','secondary','compensating') DEFAULT 'primary',
  source ENUM('manual','ai','inferred') DEFAULT 'manual',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY (control_id, risk_id),
  INDEX idx_risk (risk_id),
  INDEX idx_control (control_id)
);
```

```php
CrossRiskOptimizer::findReusableControls(int $riskId): array
CrossRiskOptimizer::scorePortfolio(array $coverages): float
```

**APIs:** `GET /api/v2/ai/optimization/cross-risk`, portfolio `POST /api/v2/ai/optimization/portfolio` — see [AI_DECISION_INTELLIGENCE.md](AI_DECISION_INTELLIGENCE.md).

---

## 5. Exact code changes checklist

### New files

| Path | Phase |
|------|-------|
| `includes/ce_ai/bootstrap.php` | 1 |
| `includes/ce_ai/contracts/AIProviderInterface.php` | 2 |
| `includes/ce_ai/contracts/AIChatMessage.php` | 2 |
| `includes/ce_ai/contracts/AICompletionOptions.php` | 2 |
| `includes/ce_ai/contracts/AICompletionResult.php` | 2 |
| `includes/ce_ai/config/AIConfigRepository.php` | 3 |
| `includes/ce_ai/AIProviderFactory.php` | 2 |
| `includes/ce_ai/providers/AnthropicProvider.php` | 1 |
| `includes/ce_ai/providers/OpenAICompatibleProvider.php` | 6 |
| `includes/ce_ai/client/RetryPolicy.php` | 1 |
| `includes/ce_ai/prompts/ContextPromptBuilder.php` | 4 |
| `includes/ce_ai/prompts/RecommendationPromptBuilder.php` | 4 |
| `includes/ce_ai/services/RecommendationService.php` | 4 |
| `includes/ce_ai/parser/SafeExtractionEngine.php` | 5 |
| `includes/ce_ai/parser/HtmlResponseParser.php` | 5 |
| `includes/ce_ai/parser/JsonResponseParser.php` | 5 |
| `includes/ce_ai/optimization/ParetoEngine.php` | 3 hooks |
| `includes/ce_ai/optimization/DecisionLogService.php` | 3 hooks |
| `includes/ce_ai/optimization/CrossRiskOptimizer.php` | 3 hooks |
| `admin/partials/ai_provider_settings.php` | 7 |

### Modified files

| File | Change | Phase |
|------|--------|-------|
| `includes/artificial_intelligence.php` | bootstrap require; thin wrappers; `ClaudeAPIClient` alias | 1–4 |
| `admin/artificial_intelligence.php` | provider settings UI; `AIConfigRepository`; extra guards | 3, 7 |
| `cron/cron_ai.php` | `AIConfigRepository` + `RecommendationService` | 3–4 |
| `api/v2/includes/artificial_intelligence.php` | same | 3–4 |
| `artificial_intelligence/index.php` | factory test; HTML sanitization | 2, 5, 7 |
| `includes/functions.php` | `sanitize_json_response()` → `JsonResponseParser` | 5 |
| `includes/upgrade.php` | migrations + config seed | 3 |

### Explicitly unchanged

- `extras/artificial_intelligence/` integration hooks
- `ai_display_recommendations` and `ai_context_*` setting keys
- `GET /api/v2/ai/recommendations` route
- RBAC `ai_access` / `check_ai`
- `display_artificial_intelligence_icon()` signature
- P3/P4 CE modules (`ce_risk_intelligence.php`, `ce_risk_assistant.php`)

---

## 6. Risks & mitigations

| Risk | Mitigation |
|------|------------|
| Extra calls `ClaudeAPIClient` | Keep `class_alias` indefinitely |
| Only `anthropic_api_key` in DB | `AIConfigRepository` dual-read |
| 3-turn chain on local LLM | `ai_recommendation_turns` setting |
| HTML XSS from model output | `HtmlResponseParser` allowlist |
| Context PII in debug logs | Remove full-context `write_debug_log`; gate behind `ai_debug_context` |
| Missing extra fatals admin | `function_exists()` on all extra calls |
| Cron cost spike | `ai_cron_enabled` kill switch (optional) |

---

## 7. Deployment strategy

| Step | Deploy | Gate | Rollback |
|------|--------|------|----------|
| 1 | Phase 1 extract + alias | none | revert commit |
| 2 | Phase 2 interface + factory | `ai_provider` unset → anthropic | factory fallback |
| 3 | Phase 3 config + migration | seeds `ai_provider=anthropic` | old key still works |
| 4 | Phase 4 service extraction | wrappers preserve API | revert service layer |
| 5 | Phase 5 parsers | `ai_sanitize_html_output` default off | disable setting |
| 6 | Shadow mode | `ai_shadow_provider` log-only | disable setting |
| 7 | Phase 7 admin UI | admin-only | set `ai_provider=anthropic` |
| 8 | Phase 6 local AI | per-tenant switch | switch back |
| 9 | Phase 3 DB tables | logging off by default | optional drop |

### Shadow mode

After primary `RecommendationService::generate()` completes, optionally run shadow provider and log comparison — **do not** update `ai_display_recommendations` from shadow.

### Verification per phase

| Phase | Test |
|-------|------|
| 1 | API key submit → success alert; `test()` passes |
| 2 | `GET /api/v2/ai/recommendations` → 200 |
| 3 | Install with only `anthropic_api_key` still works |
| 4 | Cron regenerates when context saved > last updated |
| 5 | Recommendations page renders valid HTML |
| 6 | Ollama test connection returns text |
| 7 | Provider switch persists across reload |

### Suggested sprint order

```
Week 1: Phase 1 + 2 + 3  (extract, interface, config — no user-visible change)
Week 2: Phase 4 + 5       (services, parsers)
Week 3: Phase 6 + 7       (local provider, admin UI)
Week 4: Phase 3 hooks     (DB tables, stubs, decision log opt-in)
```

---

## 8. Security notes (current)

| Area | Current state | Target |
|------|---------------|--------|
| API key storage | Plaintext in `settings` | Encrypt at rest (future) |
| Context logging | Full Q&A in `write_debug_log` | Remove or gate |
| Output XSS | Raw HTML echo | `HtmlResponseParser` |
| Permissions | Admin for config; `ai_access` for UI | unchanged |
| Data egress | Lang strings disclose Anthropic | Provider-neutral strings in Phase 7 |

---

## 9. End goal

```
❌ Anthropic-only, tightly coupled, HTML blob, no traceability
✅ AI-agnostic provider layer (Anthropic + OpenAI-compatible local)
✅ Configurable model / endpoint
✅ Structured services + prompt builders
✅ Safe response extraction
✅ Decision log + Pareto + cross-risk schema ready
✅ Anthropic path unchanged by default
✅ Extra module optional / missing-safe
```

---

## 10. Implementation status

| Phase | Status |
|-------|--------|
| 1 — Safe extraction (`AnthropicProvider`, `ClaudeAPIClient` alias) | **Done** |
| 2 — Interface (`AIProviderInterface`, `AIProviderFactory`) | **Done** |
| 3 — Config abstraction (`AIConfigRepository`, migration seeds) | **Done** |
| 4 — Prompt extraction (`ContextPromptBuilder`, `RecommendationPromptBuilder`, `RecommendationService`) | **Done** |
| 5 — Parser hardening (`HtmlResponseParser`, `JsonResponseParser`, `SafeExtractionEngine`) | **Done** |
| 6 — Local AI (`OpenAICompatibleProvider`) | **Done** (opt-in via `ai_provider`) |
| 7 — Admin UI (`admin/partials/ai_provider_settings.php`) | **Done** |
| Phase 3A–3D (decision log, control intelligence, optimization, treatment) | **Done** — [AI_DECISION_INTELLIGENCE.md](AI_DECISION_INTELLIGENCE.md) |

**Rollout gate:** `ai_use_new_provider_layer=0` keeps legacy `ask_anthropic_for_recommendations()` path for HTML recommendations; set to `1` to route through `RecommendationService` + provider factory. Phase 3 features use `includes/ce_ai/` regardless of this flag.
