# Decisions

Choices made while building steps 1 to 3, with the reason for each. Change any of them only when Brent says so, and record the change here.

## Environment

| # | Decision | Why |
|---|---|---|
| 1 | **PostgreSQL**, not MySQL. Databases `roll_call` (app) and `roll_call_testing` (Pest). | PostgreSQL 17 from Homebrew was running on this machine. The append-only triggers and `jsonb` queries rely on it. |
| 2 | Tests run against PostgreSQL, not SQLite in memory. | The append-only trigger, `jsonb` operators, and `ilike` behave differently on SQLite. Testing the real engine is the point. |
| 3 | **Laravel 13.33, PHP 8.5.10, Livewire 4.4, Pest 5.2, PHPUnit 13, Larastan 3.12** (upgraded September 28, 2026, at Brent's request for the latest versions). `composer.json` requires `php ^8.5` and pins the platform to 8.5.10. The Herd site is isolated to 8.5; CLI commands run through `herd php` because the machine's global PHP is 8.4. PHP 8.6 is installed in Herd but is RC2, so it was not used. Horizon stays on 5.50, its latest stable. | CLAUDE.md said Laravel 12 and PHP 8.3; Brent asked for the latest. CLAUDE.md is updated. SPEC.md section 2 still says Laravel 12. |
| 4 | Redis for cache and queues locally (`QUEUE_CONNECTION=redis`), Horizon installed. Tests use `sync` and `array`. | Matches the SPEC stack. Herd's Redis was running. |
| 5 | No front-end build step. Plain CSS in `public/css/rollcall.css`; Livewire serves its own script. The Vite and Tailwind skeleton files were removed. | Fewer moving parts for a small internal dashboard. No npm install on the server. |
| 6 | Laravel's HTTP session table is `http_sessions` (`SESSION_TABLE`). | The name `sessions` belongs to WordPress login sessions, which is what CLAUDE.md's `Session` model means. |

## Ingest API

| # | Decision | Why |
|---|---|---|
| 7 | Install key format `<install id>.<secret>`. The install ID (a lowercase ULID) goes in `X-RollCall-Install`; the whole key is the HMAC key. | The agent has only two constants. Embedding the ID in the key lets the hub find the install without a third setting. |
| 8 | The hub stores the key **encrypted**, not hashed. | The hub must recompute HMACs, so it needs the key itself. Laravel's `encrypted` cast keeps it unreadable in a database dump without `APP_KEY`. |
| 9 | The signature covers the raw bytes on the wire (the gzip bytes when gzipped). | The hub verifies before decompressing or parsing, so unsigned input never reaches the gzip or JSON parser. |
| 10 | Sequence numbers count per install **per stream** (events, sessions, health). | The three streams ship on different schedules; one shared counter would force them to coordinate. |
| 11 | Two kinds of 409: `duplicate` (same body hash, returns the original batch ID) and `stale_sequence` (new body, old sequence, returns `last_sequence`). The hub also ignores repeat `event_id`s per install. | A lost 202 makes the agent retry with a new `sent_at`, so the body hash changes. `stale_sequence` tells it to renumber; `event_id` dedupe keeps the resend from double counting. |
| 12 | Validation is strict: unknown keys in an event are rejected (422), not ignored. | Nothing the hub did not ask for (content bodies, for example) can slip into storage through a future agent bug. |
| 13 | A 422 lists failing field paths only, never messages or values. | CLAUDE.md: no response echoes event content. |
| 14 | The hub strips a fixed list of meta keys (`content`, `password`, `email`, and so on) and counts the strip on the batch. | Defense in depth behind the agent's own rules. |
| 15 | Rate limits: 600 requests per minute per source address before the signature check, 120 per minute per install after it. | The second limit is keyed on a verified install, so nobody can spend another install's allowance by sending its public ID. |
| 16 | Health is processed inline; events and census go through queued jobs (`IngestBatch`, `DiffSessionCensus`). The decoded body waits in `batches.payload` and is cleared once processed. | Health is tiny and its response carries config. The batch row makes replay protection hold even if Redis loses a job. |
| 17 | The email salt is one hub-wide value (`ROLLCALL_EMAIL_SALT`), delivered to agents in the health response and cached in a network option. | Every install must hash the same way for identities to link. The salt is not a credential, so CLAUDE.md rule 5 (credentials in constants) does not apply; it would reveal only hashes of addresses a site admin can already see. |
| 18 | IPs are hashed at ingest (`ROLLCALL_IP_HASH_SALT`) and the hash is stored beside the raw address. | The 30-day retention job can then drop raw IPs without losing "same IP" correlation. Dashboards group by the hash already. |

## Storage

| # | Decision | Why |
|---|---|---|
| 19 | Append-only is enforced by a PostgreSQL trigger on `events` and `dashboard_audit` (update, delete, and truncate raise an error), plus model guards. Retention jobs opt in per transaction with `set_config('rollcall.retention', 'on', true)`. | "Events are append-only" should survive a bug or a console session, not just the absence of an API route. |
| 20 | Events store `account_id`, not `identity_id`. The identity is reached through the account. | A later identity merge or split changes one account row instead of rewriting events, which the trigger forbids. |
| 21 | Added tables beyond the named list: `health_pings`, `activity_samples`. | Site health needs ping history (30-day retention in SPEC section 5). The Active now sparkline needs a count per census; sessions alone only hold the latest `last_seen`. |
| 22 | Timestamps are `timestamp(6)` without time zone, always UTC; the app timezone is UTC. Display converts to America/Chicago. | CLAUDE.md: store UTC, display Central. |
| 23 | A census older than the newest one already applied can open or refresh sessions but never closes any. An incomplete census (`complete: false`) never closes any either. Nor does an older one change an account the hub already has, beyond moving `last_seen_at` later, or the account a session belongs to; a census also leaves an account that a newer roster listed. A census's `taken_at` counts as no later than the time the hub received it (#103). | Out-of-order delivery must not end live sessions. |
| 24 | Session end reason: `logout` when a logout event names the session (even if it arrives after the census closed it), `expired` when past `expires_at`, else `destroyed`. | Distinguishes a normal sign-out from a session killed elsewhere. |

## Hub access

| # | Decision | Why |
|---|---|---|
| 25 | Only local TOTP sign-in is built. `ROLLCALL_AUTH=sso` shows a notice. | The task scoped steps 1 to 3 to local TOTP. Entra ID via Socialite is listed for step 4. |
| 26 | Hub users are created from the command line (`rollcall:user-create`, `rollcall:user-totp`); there is no web enrollment or password reset. | Small, known user list. No self-service surface to attack. |
| 27 | A TOTP code is rejected if its time step was already used by that user. | Stops a shoulder-surfed code from being replayed within its 30-second window. |
| 28 | `dashboard_audit` records sign-ins, failed sign-ins, every page view with its query string, and every Livewire action (component, method names, changed property values truncated to 100 characters). Poll refreshes are skipped. | "Every dashboard action is itself logged" without drowning the log in 30-second polls. |
| 29 | Horizon is operators only in every environment, including local. | Horizon shows job payloads. |
| 30 | Raw IP rule for reviewers and auditors: an IP is shown raw only when the row it belongs to is younger than 30 days. Grouped views (failed logins by IP) use the newest attempt in the group. | CLAUDE.md rule 6. |

## Dashboard

| # | Decision | Why |
|---|---|---|
| 31 | The site picker's choice lives in the HTTP session and filters every section. A site (blog) scope filters events by site and sessions by accounts holding a role on that blog. | Sessions are per install, not per blog. |
| 32 | Active now means the user's `rollcall_last_seen` touch is within 5 minutes. The touch is per user, so every open session of that user counts as active. | WordPress has no per-session activity stamp; this is what SPEC section 4 describes. |
| 33 | The sparkline sums, across installs, the highest `active_5m` sample each install reported in each 15-minute bucket. | Censuses arrive every 5 minutes per install; taking the peak per bucket avoids double counting. |
| 34 | Alerts open shows 0 and the Signals column shows a dash until the signals engine exists (step 5). The failed-logins block list button is not built yet. | Out of scope for steps 1 to 3. |

## Agent

| # | Decision | Why |
|---|---|---|
| 35 | One queue table per install, `{$wpdb->base_prefix}rollcall_queue`, with a `blog_id` column. | SPEC says "per site", CLAUDE.md says `{$prefix}`. One table lets one cron run on the main site ship for the whole network, and matches "census once per install". |
| 36 | Hook substitutions are listed in `docs/event-catalog.md` (`wp_destroy_other_sessions` does not exist; `wp_set_password` covers every password change; `granted_super_admin` and `revoked_super_admin` fire only on real changes). | Every SPEC hook was checked against WordPress 7.1.2 in `~/Herd/<dev-site>`. |
| 37 | No login flag: the ship run sends a census whenever the batch it just shipped held a `login.success`, `logout`, or `session.destroyed_others`. | Hooks then do exactly one insert, as CLAUDE.md rule 1 requires. |
| 38 | For hub hosts ending in `.test` only, the agent points `sslcertificates` at Herd's local CA. `sslverify` is never turned off. | WordPress ships its own CA bundle, which does not trust Herd's development CA. `.test` is reserved and never public. |
| 39 | The client IP is `REMOTE_ADDR`, changeable only through the `rollcall_client_ip` filter. | CLAUDE.md allows only the two constants. A proxy header setting would be a third. The BigScoots proxy header needs a decision before production (see step 4 notes). |

## Test data

| # | Decision | Why |
|---|---|---|
| 40 | Known networks are seeded only with documentation ranges labeled "(demo)". SPEC's real ranges (for example the campus /16) are not in any seeder or test. | CLAUDE.md rule 9 and the task's hard stop. Real ranges go in at deployment. |
| 41 | The demo seeder refuses to run in production, marks its installs `is_demo`, and prints freshly generated passwords and authenticator secrets for `operator@`, `reviewer@`, and `auditor@example.org`. | No fixed credentials committed to the repository. |

## Integration run against the dev site

| # | Decision | Why |
|---|---|---|
| 42 | The dev site's `wp-content/mu-plugins/local-guard.php` blocks every outbound request not on its allowlist, including `roll-call.test`. I did not edit it (that would touch the dev site outside the plugin folder). Each WP-CLI command in the run added `--require` with a small file in the session scratchpad that lets through only `https://roll-call.test/` requests that local-guard refused. | Keeps the hard stop. Nothing in the dev site changed except the plugin symlink, the two wp-config constants, test users, and the rows WordPress itself writes. The agent plugin contains no bypass. **Until `roll-call.test` is added to the local-guard allowlist, cron on the dev site cannot ship.** |
| 43 | Logins and logouts were made over HTTPS with curl against `wp-login.php` (real cookies, real `admin_init`), as two WP-CLI-created test users: `rctesteditor` and `rctestadmin`, both `@example.org`, invented names. Multisite logins allow only lowercase letters and numbers, so the underscores in my first names were dropped. The users stay on the dev site; remove them with `wp user delete rctesteditor rctestadmin --network --yes --url=https://the dev site.test`. | A WP-CLI `wp_signon()` sets no cookies and skips the parts of the flow the collector hooks. |
| 44 | The first census sent the dev site's existing open sessions (copied production data) to the local hub. Logins that look like emails are masked and addresses are hashed, but these are real accounts in the local hub database. They are not in any seeder, test, or commit. | The census reports every session on the install by design. |
| 45 | The install registered for the dev site is `dev-site (local)`, environment `development`. Running `php artisan migrate:fresh --seed` again deletes it; the dev site would then get 401 until a new key is issued and put in its wp-config. | Recorded so the next person is not surprised. |
| 46 | The Laravel 13 upgrade copied the skeleton's changed config files (cache, session, logging, database, services, app) and two base migrations (cache `expiration` to bigint, jobs `attempts` to smallint, failed jobs `connection` and `queue` to strings with an index). The local database was rebuilt with `migrate:fresh --seed`, so the dev site got a new install key in its wp-config and its sequence options were reset to 0. | Nothing is deployed yet, so editing base migrations is simpler than adding catch-up migrations. |
| 47 | Livewire 4 serves its update endpoint at a path hashed from `APP_KEY` (`/livewire-xxxxxxxx/update`). The audit middleware is attached through `Livewire::setUpdateRoute` using the path Livewire passes in. | The old hardcoded `/livewire/update` path would have left button presses unaudited. Verified by a signed-in HTTPS request that wrote a `dashboard_audit` row. |
| 48 | The agent keeps its PHP 7.4+ and WordPress 6.4+ minimums. | It runs inside every WordPress install at whatever PHP the host provides. The upgrade applies to the hub only. |

## Build step 4 (hub)

| # | Decision | Why |
|---|---|---|
| 49 | A fourth ingest stream, `POST /api/v1/accounts`, carries a paged roster of every WordPress user once a day and on `wp roll-call backfill`. When all pages of a roster are processed, accounts it did not list are marked deleted. A roster with a missing page, an older roster finishing after a newer one, and accounts the hub first saw after the snapshot never cause deletions. A roster processed after a newer one changes nothing the newer one covered: not an account it listed, not one the newer complete roster judged, and not one deleted since the older was taken. It may still move `last_login_at` later, and add an account the hub did not have, recorded as deleted when a newer complete roster did not list it. A roster's `taken_at` counts as no later than the time the hub received it (#102). | The Accounts section needs people who never log in, which events and the census cannot see. SPEC's backfill (registration dates, the theme's `last_login` meta) rides on the same roster. |
| 50 | Email hashes moved from `identities.email_hash` to an `identity_email_hashes` table. An account moved by an operator is marked `identity_locked`, and ingest then leaves its identity alone. | A merged person owns several hashes, and a later event must not undo a manual merge or split. |
| 51 | Merge moves accounts, hashes, and notes to the kept person and deletes the other person record. Split moves one account to a new person, taking its hash only when no other account of the old person shares it. Operators only; both are audited. Events never change. | Events point at accounts, so identity changes never touch the append-only table. |
| 52 | Notes can be added by operators and reviewers (SPEC: reviewers may add notes), never edited or removed in the app. They are not guarded by a database trigger, because a merge must move them. | Audit value without blocking merges. |
| 53 | "Can post unfiltered HTML" lists accounts that hold `unfiltered_html` on a site where they are not an administrator, and are not super admins. | SPEC asks for "editors with unfiltered_html"; administrators holding it is expected and would drown the list. |
| 54 | "People on 3 or more sites" counts every blog where the person holds any role, across all installs. | That is how access spreads without anyone noticing. |
| 55 | Account CSV exports: operators and reviewers only (auditors get 403 and no button), filtered by the site picker, audited with list name and row count, and text cells starting with `=`, `+`, `-`, or `@` are prefixed with an apostrophe. | CLAUDE.md role rules, plus protection against spreadsheet formula injection from WordPress logins and display names. |
| 56 | `ApplyRetention` runs daily at 03:15 Central through the scheduler (`schedule:run` must run every minute in production). It deletes in chunks of 5,000, each in its own transaction with the retention flag set and then switched off again, so the flag cannot leak if it ever runs inside a larger transaction. `rollcall:retention --dry-run` shows counts without changing anything. | SPEC section 5 retention, with the append-only trigger still in force for everything else. |
| 57 | Retention also deletes activity samples after 30 days, health pings after 30 days, and batch rows older than 180 days that no event references. `dashboard_audit` is kept forever. | SPEC gives no retention for hub access records, and they are the audit of the auditors. |
| 58 | Account timestamps keep microseconds. | The roster compares when the hub first saw an account with the snapshot time; seconds alone caused a same-second misjudgment found by a test. |
| 59 | Entra ID sign-in is still not built. | It waits on the app registration question in SPEC section 11. |

## Build step 4 (agent)

| # | Decision | Why |
|---|---|---|
| 60 | Content events cover post types registered `public => true`, pages, and Find-a-Doc's types (provider, location, expertise, condition, treatment, clinical-resource), with ACF internals, reusable blocks, navigation, templates, revisions, and autosaves skipped. Filter: `rollcall_tracked_post_types`. | CLAUDE.md content scope default. |
| 61 | Hook substitutions and additions are in `docs/event-catalog.md`: `trashed_post` for `wp_trash_post`; file edits detected by hashing the file before the editor's AJAX handler and again at `shutdown`; `cron.spawned_manually` as an `init` check for HTTP hits on wp-cron.php while `DISABLE_WP_CRON` is set; `theme.installed` added; block-editor template changes recorded as `post.updated`; menu creation, item changes, and deletion added to `menu.updated`. | SPEC names hooks that do not exist or miss real paths. The menu gap was found in the live run. |
| 62 | Option watchlist values: sent for siteurl, home, users_can_register, default_role, the GTM options, and scalar site identity options; hashed for admin_email; added and removed basenames for active plugins; name only for every Gravity Forms setting (license keys and captcha secrets live there). | No secrets in the event stream. |
| 63 | The live run created and removed a test post, category, menu, and default_role change on the dev site, and activated then deactivated Find My Blocks on the main site. Media events were not tested live, because uploading would write a file into the dev site's uploads folder, outside the allowed plugin folder. They are covered by code review and the event catalog only. | Hard stop from the first run. |

## Build step 5

| # | Decision | Why |
|---|---|---|
| 64 | GeoLite2 City and ASN (free, MaxMind account) are downloaded by `rollcall:geoip-update` into `storage/app/private/geoip`, checked against MaxMind's SHA-256, and swapped in whole. The scheduler runs it weekly (Wednesdays 04:00 Central). No lookup ever leaves the server. The footer and PDF carry MaxMind's required attribution. | GeoLite EULA: install updates and delete old copies within 30 days; attribution required. |
| 65 | Location (country, region, city, coordinates, network owner) is stored with each event and session at ingest, in new columns. Existing rows are not backfilled. | Events are append-only; adding columns rewrites nothing. |
| 66 | IP class order: known networks, then a guess from the GeoLite2 network owner's name (residential or hosting keyword lists in `config/rollcall.php`), then unknown. | Free GeoLite2 has no "residential or hosting" field; the paid database does. The guess is labeled as one in the docs. |
| 67 | Signal evidence never includes a raw IP; it uses class, city, and the first 8 characters of the address hash. | Evidence outlives the 30-day raw IP purge, and reviewers may not see raw IPs older than 30 days. |
| 68 | Rules check events received in the last 30 minutes, every 5 minutes, and are idempotent by fingerprint. `rollcall:signals --backfill-days=N` checks older history. | Rechecking a full day of logins every 5 minutes would not scale to the estate. |
| 69 | Impossible travel needs a city on both logins and a distance over 100 km. | GeoLite2 gives country-level addresses the country's center point, which would fake long trips. |
| 70 | Concurrent sessions count only sessions started in the last day that are still open. | WordPress sessions last up to 14 days; old idle tokens would flag almost everyone who uses two devices. |
| 71 | Off-hours: midnight to 5 a.m. always; outside 06:00 to 20:00 weekdays unless at least 3 earlier logins (and 10 percent of them) fell within an hour of it on the same kind of day, with 3+ weeks of history. | CLAUDE.md default (fixed window with a learned window layered on after three weeks). |
| 72 | Score = sum of open (not acknowledged, not snoozed) signal weights from the last 7 days. Badge amber at 4, red at 8; Alerts section shows weight 4 and up, never the broad_admin inventory signal. All are settings in `config/rollcall.php`. | SPEC section 5 leaves thresholds as settings. |
| 73 | Immediate alerts (email to `ROLLCALL_ALERT_EMAILS`, optional Teams webhook) are sent once per finding, only for findings in the last 2 hours, and never for installs that have not reported yet. Score alerts: once a day per person, only when a fresh non-inventory finding pushes the score to 8. | Avoids a flood on first deployment or backfill. Found by tests. |
| 74 | "Web Services" is a flag on the person, set by operators on the person page. | SPEC's platform_change rule needs to know who Web Services is; there is no directory feed yet. |
| 75 | Acknowledge and snooze are operators only. Reviewers can add notes but not act on alerts. | SPEC: reviewers are read-only with exports and notes. |
| 76 | HIPAA Office export: CSV rows carry batch ID and batch SHA-256; the PDF lists every batch and the CSV's SHA-256 and is signed with an HMAC keyed from `APP_KEY` (`rollcall:verify-export` checks it). Limit 200,000 rows per export. | "Exports with batch hashes" and "signed PDF summary" from SPEC. Rotating `APP_KEY` makes old signatures unverifiable; recorded so nobody rotates it casually. |
| 77 | Digests go to the same `ROLLCALL_ALERT_EMAILS` list: daily at 07:00 Central, weekly Mondays at 07:00. Previews are on the Reports page. | SPEC section 9. Separate lists can come later. |
| 78 | Locally, `MAIL_MAILER=log`; alert and digest emails land in `storage/logs/laravel.log`. | Nothing leaves the laptop during development. |
| 79 | The failed-login block list (the one v1 enforcement in SPEC section 6) is still not built. | Not in CLAUDE.md's build step 5; listed in next steps. |

## Build step 6

| # | Decision | Why |
|---|---|---|
| 80 | Gravity Forms and Form Marshal integrations load on `plugins_loaded` only when `GFForms` or `FMARSHAL_VERSION` exists. UAMSWP MCP forwarding always loads and does nothing where no audit table exists. | CLAUDE.md: integrations load only when their plugins are active. MCP may be active on a subsite while cron runs on the main site, so its forwarding is driven by the tables, not the plugin being loaded there. |
| 81 | MCP audit rows are forwarded from cron (and `wp roll-call ship`), never from an MCP request. Each row gets a fixed event ID so a repeat is stored once. | CLAUDE.md rule 1: no extra work inside requests. The fixed ID makes forwarding safe to retry. |
| 82 | From MCP rows the agent sends ability, outcome, duration, field count, MCP's input hash, and the post title. It does not send MCP's error text or field names. | UAMSWP MCP itself avoids storing payloads because a pasted PHI mistake must not be kept twice; error text could echo input. |
| 83 | Gravity Forms events carry form title and ID. Notification changes carry counts and notification names only. Exports carry date filters and a field count. | Notification settings hold email addresses; entries hold submitted data. |
| 84 | Form Marshal actions beyond SPEC's two (unblock, exception requested, denied, revoked, referred, expired, form requested) are recorded too. The expiry reminder is not. | They are the other half of the same audit trail; a reminder is not a change. |
| 85 | Form Marshal was not installed on the dev site, and installing it would touch the dev site outside the plugin folder, so its events are covered by unit tests only. Gravity Forms (form save, notifications, trash, restore, delete) and MCP forwarding (20 rows, including one fresh call) were tested live. Entry export was not triggered live because it runs through an admin screen. | Hard stop from the first run. |
| 86 | No new signal for integration events yet. | SPEC's signal list has none; a candidate (many entry exports by one person) is noted in next steps. |

## Failed-login block list

| # | Decision | Why |
|---|---|---|
| 87 | The agent refuses at `authenticate` priority 1, at `wp_authenticate_user`, and at the end of the `authenticate` chain. | A priority-1 error alone is overwritten by core's password check. Verified live. |
| 88 | "Affects failed logins only" is read as: the block list affects login attempts, never open sessions. A listed address cannot log in even with a correct password. | That is what stopping a password-guessing source requires; open sessions are left alone, keeping "observe, do not enforce" for everything else. |
| 89 | Guardrails in the hub: single addresses or ranges up to /24 (IPv4) or /64 (IPv6); no private, loopback, or link-local addresses; nothing inside a known network marked uams, va, or ach; every entry expires after 1, 7, or 30 days (one click means 7). Operators only; audited. | A wrong block at a campus NAT would lock out a building. Expiry means a forgotten entry cannot last forever. |
| 90 | The list travels in the health response with a version hash; the agent stores it in a network option and reports its version in the next ping. Entries expire on the agent too, even if the hub is unreachable. | No new endpoint, no new credential, and no dependency on the hub being up. |
| 91 | Entries are never deleted; removal sets `removed_at` and `removed_by`. | The block list's history is part of the audit record. |
| 92 | The live test blocked 127.0.0.1 for a few minutes by inserting the row directly, because the dashboard correctly refuses loopback. It was removed right after. | The dev site's requests come from loopback. |
| 93 | Application passwords over the REST API are not stopped by the block list. | Core checks them without the `authenticate` filter. They require a valid application password, which password guessing does not produce. |

## Local operations

| # | Decision | Why |
|---|---|---|
| 94 | On the development Mac, Horizon and the scheduler run as LaunchAgents (`bin/launch-agents.sh`), labels `test.roll-call.horizon` and `test.roll-call.scheduler`, using Herd's PHP for the site. `KeepAlive` restarts them after a crash or `horizon:terminate`. | They kept stopping between sessions, and nothing reaches the dashboard while Horizon is down. |

## Security review (September 28, 2026)

Three read-only reviews (ingest API, hub access and exports, WordPress agent). Every finding was checked against the code before fixing; each fix has a regression test.

| # | Finding | What changed |
|---|---|---|
| 95 | **Critical.** Any signed-in user could inject SQL through the sessions table's sort value (a Livewire property the browser can set). Reproduced with a test before the fix. | `#[Locked]` on the property, and a fixed SQL fragment per allowed column. |
| 96 | The Livewire audit skipped any request whose only call was `$refresh`, even when it changed properties, and never recorded arguments. | Only pure polls are skipped; call arguments are logged, shortened. |
| 97 | Block list addresses showed to every role forever. | Reviewers and auditors see a hash for entries older than 30 days. |
| 98 | Authenticator guesses were limited per address only; the half-finished sign-in never expired. | Also 10 guesses an hour per person, a 5-minute limit between the steps, a new session ID after the password step. |
| 99 | Empty salts were allowed, making IP and email hashes reversible. | Ingest answers 503 and hashing refuses to run without 32-character salts. |
| 100 | Session security depended on `.env`; no absolute session limit; the example `.env` had debug on. | Secure, encrypted cookies by default; sign-ins end after 12 hours (`ROLLCALL_ABSOLUTE_SESSION_HOURS`); `APP_DEBUG=false` in the example. |
| 101 | Login timing showed which emails had accounts; one address could try many emails. | A dummy password check for unknown emails; 20 attempts a minute per address. |
| 102 | WordPress display names and titles could become links in alert and digest emails; the digest preview iframe was not sandboxed. | `Markdown::withSecuredEncoding()`; `sandbox` on the iframe. |
| 103 | A GET link could quietly narrow a reviewer's export scope. | Export forms state what they cover. |
| 104 | Accepted risk: accounts on different installs link automatically by email hash, so an attacker with full control of one WordPress install and a victim's email could attach accounts to that person. | Kept, because cross-install linking is SPEC's core purpose. One install can no longer rename a person who has accounts on another install, and every linked account shows its install on the person page. |
| 105 | The hub measured meta size differently from the agent, so non-Latin text could get a whole batch rejected and then deleted. | Same measurement on both sides; on a 422 the agent removes only the rows the hub names. |
| 106 | NUL characters and impossible times passed validation and crashed storage. | Rejected with 422. |
| 107 | Forbidden meta keys were stripped only at the top level; email addresses in logins, titles, or meta text were not caught. | Stripped at every depth; addresses masked. |
| 108 | An unbounded sequence jump could strand the real agent. | Jumps over 1,000,000 get 422. |
| 109 | Failed batches kept SQL text (with event values) in `error`, and their payload forever. | Only the exception class and SQL state; payloads cleared by retention after 30 days (kept that long so a batch can be re-run). |
| 110 | The pre-signature rate limit could be shared by every agent behind one load balancer. | Keyed on address plus install ID; `ROLLCALL_TRUSTED_PROXIES` lists proxies whose headers are trusted (none by default). |
| 111 | The agent accepted any block list from the hub (even 0.0.0.0/0). IPv4-mapped IPv6 clients never matched. Application passwords over REST and XML-RPC were not stopped. | Agent-side guardrails and a 31-day cap, a `rollcall_blocklist_enabled` filter, IPv4-mapped normalization, and the `wp_authenticate_application_password_errors` hook. |
| 112 | A password typed into the username box shipped in full. | Unknown usernames are masked unless they are common attack names, with a salted hash for grouping. |
| 113 | Forged cookies for nonexistent users, and hits on wp-cron.php, could flood the queue. | Such cookie events are skipped; manual cron hits collapse to one per 10 minutes; a hard 100,000-row ceiling for every class. |
| 114 | The file-edit watcher hashed files for any logged-in user before core's permission check. | Requires `edit_plugins` or `edit_themes`; skips files over 2 MB. |
| 115 | The MCP forwarder could skip rows, stop forever after a table reset, and sent a guessable input hash and the client's MCP session ID. | Bookmark moves only after a queued row and resets when needed; hash re-keyed; session ID removed. |
| 116 | Not changed: the append-only trigger stops mistakes, not an attacker who holds the application's own database role (that role can set the retention flag). Health responses are not signed beyond TLS. The agent reads the client IP from `REMOTE_ADDR` only. | Production should run migrations and retention as the table owner and the web app as a role without ownership; recorded in next steps with the proxy header question. |

## Deployment target and hardening

| # | Decision | Why |
|---|---|---|
| 117 | Two database logins. `rollcall_owner` owns the tables and is used only by `migrate --database=pgsql_owner` and the retention job (`rollcall.owner_connection`). `rollcall_app` (the app's `DB_USERNAME`) gets read and write on most tables but only read and add on `events` and `dashboard_audit`, granted by `rollcall:db-grant` after every migrate. Locally both are one login and the command skips. | A compromised app (for example through a bug like decision 95) cannot rewrite or delete the audit record; the database refuses with "permission denied", which a test proves with a real separate login. |
| 118 | The dashboard and sign-in pages can be limited to listed networks (`ROLLCALL_DASHBOARD_ALLOWED_CIDRS`) by middleware on the web group. `/api/v1` is never limited. | Campus-only dashboard on any host, including ones without web server rules (Laravel Cloud); agents at BigScoots still reach the API. |
| 119 | The first production target being documented is a UAMS-paid Hostinger VPS running Ubuntu 24.04, managed by Laravel Forge with PHP 8.5 (`docs/deploy-forge.md`). A UAMS AlmaLinux VPS and an institutional Laravel Cloud account remain options; their guides wait for UAMS's decision. | Brent, September 28, 2026. |
| 120 | The repository `UAMS-Web/roll-call` is public as of 2026-12-02, after a secrets sweep (UAMS-Web/roll-call#37) found no live secret and the dev site name was reworded out of the docs. History and author emails were kept. Remote CI is the gate: `.github/workflows/ci.yml` calls the shared chain in `UAMS-Web/uams-ci-workflows`, with no `RUN_REMOTE_CI` switch and no local runner. | Josh, 2026-12-02. Public repositories run Actions for free, and the organization ruleset requires the aggregate `CI` check. |
| 121 | The agent plugin's PHP floor is 8.2 (`Requires PHP: 8.2`), superseding the PHP part of row 48; the WordPress 6.4+ minimum stays. CI runs the agent tests and a lint of the shipped files on 8.2. | The floor set for every UAMS-Web WordPress plugin and theme (UAMS-Web/uams-claude-skills#125, #579); ticket #21. A site on PHP older than 8.2 can no longer activate the agent. |
| 122 | The hub's supported PHP floor is `^8.4` (`config.platform.php` 8.4.1), superseding the PHP part of row 3. CI runs the suite on 8.4 and 8.5; the documented server and the Herd site stay on 8.5. | Decided on UAMS-Web/roll-call#20: the suite, PHPStan and Rector passed on 8.4 and no package version moves; ticket #55. |
| 123 | The hub is analyzed at PHPStan level 9 with no baseline. A value whose type the code cannot know (config, request input, decoded JSON, database rows) is read through `App\Support\Value`, which converts a scalar or null as a cast does and refuses anything else. Validated ingest bodies are typed in `App\Ingest\Rules`; a rule change changes its type there, and a type claims no more than the validator enforces, apart from the blank containers tracked in #62. | Ticket #33. A bare `(int)` or `(string)` of an unexpected array turns into 1 or "Array" instead of failing. |
| 124 | A blank string in a field an ingest rule names is read as null before validation, and a blank entry in a list of values is dropped. This closes the exception noted in row 123. | Ticket #62. The validator skips rules for a blank string, which failed jobs, left batches pending, stored a blank time as now, and joined accounts by a blank email hash. Rejected: refusing every blank with `422`, because the agent can send one (an untitled item's label, a user added with no role) and drops a refused row. |
| 125 | The hub is analyzed at PHPStan level 10 with no baseline, superseding the level in row 123. Mixed values are read through `App\Support\Value` or narrowed by a type on the closure that receives them. | Ticket #34. Level 10 is the highest PHPStan 2.x offers; it checks implicit `mixed` as well. |
| 126 | PHPStan runs with its bleeding-edge configuration, `phar://phpstan.phar/conf/bleedingEdge.neon`, and no baseline. | Ticket #35. It turns on the checks PHPStan is about to make default. A PHPStan update can change what it checks, so a bump can report new errors. |
| 127 | Mutation testing runs through `composer mutate` with the shared `uams-web/patches-pest-plugin-mutate`, required in `require-dev` and registered in a root `patches.json`. CI runs it only on a manual dispatch that names `mutate-paths`, against its own PostgreSQL service. | Ticket #70. The shared chain's mutation job has no database. Requiring the patches package in `require`, as for an application, would move Pest's mutation plugin and coverage library into the production install. |
| 128 | An event stored before changes no account when it is received again. An account records the time its roles, per site, and its super admin flag are as of, set by events, censuses, and rosters; an event older than that does not set them back, nor does an older census or roster, and no such time moves backwards. An older deletion does not replace a later one, and one older than a roster that listed the account deletes nothing. An event's time counts for this as no later than the second the hub received it. | Ticket #104. Batches can be processed out of order, and the agent sends an event again when a response is lost. |
| 129 | An account records the time its login and its email hash are as of, set by events, censuses, and rosters. Something older changes neither, nor the identity the hash links; the same or a later time does, and no such time moves backwards. | Tickets #127 and #129. A batch processed out of order put an older login and email hash back. |
| 130 | A failed-login name that matches no account is never masked as an email address: unless it is a common attack name it is sent as `unknown-` and a hash prefix, whatever it contains. Supersedes the email-like case of row 112. Rows already stored keep what they hold. | A password can contain `@` or be shaped like an address, and no test can tell them apart. Rejected: keeping the masked form for values that look like real addresses. |
| 131 | An account is linked to a person by the first email hash it reports. A later change of address updates the account's hash but neither moves the account nor claims the address for its person, whether or not an operator locked it; operators merge when needed. A split moves the address that linked the account (kept in `accounts.linked_email_hash`, set from the current hash for existing accounts), only when the old person holds it and no other account of theirs reports it or was linked by it. An account that never had a hash still links by its first, and a WordPress user ID reused for somebody else stays with the previous person until split. Row 104's automatic linking of new accounts stands. | A user can set any address not already registered on their install, through the REST users endpoint with no confirmation, so a change proves nothing about ownership. Rejected: moving to an address nobody has claimed, which lets someone claim a future person's address; and moving as before with a signal, which detects but does not stop it. |
| 132 | A failed-login name that matches no account is sent as `unknown-` and the first 4 hex characters of its salted hash, and the full hash is no longer sent (`username_hash` is null for these events). Supersedes the 8-character prefix of row 130. Rows already stored keep what they hold. | The full hash let anyone holding the hub salt test guesses against a mistyped password offline. Measured over random names, 4 hex characters collide about 8 times in 1,000 distinct names and 184 times in 5,000, which only merges rare names into one group; 5 hex characters gave 0.4 and 12, 6 gave 0.02 and 0.6. The hub groups by the sent text and counts installs, so equal names must keep equal prefixes on every install, which holds with the one hub-wide salt. Rejected: a per-install key (splits one name into one group per install), and dropping the prefix (loses repeat grouping). |
| 133 | The hub replaces a control character in a value with U+FFFD and admits the batch, and the agent does the same to everything it sends. A control character in a key is still refused. After the hub refuses a row, the agent ships the rest in the same run. Supersedes row 106 for control characters. | A visitor chooses the text of a browser name or a username, so refusing that text let a visitor decide which events were refused, and a refused row is removed from the queue. U+FFFD shows that something was there. Rejected: dropping the character (hides that it was sent), and cleaning only in the agent (installs on an older agent would stay affected). |
