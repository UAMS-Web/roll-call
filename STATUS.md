# Roll Call: status against SPEC.md

Updated 2026-10-19. Baseline before the v0 push: 186 hub tests and 158 agent tests passing; Pint and Larastan clean.

Decisions made during this push are in `DECISIONS.md` (120 onward). Decisions 1 to 119 are in `docs/decisions.md`.

## Done

### Agent (`agent/`, plugin `uamswp-roll-call` 0.5.1)

- Bootstrap, network-wide activation, queue table per site, cap of 20,000 rows or 7 days that keeps authentication rows (SPEC 2, 7).
- Authentication, identity, content, and platform events from SPEC 3, every hook verified against WordPress core; substitutions in `docs/event-catalog.md`.
- Content events carry type, ID, and title only. Public post types plus pages, per the CLAUDE.md default.
- Session census every 5 minutes and on login and logout; `last_seen` touch throttled to 2 minutes (SPEC 4).
- Shipper: batches up to 500, gzip, HMAC-SHA256, per-stream sequence numbers, backoff, health ping with config pull (SPEC 2, 7).
- Integrations: Gravity Forms, UAMSWP MCP audit forwarding, Form Marshal, loaded only when the plugin is active.
- WP-CLI: `status`, `ship`, `census`, `backfill`, `test-hub`, plus `roster` and `blocklist`.
- Status-only settings screen; "Access to this system is logged." on the login screen (SPEC 7, 8).
- Failed-login block list enforced at `authenticate` priority 1 and later core checks (SPEC 6 item 6, the one v1 enforcement).

### Hub (Laravel 13, PHP 8.5, PostgreSQL)

- Ingest API: `/api/v1/events`, `/sessions`, `/health`, `/accounts`; per-install keys, HMAC over raw bytes, replay and stale-sequence rejection (409), 202 with batch ID, no content echo (`docs/api.md`).
- Data model from SPEC 5: installs, sites, identities (merge and split), accounts, events, sessions, signals, batches, known networks, notes, dashboard audit.
- Append-only events and dashboard audit enforced by a database trigger and by two database logins (decision 117).
- All 12 SPEC signals plus two extras, scores, badges, evidence sentences; alerts by email and Teams; daily and weekly digests (SPEC 5, 9).
- GeoLite2 and known networks; IP classes; raw IPs replaced by a salted hash after 30 days (SPEC 5).
- Retention job with every SPEC 5 period, configurable (`config/rollcall.php`).
- Exports: CSV, JSON, and signed PDF with batch hashes, row hashes, and batch digests; raw IPs for operators only; `rollcall:verify-export` and `rollcall:verify-integrity` (DECISIONS.md 150, 152).
- Local sign-in with password and TOTP; roles operator, reviewer, auditor; every dashboard request and Livewire action audited.
- Forge deploy guide (`docs/deploy-forge.md`), pilot plan (`docs/pilot.md`).

### Dashboard (SPEC 6)

All 11 sections: Currently logged in, Active now (with 24-hour sparkline), Most logins (7, 30, 90 days, by person or site), Sessions from multiple IPs, Alerts (acknowledge, snooze, open ticket), Failed logins (with one-click block), Accounts (lists and CSV), Activity feed, Person page, Site health, Reports (digest previews, HIPAA export, off-hours). Top bar estate totals and a site picker that filters every section.

### Seed data

`DemoEstateSeeder`: 5 invented installs, 29 invented people, documentation-range IPs, a shared "Web Team" account used from several networks, an impossible-travel case, roster-only accounts, and back-filled signals.

## Left (being built in this push)

| # | Gap | SPEC | Plan |
|---|---|---|---|
| 1 | Event class toggles on the agent settings screen | 7 (`class-settings.php`) | Network admin form for content, platform, and integration events. Authentication and identity stay on. |
| 2 | Clean hooks for later per-site enforcement | 10 (Phase 3) | Agent action after each recorded event and a per-site policy reader that returns "off" for everything. No enforcement behavior. |
| 3 | JSON export | 2 ("CSV, JSON, signed PDF") | Add `json` to the event export, with batch hashes and the same signature. |
| 4 | Microsoft Entra ID sign-in | 6, CLAUDE.md defaults | Socialite behind `ROLLCALL_AUTH=sso`; matches existing hub users by email; never creates users. |
| 5 | Per-site drill-down page | requested; SPEC 6 site picker | `/sites/{site}`: who is on now, recent logins, top users, failed logins, health, account counts. |
| 6 | README sections | requested | Herd setup, Forge deploy summary, multisite agent install. |

## Spec gaps and conflicts found

1. **"No enforcement features" versus the block list.** The request for this push says observation only. SPEC 6 item 6 and CLAUDE.md rule 4 make the failed-login block list the one v1 exception, and it is already built with a kill switch (`rollcall_blocklist_enabled`). Kept; see DECISIONS.md 120.
2. **"Per-site tokens."** The hub issues one key per install, not per subsite. On a multisite, subsites share the install's key because sessions and cron are network-wide (SPEC 2). Kept; see DECISIONS.md 121.
3. **SPEC 2 names Laravel 12.** The hub runs Laravel 13, per CLAUDE.md. No action.
4. **SPEC 7 says the settings screen "shows status only" and also lists "event class toggles."** Resolved as a status screen plus a toggle form that only network administrators can change; see DECISIONS.md 122.
5. **SPEC 6 HR directory comparison** is a placeholder by design until a feed exists.
6. **Phase 3** (session termination, forced re-auth, new-device email, automatic block thresholds) is out of scope for v0.

## Not verifiable here

- Entra ID sign-in against a real tenant (needs an app registration).
- Production deploy on Forge (needs the server; not done by design).
- Shipping from BigScoots (needs a production site).
