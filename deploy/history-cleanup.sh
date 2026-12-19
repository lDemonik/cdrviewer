#!/bin/bash
# Deletes call data (CDR, CEL events and queue_log) older than RETENTION_DAYS from /etc/cdrviewer/retention.conf.
# Optional manual maintenance, not part of the application or checklist. See deploy/README.md.
# Usage: cdrviewer-history-cleanup [--dry-run]
set -euo pipefail
case "${1:-}" in
  ""|--dry-run) ;;
  *) echo "Использование: $0 [--dry-run]" >&2; exit 2 ;;
esac
CONF=${CDRVIEWER_RETENTION_CONF:-/etc/cdrviewer/retention.conf}
APP="$(cd "$(dirname "$0")/.." && pwd)"
# When copied to /usr/local/sbin, set CDRVIEWER_APP_DIR to the application directory.
APP=${CDRVIEWER_APP_DIR:-$APP}
DB=${CDRVIEWER_RETENTION_DB:-$(php -r 'require $argv[1] . "/src/settings.php"; echo cdr_settings()["db"]["name"] ?? "";' "$APP")}
if [[ ! "$DB" =~ ^[a-zA-Z0-9_]+$ ]]; then
  echo 'Set db.name in config.php or CDRVIEWER_RETENTION_DB (letters, digits, underscore)' >&2
  exit 1
fi
BATCH=5000
log() { logger -t cdrviewer-history "$*"; echo "$*"; }
trap 'log "cleanup failed (line $LINENO)"' ERR

# Parsed rather than sourced so the file can only ever set a number.
days=$(sed -n 's/^[[:space:]]*RETENTION_DAYS=\([0-9]\{1,5\}\)[[:space:]]*$/\1/p' "$CONF" 2>/dev/null | tail -n 1)
if [ -z "$days" ] || [ "$days" -lt 1 ]; then
  log "RETENTION_DAYS is missing or invalid in $CONF, nothing deleted"
  exit 1
fi

for spec in cdr:calldate cel:eventtime queue_log:time; do
  table=${spec%%:*} column=${spec#*:}
  exists=$(mariadb -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DB' AND TABLE_NAME='$table'")
  [ "$exists" = 1 ] || continue
  where="\`$column\` < CURDATE() - INTERVAL $days DAY"
  if [ "${1:-}" = --dry-run ]; then
    log "$table: $(mariadb -N -B "$DB" -e "SELECT COUNT(*) FROM \`$table\` WHERE $where") rows older than $days days would be deleted"
    continue
  fi
  total=0
  while :; do
    # Small batches keep the table usable for Asterisk inserts while old rows are removed.
    n=$(mariadb -N -B "$DB" -e "DELETE FROM \`$table\` WHERE $where LIMIT $BATCH; SELECT ROW_COUNT();")
    total=$((total + n))
    [ "$n" -lt "$BATCH" ] && break
  done
  log "$table: deleted $total rows older than $days days"
done
