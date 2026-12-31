# 01 — CURRENT STATE AUDIT (REPOSITORY, DOCUMENTATION, SOURCE CODE & DATABASE BASELINE)

**Ngày kiểm toán:** 2026-12-17  
**Phạm vi:** Read-only audit toàn diện đối với repository `/Users/code_prj/mbrisk`, ứng dụng `code-mbrisk/`, 11 tài liệu Business Approval, 14 tài liệu Technical Design, source code PHP, SQL migrations, CE Pipeline, Unified RBAC, Project MVP và Test Suites.  
**Lưu ý về môi trường kiểm chứng:** Phiên làm việc chạy trong sandbox chỉ đọc mã nguồn và tài liệu; máy host không cài đặt trực tiếp CLI `php`/`mysql` và socket Docker bị giới hạn bởi sandbox. Do đó:
- Mọi kết luận về **source code, migrations, tests, tài liệu** đã được **xác minh trực tiếp** từ file thực tế.
- Mọi **số liệu hàng (row counts) trong MariaDB `mbriskdata`** được tham chiếu từ snapshot live MariaDB 10.11.16 ngày `2026-12-17` trong `technical-design/01_DATABASE_AUDIT.md` và `13_SOURCE_TRACEABILITY.md`, và được gắn nhãn **`[NOT VERIFIED LIVE IN THIS SESSION]`** để đảm bảo trung thực tuyệt đối theo quy tắc kiểm toán.

---

## 1. Cấu trúc Repository & Hệ thống tài liệu hiện có

### 1.1 Vị trí thư mục thực tế
- **Workspace root:** `/Users/code_prj/mbrisk` (không chứa `.git` tại thư mục gốc; thư mục ứng dụng chính là `code-mbrisk/`).
- **Business Approval Dossier (11/11 files đã đọc đầy đủ):** `code-mbrisk/documentation/control-management/business-approval/`
  - `00_BUSINESS_DECISION_EXECUTIVE_SUMMARY.md`
  - `01_DECISION_REGISTER.md`
  - `02_BLK_01_RCE_ORPHAN_DATA.md`
  - `03_BLK_02_TARGET_CE_SEMANTICS.md`
  - `04_BLK_03_CRITICAL_GATE_COVERAGE_WEIGHTS.md` *(tên ngắn hơn so với tên tham chiếu trong prompt)*
  - `05_BLK_04_LEGACY_ORPHAN_DATA.md` *(tên ngắn hơn)*
  - `06_CROSS_CUTTING_BUSINESS_DECISIONS.md` *(tên ngắn hơn)*
  - `07_IMPLEMENTATION_ENTRY_CRITERIA.md`
  - `08_APPROVAL_WORKSHEET.md` *(tên ngắn hơn)*
  - `09_TRACEABILITY_MATRIX.md` *(tên ngắn hơn)*
  - `10_FINAL_REVIEW_REPORT.md` *(tên ngắn hơn)*
- **Technical Design Suite (14/14 files đã đọc đầy đủ):** `code-mbrisk/documentation/control-management/technical-design/`
  - `00_EXECUTIVE_SUMMARY.md` đến `13_SOURCE_TRACEABILITY.md`.
- **Trạng thái hồ sơ phê duyệt:** `READY FOR BUSINESS REVIEW` (**14/14 quyết định ở trạng thái `PENDING APPROVAL`, 0/14 `APPROVED`**). Gate A–E chưa được ký duyệt.

---

## 2. Đối chiếu Source Code thực tế theo từng phân hệ

### 2.1 Control Library (`ce_control_library`) — ĐÃ CÓ (NHƯNG THIẾU GOVERNANCE & MEASURES)
- **File nguồn:** `code-mbrisk/includes/ce_control_library_db.php` (dòng 291 tạo DDL), `code-mbrisk/includes/upgrade.php` (dòng 1679), `code-mbrisk/includes/migrations/ce_p5_risk_intelligence.sql` (dòng 4), `code-mbrisk/database/migrations/118_ce_control_library_metadata_refactor.sql` (chỉ là file stub 2 dòng trỏ về `ce_control_library_migrate_schema_if_needed()`).
- **Cấu trúc cột xác minh trong code:** `id`, `control_id` (unique), `title`, `description`, `framework`, `domain`, `control_class`, `control_type`, `csf_function`, `operational_capability`, `security_domain`, `category`, `confidentiality_impact`, `integrity_impact`, `availability_impact`, `tags`, `threat_ids`, `threats`, `use_cases`, `implementation_guidance`, `ai_summary`, `ai_context`, `ai_keywords`, `status ENUM('active','inactive')`, `is_custom`, timestamps.
- **Nhận xét:**
  - Là danh mục metadata-first, **không chứa cột chấm điểm CE**.
  - **Chưa có** các cột quản trị phiên bản và phê duyệt: `control_objective`, `version`, `effective_from`, `approval_status` (`Draft → Review → Approved → Deprecated`), `approved_by`, `approved_at`.
  - **Chưa có** bất kỳ bảng `cm_*` nào trong code hay SQL migrations (`cm_measure_catalog`, `cm_control_measure_map`, v.v. mới chỉ tồn tại trên tài liệu thiết kế).

### 2.2 Project Control Management MVP (`code-mbrisk/projects/mvp/`) — ĐÃ TRIỂN KHAI CÔ LẬP (MIGRATION 142)
- **Migration cao nhất trong repo:** `code-mbrisk/database/migrations/142_mvp_project_controls.sql` (đã đọc nguyên văn 93 dòng).
- **5 bảng `mvp_*` đã tồn tại trong migration 142 (hoàn toàn cô lập, không FK tới bảng lõi):**
  1. `mvp_project_risk_controls` (`control_source ENUM('LIBRARY','PROJECT_LOCAL')`, `library_control_id`, `control_code`, `control_name`, `control_description`, `framework`, `snapshot_json`, `status`, audit cols; `UNIQUE (project_id, risk_id, control_code)`).
  2. `mvp_project_control_teams` (`assignment_type ENUM('PRIMARY','SUPPORTING')`; `UNIQUE (project_risk_control_id, team_id)`).
  3. `mvp_project_control_measures` (`measure_name`, `measure_description`, `primary_team_mode ENUM('INHERITED','OVERRIDDEN') DEFAULT 'INHERITED'`, `status`, `sort_order`).
  4. `mvp_project_measure_teams` (`assignment_type ENUM('PRIMARY','SUPPORTING')`; `UNIQUE (project_control_measure_id, team_id)`).
  5. `mvp_project_control_audit` (`project_id`, `risk_id`, `object_type`, `object_id`, `action`, `actor_user_id`, `before_state`, `after_state`, `created_at`).
- **Source code thực tế (19 files trong `code-mbrisk/projects/mvp/`):**
  - Pages: `index.php`, `detail.php`, `risks.php`, `controls.php`, `measures.php`.
  - APIs: `api/controls.php`, `api/measures.php`, `api/teams.php`.
  - Services (`namespace Mvp`): `MvpProjectAccessService.php`, `MvpProjectRiskService.php`, `MvpProjectControlService.php`, `MvpProjectMeasureService.php`, `MvpProjectControlAuditService.php`.
  - Guards: `includes/bootstrap.php`, `includes/authorization.php`, `includes/helpers.php`.
- **Chức năng đã chứng minh hoạt động trong code MVP:**
  - Phân cấp `Project → Project Risks → Primary Controls → Measures`.
  - Phương án C Project Control: hỗ trợ song song `LIBRARY` (snapshot từ `ce_control_library WHERE status='active'`, khóa sửa) và `PROJECT_LOCAL` (cho phép sửa cục bộ, không đụng `ce_control_library`).
  - Phương án C Team Inheritance: `MvpProjectControlService::setPrimaryTeam()` chỉ cập nhật các Measure `INHERITED`, giữ nguyên `OVERRIDDEN` và Supporting Teams; `MvpProjectMeasureService::overridePrimary()` và `restoreInheritance()`.
  - Bảo mật: tái sử dụng Unified RBAC (`rbac_can($uid, 'project.view')` / `project.update` + `project_in_user_scope()`), CSRF fail-closed (`validate_csrf_token()` / `Mvp\requireApiCsrf()`), ghi audit độc lập vào `mvp_project_control_audit` (không đụng `audit_log`).
- **Hạn chế của MVP so với Enterprise Control Management:** Chưa có Measure Catalog tái sử dụng, chưa có Evidence/Validation, chưa có OCE Assessment, chưa có Critical Measure Gate, chưa có Maker–Checker, chưa tích hợp CE Pipeline, và chưa có quy trình đề xuất nâng cấp `PROJECT_LOCAL` lên Enterprise Catalog.
- **Lưu ý quan trọng:** Không tồn tại bảng `project_controls` nào trong repo — bảng thực tế là `mvp_project_risk_controls`.

### 2.3 CE Pipeline (`code-mbrisk/includes/ce_*.php`) — ĐANG VẬN HÀNH ỔN ĐỊNH (KHÔNG ĐƯỢC PHÁ VỠ)
- **SSOT Pipeline:** `code-mbrisk/includes/ce_pipeline.php`
  - Hằng số khóa chế độ: `CE_PIPELINE_VERSION = 'phase4_unified'`, `CE_PIPELINE_MODE = 'phase4_unified'`.
  - Hàm chính: `compute_ce_pipeline()`, `compute_ce_pipeline_stages()`, `compute_ce_pipeline_axis()`, `ce_pipeline_aggregate_axis()`, `ce_merge_controls_for_target_future_state()`, `ce_pipeline_target_row_apply_non_degradation()`.
  - `meta.uses_de` luôn là `false`.
- **Aggregation Safeguards:** `code-mbrisk/includes/ce_aggregation_safeguards.php`
  - `CE_TOTAL_CAP_DEFAULT = 0.95`
  - `CE_CORRELATION_FACTOR_DEFAULT = 0.7` (`ρ`)
  - `CE_DAMPENING_ALPHA_DEFAULT = 0.5` (`α`)
  - `CE_BUCKET_JUMP_THRESHOLD_DEFAULT = 0.15`
  - Hàm `ce_pipeline_aggregate_axis()` (dòng 412–446) thực tế gọi `ce_sanitize_ce_i()` → `ce_aggregate_product_safeguarded()` (áp dụng `ρ`, `α`, `CE_TOTAL_CAP`) → `ce_pipeline_finalize()`.
- **DE Semantic Lock:** `code-mbrisk/includes/ce_compute_ce.php` (dòng 39–47 `unset($DE)`) và `code-mbrisk/includes/ce_risk_mode.php` (`ce_risk_calculate_effectiveness_fraction()` bỏ qua `$de`).
- **Risk Controls Engine:** `code-mbrisk/includes/ce_risk_controls_engine.php` (`get_risk_controls()` đọc `ce_risk_controls` LEFT JOIN `ce_control_library` và fallback sang `ce_hybrid_resolve_controls_for_scoring()`).
- **Điểm có nguy cơ gây Regression cao nếu sửa sai:**
  1. DB triggers trên `risk_control_effectiveness` và `risk_scoring` (`rce_treatment_guard_planned_insert`, `rce_treatment_guard_planned_update`, `risk_scoring_treatment_guard_update`).
  2. Logic Target `current ∪ planned` + non-degradation trong `ce_merge_controls_for_target_future_state()`.
  3. Sự chênh lệch được phát hiện trong test cũ: `tests/ce_pipeline_phase4_test.php` assert giá trị thô `0.75` cho `[0.5, 0.5]` (không safeguard), trong khi `ce_pipeline_aggregate_axis()` hiện chạy `ce_aggregate_product_safeguarded()` với mặc định `ρ = 0.7, α = 0.5`.

### 2.4 Unified RBAC, Scopes & SoD (`code-mbrisk/includes/rbac_*.php`) — ĐÃ VẬN HÀNH (CHƯA CÓ `cm.*`)
- **`code-mbrisk/includes/rbac_unified.php`:** `RBAC_UNIFIED_ENABLED = true`, `RBAC_UNIFIED_STRICT = true` (vô hiệu hóa hoàn toàn fallback sang `permission_to_user` và `user.admin`). Nguồn sự thật: `role_scopes → roles → role_permissions → permissions`. API chuẩn: `rbac_can(int $user_id, string $permission): bool`.
- **`code-mbrisk/includes/rbac_scope.php`:** `get_user_scope($user_id)` ưu tiên `GLOBAL > CENTER > TEAM`; `validate_scope_data()` kiểm tra ràng buộc `center_id`/`team_id`.
- **`code-mbrisk/includes/rbac_sod.php`:** Hỗ trợ 4 chế độ `OFF`, `SOFT` (mặc định), `HARD`, `GRADUAL` với 11 cặp xung đột mặc định (`AUDITOR|RISK_OWNER`, `RISK_MANAGER|RISK_OWNER`, v.v.).
- **Kiểm tra quyền `cm.*`:** **0 quyền `cm.*`** tồn tại trong toàn bộ source code PHP và tất cả file SQL migrations (`code-mbrisk/database/migrations/` và `migrations/unified_rbac/`).

### 2.5 Test Suites hiện có (`code-mbrisk/tests/`)
- **MVP:** `tests/mvp_project_controls_test.php` (bao phủ 5 bảng `mvp_*`, scope isolation, dangling `project_risks`, Library vs Project-local, Option C Team Inheritance, RBAC, IDOR/SQLi, `mvp_project_control_audit`).
- **Project:** 4 file (`project_security_phase1_test.php`, `project_risk_integration_test.php`, `project_management_page_test.php`, `project_management_ui_integration_test.php`).
- **Control Library:** 3 file (`control_library_test.php`, `ce_control_library_i18n_test.php`, `ce_control_library_recommendation_test.php`).
- **RBAC:** 7 file (`phase5_rbac_scope_test.php`, `phase6_rbac_audit_test.php`, `rbac_permission_baseline_test.php`, `rbac_permission_catalog_test.php`, `rbac_production_readiness_test.php`, `rbac_role_permission_user_test.php`, `rbac_vrm_permission_test.php`).
- **CE Pipeline:** 80+ file `tests/ce_*.php`.
- **Control Management (`cm_*`):** **0 file test** tồn tại.

---

## 3. Baseline Dữ liệu Database (`mbriskdata`) `[NOT VERIFIED LIVE IN THIS SESSION]`

*Nguồn tham chiếu: `technical-design/01_DATABASE_AUDIT.md` & `business-approval/10_FINAL_REVIEW_REPORT.md` (snapshot MariaDB 10.11.16 ngày 2026-12-17). Cần chạy lại truy vấn read-only xác minh tại thời điểm trước Migration 0.*

| Nhóm dữ liệu / Bảng | Số liệu Baseline | Trạng thái / Ghi chú trọng yếu |
| :--- | :---: | :--- |
| Tổng đối tượng DB | `329` bảng, `7` views, `8` triggers, `0` routines, `90` FKs | Migration cao nhất: `142_mvp_project_controls.sql` |
| `risks` / `risk_scoring` | `598` / `598` | Bất biến 1:1 lành mạnh |
| `ce_control_library` | `37` | 37 ISO/IEC 27001:2022 controls active; chưa có `version`/`approved_by` |
| `ce_control_library_translations` | `148` (`74` khớp / `74` orphan = `37` cặp `en`) | Không có FK; `BLK-04B` `PENDING APPROVAL` |
| `framework_controls` | `3,051` (`1,802` live, `1,249` deleted) | **`1,801 / 1,802` live có `is_implicit = 1`**; `CC-01` `PENDING APPROVAL` |
| `risk_control_effectiveness` (`rce`) | `1,328` (`923` current, `405` planned) | **`1,316` orphan `risk_id` (99.1%)**, **`1,304` orphan `control_id` (98.2%)**, chỉ **`12` dòng live** trên `7` Risks (`1046, 1059, 1061, 1062, 1064, 1555, 2998`), 100% `draft` (`BLK-01`, `CC-02`) |
| `risk_controls` | `200` | **`200 / 200` (100%) orphan** (`BLK-04A`) |
| `project_risks` | `2` | **`2 / 2` dangling** thuộc Project `937` (`id=28 → risk 2739`, `id=44 → risk 2997`, đã xóa `2026-12-02`) (`BLK-04C`) |
| `centers` / `team` / `assets` / `projects` | `16` / `57` / `5` / `1` | `assets` và `projects` master data còn rất mỏng (`CC-04`) |
| `roles` / `permissions` / `role_scopes` / `role_permissions` | `12` / `137` / `396` / `411` | Unified RBAC active; `permission_to_user` (`2,058`) không dùng |
| Audit & History (`audit_log`, `target_risk_audit_log`, `ce_change_log`, `ce_effectiveness_audit_log`) | `315,800` / `92,780` / `2,706` / `624` | Bắt buộc bảo toàn nguyên trạng |
| `cm_*` tables | `0` bảng | Chưa tạo bất kỳ bảng `cm_*` nào |

---

## 4. Các mâu thuẫn & khoảng trống phát hiện giữa Source Code, Technical Design và Business Approval

Theo Quy tắc xử lý mâu thuẫn (Section 31), các điểm lệch sau được ghi nhận nguyên trạng để trình xử lý (không tự ý sửa đổi hồ sơ gốc):

| Mã | Mâu thuẫn / Lệch thiết kế | Bằng chứng từng phía | Ảnh hưởng & Rủi ro | Phương án xử lý đề xuất | Thẩm quyền & Cập nhật BA |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **DISC-01** | **Thiếu mô hình Project-local Control trong Target Architecture (`04`)** | Master Prompt (Section 8) & `projects/mvp/` (`142_mvp_project_controls.sql`: `control_source ENUM('LIBRARY','PROJECT_LOCAL')`) yêu cầu **Phương án C** kết hợp Shared Catalog + Project-local Control; nhưng `technical-design/04_TARGET_ARCHITECTURE.md` & `05_DATABASE_DESIGN.md` chỉ có `cm_control_implementations.library_control_id NOT NULL` (FK cứng tới `ce_control_library`). | Không thể đưa Project-local Control vào kiến trúc `cm_*` thống nhất hoặc không có luồng promotion từ `mvp_project_risk_controls` lên Enterprise Catalog. | Giữ `projects/mvp/` cô lập ở Phase MVP; bổ sung cầu nối/mở rộng có kiểm soát (`control_origin`, `promotion_requests`) ở giai đoạn tích hợp Enterprise sau khi được duyệt. | Principal Architect + Product/Risk Owner; **Cần bổ sung vào Gate C**. |
| **DISC-02** | **Thiếu DDL & ERD cho `cm_audit_log` và `cm_implementation_teams`** | `technical-design/05_DATABASE_DESIGN.md` & `07_ERD.md` chỉ liệt kê 8 bảng `cm_*`; nhưng `11_RBAC_AUDIT_AND_DESIGN.md:36` & `CC-05` yêu cầu bảng bất biến `cm_audit_log` (có trigger chặn `UPDATE`/`DELETE`), và `05:59` khuyến nghị bảng con `cm_implementation_teams` thay cho JSON. | Thiếu đặc tả DDL chính thức sẽ gây sai lệch giữa Migration, ERD và Security/Audit Gate D. | Chuẩn hóa DDL đầy đủ cho `cm_audit_log` và `cm_implementation_teams` trong `04_DATABASE_DESIGN.md` & `05_TARGET_ERD.md` (tổng 10 bảng `cm_*`). | Database Architect + Security Reviewer; **Không đổi nội dung CC-05**. |
| **DISC-03** | **Thiếu cột `version` (Optimistic Locking) trên 5/8 bảng `cm_*`** | `05_DATABASE_DESIGN.md §3` & Gate D yêu cầu optimistic locking chống TOCTOU, nhưng DDL trong `05` bỏ sót cột `version` trên `cm_implementation_measures`, `cm_measure_assessments`, `cm_control_assessments`, `cm_risk_control_mappings`, `cm_risk_control_assessments`. | Có thể xảy ra race condition khi nhiều người cập nhật đồng thời bản nháp hoặc Mapping/Coverage (không chỉ ở bước `submitted → approved`). | Bổ sung `row_version INT UNSIGNED NOT NULL DEFAULT 1` trên toàn bộ bảng mutable và kết hợp `WHERE id = :id AND row_version = :v AND workflow_status = ...`. | Database Architect; **Bắt buộc trước Gate C/D**. |
| **DISC-04** | **Thiết kế 1 cặp cột `gate_cap_l/i` xung đột với Multi-State Gate Caps** | `05_DATABASE_DESIGN.md:45-46` chỉ có 1 cặp `gate_cap_l`/`gate_cap_i` trên `cm_control_measure_map`, trong khi `08_OCE_FORMULA_SPECIFICATION.md:18-22` & `BLK-03A` phân biệt cap theo từng trạng thái (`NOT_IMPLEMENTED`/`FAILED` vs `NOT_ASSESSED` vs `APPROVED_EXCEPTION`). | Không thể lưu đồng thời cap `0.10` và `0.30` (hoặc cấu hình theo state) nếu chỉ có 1 cột scalar trên map. | Tách bảng cấu hình chính sách `cm_gate_policy_rules` (config-driven theo `assessment_state`, `criticality`, `effective_from`) kết hợp optional override trên `cm_control_measure_map`. | Principal Architect + Risk Committee; **Phụ thuộc `BLK-03A/B`**. |
| **DISC-05** | **Mâu thuẫn liên kết Evidence giữa `07_ERD.md` và `05_DATABASE_DESIGN.md`** | `07_ERD.md:104` vẽ quan hệ `cm_measure_assessments \|\|--o{ ce_control_evidence`, nhưng `05:92` dùng `evidence_file_ids_json` và `ce_control_evidence` hiện chỉ có `(id, risk_id, control_id)` không có FK tới `cm_measure_assessments`. | Đứt gãy khả năng truy vết bằng chứng, kiểm soát quyền tải file (`cm.evidence.view`) và validation độc lập. | Thiết kế bảng chuẩn hóa `cm_evidence_attachments` (hoặc `cm_assessment_evidence_links` tham chiếu file storage + checksum + validation status) thay cho JSON rời rạc. | Database Architect + Security Reviewer; **Cập nhật Gate C**. |
| **DISC-06** | **Sai lệch số lượng Roles trong `11_RBAC_AUDIT_AND_DESIGN.md`** | `11_RBAC_AUDIT_AND_DESIGN.md:5` ghi `12 active roles` nhưng chỉ liệt kê 11 role slugs (thiếu role thứ 12 trong `mbriskdata.roles` — đã được `10_FINAL_REVIEW_REPORT.md §2.3` ghi nhận). | Nguy cơ bỏ sót phân quyền cho role thứ 12 khi map 10 quyền `cm.*`. | Truy vấn đối chiếu đầy đủ 12 role slugs từ `mbriskdata.roles` trước Migration 1 và cập nhật ma trận `CC-05` trước Gate D. | Security Reviewer + RBAC Owner; **Cần xác nhận ở Gate D**. |
| **DISC-07** | **Lệch kỳ vọng giữa `ce_pipeline_phase4_test.php` và `ce_pipeline.php`** | `tests/ce_pipeline_phase4_test.php` assert giá trị thô `0.75` cho `[0.5, 0.5]`, trong khi `includes/ce_pipeline.php:412-446` gọi `ce_aggregate_product_safeguarded()` (`ρ=0.7, α=0.5`). | Có thể gây false-fail khi chạy full regression suite ở Gate D nếu không phân biệt test legacy vs safeguarded mode. | Ghi nhận vào bộ regression baseline (`10_TEST_STRATEGY_AND_ACCEPTANCE.md`); không tự ý sửa test cũ trước Gate E. | QA Lead + CE Pipeline Owner. |
| **DISC-08** | **Báo cáo/Export sử dụng `rce` & `risk_controls` chưa quét hết** | `02_BLK_01` & `05_BLK_04` ghi rõ `[NOT VERIFIED]` liệu có báo cáo/export/AI optimizer nào truy vấn `rce` không `INNER JOIN risks` hoặc đọc `risk_controls` hay không. | Nếu tự ý tách/xóa dữ liệu orphan trước khi quét có thể làm gãy báo cáo cũ. | Giữ nguyên Option A (Preserve nguyên trạng) qua Migration 0–5; chạy static code scan toàn repo trước Migration 6. | Data Owner + Tech Lead; **Xác nhận ở Gate B**. |
