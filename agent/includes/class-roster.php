<?php

/**
 * Roster: every user on the install, in pages, for the hub's accounts
 * section (docs/api.md "Accounts body (roster)"). Built from a handful of
 * batched queries per page; no per-user blog switching.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Roster builder.
 */
class Rollcall_Roster
{
    const PAGE_SIZE = 1000;

    const MAX_PAGES = 1000;

    const DISPLAY_MAX = 250;

    /* ------------------------------------------------------------------
     * Pure helpers (unit tested in agent/tests/run.php)
     * ------------------------------------------------------------------ */

    /**
     * Splits user IDs into pages. An install with no users still sends one
     * empty page so the hub can finish the roster.
     *
     * @param  int[]  $ids  User IDs.
     * @param  int  $size  Page size.
     * @return array<int, int[]>
     */
    public static function paginate(array $ids, $size = self::PAGE_SIZE)
    {
        $size = max(1, (int) $size);
        $pages = array_chunk(array_values(array_map('intval', $ids)), $size);

        return $pages ? array_slice($pages, 0, self::MAX_PAGES) : [[]];
    }

    /**
     * Count and newest last_used of a user's application passwords.
     * Names, IPs, and hashes are not read into the result.
     *
     * @param  mixed  $items  Unserialized _application_passwords meta.
     * @return array{count: int, last_used_at: string|null}
     */
    public static function app_password_summary($items)
    {
        $count = 0;
        $last = 0;
        if (is_array($items)) {
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $count++;
                if (! empty($item['last_used']) && (int) $item['last_used'] > $last) {
                    $last = (int) $item['last_used'];
                }
            }
        }

        return [
            'count' => $count,
            'last_used_at' => $last > 0 ? Rollcall_Collector::format_utc($last) : null,
        ];
    }

    /**
     * Blog IDs where a user holds unfiltered_html, following core's
     * map_meta_cap(): never when DISALLOW_UNFILTERED_HTML is set; on a
     * multisite only super admins (listed for the subsites where they hold a
     * role; they can use it on every subsite); on a single site when a role
     * or a user-level cap grants it and no user-level cap denies it.
     *
     * @param  array<string, array<string, bool>>  $caps_by_blog  Raw capabilities meta per blog (role and cap keys).
     * @param  array<string, array<string, bool>>  $role_caps  Role slug to capability map (single site).
     * @param  bool  $multisite  Multisite.
     * @param  bool  $super_admin  Super admin.
     * @param  bool  $disallowed  DISALLOW_UNFILTERED_HTML.
     * @return int[]
     */
    public static function unfiltered_html_blogs(array $caps_by_blog, array $role_caps, $multisite, $super_admin, $disallowed)
    {
        if ($disallowed) {
            return [];
        }
        $blogs = [];
        foreach ($caps_by_blog as $blog_id => $caps) {
            $caps = is_array($caps) ? $caps : [];
            if ($multisite) {
                if ($super_admin) {
                    $blogs[] = (int) $blog_id;
                }

                continue;
            }
            if (array_key_exists('unfiltered_html', $caps)) {
                if ($caps['unfiltered_html']) {
                    $blogs[] = (int) $blog_id;
                }

                continue;
            }
            foreach ($caps as $name => $granted) {
                if ($granted && ! empty($role_caps[$name]['unfiltered_html'])) {
                    $blogs[] = (int) $blog_id;
                    break;
                }
            }
        }
        sort($blogs);

        return array_values(array_unique($blogs));
    }

    /**
     * Role slugs from a raw capabilities meta array.
     *
     * @param  array<string, bool>  $caps  Raw capabilities meta.
     * @param  array<string, mixed>  $role_names  Known role slugs as keys.
     * @return string[]
     */
    public static function roles_from_caps(array $caps, array $role_names)
    {
        $roles = [];
        foreach ($caps as $name => $granted) {
            if ($granted && (! $role_names || isset($role_names[$name]))) {
                $roles[] = (string) $name;
            }
        }

        return $roles;
    }

    /**
     * Display name masked like a login when it looks like an email address.
     *
     * @param  string|null  $name  Display name.
     * @return string|null
     */
    public static function mask_display_name($name)
    {
        if ($name === null || trim((string) $name) === '') {
            return null;
        }
        $name = trim((string) $name);
        if (strpos($name, '@') !== false) {
            return Rollcall_Collector::mask_login($name);
        }

        return Rollcall_Collector::truncate($name, self::DISPLAY_MAX);
    }

    /* ------------------------------------------------------------------
     * Queries
     * ------------------------------------------------------------------ */

    /**
     * Every user ID on the install, ascending. Taken once per roster so
     * pages never overlap or skip when users are added mid-run.
     *
     * @return int[]
     */
    public static function user_ids()
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $ids = $wpdb->get_col("SELECT ID FROM {$wpdb->users} ORDER BY ID ASC");

        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /**
     * Builds the accounts array for one page of user IDs.
     *
     * @param  int[]  $ids  User IDs.
     * @return array<int, array>
     */
    public static function accounts(array $ids)
    {
        global $wpdb;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (! $ids) {
            return [];
        }
        $in = implode(',', $ids);
        $prefix = $wpdb->base_prefix;
        $salt = Rollcall_Settings::email_salt();

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
        $users = $wpdb->get_results("SELECT ID, user_login, user_email, user_registered, display_name FROM {$wpdb->users} WHERE ID IN ({$in}) ORDER BY ID ASC");
        $meta = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id IN ({$in}) AND ( meta_key LIKE %s OR meta_key IN ( 'last_login', '_application_passwords' ) )",
                $wpdb->esc_like($prefix).'%capabilities'
            )
        );
        // phpcs:enable

        $caps_by_user = [];
        $last_login = [];
        $app_pw = [];
        foreach ((array) $meta as $row) {
            $uid = (int) $row->user_id;
            if ($row->meta_key === 'last_login') {
                $last_login[$uid] = (int) $row->meta_value;

                continue;
            }
            if ($row->meta_key === '_application_passwords') {
                $app_pw[$uid] = maybe_unserialize($row->meta_value);

                continue;
            }
            $blog_id = Rollcall_Census::blog_from_caps_key((string) $row->meta_key, $prefix);
            if ($blog_id === null) {
                continue;
            }
            $caps = maybe_unserialize($row->meta_value);
            $caps_by_user[$uid][(string) $blog_id] = is_array($caps) ? $caps : [];
        }

        $multisite = is_multisite();
        $supers = $multisite ? (array) get_super_admins() : [];
        $disallowed = defined('DISALLOW_UNFILTERED_HTML') && DISALLOW_UNFILTERED_HTML;
        $role_caps = [];
        $role_names = [];
        if (! $multisite) {
            foreach (wp_roles()->roles as $slug => $role) {
                $role_caps[$slug] = isset($role['capabilities']) ? (array) $role['capabilities'] : [];
                $role_names[$slug] = true;
            }
        }

        $accounts = [];
        foreach ((array) $users as $user) {
            $uid = (int) $user->ID;
            $caps = isset($caps_by_user[$uid]) ? $caps_by_user[$uid] : [];
            $is_super = in_array((string) $user->user_login, $supers, true);
            $roles = [];
            foreach ($caps as $blog_id => $blog_caps) {
                $blog_roles = self::roles_from_caps($blog_caps, $role_names);
                if ($blog_roles) {
                    $roles[(string) $blog_id] = $blog_roles;
                }
            }
            $registered = strtotime((string) $user->user_registered.' UTC');
            $login_time = isset($last_login[$uid]) ? $last_login[$uid] : 0;

            $accounts[] = [
                'user_id' => $uid,
                'user_login' => Rollcall_Collector::mask_login((string) $user->user_login),
                'display_name' => self::mask_display_name((string) $user->display_name),
                'user_email_hash' => Rollcall_Collector::email_hash((string) $user->user_email, $salt),
                'registered_at' => $registered > 0 ? Rollcall_Collector::format_utc($registered) : null,
                'last_login_at' => $login_time > 0 ? Rollcall_Collector::format_utc($login_time) : null,
                'roles_by_blog' => (object) $roles,
                'is_super_admin' => $is_super,
                'unfiltered_html_blogs' => self::unfiltered_html_blogs($caps, $role_caps, $multisite, $is_super, $disallowed),
                'app_passwords' => self::app_password_summary(isset($app_pw[$uid]) ? $app_pw[$uid] : []),
            ];
        }

        return $accounts;
    }
}
