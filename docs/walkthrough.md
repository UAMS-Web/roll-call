# Dashboard walkthrough (Phase 1)

A written tour of every Phase 1 section, as it looks with the demo data loaded. No screenshots.

## Getting in

1. Load demo data on a fresh database: `php artisan migrate:fresh --seed`. Demo pings, sessions, and "last active" times are stamped at seeding time, so after 15 minutes every demo install turns red and Active now empties. Re-seed for a live-looking demo. The seeder prints a password and an authenticator secret for `operator@example.org`, `reviewer@example.org`, and `auditor@example.org`.
2. Add the secret to any authenticator app (or paste the `otpauth://` URI that `rollcall:user-create` prints for real users). On a local machine you can skip the app: `herd php artisan rollcall:totp-code operator@example.org` prints the current code (it refuses to run unless `APP_ENV=local`).
3. Open https://roll-call.test. Sign in with email and password, then the six-digit code.

A code works once. Five wrong tries in a minute locks that email and address out for a minute. Every sign-in, failed sign-in, page view, and button press is written to `dashboard_audit`, which nobody can edit.

## The frame around every page

**Top bar.** Six section links, your name, your role badge (operator in amber), and Sign out.

**Estate totals.** Four numbers under the top bar:

- *Installs reporting*, shown as `4/5`: installs that sent a health ping in the last 15 minutes, over all active installs. With the demo data one install (Lakeside Clinic Blog) is silent on purpose.
- *Sessions open*: WordPress sessions the latest census says still exist.
- *Active in last 5 min*: distinct people among those sessions whose last wp-admin or Heartbeat touch was within 5 minutes.
- *Alerts open*: greyed out at 0. Signals and alerts arrive in build step 5.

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
| Signals | A dash until build step 5. |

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
- **By username tried:** the username, whether an account with that name exists (an amber "yes" means someone is guessing a real account's password), attempts, distinct IPs, installs, and the last attempt. Usernames that look like email addresses arrive masked (`j***@example.org`).
- **By source IP (brute-force view):** the address (or hash for readers, per the 30-day rule) with its class, attempts (red at 50 or more), distinct usernames tried, installs, and first and last attempt. The demo burst comes from `203.0.113.244`, which the demo known networks label `tor`.

The one-click block list from SPEC section 6 is not built yet; a note under the table says so.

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
- **Last ship** and **Last error** as the agent reported them.

In the demo, Lakeside Clinic Blog is red: silent for 47 minutes, 1,843 queued events, and a timeout as its last error. Cedar Valley shows 41 seconds of clock skew in red. The page refreshes itself every minute.

## What each role can do here

| | Operator | Reviewer | Auditor |
|---|---|---|---|
| All six sections | yes | yes | yes |
| Raw IPs older than 30 days | yes | no (hash shown) | no (hash shown) |
| Horizon queue dashboard | yes | no | no |
| Exports | not built yet | allowed when built | never |
