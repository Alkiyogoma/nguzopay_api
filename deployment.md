# NguzoPay deployment guide (Ubuntu 24.04, Nginx, PostgreSQL)

Step-by-step, copy-paste guide to put the **NguzoPay API** (`dev.nguzo.co.tz`) live on the
**primary** server and prepare the **standby** server. The merchant portal (`pay.nguzo.co.tz`) is
**not** on these servers: it is deployed on **Vercel** (step B12 only sets its settings there). Follow the steps in order. Each step ends with a **✔ Check**: do not go on until
it passes.

**This guide is for a server that already runs other apps.** Every step adds NguzoPay without
changing what the other apps use. Where a step could affect them (firewall, Nginx, Redis),
it says what to look at first.

| | Where on the server |
|---|---|
| API (`Alkiyogoma/nguzopay_api`, Laravel 12, PHP 8.3-FPM, Horizon, scheduler) | `/var/www/nguzopay_api` |
| API settings | `/var/www/nguzopay_api/.env` (only the `nguzopay` user can read it) |
| Portal (`Alkiyogoma/nguzopay`, Next.js 15) | **Vercel**, not this server; it calls the API at `https://dev.nguzo.co.tz` |
| Runs as | its own Linux user `nguzopay`, so the other apps cannot read NguzoPay's keys and data |
| Data | PostgreSQL 16 and Redis, localhost only |
| Deploy, after the first time | **one command:** `sudo nguzopay-deploy` (defaults to tip of main; Part F) |

Config files and scripts are in this repo under [`deploy/`](deploy/), so on the server they are in
`/var/www/nguzopay_api/deploy/`. Background and the DR design: `docs/04-deployment/deploy-ubuntu-24.md`
and the DRP (NGZ-PLN-DRP-010 v1.6).

```
Browser ─> pay.nguzo.co.tz (Vercel, Next.js) ──HTTPS──┐
                                                       v
Internet ─443─> Nginx ─┬─ dev.nguzo.co.tz ─> PHP-FPM (Laravel API, user nguzopay)
                       └─ (other apps' sites, unchanged)
CRDB/NMB ─IPsec─> /api/v1/billers/*  (Nginx allow-list + app IP list)
                  PostgreSQL 16 · Redis · Horizon · cron   ── hourly encrypted backup ─> standby
```

---

## Part A. Before you start

### A1. Have these ready

- [ ] **Primary server** running Ubuntu 24.04 (`lsb_release -ds`), and a **standby** server for the
      DR plan. Note both public IPs.
- [ ] **DNS**: an A record for `dev.nguzo.co.tz` pointing to the **primary** IP, TTL 300 seconds.
      (`pay.nguzo.co.tz` stays pointed at Vercel.)
- [ ] **A ref to deploy** on the API repo: a release tag (e.g. `v1.0.0`) or a branch (`main`). Tags are the safer default for named releases; `main` is fine for frequent deploys with CI green.
- [ ] **GitHub access for root** on the server: `root` can fetch the API repo (it already cloned it).
- [ ] **Vercel access** to the portal project (to set its environment variables in B12).
- [ ] **Secrets** in your password manager (never in git, chat or email): database password, mail
      account, DarSMS API key, live payment provider keys, CRDB public key and institution ID,
      CRDB/NMB source IP addresses.
- [ ] **Off-site backup bucket** (S3-compatible, e.g. Backblaze B2 or Wasabi, outside Contabo) with a
      30-day lifecycle rule and an access key that **cannot delete**.
- [ ] **Healthchecks.io** (or similar) with two checks: "nguzopay hourly backup" (period 1 h) and
      "nguzopay daily backup" (period 1 day). Copy both ping URLs.
- [ ] On your laptop: `age` installed (`brew install age` on macOS).

### A2. Set your values (every new SSH session)

Paste this block, with your values, each time you open a new SSH session on a server. The commands
below use these variables. They work as `root` or as an admin user with `sudo`.

```bash
export API_HOST=dev.nguzo.co.tz
export PORTAL_HOST=pay.nguzo.co.tz    # on Vercel; used only in checks
export ADMIN_IP=203.0.113.10          # the fixed IP you administer from
export PRIMARY_IP=198.51.100.20
export STANDBY_IP=198.51.100.30
export TAG=v1.0.0                     # API release tag
```

To avoid pasting this every time, append the same lines to `/root/.bashrc` (no secrets in them).

---

## Part B. Primary server

### B1. Look at what is already running (changes nothing)

```bash
lsb_release -ds                         # Ubuntu 24.04.x LTS
ss -ltnp                                # ports in use and by which program
ls /etc/nginx/sites-enabled/            # the other apps' sites
ufw status verbose                      # firewall: active or not, and its rules
php -v | head -1; ls /etc/php/          # PHP versions installed
psql --version; redis-cli ping; composer --version
```

Write down:

- **Ports the other apps need from outside** (in `ss -ltnp`, anything on `0.0.0.0` or `*` other
  than 22, 80, 443). You need them in B2.
- **Whether Redis is already used** by another app (a `redis-server` line in `ss -ltnp`). You need it in B6.

**✔ Check:** port 8081 is free (not in `ss -ltnp`). NguzoPay's internal health-check site uses it
on `127.0.0.1`. If it is taken, stop and ask before going on.

### B2. Base tools and firewall

```bash
apt update && apt -y upgrade
apt -y install ufw fail2ban unattended-upgrades curl git unzip acl rsync nano age rclone certbot
```

Leave the server's time zone as it is (other apps may depend on it). NguzoPay sets
`Africa/Dar_es_Salaam` in its own PHP settings (B7).

Firewall: add NguzoPay's rules **without removing anything the other apps need**.

```bash
ufw allow from $ADMIN_IP to any port 22 proto tcp
ufw allow 80,443/tcp
# For each port from B1 that another app needs from outside, e.g.:
# ufw allow 8443/tcp
ufw status verbose
```

If `ufw` was **inactive**, enabling it blocks every port without a rule. Before `ufw enable`, make
sure every port from B1 has a rule, and that you can still reach SSH from `ADMIN_IP`. Keep the
Contabo VNC console open as a way back in (`ufw disable` from there).

```bash
ufw enable          # only if it was inactive and all rules above are in place
```

SSH hardening (keys only, no root password login) is strongly recommended for a payment server. It
affects everyone who logs in to this server, so agree it with whoever else administers it, then
follow `docs/04-deployment/deploy-ubuntu-24.md` §2.

**✔ Check:** `ufw status` shows 22 from `ADMIN_IP`, 80 and 443 open, and the other apps' ports; the
other apps still answer.

### B3. Software for NguzoPay

Install only what is missing. These packages sit next to whatever the other apps use.

```bash
apt -y install nginx redis-server postgresql-16 \
  php8.3-fpm php8.3-cli php8.3-pgsql php8.3-mbstring php8.3-xml php8.3-curl \
  php8.3-zip php8.3-bcmath php8.3-intl php8.3-opcache php8.3-readline

# Composer (skip if "composer --version" already works)
curl -sS https://getcomposer.org/installer -o /tmp/composer-setup.php
php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer
```

Node.js is not needed: the portal is built and run by Vercel.

**✔ Check:**

```bash
php8.3 -v | head -1     # PHP 8.3.x
psql --version          # 16.x
composer --version
nginx -v
```

### B4. The `nguzopay` user and the code

NguzoPay runs as its own system user (no password, no login). The other apps cannot read its files.

```bash
adduser --system --group --home /var/lib/nguzopay nguzopay
```

The API is already cloned in `/var/www/nguzopay_api` (by root, with root's GitHub access). Put it on
the release tag:

```bash
git config --global --add safe.directory /var/www/nguzopay_api
git -C /var/www/nguzopay_api fetch --tags && git -C /var/www/nguzopay_api checkout --quiet $TAG
```

Ownership and permissions. Nginx (`www-data`) may read only the API's `public/` folder and the
public logos, never `.env`, logs or KYC files:

```bash
A=/var/www/nguzopay_api
chown -R nguzopay:nguzopay $A
chmod 750 $A
chmod -R o-rwx $A                                                     # other users: no access at all
setfacl -R -d -m o::--- $A                                            # files added later stay private too
mkdir -p $A/storage/app/public && chown nguzopay: $A/storage/app/public
setfacl -m u:www-data:x $A $A/storage $A/storage/app
setfacl -R -m u:www-data:rX $A/public $A/storage/app/public
setfacl -R -d -m u:www-data:rX $A/public $A/storage/app/public        # also for files added later
```

**✔ Check:**

```bash
ls /var/www/nguzopay_api/deploy                   # backup cron nginx php scripts systemd
git -C /var/www/nguzopay_api describe --tags      # your API tag
sudo -u www-data cat /var/www/nguzopay_api/composer.json >/dev/null && echo "www-data can read app files: WRONG"
sudo -u www-data ls /var/www/nguzopay_api/public >/dev/null && echo "www-data can read public/: OK"
```

The first `sudo -u www-data` line must print an error (`Permission denied`), not "WRONG".

### B5. PostgreSQL

Pick a strong database password (password manager, 32+ characters, letters and digits only). You type
it at a prompt, so it never appears in the command, the shell history or the PostgreSQL log. If
another app already uses PostgreSQL 16, that is fine: NguzoPay gets its own user and database.

```bash
sudo -u postgres psql <<'SQL'
CREATE ROLE nguzopay LOGIN;
CREATE DATABASE nguzopay OWNER nguzopay ENCODING 'UTF8' TEMPLATE template0;
REVOKE ALL ON DATABASE nguzopay FROM PUBLIC;
SQL
sudo -u postgres psql -c '\password nguzopay'      # type the password twice
```

Tuning, **only if no other app uses this PostgreSQL** (these values give it about a quarter of 8 GB RAM):

```bash
tee /etc/postgresql/16/main/conf.d/nguzopay.conf >/dev/null <<'EOF'
shared_buffers = 2GB
effective_cache_size = 6GB
work_mem = 16MB
log_connections = on
log_disconnections = on
log_min_duration_statement = 1000
EOF
systemctl restart postgresql
```

If other apps share it, add only the three `log_*` lines.

**✔ Check:** `psql -h 127.0.0.1 -U nguzopay -d nguzopay -c 'select 1'` asks for the password and
returns `1`; `ss -ltnp | grep 5432` shows only `127.0.0.1` / `[::1]`.

### B6. Redis

**Redis not used by any other app:** give it a password and safe settings. In `/etc/redis/redis.conf`:

```
bind 127.0.0.1 -::1
requirepass PASTE_REDIS_PASSWORD_HERE
maxmemory 512mb
maxmemory-policy noeviction
```

```bash
systemctl restart redis-server
```

**Redis already used by another app:** do **not** add a password or change `maxmemory-policy`: that
would break the other app. NguzoPay uses its own database numbers and key prefix instead (set in B8:
`REDIS_DB=5`, `REDIS_CACHE_DB=6`, `REDIS_PREFIX=nguzopay_`). Make sure Redis listens on localhost only
(`ss -ltnp | grep 6379`). Note that apps sharing one Redis can read each other's queues; a dedicated
Redis or server is better for a payment system.

**✔ Check:** with a password: `redis-cli -a 'PASSWORD' --no-auth-warning ping` prints `PONG`.
Shared: `redis-cli -n 5 ping` prints `PONG`.

### B7. PHP settings

```bash
cd /var/www/nguzopay_api
cp deploy/php/nguzopay-php.ini /etc/php/8.3/fpm/conf.d/99-nguzopay.ini
cp deploy/php/nguzopay-php.ini /etc/php/8.3/cli/conf.d/99-nguzopay.ini
cp deploy/php/nguzopay-fpm-pool.conf /etc/php/8.3/fpm/pool.d/nguzopay.conf
php-fpm8.3 -t && systemctl restart php8.3-fpm
```

The `nguzopay` pool runs PHP as the `nguzopay` user on its own socket. Leave the default `www.conf`
pool in place if another app uses PHP 8.3. The settings file only adds safe values (`expose_php` off,
time zone, OPcache, secure cookies).

**✔ Check:** `ls -l /run/php/nguzopay.sock` exists and `systemctl is-active php8.3-fpm` prints
`active`. The other PHP apps still answer.

### B8. API settings (`.env`)

```bash
cd /var/www/nguzopay_api
install -o nguzopay -g nguzopay -m 600 .env.example .env

# Generate the two keys ONCE. Save both in the password manager AND the offline escrow now:
echo "APP_KEY=base64:$(openssl rand -base64 32)"
echo "VAULT_KEY_V1=base64:$(openssl rand -base64 32)"

nano .env
```

> **Warning:** If `VAULT_KEY_V1` is lost, every provider secret encrypted with it is lost too. The
> standby must use the same `APP_KEY` and `VAULT_KEY_V1`. Never generate new ones for the standby.

Set at least these:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:...                       # from above
APP_URL=https://dev.nguzo.co.tz
FRONTEND_URL=https://pay.nguzo.co.tz
CORS_ALLOWED_ORIGINS=https://pay.nguzo.co.tz
TRUSTED_PROXIES=127.0.0.1,::1
PORTAL_PROXY_SECRET=...                  # openssl rand -hex 32; also used in B9 (Nginx) and B12 (Vercel)
BCRYPT_ROUNDS=12

LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=info

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=nguzopay
DB_USERNAME=nguzopay
DB_PASSWORD=...                          # B5

QUEUE_CONNECTION=redis
CACHE_STORE=redis
REDIS_CLIENT=predis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=...                       # B6 (leave empty if Redis is shared and has no password)
REDIS_DB=5                               # B6: own database numbers and prefix
REDIS_CACHE_DB=6
REDIS_PREFIX=nguzopay_

MAIL_MAILER=smtp                         # Hostinger mailbox
MAIL_HOST=smtp.hostinger.com
MAIL_PORT=465
MAIL_SCHEME=smtps                        # SSL/TLS on port 465
MAIL_USERNAME=no-reply@nguzo.co.tz       # the full mailbox address
MAIL_PASSWORD="..."                      # that mailbox's password, in double quotes
MAIL_FROM_ADDRESS=no-reply@nguzo.co.tz   # must be the same mailbox (Hostinger rejects other senders)
MAIL_FROM_NAME=NguzoPay

SMS_DRIVER=darsms
DARSMS_API_KEY=...

VAULT_ACTIVE_KEY=v1
VAULT_KEY_V1=base64:...                  # from above

PAYMENTS_PROVIDERS=...                   # live providers only, never "mock"
PAYMENTS_REQUIRE_ACTIVE_BUSINESS=true
PAYMENTS_WEBHOOK_URL=https://dev.nguzo.co.tz

SNIPPE_API_KEY=snp_...                   # Snippe dashboard → Settings → API Keys (scopes in B17)
SNIPPE_WEBHOOK_SECRET=whsec_...          # Snippe dashboard → Settings → Webhook Secret
SNIPPE_FALLBACK_EMAIL=payments@nguzo.co.tz   # Snippe requires a payer email; used when none is known
SNIPPE_ACCEPT_LEGACY_SIGNATURE=false     # Snippe signs "<timestamp>.<body>"; keep false
SNIPPE_PAYOUTS_ENABLED=false             # true once payouts are tested (B17)

CRDB_INSTITUTION_ID=...
CRDB_ALLOWED_IPS=...                     # CRDB's source addresses, comma-separated
NMB_ALLOWED_IPS=...                      # if NMB is configured
```

Fill in the provider sections (Azampay, Selcom, Snippe, CRDB, NMB) for the providers you go live with;
`.env.example` explains each one. Do not paste the finished `.env` or the keys into chat.

**✔ Check:** `grep -cE '^(APP_KEY|VAULT_KEY_V1)=base64:' /var/www/nguzopay_api/.env` prints `2`,
and `ls -l /var/www/nguzopay_api/.env` shows `-rw------- nguzopay nguzopay`.

### B9. Nginx and HTTPS certificates

Do **not** remove the other apps' sites or the `default` site if another app relies on it. NguzoPay
adds its own sites only.

Before the certificates, check three things. Each one makes certbot fail:

```bash
echo "API=[$API_HOST] PORTAL=[$PORTAL_HOST]"      # both filled in? If empty, paste the A2 block again
dig +short $API_HOST; curl -s -4 ifconfig.me; echo   # both lines must show THIS server's IP
grep -rln "$API_HOST" /etc/nginx/sites-enabled/       # must print nothing
```

If the last command prints a file, another site already uses this name. Disable that site
(`rm /etc/nginx/sites-enabled/<file>`) if it is an old or test site for NguzoPay; otherwise stop and ask.

Get the certificate with certbot's Nginx plugin. It answers Let's Encrypt's check through the
running Nginx, so it needs no temporary site and does not touch the other apps' sites:

```bash
apt -y install python3-certbot-nginx
certbot certonly --nginx -d $API_HOST --agree-tos -m info@nguzo.co.tz --no-eff-email --deploy-hook "systemctl reload nginx"
```

No certificate for `pay.nguzo.co.tz` here: Vercel provides it.

Use `certonly`, not `certbot --nginx` on its own: NguzoPay's site file already contains the HTTPS
settings, and certbot must not rewrite them.

**✔ Check:** `ls /etc/letsencrypt/live/` lists `dev.nguzo.co.tz`. If certbot
fails, the message says which name failed and why; usually DNS (first check above) or port 80
blocked (`ufw status` must allow 80).

If you already ran the earlier version of this step, remove its temporary site first:
`rm -f /etc/nginx/sites-enabled/nguzopay-acme.conf && nginx -t && systemctl reload nginx`.

Now the API site (only `nguzopay-api.conf`; `nguzopay-portal.conf` in the repo is for a self-hosted
portal and is not used here):

```bash
cd /var/www/nguzopay_api
cp deploy/nginx/snippets/*.conf /etc/nginx/snippets/
cp deploy/nginx/nguzopay-api.conf /etc/nginx/sites-available/
sed -i "s/api.example.co.tz/$API_HOST/g" /etc/nginx/sites-available/nguzopay-api.conf
grep -c "example.co.tz" /etc/nginx/sites-available/nguzopay-api.conf     # must print 0
ln -sf /etc/nginx/sites-available/nguzopay-api.conf /etc/nginx/sites-enabled/
nginx -t                                                                  # reload only if this passes
```

If `nginx -t` fails, nothing has changed yet in the running Nginx, but fix it or remove the link
(`rm /etc/nginx/sites-enabled/nguzopay-api.conf`) straight away: a failing config stops Nginx, and with
it every app's site, at the next restart or reboot.

The NguzoPay config defines rate-limit zones `np_signin` and `np_requests` and the maps `$np_from_portal`
and `$np_client`. If `nginx -t` says one is duplicated, another site uses the same name: ask before renaming.

Portal secret (D-046): the portal on Vercel sends the browser's IP with a shared secret, and Nginx counts
rate limits by that IP only when the secret matches. Use the `PORTAL_PROXY_SECRET` from `.env` (B8):

```bash
PORTAL_SECRET=$(grep '^PORTAL_PROXY_SECRET=' /var/www/nguzopay_api/.env | cut -d= -f2)
test ${#PORTAL_SECRET} -ge 32 && echo ok                          # must print ok
printf '"%s" 1;\n' "$PORTAL_SECRET" > /etc/nginx/snippets/nguzopay-portal-secret.conf
chmod 600 /etc/nginx/snippets/nguzopay-portal-secret.conf
```

Nginx reads the file as root, so `600` is enough. The file is not in git, and `cp deploy/nginx/snippets/*.conf`
never overwrites it. Without it, Nginx counts every portal user as Vercel's address (the old behaviour).

Bank allow-lists: add CRDB's (and NMB's) source addresses **above** the `deny all;` line:

```bash
nano /etc/nginx/snippets/nguzopay-allow-crdb.conf     # e.g.  allow 196.x.x.x;
nano /etc/nginx/snippets/nguzopay-allow-nmb.conf
nginx -t && systemctl reload nginx
```

Until the addresses are added, the bank endpoints answer 403. That is the safe default.

**✔ Check:** `nginx -t` says `syntax is ok`, `certbot renew --dry-run` succeeds, and the other apps'
sites still load. (NguzoPay's API answers 502 until the first deploy in B11. That is expected.)

### B10. Install the deploy commands and services

```bash
cd /var/www/nguzopay_api
install -m 750 deploy/scripts/deploy-api.sh /usr/local/sbin/nguzopay-deploy-api
install -m 750 deploy/scripts/deploy.sh     /usr/local/sbin/nguzopay-deploy
mkdir -p /etc/nguzopay && echo primary > /etc/nguzopay/role
cp deploy/systemd/nguzopay-horizon.service /etc/systemd/system/
systemctl daemon-reload
```

| Command | Does |
|---|---|
| `nguzopay-deploy` | **The one you use**: deploys the API, with logging (Part F) |
| `nguzopay-deploy-api` | What it runs: backup, maintenance mode, checkout tag, composer, security check, migrate, reload, health check; puts the previous tag back if anything fails |

### B11. First API deploy

```bash
SKIP_BACKUP=1 nguzopay-deploy-api $TAG
```

`SKIP_BACKUP=1` is only for this first deploy (nothing to back up yet, and the backup script comes in
Part C). Every later deploy takes a backup before migrating.

**✔ Check:** it ends with `Live: v1.0.0 ...` and `health /up: 200`. If the security check fails, it
prints a table with `FAIL` rows and the fix: correct `.env`, then run the same command again.

Start the queue workers:

```bash
systemctl enable --now nguzopay-horizon
sudo -u nguzopay php /var/www/nguzopay_api/artisan horizon:status     # Horizon is running.
```

### B12. Portal on Vercel: point it at this API

The portal is built and run by Vercel. In the Vercel project for `pay.nguzo.co.tz` → Settings →
Environment Variables (Production), set:

| Variable | Value |
|---|---|
| `API_URL` | `https://dev.nguzo.co.tz` |
| `NEXT_PUBLIC_API_URL` | `https://dev.nguzo.co.tz` |
| `PORTAL_PROXY_HOPS` | `1` |
| `PORTAL_PROXY_SECRET` | the same value as in the API `.env` (B8); mark it **Sensitive** |

Then redeploy the portal in Vercel (`NEXT_PUBLIC_API_URL` is built in, so a redeploy is required).

On the API side, `.env` (B8) must have `FRONTEND_URL` and `CORS_ALLOWED_ORIGINS` set to
`https://pay.nguzo.co.tz` exactly. `PORTAL_PROXY_SECRET` must be the same in `.env`, Vercel and the
Nginx snippet (B9). The three must match: a
mismatch is not an error, the API just sees Vercel's addresses again.

**✔ Check:** `https://pay.nguzo.co.tz/login` loads, and signing in works (the portal reaches the API).
Then sign in from your own phone and confirm the API sees your address, not Vercel's:

```bash
sudo -u nguzopay php /var/www/nguzopay_api/artisan tinker --execute \
  'echo App\Domain\Platform\Models\AuditLog::latest("id")->value("ip_address"), PHP_EOL;'
```

It must print your phone's public IP (compare with a "what is my IP" site), not one of Vercel's
server addresses.

### B13. Scheduler (cron)

The backup lines in this file need Part C, so they stay off until D4:

```bash
cd /var/www/nguzopay_api
install -m 644 deploy/cron/nguzopay /etc/cron.d/nguzopay
sed -i '/nguzopay-backup/ s/^/# /' /etc/cron.d/nguzopay
```

**✔ Check:** two minutes later, `tail -n 5 /var/www/nguzopay_api/storage/logs/laravel-$(date +%F).log`
shows no scheduler errors.

**Exception desk (D-049).** The scheduler also runs `nguzopay:suspense:remind` daily at 08:30 EAT: it
emails every platform admin the suspense items open longer than `SUSPENSE_ALERT_DAYS` days (default 2,
set it in `.env` to change). Admin email addresses must be real for this to reach anyone. Migration
`2026_12_07_000200_create_suspense_items` comes with the release (`nguzopay-deploy` runs it).

### B14. Smoke test, database, email and SMS

```bash
A=/var/www/nguzopay_api/artisan
sudo -u nguzopay php $A nguzopay:security-check                 # all OK
sudo -u nguzopay php $A migrate:status | tail -n 5              # every migration "Ran"
curl -sI https://$API_HOST/up | head -1                         # HTTP/2 200
curl -s -o /dev/null -w '%{http_code}\n' https://$API_HOST/.env                      # 403 or 404
curl -s -o /dev/null -w '%{http_code}\n' https://$API_HOST/horizon                   # 403
curl -s -o /dev/null -w '%{http_code}\n' -X POST https://$API_HOST/api/v1/billers/crdb   # 403 (not a CRDB IP)
curl -s -o /dev/null -w '%{http_code}\n' https://$PORTAL_HOST/login                  # 200 (Vercel)
nguzopay-deploy --status
```

**Migrations** already ran in B11: the deploy command runs `migrate --force` on every release, after
the pre-change backup. `migrate:status` only confirms it.

**Seeds: none in production.** `database/seeders/DatabaseSeeder.php` creates local demo users with the
password `password123` and refuses to run when `APP_ENV=production`. Never run `db:seed` on this
server. NguzoPay needs no reference data: everything else is created through the portal.

**Email and SMS.** Every sign-up, email verification, password reset and two-step code depends on
these, so test both before creating any account:

```bash
sudo -u nguzopay php $A nguzopay:mail-test you@nguzo.co.tz     # "Accepted by the mail server", then check the inbox (and spam)
sudo -u nguzopay php $A nguzopay:sms-test 07XXXXXXXX            # "Accepted by DarSMS", then check the phone
```

If your release does not have `nguzopay:mail-test` yet (added 2 Dec 2026), use:

```bash
sudo -u nguzopay php $A tinker --execute="Mail::raw('NguzoPay test email', fn (\$m) => \$m->to('you@nguzo.co.tz')->subject('NguzoPay email test'));"
```

| Result | Meaning and fix |
|---|---|
| Email: `Connection refused` / `timed out` | Wrong `MAIL_HOST`/`MAIL_PORT`, or the provider blocks outgoing SMTP (Contabo may block port 25: use 587 or 465) |
| Email: `535` / `Authentication failed` | Wrong `MAIL_USERNAME`/`MAIL_PASSWORD` |
| Email accepted but never arrives, or lands in spam | The sending domain needs SPF and DKIM records for `nguzo.co.tz` (ask the mail provider for the values); `MAIL_FROM_ADDRESS` must be on that domain |
| Email: `MAIL_MAILER=log` | `.env` still has the development mailer: set `MAIL_MAILER=smtp` |
| SMS: `log` driver | `.env` has `SMS_DRIVER=log` (the security check also fails): set `darsms` |
| SMS rejected / not delivered | Check `DARSMS_API_KEY`, and that the sender ID (`SMS_DEFAULT_SENDER_ID`) is approved by DarSMS |

After changing `.env`, run `sudo -u nguzopay php $A optimize` and test again.

### B15. First users, roles and access

There are two separate kinds of access. Neither needs any seeding.

**1. Nguzo back-office (platform admins).** One level: an account either is a platform admin or not
(`is_platform_admin`). Admins use the Admin area of the portal: KYC review, merchants, payments,
payouts, pricing, suspensions, audit log, and adding or removing other admins. Every action that
changes something needs two-step verification and is written to the audit log. KYC approval is
maker-checker: one admin recommends, a **different** admin decides, so you need at least two.

Create the first two (the founding admins) from the server:

1. Each person signs up at `https://pay.nguzo.co.tz` with their work email, verifies the email and
   phone, and turns on two-step verification (profile settings).
2. On the server:

```bash
sudo -u nguzopay php $A nguzopay:admin richnald@nguzo.co.tz      # use the real addresses
sudo -u nguzopay php $A nguzopay:admin maombi@nguzo.co.tz
```

3. Each signs out and in again: the Admin area appears.

Every **later** admin is added in the portal (Admin → Staff → add, with a reason), not on the server.
The person must have signed up and verified their email first. To remove access: Admin → Staff, or
`nguzopay:admin <email> --revoke` on the server.

> **There is no separate "super admin" or "support" level in the back-office yet.** Every platform
> admin can approve KYC, process payouts, change pricing and add or remove other admins. So:
> give platform admin only to the 2–3 people who need it; the internal support team does **not** get
> it (they help merchants by phone/email and pass anything that needs the back-office to an admin).
> Server access (the `nguzopay:admin` command) is the only "super admin" step today. A role split
> (super admin, operations, finance, read-only support) is a planned improvement.

**2. Clients (merchants and their staff).** Each business manages its own people; Nguzo does not
create these accounts:

1. The merchant signs up on the portal and registers their business: they become its **Owner**.
2. They upload the KYC documents; one Nguzo admin recommends, another decides. The business becomes
   active and can collect payments.
3. The owner invites their staff (portal → Team) with one of these roles:

| Role | Can |
|---|---|
| Owner | Everything, including managing all staff (one per business, set at registration) |
| Admin | Everything; manages staff below Admin |
| Finance | View business, staff, audit log and payments; collect payments; billing; request payouts |
| Developer | View business, staff and payments; manage API keys |
| Support | View business, staff and payments; collect payments |
| Viewer | View business, staff and payments |

Owner, Admin and Finance must use two-step verification (they move money or hold keys).

**✔ Check:** both founding admins see the Admin area; a test merchant can sign up and receives the
verification email and SMS code. Check from outside: `https://www.ssllabs.com/ssltest/` for
`dev.nguzo.co.tz` (target A or A+).

### B16. Google and GitHub sign-in

The portal always shows "Continue with Google" and "Continue with GitHub". Each works only once its
keys are in `.env`; until then, clicking it fails. The browser goes straight to the API for these
(`https://dev.nguzo.co.tz/api/v1/auth/oauth/<provider>/redirect`), the provider sends the user back to
the API's callback, and the API returns them to `https://pay.nguzo.co.tz/auth/callback`.

**Google** (`https://console.cloud.google.com`, signed in with a Nguzo company account):

1. Create a project named `NguzoPay`.
2. Google Auth Platform → **Branding**: app name `NguzoPay`, support email, home page
   `https://pay.nguzo.co.tz`, privacy policy and terms URLs, authorised domain `nguzo.co.tz`.
3. **Audience**: User type **External**, then **Publish app** (status "In production"). While it is
   "Testing", only the test users you list can sign in.
4. **Data access**: only `openid`, `email`, `profile` (no review needed for these).
5. **Clients** → Create client → **Web application**, name `NguzoPay API`. Authorised redirect URI,
   exactly: `https://dev.nguzo.co.tz/api/v1/auth/oauth/google/callback`
6. Copy the client ID and client secret.

**GitHub** (preferably under a GitHub organisation, so it is not tied to one person's account:
organisation → Settings → Developer settings → **OAuth Apps** → New; or `https://github.com/settings/developers`):

1. Application name `NguzoPay`, Homepage URL `https://pay.nguzo.co.tz`.
2. Authorization callback URL, exactly: `https://dev.nguzo.co.tz/api/v1/auth/oauth/github/callback`
3. Leave "Enable Device Flow" off. Register, then **Generate a new client secret**.
4. Copy the client ID and client secret.

**On the server** (and the same values in the standby's `.env`). Do not paste the secrets into chat:

```bash
nano /var/www/nguzopay_api/.env
```

```dotenv
GOOGLE_CLIENT_ID=...apps.googleusercontent.com
GOOGLE_CLIENT_SECRET=...
GITHUB_CLIENT_ID=...
GITHUB_CLIENT_SECRET=...
```

```bash
A=/var/www/nguzopay_api/artisan
sudo -u nguzopay php $A optimize && systemctl reload php8.3-fpm && sudo -u nguzopay php $A horizon:terminate
```

**✔ Check:** on `https://pay.nguzo.co.tz/login`, "Continue with Google" and "Continue with GitHub"
each end signed in to the portal.

| Problem | Fix |
|---|---|
| Google: `Error 400: redirect_uri_mismatch` | The redirect URI in Google must be exactly `https://dev.nguzo.co.tz/api/v1/auth/oauth/google/callback` (https, no slash at the end), and `APP_URL` in `.env` must be `https://dev.nguzo.co.tz` |
| Google: "Access blocked" / only test users can sign in | Publish the app (Audience → Publish app) |
| GitHub: "The redirect_uri is not associated with this application" | Callback URL in the GitHub app must match exactly (step 2) |
| Back on the portal's login page with an error message | Read the message; usually a wrong client secret, or the config was not refreshed (`optimize` above) |
| Clicking the button gives a server error | The keys for that provider are empty in `.env` |

### B17. Payment providers: dashboard settings and a live check

Each provider must know where to send its callbacks. **Admin → Integrations** in the portal lists, for
every provider, what is still missing in `.env` and the exact URLs below.

| Provider | Set in the provider's dashboard | URL |
|---|---|---|
| Snippe collections | Webhook URL (also sent with every payment) | `https://dev.nguzo.co.tz/api/v1/webhooks/snippe` |
| Snippe payouts | Sent with every payout; nothing to set | `https://dev.nguzo.co.tz/api/v1/webhooks/snippe-payouts` |
| Azampay checkout | Callback URL | `https://dev.nguzo.co.tz/api/v1/webhooks/azampay` |
| Azampay disbursements | Callback URL | `https://dev.nguzo.co.tz/api/v1/webhooks/azampay-disburse` |
| Selcom | Sent with every order; nothing to set | `https://dev.nguzo.co.tz/api/v1/webhooks/selcom` |
| Azampay Bill Pay | Name lookup, payment, status check | `https://dev.nguzo.co.tz/api/v1/billers/azampay/{name-lookup,payment,status-check}` |
| CRDB, NMB | Given to the bank's integration team | see Admin → Integrations |

**Businesses with their own keys (D-043).** Under the Azampay and Selcom partnerships, each business
connects its own account in the portal (Business → Payment providers); NguzoPay's `.env` keys are only
for businesses that use NguzoPay's account. Nothing to configure on the server, except the own-account
prices: 0.5% per payment (rate card with account "Own", Admin → Rate cards) and TZS 500 per payout
(`PAYOUT_OWN_FEE_FIXED`). Fees are billed on the 1st (`nguzopay:fees:statements`, 03:00) and due by the
3rd (`NGUZOPAY_BILL_DUE_DAY`); the bill is emailed and texted, with a reminder on the due date
(`nguzopay:fees:remind`, 08:00). Before the first bill, set in `.env`:

```dotenv
NGUZOPAY_HOUSE_BUSINESS=0001      # NGUZO's own business on the platform (merchant code): bills become its invoices, payable online
NGUZOPAY_BILL_PAY_TO="CRDB 015xxxxxxx, NGUZO Innovations Ltd"   # printed on the bill for bank transfers
```

NGUZO's own business must be verified and use NguzoPay's Snippe/Azampay accounts (Business → Payment
providers), so businesses can pay bills by mobile money or control number; it is never charged NguzoPay's
fee. Bills paid online close themselves; finance records transfers or waives bills in Admin → Fee statements. Each Azampay own account must paste its own callback URL (shown after connecting)
into its Azampay dashboard; Snippe and Selcom get theirs with every request.

**Snippe API key scopes.** Create one key for production with `collection:read`, `collection:create`
and, for payouts, `disbursement:read` and `disbursement:create`. A key without a scope answers
`403 insufficient_scope`. Payouts are paid from NguzoPay's Snippe balance (amount + Snippe's fee), so
keep that balance topped up; Snippe pays Airtel Money, Mixx by Yas, HaloPesa and 40+ banks, not M-Pesa.

**Live check.** For each mobile-money provider you switched on, run one real payment end to end. It
creates an invoice, sends a push for half of it, waits for the payer, and checks the payment, the
invoice balance, the ledger and the merchant webhook. Use a real business's merchant code and a phone
you hold. It refuses to run in production without `--live` and then asks you to confirm, because
real money moves: the TZS 1,000 lands in that business's balance like any other payment.

```bash
A=/var/www/nguzopay_api/artisan
sudo -u nguzopay php $A nguzopay:sandbox:run 0001 --provider=snippe --phone=07XXXXXXXX --amount=1000 --live
sudo -u nguzopay php $A nguzopay:sandbox:run 0001 --provider=azampay --phone=07XXXXXXXX --operator=airtel --amount=1000 --live
```

**✔ Check:** every line prints `PASS` and the command ends with exit code 0. Then, if you use Snippe
payouts, set `SNIPPE_PAYOUTS_ENABLED=true`, refresh the config (as in B16), and send one small
withdrawal (TZS 5,000 or more) from Admin → Transactions → Payouts → **Send via Snippe**. It must reach
*Completed* within a few minutes.

| Problem | Fix |
|---|---|
| `FAIL` on "request succeeded", status stays pending | The payer did not approve, or the callback never arrived: check the provider's webhook URL above and `tail` the API log. The command also asks the provider directly every 30 s. |
| Snippe callbacks answer 401 | Wrong `SNIPPE_WEBHOOK_SECRET` (copy it again from Settings → Webhook Secret), or the server clock is off by more than 5 minutes (`timedatectl`). |
| Snippe: `insufficient balance` on a payout | Top up the Snippe balance; the payout went back to *Requested* and can be sent again. |
| Snippe: `validation_error` about the email | Set `SNIPPE_FALLBACK_EMAIL`. |
| Merchant webhooks never arrive | Horizon must run the `webhooks` queue (`horizon:status`); see the delivery log in the merchant's Developer → Webhooks. |

---

## Part C. Backups (primary)

These implement DRP §7: hourly encrypted copy to the standby (RPO 1 hour), daily copy outside Contabo,
and a backup before every deploy. Do C1 and C2 now; the backups are switched on in D4, once the standby
exists. Also keep **Contabo Auto Backup** switched on in the Contabo panel.

### C1. Backup encryption key (on your laptop, once)

```bash
age-keygen -o nguzopay-backup-age.key        # prints "Public key: age1..."
```

- The **private** key file goes to the standby (D3) and to the **offline escrow** (two copies, dual
  control). Without it no backup can ever be restored. Never put it on the primary.
- The **public** key (`age1...`) goes on the primary:

```bash
echo 'age1...PASTE_PUBLIC_KEY' > /etc/nguzopay/backup-age.pub
```

### C2. Install the backup job

```bash
cd /var/www/nguzopay_api
mkdir -p /var/backups/nguzopay /usr/local/share/nguzopay
cp deploy/backup/manifest.sql /usr/local/share/nguzopay/
install -m 750 deploy/backup/nguzopay-backup /usr/local/sbin/
install -m 600 deploy/backup/backup.env.example /etc/nguzopay/backup.env
ssh-keygen -t ed25519 -f /root/.ssh/nguzopay_backup -N '' -C nguzopay-backup
cat /root/.ssh/nguzopay_backup.pub          # needed in D3
rclone config                               # new remote "offsite": your S3-compatible bucket + no-delete key
nano /etc/nguzopay/backup.env
```

In `backup.env` set `STANDBY_HOST=<standby IP>`, `OFFSITE_REMOTE=offsite:<bucket>/daily` and the two
Healthchecks ping URLs. `API_DIR` is already `/var/www/nguzopay_api`.

**✔ Check:** `rclone lsd offsite:` lists your bucket.

---

## Part D. Standby server

The standby has the same software and the same release, with NguzoPay's services **stopped**. It
receives the hourly backups. In a disaster, the latest backup is restored there and the services are
started (DRP §10.1, and `docs/04-deployment/dr-restore-test.md`).

### D1. Build it like the primary

On the standby, do **B1 to B10**, with these differences:

| Step | Difference on the standby |
|---|---|
| B2 | Also `ufw allow from $PRIMARY_IP to any port 22 proto tcp` (backups arrive over SSH). If SSH uses `AllowUsers`, add `nguzobackup` to it. |
| B5, B6 | Same database and Redis passwords as the primary (the restored data and `.env` must work there). |
| B8 | Copy the primary's `.env` **exactly** (same `APP_KEY` and `VAULT_KEY_V1`). Never generate new keys. |
| B9 | **Do not run certbot** (DNS points to the primary). Copy the certificate instead (D2), then do the "Now the API site" part. |
| B10 | Write `standby` instead of `primary`: `echo standby > /etc/nguzopay/role`. |

### D2. Certificates for the standby

On the **primary**:

```bash
tar -C / -czf /root/le.tgz etc/letsencrypt
scp /root/le.tgz root@$STANDBY_IP:/root/ && rm /root/le.tgz
```

(If the primary cannot SSH to the standby, copy the file through your laptop with two `scp` commands.)

On the **standby**:

```bash
tar -C / -xzf /root/le.tgz && rm /root/le.tgz
systemctl disable --now certbot.timer       # renewals happen on the primary; a restore brings fresh certificates
```

### D3. Release, standby mode, receiving account

```bash
nguzopay-deploy $TAG                        # role=standby: no backup, Horizon stopped at the end
cd /var/www/nguzopay_api
install -m 644 deploy/cron/nguzopay /etc/cron.d/nguzopay
sed -i 's/^\* \* \* \* \* nguzopay/# &/; /nguzopay-backup/ s/^/# /' /etc/cron.d/nguzopay   # scheduler and backups off
systemctl disable nguzopay-horizon
```

Receiving account (write-only: the primary can add backups but never read or delete them):

```bash
adduser --disabled-password --gecos '' nguzobackup
install -d -o nguzobackup -m 700 /var/backups/nguzopay-incoming
install -d -o nguzobackup -m 700 /home/nguzobackup/.ssh
echo 'command="/usr/bin/rrsync -wo /var/backups/nguzopay-incoming",restrict PASTE_PRIMARY_nguzopay_backup.pub_LINE_HERE' \
  > /home/nguzobackup/.ssh/authorized_keys
chown nguzobackup: /home/nguzobackup/.ssh/authorized_keys && chmod 600 /home/nguzobackup/.ssh/authorized_keys

# Restore tools and the decryption key
mkdir -p /usr/local/share/nguzopay
cp deploy/backup/manifest.sql /usr/local/share/nguzopay/
install -m 750 deploy/backup/nguzopay-restore /usr/local/sbin/
install -m 750 deploy/backup/standby-prune /usr/local/sbin/nguzopay-standby-prune
echo '30 2 * * * root /usr/local/sbin/nguzopay-standby-prune' > /etc/cron.d/nguzopay-prune
nano /etc/nguzopay/backup-age.key           # paste the PRIVATE key file from C1
chmod 400 /etc/nguzopay/backup-age.key
```

**✔ Check:** `nguzopay-deploy --status` shows `server role: standby` and Horizon `inactive`; `grep -v '^#' /etc/cron.d/nguzopay` shows no active lines.

### D4. Switch the backups on (primary) and test a restore (standby)

On the **primary**:

```bash
ssh-keyscan -H $STANDBY_IP >> /root/.ssh/known_hosts
/usr/local/sbin/nguzopay-backup hourly && tail -n 5 /var/log/nguzopay-backup.log
sed -i '/nguzopay-backup/ s/^# //' /etc/cron.d/nguzopay      # backups on: hourly at :05, daily at 01:40
```

On the **standby**:

```bash
ls -l /var/backups/nguzopay-incoming/        # one backup set
nguzopay-restore --test                      # restore into a test database and compare
```

**✔ Check:** the restore test ends with the manifest matching and the ledger balanced; Healthchecks
shows a green hourly ping. Run `/usr/local/sbin/nguzopay-backup daily` once on the primary and check
the bucket has the set and the daily check is green.

---

## Part E. Go-live checklist

- [ ] B14 smoke tests all pass; `nguzopay:security-check` is all OK; test email and SMS arrive.
- [ ] Two founding platform admins created (B15), both with two-step verification.
- [ ] The other apps on the server still work.
- [ ] SSL Labs grade A or A+ for `dev.nguzo.co.tz`.
- [ ] Vercel portal points at `https://dev.nguzo.co.tz` (B12) and sign-in works.
- [ ] Payment provider callback URLs in each provider's dashboard point to `https://dev.nguzo.co.tz/...` (B17).
- [ ] `nguzopay:sandbox:run` passes for every live mobile-money provider (B17); Admin → Integrations shows them ready.
- [ ] Hourly and daily backups green in Healthchecks; restore test passed on the standby.
- [ ] `APP_KEY`, `VAULT_KEY_V1`, database and Redis passwords and the age private key are in the
      offline escrow (DRP §7).
- [ ] Standby: same release as the primary (`nguzopay-deploy --status` on both), services and cron off,
      certificates present.
- [ ] CRDB: both public IPs given (primary and standby), allow-lists filled in Nginx and `.env`, IPsec
      tunnel agreed (`docs/04-deployment/deploy-ubuntu-24.md` §13).
- [ ] Deployment recorded in the deployment log (`docs/04-deployment/README.md`).

---

## Part F. Every release after the first: one command

On the **primary**, then on the **standby**:

```bash
sudo nguzopay-deploy
```

With no argument it deploys the tip of `main` (fetched from origin first, so a stale local branch
is never used), logs everything to `/var/log/nguzopay-deploy.log`, and on the standby skips the
backup and stops Horizon again afterwards. Portal changes are deployed by Vercel (push to the
portal repo), not by this command.

Prefer a named release? Tag it in the API repo (`git tag v1.0.1 && git push origin v1.0.1`) and
pass the tag to the same command — it also accepts a commit SHA.

| You want | Command |
|---|---|
| Deploy the tip of `main` | `sudo nguzopay-deploy` |
| Deploy a named tag | `sudo nguzopay-deploy v1.0.1` |
| Undo the last deploy | `sudo nguzopay-deploy --rollback` |
| What is live? | `sudo nguzopay-deploy --status` |

What happens:

- **API** (about a minute): backup → maintenance mode → checkout tag → `composer install` → security
  check → migrate → reload PHP → restart Horizon → back online → health check. If any step fails, the
  previous tag is put back and the API comes back up.
- **Rollback** puts the code back only. **It does not undo database migrations.** If a migration damaged
  data, restore the `predeploy` backup taken just before it.

If the config files in `deploy/` changed in the new release (Nginx, PHP, systemd, cron, backup), copy
the changed file again after the deploy, using the step that installed it (B7, B9, B10, B13, C2).
If `deploy/scripts/` changed, reinstall the commands first (B10).

Record each release in the deployment log.

### Useful commands

| Task | Command |
|---|---|
| Maintenance mode on / off | `sudo -u nguzopay php /var/www/nguzopay_api/artisan down --retry=60` / `... up` |
| API log | `tail -f /var/www/nguzopay_api/storage/logs/laravel-$(date +%F).log` |
| Deploy log | `tail -n 50 /var/log/nguzopay-deploy.log` |
| Nginx logs | `/var/log/nginx/nguzopay-api.*.log` |
| Queues | `sudo -u nguzopay php /var/www/nguzopay_api/artisan horizon:status`; failed jobs: `... queue:failed` |
| Backups | `tail /var/log/nguzopay-backup.log` |
| Change `.env` | edit `/var/www/nguzopay_api/.env`, then `sudo -u nguzopay php /var/www/nguzopay_api/artisan optimize && systemctl reload php8.3-fpm && sudo -u nguzopay php /var/www/nguzopay_api/artisan horizon:terminate`; copy the same change to the standby |
| OS updates | security updates are automatic; monthly `apt full-upgrade` and reboot in a change window (POL-006), agreed with the other apps' owners |
| Quarterly restore test | standby: `nguzopay-restore --test` (keep the output) |

### Troubleshooting

| Symptom | Likely cause and fix |
|---|---|
| `Files in ... were changed by hand` | Someone edited code on the server. `git -C /var/www/nguzopay_api status` shows what; undo it (`git checkout -- <file>`) or commit it in the repo and release a new tag. Never edit code on the server. |
| `git fetch` asks for a password or is refused | root lost its GitHub access (expired token or removed key). Fix root's access, then deploy again. |
| Deploy stops at the security check | Read the `FAIL` rows: each one names the `.env` setting to fix. Fix it and deploy again (the previous version is already back up). |
| `https://dev.nguzo.co.tz` gives 502 | PHP-FPM or the socket: `systemctl status php8.3-fpm`, `ls /run/php/nguzopay.sock`, `tail /var/log/php8.3-fpm-nguzopay.log`. |
| 403 on everything for the API | Nginx cannot read `public/`: run the `setfacl` lines in B4 again. |
| Portal loads but sign-in fails / "NguzoPay API is not reachable" | In Vercel, `API_URL` must be `https://dev.nguzo.co.tz` (redeploy after changing it); `curl -s https://dev.nguzo.co.tz/up` must answer 200. `CORS_ALLOWED_ORIGINS` in `.env` must equal `https://pay.nguzo.co.tz` exactly. |
| Sign-in answers 429 "Too many requests" for many merchants, or audit logs show Vercel IPs | The portal secret doesn't match: `PORTAL_PROXY_SECRET` must be the same in Vercel (then redeploy the portal), the API `.env` (then deploy or `config:cache`) and `/etc/nginx/snippets/nguzopay-portal-secret.conf` (then `nginx -t && systemctl reload nginx`). |
| Business logos do not show | `storage/app/public` ACL: run the `setfacl` lines in B4 again. |
| SMS/OTP not arriving, payments stuck "pending" | Horizon is not running: `horizon:status`, `systemctl restart nguzopay-horizon`. |
| Payouts sent via Azampay or Snippe stay "processing" | The scheduler is not running (`nguzopay:payouts:check-rails` every 5 minutes asks the provider). Run it once by hand: `sudo -u nguzopay php /var/www/nguzopay_api/artisan nguzopay:payouts:check-rails`. |
| Snippe callbacks refused (401) | See B17. |
| "Permission denied" on storage or logs | `chown -R nguzopay: /var/www/nguzopay_api/storage /var/www/nguzopay_api/bootstrap/cache`. Run artisan only as `sudo -u nguzopay`, never as root. |
| CRDB says calls are refused (403) | Their source IP is missing from `/etc/nginx/snippets/nguzopay-allow-crdb.conf` **or** `CRDB_ALLOWED_IPS` in `.env`. Both lists must have it. |
| Certificate expired | `certbot renew` and `systemctl list-timers | grep certbot` (primary only). |
| Backup ping missing | `tail -n 50 /var/log/nguzopay-backup.log`. Usual causes: standby unreachable over SSH, `rclone` key expired, disk full (`df -h`). |

---

*These scripts and config files have not yet been run end to end on the real servers. When something
differs on the first run, fix the file in `deploy/`, update this guide, and commit both together.*
