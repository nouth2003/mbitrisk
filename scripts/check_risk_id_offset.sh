#!/usr/bin/env bash
# Phase 7: fail CI if risk display-offset logic or legacy detection reappears.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

ALLOWED=(
  'scripts/migrate_audit_log_risk_ids_phase5.sql'
  'scripts/apply_audit_log_risk_ids_migration.php'
  'scripts/check_audit_log_risk_ids.php'
  'scripts/check_audit_log_orphan_risk_ids.php'
  'scripts/check_risk_id_offset.sh'
  'scripts/refactor_risk_id_helpers.php'
  'scripts/refactor_risk_id_helpers.py'
  'scripts/migrate_risk_id_docs.py'
  'tests/risk_id_invariant_test.php'
  'tests/risk_id_helper_test.php'
  'tests/risk_ssot_full_lifecycle_test.php'
  'docs/adr/ADR-001-risk-id-canonicalization.md'
)

is_allowed() {
  local file="$1"
  for a in "${ALLOWED[@]}"; do
    [[ "$file" == *"$a" ]] && return 0
  done
  return 1
}

should_skip_line() {
  local line="$1"
  if echo "$line" | grep -qE 'write_log\(\(int\)\$(user_id|test_id|test_audit_id|item_id|uid|value|taggee_id|control_id|asset_group_id|framework_id|actor_id)'; then
    return 0
  fi
  if echo "$line" | grep -qE 'write_log\(\$?(uid|userid|user_id|value|framework_id|asset_group_id|control_id|taggee_id|actor_id)'; then
    return 0
  fi
  if echo "$line" | grep -qE 'write_log\(1000|write_log\(\$_SESSION'; then
    return 0
  fi
  if echo "$line" | grep -qE '\$risk_id = 1000'; then
    return 0
  fi
  if echo "$line" | grep -qE 'incident_id|CE_P7_GHOST|fread\(.*1000|limit.*1000|audit_logs|chunk_size|PARAM_STR|microtime|millisecond|doneTypingInterval|is_basic.*1000|strlen.*1000|maximum_risk_subject_length|total_ms|log_anchors'; then
    return 0
  fi
  if echo "$line" | grep -qE 'actor_id \+ 1000|\$actor_id \+ 1000'; then
    return 0
  fi
  if echo "$line" | grep -qE '}, 1000\)|wait\(rand\(1000'; then
    return 0
  fi
  if echo "$line" | grep -qE 'RISK_ID_HISTORICAL_OFFSET|Historical display offset|pre-Phase 5|migrate_audit|refactor_risk|no offset|ADR-001|must never remap'; then
    return 0
  fi
  return 1
}

violations=0

SCAN_DIRS=(
  includes
  management
  risk
  api
  reports
  admin
  scripts
  tests
)

check_pattern() {
  local pattern="$1"
  local desc="$2"
  while IFS= read -r match; do
    [[ -z "$match" ]] && continue
    file="${match%%:*}"
    rel="${file#"$ROOT"/}"
    if [[ "$rel" == *" copy"* ]] || [[ "$rel" == vendor/* ]]; then
      continue
    fi
    if is_allowed "$rel"; then
      continue
    fi
    line="${match#*:}"
    if should_skip_line "$line"; then
      continue
    fi
    echo "$rel ($desc): $line"
    violations=$((violations + 1))
  done < <(
    for dir in "${SCAN_DIRS[@]}"; do
      [[ -d "$dir" ]] || continue
      rg -n "$pattern" --glob '*.php' --glob '*.sh' "$dir" 2>/dev/null || true
    done
  )
}

check_pattern '[\+\-]\s*1000' 'arithmetic'
check_pattern '(>|>=|<|<=)\s*1000\b' 'threshold'
check_pattern 'CE_RISK_DISPLAY_ID_OFFSET' 'offset constant'
check_pattern 'RISK_LEGACY_OFFSET_DETECT|risk_legacy_offset|risk_warn_if_legacy|risk_id_strict_legacy_reject|risk_internal_id_exists' 'legacy detection'
check_pattern 'risk_log_legacy_display_id|risk_is_legacy_offset_id|risk_audit_log_lookup_ids|risk_raw_internal_id_exists' 'legacy helper'
check_pattern 'risk_id\s*-\s*1000|[^a-zA-Z_]id\s*\+\s*1000' 'legacy arithmetic'

if [[ "$violations" -gt 0 ]]; then
  echo "risk_id_offset_check: $violations violation(s)" >&2
  exit 1
fi

echo "risk_id_offset_check: OK (Phase 7 — zero legacy offset)"
