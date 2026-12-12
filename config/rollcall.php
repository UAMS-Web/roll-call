<?php

declare(strict_types=1);

return [

    // local = email, password, and TOTP. sso = Microsoft Entra ID (config/services.php 'azure'); it signs in
    // existing hub users only, matched by email, and never creates one. See DECISIONS.md 130 to 135.
    'auth' => env('ROLLCALL_AUTH', 'local'),

    // Break-glass: with ROLLCALL_AUTH=sso, also accept the local password and TOTP sign-in, for operators
    // only. Off by default; turn it on only while Entra ID is unavailable.
    'local_fallback' => (bool) env('ROLLCALL_LOCAL_FALLBACK', false),

    'display_timezone' => env('ROLLCALL_DISPLAY_TIMEZONE', 'America/Chicago'),

    // Issued to every agent in the health response so all installs hash emails the same way.
    'email_salt' => env('ROLLCALL_EMAIL_SALT'),

    // Salts the IP hash stored beside raw IPs (and in place of them after 30 days).
    'ip_hash_salt' => env('ROLLCALL_IP_HASH_SALT'),

    'roles' => ['operator', 'reviewer', 'auditor'],

    // Load balancer or proxy addresses to trust for the client IP (comma-separated). Empty trusts none.
    'trusted_proxies' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('ROLLCALL_TRUSTED_PROXIES', ''))))),

    // A dashboard sign-in ends after this many hours no matter how active it is.
    'absolute_session_hours' => (int) env('ROLLCALL_ABSOLUTE_SESSION_HOURS', 12),

    'ingest' => [
        'max_body_bytes' => 2 * 1024 * 1024,
        'max_inflated_bytes' => 10 * 1024 * 1024,
        'max_events' => 500,
        'max_sessions' => 5000,
        'max_meta_bytes' => 4096,
        'rate_per_minute' => 120,
        // Unsigned requests from one address, whatever install they name: it bounds a caller who changes the
        // install header on every request, and must stay above what every agent behind one address sends.
        'address_rate_per_minute' => 6000,
        // Keys the hub removes from event meta if an agent ever sends them.
        'forbidden_meta_keys' => [
            'content', 'post_content', 'excerpt', 'password', 'pass', 'user_pass',
            'pwd', 'token', 'secret', 'email', 'user_email',
        ],
    ],

    // An install is red on the Site health page when no ping has arrived for this long.
    'silence_minutes' => 15,

    // "Active now" means last_seen within this many minutes.
    'active_minutes' => 5,

    // Reviewers and auditors see IP class and hash, not the raw address, for events older than this.
    'raw_ip_days_for_readers' => 30,

    // The database connection that owns the tables. Retention runs on it. Separate only when
    // DB_OWNER_USERNAME is set; otherwise it is the app's own connection (local development, tests).
    'owner_connection' => env('DB_OWNER_USERNAME') ? 'pgsql_owner' : env('DB_CONNECTION', 'pgsql'),

    // Networks allowed to reach the dashboard and sign-in pages (comma-separated CIDRs). Empty allows
    // all. The agent API (/api/v1) is never restricted by this.
    'dashboard_allowed_cidrs' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('ROLLCALL_DASHBOARD_ALLOWED_CIDRS', ''))))),

    // Retention in days (SPEC section 5). ApplyRetention runs daily at 03:15 Central.
    'retention' => [
        'authentication_identity_events' => (int) env('ROLLCALL_RETAIN_AUTH_DAYS', 730),
        'other_events' => (int) env('ROLLCALL_RETAIN_ACTIVITY_DAYS', 180),
        'sessions' => (int) env('ROLLCALL_RETAIN_SESSIONS_DAYS', 365),
        'health_pings' => (int) env('ROLLCALL_RETAIN_HEALTH_DAYS', 30),
        'activity_samples' => (int) env('ROLLCALL_RETAIN_SAMPLES_DAYS', 30),
        'raw_ips' => (int) env('ROLLCALL_RETAIN_RAW_IP_DAYS', 30),
        'chunk' => 5000,
    ],

    // MaxMind GeoLite2 (free). The EULA requires installing updates and deleting old copies within 30 days.
    'geoip' => [
        'account_id' => env('MAXMIND_ACCOUNT_ID'),
        'license_key' => env('MAXMIND_LICENSE_KEY'),
        'path' => env('ROLLCALL_GEOIP_PATH', storage_path('app/private/geoip')),
        'editions' => ['GeoLite2-City', 'GeoLite2-ASN'],
    ],

    // Network owners (ASN organization names) that mean "hosting" or "residential". A guess, labeled as one.
    'asn_hosting_patterns' => [
        'amazon', 'aws', 'google', 'microsoft', 'azure', 'digitalocean', 'linode', 'akamai', 'ovh', 'hetzner',
        'cloudflare', 'vultr', 'oracle', 'alibaba', 'tencent', 'leaseweb', 'contabo', 'scaleway', 'choopa',
        'hostinger', 'godaddy', 'rackspace', 'ionos', 'hostwinds', 'm247', 'datacamp', 'bigscoots', 'liquid web',
        'a2 hosting', 'dreamhost', 'bluehost', 'newfold', 'fastly', 'zscaler', 'packethub', 'hosting', 'data center',
        'datacenter', 'server', 'cloud', 'vpn',
    ],
    'asn_residential_patterns' => [
        'comcast', 'charter', 'spectrum', 'cox', 'at&t', 'att-', 'verizon', 't-mobile', 'tmobile', 'sprint',
        'centurylink', 'lumen', 'windstream', 'frontier', 'optimum', 'suddenlink', 'altice', 'mediacom',
        'cable one', 'sparklight', 'ritter', 'conway corporation', 'starlink', 'spacex', 'wow!', 'rcn',
        'cellco', 'u.s. cellular', 'cricket', 'hughes', 'viasat', 'brightspeed', 'metronet', 'astound',
    ],

    'signals' => [
        // Minutes between signal runs is set in routes/console.php (every 5 minutes).
        'lookback_hours' => 26,
        // The rules have stopped running when they have not finished for this long.
        'stopped_minutes' => 20,
        'score_days' => 7,
        // Score at which a person's badge turns amber and red, and at which an alert is sent.
        'badge_amber' => 4,
        'badge_red' => 8,
        'alert_score' => 8,
        // Signals at or above this weight show in the Alerts section.
        'alert_weight' => 4,
        'max_speed_kmh' => 900,
        'dormant_days' => 120,
        'work_start_hour' => 6,
        'work_end_hour' => 20,
        'night_start_hour' => 0,
        'night_end_hour' => 5,
        'learned_window_days' => 21,
        // An event counts as a person's history only if its batch reached the hub within this many
        // hours of its stated time, so an install cannot plant a login dated further back that makes
        // an address look known (docs/decisions.md row 152).
        'history_max_delay_hours' => 24,
        'failed_burst_count' => 50,
        'failed_burst_minutes' => 10,
    ],

    'alerts' => [
        'emails' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('ROLLCALL_ALERT_EMAILS', ''))))),
        'teams_webhook' => env('ROLLCALL_TEAMS_WEBHOOK'),
    ],

    'ip_classes' => ['uams', 'va', 'ach', 'residential', 'hosting', 'tor', 'unknown'],

    'event_classes' => ['authentication', 'identity', 'content', 'platform', 'integration'],
];
