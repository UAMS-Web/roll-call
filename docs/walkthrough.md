# Dashboard walkthrough

A written tour of every section built so far, as it looks with the demo data loaded. No screenshots.

## Getting in

1. Load demo data on a fresh database: `php artisan migrate:fresh --seed`. Demo pings, sessions, and "last active" times are stamped at seeding time, so after 15 minutes every demo install turns red and Active now empties. Re-seed for a live-looking demo. The seeder prints a password and an authenticator secret for `operator@example.org`, `reviewer@example.org`, and `auditor@example.org`.
2. Add the secret to any authenticator app (or paste the `otpauth://` URI that `rollcall:user-create` prints for real users). On a local machine you can skip the app: `herd php artisan rollcall:totp-code operator@example.org` prints the current code (it refuses to run unless `APP_ENV=local`).
3. Open https://roll-call.test. Sign in with email and password, then the six-digit code.

A code works once. Five wrong tries in a minute locks that email and address out for a minute, and 10 wrong codes in an hour lock that person out for the hour. The code must follow the password within 5 minutes, and a sign-in lasts at most 12 hours. Every sign-in, failed sign-in, page view, and button press is written to `dashboard_audit`, which nobody can edit.

With `ROLLCALL_AUTH=sso` the login page shows only **Sign in with Microsoft** (setup is in `docs/deploy-forge.md` step 5). Microsoft signs in only people who already have a hub user with the same email, and only while that user is active; roles still come from the hub. Anyone else sees "That Microsoft account cannot sign in to Roll Call," whatever the reason, and the refusal and its real reason go to `dashboard_audit`. The first Microsoft sign-in ties the hub user to that Entra account; a different Entra account with the same email is refused later. The password form is gone in this mode unless `ROLLCALL_LOCAL_FALLBACK=true`, which shows it under "Operator break-glass sign-in" and accepts operators only. A Microsoft sign-in also lasts at most 12 hours.

## The frame around every page

**Top bar.** Thirteen section links (Logged in, Active now, Alerts, Multiple IPs, Most logins, Failed logins, Activity, Accounts, Site health, Reports, Networks, Block list), your name, your role badge (operator in amber), and Sign out.

**Estate totals.** Four numbers under the top bar:

- *Installs reporting*, shown as `4/5`: installs that sent a health ping in the last 15 minutes, over all active installs. With the demo data one install (Lakeside Clinic Blog) is silent on purpose.
- *Sessions open*: WordPress sessions the latest census says still exist.
- *Active in last 5 min*: distinct people among those sessions whose last wp-admin or Heartbeat touch was within 5 minutes.
- *Alerts open*: open signals with weight 4 or more from the last 7 days, not acknowledged or snoozed. Red when above zero; click it to open Alerts.

**Site picker** (right side, "Showing"). All installs, one install, or one subsite of a multisite install. The choice sticks as you move between sections and narrows all of them, including the totals. For a subsite, session lists show only people who hold a role on that subsite.

**Footer.** A reminder that times are Central and that every view is logged.

## 1. Currently logged in (`/`)

One row per open WordPress session, newest activity first.

| Column | What it shows |
|---|---|
| Person | The identity's display name, with the WordPress login underneath when it differs. |
| Site and role | Install name, then up to three `subsite: role` lines (multisite) or just the role. A "super admin" badge when it applies. |
| Since | When WordPress says the session started, Central time. |
| Last active | "3m ago" style, with the clock time under it. |
| IP | The address and a colored class chip (`uams` green, `residential` amber, `hosting` and `tor` red, `unknown` grey). Reviewers and auditors see `hash 1a2b3c4d5e` instead of the address when the session is more than 30 days old. |
| Browser | Browser family and operating system. |
| Signals | The person's score (sum of open signal weights over 7 days; amber at 4, red at 8) and the names of their top two signals. |

Click a header (Person, Since, Last active, IP) to sort by it. Click any row to open that session's event stream underneath it: every event from the same install and WordPress user since login, newest first, up to 50. Click the row again to close it. The page refreshes itself every 30 seconds.

With demo data: look for `webteam` on Northwind Health. It has two sessions open at once, one from a campus address and one from a residential address in a different browser. That is the sharing pattern Phase 2 will flag.

## 2. Active now (`/active`)

The same table, limited to people active in the last 5 minutes.

Above it is a sparkline of active people over the last 24 hours in 15-minute steps, with the peak value in the corner and the start time and "now" under the line. The demo curve rises through the Central workday and falls off in the evening.

## 3. Most logins (`/logins`)

A leaderboard of successful logins.

- **Period:** 7, 30, or 90 days.
- **By person:** rank, person (and every login they used), logins, distinct IPs, distinct browsers, number of sites, last login. Distinct IPs of 5 or more and distinct browsers of 4 or more turn red. A high login count with many IPs and browsers is what a shared account looks like; in the demo, "Web Team (shared)" sits near the top with both columns red.
- **By site:** rank, install and subsite, logins, distinct people, distinct IPs, distinct browsers, last login.

Distinct IPs are counted by the salted IP hash, so the numbers stay right after raw IPs are purged at 30 days.

## 4. Failed logins (`/failed`)

- **Period:** 24 hours, 7 days, or 30 days. The heading line gives the total.
- **Over time:** a bar chart, one bar per hour (24 hours) or per day (longer periods), in Central time. Hover a bar for its count. In the demo, yesterday at 2 p.m. has a tall bar: sixty attempts in ten minutes against Riverbend.
- **By username tried:** the username, whether an account with that name exists (an amber "yes" means someone is guessing a real account's password), attempts, distinct IPs, installs, and the last attempt. Usernames of existing accounts that look like email addresses arrive masked (`j***@example.org`). A username that matches no account shows in full only if it is a common attack name (admin, root, test); anything else, including something that looks like an email address, shows as `unknown-` plus 4 characters of a fingerprint, like `unknown-3f9a`, because it is often someone's password typed in the wrong box. Repeat attempts with the same text share the same fingerprint, so they still group together (this fingerprint form began with agent 0.6.1; older agents sent the first two characters and the length. Agent versions up to 0.6.1 still send something that looks like an email address masked as an address).
- **By source IP (brute-force view):** the address (or hash for readers, per the 30-day rule) with its class, attempts (red at 50 or more), distinct usernames tried, installs, and first and last attempt. The demo burst comes from `203.0.113.244`, which the demo known networks label `tor`.

Operators see **Block 7 days** beside each source whose raw address is still stored (see section 14).

## 5. Activity feed (`/activity`)

Every event, newest first, 50 to a page.

Filters across the top, all applied as you type or pick:

- *Person:* part of a login or display name.
- *Class:* authentication, identity, content, platform, integration.
- *Event:* any event name the hub has seen.
- *IP class.*
- *From* and *To:* Central dates, inclusive.
- *Object label:* searches titles (post titles, plugin names, application password names).
- *Clear* resets everything.

Each row shows the Central time (hover for the exact UTC stamp), install and subsite, person, the event name colored by class, the object (type, ID, and title), the IP and class, and the browser. Some events add a line: failed logins show the username tried and whether it exists; role changes show "editor to administrator".

The filters are part of the URL, so a filtered view can be bookmarked or sent to a colleague. Every filter change is written to the audit log.

## 6. Site health (`/health`)

One card per install, sorted by name.

- A green top border and a "reporting" badge when a ping arrived in the last 15 minutes. A red border, pink background, and a "silent" badge when not. Disabled installs are faded.
- Under the name: URL, environment, and for multisite the number of subsites.
- **Last ping:** how long ago, and when.
- **Agent:** agent version, then WordPress and PHP versions.
- **Queued events:** how many rows wait in the agent's local queue, and how old the oldest is. Red above 1,000.
- **Clock skew:** the gap between the agent's clock and the hub's at the last ping. Red above 30 seconds.
- **Events per hour:** average over 24 hours, plus the count in the last hour.
- **Not processed:** shown in red when the hub accepted data from the install more than an hour ago and has not processed it yet. The hub keeps trying.
- **Last ship** and **Last error** as the agent reported them.

In the demo, Lakeside Clinic Blog is red: silent for 47 minutes, 1,843 queued events, and a timeout as its last error. Cedar Valley shows 41 seconds of clock skew in red. The page refreshes itself every minute.

### Site page (`/sites/{id}`)

Click a site name on Site health, Most logins (by site), or any event row, or use the "Site page" link beside the picker. One page for one site (one blog of an install):

- **Header:** site name and URL, blog ID, install and environment, agent version, last ping, and queued events. Green or red by the same 15-minute rule as Site health.
- **Currently logged in:** the same table as section 1, limited to people with a role on this site (WordPress sessions are network-wide).
- **Logins:** 7, 30, or 90 days (30 by default). The top 10 people with login count, distinct IPs, and distinct browsers, each linking to the person page.
- **People seen from multiple IPs:** open "different IPs at once" and "different browsers at once" signals for people with a role here, with score and evidence. Acknowledge them on Multiple IPs or the person page.
- **Failed logins, last 24 hours:** the count, top usernames tried, and top source IPs. IP rules are the same as everywhere: reviewers and auditors see a hash for anything older than 30 days.
- **Accounts:** administrators, no login in 120 days, never logged in, and application passwords outstanding. Each count opens that Accounts list with the site picker set to this site.
- **Recent activity:** the last 25 events, with a link to the Activity feed for this site.

With demo data, Northwind Health shows the shared "Web Team" account at the top of Logins with 40 distinct IPs, and in People seen from multiple IPs with sessions open from a campus and a residential address at once.

## 7. Accounts (`/accounts`)

Lists for the user audits Web Services already does. The data comes from the agent's daily roster of every WordPress user (plus login events), so people who never log in show up too. Accounts WordPress has deleted are left out.

Pick a list with the buttons across the top:

- *Never logged in*: no login recorded by the theme's `last_login` meta or by Roll Call.
- *No login in 120 days* and *No login in 180 days*: oldest first.
- *Administrators*: an administrator role on any site.
- *Can post unfiltered HTML (not administrators)*: for example editors on a single site, where WordPress grants it by default. On a multisite only super admins normally have it.
- *Application passwords outstanding*: with the count and when one was last used.
- *People on 3 or more sites*: counts roles across every install, so it finds people whose access has spread.
- *Super admins*.

Each row shows the person (a link to their page), install, login and display name, roles per site with an "unfiltered HTML" tag where it applies, registered date, last login, and application passwords.

**Download CSV** saves the list you are looking at, limited by the site picker. Operators and reviewers see the button; auditors do not, and the export address refuses them. Every export is written to the audit log with the list name and row count. Cells that start with `=`, `+`, `-`, or `@` get a leading apostrophe so a spreadsheet will not run them as formulas.

With demo data: Harper Quinlan, Ellis Norwood, and Rowan Castellan have never logged in; Lena Marchetti has not logged in for over a year; Otis Fairbanks was deleted in WordPress and appears in no list.

## 8. Person page (`/people/{id}`)

Click any person's name anywhere in the dashboard.

- **Heading:** the person's name, how many accounts and installs they have, and how many email hashes link them.
- **Accounts and roles:** every account on every install, WordPress user ID, roles per site, registered date, last login, last active, application passwords. Accounts deleted in WordPress are greyed out with the date.
- **Sessions:** open sessions first, then the 20 most recent that ended, with how each ended (logout, expired, destroyed).
- **Signals:** every signal from the last 7 days, with its evidence, and a score badge beside the name. Operators can acknowledge or snooze each one, and can mark the person as Web Services (exempt from the platform-change signal).
- **HR directory:** a placeholder for a later feed.
- **Notes:** operators and reviewers can add a note. Notes cannot be edited or removed, and each shows who wrote it and when.
- **Timeline:** every event from every account, newest first, with a class filter.

Operators also see two tools:

- **Merge another person into this one.** Search by name or login, then click "Merge into this person" and confirm. Their accounts, email hashes, and notes move here and the other person record goes away. Events do not change, because they point at accounts. Later events from either address land on the merged person. An account that later changes its address stays with its person: if the new address belongs to somebody you know to be the same person, merge them.
- **Split off** (beside each account when there is more than one). Moves that account to a new person, and it stays separate even when new events arrive.

Both are written to the audit log.

## 9. Signals: what they are

A background job checks new events every 5 minutes against fourteen rules and records a **signal** for each finding, with a weight and a plain-English evidence sentence. Evidence never contains a raw IP address; it uses the IP class, city, and the first 8 characters of the address hash, so it stays safe after raw IPs are purged at 30 days.

| Signal | Rule | Weight |
|---|---|---|
| Sessions from different IPs at once | 2+ sessions started in the last day, still open, different addresses | 3, or 6 when the address classes differ |
| Sessions in different browsers at once | same, different browser families | 2 |
| Impossible travel | two logins from cities farther apart than 900 km/h allows | 8 |
| New kind of network | first login ever from that IP class (not counting the very first login) | 2 |
| Off-hours login | midnight to 5 a.m. Central any day, or outside 6 a.m. to 8 p.m. on weekdays unless the person's own 3-week history shows that hour is normal | 1 |
| Dormant account used again | first login after 120+ days | 3 |
| Failures, then success from a new IP | 3+ failures for the login in 15 minutes, then a success from an address never used | 5 |
| One IP, many people | one address logs in as 3+ people in 24 hours (UAMS, VA, and ACH ranges excluded) | 4 |
| Application password from a new IP | used from an address the person never used | 4 |
| Address seen before only on other installs | a login or application password use from an address the person used before, but only on other installs (UAMS, VA, and ACH ranges excluded); once per person, install, and address | 2 |
| Broad administrator access | administrator on 5+ sites, or super admin (inventory only, never an alert) | 2 |
| Privilege escalation | role raised to administrator, account created as one, or super admin granted | 6 |
| Platform change outside Web Services | plugin or theme installed, or file edited, by someone not marked Web Services | 5 |
| Install stopped reporting | an install that was reporting sent no health ping for 15 minutes | 5 |
| Failed-login burst | more than 50 failures in 10 minutes from one address | 5 |

Immediate alerts go by email to `ROLLCALL_ALERT_EMAILS` (and a Teams webhook if `ROLLCALL_TEAMS_WEBHOOK` is set) for impossible travel, privilege escalation, platform changes, silent installs, failed-login bursts, and any person whose score reaches 8. Each is sent once. One that cannot be sent (the mail server is down, say) is tried again every 5 minutes for 7 days, and a red banner on every page says so meanwhile. A finding whose event reached the hub late is still emailed if it is less than 7 days old; a backfill (`rollcall:signals --backfill-days=N`) emails only findings from the last 2 hours. Locally, mail goes to the Laravel log.

If the rules themselves stop for 20 minutes (Horizon is down, say), the hub emails a warning and shows the red banner. When they start again they first check everything that arrived while they were stopped, up to 26 hours back. If one rule fails, the others still run and an email names it.

With demo data: Nolan Voss logged in from Little Rock and then Amsterdam 35 minutes later (impossible travel); the Web Team shared account has sessions open from different kinds of network at once; a scanner in Frankfurt made 60 attempts in 10 minutes; Lakeside Clinic Blog stopped reporting.

## 10. Alerts (`/alerts`)

Signals with weight 4 or more, newest first. An alert stays here until an operator acknowledges it, however old it is, and a snoozed one comes back when its snooze ends. Shown as cards: weight badge, signal name, who it is about (a link to the person), when it was seen, and the evidence.

- **Open**, **Snoozed**, **Acknowledged** tabs.
- Operators see **Acknowledge** (with an optional note typed in the box at the top), **Snooze 1 day**, and **Snooze 7 days**. Reviewers and auditors can read but not act.
- **Open ticket** shows a Markdown summary to copy into a ticket. **Add note** jumps to the person's notes.
- Every acknowledge, snooze, and ticket view is in the audit log.

## 11. Multiple IPs (`/multiple-ips`)

One card per person with open "different IPs" or "different browsers" signals, highest score first, with the score badge and the evidence. This is where shared accounts show up. The same actions as Alerts apply.

## 12. Reports (`/reports`)

- **HIPAA Office export:** pick a Central date range and, optionally, one person (type a name or login). The site picker limits it further. **Download CSV** gives one row per event, each with its batch ID, that batch's SHA-256 and events digest, and the row's own hash (`php artisan rollcall:verify-integrity` recomputes the hashes and digests from the database). **Download PDF summary** gives totals by event, the CSV's SHA-256, every batch with its hash, and a signed manifest. `php artisan rollcall:verify-export "<manifest>" <signature>` confirms a PDF came from this hub unchanged. **Download JSON** gives the same rows as the CSV (without the spreadsheet apostrophes) plus the batch list, a signed manifest, and its signature in one file; `php artisan rollcall:verify-export --json=path/to/export.json` confirms the file came from this hub and that no row was changed, added, or removed. Only operators get raw IPs in an export; reviewers get the IP class and a hash for every row, however recent (on screen they still see IPs under 30 days old); auditors cannot export. Every export is logged with its row count and CSV hash.
- **Off-hours activity:** off-hours login signals in a date range.
- **Daily digest preview** and **Weekly digest preview:** exactly what the 7 a.m. emails would contain right now.

## 13. Known networks (`/networks`)

Labeled address ranges that decide an IP's class before the free MaxMind GeoLite2 database is asked. Everyone can read the list; operators can add a range (checked for a valid format) or remove one, and both are logged. UAMS, VA, and ACH ranges are also treated as shared office addresses by the "one IP, many people" rule. New ranges apply to events that arrive afterward.

Without a known-network match, the class is a guess from the network owner's name in GeoLite2: cable, phone, and satellite companies become `residential`, cloud and hosting companies become `hosting`, and anything else stays `unknown`.

## 14. Block list (`/blocklist`)

The one thing Roll Call enforces: addresses on this list cannot log in to WordPress (wp-login.php and XML-RPC). Sessions already open are never ended.

- **Add** (operators): an address or a range no wider than /24, for 1, 7, or 30 days, on every install or one, with a reason. The hub refuses private and loopback addresses, and anything inside a known network marked uams, va, or ach, because one block there could lock out a whole building.
- **One click** from **Failed logins** ("Block 7 days" beside a source in the brute-force table) and from a **Failed-login burst** alert ("Block this address").
- **Active**, **Expired**, and **Removed** tabs; **Unblock** ends an entry early. Entries are never deleted, so the history stays reviewable. Every add and removal is logged.
- **Delivery** shows, per install, whether the agent has reported the current list. Agents pick up a change with their next health ping, within 5 minutes, and report it on the ping after that.

What a blocked person sees: "Logins from your network are paused after repeated failed attempts. Contact Web Services if you need access." The attempt appears in Failed logins with the reason `rollcall_blocked`.

## What each role can do here

| | Operator | Reviewer | Auditor |
|---|---|---|---|
| All sections | yes | yes | yes |
| Add notes on a person | yes | yes | no |
| Merge and split people | yes | no | no |
| Acknowledge and snooze alerts | yes | no | no |
| Manage known networks | yes | no | no |
| Add and remove block list entries | yes | no | no |
| Raw IPs older than 30 days | yes | no (hash shown) | no (hash shown) |
| Horizon queue dashboard | yes | no | no |
| Account CSV exports and HIPAA Office export | yes | yes | no |
