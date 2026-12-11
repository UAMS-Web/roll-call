<?php

/**
 * WP-CLI commands: wp roll-call status|ship|census|backfill|test-hub.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Observe and operate the Roll Call agent.
 *
 * ## EXAMPLES
 *
 *     wp roll-call status --url=https://example.test
 *     wp roll-call ship --url=https://example.test
 *     wp roll-call census --url=https://example.test
 *     wp roll-call backfill --url=https://example.test
 *     wp roll-call test-hub --url=https://example.test
 */
class Rollcall_CLI
{
    /**
     * Shows configuration, queue, sequences, backoff, and last error.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table, json, or yaml.
     * ---
     * default: table
     * ---
     *
     * ## EXAMPLES
     *
     *     wp roll-call status --url=https://example.test
     *
     * @param  array  $args  Positional args.
     * @param  array  $assoc_args  Options.
     */
    public function status($args, $assoc_args)
    {
        $items = [];
        foreach (Rollcall_Settings::status_rows() as $field => $value) {
            $items[] = [
                'field' => $field,
                'value' => $value,
            ];
        }
        $format = isset($assoc_args['format']) ? $assoc_args['format'] : 'table';
        WP_CLI\Utils\format_items($format, $items, ['field', 'value']);
    }

    /**
     * Ships queued events now, ignoring backoff, until the queue is empty or
     * a batch fails. Sends a census afterward when logins or logouts shipped.
     *
     * ## EXAMPLES
     *
     *     wp roll-call ship --url=https://example.test
     *
     * @param  array  $args  Positional args.
     * @param  array  $assoc_args  Options.
     */
    public function ship($args, $assoc_args)
    {
        $this->require_config();
        if (! Rollcall_Shipper::lock()) {
            WP_CLI::error('Another Roll Call run holds the lock. Try again in a minute.');
        }
        $dropped = Rollcall_Queue::prune();
        $mcp = Rollcall_Mcp_Forwarder::collect();
        if ($mcp > 0) {
            WP_CLI::log(sprintf('Queued %d UAMSWP MCP audit rows.', $mcp));
        }
        if ($dropped > 0) {
            WP_CLI::warning(sprintf('Cap rules dropped %d activity rows.', $dropped));
        }

        $total = 0;
        $batches = 0;
        $want_census = false;
        $failed = false;
        $refused = '';
        $guard = 0;

        while ($guard++ < 1000) {
            $result = Rollcall_Shipper::ship_events_once();
            if ($result['outcome'] === 'empty') {
                break;
            }
            if (! empty($result['census_wanted'])) {
                $want_census = true;
            }
            if (in_array($result['outcome'], ['accepted', 'duplicate'], true)) {
                $total += $result['count'];
                $batches++;
                WP_CLI::log(sprintf('Batch %s: %d events, %s (HTTP %d).', $result['batch_id'] !== '' ? $result['batch_id'] : '-', $result['count'], $result['outcome'], $result['code']));

                continue;
            }
            if ($result['outcome'] === 'stale') {
                WP_CLI::log('Hub reported a stale sequence; corrected, resending.');

                continue;
            }
            if ($result['outcome'] === 'discarded') {
                WP_CLI::warning(sprintf('Discarded %d unreadable rows.', $result['count']));

                continue;
            }
            if ($result['outcome'] === 'rejected_rows') {
                $refused = (string) get_site_option('rollcall_last_error', '');
                WP_CLI::warning($refused);

                continue;
            }
            $failed = true;
            WP_CLI::warning(sprintf('Batch of %d events failed: %s (HTTP %d). %s', $result['count'], $result['outcome'], $result['code'], (string) get_site_option('rollcall_last_error', '')));
            break;
        }

        if ($want_census && ! $failed) {
            $census = Rollcall_Shipper::send_census();
            WP_CLI::log(sprintf('Census: %d sessions, %s (HTTP %d), batch %s.', $census['count'], $census['outcome'], $census['code'], $census['batch_id'] !== '' ? $census['batch_id'] : '-'));
        }
        Rollcall_Shipper::keep_error($refused);
        Rollcall_Shipper::unlock();

        if ($failed) {
            WP_CLI::error(sprintf('Shipped %d events in %d batches before a failure. Queue depth now %d.', $total, $batches, Rollcall_Queue::depth()));
        }
        if ($refused !== '') {
            WP_CLI::error(sprintf('Shipped %d events in %d batches, but the hub refused some rows. Queue depth now %d.', $total, $batches, Rollcall_Queue::depth()));
        }
        WP_CLI::success(sprintf('Shipped %d events in %d batches. Queue depth now %d.', $total, $batches, Rollcall_Queue::depth()));
    }

    /**
     * Sends a session census snapshot now.
     *
     * ## EXAMPLES
     *
     *     wp roll-call census --url=https://example.test
     *
     * @param  array  $args  Positional args.
     * @param  array  $assoc_args  Options.
     */
    public function census($args, $assoc_args)
    {
        $this->require_config();
        if (! Rollcall_Shipper::lock()) {
            WP_CLI::error('Another Roll Call run holds the lock. Try again in a minute.');
        }
        $result = Rollcall_Shipper::send_census();
        Rollcall_Shipper::unlock();
        if (! $result['ok']) {
            WP_CLI::error(sprintf('Census of %d sessions failed: %s (HTTP %d). %s', $result['count'], $result['outcome'], $result['code'], (string) get_site_option('rollcall_last_error', '')));
        }
        WP_CLI::success(sprintf('Census sent: %d sessions, batch %s (HTTP %d).', $result['count'], $result['batch_id'], $result['code']));
    }

    /**
     * Sends the full account roster (every user, in pages of 1,000), then a
     * session census, so the hub has accounts, registration dates, last
     * logins, and open sessions on day one.
     *
     * ## EXAMPLES
     *
     *     wp roll-call backfill --url=https://example.test
     *
     * @param  array  $args  Positional args.
     * @param  array  $assoc_args  Options.
     */
    public function backfill($args, $assoc_args)
    {
        $this->require_config();
        if (! Rollcall_Shipper::lock()) {
            WP_CLI::error('Another Roll Call run holds the lock. Try again in a minute.');
        }
        $roster = Rollcall_Shipper::send_roster(
            function ($page) {
                WP_CLI::log(sprintf('Roster page %d/%d: %d accounts, %s (HTTP %d), batch %s.', $page['page'], $page['pages'], $page['count'], $page['outcome'], $page['code'], $page['batch_id'] !== '' ? $page['batch_id'] : '-'));
            }
        );
        if (! $roster['ok']) {
            Rollcall_Shipper::unlock();
            WP_CLI::error(sprintf('Roster stopped after %d of %d pages. %s', $roster['sent'], $roster['pages'], (string) get_site_option('rollcall_last_error', '')));
        }
        $census = Rollcall_Shipper::send_census();
        Rollcall_Shipper::unlock();
        WP_CLI::log(sprintf('Census: %d sessions, %s (HTTP %d), batch %s.', $census['count'], $census['outcome'], $census['code'], $census['batch_id'] !== '' ? $census['batch_id'] : '-'));
        if (! $census['ok']) {
            WP_CLI::error('Roster sent, but the census failed. '.(string) get_site_option('rollcall_last_error', ''));
        }
        WP_CLI::success(sprintf('Backfill sent: roster %s with %d accounts in %d pages, and %d sessions.', $roster['roster_id'], $roster['accounts'], $roster['pages'], $census['count']));
    }

    /**
     * Sends a signed health ping and reports whether the hub accepted it.
     *
     * ## EXAMPLES
     *
     *     wp roll-call test-hub --url=https://example.test
     *
     * @subcommand test-hub
     *
     * @param  array  $args  Positional args.
     * @param  array  $assoc_args  Options.
     */
    public function test_hub($args, $assoc_args)
    {
        $this->require_config();
        WP_CLI::log(sprintf('Hub: %s  Install ID: %s', Rollcall_Settings::hub_url(), Rollcall_Settings::install_id()));
        $result = Rollcall_Shipper::send_health();
        if ($result['code'] === 0) {
            WP_CLI::error('No response from the hub: '.$result['error']);
        }
        WP_CLI::log(sprintf('HTTP status: %d', $result['code']));
        if ($result['code'] === 401) {
            WP_CLI::error('Signature rejected (401). Check ROLLCALL_INSTALL_KEY against the hub.');
        }
        if (! $result['ok']) {
            WP_CLI::error(sprintf('Hub did not accept the ping: %s.', $result['outcome']));
        }
        WP_CLI::log('Signature accepted.');
        WP_CLI::log('Email salt known: '.(Rollcall_Settings::email_salt() !== '' ? 'yes' : 'no'));
        WP_CLI::success(sprintf('Health ping accepted, batch %s.', $result['batch_id']));
    }

    /**
     * Stops with an error when the constants are missing or invalid.
     */
    private function require_config()
    {
        $problem = Rollcall_Settings::config_problem();
        if ($problem !== '') {
            WP_CLI::error($problem);
        }
    }
}
