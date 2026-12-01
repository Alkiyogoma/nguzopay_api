#!/usr/bin/env bash
# Deploy the NguzoPay API. Run as the nguzopay user on the server:
#   /srv/nguzopay/bin/deploy-api.sh v1.2.0      deploy a tag (or commit)
#   /srv/nguzopay/bin/deploy-api.sh --rollback  switch back to the previous release (does NOT undo migrations)
set -Eeuo pipefail
# Clones over the SSH host alias set up in deployment.md B7 (one read-only deploy key per repo).
BASE=/srv/nguzopay/api
REPO=${API_REPO:-git@github-api:Alkiyogoma/nguzopay_api.git}
KEEP=5

switch() { ln -sfn "$1" "$BASE/current.new" && mv -Tf "$BASE/current.new" "$BASE/current"
           sudo -n /usr/bin/systemctl reload php8.3-fpm
           php "$BASE/current/artisan" horizon:terminate || true     # systemd starts it again on the new code
           echo "Live: $(cat "$BASE/current/REVISION")"; }

if [[ ${1:-} == --rollback ]]; then
  PREV=$(ls -1dt "$BASE"/releases/*/ | sed -n 2p); [[ -n $PREV ]] || { echo "no previous release"; exit 1; }
  switch "${PREV%/}"; exit 0
fi

REF=${1:?usage: deploy-api.sh <tag|commit> | --rollback}
REL=$BASE/releases/$(date +%Y%m%d%H%M%S)
git clone --quiet --filter=blob:none "$REPO" "$REL"
cd "$REL"
git -c advice.detachedHead=false checkout --quiet "$REF"
echo "$REF $(git rev-parse --short HEAD) $(date -Is)" > REVISION
rm -rf .git storage
ln -s "$BASE/shared/storage" storage
ln -s "$BASE/shared/.env" .env

composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader
php artisan nguzopay:security-check          # fails the deploy on unsafe production settings
php artisan storage:link --quiet || true
php artisan optimize

# Pre-change backup (DRP §7), then migrations. Migrations must stay backward compatible
# with the release still serving traffic.
[[ ${SKIP_BACKUP:-0} == 1 ]] && echo "WARNING: pre-change backup skipped (first deploy only)" || sudo -n /usr/local/sbin/nguzopay-backup predeploy
php artisan migrate --force

switch "$REL"
ls -1dt "$BASE"/releases/*/ | tail -n +$((KEEP + 1)) | xargs -r rm -rf
curl -fsS -o /dev/null -w 'health /up: %{http_code}\n' http://127.0.0.1:8081/up
