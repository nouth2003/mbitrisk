# Review Cycle RBAC & Permissions (Internal)

**Module:** Governance → Review Cycles only (not VRM)  
**Last updated:** 2026-05-15  
**Config:** `RBAC_COMPAT_MODE` in `code-mbrisk/includes/config.php`

---

## 1. Two permission systems (do not confuse them)

| Layer | Storage | Checked via | Purpose |
|-------|---------|-------------|---------|
| **Legacy session permissions** | `permissions` + `permission_to_user` | `has_permission('…')`, `$_SESSION['admin']` | Module entry, create cycles, old approve/reject transitions |
| **RBAC assignments** | `rbac_assignments` | `get_user_assignments()`, `rbac_can_approve_cycle()`, scope filters | Scoped view, list, L1/L2 approval by center/team |

Both can apply to the same user. **Approval authority** for the workflow is RBAC-first; legacy `review_cycle_approve` is only a **compat fallback** when `RBAC_COMPAT_MODE` is `true`.

---

## 2. Legacy permissions (still in use)

| Permission key | Constant | Where used | Behavior |
|----------------|----------|------------|----------|
| `check_governance` | — | `render_header_and_sidebar()` on governance pages | User must have governance access to open Review Cycle UI |
| `review_cycle_create` | `PERMISSION_REVIEW_CYCLE_CREATE` | `create_review_cycle()`, list “Create” button | Create new cycles (Draft) |
| `review_cycle_approve` | `PERMISSION_REVIEW_CYCLE_APPROVE` | `transition_review_cycle()` for status `Approved`/`Rejected` (legacy path); **compat** approve/view when `RBAC_COMPAT_MODE` | Old direct status transitions; fallback approve/view if RBAC missing |
| `admin` (session) | — | Many checks | Full access |

**Important:** `review_cycle_approve` no longer grants **global** view of all cycles (removed in Phase 3). With compat mode it only restores approve/view when the user has **no** matching RBAC assignment.

---

## 3. RBAC roles used by Review Cycles

Defined in `rbac_assignments` (`role`, `scope_type`, `center_id`, `team_id`):

| Role | Scope | Review Cycle responsibility |
|------|-------|------------------------------|
| `GLOBAL_ADMIN` | `GLOBAL` | All cycles, all risks, approve L1/L2 |
| `CENTER_DIRECTOR` | `CENTER` + `center_id` | See cycles for center; approve **Level 2** |
| `DEPARTMENT_HEAD` | `TEAM` + `team_id` | See cycles with risks in team; approve **Level 1** for those risks |
| `COORDINATOR` | `TEAM` + `team_id` | Same **view/list** scope as DH for team risks (approve uses DH rules via `can_approve_level_1` only for `DEPARTMENT_HEAD`) |

**Team on risks:** Always `risks.team_id` (not `risk_to_team`).

**`reviewer_id`** on `review_cycle_risk_approvals`: metadata for UI labels and notifications only — **not** used for permission checks (Phase 2).

---

## 4. Mapping: Legacy → RBAC

| Legacy permission / behavior | Modern replacement | Notes |
|------------------------------|-------------------|--------|
| `review_cycle_create` | User creates cycles as **coordinator**; optional `COORDINATOR` assignment | Create still gated by legacy permission + admin |
| `review_cycle_approve` (L1) | `DEPARTMENT_HEAD` on `risks.team_id` | `rbac_can_approve_cycle($user, $approval, 1)` → `can_approve_level_1()` |
| `review_cycle_approve` (L2) | `CENTER_DIRECTOR` on `cycle.center_id` | `rbac_can_approve_cycle($user, $approval, 2)` → `can_approve_level_2()` |
| `review_cycle_approve` (view all) | **Removed** | Replaced by scoped rules in `review_cycle_user_can_view()` |
| Risk owner sees risks | `risks.owner` in `get_risk_scope_filter()` | Only if `RBAC_COMPAT_MODE` |
| `rbac_user_roles` / `rbac_user_scope` | `rbac_assignments` | `includes/rbac.php` deprecated (Phase 5) |
| `rbac_can_approve()` in `rbac.php` | `rbac_can_approve_cycle()` in `review_cycles.php` | Do not use `rbac.php` in new code |

---

## 5. Central functions (source of truth)

| Concern | Function | File |
|---------|----------|------|
| Risk list / add to cycle scope | `get_risk_scope_filter($user_id, $include_legacy_owner)` | `permissions.php` |
| Single risk in scope | `user_can_access_risk_in_scope($user_id, $risk_id)` | `permissions.php` |
| L1 approve (risk-level) | `can_approve_level_1($user_id, $risk)` | `permissions.php` |
| L2 approve (risk/center-level) | `can_approve_level_2($user_id, $risk)` | `permissions.php` |
| Cycle approve action | `rbac_can_approve_cycle($user_id, $approval, $level)` | `review_cycles.php` |
| View one cycle | `review_cycle_user_can_view($user_id, $cycle)` | `review_cycles.php` |
| List cycles | `get_review_cycles()` → `build_review_cycle_list_visibility()` | `review_cycles.php` |
| User assignments | `get_user_assignments($user_id)` | `rbac_scope.php` |
| Legacy compat logging | `log_rbac_warning($message, $context)` | `rbac_helpers.php` |

---

## 6. `RBAC_COMPAT_MODE`

Defined in `includes/config.php` (default: `true`).

| When `true` | When `false` |
|-------------|--------------|
| `get_risk_scope_filter()` adds `OR risks.owner = user_id` | Scope is team/center/RBAC only |
| `rbac_can_approve_cycle()` allows users with `review_cycle_approve` (logged) | Approve requires RBAC role + scope only |
| `review_cycle_user_can_view()` allows legacy approvers to open cycle (logged) | View requires admin, creator, reviewer row, or RBAC scope |

**Production hardening:** Set `RBAC_COMPAT_MODE` to `false` after all users have `rbac_assignments` and legacy permissions are removed from workflows you no longer need.

---

## 7. Workflow vs permissions

```
Draft → [submit] → Level1 Reviewing → [all L1 approved] → Waiting Level2 → [L2 approved] → Approved
```

| Step | Who can act | Check |
|------|-------------|--------|
| Create / edit Draft | Admin or `review_cycle_create` | Legacy |
| Submit | Cycle creator / governance | Business rules in `validate_cycle_for_submission()` |
| L1 approve/reject per risk | `DEPARTMENT_HEAD` for `risks.team_id` | `rbac_can_approve_cycle(..., 1)` |
| L2 approve/reject cycle | `CENTER_DIRECTOR` for `cycle.center_id` | `rbac_can_approve_cycle(..., 2)` |
| Legacy transition to Approved/Rejected | Admin or `review_cycle_approve` | `transition_review_cycle()` only |

---

## 8. Migration guideline

### 8.1 Assign RBAC (required for production without compat)

1. Ensure table exists: `docs/create_rbac_assignments_table.sql`
2. Use **Admin → User Scope Management** (or API) to insert rows into `rbac_assignments`:
   - Each **Team Leader** → `DEPARTMENT_HEAD`, `scope_type=TEAM`, `team_id=<team>`
   - Each **Center Director** → `CENTER_DIRECTOR`, `scope_type=CENTER`, `center_id=<center>`
3. Ensure every risk in a cycle has `risks.team_id` set before submit.

### 8.2 Map legacy permission holders

| If user has… | Assign… |
|--------------|---------|
| `review_cycle_approve` only (coordinator / risk manager) | Optional: `COORDINATOR` on team(s) for view; approve via DH/CD assignments, not legacy alone |
| Was “see all cycles” via `review_cycle_approve` | `CENTER_DIRECTOR` or `GLOBAL_ADMIN` as appropriate — **no** blanket legacy view |

Script reference (one-time migration): `code-mbrisk/admin/map_users_to_rbac_roles.php` (still writes old tables; prefer User Scope Management for `rbac_assignments`).

### 8.3 Verify

1. User **with** `DEPARTMENT_HEAD` on team A can approve L1 for risks with `risks.team_id = A` even if `reviewer_id` points to another user.
2. User **without** RBAC and **without** `review_cycle_approve` cannot approve.
3. Center director sees cycle in list for their `center_id`.
4. Department head sees cycle only if a risk in the cycle has their `team_id`.
5. Check PHP error log for `[RBAC WARNING]` — should decrease as compat is turned off.

### 8.4 Disable compat

```php
// includes/config.php
define('RBAC_COMPAT_MODE', false);
```

Re-test: coordinators who relied only on `review_cycle_approve` must have proper `rbac_assignments` or they lose approve/view fallback.

---

## 9. Logging

| Event | Log prefix / function |
|-------|------------------------|
| Legacy owner in risk filter | `log_rbac_warning` — `compat_owner_clause` |
| Legacy approve | `log_rbac_warning` — `Legacy approval used` |
| Legacy cycle view | `log_rbac_warning` — `Legacy review cycle view access` |
| Deprecated `rbac.php` call | `log_rbac_warning` — `Deprecated function called` |
| RBAC permission checks (debug) | `permission_log` table via `log_permission_check()` |

---

## 10. Related documentation

- `docs/role_permissions_matrix.md` — enterprise role matrix (broader than Review Cycles)
- `docs/risk-management/review_cycles_documentation.md` — UI/page structure
- `docs/create_rbac_assignments_table.sql` — schema
- `docs/rbac_audit.md` — historical audit (pre-refactor)

---

## 11. Final validation checklist (Review Cycle module)

- [x] Approval uses `rbac_can_approve_cycle` / `can_approve_level_*`
- [x] `reviewer_id` not used as permission gate
- [x] Filtering uses `risks.team_id` (and `risks.center_id` for CD)
- [x] No global view via `review_cycle_approve` alone
- [x] List filtered by creator, reviewer, center, team-in-cycle
- [x] `includes/rbac.php` deprecated, not loaded by app
- [x] Compat mode and logging documented

**Out of scope:** VRM (`vrm/api/approval_api.php`) — separate approval model.
