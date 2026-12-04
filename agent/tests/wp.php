<?php

/**
 * A small stand-in for WordPress, for the files under cases/. Each of those runs in a process
 * of its own, so it can define what it needs without meeting another file's stubs.
 *
 * It holds just enough for the plugin: options, user meta, users, hooks, a scripted $wpdb, and
 * a scripted HTTP client. All data is invented: documentation IP ranges and example.org.
 */
define('ABSPATH', __DIR__.'/wp-root/');
// A case that loads the plugin's main file defines ROLLCALL_TEST_MAIN_FILE first, because that
// file defines these itself.
if (! defined('ROLLCALL_TEST_MAIN_FILE')) {
    define('ROLLCALL_AGENT_VERSION', '0.1.0-test');
    define('ROLLCALL_DB_VERSION', '1');
}
define('DB_NAME', 'rollcall_test');
define('DAY_IN_SECONDS', 86400);

error_reporting(E_ALL);
set_error_handler(static function ($level, $message, $file, $line) {
    if (! (error_reporting() & $level)) {
        return false;
    }
    throw new ErrorException($message, 0, $level, $file, $line);
});

/**
 * What the stand-in holds. reset() returns it to an empty single site.
 */
class WP
{
    public static $options = [];

    public static $hooks = [];

    public static $fired = [];

    public static $users = [];

    public static $meta = [];

    public static $multisite = false;

    public static $main_site = true;

    public static $supers = [];

    public static $sites = [];

    public static $current_user = 0;

    public static $blog_id = 1;

    /** Makes wp_json_encode() fail, as it can for a value that cannot be repaired. */
    public static $json_fails = false;

    /** Whether wp_rand() answers its highest value instead of its lowest. */
    public static $rand_high = false;

    /** @var array<int, array{url: string, args: array}> */
    public static $requests = [];

    /** @var array<int, mixed> Responses handed out in order; the last one repeats. */
    public static $responses = [];

    public static function reset()
    {
        self::$options = self::$fired = self::$users = self::$meta = self::$supers = self::$sites = [];
        self::$requests = self::$responses = [];
        self::$multisite = false;
        self::$main_site = true;
        self::$current_user = 0;
        self::$blog_id = 1;
        self::$json_fails = self::$rand_high = false;
        $GLOBALS['wpdb'] = new Fake_Wpdb;
    }

    /** A user as WordPress would hand one back. */
    public static function user($id, $login, array $more = [])
    {
        $user = (object) ($more + ['ID' => $id, 'user_login' => $login, 'user_email' => $login.'@example.org', 'display_name' => $login, 'roles' => []]);
        self::$users[$id] = $user;

        return $user;
    }

    /** A hub response. */
    public static function respond($code, $body = [])
    {
        return ['response' => ['code' => $code], 'body' => is_string($body) ? $body : json_encode($body)];
    }

    /** The decoded body of one recorded request, whatever its encoding. */
    public static function sent($index)
    {
        $args = self::$requests[$index]['args'];
        $body = isset($args['headers']['Content-Encoding']) ? gzdecode($args['body']) : $args['body'];

        return json_decode($body, true);
    }
}

/**
 * A $wpdb that records every statement and answers from handlers the test sets.
 */
class Fake_Wpdb
{
    public $base_prefix = 'wp_';

    public $prefix = 'wp_';

    public $users = 'wp_users';

    public $usermeta = 'wp_usermeta';

    public $options = 'wp_options';

    public $log = [];

    public $inserts = [];

    public $suppressed = false;

    /** @var array<int, string> Statements run while errors were suppressed. */
    public $quiet = [];

    /** @var array<int, array{0: string, 1: mixed}> Substring of a statement, and the answer. */
    public $answers = [];

    public $insert_result = 1;

    /** Answer statements containing $needle with $answer: a value, or a callable given the SQL. */
    public function answer($needle, $answer)
    {
        array_unshift($this->answers, [$needle, $answer]);
    }

    /** Statements containing $needle. */
    public function matching($needle)
    {
        return array_values(array_filter($this->log, static function ($sql) use ($needle) {
            return strpos($sql, $needle) !== false;
        }));
    }

    private function run($sql, $fallback)
    {
        $this->log[] = $sql;
        if ($this->suppressed) {
            $this->quiet[] = $sql;
        }
        foreach ($this->answers as $pair) {
            if (strpos($sql, $pair[0]) !== false) {
                return $pair[1] instanceof Closure ? $pair[1]($sql) : $pair[1];
            }
        }

        return $fallback;
    }

    public function prepare($query, ...$args)
    {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }

        return preg_replace_callback('/%[sd]/', static function ($m) use (&$args) {
            $value = array_shift($args);

            return $m[0] === '%d' ? (string) (int) $value : "'".addslashes((string) $value)."'";
        }, $query);
    }

    public function get_var($sql)
    {
        return $this->run($sql, strpos($sql, 'GET_LOCK') !== false ? '1' : null);
    }

    public function get_results($sql)
    {
        return $this->run($sql, []);
    }

    public function get_col($sql)
    {
        return $this->run($sql, []);
    }

    public function get_row($sql)
    {
        return $this->run($sql, null);
    }

    public function query($sql)
    {
        return $this->run($sql, 0);
    }

    public function insert($table, array $data, $format = null)
    {
        $this->inserts[] = [$table, $data, $format];

        return $this->insert_result;
    }

    public function esc_like($text)
    {
        return addcslashes($text, '_%\\');
    }

    public function suppress_errors($suppress = true)
    {
        $this->suppressed = (bool) $suppress;

        return false;
    }

    public function get_charset_collate()
    {
        return 'DEFAULT CHARACTER SET utf8mb4';
    }

    public function get_blog_prefix($blog_id = null)
    {
        return $blog_id === null || (int) $blog_id === 1 ? $this->base_prefix : $this->base_prefix.(int) $blog_id.'_';
    }
}

class WP_Error
{
    public $errors = [];

    public function __construct($code = '', $message = '', $data = null)
    {
        if ($code !== '') {
            $this->add($code, $message, $data);
        }
    }

    public function add($code, $message, $data = null)
    {
        $this->errors[$code][] = $message;
    }

    public function get_error_code()
    {
        return (string) key($this->errors);
    }

    public function get_error_codes()
    {
        return array_keys($this->errors);
    }

    public function get_error_message($code = '')
    {
        $code = $code === '' ? $this->get_error_code() : $code;

        return isset($this->errors[$code]) ? $this->errors[$code][0] : '';
    }
}

/* Hooks. */

function add_filter($hook, $callback, $priority = 10, $args = 1)
{
    WP::$hooks[$hook][$priority][] = [$callback, $args];

    return true;
}

function add_action($hook, $callback, $priority = 10, $args = 1)
{
    return add_filter($hook, $callback, $priority, $args);
}

function apply_filters($hook, $value, ...$args)
{
    if (isset(WP::$hooks[$hook])) {
        ksort(WP::$hooks[$hook]);
        foreach (WP::$hooks[$hook] as $callbacks) {
            foreach ($callbacks as $entry) {
                $value = call_user_func_array($entry[0], array_slice(array_merge([$value], $args), 0, $entry[1]));
            }
        }
    }

    return $value;
}

function do_action($hook, ...$args)
{
    WP::$fired[$hook][] = $args;
    if (isset(WP::$hooks[$hook])) {
        ksort(WP::$hooks[$hook]);
        foreach (WP::$hooks[$hook] as $callbacks) {
            foreach ($callbacks as $entry) {
                call_user_func_array($entry[0], array_slice($args, 0, $entry[1]));
            }
        }
    }
}

/** Whether $callback is registered on $hook at $priority. */
function hooked($hook, $callback, $priority = 10)
{
    foreach (isset(WP::$hooks[$hook][$priority]) ? WP::$hooks[$hook][$priority] : [] as $entry) {
        if ($entry[0] === $callback) {
            return true;
        }
    }

    return false;
}

/** Every hook registered to a method of $class, as "hook method priority arguments", sorted. */
function registered($class)
{
    $found = [];
    foreach (WP::$hooks as $hook => $priorities) {
        foreach ($priorities as $priority => $entries) {
            foreach ($entries as [$callback, $args]) {
                if (is_array($callback) && $callback[0] === $class) {
                    $found[] = "{$hook} {$callback[1]} {$priority} {$args}";
                }
            }
        }
    }
    sort($found);

    return $found;
}

/**
 * A HOME holding the place Herd keeps its local certificate authority. The certificate file
 * is not written; the caller writes it. All of it is removed when the process ends.
 *
 * @return array{0: string, 1: string} The home directory and the certificate path.
 */
function fake_herd_home()
{
    $home = sys_get_temp_dir().'/rollcall-home-'.getmypid();
    $parts = ['Library', 'Application Support', 'Herd', 'config', 'valet', 'CA'];
    $dir = $home.'/'.implode('/', $parts);
    mkdir($dir, 0777, true);
    $ca = $dir.'/LaravelValetCASelfSigned.pem';
    register_shutdown_function(static function () use ($home, $parts, $ca) {
        if (is_file($ca)) {
            unlink($ca);
        }
        for ($i = count($parts); $i >= 0; $i--) {
            rmdir($home.($i > 0 ? '/'.implode('/', array_slice($parts, 0, $i)) : ''));
        }
    });

    return [$home, $ca];
}

/* Options and meta. */

function get_site_option($name, $fallback = false)
{
    return array_key_exists($name, WP::$options) ? WP::$options[$name] : $fallback;
}

function update_site_option($name, $value)
{
    WP::$options[$name] = $value;

    return true;
}

function delete_site_option($name)
{
    unset(WP::$options[$name]);

    return true;
}

function get_user_meta($user_id, $key, $single = false)
{
    return isset(WP::$meta[$user_id][$key]) ? WP::$meta[$user_id][$key] : '';
}

function update_user_meta($user_id, $key, $value)
{
    WP::$meta[$user_id][$key] = $value;

    return true;
}

function maybe_unserialize($value)
{
    if (is_string($value) && preg_match('/^(a|O|s|i|b|d):|^N;/', $value)) {
        return unserialize($value);
    }

    return $value;
}

/* Users and sites. */

function get_current_user_id()
{
    return WP::$current_user;
}

function get_userdata($id)
{
    return isset(WP::$users[$id]) ? WP::$users[$id] : false;
}

function get_user_by($field, $value)
{
    foreach (WP::$users as $user) {
        $match = ['id' => 'ID', 'ID' => 'ID', 'login' => 'user_login', 'email' => 'user_email'][$field];
        if ((string) $user->{$match} === (string) $value) {
            return $user;
        }
    }

    return false;
}

function get_current_blog_id()
{
    return WP::$blog_id;
}

function is_multisite()
{
    return WP::$multisite;
}

function is_main_site()
{
    return WP::$main_site;
}

function get_main_site_id()
{
    return 1;
}

function get_super_admins()
{
    return WP::$supers;
}

function get_sites($args = [])
{
    WP::$fired['get_sites'][] = [$args];

    return WP::$sites;
}

function get_bloginfo($show = '')
{
    return $show === 'version' ? '6.8' : 'Example &amp; Clinic';
}

function home_url($path = '')
{
    return 'https://clinic.example.org'.$path;
}

function set_url_scheme($url, $scheme = null)
{
    return preg_replace('/^https?:/', $scheme.':', $url);
}

/* Strings. */

function __($text, $domain = 'default')
{
    return $text;
}

/** As core does: text that is not UTF-8 is repaired and encoded again, not refused. */
function wp_json_encode($value, $options = 0, $depth = 512)
{
    if (WP::$json_fails) {
        return false;
    }
    $json = json_encode($value, $options, $depth);
    if ($json !== false) {
        return $json;
    }
    $repair = static function ($value) use (&$repair) {
        if (is_string($value)) {
            return mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }
        if (is_array($value) || is_object($value)) {
            $out = [];
            foreach ((array) $value as $key => $item) {
                $out[$repair($key)] = $repair($item);
            }

            return is_object($value) ? (object) $out : $out;
        }

        return $value;
    };

    return json_encode($repair($value), $options, $depth);
}

function wp_parse_url($url, $component = -1)
{
    return parse_url($url, $component);
}

function untrailingslashit($value)
{
    return rtrim($value, '/\\');
}

function wp_strip_all_tags($value)
{
    return strip_tags($value);
}

function wp_check_invalid_utf8($value)
{
    return (string) $value;
}

function wp_unslash($value)
{
    return is_string($value) ? stripslashes($value) : $value;
}

function is_email($value)
{
    return strpos((string) $value, '@') !== false;
}

function wp_generate_uuid4()
{
    static $n = 0;
    $n++;

    return sprintf('00000000-0000-4000-8000-%012d', $n);
}

function wp_rand($min = 0, $max = 0)
{
    return WP::$rand_high ? $max : $min;
}

/* HTTP. */

function wp_remote_post($url, $args = [])
{
    WP::$requests[] = ['url' => $url, 'args' => $args];
    $response = count(WP::$responses) > 1 ? array_shift(WP::$responses) : (WP::$responses ? WP::$responses[0] : WP::respond(202));

    return $response;
}

function is_wp_error($thing)
{
    return $thing instanceof WP_Error;
}

function wp_remote_retrieve_response_code($response)
{
    return isset($response['response']['code']) ? $response['response']['code'] : '';
}

function wp_remote_retrieve_body($response)
{
    return isset($response['body']) ? $response['body'] : '';
}

/* Assertions. */

$GLOBALS['passes'] = 0;
$GLOBALS['failures'] = 0;

function check($label, $expected, $actual)
{
    if ($expected === $actual) {
        $GLOBALS['passes']++;

        return;
    }
    $GLOBALS['failures']++;
    fwrite(STDERR, "FAIL: {$label}\n  expected: ".var_export($expected, true)."\n  actual:   ".var_export($actual, true)."\n");
}

function finish()
{
    echo sprintf("%d passed, %d failed\n", $GLOBALS['passes'], $GLOBALS['failures']);
    exit($GLOBALS['failures'] > 0 ? 1 : 0);
}

WP::reset();
