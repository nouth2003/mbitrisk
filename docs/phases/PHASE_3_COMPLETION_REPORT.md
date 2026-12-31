# MBITRisk — PHASE 3 COMPLETION REPORT

**Phase:** 3 — Security Assessment (templates → risks → Governance controls)
**Date:** 2026-10-01
**Status:** PASS

---

## Executive Summary

Phase 3 delivered the Security Assessment capability that turns a project's intake profile into a concrete risk set backed by the authoritative Governance control library:

- **Control-applicability profiles** (WEB-INTERNET, MOBILE, API, DATA-SENSITIVE, AI, THIRD-PARTY) — configurable lookup data; a project may have multiple.
- **Assessment templates + template items** — risk/requirement items tagged by profile, with framework/control references that resolve to `framework_controls` **via `framework_control_mappings`** (no second control library).
- **Project risk generation** — deterministic creation of `risks` (with `project_id`, team/center, owner) through the **canonical `submit_risk()` + `submit_risk_scoring()`**, one risk per applicable template item per assessment, idempotent.
- **Control assignment** — mapped controls are attached to each generated risk as a **planned** `risk_control_effectiveness` row (CE target-control mechanism; assignment only, no CE computation).
- **Compliance de-duplication** — the duplicated framework/control editing handlers, modals, and JS were removed from `compliance/audit_initiation.php` (Governance is the sole authoritative editor).

No Risk/CE engine, RBAC-core, or Governance semantics were modified.

---

## Files Changed

| File | Change |
|---|---|
| `includes/project_assessment.php` | NEW — profiles, templates, control resolution, risk generation, planned-control assignment, generated-risks listing |
| `includes/project_security.php` | assessment create/update accept `template_id` (validated) |
| `api/v2/includes/projects.php` | NEW handlers: profiles list/get/set, templates list/get, assessment risks list, assessment generate |
| `api/v2/index.php` | 8 new routes |
| `database/migrations/128_security_assessment.sql` | NEW — profiles, profile links, templates, items, to_risks junction, assessment.template_id |
| `scripts/apply_migration_128.php` | NEW — idempotent migration runner |
| `compliance/audit_initiation.php` | Removed `update_framework`/`update_control` handlers + modals + JS (Governance owns control editing) |
| `includes/api.php` | Initiate-audits tree renders framework/control names as inert spans (no edit links) |
| `tests/security_assessment_phase3_test.php` | NEW — Phase 3 test suite |
| `docs/phases/PHASE_3_COMPLETION_REPORT.md` | THIS |

---

## Database Changes (migration 128)

- `project_security_profiles` (code, name, description, enabled) — seeded 6 profiles.
- `project_security_profile_links` (project_id, profile_code) — a project's profiles.
- `project_assessment_templates` (code unique, name, description, enabled, version) — seeded baseline `WEB_BASELINE`.
- `project_assessment_template_items` (template_id, item_type risk|requirement, title, description, profile, framework_id, control_reference, default_likelihood/impact, severity, sort_order) — seeded 10 items (OWASP-flavored; 4 mapped to ISO control reference `4.2`).
- `project_assessment_to_risks` (assessment_id, risk_id, template_item_id, generated_at; PK assessment_id+template_item_id) — idempotency + traceability.
- `project_security_assessments.template_id` (nullable).

All idempotent (`CREATE TABLE IF NOT EXISTS` / `WHERE NOT EXISTS`); re-run reports "already applied".

---

## API Changes

| Endpoint | Purpose | Authz |
|---|---|---|
| `GET /api/v2/profiles` | list applicability profiles | `project.assessment.view` |
| `GET /api/v2/projects/{id}/profiles` | project's profiles | `project.assessment.view` + scope |
| `PUT /api/v2/projects/{id}/profiles` | set profiles | `project.update` + scope |
| `GET /api/v2/project-assessment-templates` | list templates | `project.assessment.view` |
| `GET /api/v2/project-assessment-templates/{id}` | template + items | `project.assessment.view` |
| `GET /api/v2/projects/{id}/assessments/{aid}/risks` | generated risks | `project.assessment.view` + scope + project_id match |
| `POST /api/v2/projects/{id}/assessments/{aid}/generate` | generate risks (template + profiles) | `project.assessment.update` + `submit_risks` + scope |

Assessment create/update also accept `template_id` (validated against templates).

---

## Risk Generation (deterministic, canonical)

`project_assessment_generate_risks($user_id, $assessment_id)`:
1. Loads assessment + project + template; refuses when no template.
2. Determines applicable template items: `profile = 'ALL'` or profile ∈ project's profiles.
3. Per applicable item (one risk per item per assessment, idempotent via `project_assessment_to_risks`):
   - `submit_risk('new', title, 'PSA-{assessment}-{item}', ..., project_id, team_id, owner, ...)` — canonical risk creation.
   - `submit_risk_scoring($risk_id, '5', L, I)` — CLASSIC scoring; L/I from item defaults (1-10) else classification-tier baseline.
   - Control assignment: resolve via `framework_control_mappings` (framework + reference_name; control_number fallback) → insert `risk_control_effectiveness(status='planned')` (CE target-control assignment, no CE computation).
   - Link risk to assessment (`project_assessment_to_risks`).

Baseline L/I per classification: low 2/2, medium 4/4, high 6/6, critical 8/8.

---

## Compliance De-duplication

Removed from `compliance/audit_initiation.php`: `update_framework` + `update_control` POST handlers, `framework--update`/`control--update` modals, the JS that populated them, and their tinyMCE init. Initiate-audits tree renders framework/control names as inert spans. Test editing (`update_test`) and audit initiation remain fully functional. Governance (`governance/index.php` + `/api/governance/*`) is the sole authoritative framework/control editor.

---

## Tests

`tests/security_assessment_phase3_test.php` — all assertions PASS:
- migration/schema (profiles 6, templates 1, items 10, template_id, links, to_risks);
- profile validation (valid/invalid), project profile set/get;
- template list/get;
- assessment create with template (persisted);
- generation requires template; generates exactly the applicable items (6 for WEB-INTERNET+API profile, excluding DATA-SENSITIVE/THIRD-PARTY/AI/MOBILE-only items);
- idempotency (second run: 0 created, 6 existing);
- all generated risks linked to project, CLASSIC L/I scored;
- control resolution (`10, '4.2'` → 8672; unmatched → null);
- 4 planned controls assigned via `framework_control_mappings`.

Cleanup is self-healing: consecutive runs leave `risks` back at baseline (598) with zero `PSA-` orphan rows, zero profile links, zero assessments.

Regression: Phase 1 + Phase 2 suites PASS; `ce_compute_ce_test.php` PASS; compliance initiate-audits tree endpoint works with its standard filters; all changed files `php -l` clean.

---

## Performance

- Generation is O(applicable items); one `submit_risk` + one `submit_risk_scoring` + one control-resolution query + one INSERT per item. Acceptable for baseline template sizes.
- `project_assessment_risks` is a single indexed join (project_assessment_to_risks PK on assessment).
- No new full-table scans or N+1 beyond the linear template-item loop.

---

## Deferred Items (explicitly NOT in Phase 3)

- **Phase 4:** Findings & remediation (open requirements/items become tracked findings).
- **Phase 5:** compliance `project_id` binding, reviewer separation, controlled transitions, evidence hardening.
- **Phase 6:** compliance → CE reconciliation (planned-control assignment already feeds CE's target model).
- **Phase 7:** security gate (uses generated risks/controls/findings).
- **Phase 9:** reporting consolidation; the deferred intake UI form.

---

## Known Findings / Limitations

1. Seed template items reference existing ISO `framework_control_mappings` (`4.2`); organizations should build/maintain their own templates mapped to their control catalog. Unresolved `control_reference`s generate the risk without a planned control and are counted in `unresolved`.
2. Generated risks default to `status='new'` (submit_risk canonical default) and inherit the standard risk approval flow.
3. `project_security_profile_links` has no FK to `projects` (legacy no-FK convention maintained); cleanup is handled at delete in tests.
4. The initiate-audits tree renders framework/control names as non-interactive spans after the edit-UI removal (documented behavior change).

---

## Acceptance Gate

| Gate | Result |
|---|---|
| Architecture (no second control library / risk model / CE engine) | PASS |
| Database (migration 128 idempotent, backward compatible) | PASS |
| Templates + profiles (configurable, project-multi-profile) | PASS |
| Risk generation (deterministic, canonical submit_risk, idempotent) | PASS |
| Control assignment (framework_control_mappings reuse, planned CE) | PASS |
| Compliance de-duplication (duplicate editing removed) | PASS |
| RBAC (project permissions + scope + submit_risks) | PASS |
| Regression (Phase 1/2 suites, CE suite, compliance tree endpoint) | PASS |
| Performance (no material regression) | PASS |
| Documentation (this report) | PASS |

**PHASE 3 GATE: PASS**

## Rollback Considerations

- Re-run `scripts/apply_migration_128.php` (idempotent).
- Manual rollback: drop the 5 new tables, drop `project_security_assessments.template_id`, remove the 8 API handlers/routes, restore the compliance edit handlers/modals (from git history of `compliance/audit_initiation.php`), restore `framework-name`/`control-name` links in `includes/api.php`.
- Generated risks are standard `risks` rows; deleting the `project_assessment_to_risks` junction orphans them from the assessment but leaves the risks valid (they are ordinary project risks).