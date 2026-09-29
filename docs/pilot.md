# Roll Call pilot plan

SPEC section 10 (Phase 1) says to start with uamshealth-dev and two low-traffic installs before rolling out everywhere. This is how to run that pilot, what to watch, and how to back out.

## 1. Goal and scope

**Goal:** prove the agent and hub work on real UAMS sites, cost nothing noticeable in page speed, and record nothing they should not.

**Installs:** uamshealth-dev plus two low-traffic installs Brent picks. Good candidates:

- Low traffic, so a problem touches few people.
- One single site and one multisite, if possible, so both paths are exercised.
- A site owner who is easy to reach and willing to report oddities.
- Hosted on BigScoots like production, so the proxy and cron setup are the real ones.

**Length:** two weeks.

**Success means all of these:**

| Check | Target |
|---|---|
| Health pings | Every 5 minutes; no install silent for more than 15 minutes (Site health page stays green) |
| Queue depth | Stays under 100 rows on each install (`wp roll-call status`) |
| Hub rejections | No `422` or `5xx` in `wp roll-call status` (Last error) |
| Census accuracy | For one site, the Logged in page matches WordPress's own list of logged-in users on spot checks |
| Page speed | No measurable change: time the same three pages before and after (for example `curl -o /dev/null -s -w '%{time_total}\n' https://site/`, ten runs each) |
| Privacy | A spot check of stored events finds no content bodies and no full email addresses |
| Signals | Reviewed every weekday; false positives counted and noted |

## 2. Before day 1

| Item | Owner |
|---|---|
| Production hub running on the UAMS server. The questions for IT are in `docs/next-steps.md` | UAMS IT, Brent |
| DNS name and TLS certificate (the padlock) for the hub | UAMS IT |
| Database roles split: one role owns the tables and runs migrations and retention; the web app and workers use a role without ownership (`docs/next-steps.md`) | UAMS IT, Web Services |
| `APP_KEY`, `ROLLCALL_EMAIL_SALT`, and `ROLLCALL_IP_HASH_SALT` generated on the server (salts 32 characters or more); `APP_DEBUG=false` | Web Services |
| `ROLLCALL_TRUSTED_PROXIES` set if the hub sits behind a load balancer | UAMS IT |
| BigScoots real-IP header question answered (today the agent reads `REMOTE_ADDR` only) | Brent, BigScoots |
| Real known-network ranges (UAMS, VA, ACH, VPN) entered on the **Networks** page | Web Services |
| `ROLLCALL_ALERT_EMAILS` set (and `ROLLCALL_TEAMS_WEBHOOK` if wanted) | Brent |
| At least one operator and one reviewer account, each with an authenticator app set up (`php artisan rollcall:user-create ... --role=operator`) | Web Services |
| Horizon under a process monitor (Supervisor or systemd), and `php artisan schedule:run` every minute from cron | UAMS IT, Web Services |
| `php artisan rollcall:geoip-update` run once with the MaxMind key in `.env` | Web Services |
| Nightly backups of the hub database | UAMS IT |
| The login screen line "Access to this system is logged." approved by HR and the HIPAA Office (SPEC section 8) | Brent |

## 3. Rollout steps, per install

Replace `https://site.example.org` with the install's URL. Every WP-CLI command takes `--url=`.

1. On the hub, register the install and copy the two lines it prints. The key is shown once.

   ```
   php artisan rollcall:install-create "Site name" https://site.example.org --environment=production
   ```

2. Add the two lines to that site's `wp-config.php`, above "That's all, stop editing!":

   ```
   define( 'ROLLCALL_HUB_URL', 'https://<hub address>' );
   define( 'ROLLCALL_INSTALL_KEY', '<install-id>.<secret>' );
   ```

3. Put the plugin in `wp-content/plugins/uamswp-roll-call` and activate it. On a multisite it must be network-activated:

   ```
   wp plugin activate uamswp-roll-call --network --url=https://site.example.org
   ```

   On a single site, leave off `--network`.

4. Turn off page-load cron and run cron from the server every minute (see `agent/readme.txt`):

   ```
   define( 'DISABLE_WP_CRON', true );
   * * * * * wp cron event run --due-now --url=https://site.example.org --path=/path/to/wordpress
   ```

5. Check the connection. It should say the signature was accepted and the email salt is known:

   ```
   wp roll-call test-hub --url=https://site.example.org
   ```

6. Send history and the current sessions:

   ```
   wp roll-call backfill --url=https://site.example.org
   ```

7. Check the agent's own view. Queue depth should be low and Last error empty:

   ```
   wp roll-call status --url=https://site.example.org
   ```

8. On the hub: the **Site health** page shows the install green, and the **Accounts** page lists its users.

## 4. What to watch

**Week 1, every weekday (about 15 minutes):**

- **Site health:** every pilot install green; queued events low; clock skew under 30 seconds.
- **Alerts:** read each one. Acknowledge it with a note, or snooze it. Count the ones that turned out to be nothing.
- **Networks:** when a signal fires because an office address looks "unknown" or "residential", add that range so it stops.
- **Person pages:** mark Web Services staff as Web Services so their plugin work stops raising platform-change signals.
- **Email:** confirm the daily digest arrives at 7 a.m. Central.

**Once in week 1:**

- **Privacy spot check:** on the **Activity** page, open 50 random events across the three installs. Confirm titles only, no post text, no full email addresses, and masked usernames on failed logins.
- **Census check:** for one site, compare the **Logged in** page with WordPress's own users screen and `wp user list --url=...` for people you know are logged in.
- **Page speed:** repeat the before-and-after timing from section 1.

**Week 2:**

- Keep the daily Alerts review. Write down the false-positive rate per signal.
- Try one of each report on the **Reports** page (CSV and PDF export), and check a PDF with `php artisan rollcall:verify-export`.
- Try the **Block list** on a real password-guessing source if one appears; confirm the site refuses it within 5 minutes.

## 5. Rollback

**Stop quickly (one install):**

1. Deactivate the plugin. This stops all hooks and cron at once and changes nothing else on the site:

   ```
   wp plugin deactivate uamswp-roll-call --network --url=https://site.example.org
   ```

2. Cut the install off at the hub. The hub refuses its requests at once; stored events stay:

   ```
   php artisan rollcall:install-disable <install-id>
   ```

   To resume later: `php artisan rollcall:install-disable <install-id> --enable`. If the key may have leaked, also issue a new one with `php artisan rollcall:install-rotate-key <install-id>`.

**Clean up (optional), on that install:**

- The queue table `{base_prefix}rollcall_queue`: `wp db query "DROP TABLE <prefix>rollcall_queue" --url=https://site.example.org`
- Network options named `rollcall_*`: list them with `wp site option list --search="rollcall_*" --url=https://site.example.org`, then delete each with `wp site option delete <name> --url=...`
- The per-user `rollcall_last_seen` user meta.
- The two constants in `wp-config.php`.

**What stays on the hub:** events already stored stay. They are append-only (nobody can edit or delete them) until the nightly retention job removes them on schedule.

**Block list emergency switch:** the block list stops login attempts from listed addresses on every install it applies to. If it ever locks out the wrong people, remove the entry on the **Block list** page (sites pick up the change within 5 minutes). For an immediate stop on one site, add `add_filter( 'rollcall_blocklist_enabled', '__return_false' );` in a must-use plugin.

## 6. Known limits during the pilot

- The agent reads the client address from `REMOTE_ADDR` only, until the BigScoots proxy header question is settled. Behind a proxy, every event may show the proxy's address.
- Form Marshal events are covered by unit tests only; it was not installed on the dev site.
- Media upload and delete events were not tested live.
- Gravity Forms entry export was not triggered live.
- Microsoft (Entra ID) sign-in is not built. Hub users sign in with a password and an authenticator code.
- The failed-login block list does not end sessions that are already open.

## 7. Exit: go or no-go for every install

Roll out to all installs (SPEC Phase 2) only if the answer to each question is yes:

1. Did every success target in section 1 hold for the full two weeks?
2. Is the false-positive rate low enough that the team will keep reading Alerts every day?
3. Did the privacy spot check find nothing that should not be there?
4. Is the BigScoots real-IP header settled?
5. Are backups, the process monitor, and the split database roles in place and tested (including one restore)?

**Sign-off:** Web Services (it works and is maintainable), IT Security (the security review items in `docs/decisions.md` and the hosting are acceptable), and the HIPAA Office (what is recorded, who can see it, and how long it is kept).
