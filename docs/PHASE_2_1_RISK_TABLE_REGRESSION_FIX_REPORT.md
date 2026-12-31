# PHASE 2.1 — RISK TABLE REGRESSION FIX REPORT

**Program:** MBITRisk Sequential Remediation and Independent Verification  
**Phase:** 2.1 — Risk Table Loading Regression in Hierarchical Organization Filters  
**Date:** 2026-12-13  
**Status:** **PASS**  
**Next phase authorized:** NO — explicit user authorization required.

---

# 1. Executive Summary

Phase 2.1 is complete. The Delete Risks table no longer remains in an indefinite “Loading...” state after hierarchical filtering.

The failure was **client-side**, not a backend filter failure:

- The page is rendered and paginated by the server.
- The global DataTables default sets `serverSide: true`.
- The `#zero_config` initialization did not override `serverSide` and did not provide an Ajax URL.
- DataTables 2.2.2 therefore entered its Ajax path with `ajax = null` and threw:
  `TypeError: Cannot read properties of null (reading 'url')`.
- DataTables had already replaced the server-rendered `<tbody>` with a `Loading...` placeholder, so the rows disappeared even though the HTTP response contained them.

The fix is a local DataTables override on `admin/delete_risks.php`:

```js
processing: false,
serverSide: false,
```

The table is now initialized in local (server-rendered) mode, displays the rows, sorts the current page, and no longer shows a stuck loading placeholder.

A related fail-closed gap was found and fixed during regression testing: an unsupported but syntactically valid unit token such as `org_units[]=bogus:1` was silently dropped. It is now treated as invalid, so a mixed selection cannot degrade into a partial valid result.

All required automated tests pass. Authenticated browser verification passes for Division, Center, Department, multi-Center narrowing, pagination, refresh, Back/Forward, zero-result, and invalid selections. The shared business database remains unchanged.

---

# 2. Reproduction Steps

## 2.1 Authenticated browser setup

- Opened `https://localhost/` in the in-app browser.
- Signed in with an authenticated system-admin session.
- Navigated to the affected page:
  `https://localhost/admin/delete_risks.php`

## 2.2 Reproduction URL

```text
https://localhost/admin/delete_risks.php?risk_id=&org_block_id=12&org_all_division=1&regulation=0
```

This is Division 12 (“Khối CNTT”) with “All Division” selected.

## 2.3 UI reproduction flow

1. Select Organization Scope = “Khối CNTT (568)”.
2. Uncheck “All Division”.
3. Select Center = “Trung tâm An toàn thông tin - Khối CNTT (68)”.
4. Select Department = “Phòng Giám sát & Điều tra ANM (16)”.
5. Click **Filter**.
6. Observe the Risk table.

The final filtered URL was:

```text
https://localhost/admin/delete_risks.php?risk_id=&org_block_id=12&org_units%5B%5D=center%3A2&org_department_ids%5B%5D=41&regulation=0
```

## 2.4 Observed failure before the fix

- The server returned HTTP 200 and the raw HTML contained the correct Risk rows.
- The browser table displayed only `Loading...` and no Risk rows.
- The browser console reported the DataTables `null.url` TypeError.
- No further DataTables draw or pagination completed.

---

# 3. Root Cause

## 3.1 Exact cause

`header.php` applies a global DataTables default:

```js
Object.assign(DataTable.defaults, {
    // ...
    processing: true,
    serverSide: true,
    // ...
});
```

`admin/delete_risks.php` initializes its server-rendered table with:

```js
$('#zero_config').DataTable({
    paging: false,
    info: false,
    searching: false,
    order: [[1, 'asc']],
    columnDefs: [{'targets': 0, 'orderable': false}],
});
```

It did not override `serverSide` or `processing`, and it did not provide an `ajax` URL because the rows are already in the DOM.

DataTables 2.2.2 inherited `serverSide: true` and `ajax: null`, entered its Ajax path, and evaluated `o.url` on a null object. That threw the TypeError. Before throwing, DataTables had replaced the `<tbody>` with:

```html
<tr><td colspan="10" class="dt-empty">Loading...</td></tr>
```

The rows were present in the HTTP response but were removed from the rendered table by the failed DataTables initialization.

## 3.2 Why the filter selection appeared to trigger it

The filter is a normal GET form, so every Filter click performs a full page load. The DataTables initialization fails on every load of this page, not only when a Center or Department is selected. The loading state was simply most noticeable after applying the hierarchical filter.

## 3.3 Backend filter behavior was not the cause

The backend was returning the correct rows and counts before the fix. Direct server-response checks confirmed:

| Selection | Expected / observed server total |
|---|---:|
| Division 12, all division | 568 |
| Division 12 + Center 2 | 68 |
| Division 12 + Center 2 + Department 41 | 16 |
| Division 12 + Centers 2 and 7 | 100 |
| Division 12 + Centers 2 and 7 + Department 41 | 48 |

The backend hierarchy resolver and SQL filter were therefore correct for the reported scenario.

## 3.4 Secondary fail-closed defect found during regression

`org_scope_selection_from_request()` parsed `org_units[]=bogus:1` as a syntactically valid token with type `bogus`, but only added `center` and `direct` types to the selection. Unknown types were silently dropped. A mixed selection such as `center:2` plus `bogus:1` could therefore resolve as if only `center:2` had been supplied.

That violated the required “invalid active filters fail closed” rule. It was fixed in the same phase because it was exposed by the new regression test and is directly in scope for invalid organization tokens.

---

# 4. Evidence Before Fix

## 4.1 Server response

For the reproduction URL:

- HTTP status: **200**
- Raw server HTML contained **100** `input[name="risks[]"]` rows.
- Server summary: **“Showing 1-100 of 568 matching Risks”**
- Therefore the backend query succeeded and returned the expected data.

## 4.2 Browser-rendered table

- Rendered Risk rows: **0**
- Table body:

```html
<tr><td colspan="10" class="dt-empty">Loading...</td></tr>
```

- Visible page text included `Loading...`.
- Summary still showed `Showing 1-100 of 568 matching Risks`, proving the server data had arrived.

## 4.3 Browser console

```text
TypeError: Cannot read properties of null (reading 'url')
    at Ne (dataTables.min.js:4:31782)
    at C (dataTables.min.js:4:24871)
    at d (dataTables.min.js:4:26859)
    at n (dataTables.min.js:4:35052)
    at Me (dataTables.min.js:4:35326)
    at HTMLTableElement.<anonymous> (dataTables.min.js:4:6980)
    at H.fn.DataTable (dataTables.min.js:4:95583)
```

The DataTables version is **2.2.2**. The crashing code path is the Ajax initialisation branch, where `o.url` is read when `o` is null.

## 4.4 DataTables defaults observed in the browser

```text
DataTable.defaults.ajax = null
DataTable.defaults.serverSide = true
```

The page's local initialization did not override either value.

---

# 5. Files Changed

| File | Change |
|---|---|
| `admin/delete_risks.php` | Added `processing: false` and `serverSide: false` to the `#zero_config` DataTable initialization, with a comment explaining why. |
| `includes/org_scope.php` | Unsupported but syntactically valid `org_units[]` token types are now added to `invalidTokens` instead of being silently ignored. |
| `tests/delete_risks_hierarchy_regression_test.php` | New isolated regression test (28 checks) covering the hierarchy matrix, empty/invalid selections, pagination, and the exact DataTables source contract. |
| `PHASE_2_1_RISK_TABLE_REGRESSION_FIX_REPORT.md` | This report. |

No Team/Risk concurrency code, deletion idempotency code, RBAC semantics, or schema was changed.

---

# 6. Implementation Details

## 6.1 Client-side fix

`admin/delete_risks.php` now initializes the server-rendered table as follows:

```js
$('#zero_config').DataTable({
    // This table is rendered and paginated by the server. Override the
    // global DataTables server-side default so it does not try to use a
    // null Ajax URL, which replaces the rows with a permanent
    // "Loading..." placeholder.
    paging: false,
    info: false,
    searching: false,
    processing: false,
    serverSide: false,
    order: [[1, 'asc']],
    columnDefs: [{'targets': 0, 'orderable': false}],
});
```

Why this is the correct local fix:

- The table is already fully rendered and paginated by `get_delete_risk_table()`.
- `serverSide: false` prevents DataTables from entering the Ajax path.
- `processing: false` prevents the `Loading...` processing placeholder from persisting.
- `paging: false`, `info: false`, and `searching: false` preserve the existing server-side pagination design.
- Sorting remains enabled for the currently displayed page.
- The global `serverSide: true` default remains available for other pages that genuinely use Ajax DataTables.

## 6.2 Fail-closed resolver fix

In `org_scope_selection_from_request()`:

```php
if ($parsedUnit['type'] === 'center') {
    $centerIds[] = $parsedUnit['id'];
} elseif ($parsedUnit['type'] === 'direct') {
    $directTeamIds[] = $parsedUnit['id'];
} else {
    // Syntactically valid but unsupported unit namespace. Treat it
    // as invalid instead of silently dropping it, so a mixed
    // selection cannot degrade into a partial valid result.
    $invalidTokens[] = $unitToken;
}
```

The invalid token is appended to the selection tokens, so `org_scope_validate_selection()` marks the whole selection invalid and `build_delete_risk_filter_where()` emits `1=0`. The result is zero Risks, not an unrestricted or partially valid query.

## 6.3 Business rules preserved

- Division includes direct Teams and Teams under child Centers.
- Center includes all Teams under that Center.
- Department narrows only its own Center.
- Other selected Centers without Department selections remain fully included.
- Multiple selections form a union without duplicate Teams.
- Empty units remain visible in the organization tree.
- Invalid active filters fail closed.
- Team remains the primary Risk owner.
- Legacy `team_id[]` remains functional.
- Unresolved handling is unchanged.
- No hardcoded organizational IDs were introduced.
- Center 23 was not assigned to a parent.
- RBAC semantics were not changed.

---

# 7. Automated Test Results

## 7.1 New regression suite

Command:

```bash
docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
  php /var/www/simplerisk/tests/delete_risks_hierarchy_regression_test.php
```

Result: **28 checks, 0 failures**

Coverage:

- Division includes direct Teams and child-Center Teams.
- Center includes all Teams under that Center.
- Department narrows its own Center to the exact Team.
- Multiple Centers form a union of their Teams.
- Department narrowing affects only its Center; other selected Centers remain complete.
- Empty Center is valid and returns zero Risks.
- Active filter with zero Teams emits `1=0` (fail closed).
- Department outside the selected Center is invalid.
- Unknown Center is invalid.
- Malformed token is invalid.
- Mixed valid + invalid token fails closed.
- Center/Department without a Division is invalid.
- Invalid Division token fails closed.
- Legacy `team_id[]` remains functional.
- Pagination reports `Showing 101-101 of 101`.
- Pagination renders one row and preserves organization parameters.
- Server-rendered pagination HTML contains no `Loading...` placeholder.
- `admin/delete_risks.php` contains `serverSide: false`.
- `admin/delete_risks.php` contains `processing: false`.
- `admin/delete_risks.php` does not force `serverSide: true`.
- `header.php` still provides the global `serverSide: true` default for AJAX tables.

## 7.2 Existing read-only tests

| Test | Result |
|---|---|
| `tests/org_scope_test.php` | 110 checks, 0 failures |
| `tests/delete_risks_filter_test.php` | 23 checks, 0 failures |
| `tests/org_scope_dom_escape_test.js` | PASS |

## 7.3 PHP and JavaScript syntax

| Check | Result |
|---|---|
| `php -l admin/delete_risks.php` | PASS |
| `php -l includes/org_scope.php` | PASS |
| `php -l tests/delete_risks_hierarchy_regression_test.php` | PASS |
| `node --check` on extracted inline Delete Risks script | PASS |
| `node --check tests/org_scope_dom_escape_test.js` | PASS |

---

# 8. Browser Verification Results

Authenticated browser testing was executed against `https://localhost/`.

| Case | Result |
|---|---|
| A — Division only (`org_block_id=12&org_all_division=1`) | 100 rows displayed, 568 total, no `Loading...`, no console errors |
| B — Division + Center 2 | 68 rows, `Showing 1-68 of 68`, no errors |
| C — Division + Center 2 + Department 41 | 16 rows, `Showing 1-16 of 16`, no errors |
| D — Division + Centers 2 and 7 | 100 rows, `Showing 1-100 of 100`, no errors |
| E — Centers 2 and 7 + Department 41 | 48 rows, `Showing 1-48 of 48`, no errors |
| F — Center + Department after refresh | 16 rows after refresh; block 12, Center 2, Department 41 restored |
| G — Browser Back/Forward | Back restored C (16 rows); Forward restored D (100 rows); no errors |
| Department change | Changed 41 → 42 via the browser; URL updated to `org_department_ids[]=42`; 24 rows, `Showing 1-24 of 24` |
| Pagination | Division page 2 showed 100 rows, `Showing 101-200 of 568`; page 2 active |
| Zero-result | Center 3 + Department 31 showed 0 rows, `No data available in table`, `Showing 0-0 of 0`, no indefinite loading |
| Invalid Department under Center | Center 7 + Department 41 showed error `Team 41 does not belong to a selected Center.`, 0 rows |
| Invalid Center | Center 999999 showed error `Center 999999 is not a Center.`, 0 rows |
| Invalid Division | `org_block_id=abc` showed error `Invalid Division selection.`, 0 rows |
| Missing Division | Center 2 + Department 41 without a Division showed error `A Division is required for Center/Department selection.`, 0 rows |
| Unknown token type | `bogus:1` showed error `Unknown organizational selection type: bogus`, 0 rows |
| JavaScript console on fixed page | No errors |
| Failed network requests | None observed |

The authenticated test session was logged out after verification. A leftover admin session row created during testing was removed from the `sessions` table. No Risk deletion was executed.

---

# 9. Network Request/Response Evidence

## 9.1 Document request for the filtered page

Example request (Center 2 + Department 41):

```text
GET https://localhost/admin/delete_risks.php?risk_id=&org_block_id=12&regulation=0&org_units%5B%5D=center%3A2&org_department_ids%5B%5D=41
```

Observed response:

```text
HTTP status: 200
Content-Type: text/html; charset=utf-8
Content-Length: 19300 (gzip)
Cache-Control: no-store, no-cache, must-revalidate
Server: nginx/1.29.7
X-Powered-By: PHP/8.3.30
X-Frame-Options: DENY
X-Content-Type-Options: nosniff
```

The raw server response contained:

```text
 Showing 1-16 of 16 matching Risks
 16 rows with name="risks[]"
```

For the reproduction URL:

```text
HTTP status: 200
Showing 1-100 of 568 matching Risks
100 rows with name="risks[]"
```

## 9.2 Browser-rendered result after the fix

| URL | Server rows | Browser rows | Browser summary | `Loading...` | Console errors |
|---|---:|---:|---|---:|---|
| Center 2 + Department 41 | 16 | 16 | `Showing 1-16 of 16 matching Risks` | 0 | 0 |
| Reproduction (Division 12, all) | 100 | 100 | `Showing 1-100 of 568 matching Risks` | 0 | 0 |

The previous `null.url` TypeError was absent from the console in both cases.

---

# 10. Database Integrity Results

## 10.1 Shared business database `mbriskdata`

```text
risks = 598
teams = 57
centers = 16
role_scopes = 410
user_to_team = 624
risk_deletion_jobs = 0
operation_id audit rows = 0
PHASE21 Risks = 0
PHASE21 Teams = 0
PHASE21 Centers = 0
```

No Risk ownership, Team, Center, or RBAC data changed.

## 10.2 Isolated test database `mbrisk_test123`

After the regression suite:

```text
risks=0 team=0 centers=0 risk_deletion_jobs=0 audit_log=0 roles=6 user=1
```

## 10.3 Expected authentication writes

Authenticated browser verification produced the expected user-auth audit events:

- `Username "admin" logged in successfully.`
- `Username "admin" logged out successfully.`

These are normal authentication audit events, not Risk/Team/Center test artifacts. No audit records were deleted.

## 10.4 Test-session cleanup

The browser test session was logged out. A leftover admin session row created during the test run was removed from the `sessions` table. No `uid=9` test session remains.

---

# 11. Phase 0–2 Regression Results

| Suite | Result |
|---|---|
| `delete_risks_hierarchy_regression_test.php` | 28 checks, 0 failures |
| `delete_risk_core_transaction_test.php` | PASS |
| `team_integrity_test.php` | 16 checks, 0 failures |
| `team_delete_synthetic_test.php` | 7 checks, 0 failures |
| `risk_delete_integrity_test.php` | 13 checks, 0 failures |
| `delete_risks_transactional_result_test.php` | 12 checks, 0 failures |
| `risk_delete_retry_test.php` | 7 checks, 0 failures |
| `risk_delete_toctou_test.php` | 4 checks, 0 failures |
| `phase1_concurrency_test.php` | 21 checks, 0 failures |
| `phase2_audit_idempotency_test.php` | 32 checks, 0 failures |
| `org_scope_test.php` | 110 checks, 0 failures |
| `delete_risks_filter_test.php` | 23 checks, 0 failures |
| `org_scope_dom_escape_test.js` | PASS |

No Phase 0, Phase 1, or Phase 2 behavior regressed.

---

# 12. Remaining Limitations

1. **Global DataTables default remains `serverSide: true`.** This is correct for genuine Ajax tables, but other server-rendered tables that do not explicitly override it could have the same failure. This phase fixed the reported page and did not audit every DataTables page.
2. **No third-party human audit.** Verification was performed by source review, an authenticated browser session, isolated automated tests, and direct database checks.
3. **Browser testing used the shared DB read-only.** No Risk deletion was executed. Synthetic mutation tests used `mbrisk_test123`.
4. **Pagination in the automated test is server-HTML based.** The browser pagination flow was also verified separately.
5. **Phase 3 was not started.**
6. **The global resolver still treats `org_all_division=1` as authoritative over lower-level tokens.** This is the existing “All Division” semantics. The UI unchecks it when a lower-level selection is made; its semantics were not changed.

---

# 13. Acceptance Criteria Matrix

| Criterion | Status | Evidence |
|---|---|---|
| Root cause identified | **PASS** | Global `serverSide: true` + `ajax: null` caused DataTables 2.2.2 to throw `null.url` and replace rows with `Loading...`. |
| Reproduction scenario fixed | **PASS** | Reproduction URL and Center 2 + Department 41 both render rows with no loading state. |
| Automated tests created and passing | **PASS** | New 28-check hierarchy/DataTables regression test. |
| Authenticated browser verification | **PASS** | Division, Center, Department, multi-Center, pagination, refresh, Back/Forward, zero-result, invalid cases. |
| Risk table no longer indefinitely loading | **PASS** | 0 `Loading...` occurrences; no console errors. |
| Valid selections display correct Risks | **PASS** | 568 / 68 / 16 / 100 / 48 counts match the approved rules. |
| Invalid selections fail closed | **PASS** | Invalid Center, Department, Division, missing Division, and unknown token all return 0 rows with an error. |
| Zero-result selections show an empty state | **PASS** | `No data available in table`, `Showing 0-0 of 0`. |
| No Phase 0–2 regression | **PASS** | All listed suites pass. |
| Shared business DB unchanged | **PASS** | 598 Risks, 57 Teams, 16 Centers, 410 role_scopes, 624 user_to_team. |
| No test artifacts in shared DB | **PASS** | 0 PHASE21 Risk/Team/Center rows; 0 deletion jobs; 0 operation audit rows. |
| Independent verification | **PASS** | Source re-read, separate browser session, isolated tests, direct DB queries. |

---

# 14. Final PASS/FAIL Decision

## Phase 2.1 decision: **PASS**

The reported regression is fixed. The Risk table displays the correct server-rendered rows, no longer remains in an indefinite loading state, preserves the approved hierarchy semantics, fails closed on invalid selections, and shows a proper empty state for zero-result selections.

Phase 3 has **not** been started.

Await explicit user authorization before beginning Phase 3.
