# Phase 0 — Excel Import Analysis

**Status:** `EXCEL_SOURCE_NOT_AVAILABLE`

---

## 1. Availability Assessment (verified)

A repository-wide search (excluding `vendor`/`node_modules`) found **no Control Assignment / Control Details workbook**. The only spreadsheet files present are risk-import staging files:

| File | Path | Relevance |
|---|---|---|
| `Risks_Import_Template*.xlsx` (5 files) | `tmp/import_staging/` | Risk import templates — **NOT** the Control workbook |

**Conclusion:** The business Excel workbook (Sheet 1 "Control Assignment", Sheet 2 "Control Details") is **not present** in the repository or supplied workspace. I have **not** inspected it and **do not** fabricate its contents. The import analysis below is therefore a **specification of expected input + validation rules**, not an inspection of actual data.

---

## 2. Expected Input Structure (from §4 of the mandate)

### Sheet 1 — "Control Assignment"
| Column | Type | Expected mapping |
|---|---|---|
| Control Family | text | `ce_control_library.control_family` (NEW) |
| Control | text (code) | `ce_control_library.control_id` (join key) |
| Tên Control | text | `ce_control_library.title` |
| Trung tâm | text | `centers.name` → `centers.id` |
| Phòng ban | text | `team.name` → `team.value` |
| Vai trò | text | `user_business_roles.name` → `value` (decision Q-05) |

### Sheet 2 — "Control Details"
| Column | Type | Expected mapping |
|---|---|---|
| Controls | text (code) | join to Sheet 1 `Control` |
| Details | text | `control_measure.name` |
| Mô tả biện pháp | text | `control_measure.description` |

---

## 3. Data Quality Checks (to run when workbook is supplied)

1. **Headers** — verify exact column names match the expected structure (or record a mapping table).
2. **Data types** — codes are text; team/center names are text; no numeric coercion.
3. **Blank cells** — Control Code / Team / Measure name must not be blank.
4. **Duplicates** — duplicate Control Codes in Sheet 1; duplicate `(Control, Details)` in Sheet 2.
5. **Cross-sheet join** — every Sheet 2 `Controls` must resolve to a Sheet 1 `Control`.
6. **Controls without Details** — list Controls with no measures (allowed, warn).
7. **Details without a valid Control Code** — reject (orphan measures).
8. **Conflicting Primary Team** — same Control with two different `Trung tâm/Phòng ban` → reject or flag (business decides).
9. **Multiple Supporting Teams** — one Control with multiple `Phòng ban` rows where one is Primary and others Supporting → the workbook's Primary/Supporting distinction must be explicit (business decision Q-02).
10. **Ambiguous Trung tâm / Phòng ban / Vai trò** — names must match `centers.name` / `team.name` / `user_business_roles.name` (with fuzzy-match report).
11. **Duplicate / near-duplicate Measures** — flag similar `Details` text within a Control.

---

## 4. Organizational Mapping Gaps (identified)

| Excel term | System entity | Gap |
|---|---|---|
| Trung tâm | `centers` (plural) | OK (must match `centers.name`, not legacy `center.name`) |
| Phòng ban | `team` | OK (must match `team.name`) |
| Vai trò | `user_business_roles` | **decision needed** — role catalog is user-role-oriented (RISK_OWNER, RISK_TEAM, …); the Excel "Vai trò" may not match these values |
| Khối (block) | `centers.unit_type='BLOCK'` | Excel may reference "Khối" — map to BLOCK center |
| Primary vs Supporting | — | **no flag in described columns**; must be derived or added (Q-02) |

---

## 5. Import Mapping Proposal

- **Stage 1 — Validate + preview** (no writes): parse workbook, run §3 checks, produce a preview + data-quality report.
- **Stage 2 — Reconcile identifiers:** map Control Code ↔ `ce_control_library.control_id` (open question Q-04: code format reconciliation); map team/center/role names to IDs.
- **Stage 3 — Upsert Control master:** enrich `ce_control_library` (title/family), never insert a parallel control master.
- **Stage 4 — Upsert assignment + measures:** `control_assignment` (primary + supporting), `control_measure`.
- **Stage 5 — Audit:** record import batch, provenance (`assignment_source='excel_import'`), and per-row outcome.

**Import is one-time vs recurring:** decision D-13 (recorded in the Decision Register). Recommend a **repeatable, versioned, idempotent import** (re-import updates in place, never deletes historical assignments), rather than a one-time migration.

---

## 6. Import Validation Rules (server-side)

1. Control Code non-empty and unique per sheet; match to canonical code format.
2. Exactly one Primary Team per Control (reject multiple primaries).
3. Team/Center names resolve to existing IDs (reject unknown, with a reconciliation queue).
4. Measure name non-empty; `(control, measure code)` unique.
5. Cross-sheet join integrity (no orphan measures).
6. No import may hard-delete existing assignments (append + version).
7. No import may mutate another project's data (catalog-only import).

---

## 7. Error Handling & Reconciliation Strategy

- **Reject row** (hard): orphan measure (no valid Control), multiple primaries, unresolved team/center.
- **Flag for manual reconciliation** (soft): ambiguous role, near-duplicate measure, Control-without-details, team-name mismatch.
- **Dry-run mode** required before any write; full before/after report; import is **transactional per Control** (control + assignment + measures commit together or roll back).
- **Idempotency:** re-importing the same workbook yields no duplicate rows (natural-key upserts).
- **Audit:** import batch id + operator + row provenance recorded.

---

## 8. Explicit Statement

Because the workbook is unavailable, no Control Codes, Families, Measures, or Team assignments can be enumerated. The Control↔Measure relationship count, conflicting-primary detection, and near-duplicate measure analysis **cannot be performed** until the workbook is supplied. This is a hard dependency for the Excel import build (Phase 2 of the roadmap).
