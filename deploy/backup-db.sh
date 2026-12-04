#!/usr/bin/env bash
# Nightly backup of the database in /var/backups/pokescan, kept 14 days.
# Run by deploy/pokescan.cron. To restore one, see deploy/README.md.
#
# Every dump is read back in full (pg_restore): only a dump that reads back
# gets its fingerprint, <dump>.sha256, the SHA-256 of its content as SQL.
# The PC's copy (deploy/windows/pull-backup.ps1) only takes a dump that has
# one, and skips it when the content didn't change since its last copy.
set -euo pipefail
cd "$(dirname "$0")/.."

DIR=/var/backups/pokescan
mkdir -p "$DIR"
FILE="$DIR/pokescan-$(date +%F).dump"
COMPOSE="docker compose -f docker-compose.prod.yml"

$COMPOSE exec -T db pg_dump -U pokescan -d pokescan -Fc > "$FILE.tmp"
mv "$FILE.tmp" "$FILE"

# The same SQL that send-latest-backup.sh sends: same options, same fingerprint.
# A fixed --restrict-key: otherwise PostgreSQL writes a random one in every
# SQL output, and the same data would never give the same fingerprint.
$COMPOSE exec -T db pg_restore --clean --if-exists --no-owner --restrict-key=cardoscope -f - < "$FILE" \
  | sha256sum | cut -d ' ' -f 1 > "$FILE.sha256.tmp"
mv "$FILE.sha256.tmp" "$FILE.sha256"

find "$DIR" -name 'pokescan-*' -mtime +14 -delete
echo "$(date '+%F %T') backup $FILE ($(du -h "$FILE" | cut -f1)), checked"
