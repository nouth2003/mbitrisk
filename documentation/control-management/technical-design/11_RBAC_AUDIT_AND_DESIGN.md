# 11 — RBAC Audit & Governance Design

## 1. Existing RBAC Model (Verified in `mbriskdata`)

- **Authoritative Model:** `roles` (12 active roles: `GLOBAL_ADMIN`, `RISK_MANAGER`, `AUDITOR`, `USER`, `TEAM_LEAD`, `CENTER_DIRECTOR`, `ASSET_OWNER`, `RISK_TEAM`, `RISK_OWNER`, `risk_reviewer_l1`, `risk_approver_l2`) → `role_scopes` (`396` rows: `GLOBAL` / `CENTER` / `TEAM`) → `role_permissions` (`411` rows) → `permissions` (`137` keys).
- **Legacy Table Excluded:** `permission_to_user` (`2,058` rows) is **NOT** used under `RBAC_UNIFIED_STRICT=true` (`docker-compose.yml:170`).
- **Existing Control/Governance Keys:** `governance.view`, `add_new_controls`, `modify_controls`, `delete_controls`, `control_intelligence_view`, `control_intelligence_manage`, `approve_exception`, `create_exception`.

---

## 2. Proposed Permission Catalog (`cm.*` — Additive Only)

| Proposed Permission Key | Action | Recommended Roles (`PROPOSED`) | Scope Enforcement |
|---|---|---|---|
| `cm.catalog.view` | View Control & Measure Catalog | All authenticated roles with `governance.view` / `riskmanagement` | `GLOBAL` (read-only catalog) |
| `cm.catalog.manage` | Create/Edit Control & Measure Catalog, Weights, Criticality | `GLOBAL_ADMIN`, `RISK_MANAGER` | `GLOBAL` |
| `cm.catalog.approve` | Approve Catalog / Weight / Gate changes | `GLOBAL_ADMIN`, `CENTER_DIRECTOR` (SoD: ≠ creator) | `GLOBAL` |
| `cm.implementation.manage` | Create/Edit Control Implementations & Team Inheritance | `GLOBAL_ADMIN`, `RISK_MANAGER`, `TEAM_LEAD`, `ASSET_OWNER` | `CENTER` / `TEAM` scope |
| `cm.assessment.submit` | Assess Measures & Upload Evidence | `TEAM_LEAD`, `RISK_OWNER`, `RISK_TEAM`, `ASSET_OWNER` | `CENTER` / `TEAM` scope |
| `cm.assessment.approve` | Approve Measure & Control Assessments | `RISK_MANAGER`, `CENTER_DIRECTOR`, `risk_approver_l2` | `CENTER` / `GLOBAL` scope |
| `cm.risk_mapping.manage` | Map Control Implementation to Risk (Applicability/Coverage) | `RISK_OWNER`, `TEAM_LEAD`, `RISK_MANAGER` | Risk scope + Impl scope |
| `cm.risk_mapping.approve` | Approve Risk–Control Mapping & Trigger CE Sync | `RISK_MANAGER`, `risk_approver_l2` | Risk scope |
| `cm.evidence.view` | View Assessment Evidence | Scoped roles + `AUDITOR` | `CENTER` / `TEAM` / `GLOBAL` |
| `cm.reports.cross_center` | View Cross-Center Control Reports | `GLOBAL_ADMIN`, `RISK_MANAGER`, `AUDITOR`, `CENTER_DIRECTOR` | `GLOBAL` / `CENTER` |

---

## 3. Segregation of Duties (SoD) & Audit Requirements

- **Maker–Checker SoD:**
  - `cm.assessment.submit` actor (`assessor_id`) **cannot** approve the same assessment (`approver_id ≠ assessor_id`).
  - `cm.catalog.manage` creator **cannot** self-approve critical weight/gate changes.
  - `AUDITOR` remains strictly read-only (`cm.catalog.view`, `cm.evidence.view`, `cm.reports.cross_center`).
- **Audit Trail Integration:**
  - Reuse existing `ce_change_log` & `ce_effectiveness_audit_log` for every `risk_control_effectiveness` sync event.
  - Add dedicated append-only `cm_audit_log` (or extend with explicit `object_type` / `object_id` / `before_json` / `after_json` / `actor_user_id` / `operation_id`, protected by `BEFORE UPDATE/DELETE` deny triggers like `permission_log`) to record: Control/Measure/Weight/Mandatory/Gate changes, Implementation & Team Inheritance cascades, Assessment submit/approve/reject, Critical Gate trigger, Risk–Control mapping, CE sync & recalculation, and Exception approvals.
  - Never overload legacy `audit_log.risk_id` with synthetic IDs.
