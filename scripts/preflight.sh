#!/bin/bash
#
# preflight.sh — capture the current working baseline of the GenieACS
# stack and back up /opt/genieacs before making provisioning changes.
#
# Run on the ACS server as root.
#
# What it does:
#   1. Snapshots `docker compose ps`, nginx upstream config, last 50 log
#      lines per service, and curl sanity checks into a timestamped
#      report file under /root/genieacs-baselines/.
#   2. Tars /opt/genieacs (excluding mongo data volume — too large; use
#      mongodump for that separately) into /root/genieacs-backup-<ts>.tar.gz
#
# Usage:
#   chmod +x preflight.sh
#   sudo ./preflight.sh

set -euo pipefail

INSTALL_DIR="/opt/genieacs"
BASELINE_DIR="/root/genieacs-baselines"
TS="$(date +%F-%H%M%S)"
REPORT="$BASELINE_DIR/baseline-$TS.txt"
BACKUP="/root/genieacs-backup-$TS.tar.gz"

if [ "$EUID" -ne 0 ]; then
  echo "Please run as root." >&2
  exit 1
fi

if [ ! -d "$INSTALL_DIR" ]; then
  echo "Install dir $INSTALL_DIR not found. Are you on the right host?" >&2
  exit 1
fi

mkdir -p "$BASELINE_DIR"

echo "==> Writing baseline to $REPORT"

{
  echo "GenieACS baseline snapshot — $TS"
  echo "host: $(hostname)"
  echo "uname: $(uname -a)"
  echo

  echo "=== docker compose ps ==="
  ( cd "$INSTALL_DIR" && docker compose ps ) || true
  echo

  echo "=== docker ps -a (all containers on host) ==="
  docker ps -a || true
  echo

  echo "=== nginx upstream config (proxy_pass entries) ==="
  grep -R "proxy_pass" "$INSTALL_DIR/nginx/conf.d/" || true
  echo

  echo "=== Listening ports of interest ==="
  ss -lntp 2>/dev/null | grep -E ':80|:443|:7547|:3000|:7557|:7567' || true
  echo

  for svc in mongo genieacs nginx; do
    echo "=== docker compose logs --tail=50 $svc ==="
    ( cd "$INSTALL_DIR" && docker compose logs --tail=50 "$svc" ) 2>&1 || true
    echo
  done

  echo "=== curl http://127.0.0.1/ (expect: HTTP/1.1 200 OK) ==="
  curl -I -s -m 5 http://127.0.0.1/ || true
  echo

  echo "=== curl http://127.0.0.1:7547/ (expect: HTTP/1.1 405 Method Not Allowed, Allow: POST) ==="
  curl -I -s -m 5 http://127.0.0.1:7547/ || true
  echo

  echo "=== Mongo env in running container ==="
  docker exec genieacs-mongo env 2>/dev/null | grep -E '^MONGO_' || echo "(could not read mongo env)"
  echo

  echo "=== .env file (creds redacted) ==="
  if [ -f "$INSTALL_DIR/.env" ]; then
    sed -E 's/(PASSWORD|SECRET)=.*/\1=<REDACTED>/' "$INSTALL_DIR/.env"
  else
    echo "(no .env file at $INSTALL_DIR/.env)"
  fi
  echo

  echo "=== Recent nginx access log (TR-069 traffic) ==="
  if [ -f "$INSTALL_DIR/logs/nginx/access.log" ]; then
    tail -n 20 "$INSTALL_DIR/logs/nginx/access.log"
  fi
} > "$REPORT" 2>&1

echo "==> Baseline written: $REPORT"
echo

echo "==> Tarring $INSTALL_DIR (excluding mongo data) to $BACKUP"
tar --exclude="$INSTALL_DIR/mongo" \
    --exclude="$INSTALL_DIR/logs/nginx" \
    -czf "$BACKUP" -C / "${INSTALL_DIR#/}"

echo "==> Backup written: $BACKUP"
ls -lh "$BACKUP"
echo

echo "==> Done."
echo "    Baseline: $REPORT"
echo "    Backup:   $BACKUP"
echo
echo "    NOTE: this backup excludes the MongoDB data volume."
echo "    Once Mongo credentials are reconciled, also run a mongodump:"
echo "      docker exec genieacs-mongo mongodump \\"
echo "        -u \"\$MONGO_ROOT_USER\" -p \"\$MONGO_ROOT_PASSWORD\" \\"
echo "        --authenticationDatabase admin \\"
echo "        --archive=/data/db/dump-$TS.archive"
echo "    then copy /opt/genieacs/mongo/dump-$TS.archive off the server."
