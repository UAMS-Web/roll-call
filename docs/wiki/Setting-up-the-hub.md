Written against v0.7.2.

At the end, the hub has a user who can sign in, an install it accepts data from, and its background work running. Local setup is in [Hub: local setup (README)](https://github.com/UAMS-Web/roll-call/blob/main/README.md#hub-local-setup). Production setup is in the [deployment guide](https://github.com/UAMS-Web/roll-call/blob/main/docs/deploy-forge.md).

1. Create a hub user. The command prints an authenticator secret; add it to an authenticator app.

   ```bash
   php artisan rollcall:user-create someone@example.org "Some One" --role=operator
   ```

2. Register each WordPress install, then follow [Installing the agent](Installing-the-agent.md).

   ```bash
   php artisan rollcall:install-create "Example site" https://example.org --environment=production
   ```

3. Run Horizon (ingest jobs, signals, digests) under a process monitor, and the scheduler every minute.

   ```bash
   php artisan horizon
   php artisan schedule:run     # from cron, every minute
   ```

4. Download the location databases (needs a free MaxMind account; see [Configuration](Configuration.md)).

   ```bash
   php artisan rollcall:geoip-update
   ```

5. On the **Networks** page, add your organization's own address ranges, so they are not labeled as unknown or residential.

**Warning:** never change `APP_KEY` or either salt after real data arrives.

Reference: [Configuration](Configuration.md), [Commands](Commands.md).
