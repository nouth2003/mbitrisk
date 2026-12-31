# Đánh giá rủi ro — Hệ thống GRC mbrisk (SimpleRisk fork)

**Nguồn:** [TỔNG QUAN TÍNH NĂNG](./TONG_QUAN_TINH_NANG_HE_THONG.md) · [ISO 27001 Mapping](./ISO27001_MAPPING.md) · [Sơ đồ hệ thống](./SYSTEM_DIAGRAMS.md)  
**Phạm vi:** Rủi ro vận hành / bảo mật / tuân thủ của **chính nền tảng GRC** — không phải rủi ro nghiệp vụ do khách hàng ghi trong register  
**Thang điểm:** Impact & Likelihood = **Cao (H)** / **Trung bình (M)** / **Thấp (L)** — định tính, dựa trên mặc định code và gap đã ghi trong tài liệu

---

## Tóm tắt ưu tiên (P0)

| ID | Risk | Likelihood | Impact |
|----|------|------------|--------|
| R-01 | Scope leakage qua `RBAC_COMPAT_MODE=true` (default) | H | H |
| R-02 | Dual risk scoring path — báo cáo không nhất quán | H | H |
| R-03 | VRM compat — truy cập/approve không qua `rbac_assignments` | H | H |
| R-04 | Menu/permission doc (`menu_config`) ≠ UI (`sidebar`) | M | H |
| R-05 | Submit risk: session `submit_risks` vs RBAC DB | M | H |

---

## 1. RBAC Risk

| Risk | Root Cause | Impact | Likelihood | Recommendation |
|------|------------|--------|------------|----------------|
| **R-01 Scope leakage — user xem/sửa risk ngoài center/team** | `RBAC_COMPAT_MODE` default `true` (`includes/config.php`); `get_risk_scope_filter()` thêm `risks.owner = user_id` khi không assignment hoặc compat | Vi phạm segregation dữ liệu; audit ISO A.8.3 / 8.1 không chứng minh được phạm vi | **H** | Tắt compat prod sau migration; verify `0=1` cho user không assignment; regression test scope trên API/report |
| **R-02 Bypass module permission qua legacy admin** | `rbac_user_is_legacy_admin()` / `user.admin=1` → full module; `check_permission()` fallback session + legacy admin | User admin column bypass toàn bộ RBAC assignment | **M** | Rà soát user.admin; tách “break-glass” account; log mọi admin action |
| **R-03 Submit risk khi RBAC từ chối** | `management/index.php` kiểm `$_SESSION["submit_risks"]` song song RBAC; session hydration có thể lệch DB | Submit trái policy; register pollution | **M** | Chỉ gate `rbac_user_has_module_permission(submit_risks)`; đồng bộ session lúc login từ RBAC only |
| **R-04 View All Risks — viewer vượt scope** | `RISK_MGMT_VIEWER` + `view-all-risks.php`; scope filter trên trang **cần xác minh** (tài liệu §8.2) | Đọc register toàn tổ chức hoặc ngoài phạm vi | **M** | Audit code `view-all-risks.php` + API backing; enforce `get_risk_scope_filter()` bắt buộc |
| **R-05 Multi-role / multi-assignment không nhất quán menu** | `get_user_rbac_role()` lấy 1 assignment (GLOBAL>CENTER>TEAM); `get_user_assignments()` dùng cho scope; `menu_config` role names khác DB | Menu test/audit sai; quyền hiển thị ≠ quyền dữ liệu | **M** | Deprecate `menu_config` cho UI; document “effective permissions = union assignments”; test multi-hat users |
| **R-06 API permission drift** | Ba stack: `rbac_assignments` + `permission_to_user` + `$_SESSION` flags (`check_permission`) | Endpoint lộ nếu chỉ check một lớp | **M** | `api_rbac_require()` trên mọi mutating route; audit grep `check_permission` without api_rbac |
| **R-07 GLOBAL_ADMIN approve mọi L1/L2** | `can_approve_level_1/2` + `is_admin` → true for all risks | SoD yếu trên review cycle / VRM | **M** (by design) | Giới hạn break-glass; separate approver accounts; log `log_permission_check` review |
| **R-08 `is_admin()` vs legacy admin type coercion** | Comment code: `is_admin($id)` chỉ match string `'1'`; sidebar dùng `== 1` | Edge case deny/allow không đồng nhất | **L** | Thống nhất `rbac_user_is_legacy_admin()` everywhere |

---

## 2. Data Integrity Risk

| Risk | Root Cause | Impact | Likelihood | Recommendation |
|------|------------|--------|------------|----------------|
| **D-01 Risk score không so sánh được giữa kỳ / team** | Hai đường tính trong `recalculate_current_risk_and_residual_risk_new()`: (A) `current_*`/`target_*` → `calculate_risk`; (B) inherent × mitigation % | Báo cáo 9.1 / appetite / trend sai; audit 6.1.2 fail | **H** | Policy: một path; code enforce scoring_method=1 path; validation khi save |
| **D-02 Inherent vs current nhầm lẫn trên UI** | Ba cột `calculated_risk`, `current_risk`, `residual_risk_new`; label phụ thuộc custom names | Quyết địh treatment sai | **M** | Training + fixed column labels; export header chuẩn |
| **D-03 Import risk hàng loạt — mapping sai** | `api/import_risks.php`, `governance/all_risks.php`; roles GLOBAL_ADMIN, CENTER_DIRECTOR, DEPARTMENT_HEAD, COORDINATOR allowed | Register corrupt; center/team sai | **M** | Preview-only default; dry-run; post-import validation report; restrict to GLOBAL_ADMIN |
| **D-04 Bulk delete risks / review cycles** | `admin/delete_risks.php`, `delete_all_review_cycles.php` — system admin | Mất evidence; không phục hồi | **L** | Soft-delete / backup; two-person rule; audit log bắt buộc |
| **D-05 `risk_code` / center_id integrity** | Import + manual edit; uniqueness `uk_risk_code` — conflict handling **cần xác minh** | Trùng mã; sai center prefix | **M** | Import validation script; DB constraint monitoring |
| **D-06 Scoring history incomplete** | `current_risk_scoring_history` — target/residual history functions exist; full audit of inherent changes via SimpleRisk audit **cần xác minh** | Không truy vết thay đổi điểm | **M** | Verify `audit_trail` + scoring_history on all update paths |

---

## 3. Workflow Risk

| Risk | Root Cause | Impact | Likelihood | Recommendation |
|------|------------|--------|------------|----------------|
| **W-01 Review Cycle — approve bypass compat** | `rbac_can_approve_cycle()` + `RBAC_COMPAT_MODE` + `has_permission('review_cycle_approve')` legacy | Cycle “Approved” không đủ L1/L2 thực | **H** (if compat on) | Tắt compat; remove legacy permission path; test `can_approve_level_*` only |
| **W-02 Review Cycle — state enum misleading** | `Submitted` in enum vs actual `Level1 Reviewing` on submit (`get_valid_cycle_transitions` comment) | Báo cáo/BI sai trạng thái; auditor hiểu nhầm | **M** | Normalize DB values; migration cleanup; UI chỉ hiển thị canonical status |
| **W-03 Review Cycle — no REST API** | Logic monolith `includes/review_cycles.php`; export XLSX only | Integration bypass workflow | **L** | API layer với same gates; hoặc document “system of record = DB + export” |
| **W-04 VRM assessment approve bypass** | `VRM_COMPAT_MODE` / session `vrm_assessment_*` without `rbac_assignments` (`vrm_precutover_validate.php`) | Supplier risk accepted without SoD | **H** (if compat on) | Run precutover script; assign rbac; disable VRM compat |
| **W-05 VRM vs enterprise risk disconnected** | Separate tables `vendor_risk_*` vs `risks` | Correlation vendor ↔ internal risk thủ công | **M** | Process map; optional link field (future) — **ngoài phạm vi code hiện tại** |
| **W-06 Document exception approve without scope** | Governance module-level gate; center scope on exceptions **cần xác minh** | Exception approved outside unit | **M** | Verify exception RBAC in code path |
| **W-07 Management review evidence mỏng** | `my_management_review.php` — depth of MR record **cần xác minh** trong tài liệu | 9.3 evidence không đủ | **M** | Mandatory fields minutes/decision; export template |

---

## 4. Compliance Risk (ISO 27001 / audit evidence)

| Risk | Root Cause | Impact | Likelihood | Recommendation |
|------|------------|--------|------------|----------------|
| **C-01 Không chứng minh SoD (A.5.3)** | Compat mode + admin approve all + dual permission stack | ISO audit major nonconformity | **H** (if compat on) | P0 cutover RBAC; SoD matrix doc vs `rbac_assignments` |
| **C-02 Risk assessment không nhất quán (6.1.2)** | Dual scoring path (D-01) | Clause 6.1 finding | **H** | Policy + single calculation enforcement |
| **C-03 Internal audit tooling incomplete (9.2)** | Chỉ `dynamic_audit_report`, `audit_timeline` documented; full compliance test workflow **cần xác minh** | 9.2 evidence gap | **M** | Map compliance module routes; enable `assessments_extra` if licensed |
| **C-04 Evidence phân mảnh** | `audit_log`, `audit_trail`, `vrm/audit_log`, `rbac_menu_access_log`, exception audit, review cycle events | Auditor không correlate | **M** | Central audit export job; retention policy |
| **C-05 Scope evidence cho reports không đủ** | Tài liệu: “proof scope filter on every export” chưa có | 9.1 false sense of monitoring | **M** | Test matrix per report/API; document exceptions |
| **C-06 Supplier risk (A.5.19–22) tách hệ** | VRM module separate | ISMS scope incomplete in one tool | **M** | Include VRM in scope statement; joint audit checklist |
| **C-07 Policy/document version control** | Document Program CRUD only in doc — version/approval **cần xác minh** | A.5.1 evidence weak | **M** | Process outside tool or enable SimpleRisk doc versioning |
| **C-08 Extras license — feature không tồn tại trên prod** | `organizational_hierarchy_extra`, `import_export_extra`, `assessments_extra` | Tài liệu kiến trúc ≠ runtime | **M** | Inventory prod extras; update ISMS scope doc |

---

## 5. Cross-cutting — Root causes ưu tiên (từ code)

```mermaid
flowchart LR
    RC1[RBAC_COMPAT_MODE<br/>default true]
    RC2[menu_config vs sidebar]
    RC3[Dual scoring path]
    RC4[VRM_COMPAT_MODE]

    RC1 --> R01[R-01 Scope leakage]
    RC1 --> W01[W-01 RC approve bypass]
    RC1 --> C01[C-01 SoD]

    RC2 --> R05[R-05 Multi-role menu drift]
    RC2 --> C04[C-04 Evidence confusion]

    RC3 --> D01[D-01 Score inconsistency]
    RC3 --> C02[C-02 ISO 6.1.2]

    RC4 --> R03[R-03 VRM access]
    RC4 --> W04[W-04 VRM approve bypass]
```

---

## 6. Ma trận gộp (top issues)

| Risk ID | Risk (tóm tắt) | Root Cause | Impact | Likelihood | Recommendation (ngắn) |
|---------|----------------|------------|--------|------------|------------------------|
| R-01 | Scope leakage | `RBAC_COMPAT_MODE` default | H | H | Tắt compat prod + test scope |
| D-01 | Scoring inconsistency | Dual path recalculate | H | H | Một policy + enforce code |
| W-04 | VRM approve bypass | VRM compat / no rbac_assignments | H | H | precutover validate + cutover |
| W-01 | RC approve bypass | RC compat + legacy permission | H | H | Tắt compat + remove legacy |
| C-01 | SoD ISO fail | Compat + admin all | H | H | RBAC cutover + SoD matrix |
| C-02 | ISO 6.1.2 gap | Dual scoring | H | H | Same as D-01 |
| R-04 | Viewer scope | RISK_MGMT_VIEWER page | H | M | Code audit view-all-risks |
| R-05 | Menu ≠ data RBAC | menu_config vs sidebar / 1 role | H | M | Deprecate menu_config |
| R-03 | Submit bypass | Session submit_risks | H | M | RBAC-only gate |
| D-03 | Import corrupt | Bulk import | H | M | Dry-run + restrict role |
| W-02 | RC state misleading | Submitted vs Level1 | M | M | Normalize enum/UI |
| C-04 | Audit fragmented | Nhiều log tables | M | M | Central export |
| C-05 | Report scope unproven | Chưa test export | M | M | Report test matrix |
| C-03 | Audit module partial | 2 reports only documented | M | M | Verify compliance API |

---

## 7. Khuyến nghị theo roadmap (align tài liệu §8.4)

| Phase | Hành động | Giảm risk |
|-------|-----------|-----------|
| **P0** | `RBAC_COMPAT_MODE=false`, `VRM_COMPAT_MODE=false` on prod; `vrm_precutover_validate.php` = 0 legacy | R-01, W-01, W-04, C-01 |
| **P0** | Chính sách + enforce single scoring path | D-01, C-02 |
| **P1** | Submit + API chỉ RBAC; audit `view-all-risks.php` | R-03, R-04 |
| **P1** | Deprecate/sync `menu_config.php`; CI `rbac_sidebar_test.php` | R-05, C-08 |
| **P2** | Central audit export; report scope test pack | C-04, C-05 |
| **P2** | Review cycle status cleanup | W-02 |

---

## Tài liệu liên quan

- [TỔNG QUAN TÍNH NĂNG HỆ THỐNG](./TONG_QUAN_TINH_NANG_HE_THONG.md)
- [ISO27001_MAPPING.md](./ISO27001_MAPPING.md)
- [SYSTEM_DIAGRAMS.md](./SYSTEM_DIAGRAMS.md)

---

*Đánh giá dựa trên phân tích code tĩnh; Likelihood trên prod phụ thuộc cấu hình thực tế (đặc biệt compat flags) — **cần xác minh** trước khi chốt risk register.*
