#!/usr/bin/env bash
# First setup of a new Ubuntu server (24.04): updates, Docker, firewall,
# automatic security updates, Italian time zone. Run once, as root:
#   bash /opt/pokescan/deploy/setup-server.sh
set -euo pipefail

timedatectl set-timezone Europe/Rome

export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get -y upgrade
apt-get install -y ca-certificates curl git ufw fail2ban unattended-upgrades

# Security updates installed by themselves every day.
dpkg-reconfigure -f noninteractive unattended-upgrades

# Docker, from Docker's own repository.
install -m 0755 -d /etc/apt/keyrings
curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
chmod a+r /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] \
https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" \
  > /etc/apt/sources.list.d/docker.list
apt-get update
apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin

# Firewall: SSH, HTTP and HTTPS only. The database has no published port.
ufw allow OpenSSH
ufw allow 80/tcp
ufw allow 443/tcp
ufw allow 443/udp
ufw --force enable

# Logs of the scheduled jobs (deploy/pokescan.cron).
mkdir -p /var/log/pokescan /var/backups/pokescan

echo
echo "Done. Docker: $(docker --version)"
echo "Next: the .env file, then docker compose (deploy/README.md)."
