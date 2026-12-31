#!/usr/bin/env bash
# Phase 7: block deletion or gutting of invariant regression tests.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
INVARIANT="$ROOT/tests/risk_id_invariant_test.php"

if [[ ! -f "$INVARIANT" ]]; then
  echo "risk_id_invariant_guard: FAIL — tests/risk_id_invariant_test.php missing" >&2
  exit 1
fi

required=(
  '@critical'
  '@do-not-modify'
  'risk_parse_input_id(1001) === 1001'
  'risk_parse_input_id(1) === 1'
  'risk_parse_api_risk_id('\''abc'\'') === 0'
  'INVARIANT: must never remap 1001 to 1'
  'no legacy detection'
)

for needle in "${required[@]}"; do
  if ! grep -qF "$needle" "$INVARIANT"; then
    echo "risk_id_invariant_guard: FAIL — required marker missing: $needle" >&2
    exit 1
  fi
done

echo "risk_id_invariant_guard: OK"
