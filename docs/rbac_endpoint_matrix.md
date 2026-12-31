# RBAC endpoint matrix (mBrisk / SimpleRisk fork)

**Base path:** `code-mbrisk/` (PHP application root).

**Policy:** APIs use **`api_rbac_require`** / **`api_rbac_require_any`** / **`api_guard_*`** / **`api_v2_check_permission`** (terminating, JSON **401** unauthenticated / **403** forbidden). **`api_rbac_can`** is for **non-gating** business branching only (e.g. “show extra column”, multi-type switches).

**`check_permission()` (pages + shared helpers):** As of the latest hardening, `includes/permissions.php::check_permission` is **RBAC-only** (no `$_SESSION[$permission]` bit fallback). It still gates **HTML** flows (`enforce_permission`, `display.php`, etc.) — not JSON `api_rbac_*` helpers.

**Standard JSON errors** (`includes/api_rbac.php`):

| HTTP | `error` field | When |
|------|----------------|------|
| 401 | `unauthorized` | `api_rbac_user_id() <= 0` on `api_rbac_require` / `api_rbac_unauthorized` / `api_guard_authenticated` |
| 403 | `forbidden` | Missing module permission or scope denial (`api_rbac_forbidden`, `api_guard_*`) |

---

## Legend

| Tag | Meaning |
|-----|---------|
| **A** | **TERMINATING** — `api_v2_check_permission`, `api_rbac_require`, or `api_guard_*` exits on failure |
| **B** | Branching / UI — `api_rbac_can`, `check_permission` for conditional HTML, or handler not fully migrated |
| **C** | Missing audit / extras / VRM session paths still under review |

---

## 1. Inventory — `check_permission(` (real calls, not `api_v2_*` name)

| File | Surface | Notes | Class |
|------|---------|-------|-------|
| `includes/permissions.php` | Core | Definition; `enforce_permission` / `has_permission` | — |
| `includes/display.php` | UI | Sidebar / widgets | **B** |
| `compliance/testing.php` | Page | Uses **`api_rbac_can('riskmanagement')`** (via `includes/compliance.php` loading `api_rbac.php`) | **B** |
| `includes/rbac_authorization.php` | `rbac_page_can` | Delegates to `check_permission` (now RBAC-only) | **B** |

**Removed from API-critical shared libs (now `api_rbac_can` / no `check_permission` call):**

- `includes/assets.php` — junction helpers use **`api_rbac_can`**
- `includes/compliance.php` — display uses **`api_rbac_can`**
- `includes/review_cycles.php` — **`api_rbac_can`** for cycle create/approve (returns structured errors, not JSON exit)
- `includes/api.php` — **no** `check_permission(`; governance documents + exceptions + asset group APIs use **`api_rbac_require`**
- `vrm/includes/vrm_api_bootstrap.php` — admin bootstrap: **`api_rbac_is_system_admin`**, JSON **401/403** with `error` keys

**Extras:** `extras/**` — **not present** in this workspace; audit when vendored.

---

## 2. Auth type — high-traffic JSON handlers (`includes/api.php`)

| Handler / area | Auth type | Notes |
|----------------|------------|-------|
| `get_exceptions_as_treegrid_api`, `get_exception_api`, `get_exception_for_display_api` | **TERMINATING** | `api_rbac_require('governance')` + `api_rbac_require('view_exception')` |
| `create_exception_api`, `update_exception_api`, `approve_exception_api`, `delete_exception_api`, `batch_delete_exception_api`, `get_exceptions_audit_log_api` | **TERMINATING** | Module keys: `create_exception`, `update_exception`, `approve_exception`, `delete_exception`, `view_exception` |
| `create_document_api`, `update_document_api`, `delete_document_api` | **TERMINATING** | `governance` + `add_documentation` / `modify_documentation` / `delete_documentation` |
| `get_asset_options`, `asset_group_tree`, `asset_group_info`, `asset_group_create`, `asset_group_update`, `asset_group_delete` | **TERMINATING** | `api_rbac_require('asset', …)` |
| `my_open_risk_datatable` | **TERMINATING** | `api_rbac_require('riskmanagement', …)` |
| `getReviewRisksDatatableResponse`, `getReviewsWithDateIssuesDatatableResponse`, `fixReviewDateFormat` | **TERMINATING** | Early `api_rbac_require('riskmanagement', …)` |
| `getMyManagementReviewsDatatableResponse`, `getMyReviewRisksDatatableResponse` | **TERMINATING** | Early deny via `api_rbac_can_access_my_risk_views()` → `api_rbac_forbidden` (no empty-table bypass) |
| `getMyPlanMitigationsDatatableResponse` | **TERMINATING** | Same “my views” gate; removed silent empty `data` on denial |
| `getTagOptionsOfType`, `getTagOptionsOfTypes` | **TERMINATING** | `api_rbac_require` / `api_rbac_require_any` + `api_rbac_forbidden` when extras disabled |
| `getMitigationControlsDatatable` | **TERMINATING** | Compound view path unchanged; denial → `api_rbac_forbidden` (403) instead of 400 empty branch |
| `get_asset_group_options`, `get_asset_group_options_by_control` | **TERMINATING** | `api_rbac_require_any([…])` |
| `asset_group_remove_asset`, `create_asset_api`, `delete_asset_api` | **TERMINATING** | `api_rbac_require('asset', …)` |
| Exception “approved” flag in create/update body | **BUSINESS** | `api_rbac_can('approve_exception')` (non-terminating boolean) |
| `get_my_risks_for_review` / `get_my_risks_for_mitigation` SQL (`:is_admin`) | **BUSINESS** | `api_rbac_can('admin')` bound for row scope, not handler gate |
| `getMitigationControlsDatatable` bootstrap | **BUSINESS** | `api_rbac_can('riskmanagement')` OR `check_access_for_risk` before `api_rbac_forbidden` |
| Dynamic risk form column visibility | **BUSINESS** | `api_rbac_can('riskmanagement')` for “view other users” style branching |

---

## 3. API v2 router (`api/v2/index.php`)

| Metric | Value |
|--------|------:|
| Registered routes | **208** |

Native v2 modules: **`api_v2_check_permission`** → **401** if no uid, else **`api_rbac_require`** (403). Unchanged contract.

---

## 4. Quantitative snapshot (`includes/api.php`) — 2026-05-20 pass

| Pattern | Count |
|---------|------:|
| `api_guard_*` | 69 |
| `api_rbac_require(` | 75 |
| `api_rbac_require_any(` | 4 |
| `api_rbac_can(` | **5** (business-only; see §2) |

**`api_rbac_require_any`** lives in `includes/api_rbac.php` (OR-permission gate, still terminating **401/403**).

Prior baseline in this doc listed **`api_rbac_can` ~51** in `api.php`; this pass converted **AUTH / MIXED** gates to **`api_rbac_require` / `api_rbac_forbidden` / `api_rbac_require_any`** and removed silent empty datatable branches where they were the only denial path.

---

## 5. Coverage estimate

| Bucket | Estimate |
|--------|----------|
| Native `/api/v2/*` leaf handlers | **~95%+ TERMINATING** |
| `includes/api.php` `*_api` / `*Response` handlers touched this pass | **TERMINATING** at top for listed areas; **`api_rbac_can` down to 5** — grep to confirm on future edits |
| `api_rbac_can` “misuse” (sole gate on a JSON handler) | **0** remaining in `api.php` per manual review of current `api_rbac_can(` sites (all non-gating); re-verify in CI after merges |

**CI suggestion:** fail if a `function *_api()` body’s first 12 lines contain `json_response` but no `api_rbac_require` / `api_guard_` / `api_v2_check_permission`.

---

## 6. Permission alias map (`includes/api_rbac.php`)

| Shorthand | RBAC module key |
|-----------|-----------------|
| `view` | `viewrisks` |
| `modify` | `updaterisks` |
| `modify_risks` | `updaterisks` |
| `submit` | `submit_risks` |
| `admin` | `rbac_sidebar_is_system_admin` |

---

## 7. Files touched (this hardening pass)

- `code-mbrisk/includes/permissions.php` — `check_permission` RBAC-only, no session-bit fallback
- `code-mbrisk/includes/api_rbac.php` — `api_rbac_unauthorized`, `api_rbac_require` → 401 if anonymous; `error: forbidden` lowercase
- `code-mbrisk/includes/api_rbac_guards.php` — unauthenticated → **`api_rbac_unauthorized`**
- `code-mbrisk/includes/assets.php` — `api_rbac.php` + **`api_rbac_can`** instead of `check_permission`
- `code-mbrisk/includes/compliance.php` — `api_rbac.php` + **`api_rbac_can`**
- `code-mbrisk/includes/review_cycles.php` — `api_rbac.php` + **`api_rbac_can`**
- `code-mbrisk/includes/api.php` — governance/compliance/datatables, tag options, asset group options, mitigation controls denial, external asset APIs → **`api_rbac_require` / `api_rbac_require_any` / `api_rbac_forbidden`**
- `code-mbrisk/includes/api_rbac.php` — **`api_rbac_require_any`** for OR-permission JSON gates
- `code-mbrisk/vrm/includes/vrm_api_bootstrap.php` — RBAC admin gate + standardized JSON; `vrm_api_json_bootstrap` **401** via `api_rbac_unauthorized`
- `code-mbrisk/compliance/testing.php` — **`api_rbac_can`**

---

## 8. Verification commands

```bash
grep -R "check_permission(" code-mbrisk/includes/api.php
grep -R "has_permission(" code-mbrisk/includes/api.php
grep -R "check_permission(" code-mbrisk/includes/assets.php code-mbrisk/includes/compliance.php code-mbrisk/includes/review_cycles.php
```

---

*Regenerate counts after further edits (`rg -c 'api_rbac_can\\(' code-mbrisk/includes/api.php`).*
