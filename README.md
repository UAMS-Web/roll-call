# Roll Call

Login and activity monitoring for every UAMS WordPress install.

- **Hub** (repository root): Laravel 13 app that receives signed batches from agents, correlates them, and serves the dashboard.
- **Agent** (`agent/`): WordPress plugin `uamswp-roll-call` that records authentication and identity events into a local queue and ships them from cron.

`SPEC.md` is the source of truth. `CLAUDE.md` holds the rules for working in this repository.

## Docs

| File | What it covers |
|---|---|
| `docs/api.md` | The ingest contract: signing, sequences, replay, responses |
| `docs/event-catalog.md` | Every event the agent collects and the verified WordPress hook behind it |
| `docs/walkthrough.md` | A written tour of each dashboard section |
| `docs/decisions.md` | Choices made during the build and why |
| `docs/deploy-forge.md` | Production setup on a Hostinger VPS with Laravel Forge, including the two database logins |
| `docs/pilot.md` | The pilot rollout: prerequisites, steps, what to watch, rollback |

## Hub: local setup

Requires PHP 8.5, PostgreSQL, and Redis (Herd provides PHP and Redis). The Herd site is isolated to PHP 8.5 (`herd isolate 8.5`). If your global PHP is older, prefix every command with `herd`: `herd composer install`, `herd php artisan migrate`, `herd php vendor/bin/pest`.

```bash
composer install
cp .env.example .env && php artisan key:generate
# Set DB_USERNAME, ROLLCALL_EMAIL_SALT and ROLLCALL_IP_HASH_SALT (64 random hex characters each)
createdb roll_call && createdb roll_call_testing
php artisan migrate --seed          # demo data; prints demo sign-ins
herd link roll-call && herd secure roll-call
php artisan horizon                 # processes ingest jobs
```

Background work: Horizon (ingest jobs, signals, digests) and the scheduler (signals every 5 minutes, retention nightly, digests, GeoLite2 weekly). On a Mac, install them once as LaunchAgents that start at login and restart if they stop:

```bash
bin/launch-agents.sh install      # also: status, restart (after pulling code), uninstall
```

Logs go to `storage/logs/horizon.launchd.log` and `storage/logs/scheduler.launchd.log`. In production use a process monitor (Supervisor or systemd) for `php artisan horizon` and a cron entry for `php artisan schedule:run` every minute.

Location data (free MaxMind GeoLite2 account; put MAXMIND_ACCOUNT_ID and MAXMIND_LICENSE_KEY in .env):

```bash
herd php artisan rollcall:geoip-update
```

Create real hub users and installs:

```bash
php artisan rollcall:user-create someone@example.org "Some One" --role=operator
php artisan rollcall:install-create "Example site" https://example.org --environment=production
php artisan rollcall:install-rotate-key <install-id>
php artisan rollcall:install-disable <install-id>        # add --enable to turn it back on
```

Checks:

```bash
./vendor/bin/pest
./vendor/bin/pint --test
./vendor/bin/phpstan analyse --memory-limit=1G
```

## Agent: local setup

```bash
ln -s ~/Herd/roll-call/agent ~/Herd/<site>/wp-content/plugins/uamswp-roll-call
wp plugin activate uamswp-roll-call --network --url=https://<site>.test
# Add ROLLCALL_HUB_URL and ROLLCALL_INSTALL_KEY to that site's wp-config.php
wp roll-call test-hub --url=https://<site>.test
wp roll-call ship --url=https://<site>.test
php agent/tests/run.php
```

Never point a development site at a production hub.


## Local CI

```bash
node .claude/skills/local-ci/local-ci.mjs --dry-run
node .claude/skills/local-ci/local-ci.mjs --all
```

Private repositories validate with this runner rather than billed Actions minutes.
