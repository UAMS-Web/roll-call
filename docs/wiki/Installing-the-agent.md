Written against v0.6.1.

At the end, a WordPress install reports to the hub and shows green on **Site health**. Requirements: WordPress 6.4 or later and PHP 8.2 or later (the 8.2 floor applies from the release after v0.6.1; v0.6.1 declares 7.4).

One key covers a whole multisite network. Every subsite reports under it, and the hub lists each subsite as its own site. On a network, use the main site's address for every `--url=`.

1. On the hub, register the install and copy the two lines it prints. The key is shown only once.

   ```bash
   php artisan rollcall:install-create "Site name" https://site.example.org --environment=production
   ```

2. Paste both lines into `wp-config.php`, above "That's all, stop editing!". Never put them in the database: subsite administrators can read options.

   ```php
   define( 'ROLLCALL_HUB_URL', 'https://hub.example.org' );
   define( 'ROLLCALL_INSTALL_KEY', '<install-id>.<secret>' );
   ```

3. Copy `agent/` to `wp-content/plugins/uamswp-roll-call` and activate it. On a multisite it must be network-activated (activating it on one subsite is refused); on a single site leave off `--network`.

   ```bash
   wp plugin activate uamswp-roll-call --network --url=https://site.example.org
   ```

4. Run cron from the server every minute instead of on page loads.

   ```bash
   # wp-config.php
   define( 'DISABLE_WP_CRON', true );
   # crontab
   * * * * * wp cron event run --due-now --url=https://site.example.org --path=/path/to/wordpress
   ```

5. Check the connection, then load history.

   ```bash
   wp roll-call test-hub --url=https://site.example.org    # expect HTTP status: 202
   wp roll-call backfill --url=https://site.example.org
   wp roll-call status --url=https://site.example.org      # queue low, last error empty
   ```

6. On the hub, **Site health** shows the install green and lists each subsite.

**Note:** administrators who can manage network options (or options, on a single site) can switch off content, platform and integration events under **Network Admin > Settings > Roll Call** (**Settings > Roll Call** on a single site). Authentication and identity events stay on.

Next: [Using the dashboard](Using-the-dashboard.md). If a step fails: [Troubleshooting](Troubleshooting.md). Event list: [event catalog](https://github.com/UAMS-Web/roll-call/blob/main/docs/event-catalog.md).
