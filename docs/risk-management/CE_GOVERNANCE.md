# Control Effectiveness (CE) Governance

Flexible CE input with enforced boundaries, deviation checks, role limits, validation, audit trail, and UI indicators.

## Phases

### 1 — Level boundaries

Per qualitative level (1–5), allowed percent band (`level_min_percent` / `level_max_percent`), stored in setting `ce_governance_ranges_json`. Defaults:

| Level | Label | Standard | Min | Max |
|-------|-------|----------|-----|-----|
| 5 | Tốt | 90% | 85% | 100% |
| 4 | Khá | 70% | 55% | 85% |
| 3 | Trung bình | 50% | 35% | 65% |
| 2 | Yếu | 30% | 15% | 45% |
| 1 | Kém | 10% | 0% | 25% |

### 2 — Deviation check

`deviation = abs(input_percent - standard_percent(level))`

Settings `ce_deviation_ok` (default 0.05) and `ce_deviation_warning` (default 0.15):

- ≤ 5% → **OK**
- ≤ 15% → **WARNING** (justification required)
- \> 15% → **REQUIRE APPROVAL** (approval note in justification)

### 3 — Role control

Resolved role (highest match): `director` | `manager` | `risk_owner` | `user`

Setting `ce_role_deviation_limits_json` — max deviation without escalation:

| Role | Default max deviation |
|------|----------------------|
| user | 5% |
| risk_owner | 10% |
| manager | 15% |
| director | 100% (unlimited) |

Mapping: `admin` → director; `plan_mitigations` / `modify_risks` → manager; risk `owner` → risk_owner.

### 4 — Validation engine

On save (`ce_ui_save_from_post` → `ce_governance_validate_dimension_input`):

- Out of level range → reject (director may proceed with justification)
- Deviation beyond role → reject
- Approval severity → require justification text
- Extreme percent (legacy thresholds) → justification

Scoring formulas (`get_risk_scores`, `ce_build_leg`, etc.) are unchanged; stored percent remains canonical per scale after reconcile.

### 5 — Audit log

Table `ce_effectiveness_audit_log`: `old_percent`, `new_percent`, `deviation`, `severity`, `user_id`, `justification`, `timestamp`.

Also `write_log()` on the risk audit trail.

Columns on `risk_control_effectiveness`: `ce_deviation_l/i`, `ce_governance_l/i`.

### 6 — UI

- Legend on CE table (thresholds + role)
- Badges: OK (green), Warning (yellow), Approval (red)
- Live indicators in edit mode (JS)
- Row highlight when out of range

## Files

- `includes/ce_governance.php` — engine
- `includes/ce_risk_scoring_ui.php` — UI + save integration
- `includes/ce_risk_scoring.php` — persist deviation columns
- `includes/upgrade.php` — `upgrade_from_20260603003` → app `20260603-004`

## Upgrade

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php
```

## Tests

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_governance_logic_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_scale_logic_test.php
```

## Settings

| Name | Purpose |
|------|---------|
| `ce_governance_enabled` | `1` / `0` |
| `ce_governance_ranges_json` | Per-level min/max |
| `ce_deviation_ok` | OK threshold (fraction) |
| `ce_deviation_warning` | Warning cap (fraction) |
| `ce_role_deviation_limits_json` | Per-role max deviation |
