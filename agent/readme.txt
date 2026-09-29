=== UAMSWP Roll Call ===
Requires at least: 6.4
Requires PHP: 7.4
Stable tag: 0.5.1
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

== Tests ==

    php agent/tests/run.php
