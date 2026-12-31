# ADR-001: Risk ID Canonicalization (1:1 Identity)

**Status:** Accepted (Phase 7 — final)  
**Date:** 2026-07-07  
**Deciders:** mbrisk engineering  

## Context

Historically, SimpleRisk exposed a **display risk ID** that differed from the internal `risks.id` by a fixed offset of **+1000**. URLs, APIs, audit logs, and cache keys often carried the encoded value (e.g. internal `1` appeared as `1001`).

This caused:

- Ambiguity when parsing input (`5447` vs `4447` after subtracting 1000)
- Duplicate cache keys and dual lookup paths
- Extra transformation overhead on every read/write
- Regression risk whenever new code assumed “ID = ID”

## Decision

**Risk IDs are canonical and identical everywhere:**

| Layer        | Rule                                      |
| ------------ | ----------------------------------------- |
| Input        | Strict positive integer (`risks.id`)      |
| Processing   | Identity mapping (no transform)           |
| Database     | `risk_id` stores `risks.id`               |
| API          | `risk_id` must match `risks.id` exactly   |
| Cache        | Single key per risk (`risk:{id}`)         |

**We explicitly reject:**

- Offset arithmetic (`id + 1000`, `id - 1000`)
- Legacy fallback parsing
- Auto-correction of ambiguous IDs

## Rationale

1. **Simplicity** — one mental model: ID = ID  
2. **Correctness** — no disambiguation heuristics  
3. **Performance** — zero transform overhead  
4. **Security** — predictable API contract, easier auditing  

## Consequences

### Positive

- Cleaner codebase (`includes/risk_id_helper.php` is the single source of truth)
- CI blocks offset reintroduction (`scripts/check_risk_id_offset.sh`)
- Immutable regression tests (`tests/risk_id_invariant_test.php`)

### Negative (accepted)

- **Breaking change** for clients still sending offset-encoded IDs (`?id=1001` no longer maps to risk `1`)
- One-time audit_log normalization was required (`scripts/apply_audit_log_risk_ids_migration.php`)

## Enforcement

- **Runtime:** `risk_parse_api_risk_id()`, `risk_api_require_risk_id()`
- **CI:** `php scripts/risk_id_release_gate.php` (blocking)
- **Observability:** log `invalid_risk_id`, `suspicious_risk_id` only
- **Governance:** changes to `risk_id_helper.php` require CODEOWNER review

## Database policy

`risk_id` columns should be `INT UNSIGNED NOT NULL` referencing `risks.id` where a foreign key is practical. Orphan audit rows from deleted risks are acceptable; legacy-encoded rows are not.

## Knowledge transfer

### Why offset existed

Early SimpleRisk versions separated “user-facing” IDs from auto-increment primary keys so low internal IDs were not exposed in URLs.

### Why it was removed

The offset was implicit, inconsistently applied, and became a source of production bugs as the product grew (API, cache, audit, imports).

### Risk of reintroducing offset

Any `+1000` logic will:

- Break API clients on canonical IDs
- Reintroduce ambiguous parsing
- Fail CI release gate

**Do not add offsets, transformation logic, or fallback parsing.**

## References

- `code-mbrisk/includes/risk_id_helper.php`
- `code-mbrisk/tests/risk_id_invariant_test.php`
- `CONTRIBUTING.md` — Risk ID guardrails
