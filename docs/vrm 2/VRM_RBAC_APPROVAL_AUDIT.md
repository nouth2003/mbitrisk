# VRM RBAC, Approval Matrix & Audit Log

**Module:** `code-mbrisk/vrm/`  
**Aligned with:** Review Cycle RBAC (`rbac_assignments`, `risks.team_id` semantics via `team.value`)  
**Config:** `RBAC_COMPAT_MODE` in `includes/config.php`

---

## 1. Permission keys (legacy session)

| Key | Purpose |
|-----|---------|
| `vrm_assessment_create` | Create assessments |
| `vrm_assessment_view` | View assessments & reports |
| `vrm_assessment_edit` | Edit draft assessments |
| `vrm_assessment_submit` | Submit for approval |
| `vrm_assessment_approve_level1` | Legacy L1 approve permission |
| `vrm_assessment_approve_level2` | Legacy L2 approve permission |
| `vrm_assessment_reject` | Reject at any level |

Installed via upgrade `upgrade_from_20260515001` or SQL migration.

---

## 2. RBAC functions (`vrm/includes/vrm_rbac.php`)

| Function | Rule summary |
|----------|----------------|
| `rbac_can_create_vrm_assessment` | Admin, permission, COORDINATOR/DH assignment, compat admin |
| `rbac_can_view_vrm_assessment` | Admin, permission, creator, team/center scope, approval chain, compat |
| `rbac_can_edit_vrm_assessment` | Draft + creator/COORDINATOR on team |
| `rbac_can_submit_vrm_assessment` | Draft + creator/COORDINATOR |
| `rbac_can_approve_vrm($user, $assessment, $level)` | `approval_matrix` step + matching `rbac_assignments` |
| `rbac_can_reject_vrm` | Same as approve or `vrm_assessment_reject` |

**Team scope:** `vrm_get_assessment_team_ids()` reads `vendor_risk_items.team_id`, `implementation_team_id`, and optional `linked_risk_id` → `risks.team_id`.

**Not used for authorization:** `approved_by_risk_coord`, `approved_by_team_lead` (metadata / legacy UI only).

---

## 3. Approval matrix (`approval_matrix` table)

- `module = 'vrm'`
- `team_id` — optional; NULL = global default for deployment
- `risk_level` — `low`, `medium`, `high`, `critical`, `any`
- `level` — 1, 2, 3…
- `role_required` — `COORDINATOR`, `DEPARTMENT_HEAD`, `CENTER_DIRECTOR`, …
- `user_id` — optional approver override

Engine: `vrm_get_approval_chain($assessment)` in `vrm_approval_engine.php`.

**Default seed:** L1 COORDINATOR, L2 DEPARTMENT_HEAD, L3 CENTER_DIRECTOR for `high` risk.

**Status flow after approve:**

- Intermediate: `Level{N} Approved`
- Final step: `Approved`
- Reject: `Rejected` at any level

Legacy API levels `risk_coordinator` → 1, `team_leader` → 2.

---

## 4. Audit log (`audit_logs` table)

**Function:** `log_audit_event($user_id, $action, $entity_type, $entity_id, $old, $new)` in `vrm/includes/vrm_audit.php`.

Stores **field-level diff** in `old_value` / `new_value` JSON.

| Action type | When |
|-------------|------|
| `vrm_assessment_create` | New assessment |
| `vrm_assessment_edit` | Update name/year |
| `vrm_assessment_submit` | Draft → Submitted |
| `vrm_assessment_approve` | Level approved |
| `vrm_assessment_reject` | Rejected |

**UI:** `vrm/audit_log.php` — filters: entity, vendor, user, action, date.

**API:** `vrm/api/audit_api.php?action=list`

---

## 5. Migration

Run admin upgrade **or** execute:

`docs/vrm/migrations/001_vrm_rbac_audit_approval_matrix.sql`

Creates: `audit_logs`, `approval_matrix`, `vrm_approval_history`.

---

## 6. API bootstrap

- `vrm_api_json_bootstrap()` — RBAC-aware (preferred)
- `vrm_api_admin_json_bootstrap()` — legacy admin + `RBAC_COMPAT_MODE`

---

## 7. Deployment checklist

1. Run DB upgrade / migration SQL  
2. Assign `rbac_assignments` (COORDINATOR, DEPARTMENT_HEAD, CENTER_DIRECTOR)  
3. Grant VRM permissions to governance roles  
4. Ensure `vendor_risk_items` have `implementation_team_id` / `team_id` set  
5. Tune `approval_matrix` rows per team/risk level  
6. Test with `RBAC_COMPAT_MODE=true`, then disable when logs are clean  

---

## 8. Review Cycle isolation

VRM uses `vrm/includes/vrm_rbac.php` — **not** `includes/rbac.php` (deprecated legacy file). Review Cycle logic in `review_cycles.php` is unchanged.
