#!/usr/bin/env bash
# Allows the PC's backup key to download the latest backup, and nothing else.
# Run from the PC, giving the public key on standard input:
#   Get-Content $env:USERPROFILE\.ssh\cardoscope_backup.pub | ssh root@SERVER "bash /opt/pokescan/deploy/allow-backup-key.sh"
set -euo pipefail

read -r key
case "$key" in
  ssh-ed25519\ *) ;;
  *) echo "That is not an ed25519 public key." >&2; exit 1 ;;
esac
keys=/root/.ssh/authorized_keys
if grep -qF "$key" "$keys"; then
  echo "This key is already allowed."
  exit 0
fi
# restrict: no shell, no port forwarding, no terminal. command: the only thing it runs.
echo "command=\"bash /opt/pokescan/deploy/send-latest-backup.sh\",restrict $key" >> "$keys"
echo "Key allowed: it can only download the latest backup."
