# RBAC Permission Consolidation & Full Catalog Audit

**Status:** Implemented — **final baseline verified** (`tests/rbac_permission_baseline_test.php`)
**Scope:** Full `permissions` catalog + Business Role Management (`admin/business_role_management.php`)
**Migrations:** `122_vrm_permission_consolidation.sql`, `123_remove_dead_permissions.sql`, `124_group_active_brm_permissions.sql`, `125_remove_legacy_review_cycle_delete.sql`
**Related:** [`RBAC_PERMISSION_STANDARD.md`](./RBAC_PERMISSION_STANDARD.md), [`UNIFIED_RBAC_REFACTOR.md`](./UNIFIED_RBAC_REFACTOR.md), [`RBAC_ROLE_PERMISSION_AUDIT.md`](./RBAC_ROLE_PERMISSION_AUDIT.md)

---

## 1. Summary

| Metric | Before | After |
|--------|-------:|------:|
| Permissions in catalog | 135 | **118** |
| Permission groups | 11 | 11 |
| `role_permissions` rows | 339 | 291 |
| Visible (grouped) permissions in BRM | 75 | **85** |
| Ungrouped permissions in BRM | 60 | **33** |
| Confirmed-dead / legacy-alias-only permissions | 15 | 0 |
| Orphan `role_permissions` / group links | 0 | 0 |

Four migrations cleaned the catalog with **zero capability loss**:

- **Migration 122** — VRM / Third-Party: 37 → 18 canonical keys (removed 19 aliases).
- **Migration 123** — full catalog: removed 14 zero-reference permissions + `view_all_risk`.
- **Migration 124** — grouped the 10 **Category-A** (active + business-configurable) permissions into existing BRM groups (`ai_classification.*` → Artificial Intelligence, `risk.view`/`delete_risk` → Risk Management, `review_cycle_view` → Governance, `admin.roles` → System Administration, `admin_manage` → Risk Management). Visibility only — no role/scopes changes.
- **Migration 125** — removed the obsolete **delete-review-cycle** permission family (`review_cycle_delete` legacy + `review_cycle.delete` alias source) and its dangling `RBAC_UNIFIED_PERMISSION_ALIASES` entry; the delete-review-cycles page is `require_admin`-gated, so no authorization used them.

The RBAC authorization architecture is unchanged:

```
User → user.role_id → role_scopes → role_permissions → permissions
     → rbac_unified_permission_set() → rbac_can() / rbac_authorize()
     → Sidebar (can_show_sidebar_menu) / Page (rbac_page_require_permission) / API (api_rbac_require)
```

Single source of truth: **`role_permissions`**. Legacy `permission_to_user` and `user.admin` are ignored under `RBAC_UNIFIED_STRICT=true`.

---

## 2. Canonical Permission Catalog (118)

### 2.1 Permissions visible in Business Role Management (85)

| Group | Count | Examples |
|-------|------:|----------|
| Governance | 18 | `governance`, `add_new_frameworks`, `view_exception`, `review_cycle_approve`, `review_cycle_create`, `review_cycle_view` |
| Risk Management | 19 | `riskmanagement`, `submit_risks`, `modify_risks`, `close_risks`, `risk.view`, `delete_risk`, `reporting_admin_access`, `admin_manage` |
| Compliance | 9 | `compliance`, `define_tests`, `initiate_audits`, `modify_audits`, `reopen_audits` |
| Asset Management | 1 | `asset` |
| Assessments | 1 | `assessments` |
| Artificial Intelligence | 10 | `ai_access`, `ai_decision_*`, `control_intelligence_*`, `ai_classification.view/create/edit/assess/admin` |
| Risk Execution | 3 | `risk_execution`, `approve_level1`, `approve_level2` |
| Risk Governance | 3 | `risk_governance`, `view_all_risks`, `manage_review_cycle` |
| Risk Reporting | 1 | `risk_reporting` |
| System Administration | 2 | `system_admin`, `admin.roles` |
| VRM / Third-Party | 18 | `vrm.assessment.*`, `thirdparty.*`, `tprm_access` |

### 2.2 Capability-layer / alias-source permissions (33, ungrouped)

These are checked by authorization code or resolved through the alias map but are **not exposed as checkboxes** in Business Role Management (see §7.1). After migrations 124/125 they comprise exactly the audit's Category B (15, system-managed) and Category E (18, aliases):

- **Category B — system-managed capability/template layer (15):** `risk.review`, `risk.approve`, `risk.assign`, `approve_risk`, `review_risk`, `review_risks`, `risk_execution_limited`, `governance.view/audit/reports`, `admin.settings/users/permissions`, `assign_user`, `view_team`
- **Category E — alias sources (18):** `risk.create`, `risk.edit`, `risk.submit`, `risk.delete`, `risk.list`, `risk.dashboard`, `risk.approve.level1/2`, `review_cycle.view/create/update/monitor`, `system.admin`, `reporting.view`, `asset.view/update`, `view_risk`, `edit_risk`

(`review_cycle.delete` and `review_cycle_delete` were removed in migration 125.)

### 2.3 Canonical VRM / Third-Party set (18)

```
vrm.assessment.view          vrm.assessment.create        vrm.assessment.edit
vrm.assessment.submit        vrm.assessment.approve_l1    vrm.assessment.approve_l2
vrm.assessment.reject        vrm.assessment.assign_team_leader
vrm.assessment.assign_reviewer   vrm.assessment.review    vrm.assessment.submit_review
vrm.vendor.catalog_edit      vrm.template.admin
thirdparty.template.view     thirdparty.templateset.view
thirdparty.report.view       thirdparty.audit.view        tprm_access
```

The actual implementation namespace (`vrm.assessment.*`, `thirdparty.*`, `tprm_access`) is retained over a `vrm.risk.*` / `vrm.approval.*` proposal because vendor risk items live **inside assessments** and the code (`vrm/includes/vrm_rbac.php` `VRM_PERM_*`) is built on this model.

---

## 3. Migration 122 — VRM / Third-Party Consolidation

`database/migrations/122_vrm_permission_consolidation.sql`

Removed 19 alias/legacy keys, transferring role assignments to canonical keys (every role already held the canonical target, so no capability changed):

| Removed | Canonical |
|---------|-----------|
| `vrm_assessment_view/create/edit/submit` | `vrm.assessment.view/create/edit/submit` |
| `vrm_assessment_approve_level1/2`, `vrm_assessment_reject` | `vrm.assessment.approve_l1/approve_l2/reject` |
| `vrm_assessment_assign_team_leader/assign_reviewer` | `vrm.assessment.assign_team_leader/assign_reviewer` |
| `vrm_assessment_review/submit_review` | `vrm.assessment.review/submit_review` |
| `third_party_risk.view/create` | `vrm.assessment.view/create` |
| `third_party_risk.update/delete` | `vrm.assessment.edit` |
| `third_party_risk.approve.l1/l2` | `vrm.assessment.approve_l1/approve_l2` |
| `thirdparty.audit_log`, `tprm_audit_log_view` | `thirdparty.audit.view` |

Backup tables: `permissions_backup_122` (19), `role_permissions_backup_122` (38). Idempotent.

---

## 4. Migration 123 — Dead / Legacy Permission Removal

`database/migrations/123_remove_dead_permissions.sql`

Removed 15 permissions confirmed to have **no** reference in active authorization code, configuration (allowlist/baseline/protected), alias target, or test:

| Removed | Reason |
|---------|--------|
| `ai.classification.{create,finalize,review,view}` | Dotted AI namespace unused — the AI Classification module uses `ai_classification.*` |
| `ai.rule.{manage,view}` | Same |
| `ai.system.{create,edit,view}` | Same |
| `governance.edit`, `governance.manage`, `governance.review_cycles` | No authorization or config reference |
| `risk.export`, `risk.import` | No export/import permission exists in code |
| `view_all_risk` | Legacy alias of `view_all_risks` (held only by GLOBAL_ADMIN, which also holds the canonical) |

Backup tables: `permissions_backup_123` (15), `role_permissions_backup_123` (46). Idempotent. `view_all_risk` remains resolvable through the alias map.

---

## 5. Alias System

Defined in `includes/rbac_unified.php` → `RBAC_UNIFIED_PERMISSION_ALIASES` (52 entries). The resolver `rbac_unified_resolve_permission()` maps a requested key to its canonical catalog key before the permission set is checked.

- Every alias **target** exists in the catalog (verified).
- Removed keys (`vrm_assessment_*`, `third_party_risk.*`, `ai.*` dotted, `review_cycle_delete`, `review_cycle.delete`, etc.) are kept as **alias sources** where a legacy caller might still resolve — except `review_cycle.delete`, whose entry was removed in migration 125 because both source and target were deleted. The explicit compatibility mechanism is per `RBAC_PERMISSION_STANDARD.md` §6.
- Self-mapping entries (e.g. `access` → `access`, `thirdparty.template.view` → `thirdparty.template.view`) are harmless no-ops.

The Business Role Management UI shows only canonical keys; aliases are never displayed as independent choices.

---

## 6. Role → Permission Counts (before / after)

| Role | Before | After | Capability preserved |
|------|-------:|------:|:--------------------:|
| GLOBAL_ADMIN | 135 | 118 | ✅ (system admin) |
| RISK_MANAGER | 36 | 27 | ✅ |
| RISK_TEAM | 39 | 34 | ✅ |
| CENTER_DIRECTOR | 30 | 30 | ✅ |
| RISK_OWNER | 24 | 24 | ✅ |
| TEAM_LEAD | 25 | 20 | ✅ |
| risk_approver_l2 | 15 | 11 | ✅ |
| risk_reviewer_l1 | 14 | 11 | ✅ |
| ASSET_OWNER | 8 | 8 | ✅ |
| AUDITOR | 3 | 3 | ✅ |
| USER | 10 | 5 | ✅ |

Reductions come only from removed dead/alias keys whose canonical equivalent was already present.

---

## 7. Known Remaining Findings

These were **identified by the audit and intentionally not auto-corrected** (separate, deliberate action required).

### 7.1 Ungrouped permissions (33)

33 permissions are not linked to a `permission_group`, so they do not appear in Business Role Management. After migrations 124/125 these are exactly the audit's **Category B** (15, intentionally system-managed via canonical templates / `config.php` allowlists) and **Category E** (18, alias sources resolved by the alias map). Exposing Category B/E is deliberately avoided. Migration 124 grouped the 10 Category-A permissions; migration 125 removed the legacy delete-review-cycle family.

### 7.2 SoD conflicts in role templates (pre-existing)

The current role templates conflict with active permission-level SoD rules (`rbac_permission_sod`). This predates migrations 122/123 and blocks saving those roles via Business Role Management:

| Role | Conflict | Rule |
|------|----------|------|
| CENTER_DIRECTOR | `submit_risks` + `approve_risk` | rule 1 |
| RISK_MANAGER | `submit_risks` + `approve_risk`; `risk.create` + `risk.approve`; `risk.create` + `approve_risk` | rules 1, 2, 4 |
| RISK_TEAM | `submit_risks` + `approve_risk`; `risk.create` + `risk.approve`; `risk.create` + `approve_risk` | rules 1, 2, 4 |
| TEAM_LEAD | `submit_risks` + `approve_risk` | rule 1 |
| GLOBAL_ADMIN | all pairs (exempt — `is_system_admin=1`) | rules 1, 2, 3, 4, 6 |

Resolve by either relaxing the offending rule or removing the conflicting key from the template — as a separate change.

### 7.3 Orphan `permission_to_user` rows (≈360)

Stale legacy per-user grants referencing permissions removed by migrations 122/123/125. They have no foreign key, are ignored under `RBAC_UNIFIED_STRICT=true`, and are purged naturally when a user is edited. An optional separate cleanup migration may remove them; **do not** otherwise modify users' permissions.

### 7.4 Sidebar `permission_to_user` fallback (documented, non-blocking)

`rbac_user_has_access()` in `includes/sidebar_visibility.php` (the `my_reporting` sidebar gate) falls back to `user_has_permission($user_id, 'access')` — a `permission_to_user` read — when a user has no `role_scopes`. This is a **sidebar menu gate only**, not page/API authorization (the unified page/API path uses `rbac_can('access')` → `rbac_unified_user_has_access()`, which never reads `permission_to_user`). The final baseline audit confirmed **zero** enabled users hold a `permission_to_user` `access` row without `role_scopes`, so it cannot independently authorize anyone under current data. Left unchanged as a defensive fallback.

### 7.5 Role-scope reconcile: dynamic TEAM scopes (documented)

`role_scopes` is **reconcile-driven**: a real user's TEAM scope is provisioned/retired by `rbac_store_sync_primary_team_scopes_to_membership()` based on `user_to_team` membership, so the exact count can drift (observed 195↔196) when a user's membership or scope is synchronized. The verified **consistent** baseline is **196** with these stable invariants:

- **0** `role_scopes` referencing a missing user/role.
- **0** TEAM scope without a backing `user_to_team` membership.
- 3 scope types (GLOBAL/CENTER/TEAM).

Two real-user cases seen during the audit:
- **khangld (991011, RISK_OWNER)**: had a `RISK_OWNER` TEAM scope (team 2) but **no `user_to_team` membership**; the reconcile correctly removed it. If khangld is expected to keep team-2 risk access, an administrator must re-assign the team membership — the TEAM scope re-provisions automatically.
- **tranglt18 (112, RISK_TEAM)**: has membership team 2; its `RISK_TEAM` TEAM scope is present (correct) after a reconcile re-provisioned it.

The baseline regression test asserts the **consistency invariants** (authoritative) and keeps the role_scopes count within a sane envelope (190–200, expected ~196) because the exact count is reconcile-driven and can drift; a future drift that keeps the invariants is a legitimate reconcile outcome, not corruption.

---

## 8. Verification

Run from the application container:

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/rbac_permission_baseline_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/rbac_permission_catalog_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/rbac_role_permission_user_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/rbac_production_readiness_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/rbac_vrm_permission_test.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_access_test.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_sidebar_test.php
```

`tests/rbac_permission_baseline_test.php` is the **final baseline regression test**: it asserts strict mode is enabled, the exact counts (118 permissions, 11 groups, 85 grouped, 33 ungrouped, 15 system-managed, 18 aliases, 291 role_permissions, 196 role_scopes, 5 SoD rules), the scope-consistency invariants (no orphan scope, no TEAM scope without membership, 3 scope types), the exact 15+18 ungrouped split, no duplicate keys, no orphan `role_permissions`/group links, every alias target resolves, and the 17 removed keys never reappear.

`tests/rbac_permission_catalog_test.php` asserts: no duplicate keys, all alias targets exist, migration-123/125 keys stay removed, canonical VRM keys present, no fully-orphaned permissions, no orphan junctions, and role→effective propagation.

---

## 9. Rollback

```sql
-- Migration 125 (review_cycle_delete / review_cycle.delete)
INSERT IGNORE INTO permissions SELECT * FROM permissions_backup_125;
INSERT IGNORE INTO role_permissions SELECT * FROM role_permissions_backup_125;
-- Migration 124 (group links for the 10 Category-A permissions) — reverse:
DELETE FROM permission_to_permission_group WHERE permission_id IN (
  SELECT id FROM permissions WHERE `key` IN (
    'ai_classification.view','ai_classification.create','ai_classification.edit',
    'ai_classification.assess','ai_classification.admin','risk.view','delete_risk',
    'review_cycle_view','admin.roles','admin_manage'));

-- Migration 123
INSERT IGNORE INTO permissions SELECT * FROM permissions_backup_123;
INSERT IGNORE INTO role_permissions SELECT * FROM role_permissions_backup_123;

-- Migration 122
INSERT IGNORE INTO permissions SELECT * FROM permissions_backup_122;
INSERT IGNORE INTO role_permissions SELECT * FROM role_permissions_backup_122;
```

All four migrations are idempotent; re-running them after a rollback re-applies the consolidation.
