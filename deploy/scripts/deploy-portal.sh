#!/usr/bin/env bash
# Deploy the NguzoPay portal (Next.js) in place, in /var/www/nguzopay. Run as root:
#   sudo nguzopay-deploy-portal main    |  v1.2.0  |  --rollback
# The portal is stopped while it builds (about 2-4 minutes): merchant screens and the public invoice and
# receipt pages (/i, /r) are offline then. The API and bank/provider payments are not affected.
# Git runs as root (existing GitHub access); npm runs as the nguzopay user.
set -Eeuo pipefail
APP=${PORTAL_DIR:-/var/www/nguzopay}
ENV_FILE=/etc/nguzopay/portal.env          # NEXT_PUBLIC_* values are baked in at build time
RUN_AS=nguzopay

[[ $EUID -eq 0 ]] || { echo "Run with sudo."; exit 1; }
cd "$APP"
git config --global --get-all safe.directory 2>/dev/null | grep -qx "$APP" || git config --global --add safe.directory "$APP"

if [[ ${1:-} == --rollback ]]; then
  REF=$(cat "$APP/.deploy-previous" 2>/dev/null) || { echo "No previous release recorded."; exit 1; }
  echo "Rolling back to $REF."
else
  REF=${1:?usage: nguzopay-deploy-portal <branch|tag|sha> | --rollback}
fi

if [[ -n $(git status --porcelain --untracked-files=no) ]]; then
  echo "Files in $APP were changed by hand. Undo or commit them first:"; git status --short --untracked-files=no; exit 1
fi
CUR=$(git describe --tags --always)
git fetch --quiet --tags --force --prune origin
if git show-ref --verify --quiet "refs/remotes/origin/$REF"; then REF="origin/$REF"; fi
git rev-parse --verify --quiet "$REF^{commit}" >/dev/null || { echo "Unknown ref (branch, tag or SHA): $REF"; exit 1; }

build() {
  git checkout --quiet --force "$1"
  echo "$1 $(git rev-parse --short HEAD) $(date -Is)" > REVISION
  chown -R "$RUN_AS:$RUN_AS" "$APP"
  sudo -u "$RUN_AS" -H bash -c "set -a; source '$ENV_FILE'; set +a; cd '$APP' && npm ci --no-audit --no-fund && npm run build"
}
put_back() {
  trap - ERR
  echo "DEPLOY FAILED (line $1). Rebuilding $CUR."
  build "$CUR" && systemctl start nguzopay-portal
  exit 1
}
trap 'put_back $LINENO' ERR

systemctl stop nguzopay-portal
build "$REF"
systemctl start nguzopay-portal
trap - ERR

[[ $CUR != "$REF" ]] && echo "$CUR" > .deploy-previous && chown "$RUN_AS:$RUN_AS" .deploy-previous
sleep 3
curl -fsS -o /dev/null -w 'portal /login: %{http_code}\n' http://127.0.0.1:3000/login
echo "Live: $(cat REVISION)"
