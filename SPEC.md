# Roll Call: Specification

Working name **Roll Call** (alternatives at the end). Two components: a WordPress agent plugin, `uamswp-roll-call`, installed on every UAMS WordPress install, and a Laravel hub, `roll-call-hub`, on the Forge VPS that receives events, correlates them across installs, and serves the dashboard.

Prepared September 28, 2026. Decisions recorded from Brent: hub is a Laravel app on Forge; the agent records authentication, identity changes, and content actions (titles and IDs, never content bodies); the audience is Web Services with read-only access for IT Security and the HIPAA Office; observation first, enforcement as a later per-site opt-in.

---

## 1. Goals

1. Know, at any moment and from one place, who is logged in to any UAMS WordPress install, from where, since when, and what they have done.
2. Surface accounts that are shared, compromised, dormant, or over-privileged, with an explanation a reviewer can act on.
3. Produce a defensible, append-only audit record of authentication and privileged activity across the estate, in support of UAMS HIPAA policy 2.1.39 (Audit Controls for Confidential Information) and 2.1.35 (Information Access Management).
4. Keep the agent cheap: no measurable page-load cost, no content bodies, no external calls except to the hub, and a bounded local footprint even when the hub is unreachable.
5. Keep the hub private: behind SSO or 2FA, with role-based read-only access for outside reviewers and exports on request.

Non-goals for v1: enforcement (session termination, forced re-auth), read auditing (which screens or entries were viewed), replacing the external uptime and security monitor, and anything outside WordPress.

---

## 2. Architecture

```
32+ WordPress installs (single sites and subdirectory multisites)
  uamswp-roll-call agent
    hooks -> local queue table (wp_rollcall_queue, per site)
    shipper (WP-Cron or WP-CLI, every 60 s) -> POST /api/v1/events (batched, signed)
    session census (every 5 min + on login/logout) -> POST /api/v1/sessions
    health ping (every 5 min) -> POST /api/v1/health
                     |
                     v  HTTPS, per-install key, HMAC-SHA256 body signature, idempotent batch IDs
roll-call-hub (Laravel 12, PostgreSQL or MySQL, Redis, Horizon)
    ingest API -> events, sessions, health tables
    correlation jobs -> user identities, session overlaps, scores, alerts
    dashboard (Livewire or Inertia) -> sections in section 6
    alerts -> email, Teams webhook, digest
    exports -> CSV, JSON, signed PDF summary
    retention jobs -> hashing and purge by event class
```

The agent never blocks a request on network I/O. Hooks write a row to the local queue; the shipper drains it. If the hub is down, the queue grows to a cap (default 20,000 rows or 7 days), after which the oldest activity rows are dropped but authentication rows are kept, and the health card on the hub turns red because pings stop.

Multisite: the agent is network-activated where a multisite exists; events carry `blog_id` and the hub registers each subsite as its own site under the install. Session census runs once per install (sessions are network-wide), not per subsite.

---

## 3. Agent event catalog

Every event: `install`, `blog_id`, `event`, `occurred_at` (UTC, microseconds), `user_id`, `user_login`, `user_email_hash`, `roles` at the time, `ip`, `ip_class` (uams, va, ach, residential, hosting, tor, unknown; classified on the hub), `user_agent`, `request_id`, `actor_id` when someone acts on another user, `object_type`, `object_id`, `object_label` (title only), `meta` (small JSON, schema per event).

| Class | Events | Hook |
|---|---|---|
| Authentication | `login.success`, `login.failed` (username tried, reason), `logout`, `auth.cookie_expired`, `auth.cookie_bad_hash`, `password.reset_requested`, `password.changed`, `app_password.created`, `app_password.deleted`, `app_password.used` (REST auth), `session.destroyed_others` | `wp_login`, `wp_login_failed`, `wp_logout`, `auth_cookie_expired`, `auth_cookie_bad_hash`, `retrieve_password`, `after_password_reset`, `password_reset`, `wp_create_application_password`, `wp_delete_application_password`, `application_password_did_authenticate`, `wp_destroy_other_sessions` |
| Identity | `user.created`, `user.deleted`, `user.role_changed` (from, to), `user.email_changed`, `user.added_to_site`, `user.removed_from_site`, `superadmin.granted`, `superadmin.revoked` | `user_register`, `deleted_user`, `set_user_role`, `profile_update` (diff email), `add_user_to_blog`, `remove_user_from_blog`, `grant_super_admin`, `revoke_super_admin` |
| Content | `post.published`, `post.updated` (published posts only, with changed fields list: title, slug, status, author, template), `post.trashed`, `post.restored`, `post.deleted`, `media.uploaded`, `media.deleted`, `term.created`, `term.deleted`, `menu.updated` | `transition_post_status`, `post_updated`, `wp_trash_post`, `untrashed_post`, `before_delete_post`, `add_attachment`, `delete_attachment`, `created_term`, `delete_term`, `wp_update_nav_menu` |
| Platform | `plugin.activated`, `plugin.deactivated`, `plugin.installed`, `plugin.deleted`, `theme.switched`, `core.updated`, `plugin.updated`, `theme.updated`, `file.edited` (theme or plugin editor), `option.changed` (watchlist only: siteurl, home, admin_email, users_can_register, default_role, active_plugins, the ACF options for GTM and site identity, Gravity Forms settings), `cron.spawned_manually` | `activated_plugin`, `deactivated_plugin`, `upgrader_process_complete`, `switch_theme`, `_core_updated_successfully`, `wp_edit_theme_plugin_file` (via `add_action` on the AJAX handler), `updated_option` |
| Integrations | `gf.form_saved`, `gf.form_deleted`, `gf.entries_exported`, `gf.notification_changed`; `mcp.call` (from UAMSWP MCP's audit table, forwarded); `form_marshal.blocked`, `form_marshal.exception_granted` | plugin hooks, present only when those plugins are active |

Never captured: post content, excerpts, entry values, passwords, application password secrets, full email addresses (hashed with a hub-issued salt so the hub can link identities across installs without storing addresses in events; the hub's identity table holds the address, access-controlled).

---

## 4. Session census

Every 5 minutes and on every login and logout, the agent reads `session_tokens` user meta for every user who has any (a single `meta_key` query, cheap), and posts a snapshot: user, token hash (never the token), login time, expiry, IP, user agent, and `last_seen` from a small per-user meta the agent updates on `admin_init` and Heartbeat ticks (throttled to once per two minutes per user). The hub diffs snapshots to produce session start, end, and "active in the last N minutes."

This gives "Currently logged in" as a fact from WordPress's own session store, and "Active now" from the touch meta, without a heartbeat to the hub on every request.

---

## 5. Hub data model and correlation

**Installs and sites.** `installs` (name, URL, environment, key, agent version, last ping, queue depth), `sites` (install, blog_id, name, URL).

**Identities.** `identities` merge accounts across installs by email hash, with a manual merge and split UI. One person's page shows every account, role per site, and a unified timeline.

**Sessions.** Derived from census diffs: identity, install, IP, IP class, UA family and OS, started, ended or still open, last active, login event ID.

**Signals and scores.** A job runs every 5 minutes over open and recent sessions and writes `signals` (identity, kind, weight, evidence sentence, first seen, last seen, acknowledged by):

| Signal | Rule | Default weight |
|---|---|---|
| concurrent_ips | 2+ open sessions for one identity from different IPs | 3; 6 if different IP classes |
| concurrent_agents | 2+ open sessions with different UA families at the same time | 2 |
| impossible_travel | two logins whose GeoIP distance / time gap exceeds 900 km/h | 8 |
| new_network | login from an IP class the identity has never used | 2 |
| off_hours | login outside the identity's learned window (after 3 weeks of history), or any login 00:00 to 05:00 local | 1 |
| dormant_reactivated | first login after 120+ days | 3 |
| fail_then_success | 3+ failures then a success within 15 minutes from a new IP | 5 |
| ip_many_accounts | one IP logs into 3+ distinct identities in 24 hours (excluding known office NAT ranges) | 4 |
| app_password_new_ip | application password used from an IP never seen for the identity | 4 |
| address_known_elsewhere | login or application password use from an IP the identity used before only on other installs (shared networks excluded) | 2 |
| broad_admin | administrator on 5+ sites, or super admin | 2 (inventory, not alert) |
| privilege_escalation | role raised to administrator or super admin granted | 6 |
| platform_change | plugin installed or file edited by a non-Web-Services account | 5 |

Score per identity = sum of active signal weights over the last 7 days; thresholds for badge colors and alerts are settings. Every signal carries an evidence sentence ("Sessions open from 144.30.12.5 (UAMS) since 08:02 and 24.117.8.90 (residential, Conway AR) since 09:15").

**Known networks.** Admin-managed CIDR list with labels (UAMS on-premise 144.30.0.0/16, BigScoots, VPN egress, ACH, VA) seeded from the registry IP buckets. Residential versus hosting classification via a local MaxMind GeoLite2 database updated monthly; no per-lookup external calls.

**Retention.** Authentication and identity events 2 years; content and platform events 180 days; session records 1 year; raw IPs replaced by `ip_class` plus a salted hash after 30 days (the hash still supports "same IP" correlation); health pings 30 days. All configurable.

**Integrity.** Each agent batch carries a sequence number and an HMAC over the body with the install key; the hub stores the batch hash and refuses replays. Events are insert-only; there is no update or delete API. Exports include the batch hashes so a reviewer can verify nothing was edited.

---

## 6. Dashboard

Layout: a top bar with estate totals (installs reporting, sessions open, active in last 5 minutes, alerts open) and a site picker that filters everything below.

1. **Currently logged in.** Table: person, site, role, since, last active, IP class and location, UA, signals. Sort by last active. Row expands to the session's event stream.
2. **Active now.** Same, filtered to last 5 minutes, with a small sparkline of active users over the last 24 hours.
3. **Most logins.** Leaderboard for 7, 30, and 90 days by identity and by site, with distinct IP count and distinct UA count beside each, because a high login count with many IPs is the sharing pattern.
4. **Sessions from multiple IPs.** Identities with `concurrent_ips` or `concurrent_agents` signals, score, evidence, acknowledge and add-note actions, and a link to the person page.
5. **Alerts.** Open signals above threshold, newest first, with acknowledge, snooze, and "open ticket" (creates a Markdown summary to paste).
6. **Failed logins.** By username tried (does the account exist?), by IP, over time; a brute-force view with the top sources and a one-click add to a block list that the agent enforces at `authenticate` priority 1 (this is the one enforcement present in v1 because it only affects failed logins).
7. **Accounts.** Per site: never logged in, stale (no login 120 or 180 days), administrators, editors with `unfiltered_html`, application passwords outstanding, users on 3+ sites, super admins. Export any list as CSV for the user audits you already do.
8. **Activity feed.** All events with filters (site, person, event class, IP class, date range) and full-text search on object labels.
9. **Person page.** Every account, role per site, unified timeline, sessions, signals, notes, and a "compare with HR directory" placeholder for a later feed.
10. **Site health.** Per install: agent version, last ping, queued events, clock skew, events per hour, last error. Red when a ping is missed for 15 minutes.
11. **Reports.** Weekly digest preview, HIPAA Office export (date range, person or site, PDF with batch hashes), off-hours activity report.

Access: hub users authenticate with Microsoft Entra ID SSO (UAMS tenant) via Laravel Socialite, or local accounts with TOTP if SSO is not approved. Roles: `operator` (Web Services), `reviewer` (IT Security, HIPAA Office: read-only, exports allowed, notes allowed), `auditor` (read-only, no exports). Every dashboard action is itself logged.

---

## 7. Agent plugin design

```
uamswp-roll-call/
  uamswp-roll-call.php        bootstrap, network-aware activation, queue table
  includes/
    class-collector.php       hook registrations, event normalization
    class-census.php          session_tokens snapshot, last_seen touch
    class-queue.php           insert, drain, cap, backoff
    class-shipper.php         batching, signing, retries, sequence numbers
    class-blocklist.php       failed-login IP block list from the hub
    class-cli.php             wp roll-call status|ship|census|backfill|test-hub
    class-settings.php        hub URL and key (constants in wp-config preferred), event class toggles
    integrations/             gravity-forms.php, uamswp-mcp.php, form-marshal.php
```

Performance rules: hooks do one `$wpdb->insert` and return; no `wp_remote_post` in a request cycle; census and shipper run through WP-Cron with a real system cron on BigScoots (`DISABLE_WP_CRON` plus `wp cron event run --due-now` every minute) so timing is reliable; batches of up to 500 events; gzip.

Configuration: `ROLLCALL_HUB_URL` and `ROLLCALL_INSTALL_KEY` as constants in `wp-config.php` (never in the database on a multisite where site admins can read options); a settings screen shows status only.

Backfill: `wp roll-call backfill` reads existing `session_tokens`, `last_login` user meta (the theme already writes it), and user registration dates so the dashboard has history on day one.

---

## 8. Privacy and governance

- The system records workforce activity on institutional systems. Document it in the web governance KB, and confirm with HR and the HIPAA Office that monitoring notice language already covers it (it usually does under acceptable-use policy). Add a line to the WordPress login screen: "Access to this system is logged."
- Minimize: no content, no reads, hashed emails in the event stream, IPs hashed after 30 days, reviewer role cannot export raw IPs.
- Access to the hub is itself audited and reviewable.
- Data lives on UAMS-controlled infrastructure. If the Forge VPS is Had A Farm's, that is a boundary problem: the hub must run on a UAMS-owned or UAMS-contracted server, not on a personal LLC's VPS. Decide this before deployment (section 11).

---

## 9. Alerts and digests

Immediate (email and optional Teams webhook): `impossible_travel`, `privilege_escalation`, `platform_change` by non-Web-Services, `superadmin.granted`, any identity crossing the score threshold, an install silent for 15 minutes, failed-login burst over 50 in 10 minutes from one IP. Daily digest at 07:00 Central: new signals, top failed-login sources, accounts newly stale, installs with agent errors. Weekly digest: most logins, sharing candidates, role inventory changes, reports produced.

---

## 10. Phasing

**Phase 1: observe (4 to 5 weeks).** Agent with authentication, identity, and platform events, session census, queue, shipper, CLI. Hub ingest, installs and sites, identities, sessions, sections 1, 2, 3, 6, 8, and 10 of the dashboard, SSO or TOTP, retention jobs. Deploy the agent to the local multisite dev site and two low-traffic installs first.

**Phase 2: correlate (3 weeks).** Signals and scores, sections 4, 5, 7, 9, alerts and digests, known networks, GeoIP, exports with batch hashes, Gravity Forms and UAMSWP MCP integrations. Roll the agent to every install.

**Phase 3: enforce, opt-in (2 weeks).** Per-site options: terminate the older session on a new login from a different IP class, force re-authentication after N days, block list sync for failed logins with thresholds, notify the user by email when a new device logs in. Reviewer report templates for the HIPAA Office.

---

## 11. Open questions

1. **Hosting boundary.** The hub must be on UAMS infrastructure or a UAMS-contracted host. Options: a small VPS procured through UAMS on Forge under a UAMS account, the on-premise IT environment, or BigScoots if they offer a non-WordPress app tier. Which is realistic, and who approves it?
2. **SSO.** Can Web Services get an Entra ID app registration for the hub, or should v1 use local accounts with TOTP?
3. **Public or private.** Form Marshal is public with a UAMS pack. Roll Call's agent could follow the same pattern (generic agent on your GitHub, UAMS config in a pack), but the hub is opinionated enough that it may be simpler to keep both private in UAMS-Web. Preference?
4. **Name.** Roll Call is the working name. Alternatives: Headcount, Watchtower, Muster, Sentry Desk. Sky Sentinel is taken by your monitor, so avoid Sentinel.
5. **Off-hours definition.** Learned per person, or a fixed institutional window (06:00 to 20:00 Central, weekdays) with learned exceptions?
6. **Content event scope.** Every post type on every site, or only public post types (skip ACF field groups, reusable blocks, and similar internals)?
