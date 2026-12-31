# MBITRisk — Phase 5: Compliance Integration API

v2 REST endpoints for Compliance Assignments (Phase 5). Handlers in `api/v2/includes/compliance_assignments.php`; routes registered in `api/v2/index.php`.

---

## Endpoints

| Method | Route | Purpose | Permission | Object scope |
|---|---|---|---|---|
| GET | `/api/v2/compliance/assignments` | list (scope-filtered) | `compliance.view` | project scope SQL filter |
| POST | `/api/v2/compliance/assignments` | create | `compliance.assign` | project scope (`rbac_authorize`) |
| GET | `/api/v2/compliance/assignments/{id}` | detail | `compliance.view` | project scope |
| PUT | `/api/v2/compliance/assignments/{id}` | update assignee/reviewer/assessment | `compliance.assign` | project scope |
| POST | `/api/v2/compliance/assignments/{id}/start` | create execution | `compliance.execute` | assignee (named-role) |
| POST | `/api/v2/compliance/assignments/{id}/submit` | submit result + evidence (multipart `file[]`) | `compliance.execute` | assignee (named-role) |
| POST | `/api/v2/compliance/assignments/{id}/review` | review start/reject (`decision=start\|reject`) | `compliance.review` | reviewer (named-role) |
| POST | `/api/v2/compliance/assignments/{id}/finalize` | finalize (FAIL → Finding) | `compliance.finalize` | reviewer (named-role) |
| POST | `/api/v2/compliance/assignments/{id}/reopen` | reopen finalized | `compliance.finalize` | reviewer (named-role) |

## Payloads

- **create/update:** `project_id`, `assessment_id` (optional), `test_id`, `assignee_id`, `reviewer_id` (reviewer != assignee).
- **submit:** `test_result` (`Pass|Fail|Inconclusive`), `summary`, `test_date` (YYYY-MM-DD), optional `file[]` evidence.
- **review:** `decision` (`start|reject`), `comment`.
- **finalize:** `comment`.
- **finalize response:** `{assignment_id, finding_id, finding_created}`.

## Validation (server-side)

Project exists; assessment exists and belongs to the project; test definition exists; assignee/reviewer exist; reviewer != assignee; date format; result value; state-transition validity; named-role (assignee/reviewer); permission; project scope.

## AuthN/AuthZ chain

`api_v2_is_authenticated()` → `api_v2_check_permission()` (→ `api_rbac_require`) → `rbac_authorize(permission, project resource)` → named-role + transition checks in the service layer.

## Error behavior

- 401 unauthenticated; 403 forbidden/out-of-scope; 404 not found (assignment/project/assessment); 400 validation/state errors. JSON via `api_v2_json_result`.

## Audit

Every state-changing call writes a canonical `audit_log` entry (log_type `compliance_assignment`, object id +4000).