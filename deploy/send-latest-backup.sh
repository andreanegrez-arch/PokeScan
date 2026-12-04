#!/usr/bin/env bash
# The only thing the PC's backup key can run (see allow-backup-key.sh): whoever
# has that key can ask for these two things and nothing else, not even a shell.
#
#   status  "OK <dump> <sha256> <bytes>" if tonight's backup was made and read
#           back (backup-db.sh), else "MISSING ..." and exit code 1
#   get     tonight's backup as SQL (uncompressed: the PC's archive removes
#           what repeats from day to day and compresses the rest)
set -euo pipefail

DIR=/var/backups/pokescan
# Before 04:00 the night's backup (03:30) may not be there yet: yesterday's counts.
day=$(date +%F)
if [ "$(date +%H)" -lt 4 ]; then day=$(date -d yesterday +%F); fi
FILE="$DIR/pokescan-$day.dump"

if [ ! -s "$FILE" ] || [ ! -s "$FILE.sha256" ]; then
  echo "MISSING no checked backup for $day"
  exit 1
fi

case "${SSH_ORIGINAL_COMMAND:-status}" in
  status)
    echo "OK $(basename "$FILE") $(cat "$FILE.sha256") $(stat -c %s "$FILE")"
    ;;
  get)
    echo "$(date '+%F %T') sent $FILE" >> /var/log/pokescan/backup-sent.log
    docker compose -f /opt/pokescan/docker-compose.prod.yml exec -T db \
      pg_restore --clean --if-exists --no-owner --restrict-key=cardoscope -f - < "$FILE"
    ;;
  *)
    echo "Unknown request. Ask for: status or get" >&2
    exit 2
    ;;
esac
