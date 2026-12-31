# 02 — Existing Control Architecture Audit

**Mode:** Read-Only Verification against `mbriskdata` and `/Users/code_prj/mbrisk/code-mbrisk`.

---

## 1. Control Library Audit (`ce_control_library` & `ce_control_library_translations`)

| Attribute | Verified Schema / Content |
|---|---|
| Primary Key | `id` (`INT AUTO_INCREMENT`), unique business key `control_id` (`VARCHAR(64)`, e.g. `ISO27001-A.5.1`) |
| Core Metadata | `title` (`VARCHAR(255)`, Vietnamese), `description` (`TEXT`), `framework` (`ISO/IEC 27001:2022`), `domain`, `control_class`, `control_type` (`preventive/detective/corrective`), `csf_function`, `operational_capability`, `security_domain`, `category` |
| Risk/AI Context | `confidentiality_impact`, `integrity_impact`, `availability_impact`, `tags`, `threats`, `threat_ids`, `use_cases`, `implementation_guidance`, `ai_summary`, `ai_keywords`, `ai_context` |
| Lifecycle & Versioning | `status` (`enum('active','inactive')`, all 37 rows `active`), `is_custom` (`0`), `created_at`, `updated_at`. **No `version` column.** |
| Translations | `ce_control_library_translations` (`control_id`, `field_name` in `title`/`description`, `language = 'en'`, `content`). `148` rows (`74` title + `74` description; 37 match active controls, 37 orphaned). |

**What `ce_control_library` actually represents:** It represents **high-level enterprise Controls** (ISO/IEC 27001:2022 Annex A control objectives, e.g., `ISO27001-A.5.1 Chính sách an toàn thông tin`), **NOT** granular technical/operational Control Measures.

---

## 2. Parallel / Competing Control Tables

| Table / View | Rows | What It Represents | Relation to `ce_control_library` |
|---|---|---|---|
| `ce_control_library` | `37` | Verified ISO 27001:2022 enterprise Control Catalog | Canonical source |
| `control_catalog` | `50` | AI/optimizer catalog (`external_id`, `base_ce_l`, `base_ce_i`, `confidence`) | Separate ID scheme (`uk_control_catalog_external_id`); no FK to `ce_control_library` |
| `framework_controls` | `3,051` (`1,802` live) | SimpleRisk operational/implicit controls (`1,801` live have `is_implicit = 1`); stores `ce_design_percent`, `de_l`, `de_i` | No FK to `ce_control_library`; optional `control_catalog_id` |
| `control_definitions` (VIEW) | `1,802` | View over `framework_controls WHERE deleted = 0` | Read projection only |
| `risk_control_instances` (VIEW) | `1,328` | View over `risk_control_effectiveness WHERE control_id > 0` | Read projection only |

---

## 3. Existing Control Measures Audit

Answering §5.2 directly from schema and code:

1. **How are Measures created today?** Outside the isolated `projects/mvp/` module (`mvp_project_control_measures`, `0` rows), **there is NO enterprise Control Measure Catalog or Control–Measure mapping table**. Operational controls/measures are created either as free-text mitigation bullets (`mitigations.current_solution` / `security_requirements`) or directly as `framework_controls` rows (`is_implicit = 1` or manual) linked 1:1 to a risk via `risk_control_effectiveness`.
2. **Independent Measure ID?** Only in `mvp_project_control_measures` (project-scoped, `0` rows) or indirectly as `framework_controls.id`.
3. **Many-to-many with Controls?** **No** in core; `mvp_project_control_measures` is 1:N under a single `mvp_project_risk_controls` row.
4. **How linked to Risk?** `framework_controls.id` → `risk_control_effectiveness.control_id` (12 live rows across 7 risks; 1,316 orphan rows).
5. **DE/OCE stored on Measure?** DE (`ce_design_percent`, `de_l`, `de_i`) is stored on `framework_controls`; OCE (`effectiveness_likelihood`, `effectiveness_impact`, `ce_likelihood`, `ce_impact`, `ce_operating_percent`) is stored per `(risk_id, control_id, status)` in `risk_control_effectiveness`.
6. **Assessment history?** `ce_change_log` (`2,706` rows) and `ce_effectiveness_audit_log` (`624` rows) log field changes, **not** structured period-based assessments with approver sign-off.
7. **Team/Center owner?** `framework_controls.control_owner` is a single user ID (no Primary/Supporting Team inheritance model outside `mvp_project_control_teams`).
8. **Evidence?** `ce_control_evidence` exists (`0` rows) and `ce_change_log` has `evidence_url`/`evidence`; not enforced on assessments.
9. **Planned/Implemented/Validated status?** `risk_control_effectiveness` only has `status IN ('current','planned')` and `lifecycle_status IN ('draft','under_review','approved','finalized')` (all `1,328` rows currently `draft`).
10. **Measure reuse across Risks?** Across `risk_control_effectiveness`, only `13` `control_id`s appear on >1 risk (almost all historical/orphaned); among the `12` live rows, only `control_id = 8674` is shared across 2 live risks (`1555` planned, `2998` current).

---

## 4. Reusable Components vs. Gaps

- **Reusable:** `ce_control_library` + `ce_control_library_translations`, `risk_control_effectiveness` (as CE Pipeline input), `ce_scale.php` (0.1/0.3/0.5/0.7/0.9 buckets), `ce_change_log` / `ce_effectiveness_audit_log`, `team` / `centers` / `assets`, and the Option C inheritance pattern validated in `projects/mvp/`.
- **Gaps to Close:** (1) Standardized `Control Measure Catalog` & M:N `Control–Measure Mapping` with weights & criticality; (2) `Control Implementation` scoped to system/center/team/org; (3) Period-based immutable `Measure Assessment` & `Control Assessment` with Critical Measure Gate; (4) `Risk–Control Mapping` with Applicability & Coverage separating Implementation OCE from Risk-level OCE.
