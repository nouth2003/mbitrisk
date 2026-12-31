# VRM RBAC, Approval, and Audit — Testing Checklist

Run after upgrade (`20260515-001` + `20260515-002`) and with test users in distinct teams.

## 1. Same-team user

- [ ] Can view assessments and risk items for their team
- [ ] Can edit draft assessments when `vrm_assessment_edit` is granted
- [ ] Can submit when `vrm_assessment_submit` is granted
- [ ] Audit log records create/update/submit with before/after payloads

## 2. Different-team user

- [ ] List APIs return only in-scope assessments (no cross-team rows)
- [ ] Direct `GET` by assessment ID returns HTTP 403 JSON
- [ ] `risk_items_api.php` update/delete on foreign team item returns 403
- [ ] `reporting_api.php` executive summary / top risks exclude foreign teams

## 3. Approver (Coordinator / Department Head)

- [ ] Approval workflow shows dynamic chain (levels from `approval_matrix`)
- [ ] Approve/Reject buttons visible only at pending level user may act on
- [ ] `process_approval` succeeds with valid CSRF token
- [ ] History table shows approver, level, decision, timestamp

## 4. Non-approver

- [ ] No Approve/Reject buttons in pending table
- [ ] `process_approval` returns 403
- [ ] Security log contains `[VRM SECURITY]` or `[RBAC WARNING]` entry (expected)

## 5. Audit log UI

- [ ] Sidebar link visible only when `rbac_can_view_audit_logs()` is true
- [ ] Filters: vendor, assessment ID, user, action, date range
- [ ] Pagination previous/next works
- [ ] Diff column shows old vs new JSON

## 6. API security

- [ ] Unauthorized API call returns `{"success":false}` with HTTP 403
- [ ] POST without CSRF token returns 403 on mutating endpoints
- [ ] `vendors_api.php`, `risk_items_api.php`, `assessments_api.php`, `approval_api.php` covered

## 7. Compat mode (before disabling)

- [ ] With `RBAC_COMPAT_MODE = true`, legacy users retain expected access
- [ ] Application logs scanned: no unexpected `[RBAC WARNING]` on happy paths
- [ ] Set `RBAC_COMPAT_MODE = false` in `includes/config.php` only after above passes

## 8. Regression

- [ ] Review Cycle module unchanged (separate RBAC path)
- [ ] Vendor catalog CRUD still works for authorized roles
- [ ] Risk assessment page loads and saves with CSRF on AJAX
