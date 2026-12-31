# MBITRisk — Phase 5: Compliance Security Model

Read-only description of the Phase 5 security model (implemented).

---

## 1. Authorization layers

Every operation is authorized by:
1. **Authentication** — session (API v2 `api_v2_is_authenticated`).
2. **Permission (WHAT)** — unified `permissions`/`role_permissions` via `rbac_can`.
3. **Object scope (WHERE)** — `rbac_authorize` with the assignment's project `{center_id, team_id}` (GLOBAL/CENTER/TEAM); unscoped projects visible only to GLOBAL/system-admin (hardened Phase 4 semantics).
4. **Named-role grant** — the assignment itself is the object-level grant: executor actions require `uid == assignee_id`; reviewer actions require `uid == reviewer_id`.

## 2. Permissions (Phase 5)

| Key | Purpose | Grants |
|---|---|---|
| `compliance.view` | view assignments/executions/results in scope | RISK_MANAGER, AUDITOR, TEAM_LEAD (+GLOBAL_ADMIN via system-admin) |
| `compliance.assign` | create/update assignments | RISK_MANAGER |
| `compliance.execute` | start + submit (assignee) | RISK_MANAGER, TEAM_LEAD |
| `compliance.review` | review submitted results (reviewer) | RISK_MANAGER |
| `compliance.finalize` | finalize / reopen (reviewer) | RISK_MANAGER |

No `permission_to_user`, no `$_SESSION['admin']`, no `check_permission()` as authority. SoD is an explicit invariant independent of permission.

## 3. Segregation of Duties

- `reviewer != assignee` enforced server-side at assignment create/update and re-verified at finalize.
- Only the assignee can `start`/`submit`; only the reviewer can `review`/`finalize`/`reopen`.
- An assignee holding `compliance.finalize` still cannot finalize their own execution (named-role check precedes permission).

## 4. State machine (server-side)

```
assigned → in_progress → submitted → under_review → finalized
            ↑                │            │
            └────────────────┴────────────┘ (review reject / reopen → in_progress)
```
Invalid transitions rejected with an explicit error; every transition audited.

## 5. Evidence

Reuses `compliance_files` + `compliance_file_object_authorized` (SEC-2). Executor (tester) and reviewer-in-scope can access; cross-team/cross-center and unscoped users denied (IDOR tested).

## 6. Finding

Created only on `FAIL + finalized`; idempotent (source_type='compliance' + source_id=result_id → one Finding). PASS/Inconclusive produce no Finding.

## 7. Risk / CE boundary

Compliance code never writes `risk_scoring` / `risk_control_effectiveness`, never calls `compute_ce_pipeline`. Verified by test (Risk scores and OCE/CE row counts unchanged after finalization).

## 8. Audit

Canonical `audit_log` via `write_log(assignment_id + 4000, uid, msg, 'compliance_assignment')` plus the existing compliance `test`/`test_audit` events. Events: created, updated, status transitions, execution_started, result_submitted, review:start/reject, finalized, reopened.

## 9. Threats addressed

- IDOR (assignment/audit/result/finding ids cannot bypass authorization) — tested.
- Cross-team/cross-center/project/assessment isolation — tested.
- SoD bypass — tested.
- Finalization bypass — tested.
- Evidence download/overwrite — SEC-2 + finalize state gating.
- Stale session / legacy flags — none used.