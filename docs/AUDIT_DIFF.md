# Báo cáo DIFF RISK — Audit nội bộ GRC mbrisk

**Vai trò:** Security Architect + ISO 27001 Auditor  
**Lần trước:** [GRC_SYSTEM_RISK_ASSESSMENT.md](./GRC_SYSTEM_RISK_ASSESSMENT.md) (2026-05, phân tích tổng quan)  
**Lần này:** Source code `code-mbrisk/` + [TECHNICAL_RISK_ASSESSMENT.md](./TECHNICAL_RISK_ASSESSMENT.md) (2026-05, root cause file/line/function)  
**Phương pháp:** So sánh register lần trước với đọc code hiện tại; không suy đoán ngoài repo.

**Mục đích sử dụng:** Clause 9.2 (internal audit) · Clause 9.3 (management review) · Remediation tracking

---

# 🔴 PHẦN 1 — TÓM TẮT THAY ĐỔI

| Chỉ số | Lần trước | Lần này |
|--------|----------|--------|
| **Số P0** | 5 (R-01, dual score, VRM, menu, submit) | 6 nhánh code (scope, RC approve, RC view, VRM code path, dual score, dual scope SQL) |
| **Root cause** | Function/file, không line | File + **line** + function (đã verify trên `main`) |
| **Tổng risk ID** | 29 (R/D/W/C) | 29 giữ nguyên + **8 risk mới** (T-01…T-08) |
| **Risk mới** | — | 8 (dual scope SQL, RC view tách, `has_permission`, CENTER_DIRECTOR scope, View All đã audit, debug log, gate≠data, GLOBAL `1=1`) |
| **Risk fix (evidence code/config)** | — | **1 partial:** VRM compat **tắt bằng env** (`.env` L19); **0** fix bằng xóa code path |
| **Risk giữ nguyên mức** | — | 24 |
| **Risk thay đổi mức/ưu tiên** | — | 6 (xem §6) |

**Ghi chú triển khai (từ repo, không suy đoán prod):**

- `code-mbrisk/includes/config.php` L36: `RBAC_COMPAT_MODE` default **`true`** nếu env không set.
- `.env` (workspace) L21: `RBAC_COMPAT_MODE=true` → R-01, W-01, RC view/approve compat **vẫn active** tại config này.
- `.env` L19: `VRM_COMPAT_MODE=false` → nhánh compat VRM **không chạy** khi env được load (`vrm_compat_mode_enabled()` → false).

---

# 🔵 PHẦN 2 — DIFF TABLE (TOÀN BỘ RISK)

| ID | Risk | Trạng thái | Lần trước (Impact/L/P) | Lần này (Impact/L/P) | Ghi chú |
|----|------|------------|------------------------|----------------------|---------|
| **R-01** | Scope leakage — `RBAC_COMPAT_MODE` + owner OR | Unchanged | H / H / P0 | H / H / P0 | `config.php` L30–37; `get_risk_scope_filter()` L1972–2045 |
| **R-02** | Legacy admin bypass | Unchanged | M / M / — | M / M / — | `check_permission()` L120–122; `get_risk_scope_filter()` L1976–1977 |
| **R-03** | Submit risk — session `submit_risks` | Decreased | M / **H** / P0 | M / M / P1 | `management/index.php` L11–17; `api.php` L3749 |
| **R-04** | View All — scope viewer | Increased (clarity) | M / M / —; **cần xác minh** | M / M / P1 | `view-all-risks.php` L12–16; `reporting_viewer.php` L82 `build_scope_condition()` |
| **R-05** | `menu_config` ≠ `sidebar` | Decreased | **H** / M / P0 | M / M / P2 | `menu_rbac.php` `get_menu_for_user()` — không gọi từ `sidebar.php` |
| **R-06** | API permission drift (3 stack) | Unchanged | M / M / — | M / M / — | `api_rbac.php` + `api.php` L87 vs L3749 |
| **R-07** | GLOBAL_ADMIN approve all L1/L2 | Unchanged | M / M / — | M / M / — | `can_approve_level_*` + admin |
| **R-08** | `is_admin()` type coercion | Unchanged | L / L / — | L / L / — | — |
| **D-01** | Dual risk scoring path | Unchanged | H / H / P0 | H / H / P0 | `recalculate_current_risk_and_residual_risk_new()` L5307–5314 |
| **D-02** | Inherent vs current UI | Unchanged | M / M / — | M / M / — | — |
| **D-03** | Import bulk mapping | Unchanged | M / M / — | M / M / P1 | `api/import_risks.php` L76–84 |
| **D-04** | Bulk delete | Unchanged | L / L / — | L / L / — | — |
| **D-05** | `risk_code` integrity | Unchanged | M / M / — | M / M / — | Handler import **cần xác minh** |
| **D-06** | Scoring history | Unchanged | M / M / — | M / M / — | **cần xác minh** |
| **W-01** | RC approve bypass compat | Unchanged | H / H / P0 | H / H / P0 | `rbac_can_approve_cycle()` L1866–1876 |
| **W-02** | RC state enum misleading | Unchanged | M / M / — | M / M / P2 | `get_valid_cycle_transitions()` |
| **W-03** | RC no REST API | Unchanged | L / L / — | L / L / — | Monolith `review_cycles.php` |
| **W-04** | VRM approve/access compat | **Fixed (config)** | H / H / P0 | H / L* / P0† | *L giảm **nếu** `VRM_COMPAT_MODE=false` loaded; †code path còn |
| **W-05** | VRM vs enterprise risk | Unchanged | M / M / — | M / M / — | Schema tách |
| **W-06** | Exception approve scope | Unchanged | M / M / — | M / M / — | **cần xác minh** |
| **W-07** | Management review evidence | Unchanged | M / M / — | M / M / — | **cần xác minh** |
| **C-01** | SoD ISO (A.5.3) | Unchanged | H / H / P0 | H / H / P0 | Phụ thuộc `RBAC_COMPAT_MODE=true` |
| **C-02** | Risk assessment 6.1.2 | Unchanged | H / H / P0 | H / H / P0 | = D-01 |
| **C-03** | Internal audit tooling 9.2 | Unchanged | M / M / — | M / M / — | — |
| **C-04** | Audit evidence phân mảnh | Unchanged | M / M / — | M / M / P2 | — |
| **C-05** | Report scope chưa chứng minh | Increased (clarity) | M / M / — | M / M / P1 | Đã có 2 hàm scope khác nhau |
| **C-06** | Supplier risk tách module | Unchanged | M / M / — | M / M / — | — |
| **C-07** | Policy doc version | Unchanged | M / M / — | M / M / — | **cần xác minh** |
| **C-08** | Extras license ≠ prod | Unchanged | M / M / — | M / M / P2 | — |
| **T-01** | RC **view** bypass (tách W-01) | **New** | — | H / H / P0 | `review_cycle_user_can_view()` L2715–2724 |
| **T-02** | Dual scope SQL (API vs View All) | **New** | — | H / M / **P0** | `get_risk_scope_filter()` vs `build_scope_condition()` L310–316 |
| **T-03** | `has_permission()` session-only | **New** | — | H / H (compat) / P1 | `has_permission()` L239–241 |
| **T-04** | CENTER_DIRECTOR chỉ `center_id` | **New** | — | M / M / — | `get_risk_scope_filter()` L2011–2014 |
| **T-05** | View All gate ≠ data scope fn | **New** | — | M / M / P1 | `view-all-risks.php` L12 vs `reporting_viewer.php` L82 |
| **T-06** | Debug `error_log` PII/scope | **New** | — | M / M / P1 | `reporting_viewer.php` L76–90 |
| **T-07** | GLOBAL scope `1=1` | **New** | (nhắc R-07) | M / M / — | `get_risk_scope_filter()` L2007–2008; `build_scope_condition()` L325–327 |
| **T-08** | `build_legacy_scope_condition` fallback | **New** | — | M / M / — | `rbac_scope.php` L314–316, L378+ |

---

# 🟠 PHẦN 3 — RISK MỚI

Chỉ risk phát hiện từ đọc code lần này (không có trong GRC register chi tiết).

| ID mới | Risk | Root Cause (file + line + function) | Impact / Likelihood |
|--------|------|-------------------------------------|---------------------|
| **T-01** | Xem Review Cycle ngoài scope (compat) | `code-mbrisk/includes/review_cycles.php` L2715–2724 — `review_cycle_user_can_view()` — `RBAC_COMPAT_MODE && has_permission('review_cycle_approve')` | H / H (khi `RBAC_COMPAT_MODE=true`) |
| **T-02** | Hai pipeline scope SQL — cùng user khác tập risk | `permissions.php` L1969–2060 — `get_risk_scope_filter()`; `reporting_viewer.php` L82 — `build_scope_condition()`; `rbac_scope.php` L310–316 — `build_scope_condition()` / `build_legacy_scope_condition()` | H / M |
| **T-03** | Approve/view RC chỉ cần session bit | `permissions.php` L239–241 — `has_permission()`; gọi từ `review_cycles.php` L1867, L2716 | H / H (compat on) |
| **T-04** | CENTER_DIRECTOR không filter `team_id` trong API scope | `permissions.php` L2011–2020 — `get_risk_scope_filter()` — chỉ `center_ids` cho `CENTER_DIRECTOR`; team chỉ `DEPARTMENT_HEAD`/`COORDINATOR` | M / M |
| **T-05** | View All: menu gate khác hàm lọc dữ liệu | `reports/view-all-risks.php` L12 — `can_show_sidebar_menu()`; `reporting_viewer.php` L82 — `build_scope_condition()` | M / M |
| **T-06** | Lộ PII/scope trong server log | `reporting_viewer.php` L76–84, L90 — `error_log()` user id, assignments, SQL scope | M / M |
| **T-07** | GLOBAL_ADMIN / GLOBAL → toàn bộ risk | `permissions.php` L2007–2008 — `get_risk_scope_filter()`; `rbac_scope.php` L325–327 — `build_scope_condition()` | M / M (gán nhầm role) |
| **T-08** | User không assignment → legacy team scope (View All) | `rbac_scope.php` L314–316 — `build_scope_condition()` → `build_legacy_scope_condition()` L378+ | M / M |

---

# 🟡 PHẦN 4 — RISK ĐÃ FIX

Chỉ mark **Fixed** khi có evidence trong repo.

| Risk | Evidence fix | Kết luận |
|------|--------------|----------|
| **W-04 / VRM session compat bypass** | `.env` L19: `VRM_COMPAT_MODE=false`. `config.php` L41–44 đọc env → `define('VRM_COMPAT_MODE', false)`. `vrm/includes/vrm_compat.php` L14–17 `vrm_compat_mode_enabled()` return `(bool) VRM_COMPAT_MODE`. Nhánh `vrm/includes/vrm_ui_access.php` L44–49, L65–67 bọc `if (vrm_compat_mode_enabled())` → **không thực thi** khi flag false. | **Fixed tại mức cấu hình** (compat VRM tắt). Code path vẫn tồn tại — cần regression nếu ai bật lại env. |
| **R-01, W-01, T-01, T-03, C-01** | `.env` L21: `RBAC_COMPAT_MODE=true`. `config.php` L36 default `true`. `review_cycles.php` L1866–1876, L2715–2724 vẫn present. | **Không Fixed** |
| **D-01, T-02** | `functions.php` L5307–5314 dual branch; hai hàm scope vẫn tách | **Không Fixed** |
| **R-03 Submit session** | `management/index.php` L11–17; `api.php` L3749 unchanged | **Không Fixed** |

*Không có commit trong phạm vi so sánh này xóa hẳn code path compat (grep `RBAC_COMPAT_MODE=false` trong `code-mbrisk/` → 0 kết quả hardcode).*

---

# 🔴 PHẦN 5 — P0 COMPARISON

| # | Lần trước (GRC P0 summary) | Lần này (code-level P0) |
|---|---------------------------|-------------------------|
| 1 | R-01 Scope leakage — `RBAC_COMPAT_MODE` default true | **Giữ** — `config.php` L30–37; `get_risk_scope_filter()` L1972–2045 |
| 2 | R-02 Dual scoring — báo cáo không nhất quán | **Giữ** — `recalculate_current_risk_and_residual_risk_new()` L5307–5314 |
| 3 | R-03 VRM compat — không qua `rbac_assignments` | **Code path còn**; **config workspace: VRM compat OFF** (`.env` L19) — giảm exposure VRM, **không** đóng P0 enterprise RBAC |
| 4 | R-04 Menu `menu_config` ≠ UI `sidebar` | **Hạ khỏi top P0** → P2 (audit doc/test, không phải data leak trực tiếp) |
| 5 | R-05 Submit session vs RBAC | **Hạ P0 → P1** — evidence `management/index.php` L11–17 |
| — | *(không có)* | **Mới P0:** RC approve — `rbac_can_approve_cycle()` L1866–1876 |
| — | *(gộp W-01)* | **Mới P0:** RC view — `review_cycle_user_can_view()` L2715–2724 |
| — | *(không có)* | **Mới P0:** Dual scope SQL — `get_risk_scope_filter()` vs `build_scope_condition()` |

**Thay đổi bản chất:**

- **Tách** Review Cycle: approve (W-01) và **view** (T-01) thành 2 P0 riêng — cùng pattern `has_permission()` session-only.
- **P0 mới critical:** T-02 — cùng user, API và View All có thể trả về tập risk khác nhau.
- **VRM:** Trạng thái phụ thuộc env; không coi là “fixed in code” cho toàn ISMS.

---

# 🟣 PHẦN 6 — RISK THAY ĐỔI MỨC ĐỘ

| Risk | Lần trước | Lần này | Hướng | Lý do (evidence) |
|------|-----------|---------|-------|------------------|
| R-05 menu_config | H / M / P0 | M / M / P2 | Giảm ưu tiên | Không render sidebar; chỉ test integration |
| R-03 Submit | M / **H** / P0 | M / M / P1 | Giảm P | Cùng code path; xếp hạng lại sau P0 compat |
| R-04 View All | M / M; scope **chưa audit** | M / M / P1 | Tăng **độ chắc** | Đã đọc `reporting_viewer.php` L74–88 — không còn “cần xác minh” |
| C-05 Report scope | M / M | M / M / P1 | Tăng **độ chắc** | T-02 chứng minh 2 hàm scope |
| W-04 VRM compat | H / H / P0 | H / L† / P0‡ | Giảm L† (config) | †`.env` `VRM_COMPAT_MODE=false`; ‡code vẫn P0 nếu bật compat |
| T-02 Dual scope | — | H / M / P0 | **Mới** | Phát hiện từ `reporting_viewer.php` + `rbac_scope.php` |
| W-01 RC approve | H / H / P0 | H / H / P0 | → | Thêm line + `has_permission()` L239–241 |

---

# 🟢 PHẦN 7 — KHUYẾN NGHỊ UPDATE RISK REGISTER

| Action | Priority |
|--------|----------|
| Đưa **T-01, T-02, T-03** vào risk register chính; link file/line như [TECHNICAL_RISK_ASSESSMENT.md](./TECHNICAL_RISK_ASSESSMENT.md) | P0 |
| Xác nhận prod: `getenv('RBAC_COMPAT_MODE')` và `getenv('VRM_COMPAT_MODE')` (không chỉ `.env` dev) | P0 |
| Sau migration approver: xóa/guard `review_cycles.php` L1866–1876, L2715–2724 | P0 |
| Hợp nhất `get_risk_scope_filter()` và `build_scope_condition()` (wrapper một chỗ) | P0 |
| Chính sách + enforce một nhánh `recalculate_current_risk_and_residual_risk_new()` L5307–5314 | P0 |
| Submit: thay `$_SESSION["submit_risks"]` bằng `rbac_user_has_module_permission('submit_risks')` tại `management/index.php` L11–17, `api.php` L3749 | P1 |
| Gỡ `error_log` debug `reporting_viewer.php` L76–90 trên prod | P1 |
| CI scope regression: API (`get_risk_scope_filter`) vs View All (`build_scope_condition`) cùng user | P1 |
| Deprecate `get_menu_for_user()` cho compliance audit; dùng `scripts/rbac_sidebar_test.php` | P2 |
| Central audit export (multi-table) | P2 |

---

## Mapping tài liệu

| Lớp | File |
|-----|------|
| Audit trước | [GRC_SYSTEM_RISK_ASSESSMENT.md](./GRC_SYSTEM_RISK_ASSESSMENT.md) |
| Audit hiện tại (code) | [TECHNICAL_RISK_ASSESSMENT.md](./TECHNICAL_RISK_ASSESSMENT.md) |
| Diff (file này) | `AUDIT_DIFF.md` |
| Tổng quan hệ thống | [TONG_QUAN_TINH_NANG_HE_THONG.md](./TONG_QUAN_TINH_NANG_HE_THONG.md) |

---

*Cập nhật: 2026-05-20. Likelihood trên production = f(env thực tế). Không đánh dấu Fixed cho RBAC/RC/scoring cho đến khi code path gỡ hoặc `RBAC_COMPAT_MODE=false` được chứng minh trên môi trường audit.*
