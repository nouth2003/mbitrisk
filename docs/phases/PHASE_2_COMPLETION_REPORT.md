# MBITRisk — PHASE 2 COMPLETION REPORT

**Phase:** 2 — Security Intake (project registration + deterministic Security Risk Classification)
**Date:** 2026-10-01
**Status:** PASS

---

## Executive Summary

Phase 2 delivered the Security Intake capability on top of the Phase 1 Project/Application foundation:

- **Registration fields:** `projects` now carries business/project/technical owners, project type, planned go-live, data classification, internet exposure, criticality, third-party involvement, cloud, AI usage, and privileged access — all server-side validated.
- **Deterministic Security Risk Classification engine:** a configurable, rule-based engine (`security_classification_factors` + `security_classification_tiers` tables) computes a LOW/MEDIUM/HIGH/CRITICAL tier from the intake profile. Classification never relies exclusively on a manual tier; an optional override is explicit, audited, and reversible.
- **APIs:** project create/update accept intake fields and auto-reclassify; dedicated `classify`, `classification-override`, and `classification-config` endpoints.

No Risk, CE, Governance, Compliance, or RBAC-core behavior was changed.

---

## Files Changed

| File | Change |
|---|---|
| `includes/project_intake.php` | NEW — intake enum definitions, `project_intake_extract` (validation), `project_intake_apply`, `classify_project_security_risk` (deterministic engine), `project_intake_classify`, `project_reclassify`, `project_set_classification_override`, `project_intake_config` |
| `includes/project_security.php` | require intake lib; `project_create` validates intake and auto-classifies; `project_update` merges intake fields and reclassifies |
| `api/v2/includes/projects.php` | NEW handlers: `api_v2_project_classification_config`, `api_v2_project_classify`, `api_v2_project_classification_override` |
| `api/v2/index.php` | 3 new routes; `classification-config` registered before `/{id}` to avoid Leaf shadowing |
| `database/migrations/127_security_intake.sql` | NEW — intake columns + config tables + seed rules/tiers |
| `scripts/apply_migration_127.php` | NEW — idempotent migration runner |
| `tests/security_intake_phase2_test.php` | NEW — Phase 2 test suite |
| `docs/phases/PHASE_2_COMPLETION_REPORT.md` | THIS |

---

## Database Changes (migration 127)

`projects` columns (all nullable, backward compatible):
`project_owner`, `technical_owner` (user ids), `project_type` VARCHAR(50), `planned_go_live` DATE, `internet_exposure`, `criticality`, `third_party`, `cloud`, `ai_used`, `privileged_access` VARCHAR(20) enums, plus classification result: `security_classification`, `classification_points`, `classification_rules` (JSON rationale), `classification_override`, `classification_override_by`, `classification_override_at`.

Config tables (configurable policy — not hardcoded):
- `security_classification_factors` (factor, factor_value, points, enabled) — 24 default rules.
- `security_classification_tiers` (tier_code, min_points, max_points, label) — low 0-4 / medium 5-9 / high 10-16 / critical 17+.

Seeds are `INSERT ... WHERE NOT EXISTS`, so they are overridable and idempotent. Migration re-run reports "already applied".

---

## API Changes

| Endpoint | Purpose | Authz |
|---|---|---|
| `GET /api/v2/projects/classification-config` | read config (factors + tiers) | `project.view` |
| `POST /api/v2/projects/{id}/classify` | recompute + persist classification | `project.update` + object scope |
| `POST /api/v2/projects/{id}/classification-override` | set/clear override (`tier` or empty) | `project.update` + object scope |
| `POST /api/v2/projects` (extended) | create with intake fields | `project.create` |
| `PUT /api/v2/projects/{id}` (extended) | update intake fields (auto-reclassify) | `project.update` + object scope |

---

## Classification Engine (deterministic)

- Input: normalized intake profile (factor → value). `data_classification` is resolved from its lookup id to the canonical name (Public/Internal/Confidential/Restricted).
- Sums `points` from every enabled factor whose `factor_value` matches; maps the total to the tier range; stores tier + points + matched-rule rationale (JSON) on the project.
- Deterministic: identical inputs + identical config ⇒ identical result (verified by test).
- Effective tier = `classification_override` if set, else the auto tier. Override is audited via `write_log` (log_type `project`).
- Reclassification runs automatically on create and on any intake-field update; explicit re-run via the `classify` endpoint.

---

## Tests

`tests/security_intake_phase2_test.php` — all assertions PASS:
- migration/schema presence (16 intake columns, 2 config tables, 24 factors, 4 tiers);
- engine: low/medium/high/critical profiles with exact point totals; determinism;
- create with intake → auto tier persisted (high/14, rules JSON, owners, dates);
- invalid enum / invalid date rejected at create;
- update intake → reclassify (high→low on point change); invalid enum rejected;
- override set → effective tier reflects override; clear → returns to auto tier; invalid override rejected.

Cleanup verified (zero leftover projects/users). Regression: Phase 1 suite (`project_security_phase1_test.php`) passes; existing compliance/governance GET endpoints return SUCCESS; all changed files `php -l` clean.

---

## Performance

- Classification is a single config read (24 rows) + per-factor match + tier scan — O(factors). Cached per request where applicable.
- Project list/create/update queries remain indexed; no new N+1 or PHP-side full-table filtering introduced.
- Reclassification is a single UPDATE per project; no impact on Risk/CE paths.

---

## Deferred Items (explicitly NOT in Phase 2)

- **Full intake UI form page** — registration is API-driven; a form UI is deferred until Phase 3 (assessment templates) makes the intake flow cohesive. (Documented limitation.)
- **Risk catalog mapping (`risk_catalog_mapping` reuse)** — roadmap item; belongs to Phase 3 when project risks are generated from the assessment, where the existing risk catalog mapping is reused rather than duplicated.
- **Phase 3+:** assessment templates, automatic risk generation, control applicability, findings, gate, CE reconciliation, reporting consolidation.

---

## Known Findings / Limitations

1. Classification default points are seed policy; business owners should review and tune `security_classification_factors`/`_tiers` before production rollout (they are configurable at runtime, no code change needed).
2. The override is a manual tier and is always audited; it does not bypass the auto computation (points/rules are preserved).
3. UI deferred (see above).

---

## Acceptance Gate

| Gate | Result |
|---|---|
| Architecture (no duplicate models; reuses Project foundation) | PASS |
| Database (migration 127 idempotent, backward compatible) | PASS |
| Intake fields (all registration fields, server-side validated) | PASS |
| Classification engine (deterministic, configurable, not manual-tier-only) | PASS |
| RBAC (existing project permissions + object scope reused) | PASS |
| Security (server-side validation; no new attack surface) | PASS |
| Regression (Phase 1 suite + existing endpoints) | PASS |
| Performance (no material regression) | PASS |
| Documentation (this report) | PASS |

**PHASE 2 GATE: PASS**

## Rollback Considerations

- Re-run `scripts/apply_migration_127.php` (idempotent).
- Manual rollback: drop the 16 `projects` intake columns, drop `security_classification_factors`/`_tiers`, remove the 3 new API handlers/routes, revert the `project_create`/`project_update` extensions.
- Existing projects without intake data are unaffected (all columns nullable).