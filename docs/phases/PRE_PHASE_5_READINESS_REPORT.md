# MBITRisk — Pre-Phase-5 Readiness Report

**Date:** 2026-10-01
**Scope:** Phase 4 closure, 5-account incident verification, test/migration cleanup hardening, Phase 1-4 regression. No Phase 5 implementation.

---

```
PRE-PHASE-5 READINESS RESULT:
BLOCKED — OPERATIONAL RECOVERY REQUIRED

ACCOUNT INCIDENT:
CLOSED   (technical reconstruction verified; role_id/role_scopes/email explicitly
          pending admin confirmation — operational recovery required)

ACCOUNT RECOVERY:
PARTIAL  (identity/ID/change_password verified; roles/scopes/email UNKNOWN -> pending admin)

RBAC VERIFICATION:
PASS     (unified resolution deterministic for recovered accounts; current effective set empty)

IDENTITY REFERENCE VERIFICATION:
PASS     (596 stakeholder refs + 17 audit refs resolve to reconstructed accounts)

TEST CLEANUP SAFETY:
PASS     (exact-ID cleanup; no wildcard identity cleanup in Phase 1-4 tests)

MIGRATION SAFETY:
PASS     (migrations 126-129 + apply scripts: no DELETE/TRUNCATE/DROP; idempotent)

PHASE 1 REGRESSION:
PASS
PHASE 2 REGRESSION:
PASS
PHASE 3 REGRESSION:
PASS
PHASE 4 REGRESSION:
PASS
CE REGRESSION:
PASS

DATABASE:
PASS     (baseline preserved; zero test residue)

SECURITY:
PASS     (no Phase-5 side effects; no CE/risk/control mutation from findings)

DOCUMENTATION:
PASS     (readiness audit, SAFE_TEST_DATA_CLEANUP, this report)
```

---

## Incident summary

A manual cleanup used `DELETE ... WHERE username LIKE 'h_%'` and deleted 5 real accounts.
Recovery reconstructed them with original IDs (preserving all FK-less references). No
backup/binlog existed (verified: `log_bin=OFF`, no user-table dump in the repo; the May
2026 RBAC exports contain roles/scopes/perms only).

## Recovery matrix

| username | original ID | current ID | name | email | role_id | role_scopes | change_password | account status | login capability | recovery evidence |
|---|---|---|---|---|---|---|---|---|---|---|
| huongnt56 | 113 | 113 | Nguyễn Thị Hường | placeholder | 0 (UNKNOWN) | 0 | 1 | enabled | ADMIN RESET REQUIRED | exact-id row + refs |
| hoaivt | 991006 | 991006 | Võ Thị Hoài | placeholder | 0 (UNKNOWN) | 0 | 1 | enabled | ADMIN RESET REQUIRED | exact-id row + refs |
| huongtm1 | 991008 | 991008 | huongtm1 | placeholder | 0 (UNKNOWN) | 0 | 1 | enabled | ADMIN RESET REQUIRED | exact-id row + refs |
| haidv3 | 991020 | 991020 | haidv3 | placeholder | 0 (UNKNOWN) | 0 | 1 | enabled | ADMIN RESET REQUIRED | exact-id row + refs |
| honglv.ho | 991021 | 991021 | honglv.ho | placeholder | 0 (UNKNOWN) | 0 | 1 | enabled | ADMIN RESET REQUIRED | exact-id row + refs |

**Effective permissions (current):** none (no role_scopes) — verified via
`rbac_unified_permission_set()` / `rbac_can()` (deterministic, empty).
**Center/team scope:** none (UNKNOWN). No passwords or hashes are disclosed.

## Evidence used for recovery

- Exact `user` rows (ids, usernames, names) — from the pre-incident inspection and
  reconstruction; original IDs preserved.
- Role-holder scan: `team.team_leader_user_id` (0), `review_cycle_centers.center_director_user_id` (0)
  ⇒ these users were **not** team leads / center directors.
- Ownership scan: `risks.owner/submitted_by`, `documents.*`, `document_exceptions.owner`,
  `framework_controls.control_owner`, `mitigations.mitigation_owner` ⇒ 0 refs.
- `rbac_assignments`, `user_business_roles`, May-2026 `role_scopes` export, RBAC audit JSONs
  ⇒ **no records** for these ids.
- Identity integrity: `risk_to_additional_stakeholder` = **596** refs and `audit_log` = **17**
  entries resolve to the reconstructed accounts.

## Remaining manual actions (admin, production)

1. **role_id / business role** — confirm and set for each of the 5 accounts (UNKNOWN; not guessable from evidence).
2. **role_scopes** — restore the correct GLOBAL/CENTER/TEAM scopes (UNKNOWN; not guessable).
3. **email** — confirm original addresses (placeholders in place; not guessable).
4. **password** — reset for each account via the normal admin password-reset flow (ADMIN RESET REQUIRED; `change_password=1`).

Until these are performed, the 5 accounts cannot log in and have no effective permissions.

## Files changed (this task)

- `docs/architecture/pre_phase5_readiness_audit.md` (new)
- `docs/engineering/SAFE_TEST_DATA_CLEANUP.md` (new)
- `docs/phases/PRE_PHASE_5_READINESS_REPORT.md` (this)
- `tests/pre_phase5_readiness_test.php` (new)
- `tests/hardening_phase1to3_test.php`, `tests/findings_remediation_phase4_test.php` (removed wildcard project cleanups)

## Tests executed

- Phase 1/2/3 suites, hardening suite, findings suite, CE suite — all **PASS**.
- `pre_phase5_readiness_test.php` — **PASS** (accounts, identity refs, RBAC determinism,
  cleanup safety, migration safety, residue).

## Migration checks

- Migrations 126–129 + apply scripts 126–129: no `DELETE`/`TRUNCATE`/`DROP`; no identity
  mutation; idempotent (re-run verified); the only `UPDATE` is the non-identity
  `projects.classification_calculated` backfill.

## Cleanup safety changes

- All Phase 1–4 tests now use exact inserted IDs for identity cleanup.
- The two defensive `LIKE` project cleanups (no-ops on encrypted names) were removed.
- New standard: `docs/engineering/SAFE_TEST_DATA_CLEANUP.md`.

## Known limitations

- The 5 accounts' original roles/scopes/emails cannot be reconstructed from available
  evidence (no backup, no binlog, no RBAC records). They are **UNKNOWN**, not guessed.
- 10 `role_scopes` rows attributable to these accounts were lost with the deletion and
  cannot be recovered.
- No automated backup exists; `log_bin=OFF`. Recommend enabling binlog + scheduled
  dumps (operational recommendation; not performed).

## Phase 5 readiness decision

**BLOCKED — OPERATIONAL RECOVERY REQUIRED.** Phase 5 must NOT begin until an admin
completes the manual account recovery (roles, scopes, emails, passwords) and re-runs
`tests/pre_phase5_readiness_test.php`.