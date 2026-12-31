# MBITRisk — Pre-Phase-5 Readiness Audit

**Date:** 2026-10-01
**Scope:** Phase 4 closure, 5-account incident recovery verification, test/migration cleanup safety hardening, Phase 1-4 regression verification. **No Phase 5 implementation.**

---

## 1. Phase 1 status

- SEC-1/2/4/5 fixed; SEC-3 hardened to **deny-on-unscoped** for non-GLOBAL actors (verified in `tests/hardening_phase1to3_test.php`).
- Project foundation (scope columns, lifecycle, `project_security_assessments`) intact.

## 2. Phase 2 status

- Deterministic classification + configurable factors/tiers; **fingerprint**, `classification_calculated`, override + mandatory reason, `project_classification_config_validate()` all verified.

## 3. Phase 3 status

- Templates → risks (canonical `submit_risk`), controls via `framework_control_mappings`, `control_resolution`/`control_id` persisted, generation idempotent.

## 4. Phase 4 status

- Findings/Remediation/Retest/Review/Close/Reopen implemented; unified `project.finding.*` RBAC; canonical audit; evidence via `compliance_files` (SEC-2). Verified by `tests/findings_remediation_phase4_test.php`.

## 5. Known findings

- Phase 4 hardening and findings implementation **PASS**.
- **INCIDENT (OPEN for operational recovery)** — see §6.

## 6. Account incident status

**OPEN — OPERATIONAL RECOVERY REQUIRED.** Five real accounts were deleted by a faulty manual cleanup (`LIKE 'h_%'`) and reconstructed with original IDs:

| id | username | name | email | role_id | role_scopes | change_password |
|---|---|---|---|---|---|---|
| 113 | huongnt56 | Nguyễn Thị Hường | placeholder | 0 (UNKNOWN) | 0 rows | 1 |
| 991006 | hoaivt | Võ Thị Hoài | placeholder | 0 (UNKNOWN) | 0 rows | 1 |
| 991008 | huongtm1 | huongtm1 | placeholder | 0 (UNKNOWN) | 0 rows | 1 |
| 991020 | haidv3 | haidv3 | placeholder | 0 (UNKNOWN) | 0 rows | 1 |
| 991021 | honglv.ho | honglv.ho | placeholder | 0 (UNKNOWN) | 0 rows | 1 |

**Authoritative evidence gathered (none establishes original role/scopes/email):**
- `team.team_leader_user_id` — no matches ⇒ not team leads.
- `review_cycle_centers.center_director_user_id` — no matches ⇒ not center directors.
- `risks.owner/submitted_by`, `documents.*`, `document_exceptions.owner`, `framework_controls.control_owner`, `mitigations.mitigation_owner` — 0 refs.
- `role_scopes` (May 2026 export) — none for these ids.
- `rbac_assignments`, `user_business_roles` — none.
- RBAC audit JSONs (`pre_migration_rbac_audit`, `rbac_audit`, `rbac_phase12_report`, `cmc1_auditor_access_audit`) — no records.
- `risk_to_additional_stakeholder.user_id` = **596 refs**; `audit_log.user_id` = **17 entries** — identities preserved and now resolve to the reconstructed accounts.

**Verdict:** original `role_id`, `role_scopes`, and emails are **UNKNOWN** — must not be guessed. These require manual admin confirmation. Passwords require admin reset.

## 7. Current user records / role_scopes

- 33 users total; the 5 reconstructed accounts exist with original IDs, correct usernames, known names, placeholder emails, `change_password=1`, `role_id=0`, no `role_scopes`.
- `role_scopes` count 306 (baseline 316 — the 10 lost correspond to the 5 accounts × 2 or partial scope rows that cannot be recovered).

## 8. Current test cleanup patterns

- Phase 1–4 test files: **exact-ID cleanup** for users/role_scopes/projects (tracked inserted IDs; no wildcards).
- Removed the two defensive `LIKE` project cleanups from hardening/findings tests (they were no-ops on encrypted project names but violated the no-wildcard rule).
- Pre-existing third-party tests use exact-ID or non-identity wildcards (e.g., AI flow test on `ai_systems.name`), out of scope.

## 9. Migration safety

- Migrations 126–129 + apply scripts: **no DELETE/TRUNCATE/DROP**; only CREATE/ALTER/INSERT; the single `UPDATE projects SET classification_calculated` is non-identity and safe; idempotent; re-run verified.

## 10. RBAC safety

- Unified RBAC authoritative; no `permission_to_user`/`$_SESSION` reintroduction; findings use `project.finding.*` + project scope.

## 11. Audit trail status

- Canonical `audit_log` preserved; the 5 accounts' 17 historical entries remain (user_id now resolves to reconstructed accounts). No history rewritten.

## 12. Finding/remediation status

- Zero test residue; finding/remediation/retest tables empty after suites; regression green.

## 13. Regression status

- Phase 1/2/3/4 + hardening + findings + CE suites all PASS (verified 2026-10-01).

## 14. Required fixes (this task)

1. Remove wildcard cleanup from my test files (done).
2. Add `docs/engineering/SAFE_TEST_DATA_CLEANUP.md` standard.
3. Add `tests/pre_phase5_readiness_test.php`.
4. Document backup availability.

## 15. Required verification

- 5 accounts exist with original IDs; no duplicate usernames; FK-less refs resolve; change_password=1.
- Full regression.

## 16. Final Phase 5 gate

**BLOCKED — OPERATIONAL RECOVERY REQUIRED** (see readiness report). Admin must confirm/set role_id, role_scopes, and email for the 5 accounts and reset passwords before Phase 5.