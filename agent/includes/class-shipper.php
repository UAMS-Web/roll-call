<?php

/**
 * Shipper: batches, signs, and posts the three streams (events, sessions,
 * health) to the hub. Runs only from WP-Cron and WP-CLI, never inside a
 * page request.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Shipper.
 */
class Rollcall_Shipper
{
    const BATCH_MAX = 500;

    const BATCH_MIN = 25;

    const MAX_BATCHES_PER_RUN = 20;

    const SET_ASIDE_AFTER = 5;

    const TIMEOUT = 15;

    /**
     * Events that make the next cron run send a census right after shipping.
     *
     * @var string[]
     */
    const CENSUS_TRIGGERS = ['login.success', 'logout', 'session.destroyed_others'];

    /**
     * Registers the cron callbacks.
     */
    public static function init()
    {
        add_action('rollcall_cron_ship', [__CLASS__, 'cron_ship']);
        add_action('rollcall_cron_census', [__CLASS__, 'cron_census']);
        add_action('rollcall_cron_health', [__CLASS__, 'cron_health']);
        add_action('rollcall_cron_roster', [__CLASS__, 'cron_roster']);
    }

    /* ------------------------------------------------------------------
     * Cron entry points
     * ------------------------------------------------------------------ */

    /**
     * Whether this process should run the install-wide jobs.
     *
     * @return bool
     */
    private static function should_run()
    {
        return self::is_install_process() && Rollcall_Settings::is_configured();
    }

    /**
     * Whether this process runs for the whole install: always on a single site,
     * and only on the main site of a multisite.
     *
     * @return bool
     */
    private static function is_install_process()
    {
        return ! (is_multisite() && ! is_main_site());
    }

    /**
     * Every minute: prune, ship events, and send a census when the shipped
     * events included a login or logout. The census request comes from the
     * queue contents, so hooks never write a second flag row.
     *
     * Hooks queue events before wp-config.php has the hub constants, so the cap
     * rules run even then (SPEC 2, SPEC 1 goal 4). Nothing else runs, and no
     * request leaves the site, until the agent is configured.
     */
    public static function cron_ship()
    {
        if (! self::is_install_process()) {
            return;
        }
        if (! self::lock()) {
            return;
        }
        Rollcall_Queue::prune();
        if (! Rollcall_Settings::is_configured()) {
            self::unlock();

            return;
        }
        Rollcall_Mcp_Forwarder::collect();
        $want_census = false;
        $refused = '';
        if (! self::in_backoff()) {
            for ($i = 0; $i < self::MAX_BATCHES_PER_RUN; $i++) {
                $result = self::ship_events_once();
                if (! empty($result['census_wanted'])) {
                    $want_census = true;
                }
                if ($result['outcome'] === 'rejected_rows') {
                    // The refused rows are gone. The rows behind them must not wait for the next
                    // run, or a steady trickle of refused rows would hold back all the others.
                    $refused = (string) get_site_option('rollcall_last_error', '');

                    continue;
                }
                if (! $result['ok'] || $result['count'] === 0 || ! empty($result['stop'])) {
                    break;
                }
            }
            if ($want_census && ! self::in_backoff()) {
                self::send_census();
            }
        }
        self::keep_error($refused);
        self::unlock();
    }

    /**
     * Every five minutes: census.
     */
    public static function cron_census()
    {
        if (! self::should_run() || self::in_backoff()) {
            return;
        }
        if (! self::lock()) {
            return;
        }
        self::send_census();
        self::unlock();
    }

    /**
     * Every five minutes: health ping. Health ignores backoff, because it is
     * how the hub learns the agent is alive.
     */
    public static function cron_health()
    {
        if (! self::should_run()) {
            return;
        }
        if (! self::lock()) {
            return;
        }
        self::send_health();
        self::unlock();
    }

    /**
     * Once a day: the account roster.
     */
    public static function cron_roster()
    {
        if (! self::should_run() || self::in_backoff()) {
            return;
        }
        if (! self::lock()) {
            return;
        }
        self::send_roster();
        self::unlock();
    }

    /* ------------------------------------------------------------------
     * Lock and backoff
     * ------------------------------------------------------------------ */

    /**
     * Lock name, unique per install database and prefix.
     *
     * @return string
     */
    private static function lock_name()
    {
        global $wpdb;

        return 'rollcall_'.substr(md5(DB_NAME.'|'.$wpdb->base_prefix), 0, 16);
    }

    /**
     * Takes a MySQL named lock without waiting. Two runs never ship at once.
     *
     * @return bool
     */
    public static function lock()
    {
        global $wpdb;

        return (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::lock_name())) === '1';
    }

    /**
     * Releases the lock.
     */
    public static function unlock()
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::lock_name()));
    }

    /**
     * Whether a backoff window is open.
     *
     * @return bool
     */
    public static function in_backoff()
    {
        return (int) get_site_option('rollcall_backoff_until', 0) > time();
    }

    /**
     * Backoff delay in seconds for a failure count, before jitter.
     *
     * @param  int  $failures  Consecutive failures, 1 or more.
     * @return int
     */
    public static function backoff_delay($failures)
    {
        $failures = max(1, (int) $failures);
        $exp = min($failures - 1, 10);

        return (int) min(60 * pow(2, $exp), 3600);
    }

    /**
     * Records a failure and opens the next backoff window.
     *
     * @param  string  $error  Short error text (never payload content).
     */
    private static function fail($error)
    {
        $failures = (int) get_site_option('rollcall_failures', 0) + 1;
        $delay = self::backoff_delay($failures);
        $jitter = (int) floor($delay * (wp_rand(0, 20) / 100));
        update_site_option('rollcall_failures', $failures);
        update_site_option('rollcall_backoff_until', time() + $delay + $jitter);
        update_site_option('rollcall_last_error', gmdate('Y-m-d H:i:s').' UTC '.$error);
    }

    /**
     * Clears backoff after any 202 or 409.
     */
    private static function succeed()
    {
        update_site_option('rollcall_failures', 0);
        update_site_option('rollcall_backoff_until', 0);
        update_site_option('rollcall_last_error', '');
    }

    /**
     * Puts back the note that rows were refused, which a batch shipped after it in the same run
     * cleared, so that a health ping can still carry it. A newer error stays.
     *
     * @param  string  $error  The note, or '' when no row was refused.
     */
    public static function keep_error($error)
    {
        if ($error !== '' && (string) get_site_option('rollcall_last_error', '') === '') {
            update_site_option('rollcall_last_error', $error);
        }
    }

    /* ------------------------------------------------------------------
     * Encoding and signing (unit tested)
     * ------------------------------------------------------------------ */

    /**
     * Encodes a JSON string for the wire.
     *
     * @param  string  $json  JSON.
     * @param  bool  $gzip  Whether to gzip.
     * @return array{0: string, 1: string} Bytes and Content-Encoding ('' or 'gzip').
     */
    public static function encode_body($json, $gzip)
    {
        if ($gzip && function_exists('gzencode')) {
            $bytes = gzencode($json, 6);
            if ($bytes !== false) {
                return [$bytes, 'gzip'];
            }
        }

        return [$json, ''];
    }

    /**
     * Signature header value over the exact bytes sent.
     *
     * @param  string  $bytes  Raw body bytes.
     * @param  string  $key  Full install key.
     * @return string
     */
    public static function sign($bytes, $key)
    {
        return 'sha256='.hash_hmac('sha256', $bytes, $key);
    }

    /**
     * Path to Herd's local CA, used only for .test hub hosts.
     *
     * @return string
     */
    private static function dev_ca_path()
    {
        $home = getenv('HOME');
        if (! $home && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $info = posix_getpwuid(posix_geteuid());
            $home = is_array($info) && isset($info['dir']) ? $info['dir'] : '';
        }
        if (! $home) {
            return '';
        }
        $path = rtrim($home, '/').'/Library/Application Support/Herd/config/valet/CA/LaravelValetCASelfSigned.pem';

        return is_readable($path) ? $path : '';
    }

    /* ------------------------------------------------------------------
     * Transport
     * ------------------------------------------------------------------ */

    /**
     * Posts one signed body.
     *
     * @param  string  $stream  events, sessions, or health.
     * @param  array  $fields  Stream-specific fields merged into the envelope.
     * @return array{code: int, json: array, error: string, sequence: int, bytes: int}
     */
    private static function post($stream, array $fields)
    {
        $sequence = (int) get_site_option('rollcall_seq_'.$stream, 0) + 1;
        $body = array_merge(
            [
                'schema' => 1,
                'sequence' => $sequence,
                'sent_at' => Rollcall_Collector::now_utc(),
                'agent_version' => ROLLCALL_AGENT_VERSION,
            ],
            $fields
        );
        $json = wp_json_encode(Rollcall_Collector::clean_text($body), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return [
                'code' => 0,
                'json' => [],
                'error' => 'json encode failed',
                'sequence' => $sequence,
                'bytes' => 0,
            ];
        }
        [$bytes, $encoding] = self::encode_body($json, true);

        $key = Rollcall_Settings::install_key();
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-RollCall-Install' => Rollcall_Settings::install_id(),
            'X-RollCall-Signature' => self::sign($bytes, $key),
        ];
        if ($encoding !== '') {
            $headers['Content-Encoding'] = $encoding;
        }
        $args = [
            'method' => 'POST',
            'timeout' => self::TIMEOUT,
            'redirection' => 0,
            'httpversion' => '1.1',
            'user-agent' => 'uamswp-roll-call/'.ROLLCALL_AGENT_VERSION,
            'headers' => $headers,
            'body' => $bytes,
            'sslverify' => true,
        ];
        if (Rollcall_Settings::is_dev_host()) {
            $ca = self::dev_ca_path();
            if ($ca !== '') {
                $args['sslcertificates'] = $ca;
            }
        }
        $args = apply_filters('rollcall_http_args', $args, $stream);

        $response = wp_remote_post(Rollcall_Settings::hub_url().'/api/v1/'.$stream, $args);
        if (is_wp_error($response)) {
            return [
                'code' => 0,
                'json' => [],
                'error' => $stream.': '.$response->get_error_code().' '.$response->get_error_message(),
                'sequence' => $sequence,
                'bytes' => strlen($bytes),
            ];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);

        return [
            'code' => $code,
            'json' => is_array($decoded) ? $decoded : [],
            'error' => '',
            'sequence' => $sequence,
            'bytes' => strlen($bytes),
        ];
    }

    /**
     * Applies the sequence and backoff rules shared by every stream.
     * Returns 'accepted', 'duplicate', 'stale', or 'failed'.
     *
     * @param  string  $stream  Stream.
     * @param  array  $res  Result of post().
     * @return string
     */
    private static function settle($stream, array $res)
    {
        $code = $res['code'];
        $reason = isset($res['json']['reason']) ? (string) $res['json']['reason'] : '';

        if ($code === 202) {
            update_site_option('rollcall_seq_'.$stream, $res['sequence']);
            self::succeed();

            return 'accepted';
        }
        if ($code === 409 && $reason === 'duplicate') {
            update_site_option('rollcall_seq_'.$stream, $res['sequence']);
            self::succeed();

            return 'duplicate';
        }
        if ($code === 409 && $reason === 'stale_sequence' && isset($res['json']['last_sequence'])) {
            update_site_option('rollcall_seq_'.$stream, max(0, (int) $res['json']['last_sequence']));
            self::succeed();

            return 'stale';
        }
        if ($code === 0) {
            self::fail($res['error'] !== '' ? $res['error'] : $stream.': no response');
        } else {
            self::fail($stream.': HTTP '.$code.($reason !== '' ? ' '.$reason : ''));
        }

        return 'failed';
    }

    /* ------------------------------------------------------------------
     * Streams
     * ------------------------------------------------------------------ */

    /**
     * Ships one batch of queued events.
     *
     * @return array{ok: bool, outcome: string, code: int, count: int, batch_id: string, census_wanted: bool, stop: bool}
     */
    public static function ship_events_once()
    {
        $size = (int) get_site_option('rollcall_batch_size', self::BATCH_MAX);
        $size = max(self::BATCH_MIN, min(self::BATCH_MAX, $size));
        $rows = Rollcall_Queue::fetch($size);

        $result = [
            'ok' => true,
            'outcome' => 'empty',
            'code' => 0,
            'count' => 0,
            'batch_id' => '',
            'census_wanted' => false,
            'stop' => false,
        ];
        if (! $rows) {
            return $result;
        }

        $salt = Rollcall_Settings::email_salt();
        $events = [];
        $ids = [];
        $event_ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row->id;
            $event = json_decode((string) $row->payload, true);
            if (! is_array($event)) {
                continue;
            }
            $event_ids[] = (int) $row->id;
            if (empty($event['user_email_hash']) && ! empty($event['user_id']) && $salt !== '') {
                $user = get_userdata((int) $event['user_id']);
                if ($user) {
                    $event['user_email_hash'] = Rollcall_Collector::email_hash($user->user_email, $salt);
                }
            }
            if (isset($event['meta']) && $event['meta'] === []) {
                $event['meta'] = new stdClass;
            }
            if (isset($event['event']) && in_array($event['event'], self::CENSUS_TRIGGERS, true)) {
                $result['census_wanted'] = true;
            }
            $events[] = $event;
        }

        if (! $events) {
            // Every row was unreadable: remove them so they cannot stall the queue.
            Rollcall_Queue::delete($ids);
            $result['outcome'] = 'discarded';
            $result['count'] = count($ids);

            return $result;
        }

        $res = self::post('events', ['events' => $events]);
        $result['code'] = $res['code'];
        $outcome = self::settle('events', $res);
        $result['outcome'] = $outcome;
        $result['count'] = count($events);

        if ($outcome === 'accepted' || $outcome === 'duplicate') {
            Rollcall_Queue::delete($ids);
            $result['batch_id'] = isset($res['json']['batch_id']) ? (string) $res['json']['batch_id'] : '';
            update_site_option('rollcall_last_ship', time());
            update_site_option('rollcall_422_first', 0);
            update_site_option('rollcall_422_count', 0);
            if ($size < self::BATCH_MAX) {
                update_site_option('rollcall_batch_size', min(self::BATCH_MAX, $size * 2));
            }

            return $result;
        }

        if ($outcome === 'stale') {
            // Sequence corrected; the same rows go out again with the next number.
            $result['census_wanted'] = false;

            return $result;
        }

        // Failure: keep the rows.
        $result['ok'] = false;
        $result['census_wanted'] = false;
        Rollcall_Queue::touch_attempts($ids);

        if ($res['code'] === 413) {
            update_site_option('rollcall_batch_size', max(self::BATCH_MIN, (int) floor($size / 2)));
        } elseif ($res['code'] === 422 && self::rejected_rows(isset($res['json']['fields']) ? $res['json']['fields'] : [], $event_ids) !== []) {
            // The hub named the events it rejected. They can never pass, so only those rows are
            // removed (and counted); the caller ships every other row right after.
            $bad = self::rejected_rows($res['json']['fields'], $event_ids);
            Rollcall_Queue::delete($bad);
            update_site_option('rollcall_rejected', (int) get_site_option('rollcall_rejected', 0) + count($bad));
            update_site_option('rollcall_last_error', gmdate('Y-m-d H:i:s').' UTC events: the hub rejected '.count($bad).' malformed rows (HTTP 422); they were removed and the rest will ship');
            update_site_option('rollcall_backoff_until', 0);
            update_site_option('rollcall_failures', 0);
            $result['outcome'] = 'rejected_rows';
        } elseif ($res['code'] === 422) {
            $first = (int) $ids[0];
            $count = ((int) get_site_option('rollcall_422_first', 0) === $first) ? (int) get_site_option('rollcall_422_count', 0) + 1 : 1;
            update_site_option('rollcall_422_first', $first);
            update_site_option('rollcall_422_count', $count);
            if ($count >= self::SET_ASIDE_AFTER) {
                Rollcall_Queue::delete($ids);
                update_site_option('rollcall_422_first', 0);
                update_site_option('rollcall_422_count', 0);
                update_site_option('rollcall_last_error', gmdate('Y-m-d H:i:s').' UTC events: set aside '.count($ids).' rows after '.self::SET_ASIDE_AFTER.' rejections (HTTP 422)');
                $result['outcome'] = 'set_aside';
            }
        }

        return $result;
    }

    /**
     * Queue row IDs for the events a 422 names (fields like "events.3.occurred_at").
     *
     * @param  mixed  $fields  The response's fields list.
     * @param  int[]  $event_ids  Queue row IDs in the order the events were sent.
     * @return int[]
     */
    public static function rejected_rows($fields, array $event_ids)
    {
        $bad = [];
        foreach (is_array($fields) ? $fields : [] as $field) {
            if (preg_match('/^events\.(\d+)(\.|$)/', (string) $field, $m) && isset($event_ids[(int) $m[1]])) {
                $bad[$event_ids[(int) $m[1]]] = true;
            }
        }

        return array_map('intval', array_keys($bad));
    }

    /**
     * Sends a census snapshot.
     *
     * @return array{ok: bool, outcome: string, code: int, count: int, batch_id: string}
     */
    public static function send_census()
    {
        $snapshot = Rollcall_Census::snapshot();
        $res = self::post('sessions', $snapshot);
        $outcome = self::settle('sessions', $res);
        if ($outcome === 'stale') {
            // Resend once with the corrected sequence.
            $res = self::post('sessions', $snapshot);
            $outcome = self::settle('sessions', $res);
        }
        $ok = in_array($outcome, ['accepted', 'duplicate'], true);
        if ($ok) {
            update_site_option('rollcall_last_census', time());
        }

        return [
            'ok' => $ok,
            'outcome' => $outcome,
            'code' => $res['code'],
            'count' => count($snapshot['sessions']),
            'batch_id' => isset($res['json']['batch_id']) ? (string) $res['json']['batch_id'] : '',
        ];
    }

    /**
     * Sends a health ping and stores the hub-issued email salt.
     *
     * @return array{ok: bool, outcome: string, code: int, batch_id: string, error: string}
     */
    public static function send_health()
    {
        $fields = self::health_fields();
        $res = self::post('health', $fields);
        $outcome = self::settle('health', $res);
        if ($outcome === 'stale') {
            $res = self::post('health', self::health_fields());
            $outcome = self::settle('health', $res);
        }
        $ok = in_array($outcome, ['accepted', 'duplicate'], true);
        if ($ok) {
            update_site_option('rollcall_last_health', time());
            $salt = isset($res['json']['config']['email_salt']) ? $res['json']['config']['email_salt'] : null;
            if (is_string($salt) && strlen($salt) >= 16 && strlen($salt) <= 128 && $salt !== Rollcall_Settings::email_salt()) {
                update_site_option('rollcall_email_salt', $salt);
            }
            if (isset($res['json']['config']['blocklist'])) {
                Rollcall_Blocklist::store($res['json']['config']['blocklist']);
            }
        }

        return [
            'ok' => $ok,
            'outcome' => $outcome,
            'code' => $res['code'],
            'batch_id' => isset($res['json']['batch_id']) ? (string) $res['json']['batch_id'] : '',
            'error' => $res['error'],
        ];
    }

    /**
     * Sends the account roster, one signed request per page of up to 1,000
     * users, all sharing one roster ID. Stops at the first page the hub does
     * not accept; the hub then never finishes that roster, so it deletes
     * nothing on its account.
     *
     * @param  callable|null  $on_page  Called with each page result (for WP-CLI output).
     * @return array{ok: bool, roster_id: string, pages: int, sent: int, accounts: int, results: array}
     */
    public static function send_roster($on_page = null)
    {
        $roster_id = wp_generate_uuid4();
        $taken_at = Rollcall_Collector::now_utc();
        $pages = Rollcall_Roster::paginate(Rollcall_Roster::user_ids());
        $total = count($pages);
        $summary = [
            'ok' => true,
            'roster_id' => $roster_id,
            'pages' => $total,
            'sent' => 0,
            'accounts' => 0,
            'results' => [],
        ];

        foreach ($pages as $index => $ids) {
            $fields = [
                'roster' => [
                    'id' => $roster_id,
                    'taken_at' => $taken_at,
                    'page' => $index + 1,
                    'pages' => $total,
                ],
                'accounts' => Rollcall_Roster::accounts($ids),
            ];
            $res = self::post('accounts', $fields);
            $outcome = self::settle('accounts', $res);
            if ($outcome === 'stale') {
                $res = self::post('accounts', $fields);
                $outcome = self::settle('accounts', $res);
            }
            $result = [
                'page' => $index + 1,
                'pages' => $total,
                'count' => count($fields['accounts']),
                'outcome' => $outcome,
                'code' => $res['code'],
                'batch_id' => isset($res['json']['batch_id']) ? (string) $res['json']['batch_id'] : '',
            ];
            $summary['results'][] = $result;
            if (is_callable($on_page)) {
                call_user_func($on_page, $result);
            }
            if (! in_array($outcome, ['accepted', 'duplicate'], true)) {
                $summary['ok'] = false;
                break;
            }
            $summary['sent']++;
            $summary['accounts'] += $result['count'];
        }

        if ($summary['ok']) {
            update_site_option('rollcall_last_roster', time());
            update_site_option('rollcall_last_roster_count', $summary['accounts']);
        }

        return $summary;
    }

    /**
     * Health body fields.
     *
     * @return array
     */
    private static function health_fields()
    {
        $oldest = Rollcall_Queue::oldest();
        $last = (int) get_site_option('rollcall_last_ship', 0);
        $error = (string) get_site_option('rollcall_last_error', '');

        return [
            'wp_version' => (string) get_bloginfo('version'),
            'php_version' => PHP_VERSION,
            'multisite' => is_multisite(),
            'queue_depth' => Rollcall_Queue::depth(),
            'oldest_queued_at' => $oldest ? self::mysql_to_utc($oldest) : null,
            'last_ship_at' => $last > 0 ? Rollcall_Collector::format_utc($last) : null,
            'last_error' => $error !== '' ? Rollcall_Collector::truncate($error, 500) : null,
            'blocklist_version' => Rollcall_Blocklist::version() !== '' ? Rollcall_Blocklist::version() : null,
            // Informational: the hub's health rules accept and ignore fields they do not list.
            'disabled_classes' => Rollcall_Settings::disabled_classes(),
            'sites' => self::sites(),
        ];
    }

    /**
     * MySQL datetime(6) in UTC to the hub format.
     *
     * @param  string  $value  Value.
     * @return string
     */
    public static function mysql_to_utc($value)
    {
        $value = trim((string) $value);
        if (strpos($value, '.') === false) {
            $value .= '.000000';
        }

        return str_replace(' ', 'T', $value).'Z';
    }

    /**
     * Subsites for the health body.
     *
     * @return array<int, array{blog_id: int, name: string, url: string}>
     */
    private static function sites()
    {
        if (! is_multisite()) {
            return [
                [
                    'blog_id' => 1,
                    'name' => Rollcall_Collector::truncate((string) get_bloginfo('name'), 255),
                    'url' => home_url('/'),
                ],
            ];
        }
        $out = [];
        $sites = get_sites(
            [
                'number' => 2000,
                'deleted' => 0,
            ]
        );
        foreach ($sites as $site) {
            $out[] = [
                'blog_id' => (int) $site->blog_id,
                'name' => Rollcall_Collector::truncate((string) $site->blogname, 255),
                'url' => set_url_scheme('http://'.$site->domain.$site->path, 'https'),
            ];
        }

        return $out;
    }
}
