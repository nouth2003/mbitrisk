# Upgrade: Versioned Risk Architecture & Scoring Hardening

Guide for upgrading the database and application from a **mutable single-record risk model** to an **immutable versioned lifecycle**, with a deterministic **CE OR LI** scoring contract and **production-grade orchestrator hardening**.

**Related:**

| Component | Path |
|-----------|------|
| Upgrade functions | `includes/upgrade.php` → `upgrade_from_20260728001()` … `upgrade_from_20260732001()` |
| Migration SQL (reference) | `docs/migrations/032_risk_versions.sql`, `033_risk_version_scoring_hardening.sql`, `034_risk_version_orchestrator_hardening.sql` |
| Version engine | `includes/risk_versions.php` |
| Scoring contract | `includes/risk_version_scoring.php` |
| **Orchestrator hardening** | **[RISK_VERSION_ORCHESTRATOR_HARDENING.md](./RISK_VERSION_ORCHESTRATOR_HARDENING.md)** |
| Hybrid import | `docs/risk-management/HYBRID_LI_IMPORT.md` |
| Approval lifecycle | `docs/risk-management/RISK_APPROVAL_AND_LIFECYCLE.md` |
| Tests | `tests/risk_versions_test.php` |

---

## 1. Database versions

| Step | From | Upgrade function | To |
|------|------|------------------|-----|
| 1 — Versioned architecture | `20260728-001` | `upgrade_from_20260728001` | `20260729-001` |
| 2 — Scoring hardening | `20260729-001` | `upgrade_from_20260729001` | `20260730-001` |
| 3 — Determinism hash | `20260730-001` | `upgrade_from_20260730001` | `20260731-001` |
| 4 — Idempotency + strict mode | `20260731-001` | `upgrade_from_20260731001` | `20260732-001` |
| 5 — Ultra hardening | `20260732-001` | `upgrade_from_20260732001` | `20260733-001` |

**Expected after all steps:** `settings.db_version = 20260733-001` and `APP_VERSION = 20260733-001` in `includes/version.php`.

Steps 3–5 (orchestrator, idempotency, replay, watchdog) are documented in **[RISK_VERSION_ORCHESTRATOR_HARDENING.md](./RISK_VERSION_ORCHESTRATOR_HARDENING.md)**.

---

## 2. What changes (conceptual)

### Before

```
1 risk = 1 mutable row on risks
approval_status = APPROVED → hard edit lock
```

### After

```
1 risk = N immutable versions in risk_versions
approval applies to a specific version
editing an approved version → new draft version (no hard lock)
scoring uses CE OR LI per version (never mixed in one calculation)
```

### Version lifecycle

| Version state | Editable? | Behavior on edit |
|---------------|-----------|------------------|
| `DRAFT` | Yes | Update current version in place |
| `APPROVED` | Immutable | Create `version_no + 1` as new `DRAFT` |
| `REQUIRES_REAPPROVAL` | Yes (in place) | Typical after LI→CE conversion |

---

## 3. Schema changes

### 3.1 Step 1 (`20260729-001`) — `risk_versions` table

New table storing governance snapshots per risk:

| Column | Purpose |
|--------|---------|
| `risk_id`, `version_no` | Identity; unique `(risk_id, version_no)` |
| `is_active`, `is_latest` | One active + one latest per risk (app-enforced) |
| `description` | Risk subject snapshot |
| `current_*` / `target_*` L/I | Scoring legs |
| `treatment_strategy` | mitigate / avoid / transfer / accept |
| `risk_mode`, `calculation_method` | CONTROL_BASED / RISK_BASED, CE_BASED / LI_BASED |
| `approval_status` | `DRAFT` \| `APPROVED` \| `REQUIRES_REAPPROVAL` |
| `approved_by`, `approved_at` | Version-level approval audit |
| `source` | `IMPORT` \| `USER_EDIT` \| `CONVERSION` |
| `change_reason`, `created_by`, `created_at` | Metadata |

### 3.2 Step 1 — `risks` table additions

| Column | Purpose |
|--------|---------|
| `current_version_id` | FK → `risk_versions.id` (active version pointer) |
| `risk_key` | Stable key (`risk_code` or `RISK-{display_id}`) |

**Note:** Existing `risks` columns are **retained** and kept in sync via `risk_version_sync_to_risk_tables()` for backward-compatible reads (reports, legacy queries).

### 3.3 Step 2 (`20260730-001`) — Scoring contract columns on `risk_versions`

| Column | Values / purpose |
|--------|------------------|
| `scoring_mode` | `CE_BASED` \| `LI_BASED` \| `HYBRID_IMPORT` |
| `scoring_source` | `SYSTEM` \| `IMPORT` \| `CONVERSION` |
| `requires_ce_rebuild` | `1` = imported without CE; awaiting conversion |
| `initial_likelihood`, `initial_impact` | Inherent (classic) legs at import |
| `residual_likelihood`, `residual_impact` | Current/residual legs at import |

### 3.4 New setting

| Setting | Default | Purpose |
|---------|---------|---------|
| `import_version_auto_approve` | `0` | If `1`, import creates version with `approval_status = APPROVED` |

### 3.5 Steps 3–5 — Orchestrator hardening (summary)

See **[RISK_VERSION_ORCHESTRATOR_HARDENING.md](./RISK_VERSION_ORCHESTRATOR_HARDENING.md)** for full detail.

| Object | Added in | Purpose |
|--------|----------|---------|
| `risk_versions.scoring_hash` | `20260731-001` | SHA-256 of scoring inputs for drift detection |
| `risk_versions.scoring_engine_version` | `20260733-001` | Replay stability across deployments |
| `risk_request_log` | `20260732-001` | Request-level idempotency |
| `risk_request_log.status` | `20260733-001` | `PENDING` / `COMPLETED` / `FAILED` execution state |
| `risk_strict_mode` | `20260732-001` | Fail-fast on invariant violations |
| `risk_auto_heal_policy` | `20260733-001` | Watchdog repair behavior (JSON) |
| `risk_alert_webhook_url` | `20260733-001` | Optional alert webhook |

---

## 4. Application behavior after upgrade

### 4.1 Writes

All governance-critical writes go through the version engine and (when schema ready) the **submission orchestrator**:

```php
risk_version_create_from_existing($risk_id, $changes, $user_id, $reason, $source, $force_new);
risk_version_submit_sync_from_live($internal_risk_id, $user_id, $reason);   // after legacy writes
risk_version_submit_finalize_create($internal_risk_id, $user_id);             // new risk
```

CE and mitigation saves queue a debounced sync; web requests flush on shutdown, CLI must call `risk_version_submit_flush_or_fail()`.

| Current version | Action |
|-----------------|--------|
| `DRAFT` / `REQUIRES_REAPPROVAL` | Update version in place |
| `APPROVED` | New version (`version_no + 1`, `DRAFT`) |

Approval:

```php
approve_risk_version($risk_version_id, $user_id);  // latest version only
```

### 4.2 Reads (scoring / treatment)

Active version resolved via:

```sql
SELECT v.* FROM risk_versions v
INNER JOIN risks r ON r.current_version_id = v.id
WHERE r.id = :risk_id
```

PHP: `risk_version_get_scoring_context($internal_risk_id)`

### 4.3 Scoring contract (`risk_version_resolve_scoring_route`)

```
IF scoring_mode == CE_BASED AND CE rows exist in risk_control_effectiveness:
    route = CE
ELSE:
    route = LI
```

Strict mode (`treatment_guard_strict_mode = 1`): throws `RuntimeException('Ambiguous scoring source')` when CE and LI datasets conflict with the resolved route.

**Entry points:** `ce_get_risk_scores_compute()`, `persist_risk_scores_from_ce()`, `risk_try_build_stored_li_scores()`

### 4.4 Hybrid import

On `risk_import_mode_mark_imported()`:

- Creates version: `scoring_mode = HYBRID_IMPORT`, `requires_ce_rebuild = 1`
- Persists `initial_*` and `residual_*` L/I
- Audit: `import_li_applied`

Conversion:

```php
convert_li_to_ce_version($internal_risk_id, $user_id);
```

Creates new version: `scoring_mode = CE_BASED`, `approval_status = DRAFT`, `requires_ce_rebuild = 0`

### 4.5 Approval UI

| Old | New |
|-----|-----|
| "This risk is approved and locked" (403 / hidden Edit) | "This version is approved. Editing will create a new version." |
| `risk_approval_is_edit_locked()` → `true` | → `false` when `risk_versions` schema exists |

Legacy lock remains only when versioning schema is **not** present.

### 4.6 Audit events (`target_risk_audit_log` via `audit_log_treatment_event`)

| Event | When |
|-------|------|
| `risk_version_created` | New version row |
| `risk_version_approved` | Version approved |
| `risk_version_superseded` | Approved version replaced by new draft |
| `risk_version_converted` | LI→CE conversion version |
| `scoring_mode_changed` | `scoring_mode` changes on a version |
| `import_li_applied` | Hybrid import version created |
| `scoring_ambiguous` | Strict-mode scoring conflict |
| `scoring_executed` | Orchestrator scoring contract completed |
| `scoring_drift_detected` | Live hash drift |
| `historical_drift_detected` | Replay drift or engine-version warn |
| `request_summary` | Grouped UI summary (raw events preserved) |

Orchestrator audit events are listed in [RISK_VERSION_ORCHESTRATOR_HARDENING.md §9](./RISK_VERSION_ORCHESTRATOR_HARDENING.md#9-dual-audit-mode).

---

## 5. Running the upgrade

### 5.1 Admin UI (recommended)

1. Log in as **System Admin**
2. **Admin → Database Upgrade**
3. Confirm log output includes:

**Step 1:**
```
Beginning risk versioned architecture upgrade from 20260728-001 to 20260729-001
Creating risk_versions table.
Adding current_version_id to risks.
Migrating existing risks to versioned model.
Migration: migrated=N skipped=0 errors=0
Finished risk versioned architecture upgrade.
```

**Step 2:**
```
Beginning versioned scoring hardening from 20260729-001 to 20260730-001
Adding scoring_mode / scoring_source / import columns to risk_versions.
Backfilling scoring_mode on existing versions.
Finished versioned scoring hardening.
```

**Steps 3–5 (orchestrator):**
```
Finished orchestrator hardening upgrade.     (20260731-001)
Finished final hardening upgrade.            (20260732-001)
Finished ultra hardening upgrade.            (20260733-001)
```

### 5.2 CLI (Docker)

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php
```

Or invoke the upgrade chain directly:

```bash
docker exec mbrisk-web php -r "
  require '/var/www/simplerisk/includes/config.php';
  require '/var/www/simplerisk/includes/upgrade.php';
  upgrade_database();
"
```

### 5.3 Manual SQL (emergency only)

1. Run `docs/migrations/032_risk_versions.sql`
2. Run `docs/migrations/033_risk_version_scoring_hardening.sql`
3. Run `docs/migrations/034_risk_version_orchestrator_hardening.sql`
4. Backfill versions:

```bash
docker exec mbrisk-web php -r "
  require '/var/www/simplerisk/includes/config.php';
  require '/var/www/simplerisk/includes/functions.php';
  print_r(migrate_risks_to_versioned_model());
"
```

5. Set version:

```sql
UPDATE settings SET value = '20260733-001' WHERE name = 'db_version';
```

---

## 6. Post-upgrade verification

### 6.1 Database

```bash
docker exec mbrisk-db mariadb -u mbriskuser -p<password> mbriskdata -e "
  SELECT value FROM settings WHERE name='db_version';
  SELECT COUNT(*) AS risks FROM risks;
  SELECT COUNT(*) AS versions FROM risk_versions;
  SELECT COUNT(*) AS missing_pointer
    FROM risks r
    LEFT JOIN risk_versions v ON v.id = r.current_version_id
    WHERE r.current_version_id IS NULL OR v.id IS NULL;
  SHOW COLUMNS FROM risk_versions LIKE 'scoring_mode';
"
```

**Expect:**

- `db_version = 20260733-001`
- `versions` count ≥ `risks` count (at least one v1 per risk)
- `missing_pointer = 0`
- `scoring_mode`, `scoring_hash`, `scoring_engine_version` columns exist
- `risk_request_log.status` column exists

### 6.2 Application tests

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/risk_versions_test.php
```

### 6.3 Operational CLI

```bash
# Background invariant watchdog
docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_version_verify_all.php

# Replay a historical version
docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_version_replay.php --version_id=<id>
```

See [RISK_VERSION_ORCHESTRATOR_HARDENING.md](./RISK_VERSION_ORCHESTRATOR_HARDENING.md) for idempotency, alerting, and production configuration.

### 6.4 Smoke checks (UI)

| Check | Expected |
|-------|----------|
| Open approved risk → Details | Version timeline visible; Edit allowed with info notice |
| Edit approved risk → save | New version created (`version_no` increments) |
| Import LI risk | Version `HYBRID_IMPORT`, `requires_ce_rebuild = 1` |
| Convert to CE | New version `CE_BASED`, `DRAFT` |
| Approve latest version | Only latest approvable; prior versions immutable |

---

## 7. Data migration details

`migrate_risks_to_versioned_model()` runs automatically in step 1:

- For each `risks.id` without versions → creates **v1**
- Sets `is_active = 1`, `is_latest = 1`
- Maps `approval_status` from existing `risks.approval_status`
- Copies subject, L/I, mode, strategy from live tables
- Sets `risks.current_version_id`

Step 2 backfill:

- `source = IMPORT` → `scoring_mode = HYBRID_IMPORT`, `requires_ce_rebuild = 1`
- `LI_BASED` / `RISK_BASED` → `scoring_mode = LI_BASED`
- Else → `scoring_mode = CE_BASED`

---

## 8. Backward compatibility

| Area | Behavior |
|------|----------|
| `risks` / `risk_scoring` | Synced from active version after every version write |
| Reports filtering `risks.approval_status` | Still valid (mirrored from version) |
| CE engine / strategy guard | Unchanged; reads version context when schema ready |
| Pre-versioned DB (no `risk_versions`) | Legacy approval lock and scoring paths unchanged |

---

## 9. Rollback notes

There is **no automatic downgrade**. To roll back:

1. Restore database from backup taken **before** upgrade
2. Deploy previous application build (`APP_VERSION <= 20260728-001`)

Do not drop `risk_versions` on a live system without a backup — version history is the audit source of truth after upgrade.

---

## 10. Troubleshooting

| Symptom | Likely cause | Fix |
|---------|--------------|-----|
| `migrate_risks_to_versioned_model` errors=7 | Constants not loaded during upgrade | Re-run migration via CLI after deploy; check `risk_versions.php` requires |
| `versions = 0` after upgrade | Migration ran before code deploy | Run `migrate_risks_to_versioned_model()` manually |
| `Ambiguous scoring source` on save | Strict mode + CE rows + LI mode conflict | Convert to CE (`convert_li_to_ce_version`) or remove conflicting CE rows |
| Edit still blocked | Old JS reads `risk_approval_edit_locked=1` | Clear cache; confirm `db_version >= 20260729-001` |
| Scores differ from pre-upgrade | Active version L/I may differ from stale `risk_scoring` | Run `risk_version_sync_to_risk_tables()` or re-save risk |
| CE save not updating scores (CLI) | Queue not flushed | Call `risk_version_submit_flush_or_fail()` |
| Duplicate scoring on API retry | Idempotency not enabled | Upgrade to `20260732-001+`; see orchestrator doc |

---

## 11. Key PHP modules (quick reference)

| Module | Responsibility |
|--------|----------------|
| `risk_versions.php` | Version CRUD, approve, migrate, sync to legacy tables |
| `risk_version_scoring.php` | CE/LI route resolver, `convert_li_to_ce_version()` |
| `risk_version_submit.php` | Submission orchestrator, queue, flush, scoring contract |
| `risk_version_idempotency.php` | Request state machine (`PENDING`/`COMPLETED`/`FAILED`) |
| `risk_version_scoring_hash.php` | Deterministic scoring hash |
| `risk_version_replay.php` | Time-travel replay + drift detection |
| `risk_version_watchdog.php` | Background invariant verification |
| `risk_version_observability.php` | Metrics and alert hooks |
| `risk_approval.php` | Workflow approval + `approve_risk_version()` hook |
| `ce_risk_scoring.php` | Score compute/persist via contract |
| `risk_import_mode.php` | Import marking + hybrid version creation |

Full orchestrator stack: [RISK_VERSION_ORCHESTRATOR_HARDENING.md §14](./RISK_VERSION_ORCHESTRATOR_HARDENING.md#14-key-php-modules-orchestrator-stack).
