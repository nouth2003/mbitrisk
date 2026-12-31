# Project Management Risk Module — RBAC & Security Audit

**Audit Date:** 2026-12-15
**Mode:** Read-only static review + read-only DB verification. No authentication/CSRF/HTTP requests executed; no permissions/config/users/sessions changed. No tests executed.

---

## 1. Security Architecture Summary

- **Unified RBAC:** `includes/rbac_unified.php` resolves permissions from `role_scopes` + `role_permissions` (unified enabled by default per comments) and supports system-admin bypass for scopes with `is_system_admin` or slug `GLOBAL_ADMIN` (`:292-298`, `:466-480`).
- **Object scope:** project resource arrays `{id, center_id, team_id}` (`api/v2/includes/projects.php:64-77`) are passed to `rbac_authorize(..., api_v2_project_resource($project), true)` on reviewed project-scoped API handlers; UI pages check `project.view` via `rbac_can()` and `project_in_user_scope()` (`includes/project_security.php:196-207`).
- **API v2 checks:** `api_v2_check_permission($permission)` (`api/v2/includes/api.php:52-64`) requires `api_rbac_user_id() > 0` and calls `api_rbac_require()`; handlers additionally call `rbac_authorize` with the project resource for object-level scope.
- **CSRF:** UI pages include `head.php` via `render_header_and_sidebar()`; `head.php:30 include_csrf_magic()` initializes csrf-magic. `includes/functions.php:23175-23231` configures `rewrite-js` and calls `csrf_init()`. Vendor csrf-magic defaults (`vendor/simplerisk/csrf-magic/csrf-magic.php:23-56`) have `defer=false`, `rewrite=true`: `csrf_init()` starts output buffering with `csrf_ob_handler` and immediately calls `csrf_check()`; the output handler injects a hidden `__csrf_magic` token into `method="post"` forms (`:122-150`) and `csrf_check()` validates POST tokens (`:165-190`, optional `CSRF-TOKEN` header). `includes/csrf.php` additionally exposes token helpers and falls back to `csrf_check(false)` for `__csrf_magic` (`:82-86`).
- **Session/API auth:** `is_session_authenticated()` (`includes/api.php:168-205`) starts/validates the session with `session_name('SimpleRisk')` and `samesite=Strict` cookie params, and calls `csrf_init()` when authenticated (`:200`). `api_v2_is_authenticated()` (`api/v2/includes/api.php:68-102`) accepts:
  - X-API-KEY only if `api_extra()` is enabled and `authenticate_key() !== false` (`:84-88`),
  - authenticated session (`is_session_authenticated()`, `:90-91`),
  - `check_system_token()` (`includes/services.php:569`),
  - questionnaire get token path returns false.
- **API actor identity:** `api_rbac_user_id()` returns `(int)($_SESSION['uid'] ?? 0)` (`includes/api_rbac.php:50-53`). Thus RBAC identity for API v2 comes from the PHP session uid; non-session API auth paths must establish that session uid to act as an RBAC principal. No `function authenticate_key` definition was found in reviewed source (API Extra file/path not present); `check_system_token()` reviewed does not visibly set `$_SESSION['uid']`. This is flagged for deployment verification (M-01), not confirmed as exploitable.
- **Sidebar visibility:** `includes/sidebar_visibility.php:147-149` gates `project_management` on `rbac_can($user_id, 'project.view')`; sidebar renders Project Management (`sidebar.php:289-297`) and Portfolio/security report links (`:320`), plus compliance assignments (`:279`).

---

## 2. Permission Inventory (Live DB)

Total permissions in `permissions`: **150**; `project.*` permissions: **27**.

| Group | Count | Permission keys (verified via live DB `SELECT key FROM permissions WHERE key LIKE 'project.%'`) |
|---|---:|---|
| Project core | 4 | `project.view`, `project.create`, `project.update`, `project.delete` |
| Assessment | 4 | `project.assessment.view`, `project.assessment.create`, `project.assessment.update`, `project.assessment.submit` |
| Finding | 6 | `project.finding.view`, `project.finding.create`, `project.finding.update`, `project.finding.assign`, `project.finding.close`, `project.finding.retest` |
| Security Gate | 5 | `project.security_gate.view`, `project.security_gate.evaluate`, `project.security_gate.review`, `project.security_gate.approve`, `project.security_gate.override` |
| Reconciliation | 3 | `project.reconciliation.view`, `project.reconciliation.review`, `project.reconciliation.apply` |
| Monitoring | 5 | `project.monitoring.view`, `project.monitoring.manage`, `project.monitoring.configure`, `project.monitoring.review`, `project.monitoring.reassess` |
| **Total** | **27** | 4 + 4 + 6 + 5 + 3 + 5 = 27 |

**Note:** Earlier planning summaries referenced “26” `project.*` permissions; the authoritative live query returned **27** keys (the Monitoring group contains 5 keys including `project.monitoring.configure`). Role-grant verification confirmed role 45 (`RISK_MANAGER`) holds all **27** `project.*` grants.

---

## 3. Role / User / Scope Grants (Live DB)

### 3.1 Roles and project permission grants
Query: `role_permissions` joined to `permissions` grouped by role for `project.%`, plus `roles` (`is_system_admin`).

| Role ID | Slug | `is_system_admin` | Total role_permissions | `project.*` grants |
|---:|---|---:|---:|---|
| 44 | GLOBAL_ADMIN | 1 | 118 | 0 explicit `project.*` rows; system-admin bypass (`rbac_unified_permission_set()` returns all permission keys when scope `is_system_admin=1`, `includes/rbac_unified.php:292-298`; `rbac_unified_is_system_admin()` at `:466-480`) |
| 45 | RISK_MANAGER | 0 | 59 | **All 27**: assessment view/create/update/submit; core view/create/update/delete; finding view/create/update/assign/close/retest; monitoring view/manage/configure/review/reassess; reconciliation view/review/apply; security_gate view/evaluate/review/approve/override |
| 47 | AUDITOR | 0 | 11 | **7**: `project.view`, `project.assessment.view`, `project.finding.view`, `project.monitoring.view`, `project.reconciliation.view`, `project.security_gate.evaluate`, `project.security_gate.view` |
| 52 | RISK_TEAM | 0 | 112 | **All 27** (same set as RISK_MANAGER) |
| Other roles | USER (48), TEAM_LEAD (49), CENTER_DIRECTOR (50), ASSET_OWNER (51), RISK_OWNER (54), risk_reviewer_l1 (56), risk_approver_l2 (57) | 0 (per roles query) | — | No `project.*` grants returned by the project-permission grant query |

Note: `roles` has no rows for legacy `user.role_id` values 1 and 21; unified RBAC uses `role_scopes` as shown below.

### 3.2 Live users and scopes
- `user.value=9`, username `admin`, legacy `role_id=1`: `role_scopes` row 40 → role 44 (`GLOBAL_ADMIN`), `scope_type='GLOBAL'`; additional scoped rows exist (e.g., role 49 TEAM, role 50 CENTER entries). Effective project access: all permission keys via system-admin bypass + GLOBAL resource scope.
- `user.value=101`, username `bacpn5`, legacy `role_id=21`: 46 `role_scopes` rows:
  - role 45 (`RISK_MANAGER`) `GLOBAL` (row 43, created 2026-05-22),
  - role 52 (`RISK_TEAM`) `GLOBAL` plus TEAM scopes including `center_id=1/team_id=1`, `center_id=1/team_id=2`, `center_id=1/team_id=3`, and many others.
- Live project 937: `center_id=1`, `team_id=2`, `project_owner=101`, `technical_owner=9`, `business_owner=0`. Both user 9 (GLOBAL admin) and user 101 (RISK_MANAGER GLOBAL + RISK_TEAM team 1/2) are in scope for project 937; user 101 is also the project owner.

### 3.3 RBAC behavior findings
- **Broad grants:** RISK_MANAGER and RISK_TEAM both have all 27 `project.*` permissions, including `project.delete`, `project.security_gate.approve`, `project.security_gate.override`, and `project.reconciliation.apply`. Least-privilege separation relies on service rules and role assignment discipline rather than permission separation. (M-03)
- **Positive controls observed in code:** Security Gate override requires explicit rationale, only from non-terminal states, rejects project owner/business owner as overrider (SoD), runs in a transaction with guarded update (`includes/security_gate.php:1283-1338`); gate reopen requires rationale and terminal state (`:1343-1380`); gate decisions use guarded updates/transactions in reviewed sections; `security_gate_decide` region reviewed for state guards/SoD.
- **Service-layer RBAC reliance:** Domain services (project_findings, finding_reconciliation, compliance_assignment, security_gate, security_monitoring) generally enforce object/state rules but rely on API/UI callers for RBAC permission checks; direct service invocation would bypass permission checks. API handlers reviewed enforce `api_v2_check_permission` + `rbac_authorize` per route; UI pages enforce page-level RBAC/scope.

---

## 4. UI and API Authorization Coverage

| Surface | Authorization evidence | Coverage / gaps |
|---|---|---|
| `projects/management.php` | `rbac_can($uid,'project.view')` gate (`:32-37`); action flags `project.create/update/delete` (`:39-41`); project scope via `project_list($uid,...)` and `project_in_user_scope` on delete (`:204`); lifecycle stripped on UI update (`:184`) | Page/action permissions present; UI-only lifecycle stripping bypassable via API (C-02); search limited to project id (M-04). |
| `projects/detail.php` | `project.view` gate (`:37-41`); `project_in_user_scope` (`:45-49`); risk actions gated on `project.update` (`:51-68`) | Actions invoke service functions that check project/risk scope (link risk-scope; unlink lacks risk-scope L-01); no other workflow UI. |
| `reports/security_posture.php` | `project.view` + `project_in_user_scope` (`:25-36`) | Read-only projection; project scope enforced; reporting service also scope-aware. |
| `reports/security_portfolio.php` | `project.view` gate (`:24-28`); report service scope filters; posture only if `security_report_project_authorized` (`:39-43`) | Read-only; scope enforced in service. |
| `compliance/assignments.php` | `compliance.view` gate (`:20-24`); create section only shown with `compliance.assign` (`:80`+) | UI actions delegate to compliance_assignment services which enforce lifecycle/role rules (e.g., reviewer-only finalize/reopen); tested? No. |
| API `/projects...` | `api_v2_check_permission('project.*')` + `rbac_authorize(api_rbac_user_id(), permission, api_v2_project_resource($project), true)` (`api/v2/includes/projects.php`) | Permission + object scope present; `PUT`/`POST` accept lifecycle_stage (C-02); delete unguarded by lifecycle (H-01). |
| API `/projects/{id}/risks...` | list/search/get `project.view`; create/link/unlink `project.update`; `api_v2_project_risk_context` scope auth (`api/v2/includes/project_risks.php`) | Service adds risk-scope check on link; unlink lacks it (L-01); link error suppressed (C-01). |
| API `/projects/{id}/findings...` | `project.finding.view/create/update/assign/retest/close` checks + finding context validates finding belongs to path project (`projects.php:596-617`) | Permission/scope coverage present; no UI; service RBAC relies on caller; unexecuted tests. |
| API `/compliance/assignments...` | compliance permission checks + assignment context (`api/v2/includes/compliance_assignments.php`) | Present; plus UI. |
| API `/reconciliations...` | `project.reconciliation.view/review/apply` + project-scope context (`api/v2/includes/reconciliations.php`) | Service additionally requires reviewer identity for apply; no UI. |
| API `/projects/{id}/security-gate...` | `project.security_gate.view/evaluate/review/approve/override` per handler + scope auth (`api/v2/includes/security_gates.php`) | Permissions/scope present; no UI; service SoD for override; gate unexercised. |
| API `/projects/{id}/security-monitoring...`, `/reassessments...` | `project.monitoring.view/manage/review/reassess` per handler + scope (`api/v2/includes/security_monitoring.php`) | Present; no UI; no scheduler; unexercised. |
| API `/reports/...` | report permissions reviewed in `api/v2/includes/reports.php`; report service scope filters | Read-only; no executed calls. |

---

## 5. CSRF, Session, and API Authentication Review

### 5.1 UI POST CSRF
- `projects/management.php:16`, `projects/detail.php:16`, `reports/security_posture.php:16`, `reports/security_portfolio.php` (calls header/sidebar) and `compliance/assignments.php:7` call `render_header_and_sidebar()` at top, which loads `sidebar.php`/`header.php`/`head.php`; `head.php:30` invokes `include_csrf_magic()`.
- `include_csrf_magic()` (`includes/functions.php:23175-23231`) configures csrf-magic and ends with `csrf_init()` (`:23231`). Since `$GLOBALS['csrf']['defer'] = false` default and `rewrite = true`, `csrf_init()` registers the output handler and calls `csrf_check()` on POST (`vendor/simplerisk/csrf-magic/csrf-magic.php:424-430`, `:165-190`). The output handler injects `<input type='hidden' name='__csrf_magic' value="...">` into every `method="post"` form (`:122-150`).
- **Observation:** `csrf_check()` executes during `render_header_and_sidebar()` at top of `projects/*` pages, before their POST action handlers run; generated forms receive injected tokens. Static review indicates CSRF protection is wired globally for UI POSTs (including AJAX via CSRF-TOKEN header support). No live request was made to verify token acceptance/rotation/session naming behavior.
- `includes/csrf.php` provides separate `csrf_token` helpers (`generate_csrf_token`, `validate_csrf_token`, `csrf_token_field`) used elsewhere; `validate_csrf_token` accepts session `csrf_token` or `__csrf_magic` via `csrf_check(false)` (`:52-86`).

### 5.2 API authentication / CSRF
- `api/v2/index.php:55` gates route registration behind `api_v2_is_authenticated()`. `is_session_authenticated()` calls `csrf_init()` when the session is authenticated (`includes/api.php:200`), so session-authenticated API POSTs execute `csrf_check()` (token required via `__csrf_magic`/CSRF-TOKEN header) before handlers; `GET` requests return true unaffected (`csrf_check` early return for non-POST).
- API-key path: only when `api_extra()` is enabled (setting `api` true/1) and `authenticate_key()` returns non-false (`api/v2/includes/api.php:71-88`). `authenticate_key()` definition was not located in the reviewed source tree; API Extra may be absent/disabled in this deployment. If enabled, non-cookie API-key calls bypass browser CSRF concerns but still must populate `$_SESSION['uid']` (or another identity hook) because `api_rbac_user_id()` reads only `$_SESSION['uid']` (`includes/api_rbac.php:50-53`). This linkage is unverified and flagged M-01.
- System token path: `check_system_token()` (`includes/services.php:569+`) checks `X-SYSTEM-TOKEN` against `system_tokens` table, deletes old tokens, and on match likely allows access; reviewed snippet does not show `$_SESSION['uid']` being set, so RBAC may fail closed if no session identity exists. Not tested.
- API response helpers (`api_v2_json_result`, `api_v2_check_permission`) return 401 when `api_rbac_user_id() <= 0`; 403 via `rbac_authorize`/`api_rbac_require_any` when permission/scope denied (logged via RLBAC denied logging).

### 5.3 Deployment/security hardening notes
- Session cookies use `samesite=Strict`, `httponly=true`, `secure` if HTTPS (`includes/api.php:179-191`).
- `add_security_headers()` is called by UI head/API bootstrap (`head.php:23`, `api/v2/index.php:48`), including `X-Frame-Options: DENY` (csrf-magic frame-breaker disabled for local/iframe previews per `csrf_startup()`).
- No secrets/tokens were printed or altered; DB credentials used only inside approved docker exec read-only commands.
- No live security testing (XSS, CSRF replay, auth bypass, privilege escalation, rate limiting, session fixation) was performed; findings are static/read-only only.

---

## 6. Audit Logging Review

- `audit_log` schema (`DESCRIBE`): no `object_id` column; columns `timestamp`, `risk_id` (int, indexed), `user_id`, `message`, `ip_address`, `user_agent`, `log_type`, `operation_id`, `field_name`, `old_value`, `new_value`, `lifecycle_stage`.
- Service audit IDs use synthetic offsets stored in `risk_id`: project (`project_id + 2000`, e.g., project 937 → 2937; 26 `project` rows live for 2937), findings (+3000), compliance assignments (+4000), reconciliations (+5000), gates (+6000), monitoring per id. All writes use `write_log(..., '<log_type>')`.
- Live audit counts: total 277,615; project 6,299; finding 947; compliance_assignment 1,160; finding_reconciliation 594; security_gate 1,645; security_monitoring 2,276. Historical audit activity exists for domains whose workflow tables are empty (consistent with prior phases/tests/manual usage), but current live workflow tables contain 0 rows for project security records.
- **L-03:** synthetic object IDs in `risk_id` collide conceptually with real risk IDs; all audit queries/reports must filter by `log_type`. No dedicated `object_type`/`object_id` columns exist.
- **Audit coverage:** project create/update/delete, risk link/unlink/create, assessment generation, findings actions, compliance assignment actions, reconciliation actions, gate actions, monitoring/reassessment actions write audit rows per service review. Failed/swallowed writes (e.g., project_risk_link exception) produce no audit entry while caller may report success (C-01); lifecycle bypass via generic project update logs only generic `project` update with no gate-specific audit (C-02).

---

## 7. Security Findings Mapping (RBAC/Security Focus)

| ID | Severity | Relevance to this report | Key evidence |
|---|---|---|---|
| C-01 | Critical | Project↔Risk integrity; link exceptions swallowed (`project_risk.php:202-210`) means silent authorization/write failure; live dangling rows | Live `project_risks` 2/2 dangling; migration 134 no FK risk_id |
| C-02 | Critical | Lifecycle bypass via `project.update` API (`project_security.php:345-353`, `api/v2/includes/projects.php:170-200`); UI strip only | Gate not authoritative; no gate UI; gates=0 |
| H-01 | High | `project.delete` permission (granted broadly) + service hard delete any lifecycle cascades security artifacts | `project_security.php:423-447`; API delete `projects.php:206-228`; FK CASCADE map; UI draft guard only |
| H-02 | High | Missing DB constraints undermine authorization/consistency boundaries; orphan mappings possible | FK map: no FKs on profile links/assessment-to-risks; limited FKs on findings/reconciliation |
| H-04 | High | Gate/monitoring API-only, no UI, no scheduling; RBAC permissions exist but no usable UI workflows; unexercised | UI coverage grep; routes `api/v2/index.php:336-405`; `includes/cron.php:11-19`; live zeros |
| H-06 | High | No executed security/RBAC/CSRF tests | All 12 test files mutate data; none executed |
| M-01 | Medium | API/session/CSRF/non-session auth integration unverified; `api_rbac_user_id()` session-only | `api/v2/includes/api.php:68-102`; `includes/api.php:168-205`; `includes/api_rbac.php:50-53`; no `authenticate_key` found |
| M-02 | Medium | Reconciliation validation uses `risks.project_id` and apply manual risk/CE change; no link verification; API-only | `finding_reconciliation.php:179-208,418-450` |
| M-03 | Medium | Broad all-27 `project.*` grants to RISK_MANAGER/RISK_TEAM incl delete/override/apply; SoD relies on service checks | Live role_permissions counts: 45 (27/59), 52 (27/112), 47 (7/11), 44 system admin bypass |
| M-04 | Medium | UX/search limitations: project search numeric id only; API-only workflows; sparse data | `projects/management.php:305`; `project_security.php:713-716`; UI grep |
| L-01 | Low | `project_risk_unlink()` lacks risk-scope check present on link | `project_risk.php:176` vs `:269-271` |
| L-02 | Low | Unwired repair helper `project_risk_repair_ce_context()` | `project_risk.php:519`; no callers |
| L-03 | Low | Audit synthetic IDs stored in `audit_log.risk_id`; no object_id column | `DESCRIBE audit_log`; live project audit `risk_id=2937` = 26 rows; log_type counts |

---

## 8. Unverifiable Security Areas

- No live authentication, authorization, CSRF, session-fixation, or API-key/system-token tests were executed.
- No verification of `authenticate_key()` / API Extra presence or behavior in deployment; no inspection of external reverse-proxy/nginx TLS/security header configuration (only application code reviewed).
- No runtime verification of RBAC denial paths, audit write behavior, concurrency/race conditions, or SoD edge cases (except static code reading of gate override/reopen and API scope checks).
- No testing of file upload handling (`upload_compliance_files`) for malware/content-type/size/access-control behavior; only the call sites and audit hooks were reviewed.
- No penetration/security scanning or database user privilege audit beyond the queries shown; no secrets audit.
- No tests executed; see `PROJECT_MANAGEMENT_RISK_TEST_RESULTS.md`.

**Security/RBAC verdict:** Permissions, object-scope checks, CSRF initialization, and audit hooks exist in the reviewed code, but the module is **NOT READY** due to Critical lifecycle/data-integrity failures, broad permission grants without UI operational containment, unverified auth/CSRF runtime behavior, and absence of executed security regression tests. Remediation recommendations are in `PROJECT_MANAGEMENT_RISK_REMEDIATION_ROADMAP.md`; no security fixes were applied in this audit.
