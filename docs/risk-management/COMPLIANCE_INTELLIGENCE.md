# Compliance Intelligence (P5)

ISMS layer on P4: Statement of Applicability, control gaps, evidence, audit readiness, continuous monitoring.

Modules:

| File | Role |
|------|------|
| `ce_compliance_intelligence.php` | SoA, gaps, audit score, alerts, audit advice |
| `ce_control_evidence.php` | Evidence persistence + expiration |
| `ce_iso_control_library.php` | Extended with `maps_to_risk_categories`, `evidence_required` |

## 1. Statement of Applicability

Per risk via `get_risk_scores()['SoA']`:

- **Applicable** if P4 `control_recommendations`, risk category maps to ISO control, or control implemented
- **Implemented** if framework control maps to ISO ref in `controls.current`
- **Effectiveness** from CE / learned CE

## 2. Control gaps

`control_gaps[]` — recommended/applicable ISO controls not implemented.

## 3. Evidence

Table `ce_control_evidence` (lazy-created):

| Column | Purpose |
|--------|---------|
| risk_id | Optional scope |
| iso_control_ref | e.g. A.8.16 |
| evidence_type | log, policy_document, … |
| last_updated / expires_at | Freshness |
| status | valid \| expired \| missing |

Helpers: `ce_evidence_load_for_risk()`, `ce_evidence_save()`.

## 4. Audit readiness

`audit_readiness` (does not replace CE `audit` trace):

```
score = 40% × coverage + 30% × effectiveness + 30% × evidence_validity
```

Levels: `ready` (≥80), `partial`, `developing`, `not_ready`.

## 5. Continuous monitoring

`compliance_alerts[]`: expired/missing evidence, missing controls, risk trend increasing, control without evidence.

## 6. API

Added to `get_risk_scores()` and `api`:

- `SoA`, `control_gaps`, `evidence`
- `audit_readiness` (P5; CE layers remain in `audit`)
- `compliance_alerts`, `audit_advice`
- `compliance` — grouped payload

Portfolio: `ce_compliance_portfolio_summary($limit)`.

## 7. UI

`ce_mitigation_controls_ui.php`:

- `ce_render_compliance_dashboard_panel()`
- `ce_render_soa_panel()`
- `ce_render_evidence_tracker_panel()`

## 8. Tests

`tests/ce_compliance_intelligence_test.php` — cases P–T.

## 9. Backward compatibility

P4 fields unchanged. P5 runs inside `ce_compliance_enrich_scores()` after P4 in `ce_assistant_enrich_scores()`.
