# After the build order

CLAUDE.md's six build steps are done. What is left, roughly in order of value:

## Before production

1. **Production host.** A UAMS server (the one being prepared for Statamic) is the leading option. Ask IT: operating system and version; whether `/api/v1` can be reachable from BigScoots over HTTPS while the dashboard stays campus-only; a separate site, database, and Linux user from Statamic; hostname and certificate. Then write `docs/deploy.md` for that server.
2. **BigScoots client IP header**, so events show the visitor's address instead of the proxy's.
3. **Real known-network ranges** for UAMS, VA, ACH, and VPN egress (Networks page).
4. **Alert email addresses** (`ROLLCALL_ALERT_EMAILS`) and, if wanted, a Teams webhook.
5. **Entra ID sign-in** once the app registration is approved (`ROLLCALL_AUTH=sso`).
6. **Allow roll-call.test in the dev site's local-guard** (your one-line change) so the dev site's cron can ship on its own.

## From the security review (for the production deployment)

- Run migrations and the retention job as a database role that owns the tables, and the web app and workers as a role that does not, so the append-only trigger also holds against a compromised app.
- Set `ROLLCALL_TRUSTED_PROXIES` to the load balancer's addresses if the hub sits behind one, and decide with BigScoots how the agent should learn the real client IP (today it reads `REMOTE_ADDR` only).
- Keep `APP_DEBUG=false`, and generate both salts (32 characters or more) on the server.

## Features still open

- **Block list thresholds** (SPEC Phase 3): add addresses automatically after N failures, per site, opt-in. Today every entry is added by an operator.
- **Signal for bulk entry exports** (for example 3 or more `gf.entries_exported` by one person in a day), if the HIPAA Office wants it.
- **Phase 3 enforcement** (SPEC section 10), per-site opt-in: end the older session on a new login from a different network class, force re-authentication after N days, email the user on a new device.
- **HR directory comparison** on the person page, when a feed exists.
