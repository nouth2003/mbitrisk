# Project Management MVP — Demonstration Guide

## 1. Important Data Constraint (`mbriskdata` vs. `mbrisk_test123`)

- In `mbriskdata`, Project `937` (`project new for bacpn5`) has **2 dangling rows** in `project_risks` (referencing missing Risk IDs `2739` and `2997`) and **0 valid linked risks**.
- Per strict non-interference rules, the MVP **does not** repair `project_risks` and **does not** insert synthetic business data into `mbriskdata`.
- **Two demonstration modes are available:**
  1. **Live `mbriskdata` safety demonstration (`/projects/mvp/index.php`):** Shows Project `937` with `0` valid risks (proving dangling risks `2739`/`2997` are filtered out and rejected on direct URL access `/projects/mvp/risks.php?project_id=937&risk_id=2739`).
  2. **Full End-to-End Functional Demonstration (`mbrisk_test123`):** Uses synthetic fixtures (`Project 9001`, `Risk 5001 / MVP-RSK-001`, `Teams 201..204` across `Centers 101..102`) seeded by `tests/mvp_project_controls_test.php`.

---

## 2. Step-by-Step End-to-End Walkthrough

1. **Seed synthetic demo dataset in `mbrisk_test123`:**
   ```bash
   docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
     php /var/www/simplerisk/tests/mvp_project_controls_test.php
   ```
   *(To view in browser against `mbrisk_test123`, temporarily point `mbrisk-web`'s `SIMPLERISK_DB_DATABASE` env var to `mbrisk_test123` in a local dev override—never in production—and revert afterward.)*
2. **Open MVP Landing Page:** `/projects/mvp/index.php`
   - Verify Project `9001` (`MVP Synthetic Project Alpha`) shows `1` valid risk, `2` controls, `2` measures, and Primary Team summary (`MVP Team A2`).
3. **Open Project Detail:** `/projects/mvp/detail.php?id=9001`
   - Verify only valid Risk `5001` (`MVP-RSK-001`) appears; dangling risk `999999` is hidden.
4. **Open Risk Controls:** `/projects/mvp/risks.php?project_id=9001&risk_id=5001`
   - Search and assign a verified active control from `ce_control_library` (e.g., `ISO27001-A.5.1`).
   - Create a Project-local Control (e.g., `PRJ-9001-CTL-1`).
5. **Open Control Detail:** `/projects/mvp/controls.php?project_id=9001&risk_id=5001&control_id=<id>`
   - Assign **Primary Team** (`MVP Team A1`) and multiple **Supporting Teams** (including cross-center `MVP Team B1`).
   - Add two **Measures** (`Measure One`, `Measure Two`) and verify both default to `INHERITED` with Primary Team `MVP Team A1`.
6. **Test Override & Parent Cascade (Option C):**
   - Open Measure 2 (`/projects/mvp/measures.php?...&measure_id=<m2>`) → click **Override** to `MVP Team B2` → verify badge changes to `OVERRIDDEN`, parent control remains `MVP Team A1`.
   - Add an independent Supporting Team to Measure 1 and verify it does not sync to the parent control.
   - Return to Control Detail and change parent Primary Team from `MVP Team A1` → `MVP Team A2`.
   - Verify `INHERITED` Measure 1 updated to `MVP Team A2`, `OVERRIDDEN` Measure 2 remained `MVP Team B2`, and Supporting Teams stayed independent.
   - On Measure 2, click **Restore inheritance** → reverts to `INHERITED` (`MVP Team A2`).
7. **Inspect Audit Trail:**
   - View **Control Audit Trail** on `controls.php`, **Audit Trail** on `measures.php`, and **Recent MVP Audit Activity** on `detail.php`.
