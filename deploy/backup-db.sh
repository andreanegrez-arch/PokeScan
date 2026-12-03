#!/usr/bin/env bash
# Daily backup of the database in /var/backups/pokescan, kept 14 days.
# Run by deploy/pokescan.cron. To restore one, see deploy/README.md.
set -euo pipefail
cd "$(dirname "$0")/.."

DIR=/var/backups/pokescan
mkdir -p "$DIR"
FILE="$DIR/pokescan-$(date +%F).dump"

docker compose -f docker-compose.prod.yml exec -T db \
  pg_dump -U pokescan -d pokescan -Fc > "$FILE.tmp"
mv "$FILE.tmp" "$FILE"

find "$DIR" -name 'pokescan-*.dump' -mtime +14 -delete
echo "$(date '+%F %T') backup $FILE ($(du -h "$FILE" | cut -f1))"
