- [Signature rejected (401)](#signature-rejected-401)
- [No response from the hub](#no-response-from-the-hub)
- [Hub answers 503](#hub-answers-503)
- [Another Roll Call run holds the lock](#another-roll-call-run-holds-the-lock)
- [An install is red on Site health](#an-install-is-red-on-site-health)
- [A red banner about alerts](#a-red-banner-about-alerts)
- [A red banner about site data](#a-red-banner-about-site-data)
- [New-address signals after a site was offline](#new-address-signals-after-a-site-was-offline)

## Signature rejected (401)

`wp roll-call test-hub` reports `Signature rejected (401)`. The install ID is unknown, the install is disabled, or the key does not match. Check `ROLLCALL_INSTALL_KEY` against the hub; issue a new key with `rollcall:install-rotate-key` if it is lost.

## No response from the hub

`No response from the hub:` followed by an error. The WordPress server cannot reach the address in `ROLLCALL_HUB_URL`. Check the address, DNS, the certificate and any firewall between the two.

## Hub answers 503

`ROLLCALL_EMAIL_SALT` or `ROLLCALL_IP_HASH_SALT` is shorter than 32 characters. Set both on the hub. The agent keeps its queued events and retries.

## Another Roll Call run holds the lock

A cron run or another command is shipping. Try again in a minute.

## An install is red on Site health

No health ping arrived for 15 minutes. On the install, run `wp roll-call status` and read the last error, then confirm that server cron is running `wp cron event run --due-now` every minute.

## A red banner about alerts

- **The alert checks have not run yet, or last finished a while ago.** The signal rules run every 5 minutes. Check that the scheduler runs every minute and that Horizon is running (`php artisan horizon:status`). When they start again they check what arrived in the meantime, up to 26 hours back; for a longer gap, run `php artisan rollcall:signals --backfill-days=N`.
- **No alert email or Teams webhook is set up.** Set `ROLLCALL_ALERT_EMAILS` or `ROLLCALL_TEAMS_WEBHOOK`. Until then nothing is sent; read the Alerts page.
- **Not sent: "...".** A warning about the hub itself reached nobody. Its full text is in the Laravel log. The line goes after 7 days.
- **Alerts could not be sent.** Email or Teams refused them. Read the Laravel log for the reason, fix the mail settings or the webhook, and the hub sends them within 5 minutes. Until then, read them on the Alerts page.

## A red banner about site data

The hub accepted data from a site more than an hour ago and has not processed it. The site has deleted its own copy. **Site health** shows which installs, and an alert goes out once a day.

1. Check that Horizon is running (`php artisan horizon:status`).
2. Run `php artisan rollcall:batches` to see each one and its error. The Laravel log has the details.
3. Fix the cause. The hub tries again every hour; `php artisan rollcall:batches --retry` tries now.

**Warning:** after 30 days (`ROLLCALL_RETAIN_RAW_IP_DAYS`) the hub erases what it still could not process, because it holds raw IP addresses.

## New-address signals after a site was offline

A login or application password use counts toward a person's known addresses, networks and usual hours only if it reached the hub within 24 hours of when it happened. When a site could not reach the hub for longer, its queued events still appear in the activity feed but do not count, so the person's next use of the same address can raise an application-password new-address alert, a new-network signal or an off-hours signal. Check the person's activity feed: if the address appears in the late events, the outage explains the signal.
