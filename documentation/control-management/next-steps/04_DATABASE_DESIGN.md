# 04 — DATABASE DESIGN (RECONCILED ADDITIVE SCHEMA)

**Ngày lập:** 2026-12-17  
**Cơ sở đối chiếu:** `technical-design/05_DATABASE_DESIGN.md`, `technical-design/01_DATABASE_AUDIT.md`, `technical-design/11_RBAC_AUDIT_AND_DESIGN.md`, `database/migrations/142_mvp_project_controls.sql`, `includes/ce_control_library_db.php`.  
**Ranh giới an toàn:** Tài liệu này chỉ là **đặc tả thiết kế đề xuất** — **KHÔNG** tạo file SQL migration và **KHÔNG** thực thi bất kỳ lệnh DDL/DML nào khi chưa có phê duyệt Gate A–E.

---

## 1. Phân loại toàn bộ bảng theo chiến lược bảo toàn (Additive-Only)

| Nhóm bảng | Tên bảng cụ thể | Chiến lược | Lý do & Điều kiện |
| :--- | :--- | :--- | :--- |
| **Tái sử dụng + Mở rộng có kiểm soát (`EXTEND`)** | `ce_control_library` | Thêm cột additive (`NULL` hoặc có `DEFAULT`) | Giữ nguyên 37 ID/bản ghi hiện có; bổ sung quản trị phiên bản & phê duyệt (`CC-03`). |
| | `risk_control_effectiveness` | Thêm 2 cột traceability nullable (`cm_risk_control_assessment_id`, `sync_hash`) | Không sửa/xóa `1,316` orphan hay `12` live draft; không thêm FK gây gãy orphan (`BLK-01`). |
| **Tái sử dụng nguyên trạng (`REUSE READ-ONLY / BRIDGE`)** | `framework_controls` | **KHÔNG ĐỔI SCHEMA** | Cầu nối 1:1 `cm_control_implementations.framework_control_id → framework_controls.id` (`CC-01`). |
| | `risks`, `risk_scoring`, `centers`, `team`, `assets`, `projects`, `user`, `document_exceptions`, `roles`, `role_scopes`, `permissions`, `role_permissions` | **KHÔNG ĐỔI SCHEMA** | Chỉ đọc hoặc thêm dữ liệu permission `cm.*` sau Gate E (`CC-05`). |
| | `ce_change_log`, `ce_effectiveness_audit_log`, `risk_scoring_history`, `target_risk_scoring_history`, `audit_log` | **KHÔNG ĐỔI SCHEMA / KHÔNG XÓA** | Bảo toàn lịch sử bất biến. |
| **Cô lập / Bảo toàn Legacy (`PRESERVE / DO NOT TOUCH`)** | `risk_controls` (200 orphan), `ce_control_library_translations` (37 cặp orphan), `project_risks` (2 dangling), `ce_risk_controls` | **KHÔNG XÓA / KHÔNG THÊM FK GÂY LỖI** | Giữ nguyên trạng qua Migration 0–5 theo `BLK-01`, `BLK-04A/B/C`. |
| | `mvp_project_risk_controls`, `mvp_project_control_teams`, `mvp_project_control_measures`, `mvp_project_measure_teams`, `mvp_project_control_audit` | **GIỮ CÔ LẬP** | Phạm vi Project MVP (Migration 142) vận hành độc lập cho tới khi có thiết kế hợp nhất Phase 2. |
| **Bảng `cm_*` lõi từ Technical Design (`05`) — Đã rà soát & bổ sung** | `cm_measure_catalog`, `cm_control_measure_map`, `cm_control_implementations`, `cm_implementation_measures`, `cm_measure_assessments`, `cm_control_assessments`, `cm_risk_control_mappings`, `cm_risk_control_assessments` | **TẠO MỚI (8 bảng lõi)** | Bổ sung `row_version` (optimistic locking — `DISC-03`) và các trường nghiệp vụ còn thiếu (Expected Outcome, Evidence Requirement, Planned/Actual Date, Findings). |
| **Bảng `cm_*` bổ sung để khắc phục mâu thuẫn (`DISC-02/04/05`)** | `cm_implementation_teams`, `cm_gate_policy_rules`, `cm_evidence_attachments`, `cm_audit_log` | **TẠO MỚI (4 bảng chuẩn hóa)** | Khắc phục thiếu DDL của `cm_audit_log` (`CC-05`), `cm_implementation_teams` (`05:59`), multi-state gate caps (`08` vs `05`), và Evidence FK (`07` vs `05`). |

---

## 2. Mở rộng có kiểm soát trên bảng hiện hữu (Additive Columns Only)

### 2.1 `ce_control_library` (Migration 1 — sau `CC-03` & Gate E)
- `control_objective TEXT NULL` — Mục tiêu kiểm soát tổng thể.
- `owner_user_id INT UNSIGNED NULL` — Chủ sở hữu Control Catalog.
- `version INT UNSIGNED NOT NULL DEFAULT 1` — Phiên bản Catalog.
- `effective_from DATE NULL` — Ngày có hiệu lực của phiên bản.
- `approval_status ENUM('draft','review','approved','deprecated') NOT NULL DEFAULT 'approved'` — Mặc định `'approved'` cho 37 bản ghi ISO 27001:2022 đang hoạt động để không gây regression; bản ghi mới tạo mặc định `'draft'`.
- `created_by INT UNSIGNED NULL`, `approved_by INT UNSIGNED NULL`, `approved_at DATETIME NULL`.
- `row_version INT UNSIGNED NOT NULL DEFAULT 1` — Optimistic locking.
- **Không xóa cột**, **không đổi `id` / `control_id`**, **không thêm FK** lên `ce_control_library_translations` cho tới khi `BLK-04B` được quyết định.

### 2.2 `risk_control_effectiveness` (Migration 4 — sau `BLK-01` & Gate E)
- `cm_risk_control_assessment_id INT UNSIGNED NULL` + `KEY idx_rce_cm_rca (cm_risk_control_assessment_id)` — Truy vết nguồn từ Control Management (nullable để không ảnh hưởng 1.316 orphan và 12 live draft).
- `sync_hash CHAR(64) NULL` — SHA-256 của payload đồng bộ để đảm bảo idempotency khi retry.

---

## 3. Đặc tả chi tiết 12 bảng `cm_*` (InnoDB, `utf8mb4_unicode_ci`)

### 3.1 `cm_measure_catalog` (Danh mục Measure chuẩn)
| Cột | Kiểu dữ liệu | Ràng buộc / Ý nghĩa |
| :--- | :--- | :--- |
| `id` | `INT UNSIGNED AUTO_INCREMENT` | PK |
| `measure_code` | `VARCHAR(64) NOT NULL` | `UNIQUE KEY uq_cm_mc_code (measure_code)` |
| `measure_name` | `VARCHAR(255) NOT NULL` | Tên Measure |
| `description` | `TEXT NULL` | Mô tả chi tiết |
| `measure_type` | `ENUM('preventive','detective','corrective','directive')` | Mặc định `'preventive'` |
| `implementation_requirement` | `TEXT NULL` | Yêu cầu triển khai thực tế |
| `expected_outcome` | `TEXT NULL` | Kết quả đầu ra kỳ vọng |
| `evidence_requirement` | `TEXT NULL` | Yêu cầu bằng chứng tối thiểu |
| `assessment_criteria` | `TEXT NULL` | Tiêu chí đánh giá hiệu quả |
| `default_criticality` | `ENUM('normal','high','critical')` | Mặc định `'normal'` |
| `applicable_scope_json` | `JSON NULL` | Phạm vi áp dụng khuyến nghị (`ORGANIZATION`..`APPLICATION`) |
| `assessment_template_json` | `JSON NULL` | Mẫu câu hỏi/checklist đánh giá |
| `version` | `INT UNSIGNED NOT NULL DEFAULT 1` | Quản lý phiên bản |
| `effective_from` | `DATE NULL` | Ngày hiệu lực |
| `lifecycle_status` | `ENUM('draft','review','approved','deprecated')` | Mặc định `'draft'` |
| `created_by`, `approved_by` | `INT UNSIGNED NULL` | Bắt buộc SoD: `approved_by <> created_by` |
| `created_at`, `updated_at`, `approved_at` | `DATETIME` | Timestamps |
| `row_version` | `INT UNSIGNED NOT NULL DEFAULT 1` | Optimistic locking |

### 3.2 `cm_control_measure_map` (Ánh xạ M:N Control ↔ Measure có trọng số & phiên bản)
| Cột | Kiểu dữ liệu | Ràng buộc / Ý nghĩa |
| :--- | :--- | :--- |
| `id` | `INT UNSIGNED AUTO_INCREMENT` | PK |
| `library_control_id` | `INT NOT NULL` | FK → `ce_control_library(id)` (restrict delete) |
| `measure_id` | `INT UNSIGNED NOT NULL` | FK → `cm_measure_catalog(id)` (restrict delete) |
| `is_mandatory` | `TINYINT(1) NOT NULL DEFAULT 0` | Bắt buộc triển khai hay không |
| `criticality` | `ENUM('normal','high','critical') NOT NULL DEFAULT 'normal'` | Mức trọng yếu trong ngữ cảnh Control này |
| `weight_l` | `DECIMAL(6,4) NOT NULL DEFAULT 1.0000` | Trọng số chiều Likelihood (`>= 0`, `BLK-03D`) |
| `weight_i` | `DECIMAL(6,4) NOT NULL DEFAULT 1.0000` | Trọng số chiều Impact (`>= 0`, `BLK-03D`) |
| `gate_cap_override_l` | `DECIMAL(5,4) NULL` | Override Gate Cap chiều L (nullable — mặc định lấy từ `cm_gate_policy_rules`) |
| `gate_cap_override_i` | `DECIMAL(5,4) NULL` | Override Gate Cap chiều I |
| `version` | `INT UNSIGNED NOT NULL DEFAULT 1` | Phiên bản cấu trúc mapping |
| `effective_from` | `DATE NOT NULL` | Ngày bắt đầu hiệu lực |
| `effective_to` | `DATE NULL` | Ngày kết thúc hiệu lực |
| `created_by`, `approved_by` | `INT UNSIGNED NULL` | Maker–Checker (`BLK-03D`) |
| `row_version` | `INT UNSIGNED NOT NULL DEFAULT 1` | Optimistic locking |
| **Indexes / Keys** | `UNIQUE uq_cm_cmm (library_control_id, measure_id, version)`, `KEY idx_cm_cmm_measure (measure_id)`, `KEY idx_cm_cmm_eff (library_control_id, effective_from, effective_to)` | Không cho phép trùng Measure trong cùng version của Control |

### 3.3 `cm_gate_policy_rules` *(Bổ sung khắc phục `DISC-04` — Config-driven Multi-State Gate Caps)*
| Cột | Kiểu dữ liệu | Ràng buộc / Ý nghĩa |
| :--- | :--- | :--- |
| `id` | `INT UNSIGNED AUTO_INCREMENT` | PK |
| `policy_version` | `VARCHAR(32) NOT NULL` | Ví dụ `'gate_policy_v1'` |
| `criticality` | `ENUM('normal','high','critical') NOT NULL` | Áp dụng cho mức độ trọng yếu nào |
| `assessment_state` | `ENUM('NOT_IMPLEMENTED','FAILED','NOT_ASSESSED','APPROVED_EXCEPTION') NOT NULL` | Phân biệt cap theo từng trạng thái (`08_OCE_FORMULA_SPECIFICATION.md`) |
| `cap_l` | `DECIMAL(5,4) NULL` | Trần OCE chiều L (`NULL` = không giới hạn; giá trị khởi tạo chờ `BLK-03A/B`) |
| `cap_i` | `DECIMAL(5,4) NULL` | Trần OCE chiều I |
| `effective_from` | `DATE NOT NULL` | Ngày hiệu lực |
| `effective_to` | `DATE NULL` | Ngày hết hiệu lực |
| `approved_by`, `approved_at` | `INT UNSIGNED NULL`, `DATETIME NULL` | Phê duyệt chính sách |
| **Keys** | `UNIQUE uq_cm_gpr (policy_version, criticality, assessment_state)` | Không hardcode ngưỡng trong PHP |

### 3.4 `cm_control_implementations` (Triển khai Control theo phạm vi)
| Cột | Kiểu dữ liệu | Ràng buộc / Ý nghĩa |
| :--- | :--- | :--- |
| `id` | `INT UNSIGNED AUTO_INCREMENT` | PK |
| `library_control_id` | `INT NOT NULL` | FK → `ce_control_library(id)` |
| `library_version` | `INT UNSIGNED NOT NULL DEFAULT 1` | Phiên bản Catalog nguồn lúc khởi tạo |
| `scope_type` | `ENUM('ORGANIZATION','CENTER','TEAM','SYSTEM','APPLICATION') NOT NULL` | Theo `CC-04` |
| `scope_id` | `INT UNSIGNED NOT NULL` | `0`=ORG, `centers.id`, `team.value`, `assets.id`, `projects.value` (validate tại service layer) |
| `primary_team_id` | `INT UNSIGNED NOT NULL` | Validate vs `team.value`; đồng bộ với `cm_implementation_teams` |
| `framework_control_id` | `INT NULL` | Cầu nối 1:1 tới `framework_controls.id` cho `rce.control_id` (`CC-01`) |
| `status` | `ENUM('planned','active','suspended','retired') NOT NULL DEFAULT 'active'` | Vòng đời Instance (không xóa cứng) |
| `assessment_cycle` | `ENUM('monthly','quarterly','semi_annual','annual') NOT NULL DEFAULT 'quarterly'` | Chu kỳ đánh giá |
| `next_review_date` | `DATE NULL` | Lịch rà soát kế tiếp |
| `created_by`, `updated_by`, `created_at`, `updated_at` | Audit cols | |
| `row_version` | `INT UNSIGNED NOT NULL DEFAULT 1` | Optimistic locking |
| **Keys** | `UNIQUE uq_cm_impl_scope (library_control_id, scope_type, scope_id)`, `KEY idx_cm_impl_team (primary_team_id)`, `KEY idx_cm_impl_fw (framework_control_id)` | Mỗi Control chỉ có 1 Implementation active trên mỗi `(scope_type, scope_id)` |

### 3.5 `cm_implementation_teams` *(Bổ sung khắc phục `DISC-02` — Thay thế `supporting_team_ids_json`)*
| Cột | Kiểu dữ liệu | Ràng buộc / Ý nghĩa |
| :--- | :--- | :--- |
| `id` | `INT UNSIGNED AUTO_INCREMENT` | PK |
| `implementation_id` | `INT UNSIGNED NOT NULL` | FK → `cm_control_implementations(id) ON DELETE CASCADE` |
| `team_id` | `INT UNSIGNED NOT NULL` | Validate vs `team.value` |
| `assignment_type` | `ENUM('PRIMARY','SUPPORTING') NOT NULL` | Phân tách rõ Primary vs Supporting |
| `created_by`, `created_at` | Audit cols | |
| **Keys** | `UNIQUE uq_cm_it (implementation_id, team_id)`, `KEY idx_cm_it_team (team_id, assignment_type)` | Ngăn 1 Team vừa là Primary vừa là Supporting; tối ưu truy vấn RBAC scope theo Team |

### 3.6 `cm_implementation_measures` (Triển khai từng Measure + Team Inheritance Option C)
| Cột | Kiểu dữ liệu | Ràng buộc / Ý nghĩa |
| :--- | :--- | :--- |
| `id` | `INT UNSIGNED AUTO_INCREMENT` | PK |
| `implementation_id` | `INT UNSIGNED NOT NULL` | FK → `cm_control_implementations(id) ON DELETE CASCADE` |
| `measure_id` | `INT UNSIGNED NOT NULL` | FK → `cm_measure_catalog(id)` |
| `applicability` | `ENUM('applicable','not_applicable') NOT NULL DEFAULT 'applicable'` | |
| `not_applicable_reason` | `TEXT NULL` | Bắt buộc nếu `applicability = 'not_applicable'` |
| `is_mandatory` | `TINYINT(1) NOT NULL DEFAULT 0` | Khởi tạo từ `cm_control_measure_map` |
| `owner_team_id` | `INT UNSIGNED NOT NULL` | Team thực thi Measure |
| `primary_team_mode` | `ENUM('INHERITED','OVERRIDDEN') NOT NULL DEFAULT 'INHERITED'` | **Option C Team Inheritance** |
| `implementation_status` | `ENUM('NOT_IMPLEMENTED','IN_PROGRESS','IMPLEMENTED','NOT_APPLICABLE') NOT NULL DEFAULT 'NOT_IMPLEMENTED'` | Tách bạch tuyệt đối khỏi `assessment_state` (`VALIDATED`/`FAILED`) |
| `planned_date` | `DATE NULL` | Ngày dự kiến hoàn thành |
| `actual_date` | `DATE NULL` | Ngày hoàn thành thực tế |
| `next_review_date` | `DATE NULL` | Ngày rà soát kế tiếp |
| `exception_id` | `INT UNSIGNED NULL` | Tham chiếu optional tới `document_exceptions.id` (`BLK-03B`) |
| `exception_expires_at` | `DATE NULL` | Ngày tự động hết hạn ngoại lệ |
| `row_version` | `INT UNSIGNED NOT NULL DEFAULT 1` | Optimistic locking (`DISC-03`) |
| **Keys** | `UNIQUE uq_cm_im (implementation_id, measure_id)`, `KEY idx_cm_im_team (owner_team_id)`, `KEY idx_cm_im_mode (implementation_id, primary_team_mode)` | Tối ưu cascade cập nhật `INHERITED` |

### 3.7 `cm_measure_assessments` (Đánh giá Measure theo kỳ — Append-Only sau Approved)
| Cột | Kiểu dữ liệu | Ràng buộc / Ý nghĩa |
| :--- | :--- | :--- |
| `id` | `INT UNSIGNED AUTO_INCREMENT` | PK |
| `implementation_measure_id` | `INT UNSIGNED NOT NULL` | FK → `cm_implementation_measures(id)` |
| `assessment_period` | `VARCHAR(32) NOT NULL` | Ví dụ `2026-Q4` |
| `de_percent` | `DECIMAL(5,4) NULL` | Chỉ mang tính thông tin (`uses_de = false`) |
| `oce_l`, `oce_i` | `DECIMAL(5,4) NULL` | Thang `{0.0, 0.1, 0.3, 0.5, 0.7, 0.9}` |
| `assessment_state` | `ENUM('NOT_ASSESSED','NOT_IMPLEMENTED','FAILED','NOT_APPLICABLE','APPROVED_EXCEPTION','VALIDATED') NOT NULL DEFAULT 'NOT_ASSESSED'` | Trạng thái kiểm chứng đầu vào cho OCE & Gate |
| `validation_status` | `ENUM('PENDING','VALIDATED','FAILED') NOT NULL DEFAULT 'PENDING'` | Trạng thái kiểm chứng độc lập |
| `findings` | `TEXT NULL` | Ghi nhận phát hiện/thiếu sót |
| `evidence_summary` | `TEXT NULL` | Tóm tắt bằng chứng |
| `workflow_status` | `ENUM('draft','submitted','approved','rejected','superseded') NOT NULL DEFAULT 'draft'` | Bất biến sau `'approved'` |
| `assessor_id` | `INT UNSIGNED NOT NULL` | Maker (`cm.assessment.submit`) |
| `approver_id`, `approved_at` | `INT UNSIGNED NULL`, `DATETIME NULL` | Checker (`cm.assessment.approve`; hard SoD `approver_id <> assessor_id`) |
| `methodology_version` | `VARCHAR(32) NOT NULL DEFAULT 'oce_v1'` | Snapshot phiên bản phương pháp |
| `row_version` | `INT UNSIGNED NOT NULL DEFAULT 1` | Optimistic locking (`DISC-03`) |
| `created_at`, `updated_at` | `DATETIME` | |
| **Keys** | `KEY idx_cm_ma_period (implementation_measure_id, assessment_period, workflow_status)` | |

### 3.8 `cm_evidence_attachments` *(Bổ sung khắc phục `DISC-05` — Thay thế JSON rời rạc)*
| Cột | Kiểu dữ liệu | Ràng buộc / Ý nghĩa |
| :--- | :--- | :--- |
| `id` | `INT UNSIGNED AUTO_INCREMENT` | PK |
| `entity_type` | `ENUM('MEASURE_ASSESSMENT','RISK_CONTROL_ASSESSMENT','EXCEPTION') NOT NULL` | Hỗ trợ bằng chứng cả ở mức Measure lẫn mức Risk–Control |
| `entity_id` | `INT UNSIGNED NOT NULL` | ID bản ghi cha |
| `file_name` | `VARCHAR(255) NOT NULL` | Tên file gốc (sanitized) |
| `storage_path` | `VARCHAR(512) NOT NULL` | Đường dẫn lưu trữ ngoài webroot |
| `mime_type` | `VARCHAR(128) NOT NULL` | Whitelist MIME |
| `file_size_bytes` | `BIGINT UNSIGNED NOT NULL` | Giới hạn dung lượng |
| `sha256_checksum` | `CHAR(64) NOT NULL` | Đảm bảo toàn vẹn bằng chứng |
| `validation_state` | `ENUM('UNVERIFIED','VERIFIED','REJECTED') NOT NULL DEFAULT 'UNVERIFIED'` | |
| `uploaded_by`, `uploaded_at` | `INT UNSIGNED NOT NULL`, `DATETIME NOT NULL` | |
| `is_archived` | `TINYINT(1) NOT NULL DEFAULT 0` | Soft-archive thay vì xóa cứng sau khi assessment đã nộp |
| **Keys** | `KEY idx_cm_ev_entity (entity_type, entity_id)` | Bắt buộc kiểm tra `cm.evidence.view` + scope trước khi stream file |

### 3.9 `cm_control_assessments` (Tổng hợp Control-Level OCE — Append-Only Snapshot)
| Cột | Kiểu dữ liệu | Ràng buộc / Ý nghĩa |
| :--- | :--- | :--- |
| `id` | `INT UNSIGNED AUTO_INCREMENT` | PK |
| `implementation_id` | `INT UNSIGNED NOT NULL` | FK → `cm_control_implementations(id)` |
| `assessment_period` | `VARCHAR(32) NOT NULL` | |
| `weighted_oce_l`, `weighted_oce_i` | `DECIMAL(5,4) NOT NULL` | Kết quả trung bình trọng số |
| `gate_l`, `gate_i` | `DECIMAL(5,4) NULL` | Trần Gate áp dụng (`NULL` nếu không kích hoạt) |
| `gate_triggered_measure_ids_json` | `JSON NULL` | Danh sách Measure kích hoạt Gate |
| `weights_snapshot_json` | `JSON NOT NULL` | Đóng băng trọng số & `policy_version` tại thời điểm tính |
| `final_oce_l`, `final_oce_i` | `DECIMAL(5,4) NOT NULL` | `min(weighted_oce, gate)` |
| `incomplete_flag` | `TINYINT(1) NOT NULL DEFAULT 0` | `1` nếu `SUM(w) = 0` → chặn duyệt |
| `workflow_status` | `ENUM('draft','submitted','approved','rejected','superseded') NOT NULL DEFAULT 'draft'` | |
| `formula_version` | `VARCHAR(32) NOT NULL DEFAULT 'oce_weighted_gate_v1'` | |
| `valid_until` | `DATE NULL` | Hết hạn sẽ chặn đồng bộ CE (`RCM-02`) |
| `submitted_by`, `approved_by`, `approved_at` | `INT UNSIGNED NULL`, `DATETIME NULL` | Hard SoD: `approved_by <> submitted_by` |
| `row_version` | `INT UNSIGNED NOT NULL DEFAULT 1` | Optimistic locking (`DISC-03`) |
| `created_at` | `DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP` | |
| **Keys** | `KEY idx_cm_ca_impl_period (implementation_id, assessment_period, workflow_status)` | |

### 3.10 `cm_risk_control_mappings` (Ánh xạ Risk ↔ Control Implementation)
| Cột | Kiểu dữ liệu | Ràng buộc / Ý nghĩa |
| :--- | :--- | :--- |
| `id` | `INT UNSIGNED AUTO_INCREMENT` | PK |
| `risk_id` | `INT NOT NULL` | Validate vs `risks.id` (`INNER JOIN` lọc orphan) |
| `library_control_id` | `INT NOT NULL` | FK → `ce_control_library(id)` |
| `implementation_id` | `INT UNSIGNED NOT NULL` | FK → `cm_control_implementations(id)` |
| `stage` | `ENUM('current','target') NOT NULL DEFAULT 'current'` | Tách biệt tuyệt đối Current vs Target |
| `applicability` | `ENUM('applicable','not_applicable') NOT NULL DEFAULT 'applicable'` | |
| `coverage_l`, `coverage_i` | `DECIMAL(5,4) NOT NULL DEFAULT 1.0000` | `∈ (0, 1]` khi `applicable` (công thức theo `BLK-03C`) |
| `justification` | `TEXT NULL` | Bắt buộc khi `coverage < 1.0` hoặc `not_applicable` |
| `workflow_status` | `ENUM('draft','submitted','approved','rejected','retired') NOT NULL DEFAULT 'draft'` | |
| `created_by`, `approved_by`, `approved_at` | Audit & SoD cols | |
| `row_version` | `INT UNSIGNED NOT NULL DEFAULT 1` | Optimistic locking (`DISC-03`) |
| `created_at`, `updated_at` | `DATETIME` | |
| **Keys** | `UNIQUE uq_cm_rcm (risk_id, implementation_id, stage)`, `KEY idx_cm_rcm_risk (risk_id, stage)` | |

### 3.11 `cm_risk_control_assessments` (Risk–Control Applied OCE & Sync Traceability)
| Cột | Kiểu dữ liệu | Ràng buộc / Ý nghĩa |
| :--- | :--- | :--- |
| `id` | `INT UNSIGNED AUTO_INCREMENT` | PK |
| `risk_control_mapping_id` | `INT UNSIGNED NOT NULL` | FK → `cm_risk_control_mappings(id)` |
| `control_assessment_id` | `INT UNSIGNED NOT NULL` | FK → `cm_control_assessments(id)` |
| `impl_oce_l`, `impl_oce_i` | `DECIMAL(5,4) NOT NULL` | Snapshot từ `cm_control_assessments.final_oce_*` |
| `coverage_l`, `coverage_i` | `DECIMAL(5,4) NOT NULL` | Snapshot từ `cm_risk_control_mappings` |
| `applied_oce_l`, `applied_oce_i` | `DECIMAL(5,4) NOT NULL` | Đầu ra sau công thức Coverage (`BLK-03C`) |
| `workflow_status` | `ENUM('draft','submitted','approved','rejected','superseded') NOT NULL DEFAULT 'draft'` | Chỉ `'approved'` mới được sync sang `rce` |
| `methodology_version` | `VARCHAR(32) NOT NULL DEFAULT 'oce_risk_v1'` | |
| `sync_hash` | `CHAR(64) NULL` | SHA-256 chống sync lặp |
| `synced_rce_id` | `INT NULL` | Truy vết sang `risk_control_effectiveness.id` |
| `synced_at` | `DATETIME NULL` | |
| `submitted_by`, `approved_by`, `approved_at` | Hard SoD cols | `approved_by <> submitted_by` |
| `row_version` | `INT UNSIGNED NOT NULL DEFAULT 1` | Optimistic locking (`DISC-03`) |
| `created_at` | `DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP` | |

### 3.12 `cm_audit_log` *(Bổ sung khắc phục `DISC-02` — Immutable Audit theo `CC-05`)*
| Cột | Kiểu dữ liệu | Ràng buộc / Ý nghĩa |
| :--- | :--- | :--- |
| `id` | `BIGINT UNSIGNED AUTO_INCREMENT` | PK |
| `operation_id` | `CHAR(36) NOT NULL` | UUID nhóm các bản ghi trong cùng 1 transaction (ví dụ cascade Team Option C) |
| `object_type` | `VARCHAR(64) NOT NULL` | `CATALOG_CONTROL`, `MEASURE_CATALOG`, `CONTROL_MEASURE_MAP`, `IMPLEMENTATION`, `IMPL_TEAM`, `IMPL_MEASURE`, `MEASURE_ASSESSMENT`, `CONTROL_ASSESSMENT`, `RISK_MAPPING`, `RISK_ASSESSMENT`, `EVIDENCE`, `EXCEPTION`, `CE_SYNC` |
| `object_id` | `BIGINT UNSIGNED NOT NULL` | ID đối tượng bị tác động |
| `action` | `VARCHAR(64) NOT NULL` | `CREATE`, `UPDATE`, `SUBMIT`, `APPROVE`, `REJECT`, `SUPERSEDE`, `TEAM_CHANGE`, `TEAM_INHERIT_CASCADE`, `TEAM_OVERRIDE`, `EVIDENCE_UPLOAD`, `EXCEPTION_EXPIRE`, `CE_SYNC` |
| `actor_user_id` | `INT UNSIGNED NOT NULL` | ID người thực hiện (`0` cho system job như expiry) |
| `scope_type` | `VARCHAR(32) NULL` | Phạm vi dữ liệu để hỗ trợ lọc audit theo Center/Team |
| `scope_id` | `INT UNSIGNED NULL` | |
| `before_json` | `JSON NULL` | Trạng thái trước khi đổi |
| `after_json` | `JSON NULL` | Trạng thái sau khi đổi |
| `ip_address` | `VARCHAR(45) NULL` | Forensic metadata |
| `user_agent` | `VARCHAR(255) NULL` | Forensic metadata |
| `created_at` | `DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP` | |
| **Keys & Triggers** | `KEY idx_cm_al_obj (object_type, object_id)`, `KEY idx_cm_al_actor (actor_user_id, created_at)`, `KEY idx_cm_al_op (operation_id)` | **Bắt buộc tạo 2 trigger `BEFORE UPDATE` và `BEFORE DELETE` trả `SIGNAL SQLSTATE '45000'`** chặn mọi sửa/xóa (theo chuẩn `permission_log`) |

---

## 4. Chính sách Soft Delete, Versioning & Optimistic Locking

1. **Không xóa cứng (No Hard Delete):**
   - Catalog & Measure sử dụng `lifecycle_status = 'deprecated'`.
   - Implementation sử dụng `status = 'retired'`.
   - Assessments là **append-only**, sử dụng `workflow_status = 'superseded'`.
   - Evidence sử dụng `is_archived = 1`.
   - Không cho phép xóa hoặc deprecate Control/Measure nếu đang có Implementation `active` mà chưa có quy trình chuyển giao.
2. **Optimistic Locking chống TOCTOU:**
   - Mọi thao tác `UPDATE` trên bảng mutable bắt buộc dùng điều kiện `WHERE id = :id AND row_version = :expected_version` và tăng `row_version = row_version + 1`.
   - Nếu `affected_rows === 0`, API trả về HTTP `409 Conflict` yêu cầu tải lại phiên bản mới nhất (`CONC-01`).
3. **Không tự động thêm FK lên bảng có dữ liệu orphan:**
   - Không thêm FK từ `risk_control_effectiveness.risk_id → risks(id)` hay `ce_control_library_translations.control_id → ce_control_library(control_id)` trong Migration 0–5 (`BLK-01`, `BLK-04B`).
