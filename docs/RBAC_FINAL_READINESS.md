[25-May-2026 11:24:40 Asia/Ho_Chi_Minh] [RBAC_ACCESS] result=DENY uid=101 permission=approve_level1 resource_id=999001 context=self_submitted
# RBAC Final Readiness Report

**Generated:** 2026-05-25T11:24:40+07:00

**Status:** READY

## Step 1 — Approval coverage

| Step | Permission | Active users | Count |
|------|------------|--------------|------:|
| submit | `submit_risks` | 9 (admin), 101 (bacpn5) | 2 |
| approve_l1 | `approve_level1` | 9 (admin), 102 (demo1) | 2 |
| approve_l2 | `approve_level2` | 9 (admin), 105 (import) | 2 |

**SoD violators (submit + approve):** _none_

## Step 2 — User profiles

| User | Roles | Perms | Submit | L1 | L2 | Admin | Category |
|------|-------|------:|--------|----|----|-------|----------|
| 9 admin | CENTER_DIRECTOR, GLOBAL_ADMIN | 120 | yes | yes | yes | yes | ok |
| 101 bacpn5 | CENTER_DIRECTOR, RISK_MANAGER | 42 | yes | no | no | no | ok |
| 102 demo1 | risk_reviewer_l1 | 10 | no | yes | no | no | ok |
| 105 import | risk_approver_l2 | 10 | no | no | yes | no | ok |

## Step 3 — Workflow simulation

```json
{
    "A_submitter": {
        "user_id": 101,
        "username": "bacpn5",
        "submit_risks": true
    },
    "B_approver_l1": {
        "user_id": 102,
        "username": "demo1",
        "can_approve_l1": true,
        "self_submission_blocked": true
    },
    "C_approver_l2": {
        "user_id": 105,
        "username": "import",
        "can_approve_l2": true,
        "self_submission_blocked": true
    },
    "self_approval_denied": {
        "l1": true,
        "l2": true
    }
}
```

## Step 4 — Break-glass (system_admin)

```json
{
    "user_id": 9,
    "system_admin": true,
    "submit_risks": true,
    "approve_l1": true,
    "approve_level2": true,
    "riskmanagement": true,
    "sod_exempt": true
}
```

## Step 5 — Audit logging

- **rbac_access_audit_log:** available
- **permission_log_table:** exists

## Users needing reassignment

_None required beyond routine role editor hygiene._
