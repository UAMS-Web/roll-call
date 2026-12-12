=== UAMSWP Roll Call ===
Requires at least: 6.4
Requires PHP: 8.2
Stable tag: 0.8.2
Network: true

Records authentication, identity, content, and platform events, plus a daily roster of every user, and ships them to the Roll Call hub. Observes only; it changes no session state.

== Install ==

1. Copy or symlink this folder to wp-content/plugins/uamswp-roll-call.
2. Add the two constants to wp-config.php (never to the options table):

    define( 'ROLLCALL_HUB_URL', 'https://hub.example.org' );
    define( 'ROLLCALL_INSTALL_KEY', '<install-id>.<secret>' );

   The hub issues the key with: php artisan rollcall:install-create
3. Activate. On a multisite, network-activate (single-site activation on a network is refused):

    wp plugin activate uamswp-roll-call --network --url=https://example.test

4. Check the connection:

    wp roll-call test-hub --url=https://example.test

== Cron ==

Hooks never make network calls. They write one row to {base_prefix}rollcall_queue. Shipping runs from WP-Cron on the main site:

* rollcall_cron_ship, every minute: apply cap rules, ship events, send a census after logins or logouts.
* rollcall_cron_census, every 5 minutes: session snapshot.
* rollcall_cron_health, every 5 minutes: health ping (also fetches the hub-issued email salt).
* rollcall_cron_roster, daily: roster of every user (roles, registration, last login, application passwords) in pages of 1,000.

For reliable timing, disable page-load cron and run it from the system every minute:

    define( 'DISABLE_WP_CRON', true );
    * * * * * wp cron event run --due-now --url=https://example.test --path=/path/to/wordpress

== CLI ==

    wp roll-call status --url=https://example.test
    wp roll-call ship --url=https://example.test
    wp roll-call census --url=https://example.test
    wp roll-call backfill --url=https://example.test
    wp roll-call test-hub --url=https://example.test

== Queue cap ==

20,000 rows or 7 days. Past either limit, the oldest activity rows are dropped; authentication and identity rows are kept up to a hard ceiling of 100,000 rows, past which the oldest rows of any kind are dropped. Every drop is counted in `wp roll-call status`.

== Event classes ==

Network Admin > Settings > Roll Call (Settings > Roll Call on a single site) can switch off content, platform, and integration events. Authentication and identity events are always on. Only users with manage_network_options (manage_options on a single site) can change this. The rollcall_collect_event filter still has the final say per event.

== Tests ==

    php agent/tests/run.php

To list the lines no test runs (needs PCOV or Xdebug):

    php -d xdebug.mode=coverage agent/tests/coverage.php

== Changelog ==

= 0.8.2 =
* A password sign-in over XML-RPC is recorded as login.success with via xmlrpc.
* With User Switching active, switching to another user, back, or off is recorded as session.switched_to, session.switched_back or session.switched_off.

= 0.8.0 =
* A control character in a value sent to the hub, such as in a browser name or a typed username, is replaced with U+FFFD, so the hub no longer refuses the event.
* After the hub refuses a row, the rest of the queue ships in the same run instead of the next one.
* Every save of a post is recorded. One block editor save now records two post.updated where the editor shows classic meta boxes.
* A save that sets a published post's status to trash is recorded as post.trashed, and one that publishes a trashed post as post.published.
* Roles given or taken through WP_User::add_role() and remove_role(), which the REST API uses, are recorded as user.role_changed.

= 0.7.2 =
* login.failed: what is sent for a username that matches no account changed again; see docs/event-catalog.md in the hub repository.

= 0.7.1 =
* login.failed: how a username that matches no account is reported changed; see docs/event-catalog.md in the hub repository.

= 0.7.0 =
* Requires PHP 8.2 or later (the plugin header and readme now declare it).
* user.deleted is reported only when a user is deleted, not when a user is removed from one site of a network.

= 0.6.1 =
* The queue cap rules now run every minute even before wp-config.php has the hub constants, so an unconfigured install no longer grows the queue without limit. No request leaves the site until it is configured.
* New platform event rollcall.classes_changed (from and to lists of switched-off classes) when the event class toggles change, from the settings form or a direct option update such as wp site option update. It is recorded even while platform events are off.
* login.failed: a username that matches no account and is not a common name is now sent as unknown- plus the first 8 hex characters of its username_hash, instead of its first two characters and length.
* option.changed: the uams-2020 site identity options are an explicit list instead of every option starting options_uamswp_. New rollcall_watched_options filter to add or remove value options.

= 0.6.0 =
* Event class toggles on the settings screen: content, platform, and integration events can be switched off; authentication and identity cannot.
* New rollcall_event_recorded action after each queued event, and Rollcall_Policy (every Phase 3 policy off, rollcall_policy_enabled filter) as extension points. No enforcement added.
* Health ping reports the switched-off classes (disabled_classes).
* UAMSWP MCP forwarding passes rows by while integration events are off, instead of stopping at the first row.
