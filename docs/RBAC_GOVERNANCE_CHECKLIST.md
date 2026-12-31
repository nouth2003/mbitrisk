# RBAC Governance Checklist

**Generated:** 2026-05-25T13:49:24+07:00

**Status:** **AUDIT_READY**

| Step | Check | Result | Detail |
|------|-------|--------|--------|
| 1 | RBAC_MODEL_FROZEN enabled | PASS | env RBAC_MODEL_FROZEN=true |
| 1 | RBAC_STRICT_MODE / unified enabled | PASS |  |
| 2 | RBAC_AUDIT_LOG enabled | PASS |  |
| 2 | Retention >= 90 days | PASS | 90 days |
| 2 | permission_log table exists | PASS |  |
| 2 | Append-only triggers installed | PASS |  |
| 3 | RBAC governance documentation present | PASS |  |
| 4 | Quarterly access review script | PASS |  |
| 5 | Recent RBAC export (< 8 days) | PASS | rbac_export_2026-05-25_134248 |
| 5 | Weekly export script present | PASS |  |
| Workflow | Human L1 approver (106) | PASS | uid=106 |
| Workflow | Human L2 approver (107) | PASS | uid=107 |
| Workflow | SoD check pass | PASS |  |
| Workflow | Final hardening READY | PASS |  |
| Workflow | Service accounts detached from workflow | PASS | scopes=0 |
