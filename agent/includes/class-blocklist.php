<?php

/**
 * Failed-login block list: the one enforcement in v1 (SPEC section 6).
 *
 * The hub sends the list in every health response. It affects login attempts
 * only: an address on the list cannot log in through wp-login.php or XML-RPC.
 * Existing sessions, cookies, and application passwords used over REST are not
 * touched. Every entry expires on its own, even if the hub is unreachable.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Block list.
 */
class Rollcall_Blocklist
{
    const OPTION = 'rollcall_blocklist';

    /**
     * Whether this request's address is blocked, decided once at authenticate priority 1.
     *
     * @var bool|null
     */
    private static $blocked = null;

    /**
     * Registers the hooks. A WP_Error at authenticate priority 1 alone is not enough:
     * wp_authenticate_username_password (priority 20) ignores an earlier error and
     * checks the password anyway. So the agent also refuses at wp_authenticate_user
     * (before the password is checked) and once more at the end of the chain.
     */
    public static function init()
    {
        add_filter('authenticate', [__CLASS__, 'on_authenticate_start'], 1, 2);
        add_filter('wp_authenticate_user', [__CLASS__, 'on_authenticate_user'], 1, 1);
        add_filter('authenticate', [__CLASS__, 'on_authenticate_end'], PHP_INT_MAX, 2);
        // Application passwords (REST and XML-RPC) are checked outside the authenticate chain.
        add_action('wp_authenticate_application_password_errors', [__CLASS__, 'on_app_password'], 10, 1);
    }

    /**
     * Whether enforcement is on. A site can switch it off in an emergency with
     * add_filter( 'rollcall_blocklist_enabled', '__return_false' ) in a mu-plugin.
     *
     * @return bool
     */
    public static function enabled()
    {
        return (bool) apply_filters('rollcall_blocklist_enabled', true);
    }

    /**
     * Decides once per request.
     *
     * @return bool
     */
    private static function decide()
    {
        if (self::$blocked === null) {
            self::$blocked = self::enabled() && self::is_blocked(Rollcall_Collector::client_ip(), self::entries(), time());
        }

        return self::$blocked;
    }

    /**
     * Refuses an application password from a blocked address, before it is recorded as used.
     * Receives only the error object, never the password.
     *
     * @param  WP_Error  $error  Errors collected so far.
     */
    public static function on_app_password($error)
    {
        if ($error instanceof WP_Error && self::decide()) {
            $error->add('rollcall_blocked', self::error()->get_error_message());
        }
    }

    /**
     * Decides once per request, and short-circuits with an error. Only when a username was
     * entered: wp-login.php runs the authenticate chain with empty credentials on every page
     * view, and refusing those would log a blank failed login each time the page is opened.
     * The password argument is never received.
     *
     * @param  mixed  $user  User, error, or null.
     * @param  string  $username  Username entered.
     * @return mixed
     */
    public static function on_authenticate_start($user, $username = '')
    {
        self::$blocked = null;

        return self::attempted($username) && self::decide() ? self::error() : $user;
    }

    /**
     * Whether this is a real login attempt (a username was entered).
     *
     * @param  mixed  $username  Username.
     * @return bool
     */
    public static function attempted($username)
    {
        return is_string($username) && trim($username) !== '';
    }

    /**
     * Stops before the password is checked.
     *
     * @param  mixed  $user  User or error.
     * @return mixed
     */
    public static function on_authenticate_user($user)
    {
        return self::decide() ? self::error() : $user;
    }

    /**
     * The last word, whatever other handlers returned.
     *
     * @param  mixed  $user  User, error, or null.
     * @param  string  $username  Username entered.
     * @return mixed
     */
    public static function on_authenticate_end($user, $username = '')
    {
        return self::attempted($username) && self::decide() ? self::error() : $user;
    }

    /**
     * The error shown on the login screen. login.failed records its code, rollcall_blocked.
     *
     * @return WP_Error
     */
    public static function error()
    {
        return new WP_Error(
            'rollcall_blocked',
            __('<strong>Error:</strong> Logins from your network are paused after repeated failed attempts. Contact Web Services if you need access.', 'uamswp-roll-call')
        );
    }

    /**
     * Entries from the last health response.
     *
     * @return array<int, array{cidr: string, expires_at: int}>
     */
    public static function entries()
    {
        $stored = get_site_option(self::OPTION, []);

        return is_array($stored) && isset($stored['entries']) && is_array($stored['entries']) ? $stored['entries'] : [];
    }

    /**
     * Stored list version, or ''.
     *
     * @return string
     */
    public static function version()
    {
        $stored = get_site_option(self::OPTION, []);

        return is_array($stored) && isset($stored['version']) ? (string) $stored['version'] : '';
    }

    /**
     * Saves the list from a health response when its version changed. Malformed
     * entries are dropped.
     *
     * @param  mixed  $config  The response's config.blocklist value.
     * @return bool Whether the stored list changed.
     */
    public static function store($config)
    {
        if (! is_array($config) || ! isset($config['version'])) {
            return false;
        }
        $version = substr((string) $config['version'], 0, 64);
        if ($version === self::version()) {
            return false;
        }
        $entries = [];
        foreach (isset($config['entries']) && is_array($config['entries']) ? $config['entries'] : [] as $entry) {
            if (! is_array($entry) || ! isset($entry['cidr'], $entry['expires_at']) || ! self::acceptable((string) $entry['cidr'])) {
                continue;
            }
            $expires = strtotime((string) $entry['expires_at']);
            // The hub never sends more than 30 days; anything longer is a mistake, so it is capped.
            if ($expires === false) {
                continue;
            }
            $expires = min($expires, time() + 31 * DAY_IN_SECONDS);
            $entries[] = [
                'cidr' => (string) $entry['cidr'],
                'expires_at' => (int) $expires,
            ];
            if (count($entries) >= 1000) {
                break;
            }
        }
        update_site_option(
            self::OPTION,
            [
                'version' => $version,
                'entries' => $entries,
            ]
        );

        return true;
    }

    /**
     * The agent repeats the hub's guardrails, so a hub bug or a bad database row cannot lock out
     * a whole network: ranges no wider than /24 (IPv4) or /64 (IPv6), and never private,
     * loopback, link-local, or unspecified addresses.
     *
     * @param  string  $cidr  Address or range.
     * @return bool
     */
    public static function acceptable($cidr)
    {
        $range = self::parse_cidr($cidr);
        if ($range === null) {
            return false;
        }
        [$network, $bits] = $range;
        $v6 = strlen($network) === 16;
        if ($bits < ($v6 ? 64 : 24)) {
            return false;
        }
        $ip = inet_ntop($network);
        if ($ip === false || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false) {
            return false;
        }
        foreach (['127.0.0.0/8', '169.254.0.0/16', '0.0.0.0/8', '::1/128', 'fe80::/10', '::/128'] as $reserved) {
            if (self::matches($ip, $reserved)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an address matches an unexpired entry.
     *
     * @param  string|null  $ip  Address.
     * @param  array  $entries  Entries with cidr and expires_at (unix time).
     * @param  int  $now  Unix time.
     * @return bool
     */
    public static function is_blocked($ip, array $entries, $now)
    {
        if ($ip === null || $ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        foreach ($entries as $entry) {
            if (! is_array($entry) || (int) $entry['expires_at'] <= $now) {
                continue;
            }
            if (self::matches($ip, (string) $entry['cidr'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an address falls inside a range (or equals a single address).
     *
     * @param  string  $ip  Address.
     * @param  string  $cidr  Address or range.
     * @return bool
     */
    public static function matches($ip, $cidr)
    {
        $range = self::parse_cidr($cidr);
        $clean = Rollcall_Collector::clean_ip((string) $ip);
        $addr = $clean === null ? false : @inet_pton($clean); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input is expected and handled.
        if ($range === null || $addr === false || strlen($addr) !== strlen($range[0])) {
            return false;
        }
        [$network, $bits] = $range;
        $bytes = intdiv($bits, 8);
        if (substr($addr, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = chr((0xFF << (8 - $rest)) & 0xFF);

        return ($addr[$bytes] & $mask) === ($network[$bytes] & $mask);
    }

    /**
     * Parses "address" or "address/bits" into packed address and prefix length.
     *
     * @param  string  $cidr  Address or range.
     * @return array{0: string, 1: int}|null
     */
    public static function parse_cidr($cidr)
    {
        $parts = explode('/', trim($cidr), 2);
        $mapped = stripos($parts[0], '::ffff:') === 0 && filter_var(substr($parts[0], 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        if ($mapped) {
            // ::ffff:a.b.c.d/N covers the IPv4 range a.b.c.d/(N - 96).
            $parts[0] = substr($parts[0], 7);
            if (isset($parts[1])) {
                $parts[1] = ctype_digit($parts[1]) && (int) $parts[1] >= 96 ? (string) ((int) $parts[1] - 96) : 'x';
            }
        }
        $network = @inet_pton($parts[0]); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input is expected and handled.
        if ($network === false) {
            return null;
        }
        $max = strlen($network) * 8;
        if (! isset($parts[1])) {
            return [$network, $max];
        }
        if (! ctype_digit($parts[1]) || (int) $parts[1] > $max) {
            return null;
        }

        return [$network, (int) $parts[1]];
    }
}
