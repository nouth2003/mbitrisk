# SAFE TEST DATA CLEANUP

**Engineering standard.** Applies to all test suites, test fixtures, migration scripts,
and any ad-hoc maintenance command that modifies or deletes data in this repository.

**Purpose:** prevent destructive mistakes against production-like data (the 2026-10-01
incident where `DELETE ... WHERE username LIKE 'h_%'` deleted five real user accounts).

---

## Mandatory rules

1. **Never use broad `LIKE` for destructive identity cleanup.**
   Forbidden: `LIKE '%test%'`, `LIKE 'user%'`, `LIKE 'h_%'`, `LIKE '_%'`, `REGEXP ...`
   against identity/security-critical tables (`user`, `role_scopes`, `roles`,
   `permissions`, `role_permissions`).

2. **Track exact inserted IDs.**
   Capture the inserted primary key immediately (`$db->lastInsertId()`), not a name.

3. **Assert expected row count before `DELETE`.**
   ```sql
   -- identify exact test ids; expected_count = N
   SELECT COUNT(*) ... WHERE id IN (exact ids)
   -- ASSERT actual == expected; if not, STOP (rollback) — never continue.
   ```

4. **Use transactions where supported.**
   `BEGIN` → create → test → cleanup exact ids → verify → `COMMIT`; on any assertion
   failure `ROLLBACK` and stop.

5. **Roll back on mismatch.** Never continue after a count/identity mismatch.

6. **Never delete real users during tests.** Tests create their own users and delete
   only those exact IDs.

7. **Never infer test ownership from names.** A username/name is not proof a row was
   created by the test. Ownership = the exact inserted ID registered by this test.

8. **Verify post-cleanup zero residue.** After cleanup, assert the test-created ids are gone
   (`COUNT(*) WHERE id IN (test ids) == 0`).

9. **Keep production-like identity tables protected.** Prefer functional guards; treat
   `user`, `role_scopes`, `roles`, `permissions`, `role_permissions` as protected.

10. **Treat migration scripts as production code.** No broad `DELETE`/`UPDATE` on identity
    data; idempotent; report failures; never claim partial success.

---

## Isolated test database (MBITRisk remediation)

Mutation-heavy tests must run against the dedicated test database, never the shared
business database:

```bash
docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
  php /var/www/simplerisk/tests/<test>.php
```

`tests/test_db_bootstrap.php` provides:

- `test_db_guard()` — exits with status 1 unless `DB_DATABASE=mbrisk_test123`.
- `test_db_reset()` — truncates the isolated DB and reseeds only synthetic roles/user.
- synthetic fixture helpers for Blocks, Centers, Teams, Risks, and Review Cycles.

Read-only tests may run against the shared business DB:

- `tests/org_scope_test.php`
- `tests/delete_risks_filter_test.php`
- `tests/team31_acceptance_test.php`

Do not run destructive or mutation-heavy tests against `mbriskdata`. The shared DB
baseline is verified after the isolated suites (Risks, Teams, Centers, RBAC counts, and
no test artifacts).

---

## Safe vs unsafe examples

### UNSAFE (do not do this)

```sql
DELETE FROM `user` WHERE username LIKE 'h_%';            -- deletes real accounts
DELETE FROM `user` WHERE username LIKE '%test%';          -- broad, name-based
DELETE FROM role_scopes WHERE user_id IN (SELECT value FROM `user` WHERE name LIKE '%tmp%');
```

### SAFE

```sql
-- 1) capture exact id at creation
$uid = (int) $db->lastInsertId();

-- 2) assert exact count before delete
$actual = (int) $db->query("SELECT COUNT(*) FROM `user` WHERE value = " . $uid)->fetchColumn();
if ($actual !== 1) { throw new RuntimeException('cleanup safety: unexpected user count'); }

-- 3) delete exact id
$db->exec('DELETE FROM role_scopes WHERE user_id = ' . $uid);
$db->exec('DELETE FROM `user` WHERE value = ' . $uid);

-- 4) verify zero residue
assert((int) $db->query("SELECT COUNT(*) FROM `user` WHERE value = " . $uid)->fetchColumn() === 0);
```

For multiple rows:

```sql
-- test_user_ids = [101, 102, 103] (exact inserted ids)
SELECT COUNT(*) FROM `user` WHERE value IN (101,102,103);   -- must equal 3
DELETE FROM `user` WHERE value IN (101,102,103);
SELECT COUNT(*) FROM `user` WHERE value IN (101,102,103);   -- must equal 0
```

---

## Guard (recommended)

Where the test framework permits, wrap user cleanup in a helper that refuses to run
unless the target id is in a set of ids registered by this test:

```php
function assert_test_owned_record(PDO $db, string $table, int $id, array $registeredIds): void
{
    if (!in_array($id, $registeredIds, true)) {
        throw new RuntimeException("refusing cleanup: id {$id} not registered as test-owned");
    }
}
```

No secret, password, hash, or token may ever appear in cleanup code, logs, or reports.