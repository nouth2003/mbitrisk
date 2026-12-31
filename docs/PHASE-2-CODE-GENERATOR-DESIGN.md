# PHASE 2 — CODE GENERATOR TECHNICAL DESIGN

**Project:** MBIT Risk Management System — Control Management  
**Project Owner:** `bacpn5 — CTO`  
**Mode:** DESIGN SPECIFICATION ONLY (Not implemented; zero CE/OCE changes)  
**Date:** 2026-12-25

---

## 1. Sequence Storage Architecture (`RECOMMENDATION`)

The existing `cm_code_sequences` table (`PK sequence_key`, `UNIQUE (entity_type, prefix)`) already uses InnoDB row-level `SELECT ... FOR UPDATE` locking. Rather than creating ad-hoc tables per entity, we recommend **extending `cm_code_sequences` + adding a permanent `cm_issued_code_registry` ledger**:

### 1.1. Proposed Sequence Table Schema (Additive Evolution)

```sql
-- Existing cm_code_sequences evolves to support both global keys and per-Team SC keys:
--   CF:   sequence_key = 'CONTROL_FAMILY_V2',   entity_type = 'CONTROL_FAMILY',   prefix = 'CF',       pad_length = 3, last_value = 0
--   CM:   sequence_key = 'MEASURE_V2',          entity_type = 'MEASURE',          prefix = 'CM',       pad_length = 4, last_value = 0
--   SC:   Option 1 (Per-Team): sequence_key = 'SC_TEAM:{TEAM_PREFIX}', entity_type = 'SECURITY_CONTROL', prefix = '{TEAM_PREFIX}-SC', pad_length = 3
--         Option 2 (Global):   sequence_key = 'SECURITY_CONTROL_V2',   entity_type = 'SECURITY_CONTROL', prefix = 'SC', pad_length = 3 (formatted '{TEAM_PREFIX}-SC-{SEQ}')
--
-- Legacy rows ('CONTROL_FAMILY' -> ENT-CF, 'MEASURE' -> MSR, 'SECURITY_CONTROL' -> SC) are deactivated (is_active = 0)
-- rather than deleted, preserving historical audit trail.

CREATE TABLE IF NOT EXISTS cm_issued_code_registry (
    code VARCHAR(64) NOT NULL,
    entity_type ENUM('CONTROL_FAMILY','SECURITY_CONTROL','MEASURE') NOT NULL,
    entity_id INT(11) DEFAULT NULL,
    team_id INT(11) DEFAULT NULL,
    issued_by INT(10) unsigned NOT NULL DEFAULT 0,
    issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (code),
    KEY idx_cicr_entity (entity_type, entity_id),
    KEY idx_cicr_team (team_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 1.2. Database Constraints (Defense in Depth)
1. `cm_control_families`: existing `UNIQUE KEY uq_cm_cf_code (family_code)` — unchanged.
2. `ce_control_library`: existing `UNIQUE KEY uk_ce_lib_control_id (control_id)` — unchanged.
3. `cm_measure_catalog`: existing `UNIQUE KEY uq_cm_mc_code (measure_code)` — unchanged.
4. `cm_issued_code_registry`: `PRIMARY KEY (code)` — permanently blocks code reuse across all entities even if a soft-deleted or rebuilt row were ever purged.
5. `team`: `UNIQUE KEY uk_team_prefix (prefix)` + `team_prefix_registry (PRIMARY KEY prefix)` (delivered in Phase 1).

---

## 2. Concurrency, Locking & Collision-Skip Algorithm

### 2.1. Transaction & Locking Guarantees
- All code allocations **must** run inside an InnoDB transaction (`$ownTx = !$db->inTransaction()`).
- Acquire an exclusive row lock via `SELECT ... FROM cm_code_sequences WHERE sequence_key = :k FOR UPDATE`.
- For **Per-Team SC sequences** (`SC_TEAM:{TEAM_PREFIX}`): on first creation for a Team, run `INSERT IGNORE INTO cm_code_sequences (sequence_key, entity_type, prefix, pad_length, last_value, is_active) VALUES (:k, 'SECURITY_CONTROL', :p, 3, 0, 1)` **before** `SELECT ... FOR UPDATE`, eliminating race conditions on lazy row initialization.
- **No `SELECT MAX(code)+1`**: strictly prohibited due to phantom-read races under concurrent requests.

### 2.2. Collision Check Matrix (Per Entity)

| Entity | Candidate Format | Tables Checked Before Issuance | On Collision |
|---|---|---|---|
| **Control Family** | `CF-001` | `cm_control_families.family_code` + `cm_issued_code_registry.code` | Increment & retry (up to `MAX_SKIP = 1000`), then fail closed (`CmConflictException`) |
| **Security Control** | `{TEAM_PREFIX}-SC-001` | `ce_control_library.control_id` + `cm_issued_code_registry.code` | Increment & retry (up to `MAX_SKIP = 1000`), then fail closed (`CmConflictException`) |
| **Control Measure (New)** | `CM-0001` | `cm_measure_catalog.measure_code` + `framework_controls.control_number` + `cm_measure_source_map.source_control_number` + `cm_issued_code_registry.code` | **Skip & check next** (`CM-0001` → `CM-0002`, up to `MAX_SKIP = 1000`); never modify Legacy codes |

### 2.3. Pseudocode — Transaction-Safe Allocator with Collision-Skip

```php
function allocateCode(PDO $db, string $entityType, ?int $primaryTeamId, int $actorUserId): string
{
    $ownTx = !$db->inTransaction();
    if ($ownTx) {
        $db->beginTransaction();
    }
    try {
        // 1. Resolve sequence_key & format prefix
        if ($entityType === 'CONTROL_FAMILY') {
            $seqKey = 'CONTROL_FAMILY_V2';
            $codePrefix = 'CF';
            $padLength = 3;
        } elseif ($entityType === 'MEASURE') {
            $seqKey = 'MEASURE_V2';
            $codePrefix = 'CM';
            $padLength = 4;
        } elseif ($entityType === 'SECURITY_CONTROL') {
            $team = lockAndValidateActiveTeamWithPrefix($db, $primaryTeamId);
            // Fails closed if team missing, inactive, or team.prefix IS NULL / invalid
            $teamPrefix = $team['prefix']; // e.g. 'CLOUD'
            $seqKey = 'SC_TEAM:' . $teamPrefix; // (or 'SECURITY_CONTROL_V2' if DEC-CODE-06 chooses Global)
            $codePrefix = $teamPrefix . '-SC';
            $padLength = 3;
            $db->prepare(
                "INSERT IGNORE INTO cm_code_sequences (sequence_key, entity_type, prefix, pad_length, last_value, is_active)
                 VALUES (:k, 'SECURITY_CONTROL', :p, 3, 0, 1)"
            )->execute([':k' => $seqKey, ':p' => $codePrefix]);
        } else {
            throw new CmValidationException('Unsupported entity_type');
        }

        // 2. Exclusive InnoDB row lock on sequence counter
        $seq = fetchForUpdate($db, 'SELECT * FROM cm_code_sequences WHERE sequence_key = :k FOR UPDATE', [':k' => $seqKey]);
        if (!$seq || (int) $seq['is_active'] !== 1) {
            throw new CmValidationException("Sequence inactive or missing: {$seqKey}");
        }

        // 3. Collision-skip loop (bounded to prevent infinite loops)
        $maxSkip = 1000;
        $nextVal = (int) $seq['last_value'];
        $candidate = null;

        for ($attempt = 0; $attempt < $maxSkip; $attempt++) {
            $nextVal++;
            $tryCode = $codePrefix . '-' . str_pad((string) $nextVal, $padLength, '0', STR_PAD_LEFT);
            if (!codeExistsAnywhere($db, $entityType, $tryCode)) {
                $candidate = $tryCode;
                break;
            }
        }

        if ($candidate === null) {
            throw new CmConflictException("Unable to allocate unique code within {$maxSkip} steps for {$seqKey}");
        }

        // 4. Advance sequence & permanently reserve in cm_issued_code_registry
        $db->prepare('UPDATE cm_code_sequences SET last_value = :v WHERE sequence_key = :k')
           ->execute([':v' => $nextVal, ':k' => $seqKey]);
        $db->prepare(
            'INSERT INTO cm_issued_code_registry (code, entity_type, team_id, issued_by) VALUES (:c, :t, :tid, :uid)'
        )->execute([':c' => $candidate, ':t' => $entityType, ':tid' => $primaryTeamId, ':uid' => $actorUserId]);

        if ($ownTx) {
            $db->commit();
        }
        return $candidate;
    } catch (\Throwable $e) {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
```

### 2.4. `codeExistsAnywhere()` Check for `MEASURE` (`CM-0001`)

```sql
SELECT 1 FROM cm_issued_code_registry WHERE code = :c LIMIT 1
UNION ALL
SELECT 1 FROM cm_measure_catalog WHERE measure_code = :c LIMIT 1
UNION ALL
SELECT 1 FROM framework_controls WHERE control_number = :c LIMIT 1
UNION ALL
SELECT 1 FROM cm_measure_source_map WHERE source_control_number = :c LIMIT 1
LIMIT 1;
```
*(Recommend adding non-unique index `KEY idx_fc_control_number (control_number)` on `framework_controls` if absent, so the collision probe is O(log N) indexed rather than a table scan on 3,068 rows.)*

---

## 3. Retry Strategy, Exhaustion, Soft-Delete, Audit & Backward Compatibility

| Concern | Design Specification |
|---|---|
| **Deadlock / Lock-Wait Retry** | On MySQL error `1213` (deadlock) or `1205` (lock wait timeout) or `1062` (duplicate key race), retry the outer allocation transaction up to **3 times** with exponential jitter (50ms, 150ms, 300ms); fail closed with HTTP `409 Conflict` if exhausted. |
| **Sequence Exhaustion (`999` / `9999`)** | `str_pad((string)$nextVal, $padLength, '0', STR_PAD_LEFT)` naturally overflows from `CF-999` → `CF-1000`, `CLOUD-SC-999` → `CLOUD-SC-1000`, and `CM-9999` → `CM-10000` without truncation or collision (all target columns are `VARCHAR(64)`). Emit an operational warning log when `last_value` reaches 80% of padded capacity (`800` for 3-digit, `8000` for 4-digit). |
| **Soft Delete & Zero Reuse** | Deleting/deprecating a CF, SC, or CM sets `lifecycle_status = 'archived'` / `approval_status = 'deprecated'`, **never** decrements `cm_code_sequences.last_value`, and **never** removes the code from `cm_issued_code_registry`. |
| **Audit Log** | Every code issuance and entity creation writes a correlated `operation_id` event in `cm_audit_log` capturing `sequence_key`, generated `code`, `primary_team_id`, and `team_prefix` (for SC). |
| **Rollback Safety** | If entity `INSERT` fails after `allocateCode()` inside the same transaction, InnoDB rolls back `cm_code_sequences.last_value` and `cm_issued_code_registry` atomically (zero orphan reservations). |
| **Backward Compatibility** | Existing `ISO27001-*`, `MSR-NNNNNN`, `CM-A51x-M0x`, and `LEG-MSR-*` codes remain 100% valid in all read/query/assessment paths. Only *new* allocations use `CF-001`, `{TEAM_PREFIX}-SC-001`, and `CM-0001`. |
