#!/bin/sh
set -eu

cd /app

. /usr/local/bin/maintenance-process.sh

mkdir -p /app/data/cache

if [ -n "${WORKER_CLEANUP_INTERVAL_SECONDS:-}" ]; then
  echo "WORKER_CLEANUP_INTERVAL_SECONDS is deprecated, use MAINTENANCE_INTERVAL_SECONDS instead." >&2
fi

INTERVAL="${MAINTENANCE_INTERVAL_SECONDS:-${WORKER_CLEANUP_INTERVAL_SECONDS:-}}"
INTERVAL="${INTERVAL:-3600}"
case "$INTERVAL" in
  ''|*[!0-9]*|0*)
    echo "Maintenance interval must be a positive integer of seconds; using 3600." >&2
    INTERVAL=3600
    ;;
esac
RETENTION_DAYS="${WORKER_CLEANUP_RETENTION_DAYS:-30}"

while true; do
  run_maintenance php vendor/bin/laminas worker:cleanup --days "$RETENTION_DAYS"
  run_maintenance php vendor/bin/laminas audit:log:prune
  run_maintenance php vendor/bin/laminas sign-in-history:prune
  # A failed check exits 1; it must not end the loop, or RoadRunner would restart it and hit GitHub every 2 seconds.
  run_maintenance php vendor/bin/laminas update:check || true
  sleep_maintenance "$INTERVAL"
done
