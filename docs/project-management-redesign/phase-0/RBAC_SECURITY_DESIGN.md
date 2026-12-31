# Phase 0 — RBAC & Security Design

**Status:** PROPOSED. No permissions/roles/config modified.

---

## 1. Current RBAC Baseline (verified)

- **Unified RBAC** (`includes/rbac_unified.php`): permissions from `role_scopes` + `role_permissions`; system-admin bypass for `is_system_admin` scopes (`:292-298`, `:466-480`).
- **150 total permissions; 27 `project.*`** (core 4, assessment 4, finding 6, security_gate 5, reconciliation 3, monitoring 5).
- **Broad grants (M-03):** RISK_MANAGER (role 45) and RISK_TEAM (role 52) hold all 27 `project.*`; AUDITOR (47) holds 7 view/evaluate; GLOBAL_ADMIN (44) system-admin bypass.
- **Scope:** `role_scopes` (`scope_type GLOBAL|CENTER|TEAM`, `center_id`, `team_id`); `project_in_user_scope()` + `rbac_authorize(..., project_resource)`.
- **Org:** `centers` (BLOCK/CENTER) → `team`; `user_business_roles` (Vai trò).
- **Known gaps:** lifecycle bypass (C-02), hard delete (H-01), unlink scope parity (L-01), API auth identity (M-01), broad SoD reliance on service checks (M-03).

---

## 2. Target Roles × Permissions

### 2.1 Role definitions

| Role | Primary scope | Core rights |
|---|---|---|
| Project Owner | Project-specific | view/update own project; NO gate approve/override; NO validate own measures |
| Project Manager | Project-specific | view/update; coordinate; assign teams |
| Security Manager | GLOBAL/CENTER | oversee; approve N/A; approve gate (SoD) |
| Security Assessor | Project/CENTER | assess, generate risks, evaluate gate |
| Risk Owner | Risk/CENTER | risk CRUD, treatment |
| Control Owner | GLOBAL/CENTER | manage catalog controls + assignment |
| Control Measure Owner | Project/Team | manage assigned measures, progress, evidence |
| Supporting Team | Team (limited) | view + contribute to assigned measures only |
| Validator | Project/CENTER | validate measures (NOT own) |
| Gate Approver | Project/CENTER | approve/conditional/block/override (SoD) |
| Auditor | GLOBAL/CENTER | read-only + view audit |
| System Administrator | GLOBAL | break-glass, config (audited) |

### 2.2 Permission matrix (proposed NEW `project.control.*` + `project.measure.*`)

| Permission | Owner | PM | SecMgr | Assessor | Control Owner | Measure Owner | Support | Validator | Gate Approver | Auditor |
|---|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|
| `project.control.view` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `project.control.select` | – | ✓ | ✓ | ✓ | ✓ | – | – | – | – | – |
| `project.control.approve` (N/A) | – | – | ✓ | – | – | – | – | – | – | – |
| `project.control.assign` | – | ✓ | ✓ | – | ✓ | – | – | – | – | – |
| `project.measure.view` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓(own) | ✓(assigned) | ✓ | ✓ | ✓ |
| `project.measure.update` | – | ✓ | – | – | – | ✓(own) | ✓(assigned) | – | – | – |
| `project.measure.validate` | – | – | ✓ | – | – | – | – | ✓ | – | – |
| `project.measure.evidence.upload` | – | – | – | – | – | ✓(own) | ✓(assigned) | – | – | – |
| `project.security_gate.approve` | – | – | ✓ | – | – | – | – | – | ✓ | – |
| `project.security_gate.override` | – | – | ✓(SoD) | – | – | – | – | – | ✓(SoD) | – |

Legend: ✓ = grant; – = deny; `(own)`/`(assigned)` = restricted to owned/assigned objects.

### 2.3 Scope model

| Scope | Meaning |
|---|---|
| GLOBAL | all projects |
| CENTER | projects in user's `role_scopes.center_id` |
| TEAM | projects in user's `role_scopes.team_id` |
| Project-specific | explicit project-level access (owner/assignee) |

- **Primary vs Supporting Team:** Supporting Team gets **limited** rights (view + contribute to assigned measures), **never** unrestricted project-wide privileges.
- **Cross-block collaboration:** a Supporting Team from another block can view/contribute to its assigned measure only; project-wide visibility is governed by project scope + role.

### 2.4 Segregation of Duties (SoD)

| Prohibited combination | Rule |
|---|---|
| Measure Owner validates own measure | **deny** (validator ≠ owner) |
| Measure Owner approves own gate/validation decision | deny unless explicitly authorized by policy |
| Project Owner overrides own gate | **deny** (existing `security_gate_override` SoD; keep) |
| Same user approves N/A and validates | deny |
| System Admin performs gate approval without audit | deny (break-glass only, audited) |

---

## 3. Authorization Enforcement Points

1. **UI pages:** `rbac_can()` + `project_in_user_scope()` (existing pattern).
2. **API handlers:** `api_v2_check_permission()` + `rbac_authorize(uid, perm, project_resource)` (existing pattern).
3. **New services:** `project_control_service`/`project_measure_service` must enforce object scope internally and reject cross-project access (defense-in-depth, not only caller-enforced).
4. **Object-level access control:** every measure/evidence/validation read/write checks `project_id` ownership before operation (prevent IDOR / cross-project leakage).

---

## 4. Security Requirements (target)

| Area | Requirement |
|---|---|
| SQL injection | prepared statements everywhere (fix raw SQL in `project_risk.php:123-130`) |
| CSRF | preserve csrf-magic global; verify session/API CSRF (M-01) |
| Session auth | SameSite=Strict, httponly, secure |
| API auth | every non-session auth path must establish RBAC actor identity (M-01) |
| Authorization bypass | lifecycle transitions only via gate state machine (C-02) |
| Object-level access | project/measure/evidence/validation object-scope checks |
| Cross-project leakage | `project_id` filter on all new queries + scope check |
| File upload | reuse `upload_compliance_files()` with type/size/AV/access hardening |
| Evidence access | project-scoped; no direct URL without authorization |
| Audit integrity | all assignment/validation/gate actions audited with specific `log_type` |
| Transactions | per `TARGET_DATA_MODEL.md` §7 |
| TOCTOU / concurrency | guarded updates (`WHERE version = :expected`), idempotency keys |
| Idempotency | evidence upload, validation→finding, OCE upsert idempotent |
| Referential integrity | FKs per `TARGET_DATA_MODEL.md` §4 |
| Hard-delete | prohibited for project/control/measure/evidence/validation; soft-delete |
| Backup/retention | evidence + history retained; assignment history immutable |
| Historical versioning | append-only versions + snapshots |

---

## 5. Existing permission keys that must NOT be weakened

- `project.security_gate.override` SoD (owner rejection) — keep.
- Gate override rationale + non-terminal + guarded update — keep.
- Scope checks in `security_reporting.php` — keep.
- No new permission may grant cross-project access without explicit scope.

---

## 6. Open RBAC decisions

- Whether "Vai trò" maps to `user_business_roles` or a new control-assignment role dimension (Q-05).
- Whether Supporting Team gets evidence-upload vs view-only (Q-06-related; proposed view+contribute).
- Whether a single Risk may be shared across projects (Q-07) — affects risk-scope vs project-scope authorization.
