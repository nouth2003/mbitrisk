# 13 — Source Traceability Matrix

Every confirmed finding in this Technical Design is traced to its verified code path or live `mbriskdata` query.

| Finding / Fact | Source File / Table | Function / Column / Query | Line Range | Related Doc |
|---|---|---|---|---|
| `mbriskdata` has 329 base tables, 7 views, 8 triggers, 0 routines, 90 FKs | `information_schema.TABLES/VIEWS/TRIGGERS/ROUTINES/TABLE_CONSTRAINTS` | Read-only `COUNT(*)` | Live DB `2026-12-17` | `01_DATABASE_AUDIT.md` |
| `control_definitions` and `risk_control_instances` are VIEWs | `information_schema.VIEWS` | `WHERE TABLE_SCHEMA='mbriskdata'` | Live DB `2026-12-17` | `01`, `02`, `06` |
| `risk_control_effectiveness`: 1,328 total, 1,316 orphan risk, 1,304 orphan `fc`, 12 live rows | `risk_control_effectiveness`, `risks`, `framework_controls` | `LEFT JOIN ... WHERE id IS NULL` | Live DB `2026-12-17` | `01`, `02`, `09` |
| `framework_controls`: 3,051 total, 1,802 live (`1,801` have `is_implicit=1`) | `framework_controls` | `GROUP BY deleted, is_implicit` | Live DB `2026-12-17` | `01`, `02`, `06` |
| `ce_control_library`: 37 active ISO 27001:2022 controls; translations: 148 rows (`en`) | `ce_control_library`, `ce_control_library_translations` | `SELECT COUNT(*)`, `GROUP BY language, field_name` | Live DB `2026-12-17` | `01`, `02`, `05` |
| `CE_PIPELINE_MODE = 'phase4_unified'` immutable lock | `includes/ce_pipeline.php` | `CE_PIPELINE_MODE`, `ce_pipeline_assert_mode_locked()` | `L17-L20`, `L780-L794` | `03_CE_PIPELINE_AUDIT.md` |
| DE is ignored in CE calculation (`uses_de = false`) | `includes/ce_compute_ce.php`, `includes/ce_pipeline.php` | `ce_compute_control_effectiveness()`, `ce_pipeline_row_oce()` | `L39-L47`, `L101`, `L489-L520` | `03`, `08` |
| Bucket levels `0.1/0.3/0.5/0.7/0.9` | `includes/ce_scale.php`, `settings.ce_scale_json` | `CE_I_AGGREGATION_LEVELS` | `L48-L54`, DB `settings` | `03`, `08` |
| Safeguards: `CE_TOTAL_CAP=0.95`, `ρ=0.7`, `α=0.5`, `weight=1/(1+α(i-1))` | `includes/ce_aggregation_safeguards.php` | `ce_aggregate_product_safeguarded()`, `ce_aggregation_dampening_weight()` | `L23-L29`, `L182-L207`, `L233-L365` | `03`, `08` |
| Target CE merges `current ∪ planned` with non-degradation when planned non-empty | `includes/ce_pipeline.php` | `ce_merge_controls_for_target_future_state()`, `compute_ce_pipeline_stages()` | `L178-L271`, `L291-L361` | `03`, `08`, `12` |
| Target mirrors Current when planned is empty | `includes/ce_pipeline.php`, `includes/ce_risk_scoring.php` | `compute_ce_pipeline_stages()`, `ce_scores_mirror_target_when_planned_empty()` | `L303-L312`, `L167`, `L1756` | `03`, `08` |
| Treatment strategy DB guards (`accept`/`transfer`/`avoid`) | MariaDB Triggers, `includes/ce_risk_scoring.php` | `rce_treatment_guard_planned_insert/update`, `risk_scoring_treatment_guard_update` | `L1516-L1546`, DB triggers | `01`, `03`, `05` |
| Unified RBAC roles (12) & permissions (137) via `role_scopes` | `roles`, `permissions`, `role_permissions`, `role_scopes`, `includes/rbac_unified.php` | `SELECT * FROM roles/permissions` | Live DB `2026-12-17` | `11_RBAC_AUDIT_AND_DESIGN.md` |
| Option C Team inheritance pattern | `projects/mvp/services/MvpProjectControlService.php`, `MvpProjectMeasureService.php` | `setPrimaryTeam()`, `overridePrimary()`, `restoreInheritance()` | Verified MVP code | `04`, `05`, `08` |
