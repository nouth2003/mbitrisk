# TEAM 31 RESTORATION ACCEPTANCE RECORD

**Program:** MBITRisk Sequential Remediation  
**Phase:** 3 — Team Restoration Evidence and Team CRUD Audit  
**Date:** 2026-12-13  
**Status:** **ACCEPTED — SEMANTIC-ONLY RESTORATION**  
**Exact recovery possible:** **NO**

---

## 1. Decision

The current Team 31 state is formally accepted as a **semantic-only restoration**.

The Team exists, its membership and role-scope counts match the restored baseline, and it has no Risk or junction relationships. However, the original `role_scopes` row identities, timestamps, and exact membership history cannot be reconstructed from any available source.

No historical Team audit event is fabricated or backfilled.

---

## 2. Current accepted state

```text
team.value = 31
name = Phòng CNTT miền Trung
center_id = 3
team_leader_user_id = NULL
```

```text
user_to_team rows for Team 31 = 12
role_scopes rows for Team 31 = 7
risks.team_id = 31 = 0
risk_to_team rows for Team 31 = 0
mitigation_to_team rows for Team 31 = 0
items_to_teams rows for Team 31 = 0
risk_team_relations rows for Team 31 = 0
```

The restored `role_scopes` rows have IDs `2548`–`2554` and `created_at = 2026-12-12 02:18:06`. These are restoration-time identities, not the original row identities.

---

## 3. Why exact recovery is impossible

| Evidence source | Result |
|---|---|
| `backups` table | **0 rows** |
| `backup_user_to_team` table | Does not exist |
| `backup_role_scopes` for Team 31 | **0 rows** |
| `backup_role_scopes_100` for Team 31 | **0 rows** |
| `rbac_backup/rbac_export_2026-05-25_113605/role_scopes.sql` | 6 rows total; **0 TEAM-scoped rows**; 0 Team 31 rows |
| `rbac_backup/rbac_export_2026-05-25_134248/role_scopes.sql` | 6 rows total; **0 TEAM-scoped rows**; 0 Team 31 rows |
| MySQL binary log | `log_bin = OFF` |
| Team-level audit before Phase 3 | Does not exist |
| `backup_team` | Older snapshot only; name `Phòng CNTT miền Trung - TT VHDVCN`, `center_id = 4`, not the current state |

No available source preserves the original Team 31 membership rows, role-scope primary keys, or timestamps.

---

## 4. What was accepted

- Team 31 exists at the documented current name and Center.
- The 12 memberships and 7 role scopes are semantically plausible and match the sibling Team pattern.
- No Risk or junction relationship was introduced.
- The restored scope set is accepted as the current authorization baseline.
- Exact historical membership and permission history is documented as **unprovable**.

---

## 5. Controls going forward

1. All Team create/update/move/center-change/delete operations write a Team CRUD audit event with actor, timestamp, operation ID, and before/after snapshots.
2. Team DELETE audit events survive the Team row because `team_audit_log` has no foreign key to `team`.
3. Future restoration procedures must preserve original `role_scopes.id` and `created_at` values.
4. Destructive administrative actions must be preceded by an approved backup or enabled binlog with a documented retention window.
5. Team 31 must not be used in destructive tests. Synthetic Teams in `mbrisk_test123` are required.
6. The read-only acceptance check `tests/team31_acceptance_test.php` verifies the accepted state and the absence of Team 31 CRUD audit fabrication.

---

## 6. References

- `POST_REMEDIATION_INDEPENDENT_VERIFICATION_REPORT.md` — V-01, V-09.
- `REMEDIATION_PROGRESS.md` — safety incident and restoration record.
- `PHASE_3_TEAM_RESTORATION_AND_AUDIT_REPORT.md` — Phase 3 implementation and verification.
