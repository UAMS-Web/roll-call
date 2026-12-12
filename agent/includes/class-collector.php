<?php

/**
 * Hook registrations and event normalization for authentication and
 * identity events. Every handler builds one event and makes exactly one
 * $wpdb->insert through Rollcall_Queue. No handler does network I/O.
 *
 * The hook list, with file and line in WordPress core, is in
 * docs/event-catalog.md.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Collector.
 */
class Rollcall_Collector
{
    const META_MAX_BYTES = 4096;

    const UA_MAX = 512;

    const LABEL_MAX = 255;

    const LOGIN_MAX = 60;

    /**
     * Meta keys that must never leave WordPress. The hub strips them too.
     *
     * @var string[]
     */
    const FORBIDDEN_META = ['content', 'post_content', 'excerpt', 'password', 'pass', 'user_pass', 'pwd', 'token', 'secret', 'email', 'user_email'];

    /**
     * Per-request ID shared by every event in the request.
     *
     * @var string|null
     */
    private static $request_id = null;

    /**
     * Session token captured from set_logged_in_cookie, for login.success.
     *
     * @var string
     */
    private static $login_token = '';

    /**
     * Cookie expiration captured with the token.
     *
     * @var int
     */
    private static $login_expiration = 0;

    /**
     * True while wp_insert_user is creating a new user, so the role and
     * password hooks it fires do not produce duplicate events.
     *
     * @var bool
     */
    private static $creating_user = false;

    /**
     * The roles a user had before this request first took any away, by "site:user". A role given
     * back later in the request (the REST API clears a user's roles and adds each one again) has
     * it in `from`, so the hub does not read it as a promotion.
     *
     * @var array<string, string[]>
     */
    private static $roles_before = [];

    /**
     * True between password_reset and wp_set_password in reset_password().
     *
     * @var bool
     */
    private static $in_password_reset = false;

    /**
     * True while the authenticate filter chain runs. Since WordPress 6.8,
     * wp_authenticate_username_password() calls wp_set_password() to rehash
     * an old-format hash on a successful login. That is not a change.
     *
     * @var bool
     */
    private static $authenticating = false;

    /**
     * True when an application password authenticated the current pass
     * through the authenticate filters. That sign-in is app_password.used.
     *
     * @var bool
     */
    private static $app_password_authenticated = false;

    /**
     * IDs of the users an XML-RPC request has recorded a sign-in for. One
     * request can authenticate many times (system.multicall), and each
     * would otherwise be one more login.
     *
     * @var array<int, true>
     */
    private static $xmlrpc_logins = [];

    /**
     * Session token read at the start of wp_clear_auth_cookie(), before
     * other plugins (User Switching, for one) unset the logged-in cookie
     * from $_COOKIE and before wp_logout fires.
     *
     * @var string
     */
    private static $logout_token = '';

    /**
     * True while record() runs. Looking up the current user can validate the
     * auth cookie, and a bad cookie fires auth_cookie_bad_hash, which calls
     * record() again. The guard turns that loop into a single event.
     *
     * @var bool
     */
    private static $recording = false;

    /**
     * Registers hooks. Every accepted_args value is the smallest that gives
     * the handler what it needs, so no handler ever receives a plaintext
     * password or an application password secret it does not need.
     */
    public static function init()
    {
        // Authentication.
        add_action('set_logged_in_cookie', [__CLASS__, 'capture_login_token'], 10, 6);
        add_action('wp_login', [__CLASS__, 'on_login'], 10, 2);
        add_action('wp_login_failed', [__CLASS__, 'on_login_failed'], 10, 2);
        add_action('clear_auth_cookie', [__CLASS__, 'capture_logout_token'], 0, 0);
        add_action('wp_logout', [__CLASS__, 'on_logout'], 10, 1);
        add_action('auth_cookie_expired', [__CLASS__, 'on_cookie_expired'], 10, 1);
        add_action('auth_cookie_bad_hash', [__CLASS__, 'on_cookie_bad_hash'], 10, 1);
        add_action('retrieve_password', [__CLASS__, 'on_retrieve_password'], 10, 1);
        add_action('password_reset', [__CLASS__, 'on_password_reset'], 10, 1);
        add_action('after_password_reset', [__CLASS__, 'on_after_password_reset'], 10, 1);
        add_action('wp_set_password', [__CLASS__, 'on_set_password'], 10, 2);
        add_filter('authenticate', [__CLASS__, 'start_authenticating'], -1000, 1);
        add_filter('authenticate', [__CLASS__, 'stop_authenticating'], PHP_INT_MAX, 1);
        add_action('wp_create_application_password', [__CLASS__, 'on_app_password_created'], 10, 2);
        add_action('wp_delete_application_password', [__CLASS__, 'on_app_password_deleted'], 10, 2);
        add_action('application_password_did_authenticate', [__CLASS__, 'on_app_password_used'], 10, 2);
        add_action('wp_ajax_destroy_sessions', [__CLASS__, 'on_destroy_sessions'], 1, 0);

        // Identity.
        add_filter('wp_pre_insert_user_data', [__CLASS__, 'flag_user_creation'], 10, 2);
        add_action('user_register', [__CLASS__, 'on_user_register'], 10, 1);
        add_action('deleted_user', [__CLASS__, 'on_deleted_user'], 10, 3);
        add_action('set_user_role', [__CLASS__, 'on_set_user_role'], 10, 3);
        add_action('add_user_role', [__CLASS__, 'on_add_user_role'], 10, 2);
        add_action('remove_user_role', [__CLASS__, 'on_remove_user_role'], 10, 2);
        add_action('profile_update', [__CLASS__, 'on_profile_update'], 10, 2);
        add_action('add_user_to_blog', [__CLASS__, 'on_add_user_to_blog'], 10, 3);
        add_action('remove_user_from_blog', [__CLASS__, 'on_remove_user_from_blog'], 10, 2);
        add_action('granted_super_admin', [__CLASS__, 'on_granted_super_admin'], 10, 1);
        add_action('revoked_super_admin', [__CLASS__, 'on_revoked_super_admin'], 10, 1);
    }

    /* ------------------------------------------------------------------
     * Pure helpers (unit tested in agent/tests/run.php)
     * ------------------------------------------------------------------ */

    /**
     * Current UTC time with microseconds, as the hub expects.
     *
     * @return string
     */
    public static function now_utc()
    {
        $dt = DateTime::createFromFormat('U.u', sprintf('%.6F', microtime(true)), new DateTimeZone('UTC'));

        return $dt ? $dt->format('Y-m-d\TH:i:s.u\Z') : gmdate('Y-m-d\TH:i:s').'.000000Z';
    }

    /**
     * Unix time to the hub's UTC format.
     *
     * @param  int  $time  Unix time.
     * @return string
     */
    public static function format_utc($time)
    {
        return gmdate('Y-m-d\TH:i:s', (int) $time).'.000000Z';
    }

    /**
     * Masks a login or username that looks like an email address, so no
     *
     * full address ever enters the event stream: "j***@example.org".
     *
     * @param  string|null  $login  Login or username tried.
     * @return string|null
     */
    public static function mask_login($login)
    {
        if ($login === null) {
            return null;
        }
        $login = trim((string) $login);
        $at = strrpos($login, '@');
        if ($at !== false && $at > 0 && $at < strlen($login) - 1) {
            $first = function_exists('mb_substr') ? mb_substr($login, 0, 1) : substr($login, 0, 1);
            $domain = substr($login, $at + 1);
            $login = $first.'***@'.$domain;
        }

        return self::truncate($login, self::LOGIN_MAX);
    }

    /**
     * Returns a valid IPv4 or IPv6 address, or null.
     *
     * @param  mixed  $raw  Candidate.
     * @return string|null
     */
    public static function clean_ip($raw)
    {
        if (! is_string($raw)) {
            return null;
        }
        $ip = filter_var(trim($raw), FILTER_VALIDATE_IP);
        if ($ip === false) {
            return null;
        }
        // Dual-stack servers report IPv4 clients as ::ffff:a.b.c.d; use the plain IPv4 form.
        if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return substr($ip, 7);
        }

        return $ip;
    }

    /**
     * Truncates a string to a character count; null stays null.
     *
     * @param  string|null  $value  Value.
     * @param  int  $max  Maximum characters.
     * @return string|null
     */
    public static function truncate($value, $max)
    {
        if ($value === null) {
            return null;
        }
        $value = (string) $value;
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $max);
        }

        return substr($value, 0, $max);
    }

    /**
     * Replaces control characters (all but tab, newline, and carriage return) with U+FFFD in every
     * string and key of a value. A visitor can put one in a browser name or a username, the hub
     * may refuse the row that holds it, and a refused row is removed from the queue.
     *
     * @param  mixed  $value  Value.
     * @return mixed
     */
    public static function clean_text($value)
    {
        if (is_string($value)) {
            return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', "\u{FFFD}", $value);
        }
        if (is_object($value)) {
            return (object) self::clean_text((array) $value);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[is_string($key) ? self::clean_text($key) : $key] = self::clean_text($item);
            }

            return $out;
        }

        return $value;
    }

    /**
     * Removes forbidden keys (recursively) and caps meta at 4 KB encoded.
     *
     * @param  array  $meta  Meta.
     * @return array
     */
    public static function clean_meta(array $meta)
    {
        foreach ($meta as $key => $value) {
            if (in_array(strtolower((string) $key), self::FORBIDDEN_META, true)) {
                unset($meta[$key]);

                continue;
            }
            if (is_array($value)) {
                $meta[$key] = self::clean_meta($value);
            }
        }
        $json = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > self::META_MAX_BYTES) {
            return ['truncated' => true];
        }

        return $meta;
    }

    /**
     * Salted email hash, or null when the salt or address is missing.
     *
     * @param  string|null  $email  Address.
     * @param  string  $salt  Hub-issued salt.
     * @return string|null
     */
    public static function email_hash($email, $salt)
    {
        if ((string) $salt === '' || trim((string) $email) === '') {
            return null;
        }

        return hash_hmac('sha256', strtolower(trim((string) $email)), (string) $salt);
    }

    /**
     * Hash for a session token that matches the census token_hash: an HMAC
     * of WordPress's own verifier (sha256 of the token) with the install key.
     *
     * @param  string  $token  Session token from the cookie.
     * @param  string  $key  Install key.
     * @return string|null
     */
    public static function session_hash($token, $key)
    {
        if ((string) $token === '' || (string) $key === '') {
            return null;
        }

        return self::verifier_hash(hash('sha256', (string) $token), $key);
    }

    /**
     * HMAC of a session verifier with the install key.
     *
     * @param  string  $verifier  session_tokens array key.
     * @param  string  $key  Install key.
     * @return string
     */
    public static function verifier_hash($verifier, $key)
    {
        return hash_hmac('sha256', (string) $verifier, (string) $key);
    }

    /* ------------------------------------------------------------------
     * Request context
     * ------------------------------------------------------------------ */

    /**
     * Per-request ID.
     *
     * @return string
     */
    public static function request_id()
    {
        if (self::$request_id === null) {
            try {
                self::$request_id = bin2hex(random_bytes(8));
            } catch (Exception $e) {
                self::$request_id = substr(md5(uniqid('', true)), 0, 16);
            }
        }

        return self::$request_id;
    }

    /**
     * Client IP from REMOTE_ADDR, filterable for trusted proxies.
     *
     * @return string|null
     */
    public static function client_ip()
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $raw = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';

        return self::clean_ip(apply_filters('rollcall_client_ip', $raw));
    }

    /**
     * User agent from the request, truncated.
     *
     * @return string|null
     */
    public static function user_agent()
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
        $ua = trim(wp_check_invalid_utf8($ua));

        return $ua === '' ? null : self::truncate($ua, self::UA_MAX);
    }

    /* ------------------------------------------------------------------
     * Building and recording
     * ------------------------------------------------------------------ */

    /**
     * Builds the api.md event object and inserts it into the queue.
     *
     * @param  string  $name  Event name.
     * @param  string  $class  authentication or identity.
     * @param  WP_User|int|null  $user  Subject user.
     * @param  array  $fields  Optional: blog_id, roles, actor_id, object_type, object_id, object_label, meta, user_login, and for forwarded rows event_id, occurred_at, ip, user_agent, request_id.
     * @return bool
     */
    public static function record($name, $class, $user, array $fields = [])
    {
        if (self::$recording) {
            return false;
        }
        self::$recording = true;
        try {
            return self::build_and_insert($name, $class, $user, $fields);
        } finally {
            self::$recording = false;
        }
    }

    /**
     * Body of record(), run under the re-entry guard.
     *
     * @param  string  $name  Event name.
     * @param  string  $class  authentication or identity.
     * @param  WP_User|int|null  $user  Subject user.
     * @param  array  $fields  Optional fields, as for record().
     * @return bool
     */
    private static function build_and_insert($name, $class, $user, array $fields)
    {
        if (! self::should_collect($name, $class)) {
            return false;
        }

        if (is_numeric($user) && (int) $user > 0) {
            $user = get_userdata((int) $user);
        }
        if (! ($user instanceof WP_User) || ! $user->exists()) {
            $user = null;
        }

        $user_id = $user ? (int) $user->ID : null;
        if (array_key_exists('actor_id', $fields)) {
            $actor = $fields['actor_id'];
        } else {
            $current = get_current_user_id();
            $actor = ($current > 0 && $current !== $user_id) ? $current : null;
        }

        $login = array_key_exists('user_login', $fields) ? $fields['user_login'] : ($user ? $user->user_login : null);
        $roles = array_key_exists('roles', $fields) ? $fields['roles'] : ($user ? array_values((array) $user->roles) : []);

        $event = [
            'event_id' => isset($fields['event_id']) ? (string) $fields['event_id'] : wp_generate_uuid4(),
            'blog_id' => isset($fields['blog_id']) ? (int) $fields['blog_id'] : (int) get_current_blog_id(),
            'event' => $name,
            'occurred_at' => isset($fields['occurred_at']) ? (string) $fields['occurred_at'] : self::now_utc(),
            'user_id' => $user_id,
            'user_login' => self::mask_login($login),
            'user_email_hash' => $user ? self::email_hash($user->user_email, Rollcall_Settings::email_salt()) : null,
            'roles' => array_values(array_map('strval', (array) $roles)),
            // Forwarded rows (integrations read from cron) pass their own time and no request context.
            'ip' => array_key_exists('ip', $fields) ? self::clean_ip($fields['ip']) : self::client_ip(),
            'user_agent' => array_key_exists('user_agent', $fields) ? self::truncate($fields['user_agent'], self::UA_MAX) : self::user_agent(),
            'request_id' => array_key_exists('request_id', $fields) ? self::truncate($fields['request_id'], 64) : self::request_id(),
            'actor_id' => $actor === null ? null : (int) $actor,
            'object_type' => isset($fields['object_type']) ? self::truncate($fields['object_type'], 32) : null,
            'object_id' => isset($fields['object_id']) ? self::truncate((string) $fields['object_id'], 64) : null,
            'object_label' => isset($fields['object_label']) ? self::truncate(wp_strip_all_tags((string) $fields['object_label']), self::LABEL_MAX) : null,
            // Cleaned before it is measured: a replacement can be longer than what it replaces, and
            // the hub measures what it is sent.
            'meta' => (object) self::clean_meta(self::clean_text(isset($fields['meta']) ? (array) $fields['meta'] : [])),
        ];

        if (! Rollcall_Queue::insert($event, $class)) {
            return false;
        }
        self::announce($event, $class);

        return true;
    }

    /**
     * Whether an event should be recorded: the network admin's class toggles
     * first (authentication and identity can never be off there, and the record
     * of a toggle change is exempt by name), then the rollcall_collect_event
     * filter, which has the final say either way.
     *
     * @param  string  $name  Event name.
     * @param  string  $class  Event class.
     * @return bool
     */
    public static function should_collect($name, $class)
    {
        $enabled = $name === Rollcall_Settings::CLASSES_EVENT || Rollcall_Settings::class_enabled($class);

        return (bool) apply_filters('rollcall_collect_event', $enabled, $name, $class);
    }

    /**
     * Fires rollcall_event_recorded after a row is queued: the extension point for
     * later per-site policies (SPEC 10 Phase 3, see Rollcall_Policy). v1 attaches
     * nothing. The event is the normalized array that was queued, so it already
     * carries no content or secrets. It runs inside record()'s re-entry guard, so a
     * listener that calls record() gets false instead of a loop, and anything a
     * listener throws is caught here, because recording must never break a request.
     *
     * @param  array  $event  Normalized event, as queued.
     * @param  string  $class  Event class.
     */
    private static function announce(array $event, $class)
    {
        try {
            do_action('rollcall_event_recorded', $event, $class);
        } catch (Throwable $e) {
            // A listener failed. The event is already queued; nothing else to do.
            unset($e);
        }
    }

    /**
     * Install key, for session hashes.
     *
     * @return string
     */
    private static function key()
    {
        return Rollcall_Settings::install_key();
    }

    /* ------------------------------------------------------------------
     * Authentication handlers
     * ------------------------------------------------------------------ */

    /**
     * Captures the new session token so login.success can carry its hash.
     * Fires in wp_set_auth_cookie() before wp_login in wp_signon().
     *
     * @param  string  $cookie  Cookie value (unused).
     * @param  int  $expire  Grace expiry (unused).
     * @param  int  $expiration  Cookie expiration.
     * @param  int  $user_id  User ID (unused).
     * @param  string  $scheme  Scheme (unused).
     * @param  string  $token  Session token.
     */
    public static function capture_login_token($cookie, $expire, $expiration, $user_id, $scheme, $token)
    {
        self::$login_token = (string) $token;
        self::$login_expiration = (int) $expiration;
    }

    /**
     * Returns the session token of the auth cookie set last in this request, then forgets it.
     * For sign-ins that set the cookie without firing wp_login, such as a User Switching switch.
     *
     * @return string Token, or an empty string when no cookie was set.
     */
    public static function take_cookie_token()
    {
        $token = self::$login_token;
        self::$login_token = '';

        return $token;
    }

    /**
     * Login success.
     *
     * @param  string  $user_login  Login.
     * @param  WP_User  $user  User.
     */
    public static function on_login($user_login, $user)
    {
        $meta = [];
        $hash = self::session_hash(self::$login_token, self::key());
        if ($hash) {
            $meta['session'] = $hash;
        }
        if (self::$login_expiration > 0) {
            $meta['expires_at'] = self::format_utc(self::$login_expiration);
        }
        self::record('login.success', 'authentication', $user, ['meta' => $meta, 'actor_id' => null]);
        self::$login_token = '';
    }

    /**
     * Login failure.
     *
     * @param  string  $username  Username or email tried.
     * @param  WP_Error|null  $error  Error (WordPress 5.4 and later).
     */
    public static function on_login_failed($username, $error = null)
    {
        $username = (string) $username;
        $user = false;
        if ($username !== '') {
            $user = is_email($username) ? get_user_by('email', $username) : get_user_by('login', $username);
        }
        $reason = ($error instanceof WP_Error) ? (string) $error->get_error_code() : '';
        $hash = $user ? null : self::email_hash($username, Rollcall_Settings::email_salt());
        $shown = $user ? self::mask_login($username) : self::mask_unknown_username($username, $hash);
        // The full hash stays on the site: only the short prefix inside $shown is sent.

        self::record(
            'login.failed',
            'authentication',
            $user ? $user : null,
            [
                'user_login' => $user ? $user->user_login : $shown,
                'actor_id' => null,
                'meta' => [
                    'username' => $shown,
                    'username_hash' => null,
                    'username_exists' => (bool) $user,
                    'reason' => $reason !== '' ? $reason : null,
                ],
            ]
        );
    }

    /**
     * Usernames that match no account are often a password typed in the wrong box. Only names
     * attackers commonly try are sent in full; anything else, an address among them, since a
     * password can have the shape of one, becomes `unknown-` and the first
     * 4 hex characters of the salted hash of the name. The full hash is never sent, so a sent
     * value cannot be tested against guesses, and repeats of one name still group. Without the
     * salt there is no hash, and the name is sent as `unknown`.
     *
     * @param  string  $username  Username tried.
     * @param  string|null  $hash  The salted hash of the name; only its first 4 hex characters are used.
     * @return string
     */
    public static function mask_unknown_username($username, $hash = null)
    {
        $username = trim((string) $username);
        $common = ['admin', 'administrator', 'root', 'test', 'user', 'guest', 'demo', 'wpadmin', 'webmaster', 'editor', 'info', 'support', 'manager', 'wordpress', 'wp', 'adm', 'sysadmin', 'office', 'contact'];
        if ($username === '' || in_array(strtolower($username), $common, true)) {
            return $username;
        }
        $hash = is_string($hash) ? strtolower($hash) : '';

        return preg_match('/^[0-9a-f]{8}/', $hash) ? 'unknown-'.substr($hash, 0, 4) : 'unknown';
    }

    /**
     * Remembers the current session token when auth cookies are cleared.
     * Static variable only; no database write.
     */
    public static function capture_logout_token()
    {
        if (function_exists('wp_get_session_token')) {
            self::$logout_token = (string) wp_get_session_token();
        }
    }

    /**
     * Logout. The session is already destroyed when wp_logout fires, but the
     * logged-in cookie is still in $_COOKIE, so its token can be hashed.
     *
     * @param  int  $user_id  User ID (WordPress 5.5 and later).
     */
    public static function on_logout($user_id = 0)
    {
        $meta = [];
        $token = self::$logout_token !== '' ? self::$logout_token : (function_exists('wp_get_session_token') ? wp_get_session_token() : '');
        $hash = self::session_hash($token, self::key());
        self::$logout_token = '';
        if ($hash) {
            $meta['session'] = $hash;
        }
        self::record('logout', 'authentication', (int) $user_id, ['meta' => $meta, 'actor_id' => null]);
    }

    /**
     * Shared handler for the two cookie validation failures.
     *
     * @param  string  $name  Event name.
     * @param  array  $elements  Cookie elements.
     */
    private static function cookie_event($name, $elements)
    {
        $elements = is_array($elements) ? $elements : [];
        $username = isset($elements['username']) ? (string) $elements['username'] : '';
        $user = $username !== '' ? get_user_by('login', $username) : false;
        if (! $user) {
            // A forged cookie for a user that does not exist says nothing about any account, and
            // recording it would let anyone fill the queue one request at a time.
            return;
        }
        $meta = [
            'scheme' => isset($elements['scheme']) ? (string) $elements['scheme'] : null,
        ];
        if (isset($elements['expiration']) && is_numeric($elements['expiration'])) {
            $meta['expired_at'] = self::format_utc((int) $elements['expiration']);
        }
        if (! empty($elements['token'])) {
            $meta['session'] = self::session_hash((string) $elements['token'], self::key());
        }
        self::record(
            $name,
            'authentication',
            $user ? $user : null,
            [
                'user_login' => $user ? $user->user_login : $username,
                'actor_id' => null,
                'meta' => $meta,
            ]
        );
    }

    /**
     * Expired auth cookie.
     *
     * @param  array  $elements  Cookie elements.
     */
    public static function on_cookie_expired($elements)
    {
        self::cookie_event('auth.cookie_expired', $elements);
    }

    /**
     * Auth cookie with a bad HMAC.
     *
     * @param  array  $elements  Cookie elements.
     */
    public static function on_cookie_bad_hash($elements)
    {
        self::cookie_event('auth.cookie_bad_hash', $elements);
    }

    /**
     * Password reset requested.
     *
     * @param  string  $user_login  Login.
     */
    public static function on_retrieve_password($user_login)
    {
        $user = get_user_by('login', (string) $user_login);
        self::record('password.reset_requested', 'authentication', $user ? $user : null, ['user_login' => (string) $user_login]);
    }

    /**
     * Marks that the next wp_set_password comes from a reset. Receives only
     * the user; the plaintext password argument is not accepted.
     *
     * @param  WP_User  $user  User.
     */
    public static function on_password_reset($user)
    {
        self::$in_password_reset = true;
    }

    /**
     * Clears the reset flag. password.changed is emitted by wp_set_password.
     *
     * @param  WP_User  $user  User.
     */
    public static function on_after_password_reset($user)
    {
        self::$in_password_reset = false;
    }

    /**
     * Marks the start of the authenticate filter chain. Returns the value
     * unchanged.
     *
     * @param  mixed  $user  User, WP_Error, or null.
     * @return mixed
     */
    public static function start_authenticating($user)
    {
        self::$authenticating = true;
        self::$app_password_authenticated = false;

        return $user;
    }

    /**
     * Marks the end of the authenticate filter chain. Returns the value
     * unchanged.
     *
     * @param  mixed  $user  User, WP_Error, or null.
     * @return mixed
     */
    public static function stop_authenticating($user)
    {
        self::$authenticating = false;
        // An XML-RPC sign-in with a password authenticates through these filters and nothing else:
        // wp_login fires only for wp_signon(). A user here, after every other filter, is a success.
        if ($user instanceof WP_User && defined('XMLRPC_REQUEST') && XMLRPC_REQUEST
            && ! self::$app_password_authenticated && ! isset(self::$xmlrpc_logins[$user->ID])) {
            self::$xmlrpc_logins[$user->ID] = true;
            self::record('login.success', 'authentication', $user, ['meta' => ['via' => 'xmlrpc'], 'actor_id' => null]);
        }

        return $user;
    }

    /**
     * Password changed by any path (reset, profile, administrator). The
     * first argument is the plaintext password; it is never read.
     *
     * @param  string  $unused  Plaintext password, ignored.
     * @param  int  $user_id  User ID.
     */
    public static function on_set_password($unused, $user_id)
    {
        unset($unused);
        if (self::$creating_user || self::$authenticating) {
            return;
        }
        $current = get_current_user_id();
        if (self::$in_password_reset) {
            $via = 'reset';
        } elseif ($current > 0 && (int) $user_id === $current) {
            $via = 'self';
        } elseif ($current > 0) {
            $via = 'admin';
        } else {
            $via = 'system';
        }
        self::record('password.changed', 'authentication', (int) $user_id, ['meta' => ['via' => $via]]);
    }

    /**
     * Application password created. Receives the user ID and the stored item
     * only; the new secret (third argument) is never accepted.
     *
     * @param  int  $user_id  User ID.
     * @param  array  $item  Stored item (uuid, name, created).
     */
    public static function on_app_password_created($user_id, $item)
    {
        self::app_password_event('app_password.created', $user_id, $item);
    }

    /**
     * Application password deleted.
     *
     * @param  int  $user_id  User ID.
     * @param  array  $item  Item.
     */
    public static function on_app_password_deleted($user_id, $item)
    {
        self::app_password_event('app_password.deleted', $user_id, $item);
    }

    /**
     * Application password used for REST or XML-RPC authentication.
     *
     * @param  WP_User  $user  User.
     * @param  array  $item  Item.
     */
    public static function on_app_password_used($user, $item)
    {
        self::$app_password_authenticated = true;
        self::app_password_event('app_password.used', $user, $item, ['actor_id' => null]);
    }

    /**
     * Shared application password event. Only uuid and name are read.
     *
     * @param  string  $name  Event name.
     * @param  WP_User|int  $user  User.
     * @param  array  $item  Item.
     * @param  array  $extra  Extra fields.
     */
    private static function app_password_event($name, $user, $item, array $extra = [])
    {
        $item = is_array($item) ? $item : [];
        self::record(
            $name,
            'authentication',
            $user,
            array_merge(
                [
                    'object_type' => 'app_password',
                    'object_id' => isset($item['uuid']) ? (string) $item['uuid'] : null,
                    'object_label' => isset($item['name']) ? (string) $item['name'] : null,
                ],
                $extra
            )
        );
    }

    /**
     * Substitute for the missing wp_destroy_other_sessions hook: the profile
     * screen's "Log Out Everywhere Else" and "Log Out Everywhere" buttons
     * post to admin-ajax action destroy_sessions. This runs at priority 1,
     * repeats core's own permission and nonce checks without dying, and
     * records only requests core will honor.
     */
    public static function on_destroy_sessions()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput
        $target = isset($_POST['user_id']) ? (int) $_POST['user_id'] : 0;
        $nonce = isset($_POST['nonce']) ? (string) wp_unslash($_POST['nonce']) : '';
        // phpcs:enable
        $user = $target > 0 ? get_userdata($target) : false;
        if (! $user || ! current_user_can('edit_user', $user->ID) || ! wp_verify_nonce($nonce, 'update-user_'.$user->ID)) {
            return;
        }
        $scope = (get_current_user_id() === (int) $user->ID) ? 'others' : 'all';
        self::record('session.destroyed_others', 'authentication', $user, ['meta' => ['scope' => $scope]]);
    }

    /* ------------------------------------------------------------------
     * Identity handlers
     * ------------------------------------------------------------------ */

    /**
     * Flags user creation. Accepts only $data and $update; the raw userdata
     * with the plaintext password (fourth argument) is never accepted.
     *
     * @param  array  $data  User data.
     * @param  bool  $update  Whether this is an update.
     * @return array
     */
    public static function flag_user_creation($data, $update)
    {
        if (! $update) {
            self::$creating_user = true;
        }

        return $data;
    }

    /**
     * User created.
     *
     * @param  int  $user_id  User ID.
     */
    public static function on_user_register($user_id)
    {
        self::$creating_user = false;
        self::record('user.created', 'identity', (int) $user_id);
    }

    /**
     * User deleted. The row is gone, so the WP_User passed by core is used.
     *
     * On a network, wp_delete_user() only removes the user from the current site and still fires
     * this. A user who can still be read was not deleted, and on_remove_user_from_blog has
     * recorded the removal.
     *
     * @param  int  $id  User ID.
     * @param  int|null  $reassign  Reassigned to.
     * @param  WP_User|null  $user  User object (WordPress 5.5 and later).
     */
    public static function on_deleted_user($id, $reassign = null, $user = null)
    {
        if (is_multisite() && get_userdata((int) $id)) {
            return;
        }
        $meta = ['reassign_to' => $reassign ? (int) $reassign : null];
        if ($user instanceof WP_User) {
            self::record(
                'user.deleted',
                'identity',
                $user,
                [
                    'meta' => $meta,
                ]
            );

            return;
        }
        self::record(
            'user.deleted',
            'identity',
            null,
            [
                'object_type' => 'user',
                'object_id' => (string) (int) $id,
                'meta' => $meta,
            ]
        );
    }

    /**
     * Role changed on the current site.
     *
     * @param  int  $user_id  User ID.
     * @param  string  $role  New role.
     * @param  string[]  $old_roles  Previous roles.
     */
    public static function on_set_user_role($user_id, $role, $old_roles)
    {
        if (self::$creating_user) {
            return;
        }
        $old_roles = array_values(array_map('strval', (array) $old_roles));
        $new_roles = (string) $role === '' ? [] : [(string) $role];
        if ($old_roles === $new_roles) {
            return;
        }
        self::$roles_before += [self::roles_key($user_id) => $old_roles];
        self::record_role_change($user_id, $old_roles, $new_roles);
    }

    /**
     * Role added to the ones a user has on the current site. The only hook WP_User::add_role()
     * fires, and so the only sign of a role the REST API gives.
     *
     * @param  int  $user_id  User ID.
     * @param  string  $role  Role added.
     */
    public static function on_add_user_role($user_id, $role)
    {
        $roles = self::roles_after_single_change($user_id);
        if ($roles === null || ! in_array((string) $role, $roles, true)) {
            return;
        }
        $key = self::roles_key($user_id);
        $before = array_merge(array_diff($roles, [(string) $role]), isset(self::$roles_before[$key]) ? self::$roles_before[$key] : []);
        self::record_role_change($user_id, array_values(array_unique($before)), $roles);
    }

    /**
     * Role taken from the ones a user has on the current site.
     *
     * @param  int  $user_id  User ID.
     * @param  string  $role  Role removed.
     */
    public static function on_remove_user_role($user_id, $role)
    {
        $roles = self::roles_after_single_change($user_id);
        if ($roles === null) {
            return;
        }
        $before = array_merge($roles, [(string) $role]);
        self::$roles_before += [self::roles_key($user_id) => $before];
        self::record_role_change($user_id, $before, $roles);
    }

    /**
     * The roles a user is left with by add_role() or remove_role(), or null when there is nothing
     * to record: no such user, a user being created (user.created carries the roles it ends
     * with), or a change that is part of set_role(), which fires set_user_role next.
     *
     * @param  int  $user_id  User ID.
     * @return string[]|null
     */
    private static function roles_after_single_change($user_id)
    {
        if (self::$creating_user) {
            return null;
        }
        // set_role() fires the same two hooks as the methods that change one role, with nothing
        // to tell them apart. The nearest WP_User method is the one that fired.
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (isset($frame['class']) && is_a($frame['class'], 'WP_User', true)) {
                if ($frame['function'] === 'set_role') {
                    return null;
                }
                break;
            }
        }
        $user = get_userdata((int) $user_id);

        return $user ? array_values(array_map('strval', (array) $user->roles)) : null;
    }

    /**
     * @param  int  $user_id  User ID.
     * @return string
     */
    private static function roles_key($user_id)
    {
        return get_current_blog_id().':'.(int) $user_id;
    }

    /**
     * @param  int  $user_id  User ID.
     * @param  string[]  $from  Roles before.
     * @param  string[]  $to  Roles after.
     */
    private static function record_role_change($user_id, array $from, array $to)
    {
        self::record('user.role_changed', 'identity', (int) $user_id, ['meta' => ['from' => $from, 'to' => $to]]);
    }

    /**
     * Profile update: records user.email_changed with hashes only.
     *
     * @param  int  $user_id  User ID.
     * @param  WP_User  $old_user_data  User before the update.
     */
    public static function on_profile_update($user_id, $old_user_data)
    {
        if (! ($old_user_data instanceof WP_User)) {
            return;
        }
        $user = get_userdata((int) $user_id);
        if (! $user) {
            return;
        }
        $old = strtolower(trim((string) $old_user_data->user_email));
        $new = strtolower(trim((string) $user->user_email));
        if ($old === $new) {
            return;
        }
        $salt = Rollcall_Settings::email_salt();
        self::record(
            'user.email_changed',
            'identity',
            $user,
            [
                'meta' => [
                    'old_hash' => self::email_hash($old, $salt),
                    'new_hash' => self::email_hash($new, $salt),
                ],
            ]
        );
    }

    /**
     * User added to a site on a multisite.
     *
     * @param  int  $user_id  User ID.
     * @param  string  $role  Role.
     * @param  int  $blog_id  Site ID.
     */
    public static function on_add_user_to_blog($user_id, $role, $blog_id)
    {
        self::record(
            'user.added_to_site',
            'identity',
            (int) $user_id,
            [
                'blog_id' => (int) $blog_id,
                'roles' => [(string) $role],
                'meta' => ['role' => (string) $role],
            ]
        );
    }

    /**
     * User removed from a site on a multisite.
     *
     * @param  int  $user_id  User ID.
     * @param  int  $blog_id  Site ID.
     */
    public static function on_remove_user_from_blog($user_id, $blog_id)
    {
        self::record(
            'user.removed_from_site',
            'identity',
            (int) $user_id,
            [
                'blog_id' => (int) $blog_id,
                'roles' => [],
            ]
        );
    }

    /**
     * Super admin granted (fires only when the grant took effect).
     *
     * @param  int  $user_id  User ID.
     */
    public static function on_granted_super_admin($user_id)
    {
        self::record('superadmin.granted', 'identity', (int) $user_id);
    }

    /**
     * Super admin revoked (fires only when the revoke took effect).
     *
     * @param  int  $user_id  User ID.
     */
    public static function on_revoked_super_admin($user_id)
    {
        self::record('superadmin.revoked', 'identity', (int) $user_id);
    }
}
