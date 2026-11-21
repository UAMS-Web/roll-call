<?php

/**
 * Session census: a snapshot of WordPress's own session store
 * (session_tokens user meta) for the whole install, plus a throttled
 * per-user last_seen touch.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Census.
 */
class Rollcall_Census
{
    const MAX_SESSIONS = 5000;

    const TOUCH_INTERVAL = 120;

    const LAST_SEEN_KEY = 'rollcall_last_seen';

    /**
     * Whether this request already touched last_seen.
     *
     * @var bool
     */
    private static $touched = false;

    /**
     * Registers the last_seen touch. Heartbeat requests also fire
     * admin_init (admin-ajax.php), and the static flag keeps it to one
     * check per request.
     */
    public static function init()
    {
        add_action('admin_init', [__CLASS__, 'touch_last_seen']);
        add_filter('heartbeat_received', [__CLASS__, 'touch_on_heartbeat'], 10, 1);
    }

    /**
     * Updates rollcall_last_seen at most once per two minutes per user.
     * User meta for the current user is already in the object cache, so
     * the throttle check costs no query. This is a local write, not network I/O.
     */
    public static function touch_last_seen()
    {
        if (self::$touched) {
            return;
        }
        self::$touched = true;
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return;
        }
        $now = time();
        $last = (int) get_user_meta($user_id, self::LAST_SEEN_KEY, true);
        if ($now - $last < self::TOUCH_INTERVAL) {
            return;
        }
        update_user_meta($user_id, self::LAST_SEEN_KEY, $now);
    }

    /**
     * Heartbeat filter wrapper; returns the response unchanged.
     *
     * @param  array  $response  Heartbeat response.
     * @return array
     */
    public static function touch_on_heartbeat($response)
    {
        self::touch_last_seen();

        return $response;
    }

    /**
     * Builds the sessions snapshot described in docs/api.md.
     *
     * @return array{census: array, sessions: array}
     */
    public static function snapshot()
    {
        global $wpdb;

        $taken_at = Rollcall_Collector::now_utc();
        $now = time();
        $key = Rollcall_Settings::install_key();
        $salt = Rollcall_Settings::email_salt();

        // One query for every user who has any session.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT um.user_id, um.meta_value, u.user_login, u.user_email
				FROM {$wpdb->usermeta} um
				INNER JOIN {$wpdb->users} u ON u.ID = um.user_id
				WHERE um.meta_key = %s",
                'session_tokens'
            )
        );
        $rows = is_array($rows) ? $rows : [];

        $user_ids = [];
        foreach ($rows as $row) {
            $user_ids[] = (int) $row->user_id;
        }
        $extra = self::user_extras($user_ids);
        $supers = is_multisite() ? (array) get_super_admins() : [];
        $sessions = [];
        $complete = true;

        foreach ($rows as $row) {
            $tokens = maybe_unserialize($row->meta_value);
            if (! is_array($tokens)) {
                continue;
            }
            $uid = (int) $row->user_id;
            $login = (string) $row->user_login;

            foreach ($tokens as $verifier => $session) {
                if (! is_array($session) || empty($session['expiration']) || (int) $session['expiration'] < $now) {
                    continue;
                }
                if (count($sessions) >= self::MAX_SESSIONS) {
                    $complete = false;
                    break 2;
                }
                $last_seen = isset($extra[$uid]['last_seen']) ? (int) $extra[$uid]['last_seen'] : 0;
                $sessions[] = [
                    'user_id' => $uid,
                    'user_login' => Rollcall_Collector::mask_login($login),
                    'user_email_hash' => Rollcall_Collector::email_hash($row->user_email, $salt),
                    'roles_by_blog' => (object) (isset($extra[$uid]['roles']) ? $extra[$uid]['roles'] : []),
                    'is_super_admin' => in_array($login, $supers, true),
                    'token_hash' => Rollcall_Collector::verifier_hash((string) $verifier, $key),
                    'login_at' => isset($session['login']) ? Rollcall_Collector::format_utc((int) $session['login']) : null,
                    'expires_at' => Rollcall_Collector::format_utc((int) $session['expiration']),
                    'ip' => Rollcall_Collector::clean_ip(isset($session['ip']) ? $session['ip'] : null),
                    'user_agent' => isset($session['ua']) && $session['ua'] !== '' ? Rollcall_Collector::truncate((string) $session['ua'], Rollcall_Collector::UA_MAX) : null,
                    'last_seen_at' => $last_seen > 0 ? Rollcall_Collector::format_utc($last_seen) : null,
                ];
            }
        }

        return [
            'census' => [
                'taken_at' => $taken_at,
                'complete' => $complete,
            ],
            'sessions' => $sessions,
        ];
    }

    /**
     * Roles per blog and last_seen for a set of users, in one query over
     * the capabilities meta keys and rollcall_last_seen.
     *
     * @param  int[]  $user_ids  User IDs.
     * @return array<int, array{roles: array<string, string[]>, last_seen: int}>
     */
    private static function user_extras(array $user_ids)
    {
        global $wpdb;
        $out = [];
        if (! $user_ids) {
            return $out;
        }
        $prefix = $wpdb->base_prefix;
        $like = $wpdb->esc_like($prefix).'%capabilities';
        $in = implode(',', array_map('intval', array_unique($user_ids)));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results($wpdb->prepare("SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id IN ({$in}) AND ( meta_key LIKE %s OR meta_key = %s )", $like, self::LAST_SEEN_KEY));

        foreach ((array) $rows as $row) {
            $uid = (int) $row->user_id;
            if (! isset($out[$uid])) {
                $out[$uid] = [
                    'roles' => [],
                    'last_seen' => 0,
                ];
            }
            if ($row->meta_key === self::LAST_SEEN_KEY) {
                $out[$uid]['last_seen'] = (int) $row->meta_value;

                continue;
            }
            $blog_id = self::blog_from_caps_key((string) $row->meta_key, $prefix);
            if ($blog_id === null) {
                continue;
            }
            $caps = maybe_unserialize($row->meta_value);
            $roles = [];
            if (is_array($caps)) {
                foreach ($caps as $name => $granted) {
                    if ($granted) {
                        $roles[] = (string) $name;
                    }
                }
            }
            $out[$uid]['roles'][(string) $blog_id] = $roles;
        }

        return $out;
    }

    /**
     * Blog ID from a capabilities meta key: {prefix}capabilities is the
     * main site, {prefix}{id}_capabilities is a subsite.
     *
     * @param  string  $key  Meta key.
     * @param  string  $prefix  Base prefix.
     * @return int|null
     */
    public static function blog_from_caps_key($key, $prefix)
    {
        if ($key === $prefix.'capabilities') {
            return is_multisite() ? (int) get_main_site_id() : 1;
        }
        $quoted = preg_quote($prefix, '/');
        if (preg_match('/^'.$quoted.'(\d+)_capabilities$/', $key, $m)) {
            return (int) $m[1];
        }

        return null;
    }
}
