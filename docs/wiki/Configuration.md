## Hub (`.env`)

| Setting | Default | Effect |
|---|---|---|
| `ROLLCALL_AUTH` | `local` | `local`: email, password and authenticator code. `sso`: Microsoft Entra ID, existing hub users only |
| `ROLLCALL_LOCAL_FALLBACK` | `false` | With `sso`, also accept local sign-in for operators |
| `ROLLCALL_ENTRA_CLIENT_ID`, `ROLLCALL_ENTRA_CLIENT_SECRET`, `ROLLCALL_ENTRA_TENANT_ID` | empty | Entra ID application, for `sso` |
| `ROLLCALL_ABSOLUTE_SESSION_HOURS` | `12` | A dashboard sign-in ends after this many hours |
| `SESSION_LIFETIME` | `120` | A dashboard sign-in ends after this many minutes with no page view or button press; automatic refreshes do not count |
| `ROLLCALL_DISPLAY_TIMEZONE` | `America/Chicago` | Time zone for display |
| `ROLLCALL_EMAIL_SALT` | none | Salt for email hashes, issued to agents. 32 characters or more |
| `ROLLCALL_IP_HASH_SALT` | none | Salt for IP hashes. 32 characters or more |
| `ROLLCALL_TRUSTED_PROXIES` | empty | Proxy addresses trusted for the client IP |
| `ROLLCALL_DASHBOARD_ALLOWED_CIDRS` | empty (all) | Networks allowed to reach the dashboard and sign-in pages; the agent API is not restricted |
| `ROLLCALL_ALERT_EMAILS` | empty | Comma-separated alert recipients |
| `ROLLCALL_TEAMS_WEBHOOK` | empty | Also post alerts to Teams |
| `MAXMIND_ACCOUNT_ID`, `MAXMIND_LICENSE_KEY` | empty | Download of the GeoLite2 databases |
| `ROLLCALL_GEOIP_PATH` | `storage/app/private/geoip` | Where the databases are kept |
| `DB_OWNER_USERNAME` | empty | A separate database login that owns the tables and runs retention |
| `LOG_STACK` | `daily` | One log file a day; `LOG_DAILY_DAYS` (14) are kept. Keep it at 30 or fewer, the raw IP period |

**Warning:** with a salt shorter than 32 characters the hub stores nothing and answers `503`.

## Retention (days)

| Setting | Default | Applies to |
|---|---|---|
| `ROLLCALL_RETAIN_AUTH_DAYS` | `730` | Authentication and identity events |
| `ROLLCALL_RETAIN_ACTIVITY_DAYS` | `180` | Other events |
| `ROLLCALL_RETAIN_SESSIONS_DAYS` | `365` | Sessions |
| `ROLLCALL_RETAIN_HEALTH_DAYS` | `30` | Health pings |
| `ROLLCALL_RETAIN_SAMPLES_DAYS` | `30` | Activity samples |
| `ROLLCALL_RETAIN_RAW_IP_DAYS` | `30` | Raw IP addresses, and site data the hub could not process |

Retention runs daily at 03:15 Central.

## Agent (`wp-config.php`)

| Constant | Effect |
|---|---|
| `ROLLCALL_HUB_URL` | The hub's address |
| `ROLLCALL_INSTALL_KEY` | This install's key, from `rollcall:install-create` |

The ingest contract: [API](https://github.com/UAMS-Web/roll-call/blob/main/docs/api.md).
