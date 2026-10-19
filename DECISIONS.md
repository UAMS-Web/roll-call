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
