#!/usr/bin/env bash
# One command for every release after the first deployment. Installed as /usr/local/sbin/nguzopay-deploy.
#
#   sudo nguzopay-deploy v1.0.1                       API and portal, same tag
#   sudo nguzopay-deploy --api v1.0.1 --portal v1.0.2 different tags
#   sudo nguzopay-deploy --api v1.0.1                 API only
#   sudo nguzopay-deploy --portal v1.0.2              portal only
#   sudo nguzopay-deploy --rollback                   both back to the previous tag (migrations NOT undone)
#   sudo nguzopay-deploy --status                     show what is live
#
# Works the same on both servers. If /etc/nguzopay/role says "standby", it skips the pre-change backup
# and stops the services again afterwards, so the standby stays in standby mode.
# Every run is logged to /var/log/nguzopay-deploy.log (record it in the deployment log too).
set -Eeuo pipefail
API_DIR=${API_DIR:-/var/www/nguzopay_api}
PORTAL_DIR=${PORTAL_DIR:-/var/www/nguzopay}
LOG=/var/log/nguzopay-deploy.log
ROLE=$(cat /etc/nguzopay/role 2>/dev/null || echo primary)

[[ $EUID -eq 0 ]] || { echo "Run with sudo."; exit 1; }

API_REF=""; PORTAL_REF=""; ROLLBACK=0
case ${1:-} in
  --status)
    echo "server role: $ROLE"
    echo "API:    $(cat "$API_DIR/REVISION" 2>/dev/null || echo unknown)"
    echo "portal: $(cat "$PORTAL_DIR/REVISION" 2>/dev/null || echo unknown)"
    systemctl is-active nguzopay-horizon nguzopay-portal php8.3-fpm nginx | paste -sd' ' | sed 's/^/services (horizon portal php-fpm nginx): /'
    exit 0 ;;
  --rollback) ROLLBACK=1 ;;
  v*|[0-9a-f]*) API_REF=$1; PORTAL_REF=$1 ;;
  --api|--portal)
    while [[ $# -gt 0 ]]; do
      case $1 in
        --api) API_REF=${2:?--api needs a tag}; shift 2 ;;
        --portal) PORTAL_REF=${2:?--portal needs a tag}; shift 2 ;;
        *) echo "Unknown option: $1"; exit 1 ;;
      esac
    done ;;
  *) sed -n '2,13p' "$0"; exit 1 ;;
esac

exec > >(tee -a "$LOG") 2>&1
WHAT="api=${API_REF:--} portal=${PORTAL_REF:--}"; [[ $ROLLBACK == 1 ]] && WHAT="rollback of api and portal"
echo "=== $(date -Is) deploy on $(hostname) ($ROLE) by ${SUDO_USER:-root}: $WHAT"
[[ $ROLE == standby ]] && export SKIP_BACKUP=1

if [[ $ROLLBACK == 1 ]]; then
  /usr/local/sbin/nguzopay-deploy-api --rollback
  /usr/local/sbin/nguzopay-deploy-portal --rollback
else
  [[ -n $API_REF ]]    && /usr/local/sbin/nguzopay-deploy-api "$API_REF"
  [[ -n $PORTAL_REF ]] && /usr/local/sbin/nguzopay-deploy-portal "$PORTAL_REF"
fi

if [[ $ROLE == standby ]]; then
  systemctl stop nguzopay-horizon nguzopay-portal
  echo "standby: services stopped again"
fi
echo "=== $(date -Is) done. API: $(cat "$API_DIR/REVISION" 2>/dev/null) | portal: $(cat "$PORTAL_DIR/REVISION" 2>/dev/null)"
