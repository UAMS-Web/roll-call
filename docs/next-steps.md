# What build step 4 needs

Step 4 in CLAUDE.md: agent content and platform events; hub identity merge across installs; person page; accounts section; retention jobs. Below is what that takes, given how steps 1 to 3 were built.

## Agent

- **Content events** (`post.*`, `media.*`, `term.*`, `menu.updated`). Verify each hook in `~/Herd/uamshealth-dev/wp-includes` first, as for step 2. Scope per CLAUDE.md: public post types, pages, and Find-a-Doc types only; skip ACF field groups, reusable blocks, navigation, and templates. `post.updated` fires for published posts only and carries a `changed` list (title, slug, status, author, template), never content.
- **Platform events** (`plugin.*`, `theme.*`, `core.updated`, `file.edited`, `option.changed` on the watchlist, `cron.spawned_manually`). `upgrader_process_complete` covers installs and updates; `file.edited` needs a hook on the editor AJAX handler; `option.changed` needs the exact ACF option names for GTM and site identity and the Gravity Forms settings keys.
- **Queue cap** already drops content and platform rows first; no change needed.
- **`wp roll-call backfill`** (SPEC section 7): existing `session_tokens`, the theme's `last_login` meta, and registration dates, so the dashboard has history on day one.
- **Proxy header.** BigScoots sits behind a proxy. Decide how the real client IP reaches `REMOTE_ADDR` (server config) or approve a filter in a small mu-plugin. Without it, every event shows the proxy address.

## Hub

- **Identity merge and split UI.** Accounts already link by email hash. Merging moves `accounts.identity_id`; events never change (they reference accounts). Record each merge and split in `dashboard_audit`, operators only.
- **Person page** (section 9): every account, role per site, unified timeline (events via accounts), sessions, notes, and the HR directory placeholder. Link it from every person cell.
- **Accounts section** (section 7): never logged in, stale at 120 and 180 days, administrators, editors with `unfiltered_html` (the agent must send capabilities, not only roles), application passwords outstanding (needs `app_password.created` minus `deleted`, plus backfill), users on 3 or more sites, super admins. CSV export for operators and reviewers only, never auditors, and the export itself audited.
- **Retention jobs** (`ApplyRetention`, scheduled daily): authentication and identity events 2 years, content and platform 180 days, sessions 1 year, health pings 30 days, raw IPs set to null after 30 days (the hash stays). Each run opens a transaction and calls `set_config('rollcall.retention', 'on', true)`; nothing else can modify `events`. Log counts per class.
- **Entra ID sign-in** behind `ROLLCALL_AUTH=sso` (Socialite plus the Microsoft provider), once the app registration question in SPEC section 11 is answered.
- **Scheduler.** Add the retention job and a `horizon:snapshot` to `routes/console.php`; production needs `schedule:run` every minute and Horizon under a process monitor.

## Decisions to get from Brent first

1. Production host for the hub (SPEC section 11, question 1). Nothing in the code assumes one.
2. The BigScoots client IP header.
3. Real known-network ranges to load in place of the demo documentation ranges.
4. Whether reviewers may export CSVs that include raw IPs under 30 days old.
