#!/usr/bin/env bash
# One command for every release after the first deployment. Installed as /usr/local/sbin/nguzopay-deploy.
#
#   sudo nguzopay-deploy                              API (and the portal, if it runs on this server), tip of main
#   sudo nguzopay-deploy main                         same thing, spelled out
#   sudo nguzopay-deploy v1.0.1                       from a tag
#   sudo nguzopay-deploy --api main --portal v1.0.2   different refs per app
#   sudo nguzopay-deploy --api main                   API only
#   sudo nguzopay-deploy --portal main                portal only
#   sudo nguzopay-deploy --rollback                   both back to the previous ref (migrations NOT undone)
#   sudo nguzopay-deploy --status                     show what is live
#
# With no ref given, both the API and the portal deploy from the tip of main. The ref can be any
# branch, tag or commit SHA; branches resolve to origin/<branch> after a fetch, so you never deploy
# a stale local copy.
#
# The portal runs on Vercel in production: when $PORTAL_DIR does not exist, everything here is API only.
# Works the same on both servers. If /etc/nguzopay/role says "standby", it skips the pre-change backup
# and stops the services again afterwards, so the standby stays in standby mode.
# Every run is logged to /var/log/nguzopay-deploy.log (record it in the deployment log too).
set -Eeuo pipefail
API_DIR=${API_DIR:-/var/www/nguzopay_api}
PORTAL_DIR=${PORTAL_DIR:-/var/www/nguzopay}
LOG=/var/log/nguzopay-deploy.log
ROLE=$(cat /etc/nguzopay/role 2>/dev/null || echo primary)
HAS_PORTAL=0; [[ -d $PORTAL_DIR/.git ]] && HAS_PORTAL=1

[[ $EUID -eq 0 ]] || { echo "Run with sudo."; exit 1; }

API_REF=""; PORTAL_REF=""; ROLLBACK=0
case ${1:-} in
  --status)
    echo "server role: $ROLE"
    echo "API:    $(cat "$API_DIR/REVISION" 2>/dev/null || echo unknown)"
    if [[ $HAS_PORTAL == 1 ]]; then echo "portal: $(cat "$PORTAL_DIR/REVISION" 2>/dev/null || echo unknown)"
    else echo "portal: not on this server (Vercel)"; fi
    for s in nguzopay-horizon php8.3-fpm nginx; do echo "$s: $(systemctl is-active $s || true)"; done
    exit 0 ;;
  --rollback) ROLLBACK=1 ;;
  --api|--portal)
    while [[ $# -gt 0 ]]; do
      case $1 in
        --api) API_REF=${2:?--api needs a ref}; shift 2 ;;
        --portal) PORTAL_REF=${2:?--portal needs a ref}; shift 2 ;;
        *) echo "Unknown option: $1"; exit 1 ;;
      esac
    done ;;
  "") API_REF=main; [[ $HAS_PORTAL == 1 ]] && PORTAL_REF=main ;;
  -*) sed -n '2,16p' "$0"; exit 1 ;;
  *) API_REF=$1; [[ $HAS_PORTAL == 1 ]] && PORTAL_REF=$1 ;;
esac

exec > >(tee -a "$LOG") 2>&1
WHAT="api=${API_REF:--} portal=${PORTAL_REF:--}"; [[ $ROLLBACK == 1 ]] && WHAT="rollback"
echo "=== $(date -Is) deploy on $(hostname) ($ROLE) by ${SUDO_USER:-root}: $WHAT"
[[ $ROLE == standby ]] && export SKIP_BACKUP=1

if [[ $ROLLBACK == 1 ]]; then
  /usr/local/sbin/nguzopay-deploy-api --rollback
  [[ $HAS_PORTAL == 1 ]] && /usr/local/sbin/nguzopay-deploy-portal --rollback
else
  [[ -n $API_REF ]]    && /usr/local/sbin/nguzopay-deploy-api "$API_REF"
  if [[ -n $PORTAL_REF ]]; then
    [[ $HAS_PORTAL == 1 ]] || { echo "No portal on this server ($PORTAL_DIR); it is deployed on Vercel."; exit 1; }
    /usr/local/sbin/nguzopay-deploy-portal "$PORTAL_REF"
  fi
fi

if [[ $ROLE == standby ]]; then
  systemctl stop nguzopay-horizon
  [[ $HAS_PORTAL == 1 ]] && systemctl stop nguzopay-portal
  echo "standby: services stopped again"
fi
echo "=== $(date -Is) done. API: $(cat "$API_DIR/REVISION" 2>/dev/null)$([[ $HAS_PORTAL == 1 ]] && echo " | portal: $(cat "$PORTAL_DIR/REVISION" 2>/dev/null)")"
