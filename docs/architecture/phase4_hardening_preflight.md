# MBITRisk — Phase 4 Hardening + Findings & Remediation — Preflight Audit

**Date:** 2026-10-01
**Scope:** Objective A (harden Phase 1/2/3 findings) + Objective B (Phase 4 Findings & Remediation).
**Method:** Read-only preflight against actual code and database. No code changed.

> Note: the prompt referenced `docs/architecture/{executive_summary,gap_analysis,implementation_roadmap}.md`. In this repository those live under `docs/audit/` (they were written by the Phase 0 audit) and were used as the architectural baseline. The phase reports are under `docs/phases/`.

---

## 1. Phase 1 findings (current implementation status)

| Finding | Status as-built | Evidence |
|---|---|---|
| SEC-1 update_test authorization | Fixed (Phase 1) | `compliance/audit_initiation.php` `update_test` requires `edit_tests` + scope |
| SEC-2 evidence object authz | Fixed (Phase 1) | `compliance_file_object_authorized` in `includes/compliance.php`; `compliance/download.php` 404/403 |
| SEC-3 scope isolation | **PASS WITH DEFERRED DEPENDENCY — now being hardened** | `compliance_object_in_user_scope()` returns `true` for objects with NO team links (legacy fallback); this must change |
| SEC-4 legacy session gates | Fixed (Phase 1) | `compliance_user_has_permission()` used across pages/library |
| SEC-5 audit-log offset | Fixed (Phase 1) | `compliance_audit_log_object_id()` used by writers + reader |

**SEC-3 hardening decision (Objective A):** Compliance objects (test/audit) derive scope only from `items_to_teams` → `team` → `center`. With no team links (current production: 2 audits, 4 tests, 0 links), no deterministic scope exists. Per the invariant "unscoped object MUST NOT silently become GLOBAL", the fallback is changed from `allow` to `deny` for non-GLOBAL/non-system-admin actors. GLOBAL/system-admin retain visibility. This is the strongest deterministic containment derivable from existing data. Documented behavior change.

## 2. Phase 2 findings (current implementation status)

| Finding | Status as-built |
|---|---|
| Classification determinism | Deterministic (rules from `security_classification_factors`; tier from `security_classification_tiers`). |
| Explainability/reproducibility | **Partially missing**: `classification_rules` stores matched factors+points, but no config identity (fingerprint) or tier snapshot, so a result is not reproducible if config changes after calculation. |
| Calculated vs override | **Partially missing**: `security_classification` = effective (override ?? auto); auto tier is NOT stored separately; override has no reason field. |
| Config integrity | UNIQUE(factor,value) and UNIQUE(tier_code) exist; NO checks for overlapping/gapped tier ranges, invalid enum references, or point-range sanity. |

**Phase 2 hardening:** add `classification_calculated`, `classification_override_reason`, `classification_config_fingerprint`; persist auto tier + fingerprint; require override reason; add `project_classification_config_validate()` + API + tests; add a `CHECK (min_points <= max_points)` on tiers.

## 3. Phase 3 findings (current implementation status)

| Finding | Status as-built |
|---|---|
| Control resolution explicitness | **Missing**: `project_assessment_to_risks` does not record RESOLVED/UNRESOLVED/NOT_REQUIRED per item; unresolved items are counted but not persisted/exposed per item. |
| No false control coverage | Satisfied: unresolved items get no planned `risk_control_effectiveness` row. |
| Idempotency | Satisfied: PK (assessment_id, template_item_id). Tests cover double-generation. |
| Risk provenance | Satisfied via `risks.project_id` + `project_assessment_to_risks` + `risks.reference_id = 'PSA-{assessment}-{item}'`. Risk-catalog mapping is optional and not part of the template model. |

**Phase 3 hardening:** add `control_resolution` + `control_id` to `project_assessment_to_risks`; populate at generation; expose in API + audit; extend idempotency tests (generate after control resolution / after unrelated project update).

## 4. Database / schema status

- Migrations 126 (foundation), 127 (intake), 128 (assessment) applied; next number available = **129**.
- Migration mechanism = SQL file + idempotent PHP apply script (`scripts/apply_migration_NNN.php`), guarded via `field_exists_in_table`/`table_exists`/`index_exists_on_table`. No second mechanism needed.
- `projects` is empty in production (all risks `project_id=0`); risk table baseline 598 rows.

## 5. Existing Finding / Issue / Remediation / Exception entities

Searched tables and code for `finding|findings|issue|issues|remediation|corrective_action|observation|deficiency|nonconformity|audit finding|test finding`:
- **No existing Finding/Issue/Remediation/Action entity.** No `findings`, `issues`, `corrective_actions` tables.
- `mitigations` = risk-treatment actions (owner, due_date, status) — **risk-specific**, not a project-finding action engine; not reusable as a generic finding remediation (finding may have no risk, and multiple remediations per finding).
- `document_exceptions` (+ `document_exceptions_status`) = the canonical **Exception** model (Governance-owned). Findings will link to it via `exception_id`; no new exception engine.
- `framework_control_test_results` = compliance results (not findings).
- `pending_risks`/`assessments` (A&A) = questionnaire-driven; not findings.

**Decision:** a new canonical `project_findings` model is required and justified (no reusable entity exists). Remediation = new child table (no generic task engine exists). Retest = new child table (no retest concept exists). Evidence reuses `compliance_files` (ref_type `finding`) + the SEC-2 authorization path.

## 6. Existing workflow / status fields

- `test_status` (compliance), `document_exceptions_status`, `risk` status + `risk_lifecycle`, `project_security_assessments.status` (Phase 1 enum), `vrm_assessment` lifecycle. None are a finding lifecycle. Finding statuses are new but modeled on the same controlled-enum + transition-validator pattern.

## 7. Existing audit-trail mechanisms

- Canonical: `write_log($risk_id, $uid, $message, $log_type)` → `audit_log`. Offsets: risks raw, compliance `+1000`, projects `+2000`. **Findings use `+3000`, log_type `finding`.**

## 8. Existing RBAC permissions relevant to findings/remediation

- Catalog has `project.view/create/update/delete`, `project.assessment.*`. **New keys:** `project.finding.view/create/update/assign/retest/close` added to the unified `permissions` table + "Project Security" group + RISK_MANAGER/AUDITOR grants. Object scope = parent project's center/team via `rbac_authorize(resource)`.
- Unscoped findings (project with no center/team) are visible only to GLOBAL/system-admin — consistent with Phase 1/2 hardening.

## 9. Existing notification / task / owner mechanisms

- `notifications` module (`create_notification`) exists (used by risk approval). No generic task engine. Finding ownership is a user-id field; remediation ownership is a user-id field. Notifications for findings are NOT in Phase 4 scope (documented deferral to Phase 8).

## 10. Migration framework used

- `database/migrations/NNN_*.sql` + `scripts/apply_migration_NNN.php` (idempotent, PHP-guarded). **Next: 129.**

## 11. Potential duplicate entities that MUST NOT be created

- `security_risks` / `project_risks` / `assessment_risks` — Phase 3 already uses `submit_risk()`; findings link to `risks` only.
- `project_controls` / `security_controls` / `finding_controls` — findings reference `framework_controls.id` only.
- `finding_ce` / `security_ce` — no CE in findings.
- New exception engine — reuse `document_exceptions`.
- New file storage — reuse `compliance_files` + SEC-2 path.
- New audit log — reuse `audit_log`.
- New RBAC model — reuse unified RBAC.

## 12. Exact proposed Phase 4 architecture

```
PROJECT (center_id/team_id/lifecycle + intake + classification_calculated/override/fingerprint)
  └── project_security_assessments (template_id, status)
        └── project_assessment_to_risks (+ control_resolution, control_id)
              └── risks (project_id, reference_id provenance)
                    └── risk_control_effectiveness (planned controls — CE target)
  └── project_findings  (NEW)
        ├── source_type: assessment|security_test|compliance|security_review|manual_review
        ├── risk_id? control_id? assessment_id? assessment_item_id? exception_id?
        ├── severity: critical|high|medium|low|informational
        ├── status: open|assigned|in_remediation|ready_for_retest|retest_failed|retest_passed|pending_review|closed|reopened
        ├── owner_id (finding owner)
        ├── due_date
        └── project_finding_remediations (owner, due_date, status, completed_at/by, evidence_ref)
        └── project_finding_retests (result pass|fail, reviewer, comment, retested_at)
        └── evidence via compliance_files (ref_type='finding')
        └── exception link via document_exceptions.exception_id
```
- API: `/api/v2/projects/{id}/findings*` with permission + project-scope enforcement.
- Audit: `write_log(finding_id + 3000, uid, msg, 'finding')`.
- No Risk score / OCE / CE mutation from finding create/update.

## 13. Risks / blockers discovered

1. SEC-3 deny-on-unscoped changes compliance list visibility for non-GLOBAL users (production has 0 team links → only GLOBAL/system-admin see compliance objects). Documented; acceptable per the explicit invariant.
2. `mitigations` is risk-specific — do not conflate with finding remediation.
3. `risk_levels` is a score model, not a severity model — finding severity uses a controlled enum.
4. No generic task engine exists — the remediation child table is justified.
5. `projects` is empty, so no backfill risk for the new classification columns; backfill is a safe no-op.
6. Findings evidence via `compliance_files` requires extending `compliance_file_object_authorized` with a `finding` case — this must resolve the parent project's scope + finding/owner grants (SEC-2 lesson).

## 14. STOP-condition review

- No existing Finding/Issue entity conflicts → proceed with new model (documented).
- No existing Remediation/Action engine conflicts → new child table (documented).
- Exception model is compatible (link via id) → no new exception engine.
- Evidence architecture supports object-level authz (SEC-2 path) → extend, not replace.
- Migration framework matches assumptions → 129.
- Risk provenance supports project/assessment relationships → yes (junction + reference_id).
- RBAC can express required scope via project center/team → yes.
- No CE semantic change required → findings do not touch CE.
- No Governance control authority change → findings reference `framework_controls` only.
- No destructive production transformation required → all new columns nullable, tables new.

**Conclusion:** proceed. No stop condition triggers.