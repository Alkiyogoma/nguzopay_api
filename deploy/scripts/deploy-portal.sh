#!/usr/bin/env bash
# Deploy the NguzoPay portal (Next.js). Run as the nguzopay user:
#   /srv/nguzopay/bin/deploy-portal.sh v1.2.0  |  --rollback
set -Eeuo pipefail
# Clones over the SSH host alias set up in deployment.md B7 (one read-only deploy key per repo).
BASE=/srv/nguzopay/portal
REPO=${PORTAL_REPO:-git@github-portal:Alkiyogoma/nguzopay.git}
KEEP=5

switch() { ln -sfn "$1" "$BASE/current.new" && mv -Tf "$BASE/current.new" "$BASE/current"
           sudo -n /usr/bin/systemctl restart nguzopay-portal
           sleep 3; curl -fsS -o /dev/null -w 'portal: %{http_code}\n' http://127.0.0.1:3000/login
           echo "Live: $(cat "$BASE/current/REVISION")"; }

if [[ ${1:-} == --rollback ]]; then
  PREV=$(ls -1dt "$BASE"/releases/*/ | sed -n 2p); [[ -n $PREV ]] || { echo "no previous release"; exit 1; }
  switch "${PREV%/}"; exit 0
fi

REF=${1:?usage: deploy-portal.sh <tag|commit> | --rollback}
REL=$BASE/releases/$(date +%Y%m%d%H%M%S)
git clone --quiet --filter=blob:none "$REPO" "$REL"
cd "$REL"
git -c advice.detachedHead=false checkout --quiet "$REF"
echo "$REF $(git rev-parse --short HEAD) $(date -Is)" > REVISION
rm -rf .git

set -a; source "$BASE/shared/portal.env"; set +a   # NEXT_PUBLIC_* values are baked in at build time
npm ci --no-audit --no-fund
npm run build

switch "$REL"
ls -1dt "$BASE"/releases/*/ | tail -n +$((KEEP + 1)) | xargs -r rm -rf
