# Deploying the Roll Call hub: Hostinger VPS with Laravel Forge

A checklist for putting the hub on a UAMS-paid Hostinger VPS running Ubuntu, managed by Laravel Forge. It takes about 2 hours the first time. Do the steps in order; each ends with a check.

Everything here assumes the hub will hold real UAMS data, so the Hostinger and Forge accounts must be UAMS's (SPEC section 8), and IT Security and the HIPAA Office should have signed off (docs/pilot.md, "Before day 1").

## 0. Decide these first

| Item | Example | Notes |
|---|---|---|
| Web address | `rollcall.example.uams.edu` | Needs a DNS A record pointing at the VPS. |
| Campus and VPN ranges | `192.0.2.0/24, 198.51.100.0/24` | Only these reach the dashboard. Agents at BigScoots can always reach `/api/v1`. |
| Alert and digest recipients | `webservices@...` | Comma-separated. |
| Mail sending | UAMS SMTP relay or a mail service | Needed for alerts and digests. |
| MaxMind GeoLite2 account ID and license key | | Free. A separate license key for the server is cleaner than reusing a laptop's. |

## 1. Create the VPS

1. In Hostinger (UAMS account), create a VPS in a US data center with **Ubuntu 24.04**, at least 2 vCPU, 4 GB memory, 60 GB disk.
2. Turn on Hostinger's snapshot backups if the plan includes them.

**Check:** you can `ssh root@<vps-ip>`.

## 2. Connect it to Forge

1. In Forge (UAMS account), create a server using the **Custom VPS** option with the VPS's IP and root access. Choose an **App server**, **PHP 8.5**, and **PostgreSQL** as the database. Forge installs nginx, PHP, PostgreSQL, Redis, and Supervisor.
2. Give Forge access to the `UAMS-Web/roll-call` repository, which is public (Forge's GitHub connection, with access granted to the UAMS-Web organization, or a deploy key on the repository, both still work).

**Check:** the server shows as active in Forge and `php -v` on the server reports 8.5.

## 3. Create the two database logins

The hub uses two logins so that a compromised app cannot rewrite or delete the audit record (docs/decisions.md, decision 117):

- **`rollcall_owner`** owns the tables. Only migrations and the nightly retention job use it.
- **`rollcall_app`** is what the website and background workers use. It can read and add events and dashboard audit rows, never change or delete them.

On the server, as the `forge` user:

```bash
openssl rand -base64 32   # run twice: one password for each login, and keep both for step 5
sudo -u postgres psql
```

In `psql` (replace the two passwords):

```sql
CREATE ROLE rollcall_owner LOGIN PASSWORD 'OWNER-PASSWORD';
CREATE ROLE rollcall_app LOGIN PASSWORD 'APP-PASSWORD';
CREATE DATABASE roll_call OWNER rollcall_owner;
REVOKE ALL ON DATABASE roll_call FROM PUBLIC;
GRANT CONNECT ON DATABASE roll_call TO rollcall_app;
\c roll_call
ALTER SCHEMA public OWNER TO rollcall_owner;
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
\q
```

If Forge already created a database for the site, either drop it or set it to `OWNER rollcall_owner`; the app login must not own anything.

**Check:** `psql -h 127.0.0.1 -U rollcall_app roll_call -c 'select 1'` connects with the app password.

## 4. Create the site

1. In Forge, add a site for the web address, PHP 8.5, web directory `/public`.
2. Install the repository `UAMS-Web/roll-call`, branch `main`. Do not run the first deploy yet.
3. Request a **Let's Encrypt** certificate for the site once DNS points at the VPS.

## 5. Environment

In Forge's site **Environment** editor, set at least these (generate secrets on the server, never copy them from a laptop):

```ini
APP_NAME="Roll Call"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://rollcall.example.uams.edu
APP_KEY=                      # php artisan key:generate --show

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=roll_call
DB_USERNAME=rollcall_app
DB_PASSWORD=APP-PASSWORD
DB_OWNER_USERNAME=rollcall_owner
DB_OWNER_PASSWORD=OWNER-PASSWORD

SESSION_DRIVER=database
SESSION_TABLE=http_sessions
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
QUEUE_CONNECTION=redis
CACHE_STORE=redis
LOG_STACK=daily               # one file a day, the last 14 kept
LOG_DAILY_DAYS=14

ROLLCALL_AUTH=local           # sso once the Entra ID app registration below exists
ROLLCALL_LOCAL_FALLBACK=false # true only while Entra ID is down: lets operators use password and TOTP
ROLLCALL_ENTRA_CLIENT_ID=
ROLLCALL_ENTRA_CLIENT_SECRET=
ROLLCALL_ENTRA_TENANT_ID=
ROLLCALL_EMAIL_SALT=          # openssl rand -hex 32
ROLLCALL_IP_HASH_SALT=        # openssl rand -hex 32 (a different value)
ROLLCALL_DASHBOARD_ALLOWED_CIDRS=192.0.2.0/24,198.51.100.0/24
ROLLCALL_TRUSTED_PROXIES=     # leave empty unless a load balancer or proxy sits in front of nginx
ROLLCALL_ALERT_EMAILS=webservices@example.uams.edu
ROLLCALL_TEAMS_WEBHOOK=

MAXMIND_ACCOUNT_ID=
MAXMIND_LICENSE_KEY=

MAIL_MAILER=smtp              # plus MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM_ADDRESS
```

Never change these after real data arrives:

- `APP_KEY` encrypts install keys and authenticator secrets, and signs exports. Changing it locks out every agent and user.
- `ROLLCALL_EMAIL_SALT` links people across installs. Changing it splits everyone into new identities.
- `ROLLCALL_IP_HASH_SALT` lets old events match new ones by address. Changing it breaks that.

The hub refuses to store anything while either salt is shorter than 32 characters.

### Microsoft Entra ID sign-in (optional)

Leave `ROLLCALL_AUTH=local` until UAMS IT approves an app registration. Then:

1. In the Azure portal, **Microsoft Entra ID > App registrations > New registration**. Name it "Roll Call". Supported account types: **Accounts in this organizational directory only** (single tenant).
2. Redirect URI: platform **Web**, value `APP_URL/auth/entra/callback`, for example `https://rollcall.example.uams.edu/auth/entra/callback`. It must match `APP_URL` exactly, including `https`.
3. API permissions: Microsoft Graph, delegated, `User.Read` (the default). No admin-only permissions are needed.
4. **Certificates & secrets > New client secret.** Copy the secret value once; note its expiry date, because sign-in stops when it expires.
5. Set `ROLLCALL_ENTRA_CLIENT_ID` (Application (client) ID), `ROLLCALL_ENTRA_TENANT_ID` (Directory (tenant) ID, a GUID), and `ROLLCALL_ENTRA_CLIENT_SECRET`, then `ROLLCALL_AUTH=sso`, and run `php artisan config:cache`.

The hub refuses Microsoft sign-in while the tenant is empty or set to `common`, `organizations`, or `consumers`, because those would let accounts from other organizations reach the callback.

Entra ID never creates hub users or sets roles. Create each person first with `php artisan rollcall:user-create`, using the email that Entra shows as their sign-in name (user principal name). The first Microsoft sign-in binds that Entra account to the hub user; a different Entra account with the same email is refused afterward. To re-bind (for example after an account is recreated in Entra), clear it: `php artisan tinker --execute="App\Models\User::where('email', 'person@example.org')->update(['entra_object_id' => null]);"`.

## 6. Deploy script

Replace the site's deploy script with:

```bash
cd $FORGE_SITE_PATH
git pull origin $FORGE_SITE_BRANCH

$FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader

# Schema changes run as the table owner, then the app login gets exactly its permissions back.
$FORGE_PHP artisan migrate --database=pgsql_owner --force
$FORGE_PHP artisan rollcall:db-grant

$FORGE_PHP artisan config:cache
$FORGE_PHP artisan route:cache
$FORGE_PHP artisan view:cache

# Location data; a failed download keeps the previous copy and does not stop the deploy.
$FORGE_PHP artisan rollcall:geoip-update || echo "GeoLite2 update failed; keeping the previous copy"

# Horizon restarts itself under Supervisor with the new code.
$FORGE_PHP artisan horizon:terminate
```

Run the first deploy.

**Check:** the deploy log ends without errors and `rollcall:db-grant` printed "Granted rollcall_app".

## 7. Background work

1. **Horizon:** in Forge, add a daemon: command `php8.5 artisan horizon`, directory the site path, user `forge`. (Forge's Horizon toggle on the site does the same.)
2. **Scheduler:** enable Forge's scheduler for the site (it runs `php artisan schedule:run` every minute). This drives signals and alerts every 5 minutes, retention at 03:15 Central, digests at 07:00 Central, and the weekly GeoLite2 refresh.

**Check:** `php artisan horizon:status` says running, and `php artisan schedule:list` shows `rollcall-signals`, `rollcall-alerts`, `rollcall-requeue`, `rollcall-retention`, `rollcall-geoip`, and both digests.

## 8. Firewall

In Forge's network settings for the server:

- Keep 80 and 443 open to everyone (agents at BigScoots need 443; the dashboard itself is limited in the app by `ROLLCALL_DASHBOARD_ALLOWED_CIDRS`).
- Limit SSH (22) to campus and VPN ranges if Forge's own connection allows it.

## 9. First run

On the server, in the site directory:

```bash
php artisan rollcall:user-create you@example.uams.edu "Your Name" --role=operator
php artisan rollcall:install-create "dev-site" https://dev-site.example --environment=development
```

Then in the dashboard, from campus:

1. Sign in with the password and the authenticator code (add the printed secret to an authenticator app).
2. On **Networks**, add the real UAMS, VA, ACH, and VPN ranges. Production starts with none (the demo ranges exist only in local demo data).
3. Put the two printed constants in the first pilot site's `wp-config.php` and follow docs/pilot.md, "Rollout steps".

## 10. Backups

- Turn on Forge database backups (to a UAMS-owned storage bucket), daily, keeping at least 30 days. Or run `pg_dump` from cron as `rollcall_owner`.
- Keep the `.env` values (above all `APP_KEY` and both salts) in UAMS's password manager. A database backup is useless without them.
- Test a restore once before the pilot starts.

## 11. Verify

| Check | How | Expect |
|---|---|---|
| App is up | `curl -s -o /dev/null -w '%{http_code}' https://HOST/up` | `200` |
| API refuses unsigned requests | `curl -s -X POST https://HOST/api/v1/events -d '{}'` | `{"status":"unauthorized"}` |
| Dashboard is campus-only | Open `https://HOST/login` off campus (phone on cellular) | 403 |
| Append-only holds for the app login | `psql -h 127.0.0.1 -U rollcall_app roll_call -c "update events set object_label = 'x'"` | `permission denied` |
| Retention works as the owner | `php artisan rollcall:retention --dry-run` | a table of counts |
| Stored events match their digests | `php artisan rollcall:verify-integrity` | `Valid:` and no edited batches |
| Agent can reach the hub | On a pilot site: `wp roll-call test-hub --url=https://SITE` | `HTTP status: 202` |

## 12. Verifying integrity

Every event row carries a hash of its stored fields, and every events batch a digest of those hashes (`docs/api.md`, "Integrity digests").

- `php artisan rollcall:verify-integrity` recomputes them all; `--since=2026-10-01` or `--batch=ID` narrows it. Run it after a restore, before handing over an export, and whenever someone asks whether the record was changed.
- "pruned" is expected: retention removed rows after their period. "unhashed" means rows stored before digests existed. "edited" means a row changed, was added, or was deleted early; treat it as an incident.
- The owner login can rewrite rows and digests together. The digests printed in exports already given to the HIPAA Office are the check against that, so keep those exports outside the hub.

## Updating later

Push to `main`, then press **Deploy** in Forge (or turn on quick deploy). Every deploy runs migrations as the owner, re-grants the app login, and restarts Horizon. After agent changes, update the plugin on each site separately.
