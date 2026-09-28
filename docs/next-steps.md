# After the build order

CLAUDE.md's six build steps are done. What is left, roughly in order of value:

## Before production

1. **Production host.** A UAMS server (the one being prepared for Statamic) is the leading option. Ask IT: operating system and version; whether `/api/v1` can be reachable from BigScoots over HTTPS while the dashboard stays campus-only; a separate site, database, and Linux user from Statamic; hostname and certificate. Then write `docs/deploy.md` for that server.
2. **BigScoots client IP header**, so events show the visitor's address instead of the proxy's.
3. **Real known-network ranges** for UAMS, VA, ACH, and VPN egress (Networks page).
4. **Alert email addresses** (`ROLLCALL_ALERT_EMAILS`) and, if wanted, a Teams webhook.
5. **Entra ID sign-in** once the app registration is approved (`ROLLCALL_AUTH=sso`).
6. **Allow roll-call.test in the dev site's local-guard** (your one-line change) so the dev site's cron can ship on its own.

## Features still open

- **Failed-login block list** (SPEC section 6, the one v1 enforcement): hub table and one-click add on Failed logins; the agent's `class-blocklist.php` reads it from the health response and refuses listed addresses at `authenticate` priority 1.
- **Signal for bulk entry exports** (for example 3 or more `gf.entries_exported` by one person in a day), if the HIPAA Office wants it.
- **Phase 3 enforcement** (SPEC section 10), per-site opt-in: end the older session on a new login from a different network class, force re-authentication after N days, email the user on a new device.
- **HR directory comparison** on the person page, when a feed exists.
