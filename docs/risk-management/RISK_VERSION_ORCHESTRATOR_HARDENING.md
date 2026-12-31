# Versioned Scoring Orchestrator — Production Hardening

Guide for the **version-first submission orchestrator**, idempotency, deterministic scoring, replay, watchdog, and operational controls.

**Prerequisite:** Complete [RISK_VERSIONED_ARCHITECTURE_UPGRADE.md](./RISK_VERSIONED_ARCHITECTURE_UPGRADE.md) through `20260730-001` (versioned architecture + scoring contract columns).

**Related:**

| Component | Path |
|-----------|------|
| Orchestrator | `includes/risk_version_submit.php` |
| Idempotency | `includes/risk_version_idempotency.php` |
| Scoring hash | `includes/risk_version_scoring_hash.php` |
| Scoring engine version | `includes/risk_version_scoring_engine.php` |
| Strict / fail-fast | `includes/risk_version_strict.php` |
| Replay | `includes/risk_version_replay.php` |
| Watchdog | `includes/risk_version_watchdog.php` |
| Auto-heal policy | `includes/risk_version_auto_heal.php` |
| Observability / alerts | `includes/risk_version_observability.php` |
| Migration SQL (reference) | `docs/migrations/034_risk_version_orchestrator_hardening.sql` |
| Tests | `tests/risk_versions_test.php` |

---

## 1. Database versions (orchestrator hardening)

| Step | From | Upgrade function | To | Adds |
|------|------|------------------|-----|------|
| 3 — Determinism hash | `20260730-001` | `upgrade_from_20260730001` | `20260731-001` | `risk_versions.scoring_hash` |
| 4 — Idempotency + strict mode | `20260731-001` | `upgrade_from_20260731001` | `20260732-001` | `risk_request_log`, `risk_strict_mode` |
| 5 — Ultra hardening | `20260732-001` | `upgrade_from_20260732001` | `20260733-001` | Request state columns, `scoring_engine_version`, auto-heal + alert settings |

**Expected after all steps:** `settings.db_version = 20260733-001` and `APP_VERSION = 20260733-001` in `includes/version.php`.

---

## 2. Architecture overview

All governance-critical risk writes flow through the orchestrator:

```
Entry point (create / update / CE / mitigation)
    → request_id generated (per HTTP request or CLI batch)
    → idempotency gate (risk_request_log)
    → version create or update (risk_version_create_from_existing)
    → scoring contract (CE OR LI — never mixed)
    → persist scores + scoring_hash + scoring_engine_version
    → sync legacy risks / risk_scoring
    → post-flush invariant validation
    → audit (raw events + optional request_summary)
```

### Entry points wired to orchestrator

| Action | Function |
|--------|----------|
| New risk (web/API) | `risk_version_submit_finalize_create()` |
| Details / score / update API | `risk_version_submit_sync_from_live()` |
| CE save | `risk_version_submit_after_ce_change()` → queued flush |
| Mitigation save | `risk_version_submit_after_mitigation_change()` → queued flush |
| Batch / CLI / import | `risk_version_submit_batch_mode_start()` … `risk_version_submit_flush_or_fail()` |

**CLI contract:** Shutdown auto-flush is disabled in CLI. Call `risk_version_submit_flush_or_fail()` before exit or use batch mode helpers.

### Scoped wrapper + incremental CE (`with_risk_version_flush`)

**File:** `includes/risk_version_wrapper.php`

HTTP/API mutations that change CE should run inside `with_risk_version_flush()` so version sync flushes once at the boundary.

| Step | Legacy | Incremental lifecycle (`ce_incremental_enabled()`) |
|------|--------|-----------------------------------------------------|
| Pre-flush | `ce_recompute_all_dirty()` (O(n) per dirty risk) | Resolve leftover dirty only (`ce_incremental_resolve_dirty`) |
| Validate | No `ce_dirty` before snapshot | Same |
| Enqueue | Orphan dirty → version queue | Same |
| Flush | `risk_version_submit_flush_or_fail()` | Same |
| Verify | `ce_assert_no_scoring_drift_batch()` | Same (+ sync queue risks) |

Lifecycle OCE updates persist scores in O(1) via `ce_incremental_update()` before the wrapper runs, so the recompute step is a no-op in the normal path.

See [CE_INCREMENTAL_PRODUCT_ENGINE.md](./CE_INCREMENTAL_PRODUCT_ENGINE.md).

---

## 3. Idempotency (`risk_request_log`)

Prevents duplicate scoring, version forks, and audit events when the same request is retried (network retry, crash recovery, duplicate API call).

### Schema

| Column | Purpose |
|--------|---------|
| `request_id`, `risk_id`, `action_type` | Composite primary key |
| `status` | `PENDING` \| `COMPLETED` \| `FAILED` |
| `result_json` | Cached orchestrator result |
| `result_hash` | SHA-256 of `result_json` |
| `processed_at`, `updated_at` | Timestamps |

### State machine

| Status on retry | Behavior |
|-----------------|----------|
| `COMPLETED` | Return cached `result_json` (`idempotent_replay: true`) |
| `PENDING` | Re-run execution (previous attempt did not finish) |
| `FAILED` | Allow retry (new execution) |
| (no row) | Insert `PENDING`, execute, then `COMPLETED` or `FAILED` |

Wrapped actions: `sync_from_live`, `finalize_create`, `apply_changes`.

Internal flush/concurrency paths call `*_impl()` directly so optimistic-lock retries are not short-circuited by idempotency.

### API

```php
risk_version_idempotency_execute($request_id, $risk_id, $action_type, $executor);
risk_version_submit_request_id(); // stable per request
```

---

## 4. Deterministic scoring hash

`risk_version_compute_scoring_hash()` builds a SHA-256 over a canonical payload including:

- `scoring_mode`, `scoring_source`, `calculation_method`, `risk_mode`
- L/I legs (current, target, initial, residual)
- Risk meta: category, CIA impacts, catalog mappings
- CE rows, control assignments, linked assets
- Scoring method from `risk_scoring`

Stored on `risk_versions.scoring_hash` after every scoring contract execution. Drift between stored and recomputed hash triggers `scoring_drift_detected` audit and optional strict-mode exception.

---

## 5. Replay stability (`scoring_engine_version`)

Each version records the scoring engine identity at write time:

| Constant / column | Value |
|-------------------|-------|
| `RISK_VERSION_SCORING_ENGINE_VERSION` | `1.0.0` (bump when hash/scoring semantics change) |
| `risk_versions.scoring_engine_version` | Persisted on hash write |

### Replay behavior

```php
risk_version_replay_scoring($version_id, ['compatibility_mode' => true]);
```

| Engine match | Behavior |
|--------------|----------|
| Same (or empty stored) | Full hash/score drift detection |
| Different | Compatibility/warn mode — comparison is informational; no false drift alert |

CLI:

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_version_replay.php --version_id=123
docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_version_replay.php --version_id=123 --compatibility-mode
```

Exit codes: `0` ok, `2` drift detected, `1` error.

---

## 6. Fail-fast mode (`risk_strict_mode`)

| Source | Value |
|--------|-------|
| Setting `risk_strict_mode` | `0` (default) or `1` |
| Environment `RISK_STRICT_MODE` | `true` / `1` forces strict |

When enabled:

- Invariant violations **throw** instead of auto-repair
- Scoring drift escalates to **exception**
- Post-flush score/mode mismatches throw
- Orphan CE-dirty flags throw
- Historical replay drift throws

---

## 7. Auto-heal policy

Setting `risk_auto_heal_policy` (JSON):

```json
{
  "drift": "alert",
  "mismatch": "repair",
  "ce_dirty": "rescore",
  "ambiguity": "fail"
}
```

| Issue key | Actions | Description |
|-----------|---------|-------------|
| `drift` | `alert`, `repair`, `fail` | Hash mismatch between stored and computed |
| `mismatch` | `alert`, `repair`, `fail` | Version vs `risk_scoring` L/I mismatch |
| `ce_dirty` | `alert`, `rescore`, `fail` | Runtime CE-dirty flag without flush |
| `ambiguity` | `alert`, `fail` | CE+LI scoring route conflict |

Watchdog (`risk_version_verify_all()`) applies policy instead of hardcoded repair. Strict mode disables auto-repair regardless of policy.

---

## 8. Observability and alerting

### Runtime metrics (in-process)

| Metric | When incremented |
|--------|------------------|
| `scoring_executions` | Scoring contract runs |
| `version_forks` | New version created from approved |
| `drift_detections` | Live or historical drift |
| `invariant_violations` | Post-flush or watchdog failures |
| `flush_failures` | CE/mitigation queue flush errors |
| `idempotent_skips` | Cached idempotent replay |

```php
risk_version_observability_snapshot();
risk_version_observability_rates(); // includes per-minute buckets
risk_version_observability_check_alerts();
```

### Alert thresholds

| Condition | Level |
|-----------|-------|
| `drift_detections/min > N` (default 5, env `RISK_ALERT_DRIFT_THRESHOLD`) | ALERT |
| `invariant_violations > 0` | ALERT |
| `flush_failures > 0` | CRITICAL |

Alerts emit to: `error_log`, `write_log`, optional webhook (`risk_alert_webhook_url`), and `$GLOBALS['risk_version_observability_alert_hook']`.

---

## 9. Dual audit mode

Every orchestrator action writes **full-fidelity raw events** via `risk_version_audit()` → `audit_log_treatment_event()`.

When multiple events share a `request_id`, an additional **`request_summary`** entry is emitted for UI grouping. Raw events are never dropped (`raw_events_preserved: true` in summary payload).

| Event | When |
|-------|------|
| `scoring_executed` | Scoring contract completed |
| `risk_version_updated` | In-place version update |
| `ce_updated` / `mitigation_updated` | CE or control change (with before/after scores) |
| `scoring_drift_detected` | Live hash drift on persist |
| `historical_drift_detected` | Replay mismatch or engine-version warn |
| `request_summary` | Grouped UI summary per request |
| `scoring_ambiguous` | CE/LI route conflict |

---

## 10. Background watchdog

```bash
# Verify all active versions; auto-repair per policy
docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_version_verify_all.php

# Report only (no repair)
docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_version_verify_all.php --no-repair
```

```php
risk_version_verify_all($auto_repair = null); // null = derive from policy
```

Checks: hash consistency, version vs `risk_scoring` scores, scoring mode, orphan CE-dirty flags. Returns `policy`, `alerts`, and repair counts.

Exit codes (CLI): `0` clean, `1` errors, `3` alerts fired.

---

## 11. Running orchestrator migrations

### Admin UI

**Admin → Database Upgrade** — expect log through:

```
Finished orchestrator hardening upgrade.          (20260731-001)
Finished final hardening upgrade.                 (20260732-001)
Finished ultra hardening upgrade.                 (20260733-001)
```

### CLI

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php
```

### Verification

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/risk_versions_test.php

docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_version_verify_all.php

docker exec mbrisk-db mariadb -u mbriskuser -p<password> mbriskdata -e "
  SELECT value FROM settings WHERE name='db_version';
  SHOW COLUMNS FROM risk_request_log LIKE 'status';
  SHOW COLUMNS FROM risk_versions LIKE 'scoring_engine_version';
  SELECT name, value FROM settings WHERE name IN ('risk_strict_mode','risk_auto_heal_policy','risk_alert_webhook_url');
"
```

---

## 12. Production configuration

| Setting / env | Default | Purpose |
|---------------|---------|---------|
| `risk_strict_mode` | `0` | Fail-fast on invariant violations |
| `RISK_STRICT_MODE` | — | Env override for strict mode |
| `risk_auto_heal_policy` | see §7 | Watchdog repair behavior |
| `risk_alert_webhook_url` | `` | POST JSON alerts on threshold breach |
| `RISK_ALERT_DRIFT_THRESHOLD` | `5` | Max drift detections per minute before ALERT |

### Recommended production posture

- Enable strict mode after soak period: `risk_strict_mode = 1`
- Schedule watchdog cron (e.g. every 15 min)
- Wire webhook to monitoring (PagerDuty, Slack, Datadog)
- Bump `RISK_VERSION_SCORING_ENGINE_VERSION` when changing hash payload or scoring contract

---

## 13. Troubleshooting

| Symptom | Likely cause | Fix |
|---------|--------------|-----|
| Duplicate scores on API retry | Idempotency table missing | Upgrade to `20260732-001+` |
| Request stuck `PENDING` | Crash mid-execution | Retry same `request_id` — orchestrator re-runs |
| `idempotent_replay` but wrong data | Stale COMPLETED row | Delete row from `risk_request_log` for that key (ops only) |
| Replay drift after deploy | Engine version changed | Use `--compatibility-mode`; bump stored `scoring_engine_version` on backfill if intentional |
| Watchdog repairs not running | Policy set to `alert` | Set `mismatch: repair` or `drift: repair` in policy JSON |
| CE changes not scored (CLI) | No flush called | `risk_version_submit_flush_or_fail()` before exit |
| Alerts not reaching ops | Webhook unset | Configure `risk_alert_webhook_url` or custom alert hook |

---

## 14. Key PHP modules (orchestrator stack)

| Module | Responsibility |
|--------|----------------|
| `risk_version_submit.php` | Central orchestrator, queue, flush, audit buffer |
| `risk_version_idempotency.php` | Request state machine |
| `risk_version_scoring_hash.php` | Deterministic hash payload |
| `risk_version_scoring_engine.php` | Engine version constant + persist |
| `risk_version_strict.php` | Fail-fast toggle |
| `risk_version_replay.php` | Time-travel replay + drift |
| `risk_version_watchdog.php` | Background invariant verification |
| `risk_version_auto_heal.php` | Configurable repair policy |
| `risk_version_observability.php` | Metrics + alert hooks |
