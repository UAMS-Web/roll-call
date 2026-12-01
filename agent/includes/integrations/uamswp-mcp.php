<?php

/**
 * UAMSWP MCP audit forwarding (class integration).
 *
 * UAMSWP MCP writes one row per ability call to {prefix}uamswp_mcp_audit on each
 * site where it is active. The agent does not hook MCP requests; the shipper's
 * cron run reads new rows (a bookmark per site in the network option
 * rollcall_mcp_cursor) and queues one mcp.call event per row. Sent: ability
 * name, outcome, the post ID and title, duration, the number of input fields,
 * MCP's input hash re-keyed with the install key, and MCP's request ID without
 * the client's MCP session ID. Not sent: MCP's error message text or field names.
 *
 * Confirmed against UAMSWP MCP 0.4.1 (includes/services/class-audit-log.php).
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * UAMSWP MCP forwarder.
 */
class Rollcall_Mcp_Forwarder
{
    const CURSOR_OPTION = 'rollcall_mcp_cursor';

    const TABLE_SUFFIX = 'uamswp_mcp_audit';

    const BATCH = 500;

    /**
     * MCP writes an 'attempt' row first and fills it in when the call finishes, in
     * the same request. A row still 'attempt' after this many seconds never will be.
     */
    const ATTEMPT_GRACE = 600;

    /**
     * Queues events for new audit rows on every site that has the table.
     *
     * @return int Rows queued.
     */
    public static function collect()
    {
        $cursor = get_site_option(self::CURSOR_OPTION, []);
        $cursor = is_array($cursor) ? $cursor : [];
        $queued = 0;

        foreach (self::tables() as $blog_id => $table) {
            $last = isset($cursor[$blog_id]) ? (int) $cursor[$blog_id] : 0;
            if ($last > self::max_id($table)) {
                // The table was emptied or recreated: start over rather than wait forever.
                $last = 0;
            }
            $rows = self::rows($table, $last);
            $moved = $last;

            foreach ($rows as $row) {
                if (! self::is_final($row, time())) {
                    // Stop here so this row is read again once it is filled in or abandoned.
                    break;
                }
                if (! Rollcall_Collector::should_collect('mcp.call', 'integration')) {
                    // Switched off (event class toggle or filter): pass the row by, so the
                    // bookmark does not stall and the backlog is not sent when switched on.
                    $moved = (int) $row->id;

                    continue;
                }
                if (! self::queue((int) $blog_id, $row)) {
                    // Not queued (for example a database error): retry from this row next run.
                    break;
                }
                $moved = (int) $row->id;
                $queued++;
            }

            $cursor[$blog_id] = $moved;
        }

        update_site_option(self::CURSOR_OPTION, $cursor);

        return $queued;
    }

    /**
     * Whether a row can be forwarded now.
     *
     * @param  object  $row  Row with outcome and created_at (UTC).
     * @param  int  $now  Unix time.
     * @return bool
     */
    public static function is_final($row, $now)
    {
        if ((string) $row->outcome !== 'attempt') {
            return true;
        }
        $created = strtotime((string) $row->created_at.' UTC');

        return $created !== false && ($now - $created) >= self::ATTEMPT_GRACE;
    }

    /**
     * Number of field names MCP recorded, without the names themselves.
     *
     * @param  string|null  $fields  Comma-separated field names.
     * @return int
     */
    public static function field_count($fields)
    {
        $fields = trim((string) $fields);

        return $fields === '' ? 0 : count(array_filter(array_map('trim', explode(',', $fields))));
    }

    /**
     * A fixed UUID per audit row, so a row forwarded twice (for example after a
     * crash before the bookmark was saved) is stored once: the hub ignores repeats.
     *
     * @param  int  $blog_id  Blog ID.
     * @param  int  $audit_id  Audit row ID.
     * @return string
     */
    public static function event_id($blog_id, $audit_id)
    {
        $h = md5('rollcall-mcp|'.Rollcall_Settings::install_id().'|'.(int) $blog_id.'|'.(int) $audit_id);

        return sprintf('%s-%s-4%s-%s%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), dechex(8 | (hexdec($h[16]) & 3)), substr($h, 17, 3), substr($h, 20, 12));
    }

    /**
     * Audit tables that exist, keyed by blog ID.
     *
     * @return array<int, string>
     */
    private static function tables()
    {
        global $wpdb;
        $tables = [];

        if (! is_multisite()) {
            $table = $wpdb->prefix.self::TABLE_SUFFIX;
            if (self::exists($table)) {
                $tables[1] = $table;
            }

            return $tables;
        }

        $like = $wpdb->esc_like($wpdb->base_prefix).'%'.$wpdb->esc_like(self::TABLE_SUFFIX);
        $found = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like));
        foreach ((array) $found as $table) {
            $middle = substr((string) $table, strlen($wpdb->base_prefix), -strlen(self::TABLE_SUFFIX));
            if ($middle === '') {
                $tables[(int) get_main_site_id()] = (string) $table;
            } elseif (preg_match('/^(\d+)_$/', $middle, $m)) {
                $tables[(int) $m[1]] = (string) $table;
            }
        }

        return $tables;
    }

    /**
     * Highest row ID in a table, or 0.
     *
     * @param  string  $table  Table.
     * @return int
     */
    private static function max_id($table)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name built from the prefix.
        return (int) $wpdb->get_var("SELECT MAX(id) FROM {$table}");
    }

    /**
     * MCP's request ID with the client's MCP session ID removed (MCP writes "session:suffix").
     *
     * @param  string  $request_id  MCP request ID.
     * @return string
     */
    public static function request_suffix($request_id)
    {
        $request_id = (string) $request_id;
        $pos = strrpos($request_id, ':');

        return $pos === false ? $request_id : substr($request_id, $pos + 1);
    }

    /**
     * MCP's input hash is an unsalted SHA-1, so a short input could be guessed from it. It is
     * re-hashed with the install key: still equal for equal inputs, no longer guessable.
     *
     * @param  string  $input_hash  MCP input hash.
     * @return string|null
     */
    public static function keyed_hash($input_hash)
    {
        $input_hash = (string) $input_hash;

        return $input_hash === '' ? null : substr(hash_hmac('sha256', $input_hash, Rollcall_Settings::install_key()), 0, 40);
    }

    /**
     * Whether a table exists.
     *
     * @param  string  $table  Table.
     * @return bool
     */
    private static function exists($table)
    {
        global $wpdb;

        return $table === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    }

    /**
     * Rows after the bookmark, oldest first.
     *
     * @param  string  $table  Table.
     * @param  int  $after  Last forwarded ID.
     * @return array<int, object>
     */
    private static function rows($table, $after)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name built from the prefix above.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, created_at, user_id, ability, post_id, outcome, input_hash, fields, duration_ms, request_id FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", $after, self::BATCH));

        return is_array($rows) ? $rows : [];
    }

    /**
     * Queues one mcp.call event.
     *
     * @param  int  $blog_id  Blog ID.
     * @param  object  $row  Audit row.
     * @return bool Whether the event was queued.
     */
    private static function queue($blog_id, $row)
    {
        $post_id = (int) $row->post_id;
        $label = null;
        if ($post_id > 0) {
            $switched = is_multisite() && get_current_blog_id() !== $blog_id;
            if ($switched) {
                switch_to_blog($blog_id);
            }
            $title = get_the_title($post_id);
            $label = (string) $title === '' ? null : (string) $title;
            if ($switched) {
                restore_current_blog();
            }
        }

        return Rollcall_Collector::record(
            'mcp.call',
            'integration',
            (int) $row->user_id,
            [
                'blog_id' => $blog_id,
                'event_id' => self::event_id($blog_id, (int) $row->id),
                'actor_id' => null,
                'occurred_at' => gmdate('Y-m-d\TH:i:s', (int) strtotime((string) $row->created_at.' UTC')).'.000000Z',
                'ip' => null,
                'user_agent' => null,
                'request_id' => self::request_suffix((string) $row->request_id),
                'object_type' => $post_id > 0 ? 'post' : 'mcp_ability',
                'object_id' => $post_id > 0 ? $post_id : Rollcall_Collector::truncate((string) $row->ability, 64),
                'object_label' => $label,
                'meta' => [
                    'ability' => Rollcall_Collector::truncate((string) $row->ability, 120),
                    'outcome' => Rollcall_Collector::truncate((string) $row->outcome, 20),
                    'duration_ms' => (int) $row->duration_ms,
                    'field_count' => self::field_count($row->fields),
                    'input_hash' => self::keyed_hash((string) $row->input_hash),
                    'audit_id' => (int) $row->id,
                ],
            ]
        );
    }
}
