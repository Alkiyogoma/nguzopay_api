#!/usr/bin/env bash
# Deploy the NguzoPay API in place, in /var/www/nguzopay_api. Run as root:
#   sudo nguzopay-deploy-api main        deploy the tip of a branch (fetched from origin first)
#   sudo nguzopay-deploy-api v1.2.0      deploy a tag or commit SHA
#   sudo nguzopay-deploy-api --rollback  go back to the ref deployed before (code only: migrations are NOT undone)
# Git runs as root, with the GitHub access root already has on this server. Composer and artisan run
# as the nguzopay user. If any step fails, the previous tag is put back and the API comes back up.
set -Eeuo pipefail
APP=${API_DIR:-/var/www/nguzopay_api}
RUN_AS=nguzopay
as_app()  { sudo -u "$RUN_AS" -H "$@"; }
artisan() { as_app php "$APP/artisan" "$@"; }

[[ $EUID -eq 0 ]] || { echo "Run with sudo."; exit 1; }
cd "$APP"
git config --global --get-all safe.directory 2>/dev/null | grep -qx "$APP" || git config --global --add safe.directory "$APP"

if [[ ${1:-} == --rollback ]]; then
  REF=$(cat "$APP/.deploy-previous" 2>/dev/null) || { echo "No previous release recorded."; exit 1; }
  echo "Rolling back to $REF. Database migrations are NOT undone."
else
  REF=${1:?usage: nguzopay-deploy-api <branch|tag|sha> | --rollback}
fi

if [[ -n $(git status --porcelain --untracked-files=no) ]]; then
  echo "Files in $APP were changed by hand. Undo or commit them first:"; git status --short --untracked-files=no; exit 1
fi
CUR=$(git describe --tags --always)
git fetch --quiet --tags --force --prune origin
# A plain branch name (main, hotfix/foo) resolves to its origin tip, never a stale local branch.
if git show-ref --verify --quiet "refs/remotes/origin/$REF"; then REF="origin/$REF"; fi
git rev-parse --verify --quiet "$REF^{commit}" >/dev/null || { echo "Unknown ref (branch, tag or SHA): $REF"; exit 1; }

# Pre-change backup (DRP §7). Skip only on the very first deploy and on the standby.
if [[ ${SKIP_BACKUP:-0} == 1 ]]; then echo "WARNING: pre-change backup skipped"; else /usr/local/sbin/nguzopay-backup predeploy; fi

MIGRATED=0
put_back() {
  trap - ERR
  echo "DEPLOY FAILED (line $1). Putting $CUR back."
  git checkout --quiet --force "$CUR" && echo "$CUR (restored) $(date -Is)" > REVISION
  chown -R "$RUN_AS:$RUN_AS" "$APP"
  as_app composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader || true
  artisan optimize || true
  systemctl reload php8.3-fpm || true
  artisan horizon:terminate || true
  artisan up || true
  [[ $MIGRATED == 1 ]] && echo "WARNING: migrations had already run. Check the database, or restore the predeploy backup."
  exit 1
}
trap 'put_back $LINENO' ERR

[[ -f vendor/autoload.php ]] && artisan down --retry=15
git checkout --quiet --force "$REF"
echo "$REF $(git rev-parse --short HEAD) $(date -Is)" > REVISION
chown -R "$RUN_AS:$RUN_AS" "$APP"; chmod -R o-rwx "$APP"   # Nginx reads public/ through its ACL only

as_app composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader
artisan config:clear --quiet                # the check must read .env with the NEW code, not the old release's cached config
artisan nguzopay:security-check            # stops the deploy on unsafe production settings
artisan storage:link --quiet || true
artisan optimize
artisan migrate --force; MIGRATED=1

systemctl reload php8.3-fpm
artisan horizon:terminate || true          # systemd starts Horizon again on the new code
artisan up
trap - ERR

[[ $CUR != "$REF" ]] && echo "$CUR" > .deploy-previous && chown "$RUN_AS:$RUN_AS" .deploy-previous
echo "Live: $(cat REVISION)"
curl -fsS -o /dev/null -w 'health /up: %{http_code}\n' http://127.0.0.1:8081/up
