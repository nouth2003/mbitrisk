#!/usr/bin/env bash
# Weekly RBAC state export — run on host with Docker access.
# Copy resulting rbac_backup/ directory to offsite storage after each run.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../../.." && pwd)"
CONTAINER="${MBRISK_WEB_CONTAINER:-mbrisk-web}"
STAMP="$(date +%Y-%m-%d_%H%M%S)"
LOG_PREFIX="[rbac_weekly_export ${STAMP}]"

echo "${LOG_PREFIX} starting"

if ! docker ps --format '{{.Names}}' | grep -qx "${CONTAINER}"; then
  echo "${LOG_PREFIX} ERROR: container ${CONTAINER} not running" >&2
  exit 1
fi

docker exec -w /var/www/simplerisk "${CONTAINER}" \
  php scripts/rbac_export_state.php --out /var/www/simplerisk/rbac_backup

LATEST="$(ls -1dt "${REPO_ROOT}/code-mbrisk/rbac_backup"/rbac_export_* 2>/dev/null | head -1 || true)"
if [[ -n "${LATEST}" ]]; then
  echo "${LOG_PREFIX} export: ${LATEST}"
  # Offsite: uncomment and configure for your environment
  # aws s3 sync "${REPO_ROOT}/code-mbrisk/rbac_backup/" "s3://YOUR-BUCKET/mbrisk/rbac_backup/" --exclude "*" --include "rbac_export_*/*"
else
  echo "${LOG_PREFIX} WARN: no export directory found under code-mbrisk/rbac_backup" >&2
  exit 1
fi

echo "${LOG_PREFIX} done"
