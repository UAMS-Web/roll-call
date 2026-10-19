# Decisions: v0 push

Decisions 1 to 119 are in `docs/decisions.md`. This file continues the numbering for the push to a working v0 (October 2026). Each entry is reversible unless it says otherwise.

## 120. Keep the failed-login block list

The v0 request says "observation only, no enforcement features." SPEC 6 item 6 and CLAUDE.md rule 4 make the block list the one sanctioned v1 exception because it affects only failed, unauthenticated attempts. It is already built, and every entry is added by an operator. Kept. It can be turned off per site with the `rollcall_blocklist_enabled` filter, or estate-wide by emptying the hub's list.

## 121. "Per-site tokens" means per-install keys

Each install gets its own key (`rollcall:install-create`, `rollcall:install-rotate-key`, `rollcall:install-disable`). Subsites on a multisite share the install's key: sessions, cron, and `wp-config.php` are network-wide, and a per-subsite key would live in the options table, which CLAUDE.md rule 5 forbids. Events still carry `blog_id`, and the hub registers each subsite as its own site.

## 122. Event class toggles: network admin only, two classes always on

SPEC 7 lists event class toggles and also says the settings screen shows status only. The screen stays a status screen with one small form. Content, platform, and integration events can be switched off. Authentication and identity events cannot, because they are the audit record SPEC 1 goal 3 depends on. The setting is a network option (`get_site_option`) that only users with `manage_network_options` (or `manage_options` on a single site) can change; it holds no secrets.

## 123. Toggles are checked before the filter, and the filter keeps the final say

The stored toggle becomes the starting value of `rollcall_collect_event`, so a site can still turn one event back on in a class that is off, or drop any event. The setting is read once per request. The health ping reports the switched-off classes as `disabled_classes`; the hub's health rules accept fields they do not list (checked against the validator), so the hub ignores it until a column and a dashboard line are added. `docs/api.md` does not list it yet.

## 124. MCP forwarding passes rows by while integration events are off

Before this change, dropping `mcp.call` with `rollcall_collect_event` stopped the forwarder at the first row on every run, and switching back on would have sent the whole backlog. Now the forwarder asks the collector first and moves its bookmark past rows that are switched off. Off means not recorded, the same as for every other class.

## 125. Phase 3 extension points carry no behavior

`rollcall_event_recorded` passes the event class as a second argument (the event array has no class field). It fires only after a successful insert, inside the re-entry guard, and anything a listener throws is caught. `Rollcall_Policy::enabled()` answers false for every policy; an unknown policy name never reaches the `rollcall_policy_enabled` filter, and only a boolean `true` from the filter turns a policy on. Nothing in the plugin calls it yet.

## 130. Entra ID signs in existing hub users only, matched on the sign-in name

With `ROLLCALL_AUTH=sso`, `/auth/entra/callback` looks up the hub user whose email equals the Entra account's user principal name (case-insensitive) and signs them in only if that user is active. It never creates a user and never reads a role from Entra: operators still create people with `rollcall:user-create`, and roles stay in the hub. The UPN is what `socialiteproviders/microsoft-azure` returns as the email; the `mail` attribute can be empty or differ, and for guest accounts it holds an outside address, so it is not used. Both routes are always registered (so `route:cache` does not depend on the mode) and return 404 unless the mode is `sso`.

## 131. Bind the Entra object ID at the first sign-in

A new nullable, unique `users.entra_object_id` column stores the Entra object ID the first time a user signs in with Microsoft. Later sign-ins must carry the same ID, so an account deleted and recreated in Entra with the same email, or a renamed account that inherits an address, cannot take over a hub user. An ID already bound to another hub user is refused too. To re-bind after a legitimate change, an operator clears the column (`docs/deploy-forge.md` step 5). There is no command for this yet.

## 132. One tenant only

The hub refuses to start a Microsoft sign-in while `ROLLCALL_ENTRA_TENANT_ID` is empty or one of the shared values `common`, `organizations`, or `consumers`, and audits the attempt as `not_configured`. A shared tenant would let accounts from any organization reach the email match.

## 133. One refusal message, real reason in the audit

Every refusal after Microsoft answers (no matching user, disabled user, object ID mismatch, object ID already bound, missing claims) shows the same sentence, so the page never says whether an email is a hub user. The real reason goes to `dashboard_audit` as `login_failed` with target `sso`, the email domain (not the full address, as with local sign-in), and the hub user ID when one matched. A callback Microsoft did not complete (cancelled consent, state mismatch, Microsoft unreachable) gets a "did not finish" message and is audited as `provider_error`; no user lookup has happened at that point.

## 134. Break-glass local sign-in: off by default, operators only

With `ROLLCALL_AUTH=sso`, the password and TOTP routes return 404 unless `ROLLCALL_LOCAL_FALLBACK=true`. With the flag on, the login page shows the form under "Operator break-glass sign-in" and only operators get through; a reviewer or auditor with the right password sees the same message as a wrong password, and the refusal is audited as `fallback_operators_only`. Successful break-glass sign-ins are audited with `fallback: true`. The flag exists so an Entra outage or an expired client secret does not lock Web Services out of the hub; turn it off again afterward.

## 135. Microsoft sign-in throttle is per address

The local password step is limited per email and address. The Entra steps carry no email, and many people share one campus NAT address, so each step (redirect and callback, counted separately) allows 20 a minute per address, the same as the local per-address cap. Microsoft's own sign-in page does the per-account lockout. Absolute session length (12 hours) and session regeneration are the same as local sign-in.

## 136. JSON export is self-verifying

The JSON event export carries the same rows, filters, row limit, role gate, IP masking, and audit as the CSV. Unlike the CSV, it is one file that proves itself: `manifest` (the exact signed text), `signature`, a readable `batches` list, and `events`. The manifest has `"format": "json"` and `events_sha256`, the SHA-256 of the rows in one fixed JSON encoding (unescaped slashes and Unicode). `rollcall:verify-export --json=path` checks the signature, re-encodes the rows and compares the hash, checks the row count, and checks every row's batch and the `batches` list against the manifest. Because the hash is over the decoded rows, re-saving the file with different spacing still verifies, but any changed, added, or removed value does not. The CSV and PDF manifests are unchanged, and CSV output is byte for byte the same as before.

## 137. JSON rows are strings or null, without spreadsheet apostrophes

Each JSON row has the CSV's columns in the CSV's order. Values are strings or null (never numbers), so decoding and re-encoding cannot change them. Missing values are `null` rather than empty strings. The leading apostrophe the CSV adds to cells starting with `=`, `+`, `-`, or `@` is not added in JSON, because JSON is not opened as a spreadsheet and the apostrophe would change the data.

## 140. The site page's scope is the site in its address, not the site picker

`/sites/{site}` builds its own `Scope` (install, site, blog) and passes it to the same query code the other sections use, so each section means here what it means on its own page with the picker set to this site. The picker in the top bar still drives the estate totals and every other page; opening a site page does not change it.

## 141. "On this site" for sessions, accounts, and multiple-IP signals means "holds a role on this blog"

WordPress sessions and users are network-wide, so the site page follows the rule the site picker already uses for sessions: an account with a role on this blog (`roles_by_blog`). Events, logins, and failed logins carry `site_id` and are filtered by it directly. The multiple-IPs section uses the same role rule for `concurrent_ips` and `concurrent_agents` signals, which are about a person and carry no install. The Multiple IPs page itself is unchanged (it narrows only by install).

## 142. Login period on the site page: 7, 30, or 90 days, default 30, locked

`$days` is `#[Locked]`; `setDays()` accepts 7, 30, or 90 and ignores anything else, and `render()` falls back to 30. The default is 30 rather than Most logins' 7 because one site has fewer logins than the estate. The period is not in the URL.

## 143. Links "for this site" set the site picker, and the picker keeps other query parameters

The Accounts, Activity feed, Failed logins, and Most logins pages filter only through the site picker, so the site page links to them with `?scope=site:N`. `ApplyScope` now redirects to the same address without `scope` but with every other parameter (it used to drop them all), so `/accounts?scope=site:4&list=never` lands on the Never logged in list for that site. The picker form sends only `scope`, so its behavior is unchanged.

## 144. Shared queries take a Scope

To reuse rather than copy, `MostLogins::byPerson()`, `FailedLogins::base()`, `byUsername()`, and `byIp()` are now public static and take a `Scope` and a row limit. `ShowsSessions` gained `sessionScope()` (the picker by default), which the site page overrides. The Currently logged in and Active now table moved to `partials/sessions-table.blade.php` unchanged.

## 145. Where a site name links to the site page

Site health (the install name for a single-site install, and a Sites row listing each subsite for a multisite), Most logins by site, and the site column of every event row (Activity feed, person page timeline, session expansions). A "Site page" link appears beside the picker when it is set to one site, or to an install with only one site. No new navigation tab: the page is reached by clicking a site.

## 146. The site page has no actions of its own

Acknowledge, snooze, notes, and one-click blocks stay on Multiple IPs, the person page, and Failed logins; the site page links there. The only actions on the page are the period buttons, sorting, paging, and expanding a session row, all audited by the existing Livewire middleware.

## 150. Only operators get raw IPs in an export

SPEC 8 says the reviewer role cannot export raw IPs. The event export (CSV, JSON, and the PDF built from the same rows) used the on-screen rule, which shows reviewers raw IPs for rows under 30 days old. Now `User::canExportRawIp()` (operators only) decides the `ip` column: operators get the raw IP while retention still holds it; everyone else gets `hash` plus the first 10 characters of the salted hash, at any age, beside the full `ip_class` and `ip_hash` columns. Auditors still cannot export at all. The on-screen rule is unchanged: reviewers and auditors see raw IPs under 30 days old on the dashboard. The Accounts CSV carries no IP, and the PDF lists no IP, so neither changes. The Alerts "open ticket" text is copied from the screen, not exported through `can:export`, and is out of scope here.

## 151. Disabled event classes are stored and shown; changing them is a platform change

Supersedes the "hub ignores it" part of 123. The health ping's `disabled_classes` is validated (a list of at most 3, each one of `content`, `platform`, `integration`, no repeats; anything else is a `422`) and stored on `installs.disabled_classes` (nullable JSON) in that fixed order, replaced by every ping. A ping without the field (agent before 0.6.0) stores null, meaning "not reported", which shows nothing; an empty list means everything is on. A non-empty list shows "Event classes off: content, platform" as a warning badge on the Site health card and in the site page header. The agent's new `rollcall.classes_changed` event is classed `platform` by a new `rollcall` prefix in `Event::classFor()` (it would otherwise have fallen to `integration`), shows "event classes off: X (was Y)" in event rows, and is one of the events `platform_change` watches, so switching collection off by someone not marked Web Services raises a weight-5 signal and an immediate alert. `rollcall:db-grant` needs nothing new: its grants are per table and cover new columns.

## 152. Recomputable integrity digests for events

SPEC 5 wants exports a reviewer can use to verify nothing was edited. The batch body hash cannot serve: the body is discarded after processing, so nobody can recompute it. Now:

- Each event row gets `row_hash`, SHA-256 of a canonical JSON text of every stored column except the raw `ip` (retention clears it) and the row ID (not known before the insert), plus `batch_position`, the event's place in the batch as sent. It is computed in PHP and set in the `INSERT`; event rows are never updated for it. Normalization (sorted JSON keys, fixed timestamp and coordinate text) makes it recompute exactly from what PostgreSQL returns; the ingest code now stores coordinates as the four-decimal text the column keeps, so no rounding happens in the database.
- Each events batch gets `row_index` (one `[position, class, occurred_at, row_hash]` entry per row actually stored under it), `events_digest`, and `event_count`. The digest is over lines of `position class occurred_at row_hash`, not over the row hashes alone: with the class and time bound in, `rollcall:verify-integrity` can tell rows retention removed (older than their class's period) from rows deleted early, and a later change to the index that tries to pass a deletion off as retention breaks the digest an export already pinned.
- A trigger on `batches` refuses changes to `body_hash`, `signature`, and, once set, `row_index`, `events_digest`, and `event_count`. The app login can update batches (status, payload), so without it the app login could rewrite a digest.
- `rollcall:verify-integrity {--batch=} {--since=}` reports each events batch ok, pruned, unhashed (stored before this change; not a failure), or edited (fails). Seeded demo batches are hashed too.
- CSV and JSON rows add `batch_events_digest` and `row_hash`; the JSON `batches` list and the PDF batch table add the digest; the signed manifest adds `events_digests`. `rollcall:verify-export --json` checks that rows of hashed batches carry a row hash and the manifest's digest, and still accepts JSON exports made before this change.

Residual risk: someone with the database owner login can rewrite rows, hashes, index, and digest together (or disable the trigger), and `verify-integrity` would then report ok. The external anchor is the exports already handed to the HIPAA Office, whose signed manifests pin each batch's digest at that time; a database that disagrees with them has changed since. The app login (what the web app runs as) cannot do this. A row inserted by the app login into an existing batch is caught as "added". Changing a retention period after rows were pruned can make an old pruning look early. Not reversible in the sense that rows stored before this change stay unhashed: their original values cannot be vouched for after the fact.

## 153. The ingest docs follow the code's check order

`docs/api.md` listed the salt check as step 0, before the signature. The code (`IngestGate::admit`, which runs after `VerifyInstallSignature`) checks it after the signature and the per-install rate limit. The order in code is kept, and the doc now matches it: an unsigned caller gets `401` and learns nothing about the hub's configuration, and a misconfigured hub still stores nothing. The doc also now lists both rate limits and the control-character check where they actually run (the latter right after decoding, before the replay checks), and says "four write endpoints".

