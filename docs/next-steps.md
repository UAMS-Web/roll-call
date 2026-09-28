# What build step 6 needs

Step 6 in CLAUDE.md: integrations. Gravity Forms, UAMSWP MCP audit forwarding, Form Marshal events. Each loads only when its plugin is active.

## Agent

- **Gravity Forms** (`includes/integrations/gravity-forms.php`): `gf.form_saved`, `gf.form_deleted`, `gf.entries_exported`, `gf.notification_changed`. Verify each Gravity Forms hook against the installed version first, as with core hooks. Form title and ID only, never entry values or notification bodies (they can hold addresses).
- **UAMSWP MCP** (`includes/integrations/uamswp-mcp.php`): forward rows from its audit table as `mcp.call`, with the tool name, the user, and the result status. Needs a cursor so each row ships once.
- **Form Marshal** (`includes/integrations/form-marshal.php`): `form_marshal.blocked` and `form_marshal.exception_granted`.
- Add each to `docs/event-catalog.md` and to the hub's `Event::classFor` (class `integration`).

## Hub

- Show integration events in the Activity feed filters and the person timeline (no new pages).
- Decide whether any integration event should raise a signal (for example many entry exports by one person).

## Still open from earlier steps

1. **Failed-login block list** (SPEC section 6): a hub table, a one-click add on Failed logins, and the agent's `class-blocklist.php` reading it through the health response and refusing at `authenticate` priority 1.
2. **Entra ID sign-in** once the app registration is approved.
3. **Production host.** UAMS server being prepped for Statamic is the leading option; see the questions in the conversation notes (OS, firewall for `/api/v1`, isolation from Statamic, hostname and certificate).
4. **BigScoots client IP header**, **real known-network ranges**, and **alert email addresses** for production.
