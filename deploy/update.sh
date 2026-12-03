#!/usr/bin/env bash
# Put the latest version from GitHub online:
#   bash /opt/pokescan/deploy/update.sh
set -euo pipefail
cd "$(dirname "$0")/.."

git pull --ff-only
docker compose -f docker-compose.prod.yml up -d --build
docker image prune -f
docker compose -f docker-compose.prod.yml ps
