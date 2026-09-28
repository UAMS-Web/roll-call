<?php

return [

    // local = email, password, and TOTP. sso = Microsoft Entra ID (not built yet; see docs/decisions.md).
    'auth' => env('ROLLCALL_AUTH', 'local'),

    'display_timezone' => env('ROLLCALL_DISPLAY_TIMEZONE', 'America/Chicago'),

    // Issued to every agent in the health response so all installs hash emails the same way.
    'email_salt' => env('ROLLCALL_EMAIL_SALT'),

    // Salts the IP hash stored beside raw IPs (and in place of them after 30 days).
    'ip_hash_salt' => env('ROLLCALL_IP_HASH_SALT'),

    'roles' => ['operator', 'reviewer', 'auditor'],

    'ingest' => [
        'max_body_bytes' => 2 * 1024 * 1024,
        'max_inflated_bytes' => 10 * 1024 * 1024,
        'max_events' => 500,
        'max_sessions' => 5000,
        'max_meta_bytes' => 4096,
        'rate_per_minute' => 120,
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

    'ip_classes' => ['uams', 'va', 'ach', 'residential', 'hosting', 'tor', 'unknown'],

    'event_classes' => ['authentication', 'identity', 'content', 'platform', 'integration'],
];
