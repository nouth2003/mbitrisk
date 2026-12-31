# MBRisk – Functional Architecture (Code-Verified)

> Tài liệu mô tả kiến trúc chức năng hệ thống MBRisk dựa trên code thực tế.
> Quy ước bằng chứng: **[CODE VERIFIED]** / **[PARTIALLY VERIFIED]** / **[NOT FOUND]**.

---

## 1. Module nghiệp vụ thực tế

Các module dưới đây tồn tại trong code (đối chiếu sidebar + page + business logic):

| # | Module | Trạng thái | Mô tả ngắn |
|---|---|---|---|
| 1 | **Risk Management** | IMPLEMENTED | Khai báo rủi ro (6 phương pháp scoring), mitigation, review, management review, close/reopen/duplicate, versioning |
| 2 | **Risk Approval & Workflow** | IMPLEMENTED / WORKFLOW | Approval nhiều cấp theo rule, SLA, escalation, re-approval tự động |
| 3 | **Control Effectiveness (CE) Engine** | IMPLEMENTED | Scoring inherent/current/target từ hiệu lực kiểm soát; aggregation có safeguard; synthetic controls |
| 4 | **Governance & Control Framework** | IMPLEMENTED | Framework, control library (ISO 27001), document program, exceptions, review cycles, control lifecycle (draft/active) |
| 5 | **Vendor Risk Management (VRM)** | IMPLEMENTED / WORKFLOW | Vendor → assessment → reviewer/team-leader → approval → report → audit |
| 6 | **AI Classification** | IMPLEMENTED | Phân loại deterministic HIGH/MEDIUM/LOW hệ thống AI theo quy định (rule engine) |
| 7 | **AI Decision Support (CE AI)** | PARTIAL (flag-gated) | AI dashboard + control recommendations + smart advice (LLM Anthropic) |
| 8 | **Asset Management** | IMPLEMENTED | Assets, groups, valuation, risk-asset mapping, control-asset mapping |
| 9 | **Compliance & Audit** | IMPLEMENTED | Tests, audit initiation, active/past audits, evidence, findings, remediation |
| 10 | **My Reporting** | IMPLEMENTED / REPORTING | Báo cáo cá nhân (owner-scoped) |
| 11 | **Management Reporting & Analytics** | IMPLEMENTED / REPORTING | Dashboard, dynamic report, appetite, trend, cross-reference, control gap |
| 12 | **RBAC / Access Control** | IMPLEMENTED | Roles + permissions + scopes GLOBAL/CENTER/TEAM, SoD |
| 13 | **Audit Trail & Traceability** | IMPLEMENTED / PARTIAL | `audit_log` (Who/What/When/Action/Object), `audit_logs` VRM (Before/After) |
| 14 | **System Administration & Configuration** | IMPLEMENTED / CONFIG | Scoring formula, approval rules, review settings, centers, roles, AI settings, user management |
| 15 | **Data Import & Management** | IMPLEMENTED | Import risk/control Excel với mapping, UPSERT identity, scoring CE/LI/AUTO, synthetic controls |
| 16 | **Notifications** | PARTIAL | Bảng `user_notifications` + API; chưa đủ bằng chứng trigger end-to-end |

> **Không tìm thấy module riêng biệt:** "Risk Appetite" là một report (so sánh residual vs setting `risk_appetite`), không phải module quản lý khẩu vị riêng. "Regulation" đã bị thay bằng `frameworks` (migration trong upgrade.php:9873-9915).

---

## 2. Business Objects chính

| Object | Bảng chính | Trạng thái |
|---|---|---|
| **Risk** | `risks`, `risk_scoring`, `risk_scoring_history`, `risk_versions`, `mitigations`, `reviews` | [CODE VERIFIED] |
| **Risk Scoring** | `risk_scoring` (inherent/current/target, CLASSIC/CVSS/DREAD/OWASP/custom/contributing) | [CODE VERIFIED] |
| **Control** | `framework_controls`, `ce_control_library`, `risk_control_effectiveness` | [CODE VERIFIED] |
| **Framework** | `frameworks`, `framework_control_mappings` | [CODE VERIFIED] |
| **Asset** | `assets`, `asset_values`, `asset_groups`, `risks_to_assets`, `control_to_assets` | [CODE VERIFIED] |
| **Vendor** | `vendors`, `vendor_risk_assessments`, `vendor_risk_items` | [CODE VERIFIED] |
| **AI System** | `ai_systems`, `ai_classification_assessments` | [CODE VERIFIED] |
| **Review Cycle** | `risk_review_cycles`, `review_cycle_risks`, `risk_review_snapshots` | [CODE VERIFIED] |
| **Approval** | `approval_rules`, `approval_rule_levels`, `risk_approvals`, `approval_instances`, `approval_steps` | [CODE VERIFIED] |
| **Compliance Test / Audit** | `framework_control_tests`, `framework_control_test_audits`, `framework_control_test_results` | [CODE VERIFIED] |
| **Document / Exception** | `documents`, `document_exceptions` | [CODE VERIFIED] |
| **Issue / Mitigation** | `mitigations`, `risks` (issue tags); không có entity "issue" riêng | [PARTIALLY VERIFIED] |
| **User / Team / Center** | `user`, `team`, `role_scopes`, `user_business_roles` | [CODE VERIFIED] |

### Quan hệ giữa các object

```
Risk
├── Controls (risk_control_effectiveness: current/planned, CE_L/CE_I)
├── Mitigations (mitigations, mitigation_to_controls)
├── Assets (risks_to_assets)
├── Reviews (reviews)
├── Approvals (risk_approvals / approval_instances+steps)
├── Versions (risk_versions)
├── Framework/Regulation (risks.regulation → frameworks id)
├── Audit history (audit_log, risk_approval_history)
├── Comments (comments)
└── Risk Score (risk_scoring: inherent / current / target)

Framework
├── Controls (framework_controls)
├── Control Library (ce_control_library — catalog ISO 27001)
├── Documents / Exceptions (documents, document_exceptions)
├── Compliance Tests (framework_control_tests)
└── Review Cycles (review_cycle_frameworks)

Vendor
└── Assessment (vendor_risk_assessments)
    ├── Risk Items (vendor_risk_items, clone từ risk_template_tables)
    ├── Assignments (vrm_assessment_assignments: TEAM_LEADER/REVIEWER)
    ├── Approval (vrm_approval_steps, vrm_approval_history, approval_matrix)
    ├── Versions (vrm_assessment_versions)
    └── Audit (audit_logs, vrm_workflow_logs)

AI System
└── Assessment (ai_classification_assessments, append-only version)
    ├── Answers (ai_classification_answers)
    ├── Evidence (ai_classification_evidence — bắt buộc cho câu YES)
    └── Classification (ai_classification_rule_results; HIGH/MEDIUM/LOW)

User
├── Roles (roles, user_business_roles)
├── Permissions (role_permissions)
└── Scopes (role_scopes: GLOBAL / CENTER / TEAM)
```

---

## 3. Scoring model (điểm rủi ro)

### 3.1 Inherent (rủi ro gốc)
Người dùng khai báo inherent theo **6 phương pháp** trong `submit_risk_scoring()` (includes/functions.php:7564-7733):
1. **Classic** – impact × likelihood → `calculated_risk` + `CLASSIC_likelihood/impact`
2. **CVSS** – `calculate_cvss_score()`
3. **DREAD** – trung bình 5 chỉ số
4. **OWASP** – trung bình threat/vulnerability + technical/business → severity
5. **Custom** – scalar
6. **Contributing** – `ContributingLikelihood` + per-impact rows (`risk_scoring_contributing_impacts`)

### 3.2 Inherent / Current / Target (engine CE)
Nguồn chuẩn: `includes/ce_risk_calculation_flow.php:12-24` + `includes/ce_risk_scoring.php`.
- **Inherent** = `L₀ × I₀` (1–25)
- **Current** = `L = L₀ × (1 − CE_L_current)`, `I = I₀ × (1 − CE_I_current)` (continuous 1–5, snap về discrete)
- **Target** = leg độc lập theo kế hoạch: `L = L₀ × (1 − CE_L_target)`; **nếu không có planned controls → target mirror current**
- Target KHÔNG suy ra từ current continuous (ce_risk_calculator.php:9-17)

Trường trong `risk_scoring`: `calculated_risk` (inherent), `CLASSIC_likelihood/impact`, `current_likelihood/impact`, `current_risk`, `target_likelihood/impact`, `target_risk` (đổi tên từ `residual_risk_new`), `manual_override_current/target`, `ce_l_target/ce_i_target`, `de_current/de_target`.

Router V1/V2: `includes/risk_scoring_router.php` (setting `risk_scoring_v2_enabled`, pilot list). V2 ở `ce_risk_scoring_v2.php`.

### 3.3 Control Effectiveness (CE)
- **DE (Design Effectiveness)** – được lưu/chỉnh sửa nhưng **chỉ là metadata, KHÔNG tham gia công thức** [CODE VERIFIED]: `ce_compute_control_effectiveness($DE,$OCE_L,$OCE_I)` trả về OCE và bỏ qua DE (ce_compute_ce.php:29-47); "DE is informational metadata and NEVER modifies the score" (ce_risk_scoring.php:466-476); "DE ignored" (ce_pipeline.php:427-460).
- **OCE_L / OCE_I** – tên cũ, giờ là alias của CE likelihood/impact (ce_likelihood_impact.php:166-209).
- **Total CE** – tích bù: `CE_total = 1 − Π(1 − CE_i)` qua `ce_aggregate_product_safeguarded` (ce_aggregation_safeguards.php:233-365): clamp → normalize → correlation ρ (mặc định 0.7) → rank dampening (α=0.5) → tích bù → cap `CE_TOTAL_CAP` (0.95). Module cap riêng `CE_COMPUTE_CE_MAX = 0.90` (ce_compute_ce.php:12).
- **Grouped controls** – khi có `control_group`: `CE_total = Σ(CE_group × weight)` (ce_aggregation.php:328-344).
- **Confidence** – `CE_i_effective = stored_fraction × ce_confidence` (ce_risk_scoring.php:420-428).
- **Current vs Target CE** – `compute_ce_pipeline_stages()` trả CE_L/I current và target; planned rỗng → target = current (ce_pipeline.php:229-299).
- **Synthetic controls** – tạo tự động trong import/hybrid LI: `ce_create_synthetic_controls()` (ce_import_helper.php:427), `[AUTO] Target Control Plan` (ce_control_helper.php:18), implicit control khi LI→CE (`ce_implicit_create_control`).
- **Hybrid scoring** – `ce_hybrid_resolve_controls_for_scoring()` merge mitigation-linked controls (virtual CE theo maturity) với DB current/planned (ce_hybrid_scoring.php:21-125).

---

## 4. Workflow / Approval

### 4.1 Risk Approval (2 engine song song, có reconcile)
- **Legacy chain:** `risk_approvals` (risk_id, rule_id, business_role_id, approver_id, level, status, acted_at) – quản lý bởi `includes/risk_approval.php` (submit/approve/reject).
- **New engine:** `approval_instances` + `approval_steps` (statuses PENDING/APPROVED/REJECTED/ESCALATED/SKIPPED) – `includes/approval_workflow_engine.php` với SLA, escalation, re-approval.
- **Rule engine:** `approval_rules` (min/max risk score, category, team, required_levels → business role, priority) → `build_approval_chain()`.
- **Actors:** Team Leader (RISK_TEAM leader-only), Risk Owner, Risk Manager, CISO; escalate → CENTER_DIRECTOR/RISK_MANAGER → SYSTEM_ADMIN/GLOBAL_ADMIN. Chặn self-approval.
- **Re-approval trigger:** thay đổi owner/team/category/assessment/notes/scoring/CIA/strategy.
- **SLA:** `risk_approval_sla_days` mặc định 3 ngày; due-soon 24h; overdue auto-escalate.

### 4.2 Review Cycles
Draft → Submitted → In Review → Approved/Rejected; snapshot điểm risk khi duyệt; approval level-1 từng risk; theo center + năm + framework (seeded ISO/IEC 27001:2022, SWIFT CSP, NIST CSF, PCI DSS).

### 4.3 Control Lifecycle
`draft` → `active` → `deprecated`; control draft không được gắn vào risk; duyệt qua `control_lifecycle_approve_control()` / promotion engine; completeness score + `governance_ready`.

### 4.4 VRM Workflow
Xem phần 5.

---

## 5. VRM – Lifecycle thực tế

```
Vendor (create_vendor)
  → Assessment Draft (assessments_api create; clone risk items từ template set)
  → Assign Team Leader (ASSIGNED_TO_TEAM_LEADER)
  → Send to Team Leader (IN_REVIEW)
  → Assign Reviewer (REVIEW_IN_PROGRESS)
  → Submit Review (PENDING_TEAM_LEADER_APPROVAL; seed TEAM_LEAD final step)
  → Team Leader Final Approval (FINAL_APPROVED) / Return to Reviewer
  → (Reopen → REVIEW_IN_PROGRESS)
  → Signed documents
  → Report (executive summary / top risks / vendor summary / template comparison)
  → Audit Log (audit_logs: Who/What/When/Before/After/Object/IP)
```
Hai dòng trạng thái song song tồn tại trong code (legacy `Approved` và mới `FINAL_APPROVED`), được xử lý tương đương khi check approved-or-later (vrm_assessment_lifecycle.php:20).

Approval chain VRM: per-assessment steps (`vrm_approval_steps`) > `approval_matrix` (module=vrm, team + risk-level band) > template mặc định (TEAM_LEAD hoặc extended TEAM_LEAD→CENTER_DIRECTOR→GLOBAL_ADMIN).

---

## 6. AI Classification – cơ chế thực tế

- **Không phải LLM.** Rule engine deterministic thuần PHP: `ai_classify_deterministic()` (ai_classification_engine.php:331) đánh giá rule theo `ai_classification_rules` + condition groups (ALL/ANY/NONE) + conditions (ANSWER/RULE).
- **Quy tắc seed:** HIGH = ANY(HIGH_BANKING_TRANSACTION, HIGH_CREDIT_DECISION); MEDIUM = NOT HIGH AND MEDIUM-01=YES AND NONE(MEDIUM-EX-01..05); LOW = fallback.
- **Evidence bắt buộc** cho mọi câu trả lời YES.
- **Kết quả:** `classification_result` + `matched_rule` + `explanation` (JSON) + `ai_classification_rule_results`.
- Assessment **append-only version** (per system), snapshot rule-set version.
- Không kết nối CE/risk/VRM.

---

## 7. RBAC model thực tế

- **Single source:** `includes/rbac_unified.php` – `roles` + `role_permissions` + `role_scopes`. Flags: `RBAC_UNIFIED_ENABLED`, `RBAC_UNIFIED_STRICT` (default true).
- **Permission set:** từ `role_permissions` join qua `role_scopes`; non-strict merge legacy `permission_to_user` + `rbac_assignments`. Alias map (`viewrisks→riskmanagement`, `admin→system_admin`, `risk.view_all→view_all_risks`…).
- **Scopes:** `GLOBAL` (không center/team), `CENTER` (center_id), `TEAM` (team_id) – validate trong `rbac_scope.php:91-125`. SQL filter deny-by-default: `risks.team_id IN (...) OR risks.center_id IN (...) OR risks.owner=:uid OR risks.submitted_by=:uid`.
- **view_all_risks** whitelist role: GLOBAL_ADMIN, SYSTEM_ADMIN, ADMIN, RISK_MANAGER, CENTER_DIRECTOR, RISK_MGMT_VIEWER, RISK_SUPERVISOR, AUDITOR.
- **Roles thực tế** (rbac_backup roles.json + code): GLOBAL_ADMIN, CENTER_DIRECTOR ("Management"), RISK_MANAGER, RISK_OWNER, TEAM_LEAD, RISK_TEAM, AUDITOR, ASSET_OWNER, USER, risk_reviewer_l1, risk_approver_l2, NEW_BAC; alias: DEPARTMENT_HEAD→TEAM_LEAD, COORDINATOR→RISK_COORDINATOR, MANAGEMENT→CENTER_DIRECTOR; code nhắc RISK_SUPERVISOR, RISK_MGMT_VIEWER.
- **Permissions catalog:** 121 keys (module flags, operational, approval level-1/2, review-cycle, VRM dotted, modern dotted).
- **SoD:** permission-level (`rbac_permission_sod`: approve_risk↔submit_risks, admin.users↔admin.roles…) và role-level (`rbac_sod`: AUDITOR↔RISK_OWNER/RISK_MANAGER/TEAM_LEAD…); modes OFF/SOFT/HARD/GRADUAL (env `RBAC_SOD_MODE`); report + remediation sync.

---

## 8. Audit Trail & Traceability

- **Bảng `audit_log`** (admin viewer): Who (user_id+name), When (timestamp), Action (log_type), What (message), Object (risk_id). Before/After KHÔNG hiển thị ở admin viewer.
- **Bảng `audit_logs`** (VRM): `old_value`, `new_value` LONGTEXT → hỗ trợ Before/After đầy đủ.
- **Các bảng domain:** `risk_approval_history`, `target_risk_audit_log`, `risk_li_audit_log`, `ce_effectiveness_audit_log`, `control_promotion_log`, `vrm_workflow_logs`, `vrm_risk_item_changes`, `ce_change_log`, `ce_control_evidence`.
- **Risk versions:** `risk_versions` (version_no, is_active, is_latest, treatment_strategy, risk_mode, calculation_method, approval_status, change_reason, source).

---

## 9. Import / Data Management

- **Import Risks** (`governance/import_risks.php` + `includes/import/ImportService.php`): CSV/XLSX/XLS, header auto-mapping, 10MB, blocklist executable.
- **Identity/UPSERT:** `external_id` → `reference_id` → subject+assessment+team; strict mode bắt buộc `external_id`; warning nếu thiếu key (tránh duplicate khi re-import).
- **Scoring mode:** `CE | LI | AUTO` (default AUTO – dùng CE khi hợp lệ, fallback LI).
- **Synthetic controls:** tạo `[AUTO] Target Control Plan` khi cần; hybrid LI lưu current/target L/I và defer CE tới khi convert (`risk_import_li_hybrid.php`: validate strategy avoid→1/1, accept/transfer→target=current, mitigate→target ≤ current).
- **Validation:** preview per-row, báo lỗi kèm `excel_row_number`.
- **risk_code** sinh tự động theo prefix center/team/template (`generate_risk_code`).
- **Import Controls** (`governance/import_controls.php`): framework/asset/type mapping.

---

## 10. Cấu hình phân loại

| Loại | Trang | Nội dung |
|---|---|---|
| Business | Settings, Risk & Threat Catalog, Add/Remove Values, Naming Conventions | lookup, catalog, nhãn |
| Organization | Configure Center, Manage Leaders, Access Control Management, Organization Controls | center, team, role/scope, control tổ chức |
| Scoring | Configure Risk Formula | formula, CE layered-3D, overlap, cap, appetite, target-degradation, calculation mode |
| Workflow | Approval Rules, Configure Review Settings | chuỗi duyệt, tần suất review |
| RBAC | Role Management, Access Control Management, SoD | role/permission/scope/SoD |
| AI | AI Settings (Anthropic), AI Classification Questions/Rules | API key, question/rule engine |

---

## 11. Framework hỗ trợ thực tế

- **Control Library:** chỉ **ISO 27001** được seed (ce_control_library_seed.php, control_id ISO27001-A.*); bảng có cột framework default 'ISO 27001'.
- **frameworks table** seed: Custom, HIPAA, ISO 27001, PCI DSS 3.2, Sarbanes-Oxley (user-edit được).
- **Review Cycles** seeded: ISO/IEC 27001:2022, SWIFT CSP, NIST CSF, PCI DSS.
- **Questionnaire extras** cho NIST 800-171, PCI DSS 3.2, HIPAA (assessment module).
- **KHÔNG có** control content NIST/CIS/SWIFT/PCI được seed trong control library.

---

## 12. End-to-End Risk Management Journey (đối chiếu code)

| Bước | Trạng thái | Bằng chứng |
|---|---|---|
| 1. Risk Identification (khai báo rủi ro) | ✅ Tồn tại | management/index.php; submit_risk() |
| 2. Risk Assessment (chấm điểm inherent 6 phương pháp) | ✅ Tồn tại | submit_risk_scoring(); risk_scoring |
| 3. Control Assessment (CE current/target) | ✅ Tồn tại | ce_risk_scoring.php, ce_pipeline.php |
| 4. Risk Approval (nhiều cấp + SLA + escalate) | ✅ Tồn tại | risk_approval.php, approval_workflow_engine.php |
| 5. Mitigation (kế hoạch giảm thiểu) | ✅ Tồn tại | plan_mitigations / my_plan_mitigations; mitigations |
| 6. Review định kỳ (review risks regularly) | ✅ Tồn tại | my_review_risks.php; reviews |
| 7. Management Review | ✅ Tồn tại | my_management_review.php; review cycles |
| 8. Monitoring (theo dõi/trend) | ✅ Tồn tại (báo cáo) | trend.php, risk_average_baseline_metric.php |
| 9. Reporting | ✅ Tồn tại | My Reporting + Reporting Admin |
| 10. Management Decision (AI decision dashboard / appetite) | ⚠️ Tồn tại một phần | ai_dashboard.php (flag-gated), risk_appetite.php |

> Ghi chú: bước "Monitoring" được thực hiện qua reporting/trend hơn là một màn hình theo dõi chuyên dụng. "Management Decision" qua Risk Appetite report và AI Decision Dashboard (conditional).

---

## 13. Kiến trúc tổng thể (sơ đồ)

```
                        ┌─────────────────────────────┐
                        │   RBAC / Access Control     │
                        │ roles + permissions + scopes│
                        │ GLOBAL · CENTER · TEAM · SoD│
                        └───────────┬─────────────────┘
                                    │ guard
┌───────────────┐   ┌───────────────▼────────────────┐
│  Governance   │   │           RISK CORE             │
│ frameworks ·  │   │  Risk (submit/scoring/version)  │
│ controls ·    │──▶│  Approval workflow · review      │
│ documents ·   │   │  CE Engine (inherent/current/    │
│ exceptions ·  │   │              target)             │
│ review cycles │   │  Mitigation · close/reopen       │
└───────┬───────┘   └───────┬──────────────┬──────────┘
        │                   │              │
┌───────▼─────────┐ ┌───────▼──────┐ ┌─────▼──────────┐
│ Compliance      │ │ Assets       │ │ Reporting      │
│ tests · audits ·│ │ groups · val │ │ My / Admin ·   │
│ evidence · find │ │ risk/control │ │ appetite · trend│
└────────┬────────┘ │ mapping      │ │ gap · timeline  │
         │          └──────────────┘ └────────────────┘
┌────────▼────────┐  ┌──────────────────┐  ┌──────────────┐
│ VRM             │  │ AI Classification │  │ Admin/Config │
│ vendors · assess│  │ systems · assess  │  │ formula ·    │
│ approval · rep  │  │ rule engine H/M/L │  │ approval ·   │
│ audit           │  └──────────────────┘  │ centers ·    │
└────────┬────────┘                         │ import       │
         │                                  └──────────────┘
┌────────▼─────────────────────────────────────────────┐
│              Audit Trail / Traceability                │
│ audit_log · audit_logs · risk_versions · domain logs   │
└────────────────────────────────────────────────────────┘
```