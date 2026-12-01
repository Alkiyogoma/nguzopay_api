# NguzoPay deployment guide (Ubuntu 24.04 VPS, Nginx, PostgreSQL)

Step-by-step, copy-paste guide to put NguzoPay live on the Contabo **primary** server and prepare the
**standby** server. Follow the steps in order. Each step says where to run it and how to check it
worked (**✔ Check**). Do not skip a check: the next step assumes it passed.

- API (this repo, `Alkiyogoma/nguzopay_api`): Laravel 12 on PHP 8.3-FPM, Horizon queue workers, cron scheduler.
- Portal (`Alkiyogoma/nguzopay`): Next.js 15 on Node 22, behind Nginx.
- Data: PostgreSQL 16 and Redis, both on localhost only.
- All config files and scripts used below are in this repo under [`deploy/`](deploy/).
- Background, reasons and the DR design: `docs/04-deployment/deploy-ubuntu-24.md` (reference) and
  the DRP (NGZ-PLN-DRP-010 v1.6).

```
Internet ─443─> Nginx ─┬─ PORTAL_HOST ─> Next.js 127.0.0.1:3000 ──┐ API_URL
                       ├─ API_HOST ────> PHP-FPM (Laravel) <──────┘ 127.0.0.1:8081 (internal)
CRDB/NMB ─IPsec─> /api/v1/billers/*  (Nginx allow-list + app IP list)
                  PostgreSQL 16 · Redis · Horizon · cron   ── hourly encrypted backup ─> standby
```

Time needed: about half a day for the primary, two hours for the standby.

---

## Part A. Before you start

### A1. Have these ready

- [ ] **Two Contabo VPS** with Ubuntu 24.04: primary and standby (4 vCPU, 8 GB RAM, 100 GB+ SSD each).
      Note both public IPs.
- [ ] **DNS**: A (and AAAA if you use IPv6) records for the API host and the portal host pointing to
      the **primary** IP, TTL 300 seconds. Hosts: API `dev.nguzo.co.tz`, portal `pay.nguzo.co.tz`.
- [ ] **Release tags** on both repos, e.g. `v1.0.0`. Production always deploys a tag, never `main`.
- [ ] **Your SSH public key** on your laptop (`~/.ssh/id_ed25519.pub`) and the **fixed IP** you
      administer from (office or VPN). This is `ADMIN_IP` below.
- [ ] **Secrets** (keep them in the password manager, never in git, chat or email): database password,
      Redis password, mail account, DarSMS API key, live payment provider keys, CRDB public key and
      institution ID, CRDB/NMB source IP addresses.
- [ ] **Off-site backup bucket** (S3-compatible, e.g. Backblaze B2 or Wasabi, outside Contabo) with a
      30-day lifecycle rule and an access key that **cannot delete**.
- [ ] **Healthchecks.io** (or similar) account with two checks: "nguzopay hourly backup" (period 1 h)
      and "nguzopay daily backup" (period 1 day). Copy both ping URLs.
- [ ] On your laptop: `age` installed (`brew install age` on macOS).

### A2. Set your values (every new SSH session)

Every command below uses these variables. Paste this block, with your values, each time you open a
new SSH session on a server:

```bash
export API_HOST=dev.nguzo.co.tz
export PORTAL_HOST=pay.nguzo.co.tz
export ADMIN_IP=203.0.113.10          # where you SSH from
export PRIMARY_IP=198.51.100.20
export STANDBY_IP=198.51.100.30
export TAG=v1.0.0                     # API release tag
export PORTAL_TAG=v1.0.0              # portal release tag
export ADMIN_USER=albogast            # your Linux login name (not root)
```

---

## Part B. Primary server

### B1. First login and your admin user

**Run on:** primary, as `root` (Contabo's initial login).

```bash
ssh root@$PRIMARY_IP
# then on the server (set the variables from A2 first):
adduser $ADMIN_USER
usermod -aG sudo $ADMIN_USER
mkdir -p /home/$ADMIN_USER/.ssh
cp /root/.ssh/authorized_keys /home/$ADMIN_USER/.ssh/ 2>/dev/null || nano /home/$ADMIN_USER/.ssh/authorized_keys   # paste your public key
chown -R $ADMIN_USER: /home/$ADMIN_USER/.ssh && chmod 700 /home/$ADMIN_USER/.ssh && chmod 600 /home/$ADMIN_USER/.ssh/authorized_keys
```

**✔ Check:** in a **new** terminal on your laptop, `ssh $ADMIN_USER@<primary IP>` works and
`sudo whoami` prints `root`. Keep the root session open until this works.

From now on, work as your admin user, never as root.

### B2. Lock down SSH

**Run on:** primary.

```bash
sudo tee /etc/ssh/sshd_config.d/10-nguzo.conf >/dev/null <<EOF
PermitRootLogin no
PasswordAuthentication no
KbdInteractiveAuthentication no
AllowUsers $ADMIN_USER
EOF
sudo sshd -t && sudo systemctl reload ssh
```

**✔ Check:** open another new terminal and log in again as `$ADMIN_USER`. `ssh root@<primary IP>`
must now be refused.

### B3. Updates, time zone, base tools

```bash
sudo apt update && sudo apt -y full-upgrade
sudo timedatectl set-timezone Africa/Dar_es_Salaam
sudo hostnamectl set-hostname ngz-prod-01
sudo apt -y install ufw fail2ban unattended-upgrades needrestart curl git unzip acl rsync nano
sudo dpkg-reconfigure -plow unattended-upgrades      # answer "Yes": security updates install automatically
sudo reboot                                          # if a new kernel was installed
```

**✔ Check:** after reconnecting, `timedatectl` shows `Africa/Dar_es_Salaam` and
`systemctl is-active fail2ban` prints `active` (Ubuntu turns on the SSH jail by default).

### B4. Firewall

```bash
sudo ufw default deny incoming
sudo ufw default allow outgoing
sudo ufw allow from $ADMIN_IP to any port 22 proto tcp
sudo ufw allow 80,443/tcp
sudo ufw enable
```

**✔ Check:** `sudo ufw status` shows 22 only from `ADMIN_IP`, and 80 and 443 open. You are still
logged in. (If you lose access, use the Contabo VNC console and `sudo ufw disable`.)

Ports 80/443 must be open to everyone because the portal and the payment provider callbacks are
public. The bank endpoints are restricted inside Nginx and the app (step B11).

### B5. Swap (if the server has none)

```bash
free -h    # if "Swap:" shows 0B:
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

### B6. Install the software

```bash
sudo apt -y install nginx postgresql-16 redis-server age rclone certbot \
  php8.3-fpm php8.3-cli php8.3-pgsql php8.3-mbstring php8.3-xml php8.3-curl \
  php8.3-zip php8.3-bcmath php8.3-intl php8.3-opcache php8.3-readline

# Composer
curl -sS https://getcomposer.org/installer -o /tmp/composer-setup.php
sudo php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer

# Node.js 22 LTS (for the portal)
curl -fsSL https://deb.nodesource.com/setup_22.x -o /tmp/nodesource_setup.sh
sudo bash /tmp/nodesource_setup.sh && sudo apt -y install nodejs
```

**✔ Check:**

```bash
php -v | head -1        # PHP 8.3.x
psql --version          # 16.x
node -v                 # v22.x
composer --version
nginx -v; redis-cli ping   # PONG
```

### B7. The `nguzopay` app user and GitHub access

The app runs as its own user, `nguzopay`, which owns everything under `/srv/nguzopay`.

```bash
sudo adduser --system --group --home /srv/nguzopay --shell /bin/bash nguzopay
sudo -u nguzopay mkdir -p /srv/nguzopay/{api/{releases,shared},portal/{releases,shared},bin,src,.ssh}
sudo -u nguzopay ssh-keygen -t ed25519 -f /srv/nguzopay/.ssh/github_api    -N '' -C ngz-prod-api
sudo -u nguzopay ssh-keygen -t ed25519 -f /srv/nguzopay/.ssh/github_portal -N '' -C ngz-prod-portal
sudo -u nguzopay tee /srv/nguzopay/.ssh/config >/dev/null <<'EOF'
Host github-api
  HostName github.com
  User git
  IdentityFile ~/.ssh/github_api
  IdentitiesOnly yes
Host github-portal
  HostName github.com
  User git
  IdentityFile ~/.ssh/github_portal
  IdentitiesOnly yes
EOF
sudo chmod 600 /srv/nguzopay/.ssh/config
sudo cat /srv/nguzopay/.ssh/github_api.pub /srv/nguzopay/.ssh/github_portal.pub
```

On GitHub, add each public key as a **read-only deploy key** (repo → Settings → Deploy keys → Add,
"Allow write access" unticked):

- `github_api.pub` → `Alkiyogoma/nguzopay_api`
- `github_portal.pub` → `Alkiyogoma/nguzopay`

(GitHub allows one deploy key per repo, which is why there are two keys and two host names. The deploy
scripts clone from `github-api:` and `github-portal:`.)

```bash
sudo -u nguzopay ssh -o StrictHostKeyChecking=accept-new -T github-api      # accept GitHub's key
sudo -u nguzopay ssh -T github-portal
```

**✔ Check:** both print `Hi Alkiyogoma/...! You've successfully authenticated`.

Now get a copy of the API repo on the server. It is the source of the config files used in the
next steps:

```bash
sudo -u nguzopay git clone git@github-api:Alkiyogoma/nguzopay_api.git /srv/nguzopay/src/nguzopay_api
sudo -u nguzopay git -C /srv/nguzopay/src/nguzopay_api checkout --quiet $TAG
cd /srv/nguzopay/src/nguzopay_api       # all "deploy/..." paths below are relative to this folder
```

### B8. PostgreSQL

Pick a strong database password (password manager, 32+ characters, letters and digits only to keep
`.env` simple).

```bash
sudo -u postgres psql <<'SQL'
CREATE ROLE nguzopay LOGIN PASSWORD 'PASTE_DB_PASSWORD_HERE';
CREATE DATABASE nguzopay OWNER nguzopay ENCODING 'UTF8' TEMPLATE template0;
REVOKE ALL ON DATABASE nguzopay FROM PUBLIC;
SQL

sudo tee /etc/postgresql/16/main/conf.d/nguzopay.conf >/dev/null <<'EOF'
shared_buffers = 2GB
effective_cache_size = 6GB
work_mem = 16MB
log_connections = on
log_disconnections = on
log_min_duration_statement = 1000
EOF
sudo systemctl restart postgresql
```

Leave `listen_addresses` at its default (`localhost`). Never open 5432 in the firewall.

**✔ Check:** `psql "postgresql://nguzopay:PASSWORD@127.0.0.1/nguzopay" -c 'select 1'` returns `1`,
and `sudo ss -ltnp | grep 5432` shows only `127.0.0.1` / `[::1]`.

### B9. Redis

```bash
sudo nano /etc/redis/redis.conf
```

Set or check these lines:

```
bind 127.0.0.1 -::1
requirepass PASTE_REDIS_PASSWORD_HERE
maxmemory 512mb
maxmemory-policy noeviction
```

```bash
sudo systemctl restart redis-server
```

**✔ Check:** `redis-cli -a 'PASSWORD' --no-auth-warning ping` prints `PONG`; `redis-cli ping`
without the password prints `NOAUTH`.

### B10. PHP settings

```bash
cd /srv/nguzopay/src/nguzopay_api
sudo cp deploy/php/nguzopay-php.ini /etc/php/8.3/fpm/conf.d/99-nguzopay.ini
sudo cp deploy/php/nguzopay-php.ini /etc/php/8.3/cli/conf.d/99-nguzopay.ini
sudo cp deploy/php/nguzopay-fpm-pool.conf /etc/php/8.3/fpm/pool.d/nguzopay.conf
sudo mv /etc/php/8.3/fpm/pool.d/www.conf /etc/php/8.3/fpm/pool.d/www.conf.disabled
sudo php-fpm8.3 -t && sudo systemctl restart php8.3-fpm
```

**✔ Check:** `ls -l /run/php/nguzopay.sock` exists (owner `www-data`).

### B11. API settings (`.env`) and storage

```bash
cd /srv/nguzopay/src/nguzopay_api
sudo -u nguzopay cp -a storage /srv/nguzopay/api/shared/storage
sudo chmod -R 770 /srv/nguzopay/api/shared/storage
sudo -u nguzopay install -m 600 .env.example /srv/nguzopay/api/shared/.env

# Generate the two keys ONCE. Save both in the password manager AND the offline escrow now:
echo "APP_KEY=base64:$(openssl rand -base64 32)"
echo "VAULT_KEY_V1=base64:$(openssl rand -base64 32)"

sudo -u nguzopay nano /srv/nguzopay/api/shared/.env
```

> **Warning:** If `VAULT_KEY_V1` is lost, every provider secret encrypted with it is lost too. The
> standby must use the same `APP_KEY` and `VAULT_KEY_V1`. Never generate new ones for the standby.

In the `.env`, set at least these (with your hosts and secrets):

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:...                       # from above
APP_URL=https://dev.nguzo.co.tz
FRONTEND_URL=https://pay.nguzo.co.tz
CORS_ALLOWED_ORIGINS=https://pay.nguzo.co.tz
TRUSTED_PROXIES=127.0.0.1,::1
BCRYPT_ROUNDS=12

LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=info

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=nguzopay
DB_USERNAME=nguzopay
DB_PASSWORD=...                          # B8

QUEUE_CONNECTION=redis
CACHE_STORE=redis
REDIS_CLIENT=predis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=...                       # B9

MAIL_MAILER=smtp
MAIL_HOST=...
MAIL_PORT=587
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS=no-reply@nguzo.co.tz
MAIL_FROM_NAME=NguzoPay

SMS_DRIVER=darsms
DARSMS_API_KEY=...

VAULT_ACTIVE_KEY=v1
VAULT_KEY_V1=base64:...                  # from above

PAYMENTS_PROVIDERS=...                   # live providers only, never "mock"
PAYMENTS_REQUIRE_ACTIVE_BUSINESS=true
PAYMENTS_WEBHOOK_URL=https://dev.nguzo.co.tz
SNIPPE_ACCEPT_LEGACY_SIGNATURE=false     # once Snippe sends timestamped signatures

CRDB_INSTITUTION_ID=...
CRDB_ALLOWED_IPS=...                     # CRDB's source addresses, comma-separated
NMB_ALLOWED_IPS=...                      # if NMB is configured
```

Fill in the provider sections (Azampay, Selcom, Snippe, CRDB, NMB) for the providers you go live with.
`.env.example` explains each one. Lines you don't need can stay empty.

**✔ Check:** `sudo -u nguzopay grep -cE '^(APP_KEY|VAULT_KEY_V1)=base64:' /srv/nguzopay/api/shared/.env`
prints `2`, and `ls -l /srv/nguzopay/api/shared/.env` shows `-rw------- nguzopay nguzopay`.

### B12. Nginx and HTTPS certificates

Certificates come first, through a temporary port-80-only site:

```bash
sudo rm -f /etc/nginx/sites-enabled/default
sudo mkdir -p /var/www/letsencrypt
sudo tee /etc/nginx/sites-available/nguzopay-acme.conf >/dev/null <<EOF
server {
    listen 80;
    listen [::]:80;
    server_name $API_HOST $PORTAL_HOST;
    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }
    location / { return 404; }
}
EOF
sudo ln -sf /etc/nginx/sites-available/nguzopay-acme.conf /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx

sudo certbot certonly --webroot -w /var/www/letsencrypt -d $API_HOST    --agree-tos -m ops@nguzo.co.tz --no-eff-email --deploy-hook "systemctl reload nginx"
sudo certbot certonly --webroot -w /var/www/letsencrypt -d $PORTAL_HOST --agree-tos -m ops@nguzo.co.tz --no-eff-email --deploy-hook "systemctl reload nginx"
```

**✔ Check:** `sudo ls /etc/letsencrypt/live/` lists both hosts. If certbot fails, the DNS record
does not point to this server yet (`dig +short $API_HOST`), or port 80 is blocked.

Now install the real sites:

```bash
cd /srv/nguzopay/src/nguzopay_api
sudo rm /etc/nginx/sites-enabled/nguzopay-acme.conf
sudo cp deploy/nginx/snippets/*.conf /etc/nginx/snippets/
sudo cp deploy/nginx/nguzopay-api.conf deploy/nginx/nguzopay-portal.conf /etc/nginx/sites-available/
sudo sed -i "s/api.example.co.tz/$API_HOST/g; s/pay.example.co.tz/$PORTAL_HOST/g" /etc/nginx/sites-available/nguzopay-{api,portal}.conf
sudo ln -sf /etc/nginx/sites-available/nguzopay-api.conf /etc/nginx/sites-enabled/
sudo ln -sf /etc/nginx/sites-available/nguzopay-portal.conf /etc/nginx/sites-enabled/
```

Bank allow-lists: add CRDB's (and NMB's) source addresses **above** the `deny all;` line:

```bash
sudo nano /etc/nginx/snippets/nguzopay-allow-crdb.conf     # e.g.  allow 196.x.x.x;
sudo nano /etc/nginx/snippets/nguzopay-allow-nmb.conf
sudo nginx -t && sudo systemctl reload nginx
```

Until the addresses are added, the bank endpoints answer 403. That is the safe default.

**✔ Check:** `sudo nginx -t` says `syntax is ok`, and `sudo certbot renew --dry-run` succeeds.
(The API answers 502 until the first deploy in B14. That is expected.)

### B13. Deploy scripts, sudo rule, services and cron

```bash
cd /srv/nguzopay/src/nguzopay_api
sudo install -o nguzopay -g nguzopay -m 750 deploy/scripts/deploy-api.sh deploy/scripts/deploy-portal.sh /srv/nguzopay/bin/
sudo install -m 440 deploy/scripts/sudoers-nguzopay /etc/sudoers.d/nguzopay
sudo visudo -cf /etc/sudoers.d/nguzopay
sudo cp deploy/systemd/nguzopay-horizon.service deploy/systemd/nguzopay-portal.service /etc/systemd/system/
sudo systemctl daemon-reload
```

The cron file (scheduler and backups) is installed in B16, after the first deploy and the backup
setup, so it does not run against an empty release.

### B14. First API deploy

```bash
sudo -u nguzopay SKIP_BACKUP=1 /srv/nguzopay/bin/deploy-api.sh $TAG
```

`SKIP_BACKUP=1` is only for this first deploy (nothing to back up yet, and the backup script comes in
Part C). Every later deploy runs without it and takes a backup before migrating.

What the script does: clones the tag into `releases/<timestamp>`, links the shared `.env` and
`storage`, runs `composer install --no-dev`, **runs `php artisan nguzopay:security-check` and stops
if any setting is unsafe**, caches config and routes, runs migrations, switches `current` to the new
release, reloads PHP-FPM, and checks `/up`.

**✔ Check:** the script ends with `health /up: 200` and `Live: v1.0.0 ...`. If the security check
fails, it prints a table with `FAIL` rows and the fix. Correct the `.env` and run the deploy again.

Start the queue workers:

```bash
sudo systemctl enable --now nguzopay-horizon
sudo -u nguzopay php /srv/nguzopay/api/current/artisan horizon:status     # Horizon is running.
```

### B15. Portal

```bash
sudo -u nguzopay tee /srv/nguzopay/portal/shared/portal.env >/dev/null <<EOF
NODE_ENV=production
API_URL=http://127.0.0.1:8081
NEXT_PUBLIC_API_URL=https://$API_HOST
PORTAL_PROXY_HOPS=1
EOF
sudo chmod 600 /srv/nguzopay/portal/shared/portal.env

sudo systemctl enable nguzopay-portal        # enabled now; the deploy script starts it
sudo -u nguzopay /srv/nguzopay/bin/deploy-portal.sh $PORTAL_TAG
```

The build takes a few minutes. `NEXT_PUBLIC_API_URL` is built into the portal, so after changing
it you must deploy again (a restart is not enough).

**✔ Check:** the script ends with `portal: 200`. In a browser, `https://<PORTAL_HOST>/login` shows the
sign-in page with a valid padlock.

### B16. Scheduler cron

The backup lines in this file need Part C, so comment them out for now and switch them on in C3:

```bash
cd /srv/nguzopay/src/nguzopay_api
sudo install -m 644 deploy/cron/nguzopay /etc/cron.d/nguzopay
sudo sed -i '/nguzopay-backup/ s/^/# /' /etc/cron.d/nguzopay
```

**✔ Check:** within two minutes, `sudo -u nguzopay tail -n 5 /srv/nguzopay/api/shared/storage/logs/laravel-$(date +%F).log`
shows no scheduler errors.

### B17. Smoke test and first admins

```bash
A=/srv/nguzopay/api/current/artisan
sudo -u nguzopay php $A nguzopay:security-check                 # all OK
curl -sI https://$API_HOST/up | head -1                         # HTTP/2 200
curl -s -o /dev/null -w '%{http_code}\n' https://$API_HOST/.env                      # 403 or 404
curl -s -o /dev/null -w '%{http_code}\n' https://$API_HOST/horizon                   # 403
curl -s -o /dev/null -w '%{http_code}\n' -X POST https://$API_HOST/api/v1/billers/crdb   # 403 (not a CRDB IP)
curl -sI https://$PORTAL_HOST/login | grep -iE 'strict-transport|content-security'
sudo -u nguzopay php $A nguzopay:sms-test 07XXXXXXXX             # your phone receives an SMS
```

Then, in the portal: sign up two staff accounts (verify email and phone), and make them platform
admins. KYC approval needs two different admins (maker-checker):

```bash
sudo -u nguzopay php $A nguzopay:admin ops1@nguzo.co.tz
sudo -u nguzopay php $A nguzopay:admin ops2@nguzo.co.tz
```

Check from outside: `https://www.ssllabs.com/ssltest/` for both hosts (target A or A+).

---

## Part C. Backups (primary)

These implement DRP §7: hourly encrypted copy to the standby (RPO 1 hour), daily copy outside Contabo,
and a backup before every deploy. Do C1 and C2 now, and finish C3 after Part D (the standby must exist).
Also keep **Contabo Auto Backup** switched on in the Contabo panel.

### C1. Backup encryption key (on your laptop, once)

```bash
age-keygen -o nguzopay-backup-age.key        # prints "Public key: age1..."
```

- The **private** key file goes to the standby (step D3) and to the **offline escrow** (two copies,
  dual control). Without it no backup can ever be restored. Do not keep it on the primary.
- The **public** key (`age1...`) goes on the primary:

```bash
sudo mkdir -p /etc/nguzopay
echo 'age1...PASTE_PUBLIC_KEY' | sudo tee /etc/nguzopay/backup-age.pub
```

### C2. Install the backup job

```bash
cd /srv/nguzopay/src/nguzopay_api
sudo mkdir -p /var/backups/nguzopay /usr/local/share/nguzopay
sudo cp deploy/backup/manifest.sql /usr/local/share/nguzopay/
sudo install -m 750 deploy/backup/nguzopay-backup /usr/local/sbin/
sudo install -m 600 deploy/backup/backup.env.example /etc/nguzopay/backup.env
sudo ssh-keygen -t ed25519 -f /root/.ssh/nguzopay_backup -N '' -C nguzopay-backup
sudo cat /root/.ssh/nguzopay_backup.pub          # needed in D3
sudo rclone config                                # new remote named "offsite": your S3-compatible bucket + no-delete key
sudo nano /etc/nguzopay/backup.env
```

In `backup.env` set `STANDBY_HOST=<standby IP>`, `OFFSITE_REMOTE=offsite:<bucket>/daily`, and the two
Healthchecks ping URLs.

**✔ Check:** `sudo rclone lsd offsite:` lists your bucket.

C3 (switch the backups on) comes after the standby is ready. See D4.

---

## Part D. Standby server

The standby runs the same software and the same release, with its services **stopped**. It receives
the hourly backups. In a disaster, the latest backup is restored there and the services are started
(DRP §10.1).

### D1. Build it like the primary

On the standby, do **B1 to B13** with these differences:

| Step | Difference on the standby |
|---|---|
| B1–B4 | Hostname `ngz-standby-01`. In B2 write `AllowUsers $ADMIN_USER nguzobackup` (the backup account created in D3 must be allowed to log in). In B4 also run `sudo ufw allow from $PRIMARY_IP to any port 22 proto tcp` (backups arrive over SSH). |
| B7 | Create new deploy keys (`-C ngz-standby-api`, `-C ngz-standby-portal`) and add them to GitHub too. |
| B8, B9 | Same database and Redis passwords as the primary (the restored `.env` must work there). |
| B11 | Copy the primary's `.env` **exactly** (same `APP_KEY` and `VAULT_KEY_V1`). Do not generate new keys. |
| B12 | **Do not run certbot** (DNS points to the primary). Copy the certificates instead, see D2. |

### D2. Certificates for the standby

On the **primary**:

```bash
sudo tar -C / -czf /tmp/le.tgz etc/letsencrypt && sudo chown $ADMIN_USER /tmp/le.tgz
scp /tmp/le.tgz $ADMIN_USER@$STANDBY_IP:/tmp/ && rm /tmp/le.tgz
```

The `scp` above only works if the primary can SSH to the standby as your admin user. If it can't,
copy the file through your laptop with two `scp` commands.

On the **standby**:

```bash
sudo tar -C / -xzf /tmp/le.tgz && rm /tmp/le.tgz
sudo systemctl disable --now certbot.timer       # renewals happen on the primary; restores bring fresh certs
```

Then finish B12 from "Now install the real sites" (copy the sites and snippets, run the `sed`,
enable both sites, add the bank allow-lists, run `nginx -t`).

### D3. Release, services off, receiving account

```bash
# Same tags as the primary. ALWAYS use SKIP_BACKUP=1 on the standby (it does not back itself up).
sudo -u nguzopay SKIP_BACKUP=1 /srv/nguzopay/bin/deploy-api.sh $TAG
sudo -u nguzopay tee /srv/nguzopay/portal/shared/portal.env >/dev/null <<EOF
NODE_ENV=production
API_URL=http://127.0.0.1:8081
NEXT_PUBLIC_API_URL=https://$API_HOST
PORTAL_PROXY_HOPS=1
EOF
sudo chmod 600 /srv/nguzopay/portal/shared/portal.env
sudo -u nguzopay /srv/nguzopay/bin/deploy-portal.sh $PORTAL_TAG

# Standby mode: no workers, no portal, no scheduler, no backups.
sudo systemctl disable --now nguzopay-horizon nguzopay-portal
cd /srv/nguzopay/src/nguzopay_api
sudo install -m 644 deploy/cron/nguzopay /etc/cron.d/nguzopay
sudo sed -i 's/^\* \* \* \* \* nguzopay/# &/; /nguzopay-backup/ s/^/# /' /etc/cron.d/nguzopay
```

Receiving account (write-only, so the primary can add backups but never read or delete them):

```bash
sudo adduser --disabled-password --gecos '' nguzobackup
sudo install -d -o nguzobackup -m 700 /var/backups/nguzopay-incoming
sudo install -d -o nguzobackup -m 700 /home/nguzobackup/.ssh
echo 'command="/usr/bin/rrsync -wo /var/backups/nguzopay-incoming",restrict PASTE_PRIMARY_nguzopay_backup.pub_LINE_HERE' \
  | sudo tee /home/nguzobackup/.ssh/authorized_keys
sudo chown nguzobackup: /home/nguzobackup/.ssh/authorized_keys && sudo chmod 600 /home/nguzobackup/.ssh/authorized_keys

# Restore tools and the decryption key
sudo mkdir -p /etc/nguzopay /usr/local/share/nguzopay
sudo cp deploy/backup/manifest.sql /usr/local/share/nguzopay/
sudo install -m 750 deploy/backup/nguzopay-restore /usr/local/sbin/
sudo install -m 750 deploy/backup/standby-prune /usr/local/sbin/nguzopay-standby-prune
echo '30 2 * * * root /usr/local/sbin/nguzopay-standby-prune' | sudo tee /etc/cron.d/nguzopay-prune
sudo nano /etc/nguzopay/backup-age.key           # paste the PRIVATE key file from C1
sudo chmod 400 /etc/nguzopay/backup-age.key
```

**✔ Check:** `systemctl is-active nguzopay-horizon nguzopay-portal` prints `inactive` twice, and
`grep -v '^#' /etc/cron.d/nguzopay` shows no active lines.

### D4. Switch the backups on (primary) and test a restore (standby)

On the **primary**:

```bash
sudo ssh-keyscan -H $STANDBY_IP | sudo tee -a /root/.ssh/known_hosts >/dev/null
sudo /usr/local/sbin/nguzopay-backup hourly && sudo tail -n 5 /var/log/nguzopay-backup.log
sudo sed -i '/nguzopay-backup/ s/^# //' /etc/cron.d/nguzopay      # backups on: hourly at :05, daily at 01:40
```

On the **standby**:

```bash
sudo ls -l /var/backups/nguzopay-incoming/                 # one backup set
sudo /usr/local/sbin/nguzopay-restore --test               # restore into a test database and compare
```

**✔ Check:** the restore test ends with the manifest matching and the ledger balanced. Healthchecks
shows a green ping for the hourly check. Run `sudo /usr/local/sbin/nguzopay-backup daily` once on the
primary and check that the bucket has the set and the daily check is green.

---

## Part E. Go-live checklist

- [ ] B17 smoke tests all pass; `nguzopay:security-check` is all OK.
- [ ] SSL Labs grade A or A+ for both hosts.
- [ ] Two platform admins exist and both have signed in with two-step verification.
- [ ] Payment provider callback URLs in each provider's dashboard point to `https://<API host>/...`.
- [ ] Hourly and daily backups green in Healthchecks; restore test passed on the standby.
- [ ] `APP_KEY`, `VAULT_KEY_V1`, database and Redis passwords and the age private key are in the
      offline escrow (DRP §7).
- [ ] Standby: same release as the primary, services and cron off, certificates present.
- [ ] CRDB: both public IPs given (primary and standby), allow-lists filled in Nginx and `.env`,
      IPsec tunnel agreed (`docs/04-deployment/deploy-ubuntu-24.md` §13).
- [ ] Deployment recorded in the deployment log (`docs/04-deployment/README.md`).

---

## Part F. Everyday operations

### Release a new version

1. Tag the release in git (`git tag v1.0.1 && git push origin v1.0.1`) in the repo that changed.
2. **Primary:**
   ```bash
   sudo -u nguzopay /srv/nguzopay/bin/deploy-api.sh v1.0.1          # takes a backup first, then migrates
   sudo -u nguzopay /srv/nguzopay/bin/deploy-portal.sh v1.0.1       # if the portal changed
   ```
3. **Standby** (same tags, so failover never waits for a build):
   ```bash
   sudo -u nguzopay SKIP_BACKUP=1 /srv/nguzopay/bin/deploy-api.sh v1.0.1
   sudo -u nguzopay /srv/nguzopay/bin/deploy-portal.sh v1.0.1
   sudo systemctl stop nguzopay-portal nguzopay-horizon             # deploy restarts the portal; keep it off
   ```
4. If the config files in `deploy/` changed, `git -C /srv/nguzopay/src/nguzopay_api fetch --tags && git -C /srv/nguzopay/src/nguzopay_api checkout <tag>`
   on both servers and copy the changed file again (the step that installed it says where).
5. Record it in the deployment log.

### Roll back

```bash
sudo -u nguzopay /srv/nguzopay/bin/deploy-api.sh --rollback
sudo -u nguzopay /srv/nguzopay/bin/deploy-portal.sh --rollback
```

Rollback switches the code only. **It does not undo database migrations.** If a migration damaged
data, restore the `predeploy` backup taken just before it (see `deploy/backup/nguzopay-restore`).

### Useful commands

| Task | Command |
|---|---|
| Maintenance mode on / off | `sudo -u nguzopay php /srv/nguzopay/api/current/artisan down --retry=60` / `... up` |
| Which release is live | `cat /srv/nguzopay/api/current/REVISION /srv/nguzopay/portal/current/REVISION` |
| API log | `sudo -u nguzopay tail -f /srv/nguzopay/api/shared/storage/logs/laravel-$(date +%F).log` |
| Nginx logs | `/var/log/nginx/nguzopay-api.*.log`, `/var/log/nginx/nguzopay-portal.*.log` |
| Portal log | `sudo journalctl -u nguzopay-portal -f` |
| Queues | `... artisan horizon:status`, failed jobs: `... artisan queue:failed` |
| Backups | `sudo tail /var/log/nguzopay-backup.log` |
| Change `.env` | edit `/srv/nguzopay/api/shared/.env`, then `cd /srv/nguzopay/api/current && sudo -u nguzopay php artisan optimize && sudo systemctl reload php8.3-fpm && sudo -u nguzopay php artisan horizon:terminate`; copy the same change to the standby |
| OS updates | security updates are automatic; monthly `sudo apt full-upgrade` and reboot in a change window (POL-006) |
| Quarterly restore test | standby: `sudo /usr/local/sbin/nguzopay-restore --test` (keep the output) |

### Troubleshooting

| Symptom | Likely cause and fix |
|---|---|
| Deploy stops at the security check | Read the `FAIL` rows: each one names the `.env` setting to fix. Fix it and deploy again. |
| `https://API_HOST` gives 502 | PHP-FPM is down or the socket is missing: `sudo systemctl status php8.3-fpm`, `ls /run/php/nguzopay.sock`, `tail /var/log/php8.3-fpm-nguzopay.log`. |
| Portal gives 502 | `sudo systemctl status nguzopay-portal`, `sudo journalctl -u nguzopay-portal -n 50`. Usually a failed build: deploy again or roll back. |
| Portal loads but sign-in fails / "network error" | `API_URL` must be `http://127.0.0.1:8081`; check `curl -s http://127.0.0.1:8081/up`. `CORS_ALLOWED_ORIGINS` must equal the portal's `https://` origin exactly. |
| Email verification links point to the wrong host | The internal vhost pins the API host: check that `sed` in B12 replaced `api.example.co.tz` everywhere. |
| SMS/OTP not arriving, payments stuck "pending" | Horizon is not running: `artisan horizon:status`, `sudo systemctl restart nguzopay-horizon`. |
| "Permission denied" on storage or logs | `sudo chown -R nguzopay: /srv/nguzopay/api/shared/storage && sudo chmod -R 770 /srv/nguzopay/api/shared/storage` |
| CRDB says calls are refused (403) | Their source IP is missing from `/etc/nginx/snippets/nguzopay-allow-crdb.conf` **or** from `CRDB_ALLOWED_IPS` in `.env`. Both lists must have it. |
| Certificate expired | `sudo certbot renew` and check `systemctl list-timers | grep certbot` (primary only). |
| Backup ping missing | `sudo tail -n 50 /var/log/nguzopay-backup.log`. Common causes: standby unreachable over SSH, `rclone` key expired, disk full (`df -h`). |

---

*These scripts and config files have not yet been run end to end on the real servers. When something
differs on the first run, fix the file in `deploy/`, update this guide, and commit both together.*
