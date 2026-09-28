# CLAUDE.md: Roll Call

Login and activity monitoring for every UAMS WordPress install. Two components in one repository: the **hub**, a Laravel application at the repository root (served by Herd as `https://roll-call.test`), and the **agent**, a WordPress plugin in `agent/` (`uamswp-roll-call`) that ships events to the hub. `SPEC.md` is the source of truth; read it fully before writing code. Private repository in the UAMS-Web GitHub organization.

## Non-negotiables

1. **The agent never blocks a request on network I/O.** Hooks do one `$wpdb->insert` into the local queue and return. Shipping, census, and health pings run from cron (WP-Cron driven by a real system cron in production) or WP-CLI. No `wp_remote_post` inside a page request, ever.
2. **No content bodies, no secrets, no full email addresses in the event stream.** Events carry object type, ID, and title only. Emails are hashed with a hub-issued salt; the hub's identity table holds the address under access control. Session tokens are hashed before they leave WordPress. Passwords and application password secrets are never read.
3. **Events are append-only.** The hub has no update or delete API for events. Batches carry a sequence number and an HMAC-SHA256 over the body with the install key; the hub stores batch hashes and rejects replays. Retention jobs are the only thing that removes rows, and they run on schedule, not on request.
4. **Observe, do not enforce.** v1 changes no session state. The single exception is the failed-login IP block list, which affects unauthenticated failed attempts only. Enforcement features are Phase 3 and per-site opt-in.
5. **Hub credentials live in `wp-config.php` constants** (`ROLLCALL_HUB_URL`, `ROLLCALL_INSTALL_KEY`), never in the options table, because site administrators on a multisite can read options.
6. **Hub access is SSO or TOTP, role-based, and itself audited.** Roles: `operator`, `reviewer` (read-only, exports allowed), `auditor` (read-only, no exports). Reviewers and auditors never see raw IPs older than 30 days.
7. **Multisite-aware everywhere.** Events carry `blog_id`; the census runs once per install; activation is network-wide where a network exists; `--url=` on every WP-CLI example.
8. **No em dashes** in code comments, strings, docs, migrations, or commit messages. Use a colon, comma, parentheses, or two sentences.
9. **Nothing UAMS-sensitive in test fixtures.** Seeders use invented people, invented IPs from documentation ranges (192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24), and invented site names.

## Layout

```
/                          Laravel 13 hub: app/, routes/, database/, resources/, tests/
  app/Http/Controllers/Api/   ingest: EventsController, SessionsController, HealthController
  app/Models/                 Install, Site, Identity, Account, Event, Session, Signal, Batch, KnownNetwork
  app/Jobs/                   IngestBatch, DiffSessionCensus, ComputeSignals, ApplyRetention, SendDigest
  app/Services/               IpClassifier (GeoLite2 + known networks), SignalEngine, IdentityMerger
  app/Livewire/               dashboard sections from SPEC.md section 6
  routes/api.php              /api/v1/events, /api/v1/sessions, /api/v1/health, signed by install key
agent/                     WordPress plugin uamswp-roll-call (PHP 7.4+, WP 6.4+)
  uamswp-roll-call.php
  includes/                  class-collector, class-census, class-queue, class-shipper, class-blocklist, class-cli, class-settings
  includes/integrations/     gravity-forms.php, uamswp-mcp.php, form-marshal.php (loaded only when those plugins are active)
  tests/                     WP test suite; unit tests for normalization and signing
docs/                      decisions.md, event-catalog.md (generated from the collector), api.md, deploy.md
```

## Conventions

Hub: Laravel 13, PHP 8.5 (Herd site isolated to 8.5; run CLI commands as `herd php artisan ...` and `herd composer ...`), PostgreSQL (MySQL acceptable), Redis and Horizon for queues, Livewire 4 for the dashboard, Pest 5 for tests, Pint for style, Larastan level 6. Time is stored UTC and displayed America/Chicago. Socialite with Microsoft provider for SSO; a local TOTP fallback exists behind a config flag.

Agent: WordPress coding standards with tabs, prefix `rollcall_`, table `{$prefix}rollcall_queue`, text domain `uamswp-roll-call`. All WordPress hook names in `SPEC.md` section 3 must be confirmed against `~/Herd/uamshealth-dev/wp-includes` before use; record any substitutions in `docs/event-catalog.md`.

Every write ability of the hub API validates the HMAC before touching the database, returns 202 with the batch ID on accept and 409 on replay, and never echoes event content back.

## Defaults adopted for open questions (SPEC.md section 11)

- Hosting: develop locally; production placement is a decision for Brent and UAMS IT before deployment. Nothing in the code assumes a host.
- SSO: build Microsoft Entra ID via Socialite behind `ROLLCALL_AUTH=sso|local`; local TOTP is the development default.
- Visibility: private repository, UAMS-Web organization.
- Name: Roll Call.
- Off-hours: fixed window 06:00 to 20:00 Central on weekdays, with a per-identity learned window layered on after three weeks of history.
- Content events: public post types only (`public => true`), plus pages and any post type registered by Find-a-Doc; skip ACF field groups, reusable blocks, navigation, and templates.

Change any of these only when Brent says so; record the change in `docs/decisions.md`.

## Build order

1. Hub scaffold: Laravel app, auth (local TOTP), migrations for installs, sites, accounts, identities, events, sessions, batches, known_networks; ingest API with HMAC verification and replay protection; Pest tests for signing and ingest.
2. Agent: bootstrap, queue table, collector for authentication and identity events, census, shipper with signing and backoff, `wp roll-call status|ship|census|test-hub`. Integration test against the local hub.
3. Hub dashboard Phase 1 sections: currently logged in, active now, most logins, failed logins, activity feed, site health. Seeders for demo data.
4. Agent content and platform events; hub identity merge across installs; person page; accounts section; retention jobs.
5. Signals engine and alerts (Phase 2 of SPEC.md); GeoLite2 and known networks; exports with batch hashes; digests.
6. Integrations: Gravity Forms, UAMSWP MCP audit forwarding, Form Marshal events.

Local sites for testing: `~/Herd/uamshealth-dev` (multisite) and any single-site install under `~/Herd`. Symlink `agent/` into `wp-content/plugins/uamswp-roll-call`. Never point an agent at a production hub URL from a development site.
