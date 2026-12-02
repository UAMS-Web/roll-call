<?php

/**
 * Local event queue. One table per install ({base_prefix}rollcall_queue),
 * with a blog_id column, so the shipper drains one table on a multisite.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Queue.
 */
class Rollcall_Queue
{
    const MAX_ROWS = 20000;

    /**
     * Above this, even authentication and identity rows are dropped, oldest first, so a flood
     * (for example forged cookies during a hub outage) cannot grow the table without limit.
     */
    const HARD_MAX_ROWS = 100000;

    const MAX_AGE = 604800; // 7 days in seconds.

    /**
     * Event classes that are never dropped by the cap.
     *
     * @var string[]
     */
    const KEEP_CLASSES = ['authentication', 'identity'];

    /**
     * Table name.
     *
     * @return string
     */
    public static function table()
    {
        global $wpdb;

        return $wpdb->base_prefix.'rollcall_queue';
    }

    /**
     * Creates or upgrades the table.
     */
    public static function install()
    {
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			blog_id bigint(20) unsigned NOT NULL DEFAULT 1,
			event_class varchar(20) NOT NULL DEFAULT '',
			payload longtext NOT NULL,
			created_at datetime(6) NOT NULL,
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY class_created (event_class,created_at)
		) {$charset};";
        dbDelta($sql);
        update_site_option('rollcall_db_version', ROLLCALL_DB_VERSION);
    }

    /**
     * Adds one event. This is the only database write a hook makes.
     *
     * @param  array  $event  Normalized event object (api.md).
     * @param  string  $event_class  Event class.
     * @return bool
     */
    public static function insert(array $event, $event_class)
    {
        global $wpdb;
        $json = wp_json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return false;
        }

        return $wpdb->insert(
            self::table(),
            [
                'blog_id' => (int) $event['blog_id'],
                'event_class' => (string) $event_class,
                'payload' => $json,
                'created_at' => rtrim(str_replace('T', ' ', (string) $event['occurred_at']), 'Z'),
                'attempts' => 0,
            ],
            ['%d', '%s', '%s', '%s', '%d']
        ) !== false;
    }

    /**
     * Oldest rows first.
     *
     * @param  int  $limit  Maximum rows.
     * @return array<int, object> Rows with id, payload, attempts.
     */
    public static function fetch($limit)
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, event_class, payload, attempts FROM {$table} ORDER BY id ASC LIMIT %d", (int) $limit));

        return is_array($rows) ? $rows : [];
    }

    /**
     * Deletes rows by ID.
     *
     * @param  int[]  $ids  Row IDs.
     */
    public static function delete(array $ids)
    {
        global $wpdb;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (! $ids) {
            return;
        }
        $table = self::table();
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', $chunk);
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query("DELETE FROM {$table} WHERE id IN ({$in})");
        }
    }

    /**
     * Increments the attempt counter for rows.
     *
     * @param  int[]  $ids  Row IDs.
     */
    public static function touch_attempts(array $ids)
    {
        global $wpdb;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (! $ids) {
            return;
        }
        $table = self::table();
        $in = implode(',', $ids);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("UPDATE {$table} SET attempts = LEAST(attempts + 1, 65535) WHERE id IN ({$in})");
    }

    /**
     * Number of queued rows.
     *
     * @return int
     */
    public static function depth()
    {
        global $wpdb;
        $table = self::table();
        $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $count = $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        $wpdb->suppress_errors(false);

        return (int) $count;
    }

    /**
     * Created time of the oldest row (UTC, MySQL format), or null.
     *
     * @return string|null
     */
    public static function oldest()
    {
        global $wpdb;
        $table = self::table();
        $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $value = $wpdb->get_var("SELECT MIN(created_at) FROM {$table}");
        $wpdb->suppress_errors(false);

        return $value ? (string) $value : null;
    }

    /**
     * Applies the cap rules: 20,000 rows or 7 days. Rows over the cap are
     * dropped oldest first, but only activity rows; authentication and
     * identity rows are always kept. Runs from cron and CLI, never in a
     * page request.
     *
     * @return int Rows dropped.
     */
    public static function prune()
    {
        global $wpdb;
        $table = self::table();
        $keep = "'".implode("','", self::KEEP_CLASSES)."'";
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::MAX_AGE);
        $dropped = 0;

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $dropped += (int) $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE event_class NOT IN ({$keep}) AND created_at < %s", $cutoff));

        $excess = self::depth() - self::MAX_ROWS;
        if ($excess > 0) {
            $dropped += (int) $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE event_class NOT IN ({$keep}) ORDER BY id ASC LIMIT %d", $excess));
        }
        // phpcs:enable

        $dropped += self::collapse_cron_hits();

        $over = self::depth() - self::HARD_MAX_ROWS;
        if ($over > 0) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $dropped += (int) $wpdb->query($wpdb->prepare("DELETE FROM {$table} ORDER BY id ASC LIMIT %d", $over));
        }

        if ($dropped > 0) {
            update_site_option('rollcall_dropped', (int) get_site_option('rollcall_dropped', 0) + $dropped);
        }

        return $dropped;
    }

    /**
     * Keeps one cron.spawned_manually row per 10 minutes. Anyone can hit wp-cron.php, so without
     * this a script could push real platform and content events out of the queue.
     *
     * @return int Rows removed.
     */
    private static function collapse_cron_hits()
    {
        global $wpdb;
        $table = self::table();
        $like = '%'.$wpdb->esc_like('"event":"cron.spawned_manually"').'%';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, created_at FROM {$table} WHERE event_class = %s AND payload LIKE %s ORDER BY id ASC LIMIT 5000", 'platform', $like));
        $seen = [];
        $drop = [];
        foreach ((array) $rows as $row) {
            $bucket = intdiv((int) strtotime((string) $row->created_at.' UTC'), 600);
            if (isset($seen[$bucket])) {
                $drop[] = (int) $row->id;
            } else {
                $seen[$bucket] = true;
            }
        }
        self::delete($drop);

        return count($drop);
    }
}
