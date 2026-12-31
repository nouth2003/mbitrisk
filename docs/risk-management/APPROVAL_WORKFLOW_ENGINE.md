# Risk Approval Workflow Engine

Approval is a **separate layer** from risk lifecycle `status`. The engine tracks approval cycles (instances), per-approver steps with SLA deadlines, escalation, and a full audit log.

## Database

Migration: `docs/migrations/029_approval_workflow_engine.sql`  
Upgrade: `includes/upgrade.php` → `upgrade_from_20260717001()` → version `20260718-001`  
**Upgrade guide:** `docs/risk-management/APPROVAL_WORKFLOW_ENGINE_UPGRADE.md`

### `risks` (additional columns)

| Column | Purpose |
|--------|---------|
| `approval_status` | `PENDING`, `APPROVED`, `REJECTED`, `ESCALATED` (VARCHAR) |
| `approval_required` | Whether this risk must go through approval (default 1) |
| `last_approval_at` | Timestamp of last full approval |

### `approval_instances`

One row per approval cycle (version increments on re-approval).

### `approval_steps`

Per-approver step with `due_date`, `escalation_level`, `escalated_to`.

### `approval_logs`

Audit trail: `SUBMITTED`, `APPROVED`, `REJECTED`, `ESCALATED`, `REOPENED`.

## PHP API (`includes/approval_workflow_engine.php`)

| Function | Alias | Purpose |
|----------|-------|---------|
| `create_approval_instance()` | `createApprovalInstance()` | Start a new cycle (v1 on create, vN on re-approval) |
| `approval_workflow_approve_step()` | `approveRisk()` | Approve current user's pending step(s) |
| `approval_workflow_reject_step()` | `rejectRisk()` | Reject active instance |
| `trigger_re_approval()` | — | Re-open approval when key fields change on an approved risk |
| `approval_workflow_check_sla()` | `checkSLA()` | Scan overdue steps (cron) |
| `approval_workflow_escalate_step()` | `escalateApproval()` | Escalate one overdue step |

Helper: `approval_workflow_engine_ready()` — returns false when tables are missing (legacy fallback).

## Settings

| Setting | Default | Purpose |
|---------|---------|---------|
| `risk_approval_sla_days` | 3 | Days until step due date |
| `risk_approval_due_soon_hours` | 24 | Hours before due = "Due soon" |
| `risk_approval_sla_cron_schedule` | hourly | Cron schedule key |

## Flows

### Initial approval (risk create)

1. `submit_risk()` → `status = new`, `approval_status = PENDING`
2. `build_approval_chain()` (legacy rule engine)
3. `approval_workflow_start_on_risk_created()` → instance v1 + steps from chain

### Approve / reject

`risk/approval_action.php` → `approve_risk()` / `reject_risk()` in `includes/risk_approval.php`:

- When an active workflow instance exists, steps are updated first.
- Legacy chain + lifecycle sync still run for backward compatibility.

### Re-approval

Triggered from `update_risk()` and `update_mitigation()` when an **approved** risk changes fields in `APPROVAL_REAPPROVAL_FIELD_KEYS` (severity, owner, team, assessment, CIA impacts, mitigation plan fields, etc.).

### SLA & escalation

Cron: `cron/check_approval_sla.php` (registered as `cron_approval_sla`).

When `NOW > due_date` and step is `PENDING`:

1. Mark step `ESCALATED`, set `escalated_to`
2. Create new step for escalation target (center director / team leader / admin)
3. Set `risks.approval_status = ESCALATED`
4. Log `ESCALATED`

## Access control

`can_user_approve_risk($user_id, $risk_id)`:

1. If workflow engine ready and active instance: user must have a **pending** `approval_steps` row.
2. Otherwise: legacy team leader / rule engine / chain approver logic.

## UI

- **Pending queue:** `/risk/pending_approvals.php` — shows approval status, due date, SLA badge, escalation level.
- **Sidebar badge:** `get_user_pending_approval_count()` uses workflow step count when engine is ready.

## Sample queries

```sql
-- Pending steps for a user
SELECT r.id, r.subject, s.due_date, s.escalation_level
FROM approval_steps s
JOIN approval_instances i ON i.id = s.approval_instance_id AND i.status = 'PENDING'
JOIN risks r ON r.id = i.risk_id
WHERE s.approver_user_id = :user_id AND s.status = 'PENDING'
ORDER BY s.due_date;

-- Audit trail for a risk
SELECT action, user_id, comment, created_at
FROM approval_logs
WHERE risk_id = :risk_id
ORDER BY created_at DESC;

-- Overdue steps (cron input)
SELECT id FROM approval_steps
WHERE status = 'PENDING' AND due_date IS NOT NULL AND due_date < NOW();
```

## Backward compatibility

- If `approval_instances` / `approval_steps` / `approval_logs` are absent, all functions no-op and legacy `risk_approvals` + `can_approve()` behavior applies.
- Upgrade backfills instances for existing pending risks via `approval_workflow_backfill_from_legacy()`.
- `risk.status` lifecycle is unchanged; approval does not depend on `new` / `imported` status.

## Integration points

| Location | Hook |
|----------|------|
| `includes/functions.php` → `submit_risk()` | `approval_workflow_start_on_risk_created()` |
| `includes/functions.php` → `update_risk()` | `trigger_re_approval()` |
| `includes/functions.php` → `update_mitigation()` | `trigger_re_approval()` |
| `includes/risk_approval.php` → `approve_risk()` / `reject_risk()` | Workflow step updates |
| `includes/risk_approval.php` → `can_user_approve_risk()` | `approval_steps` check |
| `includes/cron.php` | `cron_approval_sla` hourly |
