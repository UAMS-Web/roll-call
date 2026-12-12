## Hub (Artisan)

| Command | What it does |
|---|---|
| `rollcall:user-create <email> <name> [--role=] [--password=]` | Create a hub user with an authenticator secret. Role: `operator`, `reviewer` or `auditor` (default) |
| `rollcall:user-totp <email>` | Issue a new authenticator secret; the user's current sign-ins end on their next request |
| `rollcall:totp-code <email>` | Print the current code (local environment only) |
| `rollcall:install-create <name> <url> [--environment=]` | Register an install and print its key once |
| `rollcall:install-rotate-key <install>` | Issue a new key; the old one stops working at once |
| `rollcall:install-disable <install> [--enable]` | Stop or resume accepting an install's data |
| `rollcall:geoip-update` | Download the GeoLite2 databases |
| `rollcall:signals [--backfill-days=] [--no-alerts]` | Run the signal rules now |
| `rollcall:alerts` | Send alerts still waiting, and warn if the signal rules stop or site data is not being processed (the scheduler runs it) |
| `rollcall:batches [--retry]` | List site data the hub accepted but has not processed, and with `--retry` try it again now |
| `rollcall:retention [--dry-run]` | Apply the retention rules now |
| `rollcall:db-grant [--app-role=]` | Grant the app database login its permissions |
| `rollcall:verify-integrity [--batch=] [--since=]` | Recompute event and batch hashes and report changes |
| `rollcall:verify-export [<manifest> <signature>] [--json=]` | Check an export came from this hub unchanged |

Run each as `php artisan <command>`.

## Agent (WP-CLI)

| Command | What it does |
|---|---|
| `wp roll-call status [--format=table\|json\|yaml]` | Configuration, queue, sequences, backoff and last error |
| `wp roll-call test-hub` | Send a signed health ping and report the answer |
| `wp roll-call ship` | Ship queued events now, ignoring backoff |
| `wp roll-call census` | Send a session snapshot now |
| `wp roll-call backfill` | Send the account roster, then a session snapshot |

On a multisite add `--url=` with the main site's address.
