# Roll Call: status against SPEC.md

Updated 2026-10-19, after the v0 push and an independent review against SPEC.md.

**Verdict: working v0.** Every SPEC section for Phase 1 and Phase 2 is built. Phase 3 enforcement is not built, by design; inert extension points are in place.

| Check | Result |
|---|---|
| Hub tests (Pest) | 230 passed |
| Agent tests | 248 passed on PHP 8 and PHP 7.4 |
| Pint, Larastan level 6 | clean |
| Demo seed plus `rollcall:verify-integrity` | 75 batches, all ok |

Decisions from this push are in `DECISIONS.md` (120 onward). Decisions 1 to 119 are in `docs/decisions.md`.

## Done

### Agent (`agent/`, plugin `uamswp-roll-call` 0.6.1)

- Bootstrap, network-wide activation, queue table per site, cap of 20,000 rows or 7 days that keeps authentication rows. The cap now applies even before the hub constants are set (SPEC 2, 7; DECISIONS.md 164).
- Authentication, identity, content, and platform events from SPEC 3, every hook verified against WordPress core; substitutions in `docs/event-catalog.md`.
- Content events carry type, ID, and title only. Public post types plus pages.
- Failed logins with an unknown username send a fingerprint (`unknown-3f9a0c12`), never the text (DECISIONS.md 162).
- Theme options are watched from an explicit list, extendable with `rollcall_watched_options` (DECISIONS.md 163).
- Session census every 5 minutes and on login and logout; `last_seen` touch throttled to 2 minutes (SPEC 4).
- Shipper: batches up to 500, gzip, HMAC-SHA256, per-stream sequence numbers, backoff with jitter, health ping with config pull.
- Integrations: Gravity Forms, UAMSWP MCP audit forwarding, Form Marshal, loaded only when the plugin is active.
- WP-CLI: `status`, `ship`, `census`, `backfill`, `test-hub`.
- Settings screen: status plus event class toggles for content, platform, and integration. Authentication and identity are always on. Every change records `rollcall.classes_changed`, which the toggles cannot hide (SPEC 7; DECISIONS.md 122 to 124, 160, 161).
- Phase 3 extension points with no behavior: `rollcall_event_recorded` action and `Rollcall_Policy::enabled()` (always false unless the `rollcall_policy_enabled` filter opts a site in) (DECISIONS.md 125).
- "Access to this system is logged." on the login screen (SPEC 8).
- Failed-login block list enforced at `authenticate` priority 1 and later core checks (SPEC 6 item 6, the one sanctioned v1 enforcement; DECISIONS.md 120).

### Hub (Laravel 13, PHP 8.5, PostgreSQL)

- Ingest API: `/api/v1/events`, `/sessions`, `/health`, `/accounts`; a key per install, HMAC over raw bytes, replay and stale-sequence rejection (409), 202 with batch ID, no content echo (`docs/api.md`).
- Data model from SPEC 5: installs, sites, identities (merge and split), accounts, events, sessions, signals, batches, known networks, notes, dashboard audit.
- Append-only events and dashboard audit enforced by database triggers and two database logins; batch digests sealed by a trigger once set (decision 117; DECISIONS.md 152).
- Integrity digests: a row hash per event and a digest per batch, computed at ingest; `rollcall:verify-integrity` tells edited rows from retention pruning (SPEC 5; DECISIONS.md 152).
- All 12 SPEC signals plus two extras, scores, badges, evidence sentences; alerts by email and Teams; daily and weekly digests (SPEC 5, 9). `rollcall.classes_changed` by a non-Web-Services account raises `platform_change`.
- GeoLite2 and known networks; IP classes; raw IPs replaced by a salted hash after 30 days.
- Retention job with every SPEC 5 period, configurable (`config/rollcall.php`).
- Exports: CSV, JSON, and signed PDF with batch hashes, row hashes, and batch digests. Only operators get raw IPs in any export (SPEC 8; DECISIONS.md 136, 150). `rollcall:verify-export` checks them.
- Sign-in: local password and TOTP, or Microsoft Entra ID behind `ROLLCALL_AUTH=sso`. Entra matches existing hub users only, never creates users, and binds the Entra object ID on first use (DECISIONS.md 130 to 135).
- Roles: operator (Web Services, full), reviewer and auditor (IT Security and HIPAA Office, read-only; auditors cannot export). Every dashboard request and Livewire action is audited.
- Disabled event classes reported by each agent are stored and shown on Site health and the site page (DECISIONS.md 151).
- Forge deploy guide (`docs/deploy-forge.md`), pilot plan (`docs/pilot.md`).

### Dashboard (SPEC 6)

All 11 sections: Currently logged in, Active now (with 24-hour sparkline), Most logins (7, 30, 90 days, by person or site), Sessions from multiple IPs, Alerts (acknowledge, snooze, open ticket), Failed logins (with one-click block), Accounts (lists and CSV), Activity feed, Person page, Site health, Reports (digest previews, HIPAA export, off-hours). Top bar estate totals and a site picker that filters every section.

New: a page per site at `/sites/{site}` with who is logged in, logins with distinct IPs and browsers, people seen from multiple IPs, failed logins, account counts, and recent activity. Reached by clicking a site name (DECISIONS.md 140 to 146).

### Seed data

`DemoEstateSeeder`: 5 invented installs with 13 sites, 29 invented people, documentation-range IPs, a shared "Web Team" account used from several networks (open `concurrent_ips` and `concurrent_agents` signals), an impossible-travel case, roster-only accounts, and back-filled signals. It refuses to run in production.

### Docs

README covers local Herd setup, installing the agent on a multisite, and the Forge deploy summary.

## Review findings and what happened

An independent reviewer that had not seen the work checked the repository against SPEC.md.

| # | Finding | Severity | Outcome |
|---|---|---|---|
| 1 | Reviewers could export raw IPs (SPEC 8) | high | Fixed: operators only (DECISIONS.md 150) |
| 2 | Queue cap skipped while the agent was unconfigured | medium | Fixed (164) |
| 3 | Turning off an event class left no trace | medium | Fixed: event plus hub display (151, 160, 161) |
| 4 | Batch hashes in exports could not be recomputed | medium | Fixed: row hashes, batch digests, verify command (152) |
| 5 | Unknown usernames leaked two characters and length | low | Fixed (162) |
| 6 | Theme options matched by prefix | low | Fixed: explicit list (163) |
| 7 | STATUS.md stale | low | Fixed (this file) |
| 8 | CLAUDE.md missing after the team's AGENTS.md change | low | Open: needs Brent (see below) |
| 9 | Small errors in `docs/api.md` | low | Fixed (153) |
| 10 | README activated before adding constants | low | Fixed |
| 11 | One em dash in AGENTS.md | low | Open: inside the generated Laravel Boost block; fix upstream |
| 12 | Two fixture IPs outside documentation ranges | low | Kept on purpose (DECISIONS.md 170) |

## Spec gaps and conflicts

1. **"No enforcement features" versus the block list.** Kept, as SPEC 6 item 6 and the AGENTS.md non-negotiables allow (DECISIONS.md 120).
2. **"Per-site tokens."** One key per install; subsites share it (DECISIONS.md 121).
3. **SPEC 2 names Laravel 12.** The hub runs Laravel 13, per AGENTS.md.
4. **SPEC 7 "status only" versus "event class toggles."** Both: a status screen with one small form (DECISIONS.md 122).
5. **SPEC 6 HR directory comparison** is a placeholder until a feed exists.
6. **Phase 3** (session termination, forced re-auth, new-device email, automatic block thresholds) is not built. Extension points only.

## Needs Brent

- **CLAUDE.md.** The team's upstream change replaced CLAUDE.md with AGENTS.md. Without a one-line `CLAUDE.md` containing `@AGENTS.md`, Claude Code does not load the project rules. Creating it was blocked by a safety check, so it needs a person.
- **Push.** Local `main` holds the upstream team commits plus this push. Nothing has been pushed. Review, then push or open a pull request (the shared `sync-pr-branch` and `pre-merge-check` rules apply).
- **Entra app registration** before `ROLLCALL_AUTH=sso` can be used.

## Not verifiable here

- Entra sign-in against a real tenant.
- Production deploy on Forge.
- Shipping from BigScoots, and the new agent 0.6.1 behavior on a live WordPress admin screen (tests use stubs; the dev site was left untouched).
