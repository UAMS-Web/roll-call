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
| `STATUS.md` | What is built against SPEC.md, what is left, and spec gaps |
| `docs/decisions.md`, `DECISIONS.md` | Choices made during the build and why (1 to 119, then 120 onward) |
| `docs/deploy-forge.md` | Production setup on a Hostinger VPS with Laravel Forge, including the two database logins |
| `docs/pilot.md` | The pilot rollout: prerequisites, steps, what to watch, rollback |

## Hub: local setup

Requires PHP 8.4 or later, PostgreSQL, and Redis (Herd provides PHP and Redis). The documented server and the Herd site use PHP 8.5; the Herd site is isolated to it (`herd isolate 8.5`). If your global PHP is older, prefix every command with `herd`: `herd composer install`, `herd php artisan migrate`, `herd php vendor/bin/pest`.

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
# First add ROLLCALL_HUB_URL and ROLLCALL_INSTALL_KEY to that site's wp-config.php, then:
wp plugin activate uamswp-roll-call --network --url=https://<site>.test   # leave off --network on a single site
wp roll-call test-hub --url=https://<site>.test
wp roll-call ship --url=https://<site>.test
php agent/tests/run.php
```

Never point a development site at a production hub.

## Agent: installing on a site

The [Installing the agent](https://github.com/UAMS-Web/roll-call/wiki/Installing-the-agent) wiki page covers single sites and multisite networks. More detail: `agent/readme.txt` and `docs/pilot.md`. Operating guides and reference are in the [wiki](https://github.com/UAMS-Web/roll-call/wiki).

## Hub: deploying with Laravel Forge

The full checklist, with a check after each step, is `docs/deploy-forge.md` (about 2 hours the first time). In short:

1. Create an Ubuntu 24.04 VPS (UAMS account) and connect it to Forge as an App server with PHP 8.5 and PostgreSQL.
2. Create two database logins: `rollcall_owner` owns the tables, `rollcall_app` runs the site and can only read and add audit rows.
3. Add the site from `UAMS-Web/roll-call`, branch `main`, web directory `/public`, with a Let's Encrypt certificate.
4. Fill in the environment (both database logins, both salts, campus network ranges, alert emails, MaxMind, mail, and Entra ID if SSO is approved).
5. Use the deploy script from the guide: it migrates as the owner, then runs `rollcall:db-grant` for the app login.
6. Turn on Horizon as a daemon and Forge's scheduler.
7. Create the first operator and the first install, then follow `docs/pilot.md`.

Never change `APP_KEY` or either salt after real data arrives.

## Checks

The `CI` workflow runs on every push and pull request. Run the same checks locally before pushing:

```bash
composer test:pint
composer test:refactor
composer stan
php artisan test --compact
php agent/tests/run.php
```

The plugin's tests need no dependencies: `run.php` also runs each file under `agent/tests/cases/` in a process of its own. With PCOV or Xdebug loaded, `php -d xdebug.mode=coverage agent/tests/coverage.php` prints the lines of each shipped plugin file that no test runs. Where Xdebug is not enabled in `php.ini`, set `ROLLCALL_XDEBUG` to the extension's path and also pass `-d zend_extension=<path>`.

The tests use PostgreSQL (`phpunit.xml` selects `pgsql` and the `roll_call_testing` database).
