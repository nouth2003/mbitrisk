# MBITRisk — PHASE 9 IMPLEMENTATION REPORT

**Phase:** 9 — Portfolio & Security Reporting
**Date:** 2026-10-01

---

```
============================================================
PHASE 9 — PORTFOLIO & SECURITY REPORTING
FINAL IMPLEMENTATION REPORT
============================================================

PHASE 9 RESULT:
PASS WITH FINDINGS

REPORTING ARCHITECTURE:         PASS   (read-only projection; no parallel source of truth)
PORTFOLIO REPORT:               PASS   (executive aggregate, SQL-side)
PROJECT SECURITY POSTURE:       PASS   (consolidated read-only posture)
RISK REPORTING:                 PASS   (paginated, stored canonical scores)
CURRENT/TARGET RISK:            PASS   (inherent/current/target kept distinct)
RISK LEVEL REPORTING:           PASS   (risk_levels thresholds, consistent with Gate)
CONTROL / CE REPORTING:         PASS   (stored operating CE; never computes)
COMPLIANCE REPORTING:           PASS   (finalized-only semantics)
FINDING REPORTING:              PASS   (canonical project_findings)
RECONCILIATION REPORTING:       PASS   (terminal vs incomplete per Phase 6)
SECURITY GATE REPORTING:        PASS   (canonical states + failures by criterion)
MONITORING REPORTING:           PASS   (Phase 8 states + reassessment)
EXCEPTION REPORTING:            PASS   (valid/expired/pending)
RBAC:                           PASS   (project.view; no legacy authority)
OBJECT SCOPE:                   PASS   (SQL-side project scope filter)
CENTER/TEAM SCOPE:              PASS   (GLOBAL/CENTER/TEAM isolation tested)
API SECURITY:                   PASS   (allowlists, bound statements, no SQLi)
EXPORT SECURITY:                PASS   (CSV uses the same scoped query)
PERFORMANCE:                    PASS   (SQL-side aggregation; sub-second)
N+1 CHECK:                      PASS   (no get_risk_scores/compute_ce_pipeline in reporting)
MY_OPEN_RISK:                   PASS   (fast-path uses stored columns; investigated)
AUDIT:                          PASS   (reporting writes no audit entries)
DATA SAFETY:                    PASS   (exact-ID cleanup; read-only)
MIGRATION:                      NONE REQUIRED
SECURITY TESTS:                 PASS   (74 assertions, Groups A-Z + AA+)
PHASE 1 REGRESSION:             PASS
PHASE 2 REGRESSION:             PASS
PHASE 3 REGRESSION:             PASS
PHASE 4 REGRESSION:             PASS
PHASE 5 REGRESSION:             PASS
PHASE 5 HARDENING REGRESSION:   PASS
PHASE 6 REGRESSION:             PASS
PHASE 7 REGRESSION:             PASS
PHASE 8 REGRESSION:             PASS
CE REGRESSION:                  PASS
RBAC REGRESSION:                PASS
DOCUMENTATION:                  PASS
GIT DIFF:                       PASS   (only Phase 9 files + api/v2/index.php + sidebar.php)

------------------------------------------------------------
ARCHITECTURAL VERIFICATION
------------------------------------------------------------

Canonical Security Domains
        ↓
Reporting Query Layer (SQL-side aggregation)
        ↓
RBAC / Scope (project.view + project scope filter)
        ↓
Portfolio / Project Reporting
        ↓
UI / API / Export

VERIFIED: YES

------------------------------------------------------------
DOMAIN BOUNDARY VERIFICATION
------------------------------------------------------------

Reporting directly modifies Risk:             NO
Reporting directly modifies CE:               NO
Reporting directly modifies Compliance:       NO
Reporting directly modifies Findings:         NO
Reporting directly modifies Reconciliation:   NO
Reporting directly modifies Security Gate:    NO
Reporting directly modifies Monitoring:       NO
Reporting modifies Project lifecycle:         NO

Expected: ALL NO

------------------------------------------------------------
BASELINE
------------------------------------------------------------

Run #1: users=33 risks=598 projects=0 findings=0 audits=2 results=0 assignments=0 reconciliations=0 gates=0 evaluations=0 monitoring=0 snapshots=0 requests=0 triggers=0 files=4
Run #2: same — BASELINE RESTORED: YES

------------------------------------------------------------
FILES CHANGED
------------------------------------------------------------

- includes/security_reporting.php (new — read-only report service)
- api/v2/includes/reports.php (new — report API handlers)
- api/v2/index.php (routes + require)
- reports/security_portfolio.php (new — minimal UI page)
- sidebar.php (one My Reporting menu entry)
- tests/reporting_phase9_test.php (new)
- docs/architecture/phase9_discovery_report.md (new)
- docs/architecture/phase9_reporting.md (new)
- docs/architecture/phase9_readiness_audit.md (new)
- docs/phases/PHASE_9_IMPLEMENTATION_REPORT.md (this)

------------------------------------------------------------
MIGRATIONS
------------------------------------------------------------

NONE REQUIRED — reporting aggregates canonical tables only; no new tables.

------------------------------------------------------------
TESTS
------------------------------------------------------------

- tests/reporting_phase9_test.php — Groups A-Z + AA+ (74 assertions): portfolio access,
  RBAC, GLOBAL/CENTER/TEAM scope, project object scope, aggregation, risk report,
  current/target distinction, risk-level consistency, CE/compliance/finding/
  reconciliation/gate/monitoring/exception reports, project posture, filter
  validation, SQL-side sorting, pagination, export scope, no Risk/CE/Compliance/
  Finding/Reconciliation/Gate/Monitoring/Project mutation, N+1 code check,
  performance, date semantics, trend correctness, empty-state, unauthorized
  access/export, consistency, existing-report + my_open_risk regression. Two
  consecutive runs restore baseline.
- Full regression (Phase 1-8 + hardening + readiness + CE) — all PASS.

------------------------------------------------------------
PERFORMANCE
------------------------------------------------------------

- Portfolio: ~0.002s; project list: ~0.003s; project posture: ~0.01s; risk report: ~0.002s
  (fixture-scale). SQL-side aggregation; no N+1.
- my_open_risk: fast-path uses stored risk_scoring/risks.risk_score_current columns
  (0 get_risk_scores() per risk); measured fast-path query sub-second. Residual N+1
  risk in high/medium risk reports (unconditional SSOT bulk prefetch) documented —
  not changed (risk-calculation semantics preserved).

------------------------------------------------------------
FINDINGS
------------------------------------------------------------

Blocking:
none

Non-blocking:
1. Project names / risk subjects are encrypted; portfolio `search` filters by
   project id only (cannot LIKE-match encrypted text).
2. Gate "failures by criterion" tallies the latest evaluation criteria JSON
   (bounded; one evaluation row per gate).
3. Existing XLSX exports reuse their own cloned scoped query; Phase 9 adds CSV
   export on the report endpoints (same scoped SQL).

Policy gaps:
none (reporting aggregates existing canonical states; no business policy invented).

Technical debt:
- High/Medium risk report handlers (pre-existing) still call
  risk_calculation_prefetch_ssot_bulk unconditionally; noted for a future
  read-path optimisation, not changed in Phase 9 (semantics preserved).

------------------------------------------------------------
PHASE 10 IMPLEMENTATION GATE
------------------------------------------------------------

READY WITH FINDINGS

BLOCKERS:
none

NON-BLOCKING FINDINGS:
- encrypted-text search limitation, gate criterion-failure tally scope, existing
  XLSX export duplication, high/medium SSOT prefetch (documented above)
```